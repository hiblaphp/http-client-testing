<?php

declare(strict_types=1);

namespace Hibla\HttpClient\Testing\Utilities\Executors;

use Hibla\HttpClient\Testing\Exceptions\MockAssertionException;
use Hibla\HttpClient\Testing\Exceptions\UnexpectedRequestException;
use Hibla\HttpClient\Testing\MockedRequest;
use Hibla\HttpClient\Testing\Utilities\RequestMatcher;
use Hibla\HttpClient\Testing\Utilities\RequestRecorder;
use Hibla\HttpClient\Testing\Utilities\ResponseFactory;
use Hibla\HttpClient\Utils\HiblaStreamAdapter;
use Hibla\Promise\Interfaces\PromiseInterface;
use Hibla\Stream\Interfaces\ReadableStreamInterface;

class SSERequestExecutor
{
    private RequestMatcher $requestMatcher;

    private ResponseFactory $responseFactory;

    private RequestRecorder $requestRecorder;

    public function __construct(
        RequestMatcher $requestMatcher,
        ResponseFactory $responseFactory,
        RequestRecorder $requestRecorder
    ) {
        $this->requestMatcher = $requestMatcher;
        $this->responseFactory = $responseFactory;
        $this->requestRecorder = $requestRecorder;
    }

    /**
     * @param array<int|string, mixed> $curlOptions
     * @param list<MockedRequest> $mockedRequests
     * @param array<string, mixed> $globalSettings
     * @param mixed $reconnectConfig
     *
     * @return PromiseInterface<\Hibla\HttpClient\SSE\SSEResponse>
     */
    public function execute(
        string $url,
        array $curlOptions,
        array &$mockedRequests,
        array $globalSettings,
        ?callable $onEvent = null,
        ?callable $onError = null,
        ?callable $parentSSE = null,
        $reconnectConfig = null
    ): PromiseInterface {

        $hiblaStream = $curlOptions['_hibla_stream'] ?? null;
        if ($hiblaStream instanceof ReadableStreamInterface) {
            $adapter = new HiblaStreamAdapter($hiblaStream);
            $bufferedBody = $adapter->getContents();

            $curlOptions[CURLOPT_POSTFIELDS] = $bufferedBody;
            unset($curlOptions['_hibla_stream']);
            unset($curlOptions[CURLOPT_UPLOAD]);
            unset($curlOptions[CURLOPT_READFUNCTION]);

            if (isset($curlOptions[CURLOPT_HTTPHEADER]) && is_array($curlOptions[CURLOPT_HTTPHEADER])) {
                $curlOptions[CURLOPT_HTTPHEADER] = array_values(array_filter(
                    $curlOptions[CURLOPT_HTTPHEADER],
                    function ($header) {
                        return ! (is_string($header) && stripos($header, 'Transfer-Encoding: chunked') !== false);
                    }
                ));
            }
        }

        $method = $curlOptions[CURLOPT_CUSTOMREQUEST] ?? (isset($curlOptions[CURLOPT_POSTFIELDS]) ? 'POST' : 'GET');
        if (! is_string($method)) {
            $method = 'GET';
        }

        $match = $this->requestMatcher->findMatchingMock($mockedRequests, $method, $url, $curlOptions);

        if ($match === null) {
            $this->requestRecorder->recordRequest($method, $url, $curlOptions);

            return $this->handleNoMatch(
                $method,
                $url,
                $curlOptions,
                $mockedRequests,
                $globalSettings,
                $parentSSE,
                $onEvent,
                $onError,
                $reconnectConfig
            );
        }

        if ($this->shouldUseRetry($reconnectConfig)) {
            /** @var \Hibla\HttpClient\SSE\SSEReconnectConfig $reconnectConfig */
            return $this->executeWithRetry(
                $url,
                $curlOptions,
                $mockedRequests,
                $globalSettings,
                $onEvent,
                $onError,
                $reconnectConfig,
                $parentSSE,
                $match,
                $method
            );
        }

        $this->requestRecorder->recordRequest($method, $url, $curlOptions);

        return $this->handleMatchedSSE($match, $mockedRequests, $onEvent, $onError);
    }

    /**
     * @param mixed $reconnectConfig
     */
    private function shouldUseRetry($reconnectConfig): bool
    {
        return $reconnectConfig instanceof \Hibla\HttpClient\SSE\SSEReconnectConfig
            && $reconnectConfig->enabled;
    }

    /**
     * @param array{mock: MockedRequest, index: int} $match
     * @param list<MockedRequest> $mockedRequests
     *
     * @return PromiseInterface<\Hibla\HttpClient\SSE\SSEResponse>
     */
    private function handleMatchedSSE(
        array $match,
        array &$mockedRequests,
        ?callable $onEvent,
        ?callable $onError
    ): PromiseInterface {
        $mock = $match['mock'];

        if (! $mock->isPersistent()) {
            array_splice($mockedRequests, $match['index'], 1);
        }

        if (! $mock->isSSE()) {
            throw new \RuntimeException(
                'Mock matched for SSE request but is not configured as SSE. ' .
                    'Use ->respondWithSSE() or ->sseInfiniteStream() or other SSE methods'
            );
        }

        return $this->responseFactory->createMockedSSE($mock, $onEvent, $onError);
    }

    /**
     * @param array<int|string, mixed> $curlOptions // <-- FIXED: Updated PHPDoc
     * @param list<MockedRequest> $mockedRequests
     * @param array<string, mixed> $globalSettings
     * @param mixed $reconnectConfig
     *
     * @return PromiseInterface<\Hibla\HttpClient\SSE\SSEResponse>
     */
    private function handleNoMatch(
        string $method,
        string $url,
        array $curlOptions,
        array $mockedRequests,
        array $globalSettings,
        ?callable $parentSSE,
        ?callable $onEvent,
        ?callable $onError,
        $reconnectConfig
    ): PromiseInterface {
        if ((bool)($globalSettings['strict_matching'] ?? true)) {
            throw UnexpectedRequestException::noMatchFound($method, $url, $curlOptions, $mockedRequests);
        }

        if (! (bool)($globalSettings['allow_passthrough'] ?? false)) {
            throw UnexpectedRequestException::noMatchFound($method, $url, $curlOptions, $mockedRequests);
        }

        if ($parentSSE === null) {
            throw new \RuntimeException('No parent SSE handler available');
        }

        /** @var PromiseInterface<\Hibla\HttpClient\SSE\SSEResponse> $result */
        $result = $parentSSE($url, $curlOptions, $onEvent, $onError, $reconnectConfig);

        return $result;
    }

    /**
     * @param array<int|string, mixed> $curlOptions // <-- FIXED: Updated PHPDoc
     * @param list<MockedRequest> $mockedRequests
     * @param array<string, mixed> $globalSettings
     * @param array{mock: MockedRequest, index: int}|null $initialMatch
     *
     * @return PromiseInterface<\Hibla\HttpClient\SSE\SSEResponse>
     */
    private function executeWithRetry(
        string $url,
        array $curlOptions,
        array &$mockedRequests,
        array $globalSettings,
        ?callable $onEvent,
        ?callable $onError,
        \Hibla\HttpClient\SSE\SSEReconnectConfig $reconnectConfig,
        ?callable $parentSSE,
        ?array $initialMatch = null,
        string $method = 'GET'
    ): PromiseInterface {
        $mockProvider = $this->createMockProvider($method, $url, $curlOptions, $mockedRequests, $initialMatch);

        $onReconnectCallback = $reconnectConfig->onReconnect;

        return $this->responseFactory->createRetryableMockedSSE(
            $reconnectConfig,
            $mockProvider,
            $onEvent,
            $onError,
            $onReconnectCallback
        );
    }

    /**
     * @param array<int|string, mixed> $curlOptions
     * @param list<MockedRequest> $mockedRequests
     * @param array{mock: MockedRequest, index: int}|null $initialMatch
     */
    private function createMockProvider(
        string $method,
        string $url,
        array $curlOptions,
        array &$mockedRequests,
        ?array $initialMatch = null
    ): callable {
        return function (int $attemptNumber, ?string $lastEventId = null) use (
            $method,
            $url,
            $curlOptions,
            &$mockedRequests,
            $initialMatch
        ): MockedRequest {
            $modifiedOptions = $this->addLastEventId($curlOptions, $lastEventId);

            if ($attemptNumber === 1 && $initialMatch !== null) {
                $mock = $initialMatch['mock'];
                $index = array_search($mock, $mockedRequests, true);

                if ($index === false) {
                    $match = $this->requestMatcher->findMatchingMock($mockedRequests, $method, $url, $modifiedOptions);
                    if ($match === null) {
                        throw new MockAssertionException("No SSE mock found for attempt #{$attemptNumber}: {$method} {$url}");
                    }
                    $mock = $match['mock'];
                    $index = $match['index'];
                }
            } else {
                $match = $this->requestMatcher->findMatchingMock($mockedRequests, $method, $url, $modifiedOptions);

                if ($match === null) {
                    throw new MockAssertionException(
                        "No SSE mock found for attempt #{$attemptNumber}: {$method} {$url}"
                    );
                }

                $mock = $match['mock'];
                $index = $match['index'];
            }

            $this->requestRecorder->recordRequest($method, $url, $modifiedOptions);

            if (! $mock->isPersistent()) {
                array_splice($mockedRequests, (int)$index, 1);
            }

            if (! $mock->isSSE()) {
                throw new \RuntimeException(
                    'Mock matched for SSE request but is not configured as SSE. ' .
                        'Use ->respondWithSSE() instead of ->respondWith() or ->respondJson()'
                );
            }

            return $mock;
        };
    }

    /**
     * @param array<int|string, mixed> $curlOptions
     *
     * @return array<int|string, mixed>
     */
    private function addLastEventId(array $curlOptions, ?string $lastEventId): array
    {
        if ($lastEventId === null) {
            return $curlOptions;
        }

        $headers = $curlOptions[CURLOPT_HTTPHEADER] ?? [];
        if (! \is_array($headers)) {
            $headers = [];
        }
        $headers[] = "Last-Event-ID: {$lastEventId}";
        $curlOptions[CURLOPT_HTTPHEADER] = $headers;

        return $curlOptions;
    }
}

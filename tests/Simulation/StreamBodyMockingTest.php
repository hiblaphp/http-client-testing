<?php

declare(strict_types=1);

namespace Tests\Simulation;

use Hibla\EventLoop\Loop;
use Hibla\HttpClient\Http;
use Hibla\HttpClient\SSE\SSEEvent;
use Hibla\Stream\ThroughStream;

use function Hibla\await;

beforeEach(function () {
    Http::startTesting();
});

afterEach(function () {
    Http::stopTesting();
});

describe('Async Stream Body Mocking', function () {

    it('buffers an asynchronous body stream so that ->expectBody() can match it', function () {
        Http::mock('POST')
            ->url('https://api.example.com/upload')
            ->expectBody('*chunk 2*')
            ->respondJson(['success' => true])
            ->register()
        ;

        $stream = new ThroughStream();

        Loop::addTimer(0.05, fn () => $stream->write('chunk 1, '));
        Loop::addTimer(0.10, function () use ($stream) {
            $stream->write('chunk 2');
            $stream->end();
        });

        $response = await(
            Http::client()
                ->body($stream)
                ->post('https://api.example.com/upload')
        );

        expect($response->status())->toBe(200)
            ->and($response->json('success'))->toBeTrue()
        ;
    });

    it('records the streamed body so it can be asserted later', function () {
        Http::mock('POST')
            ->url('https://api.example.com/upload')
            ->respondWithStatus(201)
            ->register()
        ;

        $stream = new ThroughStream();

        Loop::addTimer(0.01, function () use ($stream) {
            $stream->write('{"user_id": 99}');
            $stream->end();
        });

        await(
            Http::client()
                ->body($stream)
                ->post('https://api.example.com/upload')
        );

        Http::assertRequestWithBody('POST', 'https://api.example.com/upload', '{"user_id": 99}');
        Http::assertRequestIsJson('POST', 'https://api.example.com/upload');
        Http::assertRequestJsonContains('POST', 'https://api.example.com/upload', ['user_id' => 99]);
    });

    it('supports POSTing a readable stream body to an SSE mock connection', function () {
        // 1. Mock an SSE endpoint that only matches a POST request with specific body content
        Http::mock('POST')
            ->url('https://api.example.com/sse-stream')
            ->expectBody('*stream_active*')
            ->respondWithSSE([
                ['event' => 'acknowledged', 'data' => '{"received":true}', 'id' => '1'],
            ])
            ->register()
        ;

        $stream = new ThroughStream();

        // Feed the request body stream asynchronously
        Loop::addTimer(0.05, fn () => $stream->write('payload_'));
        Loop::addTimer(0.10, function () use ($stream) {
            $stream->write('stream_active');
            $stream->end();
        });

        $events = [];

        // 2. Open an SSE connection, passing the stream as the request body and explicitly setting the method to POST
        $promise = Http::client()
            ->withMethod('POST') // Instruct the client to POST the stream instead of defaulting to GET
            ->body($stream)
            ->sse('https://api.example.com/sse-stream')
            ->onEvent(function (SSEEvent $event) use (&$events) {
                $events[] = $event;
            })
            ->connect()
        ;

        await($promise);

        // 3. Verify that the client received the SSE events
        expect($events)->toHaveCount(1)
            ->and($events[0]->event)->toBe('acknowledged')
            ->and($events[0]->data)->toBe('{"received":true}')
        ;

        // 4. Assertions on the intercepted stream body & headers
        Http::assertRequestMade('POST', 'https://api.example.com/sse-stream');
        Http::assertRequestWithBody('POST', 'https://api.example.com/sse-stream', 'payload_stream_active');
        Http::assertSSEConnectionMade('https://api.example.com/sse-stream');
    });

});

<?php declare(strict_types=1);

namespace Tests\Fixtures;

use Nyholm\Psr7\Factory\Psr17Factory;
use Piccolo\Http\Exception\NotFoundException;
use Piccolo\Http\Handler;
use Piccolo\OpenTelemetry\Tracing;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Logs, traces its own work and calls a service: the telemetry of a request with children.
 */
final class HelloHandler extends Handler
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Tracing $tracing,
        private readonly ClientInterface $client
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->logger->info('Saying hello to {name}', ['name' => 'Alice', 'tags' => ['a', 'b']]);

        $greeting = $this->tracing->span('greeting.build', fn () => 'Hello Alice', ['greeting.language' => 'en']);
        $this->client->sendRequest(new Psr17Factory()->createRequest('GET', 'https://user:secret@api.example.com:8443/notify?token=abc'));

        return $this->text($greeting);
    }
}

final class BoomHandler extends Handler
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new RuntimeException('Boom');
    }
}

final class MissingHandler extends Handler
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new NotFoundException('No such thing');
    }
}

final class PostHandler extends Handler
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json(['id' => $request->getAttribute('id')]);
    }
}

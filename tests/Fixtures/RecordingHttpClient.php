<?php declare(strict_types=1);

namespace Tests\Fixtures;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestInterface, ResponseInterface};
use RuntimeException;

/**
 * A PSR-18 client answering with the given status (or failing with 0), keeping the requests it sent.
 */
final class RecordingHttpClient implements ClientInterface
{

    /** @var list<RequestInterface> */
    public array $requests = [];

    public function __construct(
        private readonly int $status = 200
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->status === 0) {
            throw new RuntimeException('Connection refused');
        }

        return new Response($this->status, ['Content-Type' => 'application/json'], '{"ok":true}');
    }
}

<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\Http;

use OpenTelemetry\Context\Propagation\{PropagationGetterInterface, PropagationSetterInterface};
use Psr\Http\Message\MessageInterface;

/**
 * Reads the trace context (traceparent, tracestate) from the headers of a PSR-7 message, and writes it to them.
 *
 * @internal
 */
final class RequestHeaders implements PropagationGetterInterface, PropagationSetterInterface
{

    /**
     * @return list<string>
     */
    public function keys(mixed $carrier): array
    {
        return $carrier instanceof MessageInterface ? array_map(strval(...), array_keys($carrier->getHeaders())) : [];
    }

    public function get(mixed $carrier, string $key): ?string
    {
        return $carrier instanceof MessageInterface && $carrier->hasHeader($key) ? $carrier->getHeaderLine($key) : null;
    }

    /**
     * The message being immutable, the carrier is replaced by a copy with the header.
     */
    public function set(mixed &$carrier, string $key, string $value): void
    {
        if ($carrier instanceof MessageInterface) {
            $carrier = $carrier->withHeader($key, $value);
        }
    }
}

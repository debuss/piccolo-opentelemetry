<?php declare(strict_types=1);

/*
 * Checked by PHPStan only (composer analyse): the type of the result of a traced callback.
 */

use Piccolo\OpenTelemetry\Tracing;

use function PHPStan\Testing\assertType;

function tracingTypes(Tracing $tracing): void
{
    assertType(DateTimeImmutable::class, $tracing->span('now', static fn (): DateTimeImmutable => new DateTimeImmutable()));
}

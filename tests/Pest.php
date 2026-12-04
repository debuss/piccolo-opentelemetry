<?php declare(strict_types=1);

require_once __DIR__ . '/Fixtures/Handlers.php';

use Piccolo\Paths;
use Piccolo\Testing\TestClient;
use Tests\Fixtures\MemoryTelemetry;

/**
 * A client of the fixture application, with a new telemetry exported in memory.
 */
function telemetryClient(?MemoryTelemetry $telemetry = null): TestClient
{
    MemoryTelemetry::$current = $telemetry ?? new MemoryTelemetry();

    return new TestClient(__DIR__ . '/Fixtures/app');
}

function memory(): MemoryTelemetry
{
    return MemoryTelemetry::$current ?? throw new LogicException('No telemetry: create the client first');
}

afterEach(function () {
    MemoryTelemetry::$current = null;
    Paths::setCurrent(new Paths(dirname(__DIR__)));
});

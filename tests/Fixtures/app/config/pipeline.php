<?php declare(strict_types=1);

use Laminas\Stratigility\Handler\NotFoundHandler;
use Laminas\Stratigility\Middleware\ErrorHandler;
use Mezzio\ProblemDetails\ProblemDetailsMiddleware;
use Mezzio\Router\Middleware\{DispatchMiddleware, MethodNotAllowedMiddleware, RouteMiddleware};
use Piccolo\Application;
use Piccolo\Middleware\RequestIdMiddleware;
use Piccolo\OpenTelemetry\Http\{RouteSpanMiddleware, TracingMiddleware};

return static function (Application $app): void {
    $app->pipe(TracingMiddleware::class);
    $app->pipe(RequestIdMiddleware::class);
    $app->pipe(ErrorHandler::class);
    $app->pipe('/api', ProblemDetailsMiddleware::class);
    $app->pipe(RouteMiddleware::class);
    $app->pipe(RouteSpanMiddleware::class);
    $app->pipe(MethodNotAllowedMiddleware::class);
    $app->pipe(DispatchMiddleware::class);
    $app->pipe(NotFoundHandler::class);
};

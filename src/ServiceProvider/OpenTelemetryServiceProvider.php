<?php declare(strict_types=1);

namespace Piccolo\OpenTelemetry\ServiceProvider;

use Borsch\Config\Config;
use Laminas\Stratigility\Middleware\ErrorHandler;
use Mezzio\ProblemDetails\ProblemDetailsMiddleware;
use Monolog\{Level, Logger};
use Piccolo\Container\{ContainerBuilder, ServiceProvider};
use Piccolo\Environment;
use Piccolo\OpenTelemetry\Database\ProcedureInterceptor;
use Piccolo\OpenTelemetry\Http\{ErrorListener, RouteSpanMiddleware, TracingMiddleware};
use Piccolo\OpenTelemetry\Log\{OpenTelemetryHandler, TraceContextProcessor};
use Piccolo\OpenTelemetry\{Telemetry, TelemetryConfig, Tracing};
use Psr\Container\ContainerInterface;
use StoredProcedures\SqlConnection;

/**
 * OpenTelemetry Service Provider
 *
 * Registered in config/container.php: $builder->addProvider(new OpenTelemetryServiceProvider());
 * Configured with the standard OTEL_* variables (see TelemetryConfig): disabled without OTEL_EXPORTER_OTLP_ENDPOINT.
 *
 * - Telemetry (singleton): the tracer, meter and logger, exported by batch after the responses of a worker;
 * - TracingMiddleware and RouteSpanMiddleware (singletons): to pipe in config/pipeline.php, first and right after the
 *   RouteMiddleware;
 * - ErrorListener: attached to the ErrorHandler and to the ProblemDetailsMiddleware, to record their exceptions;
 * - the logs: sent to the collector (OpenTelemetryHandler, at the level of LOG_LEVEL) and related to their trace
 *   (TraceContextProcessor adds `trace_id` and `span_id` to the other handlers);
 * - the stored procedures of debuss-a/piccolo-database, when installed: traced by the ProcedureInterceptor;
 * - Tracing (singleton): to trace the work of the application.
 *
 * The HTTP calls are traced by the TracingHttpClient, decorating the PSR-18 client registered in config/container.php.
 */
class OpenTelemetryServiceProvider implements ServiceProvider
{

    public function register(ContainerBuilder $builder): void
    {
        $builder->singleton(
            TelemetryConfig::class,
            static fn (Config $config, Environment $environment): TelemetryConfig =>
                TelemetryConfig::fromConfig($config, $environment->value)
        );
        $builder->singleton(
            Telemetry::class,
            static fn (TelemetryConfig $config): Telemetry => Telemetry::create($config)
        );

        $builder->singleton(Tracing::class);
        $builder->singleton(TracingMiddleware::class);
        $builder->singleton(RouteSpanMiddleware::class);
        $builder->singleton(ErrorListener::class);
        $builder->singleton(TraceContextProcessor::class);
        $builder->singleton(
            OpenTelemetryHandler::class,
            static fn (Telemetry $telemetry, Config $config, Environment $environment): OpenTelemetryHandler =>
                new OpenTelemetryHandler($telemetry, self::level($config, $environment))
        );

        $builder->inflect(
            ErrorHandler::class,
            static fn (ErrorHandler $handler, ContainerInterface $container) =>
                $handler->attachListener($container->get(ErrorListener::class))
        );
        $builder->inflect(
            ProblemDetailsMiddleware::class,
            static fn (ProblemDetailsMiddleware $middleware, ContainerInterface $container) =>
                $middleware->attachListener($container->get(ErrorListener::class))
        );

        $builder->inflect(
            Logger::class,
            static function (Logger $logger, ContainerInterface $container): void {
                $logger->pushProcessor($container->get(TraceContextProcessor::class));

                if ($container->get(Telemetry::class)->enabled()) {
                    $logger->pushHandler($container->get(OpenTelemetryHandler::class));
                }
            }
        );

        if (class_exists(SqlConnection::class)) {
            $builder->singleton(ProcedureInterceptor::class);
            $builder->inflect(
                SqlConnection::class,
                static fn (SqlConnection $connection, ContainerInterface $container) =>
                    $connection->addInterceptor($container->get(ProcedureInterceptor::class)->__invoke(...))
            );
        }
    }

    /**
     * The level of LOG_LEVEL, as the logger of the framework: info in production, debug otherwise by default.
     */
    private static function level(Config $config, Environment $environment): Level
    {
        $name = $config->getOrDefault('LOG_LEVEL', $environment->isProduction() ? 'info' : 'debug');
        $name = is_string($name) ? strtoupper(trim($name)) : '';

        return in_array($name, Level::NAMES, true) ? Level::fromName($name) : Level::Debug;
    }
}

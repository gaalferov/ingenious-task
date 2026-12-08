<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Invoices\Application\Ports\InvoiceNotifier;
use Modules\Invoices\Domain\Exceptions\InvalidInvoiceData;
use Modules\Invoices\Domain\Exceptions\InvalidStatusTransition;
use Modules\Invoices\Domain\Exceptions\InvoiceCannotBeSent;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Infrastructure\Console\ReportStuckInvoicesCommand;
use Modules\Invoices\Infrastructure\Listeners\MarkInvoiceDeliveredListener;
use Modules\Invoices\Infrastructure\Notifications\NotificationsInvoiceNotifier;
use Modules\Invoices\Infrastructure\Persistence\EloquentInvoiceRepository;
use Modules\Notifications\Api\Events\WebhookDeliveredEvent;
use Symfony\Component\HttpFoundation\Response;

/**
 * Not deferred on purpose: a deferred provider boots only when one of its services is
 * resolved, so the module's migrations, routes and delivery listener would never be loaded.
 */
final class InvoicesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(InvoiceRepository::class, EloquentInvoiceRepository::class);
        $this->app->bind(InvoiceNotifier::class, NotificationsInvoiceNotifier::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->bindRouteParameters();
        $this->loadRoutesFrom(__DIR__.'/../../Presentation/routes.php');
        $this->mapDomainExceptions();

        Event::listen(WebhookDeliveredEvent::class, MarkInvoiceDeliveredListener::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ReportStuckInvoicesCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('invoices:report-stuck')->hourly();
            });
        }
    }

    /**
     * `{invoiceId}` reaches the controllers as an InvoiceId. Registered here, not in the routes
     * file: with `route:cache` the routes file does not run, the provider does. The routes accept
     * only a UUID (`whereUuid`), so the value object cannot reject the value.
     */
    private function bindRouteParameters(): void
    {
        Route::bind('invoiceId', static fn (string $value): InvoiceId => InvoiceId::fromString($value));
    }

    /**
     * The domain knows nothing about HTTP, and the module does not edit the global
     * bootstrap: it maps its own exceptions here. They are client errors, not failures,
     * so they are not reported to the log.
     */
    private function mapDomainExceptions(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if (! $handler instanceof Handler) {
                return;
            }

            $handler->dontReport([InvalidInvoiceData::class, InvoiceNotFound::class, InvalidStatusTransition::class, InvoiceCannotBeSent::class]);

            $handler->renderable(static fn (InvalidInvoiceData $e): JsonResponse => new JsonResponse(
                ['message' => $e->getMessage()],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ));

            $handler->renderable(static fn (InvoiceNotFound $e): JsonResponse => new JsonResponse(
                ['message' => $e->getMessage()],
                Response::HTTP_NOT_FOUND,
            ));

            $handler->renderable(static fn (InvalidStatusTransition $e): JsonResponse => new JsonResponse(
                ['message' => $e->getMessage()],
                Response::HTTP_CONFLICT,
            ));

            $handler->renderable(static fn (InvoiceCannotBeSent $e): JsonResponse => new JsonResponse(
                ['message' => $e->getMessage()],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ));
        });
    }
}

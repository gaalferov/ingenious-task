<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Application;

use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Modules\Invoices\Application\Jobs\NotifyCustomer;
use Modules\Invoices\Application\Ports\InvoiceNotifier;
use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Shared\Outbox\RedeliverOutboxCommand;
use Tests\TestCase;

final class NotifyCustomerTest extends TestCase
{
    private RecordingInvoiceNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->notifier = new RecordingInvoiceNotifier;
        $this->app->instance(InvoiceNotifier::class, $this->notifier);
    }

    public function testNotifiesTheCustomerOfASendingInvoice(): void
    {
        $id = $this->storeInvoice(InvoiceStatus::Sending);

        $this->handle($id);

        self::assertSame([$id], $this->notifier->notified);
    }

    #[DataProvider('statusesOtherThanSending')]
    public function testSkipsAnInvoiceThatIsNotSending(InvoiceStatus $status): void
    {
        $this->handle($this->storeInvoice($status));

        self::assertSame([], $this->notifier->notified);
    }

    /** @return iterable<string, array{InvoiceStatus}> */
    public static function statusesOtherThanSending(): iterable
    {
        yield 'draft' => [InvoiceStatus::Draft];
        yield 'sent-to-client' => [InvoiceStatus::SentToClient];
    }

    public function testUnknownInvoiceIsLoggedAndSkipped(): void
    {
        $log = Log::spy();

        $this->handle('0193b5c2-7c1a-7000-8000-00000000000a');

        self::assertSame([], $this->notifier->notified);
        $log->shouldHaveReceived('warning')->once();
    }

    public function testFailedLogsTheInvoiceId(): void
    {
        $log = Log::spy();
        $id = '0193b5c2-7c1a-7000-8000-00000000000a';

        new NotifyCustomer($id)->failed(new RuntimeException('The provider is down.'));

        $log->shouldHaveReceived('error')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => ($context['invoice_id'] ?? null) === $id);
    }

    public function testIsQueuedOnTheInvoicesQueue(): void
    {
        Queue::fake();

        NotifyCustomer::dispatch('0193b5c2-7c1a-7000-8000-00000000000a');

        Queue::assertPushedOn('invoices', NotifyCustomer::class);
    }

    /** `outbox:redeliver` publishes a job again once it was published this long ago and never handled. */
    public function testRetryWindowEndsBeforeTheOutboxRedeliversTheJob(): void
    {
        $class = new ReflectionClass(NotifyCustomer::class);
        $tries = $class->getAttributes(Tries::class)[0]->newInstance()->tries;
        $delays = array_map(intval(...), (array) $class->getAttributes(Backoff::class)[0]->newInstance()->backoff);
        $timeout = $class->getAttributes(Timeout::class)[0]->newInstance()->timeout;

        $window = $tries * $timeout;
        for ($retry = 0; $retry < $tries - 1; $retry++) {
            $window += $delays[min($retry, count($delays) - 1)];
        }

        $after = $this->app->make(RedeliverOutboxCommand::class)->getDefinition()->getOption('after')->getDefault();
        self::assertIsString($after);
        self::assertSame(41_100, $window);
        self::assertLessThan((int) $after * 3600, $window);
    }

    private function handle(string $id): void
    {
        $this->app->call([new NotifyCustomer($id), 'handle']);
    }

    private function storeInvoice(InvoiceStatus $status): string
    {
        $invoices = $this->app->make(InvoiceRepository::class);
        $id = $invoices->nextIdentity();

        $invoices->add(Invoice::reconstitute(
            $id,
            new Customer(new Name('Jane Doe'), new Email('jane@example.com')),
            $status,
            [new ProductLine(new Name('Hosting'), new Quantity(1), new UnitPrice(100))],
        ));

        return $id->value;
    }
}

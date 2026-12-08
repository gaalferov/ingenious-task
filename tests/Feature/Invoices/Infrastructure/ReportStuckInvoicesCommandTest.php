<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Infrastructure;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
use Tests\TestCase;

final class ReportStuckInvoicesCommandTest extends TestCase
{
    public function testReportsOnlyInvoicesSendingForLongerThanTheThreshold(): void
    {
        $log = Log::spy();
        $stuck = $this->invoice(InvoiceStatus::Sending, hoursAgo: 25);
        $this->invoice(InvoiceStatus::Sending, hoursAgo: 1);
        $this->invoice(InvoiceStatus::Draft, hoursAgo: 25);
        $this->invoice(InvoiceStatus::SentToClient, hoursAgo: 25);

        self::assertSame(0, Artisan::call('invoices:report-stuck'));

        self::assertStringContainsString('1 invoice(s) stuck in sending.', Artisan::output());
        $log->shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['ids'] === [$stuck],
        );
    }

    public function testReportsNothingWhenNoInvoiceIsStuck(): void
    {
        $log = Log::spy();
        $this->invoice(InvoiceStatus::Sending, hoursAgo: 1);

        self::assertSame(0, Artisan::call('invoices:report-stuck'));

        self::assertStringContainsString('0 invoice(s) stuck in sending.', Artisan::output());
        $log->shouldNotHaveReceived('error');
    }

    public function testAfterOptionSetsTheThreshold(): void
    {
        $log = Log::spy();
        $this->invoice(InvoiceStatus::Sending, hoursAgo: 2);

        self::assertSame(0, Artisan::call('invoices:report-stuck', ['--after' => '1']));

        $log->shouldHaveReceived('error')->once();
    }

    #[DataProvider('invalidThresholds')]
    public function testInvalidAfterIsRejected(string $after): void
    {
        self::assertSame(2, Artisan::call('invoices:report-stuck', ['--after' => $after]));

        self::assertStringContainsString('positive integer', Artisan::output());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidThresholds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
    }

    public function testReportIsScheduledHourly(): void
    {
        $this->app->make(ConsoleKernel::class)->bootstrap();

        $reports = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'invoices:report-stuck'),
        ));

        self::assertCount(1, $reports);
        self::assertSame('0 * * * *', $reports[0]->expression);
    }

    private function invoice(InvoiceStatus $status, int $hoursAgo): string
    {
        $invoices = $this->app->make(InvoiceRepository::class);
        $id = $invoices->nextIdentity();
        $invoices->add(Invoice::draft(
            $id,
            new Customer(new Name('Jane Doe'), new Email('jane@example.com')),
            [new ProductLine(new Name('Hosting'), new Quantity(1), new UnitPrice(100))],
        ));
        DB::table('invoices')->where('id', $id->value)->update([
            'status' => $status->value,
            'updated_at' => now()->subHours($hoursAgo),
        ]);

        return $id->value;
    }
}

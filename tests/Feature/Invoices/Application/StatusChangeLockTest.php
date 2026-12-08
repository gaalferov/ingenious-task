<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Application;

use Illuminate\Support\Facades\DB;
use Modules\Invoices\Application\Actions\MarkInvoiceSentToClientAction;
use Modules\Invoices\Application\Actions\SendInvoiceAction;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use Tests\TestCase;

/**
 * Both status changes read the invoice with a row lock, so a concurrent change waits for them. That
 * the lock really blocks a second session is pinned in EloquentInvoiceRepositoryTest.
 */
final class StatusChangeLockTest extends TestCase
{
    public function testSendLocksTheInvoiceRow(): void
    {
        $id = $this->draft();

        DB::enableQueryLog();
        ($this->app->make(SendInvoiceAction::class))($id);

        self::assertTrue($this->invoiceRowWasLocked());
    }

    public function testMarkingDeliveredLocksTheInvoiceRow(): void
    {
        $id = $this->draft();
        ($this->app->make(SendInvoiceAction::class))($id);

        DB::enableQueryLog();
        ($this->app->make(MarkInvoiceSentToClientAction::class))($id);

        self::assertTrue($this->invoiceRowWasLocked());
    }

    private function draft(): InvoiceId
    {
        $invoices = $this->app->make(InvoiceRepository::class);
        $id = $invoices->nextIdentity();
        $invoices->add(Invoice::draft(
            $id,
            new Customer(new Name('Jane Doe'), new Email('jane@example.com')),
            [new ProductLine(new Name('Hosting'), new Quantity(1), new UnitPrice(100))],
        ));

        return $id;
    }

    private function invoiceRowWasLocked(): bool
    {
        foreach (DB::getQueryLog() as $entry) {
            if (str_contains($entry['query'], 'from "invoices"') && str_contains($entry['query'], 'for update')) {
                return true;
            }
        }

        return false;
    }
}

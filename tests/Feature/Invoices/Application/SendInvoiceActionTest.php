<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Application;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Modules\Invoices\Application\Actions\SendInvoiceAction;
use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceRepository;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use Tests\TestCase;

/** The action keeps the status and the outbox row together on its own, without the HTTP middleware's transaction. */
final class SendInvoiceActionTest extends TestCase
{
    public function testFailedOutboxInsertRollsBackTheStatus(): void
    {
        $invoices = $this->app->make(InvoiceRepository::class);
        $id = $invoices->nextIdentity();
        $invoices->add(Invoice::draft(
            $id,
            new Customer(new Name('Jane Doe'), new Email('jane@example.com')),
            [new ProductLine(new Name('Hosting'), new Quantity(1), new UnitPrice(100))],
        ));
        Schema::drop('outbox_messages');

        try {
            ($this->app->make(SendInvoiceAction::class))($id);
            self::fail('The send succeeded without an outbox table.');
        } catch (QueryException) {
        }

        self::assertSame(InvoiceStatus::Draft, $invoices->get($id)->status());
    }
}

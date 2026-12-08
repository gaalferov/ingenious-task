<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices\Infrastructure;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Domain\Exceptions\InvoiceNotFound;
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

final class EloquentInvoiceRepositoryTest extends TestCase
{
    private InvoiceRepository $invoices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->invoices = $this->app->make(InvoiceRepository::class);
    }

    /**
     * A second connection plays the concurrent request. The row is committed through it, because
     * RefreshDatabase keeps the test's own writes in an open transaction no other session can see.
     */
    public function testGetForUpdateLocksTheRowUntilTheTransactionEnds(): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.concurrent' => config("database.connections.{$default}")]);
        $concurrent = DB::connection('concurrent');
        $id = Str::uuid7()->toString();
        $concurrent->table('invoices')->insert([
            'id' => $id, 'customer_name' => 'Jane Doe', 'customer_email' => 'jane@example.com',
            'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->beforeApplicationDestroyed(static fn () => $concurrent->table('invoices')->where('id', $id)->delete());

        $this->invoices->getForUpdate(InvoiceId::fromString($id));

        $concurrent->statement("SET lock_timeout = '200ms'");
        try {
            $concurrent->select('SELECT id FROM invoices WHERE id = ? FOR UPDATE', [$id]);
            self::fail('The concurrent session got the row lock.');
        } catch (QueryException $e) {
            self::assertSame('55P03', $e->getCode(), 'lock_not_available');
        }
        $concurrent->statement('SET lock_timeout = 0');
    }

    public function testAddedInvoiceIsReturnedWithProductLinesInOrder(): void
    {
        $id = $this->invoices->nextIdentity();
        $this->invoices->add(Invoice::draft($id, $this->customer(), [
            $this->line('Hosting', 2, 1500),
            $this->line('Domain', 1, 500),
            $this->line('Support', 3, 100),
        ]));

        $loaded = $this->invoices->get($id);

        self::assertSame($id->value, $loaded->id()->value);
        self::assertSame(InvoiceStatus::Draft, $loaded->status());
        self::assertSame('Jane Doe', $loaded->customer()->name->value);
        self::assertSame('jane@example.com', $loaded->customer()->email->value);
        self::assertSame(['Hosting', 'Domain', 'Support'], array_map(
            static fn (ProductLine $line): string => $line->productName->value,
            $loaded->productLines(),
        ));
        self::assertSame(3800, $loaded->totalPrice()->amount);
        $this->assertDatabaseHas('invoice_product_lines', [
            'invoice_id' => $id->value,
            'name' => 'Support',
            'position' => 2,
        ]);
    }

    public function testInvoiceWithoutProductLinesRoundTrips(): void
    {
        $id = $this->invoices->nextIdentity();
        $this->invoices->add(Invoice::draft($id, $this->customer(), []));

        $loaded = $this->invoices->get($id);

        self::assertSame([], $loaded->productLines());
        self::assertSame(0, $loaded->totalPrice()->amount);
    }

    public function testGetOfUnknownInvoiceThrowsNotFound(): void
    {
        $this->expectException(InvoiceNotFound::class);

        $this->invoices->get(InvoiceId::fromString('0193b5c2-7c1a-7000-8000-00000000000a'));
    }

    public function testSavePersistsTheNewStatus(): void
    {
        $id = $this->invoices->nextIdentity();
        $this->invoices->add(Invoice::draft($id, $this->customer(), [$this->line('Hosting', 1, 100)]));

        DB::transaction(function () use ($id): void {
            $invoice = $this->invoices->getForUpdate($id);
            $invoice->send();
            $this->invoices->save($invoice);
        });

        self::assertSame(InvoiceStatus::Sending, $this->invoices->get($id)->status());
    }

    public function testGetForUpdateReturnsTheInvoiceWithItsLines(): void
    {
        $id = $this->invoices->nextIdentity();
        $this->invoices->add(Invoice::draft($id, $this->customer(), [$this->line('Hosting', 2, 1500)]));

        $loaded = DB::transaction(fn (): Invoice => $this->invoices->getForUpdate($id));

        self::assertSame('jane@example.com', $loaded->customer()->email->value);
        self::assertSame(3000, $loaded->totalPrice()->amount);
    }

    public function testGetForUpdateOfUnknownInvoiceThrowsNotFound(): void
    {
        $this->expectException(InvoiceNotFound::class);

        DB::transaction(fn (): Invoice => $this->invoices->getForUpdate(InvoiceId::fromString('0193b5c2-7c1a-7000-8000-00000000000a')));
    }

    public function testNextIdentityReturnsDistinctUuidV7Values(): void
    {
        $first = $this->invoices->nextIdentity();
        $second = $this->invoices->nextIdentity();

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', $first->value);
        self::assertNotSame($first->value, $second->value);
    }

    private function customer(): Customer
    {
        return new Customer(new Name('Jane Doe'), new Email('jane@example.com'));
    }

    private function line(string $name, int $quantity, int $unitPrice): ProductLine
    {
        return new ProductLine(new Name($name), new Quantity($quantity), new UnitPrice($unitPrice));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Invoices\Infrastructure;

use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\ProductLine;
use Modules\Invoices\Domain\ValueObjects\Customer;
use Modules\Invoices\Domain\ValueObjects\Email;
use Modules\Invoices\Domain\ValueObjects\InvoiceId;
use Modules\Invoices\Domain\ValueObjects\Name;
use Modules\Invoices\Domain\ValueObjects\Quantity;
use Modules\Invoices\Domain\ValueObjects\UnitPrice;
use Modules\Invoices\Infrastructure\Notifications\NotificationsInvoiceNotifier;
use Modules\Notifications\Api\Data\NotifyData;
use Modules\Notifications\Api\NotificationFacadeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotificationsInvoiceNotifierTest extends TestCase
{
    private const string ID = '0193b5c2-7c1a-7000-8000-00000000000a';

    public function testSendsTheInvoiceToTheCustomerWithTheInvoiceIdAsReference(): void
    {
        $data = $this->notify(1500);

        self::assertSame(self::ID, $data->resourceId->toString());
        self::assertSame('jane@example.com', $data->toEmail);
        self::assertSame('Invoice '.self::ID, $data->subject);
        self::assertStringContainsString('Jane Doe', $data->message);
        self::assertStringContainsString(self::ID, $data->message);
    }

    #[DataProvider('totals')]
    public function testMessageShowsTheTotalInMajorUnits(int $unitPrice, string $total): void
    {
        self::assertStringContainsString("Total: {$total}.", $this->notify($unitPrice)->message);
    }

    /** @return iterable<string, array{int, string}> */
    public static function totals(): iterable
    {
        yield 'whole' => [3500, '35.00'];
        yield 'cents only' => [5, '0.05'];
        yield 'large' => [123_456, '1234.56'];
    }

    private function notify(int $unitPrice): NotifyData
    {
        $facade = new class implements NotificationFacadeInterface
        {
            public ?NotifyData $sent = null;

            public function notify(NotifyData $data): void
            {
                $this->sent = $data;
            }
        };

        new NotificationsInvoiceNotifier($facade)->notifyCustomer(Invoice::draft(
            InvoiceId::fromString(self::ID),
            new Customer(new Name('Jane Doe'), new Email('jane@example.com')),
            [new ProductLine(new Name('Hosting'), new Quantity(1), new UnitPrice($unitPrice))],
        ));

        self::assertNotNull($facade->sent);

        return $facade->sent;
    }
}

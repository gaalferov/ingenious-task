<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Outbox;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shared\Outbox\Outbox;
use Shared\Outbox\OutboxMessage;
use Tests\TestCase;

final class RelayOutboxCommandTest extends TestCase
{
    public function testRelayDispatchesUnpublishedMessagesInOrderAndMarksThem(): void
    {
        Bus::fake();
        $this->outbox()->add(new FakeOutboxJob('first'));
        $this->outbox()->add(new FakeOutboxJob('second'));

        self::assertSame(0, Artisan::call('outbox:relay'));

        self::assertSame(['first', 'second'], Bus::dispatched(FakeOutboxJob::class)->pluck('value')->all());
        self::assertSame(0, OutboxMessage::query()->whereNull('published_at')->count());
    }

    public function testRelayReportsHowManyMessagesItPublished(): void
    {
        Bus::fake();
        $this->outbox()->add(new FakeOutboxJob('first'));
        $this->outbox()->add(new FakeOutboxJob('second'));

        self::assertSame(0, Artisan::call('outbox:relay'));
        self::assertStringContainsString('Published 2 outbox message(s).', Artisan::output());
    }

    public function testRelayIsScheduledEveryFiveSecondsWithAShortOverlapLock(): void
    {
        $this->app->make(ConsoleKernel::class)->bootstrap();

        $relays = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'outbox:relay'),
        ));

        self::assertCount(1, $relays);
        self::assertSame(5, $relays[0]->repeatSeconds);
        self::assertTrue($relays[0]->withoutOverlapping);
        self::assertSame(1, $relays[0]->expiresAt);
    }

    public function testTamperedPayloadIsNotPublished(): void
    {
        Bus::fake();
        $this->outbox()->add(new FakeOutboxJob('first'));
        OutboxMessage::query()->update(['payload' => serialize(new FakeOutboxJob('forged'))]);

        self::assertSame(1, Artisan::call('outbox:relay'));

        Bus::assertNotDispatched(FakeOutboxJob::class);
        self::assertNull(OutboxMessage::query()->sole()->published_at);
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidLimitIsRejected(string $limit): void
    {
        Bus::fake();
        $this->outbox()->add(new FakeOutboxJob('first'));

        self::assertSame(2, Artisan::call('outbox:relay', ['--limit' => $limit]));

        self::assertStringContainsString('positive integer', Artisan::output());
        Bus::assertNotDispatched(FakeOutboxJob::class);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
    }

    public function testRelaySkipsPublishedMessages(): void
    {
        Bus::fake();
        $this->outbox()->add(new FakeOutboxJob('first'));
        OutboxMessage::query()->update(['published_at' => now()]);

        self::assertSame(0, Artisan::call('outbox:relay'));

        Bus::assertNotDispatched(FakeOutboxJob::class);
    }

    public function testFailedDispatchLeavesTheMessageUnpublished(): void
    {
        $this->outbox()->add(new FakeOutboxJob('first'));
        $this->mock(Dispatcher::class, static function (MockInterface $mock): void {
            $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));
        });

        self::assertSame(1, Artisan::call('outbox:relay'));
        self::assertStringContainsString('The queue is down.', Artisan::output());

        self::assertNull(OutboxMessage::query()->sole()->published_at);
    }

    public function testFailureKeepsMessagesPublishedBeforeIt(): void
    {
        $this->outbox()->add(new FakeOutboxJob('first'));
        $this->outbox()->add(new FakeOutboxJob('second'));
        $this->mock(Dispatcher::class, static function (MockInterface $mock): void {
            $mock->shouldReceive('dispatch')->once()->andReturnNull();
            $mock->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('The queue is down.'));
        });

        self::assertSame(1, Artisan::call('outbox:relay'));

        self::assertSame(1, OutboxMessage::query()->whereNotNull('published_at')->count());
        self::assertSame(1, OutboxMessage::query()->whereNull('published_at')->count());
    }

    public function testPruneRemovesOnlyOldPublishedMessages(): void
    {
        $this->outbox()->add(new FakeOutboxJob('old published'));
        $this->outbox()->add(new FakeOutboxJob('fresh published'));
        $this->outbox()->add(new FakeOutboxJob('old unpublished'));
        [$oldPublished, $freshPublished, $oldUnpublished] = OutboxMessage::query()->orderBy('id')->pluck('id')->all();
        OutboxMessage::query()->whereKey($oldPublished)->update(['published_at' => now()->subDays(8)]);
        OutboxMessage::query()->whereKey($freshPublished)->update(['published_at' => now()]);
        OutboxMessage::query()->whereKey($oldUnpublished)->update(['created_at' => now()->subDays(8)]);

        self::assertSame(0, Artisan::call('model:prune', ['--model' => [OutboxMessage::class]]));

        self::assertSame([$freshPublished, $oldUnpublished], OutboxMessage::query()->orderBy('id')->pluck('id')->all());
    }

    private function outbox(): Outbox
    {
        return $this->app->make(Outbox::class);
    }
}

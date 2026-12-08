<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Outbox;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Shared\Outbox\Outbox;
use Shared\Outbox\OutboxMessage;
use Tests\TestCase;

final class RedeliverOutboxCommandTest extends TestCase
{
    public function testRedeliverResetsOnlyLostMessages(): void
    {
        Bus::fake();
        $ids = $this->messagesInEveryState();

        self::assertSame(0, Artisan::call('outbox:redeliver'));

        $output = Artisan::output();
        self::assertStringContainsString('Redelivering 1 outbox message(s).', $output);
        self::assertStringContainsString('1 outbox message(s) not handled after a redelivery.', $output);
        $due = $this->message($ids['due']);
        self::assertNull($due->published_at);
        self::assertSame(1, $due->redeliveries);
        foreach (['fresh', 'handled', 'past the bound'] as $state) {
            self::assertNotNull($this->message($ids[$state])->published_at, $state);
        }
        self::assertSame(0, $this->message($ids['unpublished'])->redeliveries);
        self::assertSame(1, $this->message($ids['past the bound'])->redeliveries);
    }

    public function testRedeliverLogsAWarningPerMessageAndAnErrorForMessagesPastTheBound(): void
    {
        Bus::fake();
        $log = Log::spy();
        $ids = $this->messagesInEveryState();

        self::assertSame(0, Artisan::call('outbox:redeliver'));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['id'] === $ids['due'],
        );
        $log->shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['ids'] === [$ids['past the bound']],
        );
    }

    public function testSecondRunDoesNotResetAgain(): void
    {
        Bus::fake();
        $id = $this->add(['published_at' => now()->subHours(25)]);

        $first = Artisan::call('outbox:redeliver');
        $second = Artisan::call('outbox:redeliver');

        self::assertSame([0, 0], [$first, $second]);
        self::assertStringContainsString('Redelivering 0 outbox message(s).', Artisan::output());
        self::assertSame(1, $this->message($id)->redeliveries);
    }

    public function testAfterOptionSetsTheThreshold(): void
    {
        Bus::fake();
        $id = $this->add(['published_at' => now()->subHours(2)]);

        self::assertSame(0, Artisan::call('outbox:redeliver'));
        self::assertNotNull($this->message($id)->published_at);

        self::assertSame(0, Artisan::call('outbox:redeliver', ['--after' => '1']));
        self::assertNull($this->message($id)->published_at);
    }

    public function testRedeliveredMessageIsPublishedAgainAndHandled(): void
    {
        $id = $this->add(['published_at' => now()->subHours(25)]);

        self::assertSame(0, Artisan::call('outbox:redeliver'));
        self::assertSame(0, Artisan::call('outbox:relay'));

        $message = $this->message($id);
        self::assertNotNull($message->published_at);
        self::assertNotNull($message->handled_at);
        self::assertSame(1, $message->redeliveries);
    }

    #[DataProvider('invalidThresholds')]
    public function testInvalidAfterIsRejected(string $after): void
    {
        Bus::fake();
        $id = $this->add(['published_at' => now()->subHours(25)]);

        self::assertSame(2, Artisan::call('outbox:redeliver', ['--after' => $after]));

        self::assertStringContainsString('positive integer', Artisan::output());
        self::assertSame(0, $this->message($id)->redeliveries);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidThresholds(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['abc'];
    }

    public function testRedeliverIsScheduledHourly(): void
    {
        $this->app->make(ConsoleKernel::class)->bootstrap();

        $runs = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'outbox:redeliver'),
        ));

        self::assertCount(1, $runs);
        self::assertSame('0 * * * *', $runs[0]->expression);
        self::assertFalse($runs[0]->withoutOverlapping);
    }

    /** @return array<string, int> */
    private function messagesInEveryState(): array
    {
        $dayAgo = now()->subHours(25);

        return [
            'due' => $this->add(['published_at' => $dayAgo]),
            'fresh' => $this->add(['published_at' => now()->subHour()]),
            'handled' => $this->add(['published_at' => $dayAgo, 'handled_at' => $dayAgo]),
            'unpublished' => $this->add([]),
            'past the bound' => $this->add(['published_at' => $dayAgo, 'redeliveries' => 1]),
        ];
    }

    /** @param array<string, mixed> $attributes */
    private function add(array $attributes): int
    {
        $this->app->make(Outbox::class)->add(new FakeOutboxJob('job'));
        $message = OutboxMessage::query()->latest('id')->firstOrFail();
        $message->update($attributes);

        return $message->id;
    }

    private function message(int $id): OutboxMessage
    {
        return OutboxMessage::query()->findOrFail($id);
    }
}

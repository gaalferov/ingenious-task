<?php

declare(strict_types=1);

namespace Tests\Feature\Shared\Outbox;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Shared\Outbox\Outbox;
use Shared\Outbox\OutboxMessage;
use stdClass;
use Tests\TestCase;

/** The sync queue runs a relayed job at once, so these tests see the worker's events in-process. */
final class MarkOutboxMessageHandledListenerTest extends TestCase
{
    public function testRelayedJobsMarkTheirOwnMessagesHandled(): void
    {
        $first = $this->add('first');
        $second = $this->add('second');

        self::assertSame(0, Artisan::call('outbox:relay', ['--limit' => 1]));

        self::assertNotNull($this->message($first)->handled_at);
        self::assertNull($this->message($second)->handled_at);
        self::assertFalse(Context::hasHidden(OutboxMessage::CONTEXT_KEY));

        self::assertSame(0, Artisan::call('outbox:relay'));

        self::assertNotNull($this->message($second)->handled_at);
    }

    public function testFailedJobMarksItsMessageHandled(): void
    {
        $id = $this->publishedMessage();
        Context::addHidden(OutboxMessage::CONTEXT_KEY, $id);

        event(new JobFailed('redis', $this->queueJob(FakeOutboxJob::class), new RuntimeException('The provider is down.')));

        self::assertNotNull($this->message($id)->handled_at);
    }

    public function testJobOfAnotherClassDoesNotMarkTheMessage(): void
    {
        $id = $this->publishedMessage();
        Context::addHidden(OutboxMessage::CONTEXT_KEY, $id);

        event(new JobProcessed('redis', $this->queueJob(stdClass::class)));

        self::assertNull($this->message($id)->handled_at);
    }

    public function testReleasedJobDoesNotMarkTheMessage(): void
    {
        $id = $this->publishedMessage();
        Context::addHidden(OutboxMessage::CONTEXT_KEY, $id);
        $job = $this->queueJob(FakeOutboxJob::class);
        $job->release();

        event(new JobProcessed('redis', $job));

        self::assertNull($this->message($id)->handled_at);
    }

    public function testJobWithoutContextMarksNothing(): void
    {
        $id = $this->publishedMessage();

        dispatch(new FakeOutboxJob('direct'));

        self::assertNull($this->message($id)->handled_at);
    }

    public function testListenerErrorIsReportedAndTheTransactionSurvives(): void
    {
        Exceptions::fake();
        $id = $this->publishedMessage();
        Schema::table('outbox_messages', static function (Blueprint $table): void {
            $table->dropColumn('handled_at');
        });

        $count = DB::transaction(function () use ($id): int {
            Context::addHidden(OutboxMessage::CONTEXT_KEY, $id);
            event(new JobProcessed('redis', $this->queueJob(FakeOutboxJob::class)));

            return OutboxMessage::query()->count();
        });

        self::assertSame(1, $count);
        Exceptions::assertReported(QueryException::class);
    }

    private function outbox(): Outbox
    {
        return $this->app->make(Outbox::class);
    }

    private function add(string $value): int
    {
        $this->outbox()->add(new FakeOutboxJob($value));

        return OutboxMessage::query()->latest('id')->firstOrFail()->id;
    }

    private function publishedMessage(): int
    {
        $id = $this->add('published');
        OutboxMessage::query()->whereKey($id)->update(['published_at' => now()]);

        return $id;
    }

    private function message(int $id): OutboxMessage
    {
        return OutboxMessage::query()->findOrFail($id);
    }

    /** A queue job as the worker sees it; only the payload's command name matters here. */
    private function queueJob(string $commandName): SyncJob
    {
        $payload = json_encode(['job' => 'Illuminate\Queue\CallQueuedHandler@call', 'data' => ['commandName' => $commandName]], JSON_THROW_ON_ERROR);

        return new SyncJob($this->app, $payload, 'redis', 'invoices');
    }
}

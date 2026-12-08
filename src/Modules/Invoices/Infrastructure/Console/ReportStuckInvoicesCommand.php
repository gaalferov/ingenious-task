<?php

declare(strict_types=1);

namespace Modules\Invoices\Infrastructure\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Invoices\Domain\Enums\InvoiceStatus;
use Modules\Invoices\Infrastructure\Persistence\InvoiceRecord;

/**
 * Logs an error with the ids of invoices that have been `sending` for longer than `--after` hours.
 * Two cases leave an invoice there and nothing else reports them: a failed job nobody retried
 * (`queue:retry`) and a delivery the provider never confirmed. `updated_at` is the time the invoice
 * entered `sending`, because the status is the only column that changes. Runs hourly.
 */
final class ReportStuckInvoicesCommand extends Command
{
    protected $signature = 'invoices:report-stuck {--after=24 : Hours in sending}';

    protected $description = 'Log invoices that have been sending for too long';

    public function handle(): int
    {
        $after = filter_var($this->option('after'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($after === false) {
            $this->error('The --after option must be a positive integer.');

            return self::INVALID;
        }

        $stuck = InvoiceRecord::query()
            ->where('status', InvoiceStatus::Sending)
            ->where('updated_at', '<=', now()->subHours($after))
            ->orderBy('updated_at')
            ->pluck('id')
            ->all();

        if ($stuck !== []) {
            Log::error('Invoices stuck in sending: check failed_jobs and the delivery webhook.', ['ids' => $stuck]);
        }

        $this->info(count($stuck).' invoice(s) stuck in sending.');

        return self::SUCCESS;
    }
}

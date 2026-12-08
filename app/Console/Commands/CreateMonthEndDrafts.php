<?php

namespace App\Console\Commands;

use App\Services\MonthEndInvoicer;
use Illuminate\Console\Command;

/**
 * Builds the month-end draft invoices once a month has ended, and emails the admin a list of them.
 * Scheduled every minute like the other jobs (see routes/console.php); it only acts when the
 * month-end switch is on and the month just ended has not been handled yet.
 */
class CreateMonthEndDrafts extends Command
{
    protected $signature = 'invoices:month-end-drafts {--month= : Build drafts for this month (YYYY-MM) now}';

    protected $description = 'Create draft invoices for the month that just ended and email the admin a summary';

    public function handle(MonthEndInvoicer $invoicer): int
    {
        $month = $this->option('month') ?: $invoicer->dueMonth();

        if (!$month) {
            $this->info('No month is due (switched off, or the last month is already done).');
            return self::SUCCESS;
        }

        $run = $invoicer->run($month);
        $this->info($run ? "Month {$month}: {$run->drafts_created} draft(s) created." : "Month {$month} was already done.");

        return self::SUCCESS;
    }
}

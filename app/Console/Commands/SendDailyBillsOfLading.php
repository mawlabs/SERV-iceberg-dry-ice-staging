<?php

namespace App\Console\Commands;

use App\Models\AutomationSetting;
use App\Services\BolEmailer;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Emails each switched-on customer the bills of lading for their deliveries today.
 * Scheduled every minute like the other jobs (see routes/console.php): it does nothing before the
 * send time set on the Automation page, and each customer gets at most one email per day.
 */
class SendDailyBillsOfLading extends Command
{
    protected $signature = 'bol:send-daily {--date= : Send for this day (YYYY-MM-DD) instead of today, ignoring the send time}';

    protected $description = "Email today's bills of lading to the customers switched on for it";

    public function handle(BolEmailer $emailer): int
    {
        $now = Carbon::now(AutomationSetting::TIMEZONE);

        if ($this->option('date')) {
            $date = Carbon::parse($this->option('date'), AutomationSetting::TIMEZONE)->startOfDay();
        } else {
            if ($now->format('H:i') < AutomationSetting::bolSendTime()) {
                $this->info('Before the BOL send time (' . AutomationSetting::bolSendTime() . ' Pacific); nothing sent.');
                return self::SUCCESS;
            }
            $date = $now->copy()->startOfDay();
        }

        $counts = $emailer->sendAll($date);
        $this->info("BOLs for {$date->toDateString()}: {$counts['sent']} sent, {$counts['failed']} failed, {$counts['skipped']} skipped.");

        return self::SUCCESS;
    }
}

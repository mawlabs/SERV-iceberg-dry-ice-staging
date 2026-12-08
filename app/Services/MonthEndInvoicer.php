<?php

namespace App\Services;

use App\Http\Controllers\InvoiceGeneratorController;
use App\Mail\MonthEndDraftsMail;
use App\Models\AutomationSetting;
use App\Models\Customer;
use App\Models\InvoiceLineItems;
use App\Models\MonthEndRun;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Month-end draft invoices. Once a month has ended, a draft is built for every customer switched
 * on for it, and Tyler gets one email listing them. Drafts are never finalized or emailed to
 * customers here. Each month is handled once.
 */
class MonthEndInvoicer
{
    /** The month due for drafts right now: the one that just ended (in Pacific time), or null if none is due. */
    public function dueMonth(?Carbon $now = null): ?string
    {
        if (!AutomationSetting::monthEndEnabled()) {
            return null;
        }

        $now   = ($now ?? Carbon::now())->copy()->timezone(AutomationSetting::TIMEZONE);
        $month = $now->copy()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
        $from  = AutomationSetting::get(AutomationSetting::MONTH_END_FROM);

        // Months before the switch was turned on are never handled.
        if ($from && $month < $from) {
            return null;
        }

        return MonthEndRun::where('month', $month)->exists() ? null : $month;
    }

    /** Build the drafts for a month (YYYY-MM). Returns the run, or null when that month was already done. */
    public function run(string $month): ?MonthEndRun
    {
        // Claim the month first, so two runs at the same time cannot both build drafts.
        try {
            $run = MonthEndRun::create(['month' => $month, 'drafts_created' => 0]);
        } catch (\Illuminate\Database\QueryException $e) {
            return null;
        }

        $monthEnd  = Carbon::createFromFormat('Y-m', $month)->endOfMonth()->startOfDay();
        $generator = app(InvoiceGeneratorController::class);
        $drafts    = [];
        $failed    = [];

        foreach (Customer::where('auto_monthly_invoice', true)->orderBy('name')->get() as $customer) {
            try {
                $invoice = DB::transaction(fn () => $generator->buildMonthEndDraft($customer, $monthEnd));
            } catch (\Throwable $e) {
                Log::error('Month-end draft failed', ['customer' => $customer->id, 'month' => $month, 'error' => $e->getMessage()]);
                $failed[] = ['customer' => $customer->name, 'error' => $e->getMessage()];
                continue;
            }
            if (!$invoice) {
                continue;
            }

            $invoice->refresh();
            $drafts[] = [
                'invoice_id'   => $invoice->id,
                'customer'     => $customer->name,
                'period_start' => $invoice->period_start,
                'period_end'   => $invoice->period_end,
                'deliveries'   => DB::table('invoice_orders')->where('invoice_id', $invoice->id)->count(),
                'total'        => (float) $invoice->total_amount,
                // A $0 Delivery line means Novex could not quote it: the price must be typed in.
                'needs_price'  => InvoiceLineItems::where('invoice_id', $invoice->id)->where('description', 'Delivery')->where('unit_price', 0)->exists(),
            ];
        }

        $run->update(['drafts_created' => count($drafts), 'details' => ['drafts' => $drafts, 'failed' => $failed]]);

        $admin = trim((string) config('mail.admin_cc'));
        if ($admin !== '') {
            try {
                Mail::to($admin)->send(new MonthEndDraftsMail($month, $drafts, $failed));
            } catch (\Throwable $e) {
                Log::error('Month-end summary email failed', ['month' => $month, 'error' => $e->getMessage()]);
            }
        }

        return $run;
    }
}

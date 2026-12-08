<?php

namespace App\Services;

use App\Http\Controllers\Admin\BillOfLadingController;
use App\Mail\BillOfLadingMail;
use App\Models\BolEmailLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\RecurringOrder;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The morning bill-of-lading email: one email per customer with a BOL for each of that day's
 * deliveries. Only customers switched on for it get one, and each customer gets at most one
 * per day (a failed send can be retried).
 */
class BolEmailer
{
    /** The BOL address if one is set, otherwise the customer's own email addresses. */
    public function recipients(Customer $customer): array
    {
        $bol = array_values(array_filter(Customer::splitEmails($customer->bol_email), fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));

        return $bol ?: $customer->emailAddresses();
    }

    /**
     * The customer's deliveries on a day: one-time orders and deliveries of standing orders that are
     * still going ahead (scheduled or delivered). Each is [order, date, invoice].
     */
    public function deliveriesFor(Customer $customer, Carbon $date): Collection
    {
        $day = $date->toDateString();

        $oneTime = Order::where('customer_id', $customer->id)
            ->where('origin', 'manual')
            ->where('recurring', '!=', Order::RECURRING)
            ->whereIn('status', [Order::VALID, Order::COMPLETED])
            ->whereDate('delivery_date', $day)
            ->with(['items.product', 'customer'])
            ->get()
            ->map(fn (Order $o) => ['order' => $o, 'date' => $o->delivery_date, 'invoice' => $o->invoice]);

        $standing = RecurringOrder::whereDate('scheduled_delivery_date', $day)
            ->whereIn('status', [RecurringOrder::OPEN, RecurringOrder::COMPLETED])
            ->whereHas('order', fn ($q) => $q->where('customer_id', $customer->id)->where('origin', 'manual'))
            ->with(['order.items.product', 'order.customer', 'invoice'])
            ->get()
            ->map(fn (RecurringOrder $r) => ['order' => $r->order, 'date' => $r->scheduled_delivery_date, 'invoice' => $r->invoice]);

        return $oneTime->concat($standing)->values();
    }

    public function alreadySent(Customer $customer, Carbon $date): bool
    {
        return BolEmailLog::where('customer_id', $customer->id)
            ->whereDate('delivery_date', $date->toDateString())
            ->where('status', BolEmailLog::STATUS_SENT)
            ->exists();
    }

    /**
     * Send the day's BOLs to one customer. Returns the log entry, or null when there was nothing
     * to send (no deliveries, no address, or already sent that day).
     */
    public function sendFor(Customer $customer, Carbon $date, ?int $sentBy = null): ?BolEmailLog
    {
        if ($this->alreadySent($customer, $date)) {
            return null;
        }

        $deliveries = $this->deliveriesFor($customer, $date);
        $recipients = $this->recipients($customer);
        if ($deliveries->isEmpty() || !$recipients) {
            return null;
        }

        $sentTo = mb_substr(implode(', ', $recipients), 0, 255);

        try {
            $bol = app(BillOfLadingController::class);
            $attachments = $deliveries->values()->map(fn ($d, $i) => [
                'name' => 'BOL_' . $date->format('Y-m-d') . ($deliveries->count() > 1 ? '_' . ($i + 1) : '') . '.pdf',
                'data' => $bol->pdfFor($d['order'], $d['date'], $d['invoice'])->output(),
            ])->all();

            Mail::to($recipients)->send(new BillOfLadingMail($customer, $date, $attachments));

            return BolEmailLog::create([
                'customer_id' => $customer->id, 'delivery_date' => $date->toDateString(), 'deliveries' => $deliveries->count(),
                'sent_to' => $sentTo, 'status' => BolEmailLog::STATUS_SENT, 'sent_by' => $sentBy,
            ]);
        } catch (\Throwable $e) {
            Log::error('BOL email failed', ['customer' => $customer->id, 'date' => $date->toDateString(), 'error' => $e->getMessage()]);

            return BolEmailLog::create([
                'customer_id' => $customer->id, 'delivery_date' => $date->toDateString(), 'deliveries' => $deliveries->count(),
                'sent_to' => $sentTo, 'status' => BolEmailLog::STATUS_FAILED, 'error_message' => mb_substr($e->getMessage(), 0, 1000), 'sent_by' => $sentBy,
            ]);
        }
    }

    /** Every switched-on customer, for one day. Returns [sent, failed, skipped] counts. */
    public function sendAll(Carbon $date, ?int $sentBy = null): array
    {
        $counts = ['sent' => 0, 'failed' => 0, 'skipped' => 0];

        foreach (Customer::where('bol_auto_email', true)->orderBy('name')->get() as $customer) {
            $log = $this->sendFor($customer, $date, $sentBy);
            $counts[$log ? $log->status : 'skipped']++;
        }

        return $counts;
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AutomationSetting;
use App\Models\BolEmailLog;
use App\Models\Customer;
use App\Rules\EmailList;
use App\Services\BolEmailer;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** The Automation page: the morning bill-of-lading email. */
class AutomationController extends Controller
{
    public function index(BolEmailer $emailer)
    {
        $today     = Carbon::now(AutomationSetting::TIMEZONE)->startOfDay();
        $customers = Customer::orderBy('name')->get();

        $lastSent = BolEmailLog::where('status', BolEmailLog::STATUS_SENT)
            ->selectRaw('customer_id, MAX(created_at) as last_at')
            ->groupBy('customer_id')
            ->pluck('last_at', 'customer_id');

        // Today's deliveries, counted only for the customers switched on (that is who gets an email).
        $todayCounts = $customers->where('bol_auto_email', true)
            ->mapWithKeys(fn (Customer $c) => [$c->id => $emailer->deliveriesFor($c, $today)->count()]);

        return view('vendor.backpack.crud.automation', [
            'customers'     => $customers,
            'lastSent'      => $lastSent,
            'todayCounts'   => $todayCounts,
            'today'         => $today,
            'sendTime'      => AutomationSetting::bolSendTime(),
            'recentLogs'    => BolEmailLog::with('customer')->latest()->limit(40)->get(),
        ]);
    }

    public function save(Request $request)
    {
        $request->validate([
            'send_time'       => 'required|date_format:H:i',
            'customer_ids'    => 'array',
            'customer_ids.*'  => 'integer',
            'bol_email'       => 'array',
            'bol_email.*'     => ['nullable', new EmailList, 'max:255'],
        ], [], ['bol_email.*' => 'BOL email']);

        AutomationSetting::put(AutomationSetting::BOL_SEND_TIME, $request->send_time);

        $bolOn     = array_map('intval', array_keys((array) $request->input('bol_auto_email', [])));
        $emails    = (array) $request->input('bol_email', []);

        foreach (Customer::whereIn('id', (array) $request->input('customer_ids', []))->get() as $customer) {
            $customer->update([
                'bol_auto_email'       => in_array($customer->id, $bolOn, true),
                'bol_email'            => Customer::normalizeEmails($emails[$customer->id] ?? null),
            ]);
        }

        \Alert::success('Automation settings saved.')->flash();

        return redirect()->route('admin.automation.index');
    }

    /** Send today's BOLs now to every switched-on customer that has not had them yet. */
    public function sendBolNow(BolEmailer $emailer)
    {
        $counts = $emailer->sendAll(Carbon::now(AutomationSetting::TIMEZONE)->startOfDay(), auth()->id());

        return response()->json([
            'success' => true,
            'message' => "{$counts['sent']} sent, {$counts['failed']} failed, {$counts['skipped']} skipped (no deliveries today, no address, or already sent).",
        ]);
    }
}

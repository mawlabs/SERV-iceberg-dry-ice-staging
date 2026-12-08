<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerPricing;
use App\Models\Invoice;
use App\Models\InvoiceEmailLog;
use App\Models\InvoiceFlatCharges;
use App\Models\InvoiceLineItems;
use App\Models\InvoiceOrders;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RecurringOrder;
use App\Mail\ConsolidatedInvoiceMail;
use App\Services\NovexQuoteService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class InvoiceGeneratorController extends Controller
{
    public function index()
    {
        $customers = Customer::orderBy('name')->get();

        // Unfinalized drafts the admin can resume / discard.
        $drafts = Invoice::draft()
            ->with('customer')
            ->orderByDesc('id')
            ->get();

        // When arriving from an order-list "Generate Invoice" click (?draft=<id>),
        // auto-open that draft in the editor.
        $openDraftId = null;
        if (request()->filled('draft')) {
            $openDraftId = optional(Invoice::draft()->find(request('draft')))->id;
        }

        // Arriving from a finalized invoice's Edit button (?edit=<id>) opens it in edit mode.
        $editInvoiceId = null;
        if (request()->filled('edit')) {
            $editInvoiceId = optional($this->editable(request('edit')))->id;
        }

        return view('vendor.backpack.crud.Invoice.customer-invoice', [
            'customers'   => $customers,
            'drafts'      => $drafts,
            'openDraftId' => $openDraftId,
            'editInvoiceId' => $editInvoiceId,
            'products'    => Product::orderBy('product_name')->get(['id', 'product_name']),
        ]);
    }

    /**
     * Every account-holder invoice in one place, filterable by customer, status, date and
     * invoice number. Finalized invoices by default; drafts have their own filter.
     */
    public function invoiceList(Request $request)
    {
        $status = $request->input('status', 'all');

        $query = Invoice::query()
            ->whereNotNull('customer_id')
            ->whereNull('invoiceable_type') // account-holder invoices, not online checkout ones
            ->with(['customer', 'emailLogs']);

        match ($status) {
            'drafts'      => $query->draft(),
            'outstanding' => $query->finalized()->whereIn('payment_status', [Invoice::PENDING, Invoice::FAILED]),
            'paid'        => $query->finalized()->where('payment_status', Invoice::PAID),
            default       => $query->finalized(),
        };

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }
        if ($request->filled('from')) {
            $query->whereDate('invoice_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->whereDate('invoice_date', '<=', $request->to);
        }
        if ($request->filled('q')) {
            $term = trim($request->q);
            $query->where(function ($q) use ($term) {
                $q->where('invoice_number', 'like', '%' . $term . '%')
                  ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', '%' . $term . '%'));
            });
        }

        $summary = [
            'count'       => (clone $query)->count(),
            'total'       => (float) (clone $query)->sum('total_amount'),
            'outstanding' => (float) (clone $query)->whereIn('payment_status', [Invoice::PENDING, Invoice::FAILED])->sum('total_amount'),
        ];

        // invoice_number is stored as text, so sort it as a number (9999 comes before 11000). Drafts have no number and go last.
        $invoices = $query
            ->orderByRaw("CASE WHEN invoices.invoice_number IS NULL THEN 1 ELSE 0 END")
            ->orderByRaw("CAST(invoices.invoice_number AS UNSIGNED) DESC")
            ->orderByDesc('invoices.id')
            ->paginate(100)->withQueryString();

        return view('vendor.backpack.crud.Invoice.invoice-list', [
            'invoices'  => $invoices,
            'summary'   => $summary,
            'customers' => Customer::orderBy('name')->get(['id', 'name']),
            'filters'   => [
                'status'      => $status,
                'customer_id' => $request->input('customer_id'),
                'from'        => $request->input('from'),
                'to'          => $request->input('to'),
                'q'           => $request->input('q'),
            ],
        ]);
    }

    /**
     * Step 1: Admin selects customer + date range.
     * Pulls eligible orders/recurring orders, applies customer pricing,
     * builds a draft structure, and stores it (currently in session).
     */
    public function buildDraft(Request $request)
    {
        $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after_or_equal:start_date',
        ]);

        $customerId = $request->customer_id;
        $startDate  = $request->start_date;
        $endDate    = $request->end_date;

        $pricing = CustomerPricing::where('customer_id', $customerId)->first();
        $usingDefaultPricing = false;

        if (!$pricing) {
            $usingDefaultPricing = true;
        }

        // Orders already reserved by ANY invoice (draft or finalized) via the invoice_orders
        // pivot, or already marked paid, are normally left out of a new draft. The admin can
        // opt in to include them, accepting that an order may then appear on two invoices.
        $includeInvoiced = $request->boolean('include_invoiced');

        // ---- One-time orders ----
        $orders = $this->invoiceableOrdersQuery($includeInvoiced)
            ->where('customer_id', $customerId)
            ->whereBetween('delivery_date', [$startDate, $endDate . ' 23:59:59'])
            ->with(['items.product'])
            ->get();

        // ---- Recurring orders ----
        $recurringOrders = $this->invoiceableRecurringQuery($includeInvoiced)
            ->whereBetween('scheduled_delivery_date', [$startDate, $endDate])
            ->whereHas('order', fn ($q) => $q->where('customer_id', $customerId))
            ->with(['order.items.product'])
            ->get();

        $invoice = $this->createDraftFromOrders($customerId, $orders, $recurringOrders, $pricing, $startDate, $endDate);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'No eligible orders found for this customer in the selected range.',
            ], 422);
        }

        return response()->json([
            'success'               => true,
            'draft'                 => $this->serializeDraft($invoice->fresh()),
            'using_default_pricing' => $usingDefaultPricing,
        ]);
    }

    /**
     * Month-end: a draft invoice with everything this customer has not been invoiced for, up to the
     * end of the month (earlier unbilled deliveries included, so nothing is left behind). Returns
     * null when there is nothing to invoice. Nothing is finalized or emailed.
     */
    public function buildMonthEndDraft(Customer $customer, Carbon $monthEnd): ?Invoice
    {
        $end = $monthEnd->toDateString();

        $orders = $this->invoiceableOrdersQuery(false)
            ->where('customer_id', $customer->id)
            ->whereDate('delivery_date', '<=', $end)
            ->with(['items.product'])
            ->get();

        $recurringOrders = $this->invoiceableRecurringQuery(false)
            ->whereDate('scheduled_delivery_date', '<=', $end)
            ->whereHas('order', fn ($q) => $q->where('customer_id', $customer->id))
            ->with(['order.items.product'])
            ->get();

        if ($orders->isEmpty() && $recurringOrders->isEmpty()) {
            return null;
        }

        $earliest = $orders->map(fn ($o) => Carbon::parse($o->delivery_date))
            ->concat($recurringOrders->map(fn ($r) => Carbon::parse($r->scheduled_delivery_date)))
            ->min();
        $start = $earliest->lt($monthEnd->copy()->startOfMonth()) ? $earliest : $monthEnd->copy()->startOfMonth();

        $pricing = CustomerPricing::where('customer_id', $customer->id)->first();

        return $this->createDraftFromOrders($customer->id, $orders, $recurringOrders, $pricing, $start->toDateString(), $end);
    }

    /**
     * Account-holder one-time orders that can go on an invoice. Shared by the invoice builder
     * and the "not yet invoiced" list so the two can never disagree. Orders on any invoice
     * (draft or finalized) or marked paid are left out unless $includeInvoiced is set.
     */
    private function invoiceableOrdersQuery(bool $includeInvoiced)
    {
        $claimedIds = $includeInvoiced ? [] : InvoiceOrders::where('invoiceable_type', Order::class)
            ->pluck('invoiceable_id')->all();

        return Order::where('origin', 'manual')
            ->whereIn('status', ['valid', 'completed'])
            ->when(!$includeInvoiced, function ($q) {
                $q->where(function ($q) {
                    $q->whereNull('payment_status')->orWhere('payment_status', 'unpaid');
                })->whereNull('invoice_id');
            })
            ->whereNotIn('id', $claimedIds)
            // A recurring parent that also has an occurrence on its own date would be billed twice.
            ->where(function ($q) {
                $q->where('recurring', '!=', Order::RECURRING)
                    ->orWhereNotExists(function ($sub) {
                        $sub->select(DB::raw(1))->from('recurring_orders')
                            ->whereColumn('recurring_orders.order_id', 'orders.id')
                            ->whereRaw('DATE(recurring_orders.scheduled_delivery_date) = DATE(orders.delivery_date)')
                            ->where('recurring_orders.status', '!=', RecurringOrder::CANCELLED);
                    });
            });
    }

    /**
     * Deliveries of standing orders that can go on an invoice. Billing follows each delivery's
     * own status: a discontinued series still owes for the deliveries made before it ended.
     */
    private function invoiceableRecurringQuery(bool $includeInvoiced)
    {
        $claimedIds = $includeInvoiced ? [] : InvoiceOrders::where('invoiceable_type', RecurringOrder::class)
            ->pluck('invoiceable_id')->all();

        return RecurringOrder::whereIn('status', ['open', 'completed'])
            ->when(!$includeInvoiced, fn ($q) => $q->whereNull('recurring_payment_status')->whereNull('invoice_id'))
            ->whereNotIn('id', $claimedIds)
            ->whereHas('order', fn ($q) => $q->where('origin', 'manual')->whereNotNull('customer_id'));
    }

    /**
     * Deliveries that are not on any invoice yet (nor marked paid), across all customers or one,
     * up to a date (today by default). Grouped by customer, each with a link to invoice them.
     */
    public function uninvoiced(Request $request)
    {
        $to         = $request->input('to') ?: Carbon::today()->toDateString();
        $from       = $request->input('from');
        $customerId = $request->input('customer_id');

        $summarise = fn ($order) => $order->items->map(
            fn ($i) => rtrim(rtrim(number_format((float) $i->amount_of_items, 2, '.', ''), '0'), '.') . ' ' . ($i->product->product_name ?? 'item')
        )->implode(', ');

        $orders = $this->invoiceableOrdersQuery(false)
            ->whereNotNull('customer_id')
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId))
            ->when($from, fn ($q) => $q->whereDate('delivery_date', '>=', $from))
            ->whereDate('delivery_date', '<=', $to)
            ->with(['items.product', 'customer'])
            ->get()
            ->map(fn (Order $o) => [
                'customer_id' => $o->customer_id,
                'customer'    => $o->customer->name ?? ('Customer #' . $o->customer_id),
                'date'        => Carbon::parse($o->delivery_date),
                'type'        => $o->recurring === Order::RECURRING ? 'Standing' : 'One-time',
                'summary'     => $summarise($o),
                'method'      => $o->pickup_delivery,
                'po'          => $o->po,
                'status'      => $o->status,
            ]);

        $deliveries = $this->invoiceableRecurringQuery(false)
            ->when($customerId, fn ($q) => $q->whereHas('order', fn ($o) => $o->where('customer_id', $customerId)))
            ->when($from, fn ($q) => $q->whereDate('scheduled_delivery_date', '>=', $from))
            ->whereDate('scheduled_delivery_date', '<=', $to)
            ->with(['order.items.product', 'order.customer'])
            ->get()
            ->map(fn (RecurringOrder $r) => [
                'customer_id' => $r->order->customer_id,
                'customer'    => $r->order->customer->name ?? ('Customer #' . $r->order->customer_id),
                'date'        => Carbon::parse($r->scheduled_delivery_date)->setTimeFrom(Carbon::parse($r->order->delivery_date)),
                'type'        => 'Standing',
                'summary'     => $summarise($r->order),
                'method'      => $r->order->pickup_delivery,
                'po'          => $r->order->po,
                'status'      => $r->status,
            ]);

        $groups = $orders->concat($deliveries)
            ->sortBy(fn ($row) => $row['date']->timestamp)
            ->groupBy('customer_id')
            ->map(fn ($rows) => [
                'customer_id' => $rows->first()['customer_id'],
                'customer'    => $rows->first()['customer'],
                'rows'        => $rows->values(),
                'first'       => $rows->min(fn ($r) => $r['date']->timestamp),
                'last'        => $rows->max(fn ($r) => $r['date']->timestamp),
            ])
            ->sortBy(fn ($g) => strtolower($g['customer']))
            ->values();

        return view('vendor.backpack.crud.Invoice.uninvoiced', [
            'groups'    => $groups,
            'total'     => $groups->sum(fn ($g) => $g['rows']->count()),
            'customers' => Customer::orderBy('name')->get(['id', 'name']),
            'filters'   => ['customer_id' => $customerId, 'from' => $from, 'to' => $to],
        ]);
    }

    /**
     * Build + persist a draft invoice from the given orders / recurring orders,
     * applying customer pricing, once-per-invoice fees, and reserving each order
     * via invoice_orders. Returns null if there is nothing invoiceable.
     * Shared by buildDraft (customer + date range) and buildDraftFromOrder.
     */
    private function createDraftFromOrders($customerId, $orders, $recurringOrders, $pricing, $periodStart = null, $periodEnd = null): ?Invoice
    {
        $lineItems = [];
        $orderRefs = [];
        $customer  = Customer::with('supplyLocation')->find($customerId);

        foreach ($orders as $order) {
            $deliveryDate = $order->delivery_date;

            foreach ($order->items as $item) {
                $lineItems[] = $this->buildLineItem($item, $pricing, $order->id, $deliveryDate);
            }
            foreach ($this->buildFeeLineItems($pricing, $customer, $order, $deliveryDate) as $fee) {
                $lineItems[] = $fee;
            }

            $orderRefs[] = [
                'invoiceable_type' => Order::class,
                'invoiceable_id'   => $order->id,
                'order_type'       => 'one_time',
            ];
        }

        foreach ($recurringOrders as $recurring) {
            $parentOrder = $recurring->order;
            if (!$parentOrder) {
                continue;
            }
            $deliveryDate = $recurring->scheduled_delivery_date;

            foreach ($parentOrder->items as $item) {
                $lineItems[] = $this->buildLineItem($item, $pricing, $parentOrder->id, $deliveryDate);
            }
            foreach ($this->buildFeeLineItems($pricing, $customer, $parentOrder, $deliveryDate) as $fee) {
                $lineItems[] = $fee;
            }

            $orderRefs[] = [
                'invoiceable_type' => RecurringOrder::class,
                'invoiceable_id'   => $recurring->id,
                'order_type'       => 'recurring',
            ];
        }

        if (empty($orderRefs)) {
            return null;
        }

        // Only "other charges" remains an invoice-level flat charge. Hazmat,
        // delivery and pickup fees are now per-order dated line items (see
        // buildFeeLineItems), matching the reference invoice's one-line-per-
        // delivery format. GST/PST are computed live per line, not stored here.
        $flatCharges = [];
        if ($pricing && !empty($pricing->other_charges) && (float) $pricing->other_charges != 0) {
            $flatCharges[] = ['charge_key' => 'other_charges', 'label' => null, 'amount' => (float) $pricing->other_charges];
        }

        return DB::transaction(function () use ($customerId, $orderRefs, $lineItems, $flatCharges, $periodStart, $periodEnd) {
            $invoice = Invoice::create([
                'status'             => Invoice::STATUS_DRAFT,
                'invoice_number'     => null,
                'invoice_type'       => 'one_time',
                'total_amount'       => 0,
                'payment_status'     => 'pending',
                'parent_invoice_id'  => null,
                'recurring_sequence' => 1,
                // Defaults to the last day of the selected range; today when built from a single order.
                'invoice_date'       => $periodEnd ? Carbon::parse($periodEnd)->format('Y-m-d') : now()->format('Y-m-d'),
                'period_start'     => $periodStart,
                'period_end'         => $periodEnd,
                'customer_id'        => $customerId,
            ]);

            foreach ($orderRefs as $ref) {
                InvoiceOrders::create([
                    'invoice_id'       => $invoice->id,
                    'invoiceable_type' => $ref['invoiceable_type'],
                    'invoiceable_id'   => $ref['invoiceable_id'],
                    'order_type'       => $ref['order_type'],
                ]);
            }

            foreach ($lineItems as $li) {
                InvoiceLineItems::create([
                    'invoice_id'    => $invoice->id,
                    'order_id'      => $li['order_id'],
                    'product_id'    => $li['product_id'],
                    'description'   => $li['description'],
                    'quantity'      => $li['quantity'],
                    'unit_price'    => $li['unit_price'],
                    'total_price'   => $li['total_price'],
                    'delivery_date' => $li['delivery_date'] ?? null,
                ]);
            }

            foreach ($flatCharges as $fc) {
                InvoiceFlatCharges::create([
                    'invoice_id' => $invoice->id,
                    'charge_key' => $fc['charge_key'],
                    'label'      => $fc['label'],
                    'amount'     => $fc['amount'],
                ]);
            }

            $this->recomputeTotal($invoice);

            return $invoice;
        });
    }

    /**
     * One-click from the order list: build a draft invoice from a single order
     * (or recurring instance) and land the admin in the editor. Account-holder
     * (manual) orders only. If the order is already reserved in a draft, redirect
     * to that draft instead of creating a duplicate.
     */
    public function buildDraftFromOrder(Request $request)
    {
        $request->validate([
            'order_id'     => 'required|integer',
            'is_recurring' => 'nullable|boolean',
        ]);

        $isRecurring = (bool) $request->input('is_recurring', false);

        if ($isRecurring) {
            $recurring = RecurringOrder::with('order.items.product')->find($request->order_id);

            if (!$recurring || !$recurring->order || $recurring->order->origin !== 'manual') {
                return back()->with('error', 'This recurring order cannot be invoiced here.');
            }
            if (!in_array($recurring->status, ['open', 'completed'])) {
                return back()->with('error', 'This recurring order is not eligible for invoicing (status: ' . $recurring->status . ').');
            }
            if (!is_null($recurring->recurring_payment_status)) {
                return back()->with('error', 'This recurring order is already paid.');
            }
            if (!is_null($recurring->invoice_id)) {
                return back()->with('error', 'This recurring order is already invoiced.');
            }

            $existing = InvoiceOrders::where('invoiceable_type', RecurringOrder::class)
                ->where('invoiceable_id', $recurring->id)->first();
            if ($existing) {
                return redirect()->route('admin.invoice-generator.index', ['draft' => $existing->invoice_id]);
            }

            $customerId = $recurring->order->customer_id;
            $pricing    = CustomerPricing::where('customer_id', $customerId)->first();
            $invoice    = $this->createDraftFromOrders($customerId, collect(), collect([$recurring]), $pricing);
        } else {
            $order = Order::with('items.product')->find($request->order_id);

            if (!$order || $order->origin !== 'manual') {
                return back()->with('error', 'Only account-holder orders can be invoiced here.');
            }
            if (!in_array($order->status, ['valid', 'completed'])) {
                return back()->with('error', 'This order is not eligible for invoicing (status: ' . $order->status . ').');
            }
            if ($order->payment_status && $order->payment_status !== 'unpaid') {
                return back()->with('error', 'This order is already paid.');
            }
            if (!is_null($order->invoice_id)) {
                return back()->with('error', 'This order is already invoiced.');
            }

            $existing = InvoiceOrders::where('invoiceable_type', Order::class)
                ->where('invoiceable_id', $order->id)->first();
            if ($existing) {
                return redirect()->route('admin.invoice-generator.index', ['draft' => $existing->invoice_id]);
            }

            $customerId = $order->customer_id;
            $pricing    = CustomerPricing::where('customer_id', $customerId)->first();
            $invoice    = $this->createDraftFromOrders($customerId, collect([$order]), collect(), $pricing);
        }

        if (!$invoice) {
            return back()->with('error', 'This order has no invoiceable items.');
        }

        return redirect()->route('admin.invoice-generator.index', ['draft' => $invoice->id]);
    }

    /**
     * Step 2: Admin edits the draft — remove an order/line item,
     * add a flat charge or discount, adjust amounts.
     */
    public function updateDraft(Request $request)
    {
        $request->validate(['invoice_id' => 'required|integer']);

        $editingFinalized = $request->boolean('editing_finalized');
        $invoice = $editingFinalized
            ? $this->editable($request->invoice_id)
            : Invoice::draft()->find($request->invoice_id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Draft not found or already finalized.',
            ], 404);
        }

        $action = $request->input('action');

        switch ($action) {
            case 'remove_order_ref':
                $request->validate([
                    'invoiceable_type' => 'required|string',
                    'invoiceable_id'   => 'required',
                ]);

                // An unpaid finalized invoice can lose an order too, but never its last one
                // (delete the invoice instead).
                if ($editingFinalized && InvoiceOrders::where('invoice_id', $invoice->id)->count() <= 1) {
                    return response()->json(['success' => false, 'message' => 'An invoice needs at least one order. To remove everything, delete the invoice instead.'], 422);
                }

                // Which delivery this is, worked out before the reference goes.
                $removed = $this->deliveryKey($request->invoiceable_type, $request->invoiceable_id);
                $onInvoice = InvoiceOrders::where('invoice_id', $invoice->id)
                    ->where('invoiceable_type', $request->invoiceable_type)
                    ->where('invoiceable_id', $request->invoiceable_id)
                    ->exists();

                // Removing the pivot row releases the order's reservation.
                InvoiceOrders::where('invoice_id', $invoice->id)
                    ->where('invoiceable_type', $request->invoiceable_type)
                    ->where('invoiceable_id', $request->invoiceable_id)
                    ->delete();

                // Its own lines. Every delivery of a standing order shares the standing order's id,
                // so a delivery is told apart by its date.
                if ($onInvoice && $removed) {
                    $this->removeDeliveryLines($invoice, $removed);
                }

                // Drop line items whose parent order is no longer referenced.
                $remainingParentIds = $this->draftParentOrderIds($invoice);
                InvoiceLineItems::where('invoice_id', $invoice->id)
                    ->whereNotIn('order_id', $remainingParentIds ?: [0])
                    ->delete();

                // A finalized invoice had stamped its number on the order; release it so the
                // order shows up as not yet invoiced again.
                if ($editingFinalized) {
                    $model = $request->invoiceable_type === RecurringOrder::class ? RecurringOrder::class : Order::class;
                    $model::where('id', $request->invoiceable_id)->where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
                }
                break;

            case 'add_flat_charge':
                $request->validate([
                    'charge_key' => 'required|string',
                    'amount'     => 'required|numeric',
                    'label'      => 'nullable|string',
                ]);

                InvoiceFlatCharges::create([
                    'invoice_id' => $invoice->id,
                    'charge_key' => $request->charge_key, // e.g. 'custom' or 'discount'
                    'label'      => $request->label,
                    'amount'     => (float) $request->amount, // negative for discount
                ]);
                break;

            case 'remove_flat_charge':
                $request->validate(['flat_charge_id' => 'required|integer']);
                InvoiceFlatCharges::where('invoice_id', $invoice->id)
                    ->where('id', $request->flat_charge_id)
                    ->delete();
                break;

            case 'update_line_item':
                $request->validate([
                    'line_item_id' => 'required|integer',
                    'unit_price'   => 'nullable|numeric',
                    'quantity'     => 'nullable|integer',
                ]);

                $li = InvoiceLineItems::where('invoice_id', $invoice->id)
                    ->where('id', $request->line_item_id)
                    ->first();

                if ($li) {
                    if ($request->filled('unit_price')) {
                        $li->unit_price = (float) $request->unit_price;
                    }
                    if ($request->filled('quantity')) {
                        $li->quantity = (int) $request->quantity;
                    }
                    $li->total_price = $li->unit_price * $li->quantity;
                    $li->save();
                }
                break;

            case 'add_line_item':
                $request->validate([
                    'item'          => 'required|string',
                    'delivery_date' => 'required|date',
                    'quantity'      => 'required|integer|min:1',
                    'unit_price'    => 'nullable|numeric|min:0',
                    'description'   => 'nullable|string|max:255',
                ]);

                $line = $this->manualLineItem($invoice, $request);
                if (!$line) {
                    return response()->json(['success' => false, 'message' => 'Choose a product or fee, and give a description for a custom item.'], 422);
                }
                InvoiceLineItems::create($line);
                break;

            case 'remove_line_item':
                $request->validate(['line_item_id' => 'required|integer']);
                // On a draft only lines added by hand (no order behind them) can be removed.
                // On an unpaid finalized invoice any line can be corrected.
                InvoiceLineItems::where('invoice_id', $invoice->id)
                    ->where('id', $request->line_item_id)
                    ->when(!$editingFinalized, fn ($q) => $q->whereNull('order_id'))
                    ->delete();
                break;

            case 'reapply_pricing':
                if ($editingFinalized) {
                    return response()->json(['success' => false, 'message' => 'Pricing can only be re-applied to a draft.'], 422);
                }
                $this->reapplyPricing($invoice);
                break;

            case 'update_notes':
                $invoice->update(['notes' => $request->input('notes')]);
                break;

            case 'update_invoice_date':
                if ($editingFinalized) {
                    return response()->json(['success' => false, 'message' => 'The date of a finalized invoice cannot be changed.'], 422);
                }
                $request->validate(['invoice_date' => 'required|date']);
                $invoice->update(['invoice_date' => Carbon::parse($request->invoice_date)->format('Y-m-d')]);
                break;

            default:
                return response()->json(['success' => false, 'message' => 'Unknown action.'], 422);
        }

        $this->recomputeTotal($invoice);

        return response()->json(['success' => true, 'draft' => $this->serializeDraft($invoice->fresh())]);
    }

    /**
     * Step 3: Finalize — lock the draft, assign the permanent invoice number,
     * and mark all included orders/recurring_orders as invoiced.
     */
    public function finalize(Request $request)
    {
        $request->validate(['invoice_id' => 'required|integer']);

        $invoice = Invoice::draft()->find($request->invoice_id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Draft not found or already finalized.',
            ], 404);
        }

        $refs = InvoiceOrders::where('invoice_id', $invoice->id)->get();

        if ($refs->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot finalize an invoice with no orders.',
            ], 422);
        }

        $notes = $request->input('notes', $invoice->notes);

        // Keep the date the admin chose (draft default is the day the draft was created).
        $invoiceDate = $request->filled('invoice_date')
            ? Carbon::parse($request->input('invoice_date'))->format('Y-m-d')
            : ($invoice->invoice_date ? Carbon::parse($invoice->invoice_date)->format('Y-m-d') : now()->format('Y-m-d'));

        DB::transaction(function () use ($invoice, $refs, $notes, $invoiceDate) {
            $this->recomputeTotal($invoice);

            $invoice->update([
                'status'         => Invoice::STATUS_FINALIZED,
                'invoice_number' => Invoice::generateInvoiceNumber(),
                'payment_status' => 'pending',
                'invoice_date'   => $invoiceDate,
                'notes'          => $notes,
            ]);

            foreach ($refs as $ref) {
                if ($ref->invoiceable_type === Order::class) {
                    Order::where('id', $ref->invoiceable_id)->update(['invoice_id' => $invoice->id]);
                } else {
                    RecurringOrder::where('id', $ref->invoiceable_id)->update(['invoice_id' => $invoice->id]);
                }
            }
        });

        \Alert::success('Invoice #' . $invoice->invoice_number . ' generated. You can email it from the list below.')->flash();

        return response()->json([
            'success'      => true,
            'invoice_id'   => $invoice->id,
            'pdf_url'      => route('admin.invoice-generator.pdf', $invoice->id),
            'customer_url' => $this->customerInvoicesUrl($invoice),
        ]);
    }

    /** The customer page, scrolled to their invoices, where the invoice can be viewed and emailed. */
    private function customerInvoicesUrl(Invoice $invoice): ?string
    {
        return $invoice->customer_id
            ? route('customer.view', $invoice->customer_id) . '#invoices-section'
            : null;
    }

    /**
     * A finalized invoice that can still be corrected in place: not yet paid.
     * Its number and date stay as issued.
     */
    private function editable($invoiceId): ?Invoice
    {
        return Invoice::finalized()
            ->whereIn('payment_status', [Invoice::PENDING, Invoice::FAILED])
            ->find($invoiceId);
    }

    /**
     * Load a finalized invoice into the editor in edit mode.
     */
    public function editData($invoiceId)
    {
        $invoice = $this->editable($invoiceId);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found, or it is already paid and can no longer be edited.',
            ], 404);
        }

        return response()->json(['success' => true, 'draft' => $this->serializeDraft($invoice)]);
    }

    /**
     * Save corrections made to a finalized invoice. Lines, flat charges and notes are
     * already saved as they are edited; this recomputes the total and records the change.
     * The invoice number and date are left exactly as issued.
     */
    public function saveEdit(Request $request)
    {
        $request->validate(['invoice_id' => 'required|integer']);

        $invoice = $this->editable($request->invoice_id);

        if (!$invoice) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice not found, or it is already paid and can no longer be edited.',
            ], 404);
        }

        $previousTotal = (float) $invoice->total_amount;

        if ($request->has('notes')) {
            $invoice->update(['notes' => $request->input('notes')]);
        }

        $this->recomputeTotal($invoice);
        $invoice->refresh();

        \Log::info('Finalized invoice edited', [
            'invoice_id'     => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'user_id'        => auth()->id(),
            'previous_total' => $previousTotal,
            'new_total'      => (float) $invoice->total_amount,
        ]);

        \Alert::success('Invoice #' . $invoice->invoice_number . ' updated.')->flash();

        return response()->json([
            'success'        => true,
            'invoice_id'     => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'total'          => (float) $invoice->total_amount,
            'pdf_url'        => route('admin.invoice-generator.pdf', $invoice->id),
            'customer_url'   => $this->customerInvoicesUrl($invoice),
        ]);
    }

    /**
     * Load a saved draft back into the editor.
     */
    public function resumeDraft($invoiceId)
    {
        $invoice = Invoice::draft()->find($invoiceId);

        if (!$invoice) {
            return response()->json(['success' => false, 'message' => 'Draft not found.'], 404);
        }

        return response()->json(['success' => true, 'draft' => $this->serializeDraft($invoice)]);
    }

    /**
     * Delete a draft and release its reserved orders (children cascade on delete).
     */
    public function discardDraft(Request $request)
    {
        $request->validate(['invoice_id' => 'required|integer']);

        $invoice = Invoice::draft()->find($request->invoice_id);

        if (!$invoice) {
            return response()->json(['success' => false, 'message' => 'Draft not found or already finalized.'], 404);
        }

        $invoice->delete(); // FK cascade removes invoice_orders / line_items / flat_charges

        return response()->json(['success' => true]);
    }

    /**
     * Payment received: mark a finalized, unpaid invoice and every order and delivery on it
     * as paid. Idempotent, and no email is sent (account-holder invoices are sent by hand).
     */
    public function markPaid($invoiceId)
    {
        $invoice = Invoice::finalized()->whereNotNull('customer_id')->findOrFail($invoiceId);

        if ($invoice->payment_status === Invoice::PAID) {
            return response()->json(['success' => false, 'message' => 'This invoice is already marked paid.'], 422);
        }

        DB::transaction(function () use ($invoice) {
            $invoice->update(['payment_status' => Invoice::PAID, 'paid_at' => now()]);

            foreach (InvoiceOrders::where('invoice_id', $invoice->id)->get() as $link) {
                if ($link->invoiceable_type === RecurringOrder::class) {
                    RecurringOrder::where('id', $link->invoiceable_id)->update(['recurring_payment_status' => 1]);
                } else {
                    Order::where('id', $link->invoiceable_id)->update(['payment_status' => 'paid']);
                }
            }

            // Anything stamped with this invoice but missing from the pivot.
            Order::where('invoice_id', $invoice->id)->update(['payment_status' => 'paid']);
            RecurringOrder::where('invoice_id', $invoice->id)->update(['recurring_payment_status' => 1]);
        });

        \Log::info('Invoice marked paid', ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'user_id' => auth()->id()]);

        return response()->json(['success' => true, 'message' => "Invoice #{$invoice->invoice_number} marked as paid, along with its orders."]);
    }

    /**
     * Delete an account-holder invoice, draft or finalized, and release its orders and
     * deliveries so they can be invoiced again (lines, charges, pivot rows and email logs
     * cascade; orders.invoice_id is set null by the foreign key). A paid invoice is refused
     * because a recorded payment would be left pointing at nothing.
     */
    public function deleteInvoice($invoiceId)
    {
        $invoice = Invoice::whereNotNull('customer_id')->findOrFail($invoiceId);

        if ($invoice->payment_status === Invoice::PAID || DB::table('manual_payments')->where('invoice_id', $invoice->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'This invoice has a recorded payment, so it cannot be deleted.'], 422);
        }
        if (Invoice::where('parent_invoice_id', $invoice->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Other invoices depend on this one, so it cannot be deleted.'], 422);
        }

        $label = $invoice->isDraft() ? 'Draft' : '#' . $invoice->invoice_number;
        DB::transaction(fn () => $invoice->delete());

        return response()->json(['success' => true, 'message' => "Invoice {$label} deleted. Its orders can be invoiced again."]);
    }

    /**
     * Generate the consolidated invoice PDF.
     */
    public function downloadPdf($invoiceId)
    {
        $invoice = Invoice::with(['lineItems.product', 'lineItems.order', 'flatCharges'])->findOrFail($invoiceId);

        $invoiceOrders = InvoiceOrders::where('invoice_id', $invoice->id)->get();

        // Pull customer + reference info from the first linked order
        $customer = $invoice->customer;

        $subTotal = $invoice->lineItems->sum('total_price');
        $gstTotal = $invoice->gstTotal();
        $pstTotal = $invoice->pstTotal();
        $flatChargesTotal = $invoice->flatCharges->sum('amount');

        $pdf = Pdf::loadView('emails.invoice-pdf-consolidated', [
            'invoice'        => $invoice,
            'invoiceOrders'  => $invoiceOrders,
            'customer'       => $customer,
            'lineItems'      => $invoice->lineItems,
            'flatCharges'    => $invoice->flatCharges,
            'subTotal'       => $subTotal,
            'gstTotal'       => $gstTotal,
            'pstTotal'       => $pstTotal,
            'flatChargesTotal' => $flatChargesTotal,
            'totalAmount'    => $invoice->total_amount,
        ])->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('chroot', public_path());

        return $pdf->download($invoice->pdfFileName());
    }

    /**
     * Email a consolidated invoice (with PDF attached) to its customer.
     * Route to be wired later. Designed to never throw to the caller:
     * any failure is logged and returned as a JSON error so it can't break
     * a surrounding flow.
     */
    public function sendInvoiceEmail($invoiceId)
    {
        try {
            $invoice = Invoice::with(['lineItems.product', 'lineItems.order', 'flatCharges'])->findOrFail($invoiceId);

            // Consolidated invoices carry the customer directly (customer_id).
            $customer = $invoice->customer;

            // Fallback: derive the customer from the first linked order.
            if (!$customer) {
                $firstRef = InvoiceOrders::where('invoice_id', $invoice->id)->first();
                if ($firstRef) {
                    $sourceOrder = $firstRef->invoiceable_type === RecurringOrder::class
                        ? optional(RecurringOrder::find($firstRef->invoiceable_id))->order
                        : Order::find($firstRef->invoiceable_id);
                    $customer = $sourceOrder?->customer;
                }
            }

            // The customer's email field can hold several addresses; the invoice goes to all of them.
            $recipients = $customer ? $customer->emailAddresses() : [];
            $email = $recipients ? mb_substr(implode(', ', $recipients), 0, 255) : null;

            if (empty($recipients)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No customer email found for this invoice.',
                ], 422);
            }

            $invoiceOrders    = InvoiceOrders::where('invoice_id', $invoice->id)->get();
            $subTotal         = $invoice->lineItems->sum('total_price');
            $gstTotal         = $invoice->gstTotal();
            $pstTotal         = $invoice->pstTotal();
            $flatChargesTotal = $invoice->flatCharges->sum('amount');

            // Render the same PDF used for download, pass raw bytes to the Mailable.
            $pdfData = Pdf::loadView('emails.invoice-pdf-consolidated', [
                'invoice'          => $invoice,
                'invoiceOrders'    => $invoiceOrders,
                'customer'         => $customer,
                'lineItems'        => $invoice->lineItems,
                'flatCharges'      => $invoice->flatCharges,
                'subTotal'         => $subTotal,
                'gstTotal'         => $gstTotal,
                'pstTotal'         => $pstTotal,
                'flatChargesTotal' => $flatChargesTotal,
                'totalAmount'      => $invoice->total_amount,
            ])->setOption('isHtml5ParserEnabled', true)
                ->setOption('isRemoteEnabled', false)
                ->setOption('chroot', public_path())
                ->output();

            Mail::to($recipients)->send(new ConsolidatedInvoiceMail($invoice, $customer, $pdfData));

            $this->logInvoiceEmail($invoice->id, $email, InvoiceEmailLog::STATUS_SENT);

            return response()->json([
                'success' => true,
                'message' => 'Invoice emailed to ' . implode(', ', $recipients),
            ]);

        } catch (\Throwable $e) {
            \Log::error('Send consolidated invoice email failed: ' . $e->getMessage());

            $this->logInvoiceEmail($invoiceId, $email ?? null, InvoiceEmailLog::STATUS_FAILED, $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to send invoice email. Please try again.',
            ], 500);
        }
    }

    /**
     * Read-only: return this invoice's email send history as JSON (date,
     * recipient, status, who sent it). Read-only, so it cannot affect any
     * existing flow.
     */
    public function emailHistory($invoiceId)
    {
        $invoice = Invoice::findOrFail($invoiceId);

        $logs = $invoice->emailLogs()->with('sender')->get()->map(fn ($log) => [
            'sent_to'    => $log->sent_to,
            'status'     => $log->status,
            'error'      => $log->error_message,
            'sent_by'    => $log->sender->name ?? null,
            'created_at' => $log->pacificTime(),
        ]);

        return response()->json([
            'success' => true,
            'logs'    => $logs,
        ]);
    }

    /**
     * Record an invoice email send attempt. Deliberately never throws -- a
     * logging failure must never affect the send response the caller sees.
     */
    private function logInvoiceEmail($invoiceId, ?string $sentTo, string $status, ?string $errorMessage = null): void
    {
        try {
            InvoiceEmailLog::create([
                'invoice_id'    => $invoiceId,
                'sent_to'       => $sentTo ?? 'unknown',
                'sent_by'       => auth()->id(),
                'status'        => $status,
                'error_message' => $errorMessage,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Failed to record invoice email log: ' . $e->getMessage());
        }
    }

    // ===================== Helpers =====================

    /**
     * A line the admin adds by hand: a product, a fee or a custom item, for a chosen date.
     * It is not tied to an order (order_id null). The price defaults from the customer's
     * pricing and can be overridden. Returns null when the choice is not valid.
     */
    private function manualLineItem(Invoice $invoice, Request $request): ?array
    {
        $pricing = CustomerPricing::where('customer_id', $invoice->customer_id)->first();
        $date    = Carbon::parse($request->delivery_date)->format('Y-m-d');
        $qty     = (int) $request->quantity;
        $key     = $request->item;

        $productId = null;
        if (str_starts_with($key, 'product:')) {
            $product = Product::find((int) substr($key, 8));
            if (!$product) {
                return null;
            }
            $item = new OrderItem(['product_id' => $product->id, 'unit_price' => $product->price, 'amount_of_items' => $qty]);
            $item->setRelation('product', $product);
            $built       = $this->buildLineItem($item, $pricing, null, $date);
            $description = $built['description'];
            $unitPrice   = $built['unit_price'];
            $productId   = $product->id;
        } elseif ($key === 'fee:delivery') {
            $description = 'Delivery';
            $unitPrice   = ($pricing->delivery_mode ?? CustomerPricing::DELIVERY_NOVEX) === CustomerPricing::DELIVERY_FIXED ? (float) $pricing->delivery_fee : 0.0;
        } elseif ($key === 'fee:pickup') {
            $description = 'Pickup Fee';
            $unitPrice   = (float) ($pricing->pickup_fee ?? 0);
        } elseif ($key === 'fee:hazmat') {
            $description = 'Hazmat Fee';
            $unitPrice   = (float) ($pricing->hazmat_fee ?? 0);
        } elseif ($key === 'custom' && filled($request->description)) {
            $description = trim($request->description);
            $unitPrice   = 0.0;
        } else {
            return null;
        }

        if ($request->filled('unit_price')) {
            $unitPrice = (float) $request->unit_price;
        }

        return [
            'invoice_id'    => $invoice->id,
            'order_id'      => null,
            'product_id'    => $productId,
            'description'   => $description,
            'quantity'      => $qty,
            'unit_price'    => $unitPrice,
            'total_price'   => $unitPrice * $qty,
            'delivery_date' => $date,
        ];
    }

    private function buildLineItem($item, $pricing, $orderId, $deliveryDate = null): array
    {
        // One per-lb ice price per customer, for both pellets (1) and blocks (2).
        $isIce = in_array($item->product_id, [1, 2]);

        if ($isIce && $pricing && (float) $pricing->ice_price > 0) {
            $unitPrice = $pricing->ice_price;
        } elseif (!$isIce && $pricing) {
            $unitPrice = $item->unit_price;
        } else {
            // No ice price set. A pricing record can exist only for fees or delivery, with the
            // ice price left at 0, so 0 means "not set": use the product's default price.
            $unitPrice = $item->product?->price ?? $item->unit_price;
        }

        return [
            'order_id'      => $orderId,
            'product_id'    => $item->product_id,
            'description'   => $item->product->product_name ?? 'Product',
            'quantity'      => $item->amount_of_items,
            'unit_price'    => (float) $unitPrice,
            'total_price'   => (float) $unitPrice * $item->amount_of_items,
            'delivery_date' => $deliveryDate,
        ];
    }

    /**
     * Hazmat/delivery/pickup fees as per-order dated line items (product_id
     * null — not a box product, so PST never applies to these). Hazmat has
     * no per-order flag today, so it is charged on every order in the
     * invoice when the customer has a non-zero hazmat_fee, matching the
     * previous once-per-invoice behaviour but now itemised per delivery.
     *
     * Delivery depends on the customer's delivery_mode (novex when they have
     * no pricing row): fixed charges their delivery_fee, none charges nothing,
     * novex quotes it. Pickup orders never get a delivery row.
     */
    private function buildFeeLineItems($pricing, $customer, $order, $deliveryDate): array
    {
        $fees = [];
        $orderId = $order->id;

        if ($pricing && !empty($pricing->hazmat_fee) && (float) $pricing->hazmat_fee != 0) {
            $fees[] = $this->feeLineItem('Hazmat Fee', (float) $pricing->hazmat_fee, $orderId, $deliveryDate);
        }

        if ($order->pickup_delivery === 'delivery') {
            $mode = $pricing->delivery_mode ?? CustomerPricing::DELIVERY_NOVEX;

            if ($mode === CustomerPricing::DELIVERY_FIXED) {
                if ((float) $pricing->delivery_fee != 0) {
                    $fees[] = $this->feeLineItem('Delivery', (float) $pricing->delivery_fee, $orderId, $deliveryDate);
                }
            } elseif ($mode === CustomerPricing::DELIVERY_NOVEX) {
                // A $0 Delivery row is added when Novex can't quote, so the
                // price can be typed into the draft (the UI highlights it).
                $quote = $this->novexDeliveryQuote($customer, $order);
                $fees[] = $this->feeLineItem('Delivery', $quote ?? 0.0, $orderId, $deliveryDate);
            }
        }

        if ($order->pickup_delivery === 'pickup' && $pricing && !empty($pricing->pickup_fee) && (float) $pricing->pickup_fee != 0) {
            $fees[] = $this->feeLineItem('Pickup Fee', (float) $pricing->pickup_fee, $orderId, $deliveryDate);
        }

        return $fees;
    }

    /**
     * Novex delivery quote for an order: from the customer's pickup location
     * (supply_location_id) to the customer's address, weighed by the dry ice
     * on the order. Returns null when it can't be quoted.
     */
    private function novexDeliveryQuote($customer, $order): ?float
    {
        $pickup = $customer?->supplyLocation;

        if (!$pickup || !$customer->address || !$customer->city || !$customer->province || !$customer->postal_code) {
            return null;
        }

        $weight = $order->items->filter(fn ($item) => ($item->product->unit ?? null) !== 'box')
            ->sum('amount_of_items');

        $result = app(NovexQuoteService::class)->quote($pickup, [
            'name'        => $customer->name,
            'street'      => $customer->address,
            'unit'        => '',
            'city'        => $customer->city,
            'province'    => $customer->province,
            'postal_code' => $customer->postal_code,
            'contact'     => $customer->name ?: 'N/A',
            'phone'       => $customer->phone ?: 'N/A',
            'email'       => $customer->email ?: 'N/A',
        ], (float) $weight);

        return $result['amount'] ?? null;
    }

    private function feeLineItem(string $label, float $amount, $orderId, $deliveryDate): array
    {
        return [
            'order_id'      => $orderId,
            'product_id'    => null,
            'description'   => $label,
            'quantity'      => 1,
            'unit_price'    => $amount,
            'total_price'   => $amount,
            'delivery_date' => $deliveryDate,
        ];
    }

    /**
     * Distinct parent-order ids still referenced by a draft's pivot rows
     * (used to decide which line items to drop when an order is removed).
     */
    /**
     * Rebuild a draft's order lines and fees from the customer's CURRENT pricing, for the orders
     * already on the draft. Lines added by hand and manual flat charges / discounts are kept.
     * Prices or quantities that were typed over on an order line go back to the order's values.
     */
    private function reapplyPricing(Invoice $invoice): void
    {
        $pricing  = CustomerPricing::where('customer_id', $invoice->customer_id)->first();
        $customer = Customer::with('supplyLocation')->find($invoice->customer_id);

        DB::transaction(function () use ($invoice, $pricing, $customer) {
            InvoiceLineItems::where('invoice_id', $invoice->id)->whereNotNull('order_id')->delete();

            foreach (InvoiceOrders::where('invoice_id', $invoice->id)->get() as $ref) {
                if ($ref->invoiceable_type === RecurringOrder::class) {
                    $occurrence = RecurringOrder::with('order.items.product')->find($ref->invoiceable_id);
                    $order      = $occurrence?->order;
                    $date       = $occurrence?->scheduled_delivery_date;
                } else {
                    $order = Order::with('items.product')->find($ref->invoiceable_id);
                    $date  = $order?->delivery_date;
                }
                if (!$order) {
                    continue;
                }

                $lines = [];
                foreach ($order->items as $item) {
                    $lines[] = $this->buildLineItem($item, $pricing, $order->id, $date);
                }
                foreach ($this->buildFeeLineItems($pricing, $customer, $order, $date) as $fee) {
                    $lines[] = $fee;
                }
                foreach ($lines as $li) {
                    InvoiceLineItems::create([
                        'invoice_id'    => $invoice->id,
                        'order_id'      => $li['order_id'],
                        'product_id'    => $li['product_id'],
                        'description'   => $li['description'],
                        'quantity'      => $li['quantity'],
                        'unit_price'    => $li['unit_price'],
                        'total_price'   => $li['total_price'],
                        'delivery_date' => $li['delivery_date'] ?? null,
                    ]);
                }
            }

            // "Other charges" comes from pricing; discounts and charges added by hand stay.
            InvoiceFlatCharges::where('invoice_id', $invoice->id)->where('charge_key', 'other_charges')->delete();
            if ($pricing && !empty($pricing->other_charges) && (float) $pricing->other_charges != 0) {
                InvoiceFlatCharges::create([
                    'invoice_id' => $invoice->id,
                    'charge_key' => 'other_charges',
                    'label'      => null,
                    'amount'     => (float) $pricing->other_charges,
                ]);
            }
        });
    }

    /** [order id the lines carry, delivery date] for an order or a standing-order delivery. */
    private function deliveryKey(string $type, $id): ?array
    {
        if ($type === RecurringOrder::class) {
            $delivery = RecurringOrder::find($id);

            return $delivery ? [(int) $delivery->order_id, Carbon::parse($delivery->scheduled_delivery_date)->toDateString()] : null;
        }

        $order = Order::find($id);

        return $order ? [(int) $order->id, Carbon::parse($order->delivery_date)->toDateString()] : null;
    }

    /** Delete the lines (ice and fees) of one delivery that has just been taken off the invoice. */
    private function removeDeliveryLines(Invoice $invoice, array $delivery): void
    {
        [$orderId, $date] = $delivery;

        $lines = InvoiceLineItems::where('invoice_id', $invoice->id)
            ->where('order_id', $orderId)
            ->whereDate('delivery_date', $date)
            ->get();

        // If another entry still on the invoice is the same order on the same day, only one
        // set of lines belongs to the removed one.
        $shared = InvoiceOrders::where('invoice_id', $invoice->id)->get()
            ->contains(fn ($ref) => $this->deliveryKey($ref->invoiceable_type, $ref->invoiceable_id) === $delivery);

        if ($shared) {
            $lines = $lines->groupBy(fn ($line) => $line->product_id . '|' . $line->description)
                ->filter(fn ($same) => $same->count() > 1)
                ->map(fn ($same) => $same->last());
        }

        InvoiceLineItems::whereIn('id', $lines->pluck('id'))->delete();
    }

    private function draftParentOrderIds(Invoice $invoice): array
    {
        $ids = [];
        foreach (InvoiceOrders::where('invoice_id', $invoice->id)->get() as $ref) {
            if ($ref->invoiceable_type === Order::class) {
                $ids[] = $ref->invoiceable_id;
            } else {
                $recurring = RecurringOrder::find($ref->invoiceable_id);
                if ($recurring) {
                    $ids[] = $recurring->order_id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    private function generateInvoiceNumber(): string
    {
        return Invoice::generateInvoiceNumber();
    }

    /**
     * Keep invoices.total_amount in sync with line items (+ their live
     * GST/PST) and flat charges.
     */
    private function recomputeTotal(Invoice $invoice): void
    {
        $lineItems = InvoiceLineItems::with('product')->where('invoice_id', $invoice->id)->get();
        $sub  = $lineItems->sum('total_price');
        $gst  = $invoice->gstTotal();
        $pst  = $invoice->pstTotal();
        $flat = InvoiceFlatCharges::where('invoice_id', $invoice->id)->sum('amount');
        $invoice->update(['total_amount' => round($sub + $gst + $pst + $flat, 2)]);
    }

    /**
     * Turn a draft Invoice (+ children) into the JSON shape the editor expects.
     */
    private function serializeDraft(Invoice $invoice): array
    {
        $invoice->loadMissing(['lineItems.product', 'flatCharges']);

        $orderRefs = [];
        $dates = [];

        foreach (InvoiceOrders::where('invoice_id', $invoice->id)->get() as $ref) {
            if ($ref->invoiceable_type === RecurringOrder::class) {
                $rec    = RecurringOrder::with('order')->find($ref->invoiceable_id);
                $parent = $rec?->order;
                $date   = $rec?->scheduled_delivery_date;
                $label  = 'Recurring #' . $ref->invoiceable_id
                    . ' (Order #' . str_pad($parent->id ?? 0, 4, '0', STR_PAD_LEFT) . ')';
            } else {
                $order = Order::find($ref->invoiceable_id);
                $date  = $order?->delivery_date;
                $label = 'Order #' . $ref->invoiceable_id;
            }

            if ($date) {
                $dates[] = Carbon::parse($date);
            }

            // Other invoices this order is already on (only possible when the admin chose to
            // include invoiced orders), and whether it is marked paid.
            $otherInvoices = Invoice::whereIn('id', InvoiceOrders::where('invoiceable_type', $ref->invoiceable_type)
                    ->where('invoiceable_id', $ref->invoiceable_id)
                    ->where('invoice_id', '!=', $invoice->id)
                    ->select('invoice_id'))
                ->get()
                ->map(fn ($i) => $i->isDraft() ? 'draft #' . $i->id : '#' . $i->invoice_number)
                ->all();
            $markedPaid = $ref->invoiceable_type === RecurringOrder::class
                ? !empty($rec?->recurring_payment_status)
                : (($order->payment_status ?? null) === 'paid');

            $orderRefs[] = [
                'invoiceable_type' => $ref->invoiceable_type,
                'invoiceable_id'   => $ref->invoiceable_id,
                'order_type'       => $ref->order_type,
                'label'            => $label,
                'delivery_date'    => $date ? Carbon::parse($date)->format('Y-m-d H:i') : '',
                'also_on'          => $otherInvoices,
                'marked_paid'      => $markedPaid,
            ];
        }

        // Flag a one-time order that falls on the same day as a recurring delivery: it may be a
        // genuine extra order, or a duplicate / cancelled one, so the admin should look.
        $datesOf = fn ($type) => collect($orderRefs)->where('order_type', $type)
            ->map(fn ($r) => substr($r['delivery_date'], 0, 10))->filter()->all();
        $oneTimeDates   = $datesOf('one_time');
        $recurringDates = $datesOf('recurring');
        foreach ($orderRefs as &$ref) {
            $day = substr($ref['delivery_date'], 0, 10);
            $ref['possible_duplicate'] = $day !== ''
                && in_array($day, $ref['order_type'] === 'one_time' ? $recurringDates : $oneTimeDates, true);
        }
        unset($ref);

        // Chronological; within a date the Delivery row comes first, then creation order.
        $orderRefs = collect($orderRefs)->sortBy('delivery_date')->values()->all();

        $lineItems = $invoice->lineItems
            ->sortBy(fn ($li) => sprintf(
                '%s-%d-%08d',
                $li->delivery_date ? Carbon::parse($li->delivery_date)->format('Ymd') : '00000000',
                strcasecmp(trim($li->description), 'Delivery') === 0 ? 0 : 1,
                $li->id
            ))
            ->map(fn ($li) => [
            'id'            => $li->id,
            'order_id'      => $li->order_id,
            'product_id'    => $li->product_id,
            'manual'        => is_null($li->order_id),
            'description'   => $li->description,
            'quantity'      => $li->quantity,
            'unit_price'    => (float) $li->unit_price,
            'total_price'   => (float) $li->total_price,
            'delivery_date' => $li->delivery_date ? Carbon::parse($li->delivery_date)->format('Y-m-d') : null,
            'gst'           => (float) $li->gst,
            'pst'           => (float) $li->pst,
        ])->values()->all();

        $flatCharges = $invoice->flatCharges->map(fn ($fc) => [
            'id'         => $fc->id,
            'charge_key' => $fc->charge_key,
            'label'      => $fc->label,
            'amount'     => (float) $fc->amount,
        ])->values()->all();

        $subTotal  = $invoice->lineItems->sum('total_price');
        $gstTotal  = $invoice->gstTotal();
        $pstTotal  = $invoice->pstTotal();
        $flatTotal = $invoice->flatCharges->sum('amount');

        return [
            'id'           => $invoice->id,
            'status'       => $invoice->status,
            'invoice_number' => $invoice->invoice_number,
            'customer_id'  => $invoice->customer_id,
            'notes'        => $invoice->notes,
            'invoice_date' => $invoice->invoice_date ? Carbon::parse($invoice->invoice_date)->format('Y-m-d') : '',
            'period_start' => $invoice->period_start ? Carbon::parse($invoice->period_start)->format('Y-m-d') : null,
            'period_end'   => $invoice->period_end ? Carbon::parse($invoice->period_end)->format('Y-m-d') : null,
            'start_date'   => $dates ? collect($dates)->min()->format('Y-m-d') : '',
            'end_date'     => $dates ? collect($dates)->max()->format('Y-m-d') : '',
            'order_refs'   => $orderRefs,
            'line_items'   => $lineItems,
            'flat_charges' => $flatCharges,
            'totals'       => [
                'sub_total'  => round($subTotal, 2),
                'gst_total'  => round($gstTotal, 2),
                'pst_total'  => round($pstTotal, 2),
                'flat_total' => round($flatTotal, 2),
                'total'      => round($subTotal + $gstTotal + $pstTotal + $flatTotal, 2),
            ],
        ];
    }


    public function viewInvoice($invoiceId)
    {
        if (!request()->ajax()) {
            return redirect()->back()->with('error', 'Direct access not allowed.');
        }


        $invoice = Invoice::with(['lineItems.product', 'lineItems.order', 'flatCharges'])->findOrFail($invoiceId);

        $invoiceOrders = InvoiceOrders::where('invoice_id', $invoice->id)->get();

        // Pull customer + reference info from the first linked order
        $customer = $invoice->customer;

        $subTotal = $invoice->lineItems->sum('total_price');
        $gstTotal = $invoice->gstTotal();
        $pstTotal = $invoice->pstTotal();
        $flatChargesTotal = $invoice->flatCharges->sum('amount');

        if (request()->ajax()) {
            return view('emails.invoice-pdf-consolidated', [
                'invoice'        => $invoice,
                'invoiceOrders'  => $invoiceOrders,
                'customer'       => $customer,
                'lineItems'      => $invoice->lineItems,
                'flatCharges'    => $invoice->flatCharges,
                'subTotal'       => $subTotal,
                'gstTotal'       => $gstTotal,
                'pstTotal'       => $pstTotal,
                'flatChargesTotal' => $flatChargesTotal,
                'totalAmount'    => $invoice->total_amount,
            ])->render();
        }

        abort(403);
    }

}

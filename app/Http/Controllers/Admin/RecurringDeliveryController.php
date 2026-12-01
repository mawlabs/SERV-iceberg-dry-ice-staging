<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\RecurringOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Editing one delivery of a standing order. A change can apply to just that delivery, or to it and
 * every later delivery of the standing order. Deliveries that are already invoiced are never edited.
 */
class RecurringDeliveryController extends Controller
{
    /** Statuses of a delivery that can still be edited (a delivered one may need its date corrected). */
    private const EDITABLE = [RecurringOrder::OPEN, RecurringOrder::COMPLETED];

    public function editModal($id)
    {
        $delivery = RecurringOrder::findOrFail($id);
        $order    = $delivery->order; // the standing order with this delivery's own changes applied
        abort_unless($order && $order->origin === 'manual', 404);

        $item     = $order->items->first();
        $products = Product::where('available_to_account_holders', true)
            ->when($item?->product_id, fn ($q) => $q->orWhere('id', $item->product_id))
            ->get();

        $lockedReason = null;
        if ($delivery->isInAnyInvoice()) {
            $lockedReason = 'This delivery is on an invoice. Remove it from the invoice first (Edit invoice), then change it here.';
        } elseif (!in_array($delivery->status, self::EDITABLE, true)) {
            $lockedReason = 'This delivery is ' . $delivery->status . ' and can no longer be edited.';
        }

        $deliveryAt = Carbon::parse($delivery->scheduled_delivery_date)->setTimeFrom(Carbon::parse($order->delivery_date));

        return view('vendor.backpack.crud.inc.delivery_edit_modal', [
            'delivery'     => $delivery,
            'order'        => $order,
            'products'     => $products,
            'values'       => [
                'delivery_date'   => $deliveryAt->format('Y-m-d'),
                'delivery_time'   => $deliveryAt->format('H:i'),
                'product_id'      => $item?->product_id,
                'amount'          => $item?->amount_of_items,
                'po_number'       => $order->po,
                'pickup_delivery' => $order->pickup_delivery,
                'notes'           => $order->notes,
            ],
            'changedFromSeries' => !empty($delivery->overrides),
            'lockedReason'      => $lockedReason,
        ]);
    }

    public function update(Request $request, $id)
    {
        $data = $request->validate([
            'scope'           => 'required|in:this,future',
            'delivery_date'   => 'required|date',
            'delivery_time'   => 'required|date_format:H:i',
            'product_id'      => 'required|exists:products,id',
            'amount'          => 'required|numeric|min:1',
            'po_number'       => 'nullable|string|max:255',
            'pickup_delivery' => 'required|in:pickup,delivery',
            'notes'           => 'nullable|string',
        ]);

        $delivery = RecurringOrder::findOrFail($id);
        $series   = Order::with('items.product')->findOrFail($delivery->order_id); // the standing order itself, unmodified

        if ($series->origin !== 'manual') {
            return $this->fail('Only account-holder standing orders can be edited here.');
        }
        if ($delivery->isInAnyInvoice()) {
            return $this->fail('This delivery is on an invoice. Remove it from the invoice first, then change it.');
        }
        if (!in_array($delivery->status, self::EDITABLE, true)) {
            return $this->fail('This delivery is ' . $delivery->status . ' and can no longer be edited.');
        }
        if ((int) $data['product_id'] === 1 && (float) $data['amount'] < 15) {
            return $this->fail('Dry Ice Pellets requires a minimum order of 15 lbs.');
        }

        try {
            $message = DB::transaction(fn () => $data['scope'] === 'this'
                ? $this->applyToThisDelivery($delivery, $series, $data)
                : $this->applyToThisAndFuture($delivery, $series, $data));
        } catch (\Throwable $e) {
            \Log::error('Delivery edit failed', ['delivery' => $id, 'error' => $e->getMessage()]);
            return $this->fail('The delivery could not be saved: ' . $e->getMessage(), 500);
        }

        return response()->json(['success' => true, 'message' => $message]);
    }

    /** Only this delivery changes: the differences from the standing order are stored on the delivery. */
    private function applyToThisDelivery(RecurringOrder $delivery, Order $series, array $data): string
    {
        $base     = $this->seriesValues($series);
        $incoming = $this->incomingValues($data);

        $overrides = [];
        foreach ($incoming as $field => $value) {
            if ($this->differs($field, $value, $base[$field])) {
                $overrides[$field] = $value;
            }
        }

        $delivery->overrides = $overrides ?: null;
        $delivery->scheduled_delivery_date = Carbon::parse($data['delivery_date'])->toDateString();
        $delivery->save();

        return 'This delivery was updated. The standing order and its other deliveries are unchanged.';
    }

    /**
     * This delivery and every later one change. Earlier deliveries keep their history: when there
     * are any, the standing order is split. The old one ends, and a new one (with the new values)
     * takes over this delivery and the later open ones.
     */
    private function applyToThisAndFuture(RecurringOrder $delivery, Order $series, array $data): string
    {
        $originalDate = Carbon::parse($delivery->scheduled_delivery_date)->toDateString();
        $incoming     = $this->incomingValues($data);

        $hasHistory = RecurringOrder::where('order_id', $series->id)
            ->whereDate('scheduled_delivery_date', '<', $originalDate)
            ->exists();

        // Later deliveries that follow the series: open, not on an invoice.
        $followers = RecurringOrder::where('order_id', $series->id)
            ->whereDate('scheduled_delivery_date', '>=', $originalDate)
            ->where('status', RecurringOrder::OPEN)
            ->get()
            ->reject(fn (RecurringOrder $r) => $r->isInAnyInvoice());
        // The delivery being edited follows too, even if it is already delivered.
        if (!$followers->contains('id', $delivery->id)) {
            $followers->push($delivery);
        }

        if (!$hasHistory) {
            $target = $series; // nothing before it yet: just change the standing order itself
            $this->writeSeriesValues($target, $incoming, null);
            $note = 'The standing order was updated.';
        } else {
            $target = $series->replicate();
            $target->forceFill([
                'legacy_id'        => null,
                'submission_token' => null,
                'invoice_id'       => null,
                'payment_status'   => null,
                'novex_order_id'   => null,
                'push'             => 0,
                'status'           => Order::VALID,
                'created_by'       => auth()->id(),
                'delivery_date'    => Carbon::parse($originalDate . ' ' . $incoming['time']),
            ]);
            $target->save();

            $item = $series->items->first();
            OrderItem::create([
                'order_id'        => $target->id,
                'product_id'      => $incoming['product_id'],
                'amount_of_items' => $incoming['amount'],
                'unit_price'      => (int) $incoming['product_id'] === (int) $item?->product_id
                    ? $item->unit_price
                    : (Product::find($incoming['product_id'])?->price ?? 0),
            ]);
            $this->writeSeriesValues($target, $incoming, true);

            // The old standing order ends here. Its earlier deliveries stay as they were, and
            // billing follows each delivery's own status. A plain update avoids cascading to them.
            DB::table('orders')->where('id', $series->id)->update(['status' => Order::CANCELLED]);
            $note = 'The standing order was split: deliveries up to ' . Carbon::parse($originalDate)->subDay()->format('M j')
                . ' stay as they were, and a new standing order carries this and the later deliveries.';
        }

        foreach ($followers as $follower) {
            $follower->forceFill(['order_id' => $target->id, 'overrides' => null])->save();
        }

        // A changed date moves this one delivery only (the series keeps its weekday).
        if ($data['delivery_date'] !== $originalDate) {
            $delivery->refresh();
            $delivery->scheduled_delivery_date = Carbon::parse($data['delivery_date'])->toDateString();
            $delivery->save();
            $note .= ' The new date applies to this delivery only.';
        }

        return $note . ' (' . $followers->count() . ' ' . ($followers->count() === 1 ? 'delivery' : 'deliveries') . ' now follow the new values.)';
    }

    private function seriesValues(Order $series): array
    {
        $item = $series->items->first();

        return [
            'product_id'      => $item?->product_id,
            'amount'          => $item?->amount_of_items,
            'po'              => $series->po,
            'pickup_delivery' => $series->pickup_delivery,
            'notes'           => $series->notes,
            'time'            => Carbon::parse($series->delivery_date)->format('H:i'),
        ];
    }

    private function incomingValues(array $data): array
    {
        return [
            'product_id'      => (int) $data['product_id'],
            'amount'          => (float) $data['amount'],
            'po'              => filled($data['po_number'] ?? null) ? trim($data['po_number']) : null,
            'pickup_delivery' => $data['pickup_delivery'],
            'notes'           => filled($data['notes'] ?? null) ? $data['notes'] : null,
            'time'            => $data['delivery_time'],
        ];
    }

    private function differs(string $field, $incoming, $base): bool
    {
        return match ($field) {
            'product_id' => (int) $incoming !== (int) $base,
            'amount'     => abs((float) $incoming - (float) $base) > 0.0001,
            'po', 'notes' => (string) $incoming !== (string) $base,
            default      => $incoming !== $base,
        };
    }

    /** Write the new values onto a standing order (po, pickup/delivery, notes, time, first item). */
    private function writeSeriesValues(Order $order, array $v, ?bool $itemAlreadyWritten): void
    {
        $order->po              = $v['po'];
        $order->pickup_delivery = $v['pickup_delivery'];
        $order->notes           = $v['notes'];
        $order->delivery_date   = Carbon::parse($order->delivery_date)->setTimeFromTimeString($v['time']);
        $order->save();

        if (!$itemAlreadyWritten) {
            $item = $order->items()->first();
            if ($item) {
                $price = (int) $item->product_id === $v['product_id'] ? $item->unit_price : (Product::find($v['product_id'])?->price ?? $item->unit_price);
                $item->update(['product_id' => $v['product_id'], 'amount_of_items' => $v['amount'], 'unit_price' => $price]);
            }
        }
    }

    private function fail(string $message, int $status = 422)
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}

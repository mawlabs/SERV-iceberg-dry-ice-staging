<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecurringOrder extends Model
{
    const OPEN = 'open';
    const COMPLETED = 'completed';
    const CANCELLED = 'cancelled';

    protected $fillable = [
        'order_id',
        'scheduled_delivery_date',
        'status',
        'recurring_payment_status',
        'invoice_id',
        'overrides',
    ];

    protected $casts = [
        'scheduled_delivery_date' => 'date',
        'overrides'               => 'array',
    ];

    /**
     * A delivery can differ from its standing order (a different amount, PO, time...). Everything
     * that reads the standing order through a delivery ($delivery->order->items, ->po, ...) gets
     * the standing order with this delivery's changes applied, so invoices, bills of lading,
     * summaries and the courier booking all use the right values. The result is a copy: it is
     * never saved, and the standing order itself is not changed.
     */
    public function getRelationValue($key)
    {
        $value = parent::getRelationValue($key);

        if ($key === 'order' && $value && !empty($this->overrides)) {
            return $this->orderWithOverrides($value);
        }

        return $value;
    }

    private function orderWithOverrides(Order $order): Order
    {
        $ov   = $this->overrides;
        $copy = clone $order;

        foreach (['po', 'pickup_delivery', 'notes'] as $field) {
            if (array_key_exists($field, $ov)) {
                $copy->setAttribute($field, $ov[$field]);
            }
        }

        if (!empty($ov['time']) && $this->scheduled_delivery_date) {
            $copy->setAttribute('delivery_date', $this->scheduled_delivery_date->copy()->setTimeFromTimeString($ov['time']));
        }

        if (array_key_exists('product_id', $ov) || array_key_exists('amount', $ov)) {
            $items = $order->items->map(function (OrderItem $item, $index) use ($ov) {
                if ($index > 0) {
                    return $item;
                }
                $changed = clone $item;
                if (array_key_exists('product_id', $ov) && (int) $ov['product_id'] !== (int) $item->product_id) {
                    $product = Product::find($ov['product_id']);
                    $changed->setAttribute('product_id', $ov['product_id']);
                    $changed->setAttribute('unit_price', $product?->price ?? $item->unit_price);
                    $changed->setRelation('product', $product);
                }
                if (array_key_exists('amount', $ov)) {
                    $changed->setAttribute('amount_of_items', $ov['amount']);
                }
                return $changed;
            });
            $copy->setRelation('items', $items);
        }

        return $copy;
    }


    /** On any invoice, draft or finalized. */
    public function isInAnyInvoice(): bool
    {
        return !is_null($this->invoice_id)
            || InvoiceOrders::where('invoiceable_type', self::class)->where('invoiceable_id', $this->id)->exists();
    }

    public function invoice()
    {
        return $this->morphOne(Invoice::class, 'invoiceable');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class, 'order_id', 'order_id');
    }
}

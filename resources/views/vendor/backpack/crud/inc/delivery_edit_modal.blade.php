{{-- Edit one delivery of a standing order. Loaded into #orderSummaryModal; saving is handled by the Orders page script. --}}
<div class="modal-header border-0">
    <h4 class="modal-title fw-bold">
        <i class="la la-edit mx-2"></i>
        Edit delivery &mdash; {{ $order->customer_name }}
        <small class="text-muted fs-6">standing order #{{ $delivery->order_id }}</small>
    </h4>
    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>

<form id="delivery-edit-form" onsubmit="return false;"
      data-url="{{ route('admin.orders.recurring.update-delivery', $delivery->id) }}"
      data-original-date="{{ $values['delivery_date'] }}">
    <div class="modal-body">
        @if($lockedReason)
            <div class="alert alert-warning">{{ $lockedReason }}</div>
        @elseif($changedFromSeries)
            <div class="alert alert-info py-2">This delivery already differs from its standing order.</div>
        @endif

        <fieldset @disabled((bool) $lockedReason)>
            <div class="row">
                <div class="col-lg-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="delivery-edit-date">Date</label>
                        <input type="date" class="form-control" id="delivery-edit-date" name="delivery_date" value="{{ $values['delivery_date'] }}" required>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="delivery-edit-time">Time</label>
                        <input type="time" class="form-control" id="delivery-edit-time" name="delivery_time" value="{{ $values['delivery_time'] }}" required>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold d-block">Pickup / Delivery</label>
                        <select class="form-select" name="pickup_delivery">
                            <option value="delivery" @selected($values['pickup_delivery'] === 'delivery')>Delivery</option>
                            <option value="pickup" @selected($values['pickup_delivery'] === 'pickup')>Pickup</option>
                        </select>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Product</label>
                        <select class="form-select" name="product_id">
                            @foreach($products as $product)
                                <option value="{{ $product->id }}" @selected((int) $values['product_id'] === $product->id)>{{ $product->product_name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="col-lg-3">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Amount</label>
                        <input type="number" class="form-control" name="amount" min="1" step="any" value="{{ (float) $values['amount'] }}" required>
                    </div>
                </div>
                <div class="col-lg-3">
                    <div class="mb-3">
                        <label class="form-label fw-bold">PO #</label>
                        <input type="text" class="form-control" name="po_number" value="{{ $values['po_number'] }}">
                    </div>
                </div>
                <div class="col-12">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Notes</label>
                        <textarea class="form-control" rows="3" name="notes">{{ $values['notes'] }}</textarea>
                    </div>
                </div>
            </div>
        </fieldset>
    </div>

    <div class="modal-footer border-0">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
        @unless($lockedReason)
            <button type="button" class="btn btn-primary" id="save-delivery-btn">Update</button>
        @endunless
    </div>
</form>

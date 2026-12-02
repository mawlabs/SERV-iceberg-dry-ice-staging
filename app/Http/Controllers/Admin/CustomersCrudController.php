<?php

namespace App\Http\Controllers\Admin;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerPricing;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\RecurringOrder;
use Carbon\Carbon;
use App\Models\SupplyLocation;
use Backpack\CRUD\app\Http\Controllers\CrudController;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use App\Http\Requests\CustomerRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Class CustomersCrudController
 * @package App\Http\Controllers\Admin
 */
class CustomersCrudController extends CrudController
{
    use \Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;
    use \Backpack\CRUD\app\Http\Controllers\Operations\ShowOperation;

    public function setup()
    {
        CRUD::setModel(\App\Models\Customer::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/customers');
        CRUD::setEntityNameStrings('customer', 'customers');
        CRUD::setCreateView('vendor.backpack.crud.customer-create');
    }

    protected function setupListOperation()
    {
        // Alphabetical by default, showing every customer instead of a page of 10.
        CRUD::orderBy('name', 'asc');
        CRUD::setDefaultPageLength(-1);

        CRUD::column('name');
        CRUD::column('alias');
        CRUD::column('email');
        CRUD::column('phone');
        CRUD::column('address');
        CRUD::column('city');
        CRUD::column('postal_code');
        CRUD::column('province');

        CRUD::addColumn([
            'name'     => 'payment_status',
            'label'    => 'Payment Status',
            'type'     => 'closure',
            'function' => function($entry) {
                return $entry->getPaymentStatusBadge();
            },
            'escaped'  => false,
        ]);

        CRUD::modifyColumn('payment_status', [
            'priority' => 1,
        ]);

        $this->crud->removeAllButtonsFromStack('line');
        $this->crud->addButtonFromView('line', 'view_button', 'view-button', 'beginning');
    }

    public function rules()
    {
        return [
            'name' => 'required|string',
            'email' => ['required', new \App\Rules\EmailList],
            'phone' => 'required|string',
            'address' => 'required|string',
            'city' => 'required|string',
            'postal_code' => 'required|string',
            'province' => 'required|string',
        ];
    }

    protected function setupCreateOperation()
    {
        CRUD::setValidation(CustomerRequest::class);

        CRUD::field('name');
        CRUD::field('email');
        CRUD::field('phone');
        CRUD::field('address');
        CRUD::field('city');
        CRUD::field('postal_code');
        CRUD::field('province')->type('enum')->options(['BC' => 'BC', 'AB' => 'AB']);
        CRUD::field('supply_location_id')
            ->type('select')
            ->entity('supplyLocation')
            ->model(SupplyLocation::class)
            ->attribute('name');
    }

    public function view($id)
    {
        $this->crud->hasAccessOrFail('update');

        $entry = Customer::with(['addresses' => function($query) {
            $query->where('is_active', 1)->orderBy('is_default', 'desc');
        },'invoices.emailLogs'])->findOrFail($id);
        return view('vendor.backpack.crud.customer-edit', [
            'entry' => $entry,
            'crud' => $this->crud,
            'pricing' => CustomerPricing::where('customer_id', $entry->id)->first(),
        ] + $this->orderOverview($entry) + $this->invoiceOverview($entry));
    }

    /**
     * The customer's invoices split into what is still owed, what is paid, and drafts,
     * with the totals shown at the top of the Invoices section.
     */
    private function invoiceOverview(Customer $customer): array
    {
        $invoices = $customer->invoices
            // Highest invoice number first (it is stored as text, so compare as a number); drafts last.
            ->sortByDesc(fn (Invoice $i) => sprintf('%d-%012d-%08d', $i->invoice_number === null ? 0 : 1, (int) $i->invoice_number, $i->id))
            ->values();

        $drafts      = $invoices->filter(fn (Invoice $i) => $i->status === Invoice::STATUS_DRAFT)->values();
        $finalized   = $invoices->reject(fn (Invoice $i) => $i->status === Invoice::STATUS_DRAFT);
        $paid        = $finalized->filter(fn (Invoice $i) => $i->payment_status === Invoice::PAID)->values();
        $outstanding = $finalized->reject(fn (Invoice $i) => $i->payment_status === Invoice::PAID)->values();

        return [
            'draftInvoices'       => $drafts,
            'outstandingInvoices' => $outstanding,
            'paidInvoices'        => $paid,
            'invoiceTotals'       => [
                'outstanding' => (float) $outstanding->sum('total_amount'),
                'paid'        => (float) $paid->sum('total_amount'),
            ],
        ];
    }

    /**
     * What the customer page shows about orders: standing (recurring) orders, what is
     * scheduled from today on, and what came before.
     */
    private function orderOverview(Customer $customer): array
    {
        $today = Carbon::today();
        $historyLimit = 150;

        $summary = fn (Order $o) => $o->items->map(fn ($i) => rtrim(rtrim(number_format((float) $i->amount_of_items, 2, '.', ''), '0'), '.') . ' ' . ($i->product->product_name ?? 'item'))->implode(', ');

        $standing = Order::where('customer_id', $customer->id)
            ->where('recurring', Order::RECURRING)
            ->with('items.product')
            ->get();

        // The next open delivery of each standing order.
        $nextByOrder = RecurringOrder::whereIn('order_id', $standing->pluck('id'))
            ->where('status', 'open')
            ->whereDate('scheduled_delivery_date', '>=', $today)
            ->orderBy('scheduled_delivery_date')
            ->get()
            ->groupBy('order_id')
            ->map(fn ($g) => $g->first());

        $standingRows = $standing
            ->sortBy(fn ($o) => [$o->status === Order::VALID ? 0 : 1, Carbon::parse($o->delivery_date)->dayOfWeekIso])
            ->map(fn (Order $o) => [
                'id'       => $o->id,
                'day'      => Carbon::parse($o->delivery_date)->format('l') . 's',
                'time'     => Carbon::parse($o->delivery_date)->format('g:i A'),
                'summary'  => $summary($o),
                'method'   => $o->pickup_delivery,
                'po'       => $o->po,
                'status'   => $o->status === Order::VALID ? 'Active' : 'Discontinued',
                'active'   => $o->status === Order::VALID,
                'next'     => isset($nextByOrder[$o->id]) ? Carbon::parse($nextByOrder[$o->id]->scheduled_delivery_date)->format('D, Y-m-d') : null,
                'next_id'  => $nextByOrder[$o->id]->id ?? null,
            ])->values()->all();

        // One-time orders and single deliveries of standing orders, side by side.
        $oneTime = Order::where('customer_id', $customer->id)
            ->where('recurring', '!=', Order::RECURRING)
            ->with('items.product')
            ->get()
            ->map(fn (Order $o) => [
                'date' => Carbon::parse($o->delivery_date), 'type' => 'One-time', 'summary' => $summary($o),
                'method' => $o->pickup_delivery, 'po' => $o->po, 'status' => $o->status, 'invoice_id' => $o->invoice_id,
            ]);

        $deliveries = RecurringOrder::whereIn('order_id', $standing->pluck('id'))
            ->with('order.items.product')
            ->get()
            ->map(function (RecurringOrder $r) use ($summary) {
                $own = $r->order; // the standing order with this delivery's own changes applied

                return [
                    'date' => Carbon::parse($r->scheduled_delivery_date)->setTimeFrom(Carbon::parse($own->delivery_date)),
                    'type' => 'Standing', 'summary' => $summary($own),
                    'method' => $own->pickup_delivery, 'po' => $own->po, 'status' => $r->status, 'invoice_id' => $r->invoice_id,
                ];
            });

        $all = $oneTime->concat($deliveries);

        $scheduled = $all
            ->filter(fn ($r) => $r['date']->gte($today) && in_array($r['status'], ['valid', 'open'], true))
            ->sortBy(fn ($r) => $r['date']->timestamp)->values();

        $past = $all->filter(fn ($r) => $r['date']->lt($today));
        $history = $past->sortByDesc(fn ($r) => $r['date']->timestamp)->take($historyLimit)->values();

        $invoiceNumbers = Invoice::finalized()
            ->whereIn('id', $scheduled->concat($history)->pluck('invoice_id')->filter()->unique())
            ->pluck('invoice_number', 'id');
        $withInvoice = fn ($rows) => $rows->map(fn ($r) => $r + ['invoice' => $invoiceNumbers[$r['invoice_id']] ?? null])->all();

        return [
            'standingOrders'   => $standingRows,
            'scheduledOrders'  => $withInvoice($scheduled),
            'orderHistory'     => $withInvoice($history),
            'historyTotal'     => $past->count(),
            'historyLimit'     => $historyLimit,
        ];
    }

    public function updateFromView($id, Request $request)
    {
        $this->crud->hasAccessOrFail('update');

        // Only the name is required. Imported customers often lack a phone, email or address,
        // so everything else is optional and whatever is provided gets saved.
        $request->validate([
            'name' => 'required|string|max:255',
            'alias' => 'nullable|string|max:255',
            'email' => ['nullable', new \App\Rules\EmailList, 'max:255'],
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'province' => 'nullable|in:BC,AB',
            'supply_location_id' => 'nullable|exists:' . (new SupplyLocation)->getTable() . ',id',
            'attention' => 'nullable|string|max:255',
        ] + self::PRICING_RULES);

        try {
            DB::beginTransaction();

            $customer = Customer::findOrFail($id);

            // Update customer inline address fields (for backward compatibility)
            // address, city and postal_code are NOT NULL columns, so a blank is stored as ''.
            $customer->update([
                'name' => trim($request->name),
                'alias' => filled($request->alias) ? trim($request->alias) : null,
                'email' => Customer::normalizeEmails($request->email),
                'phone' => filled($request->phone) ? trim($request->phone) : null,
                'address' => trim((string) $request->address),
                'city' => trim((string) $request->city),
                'postal_code' => trim((string) $request->postal_code),
                'province' => filled($request->province) ? $request->province : null,
                'supply_location_id' => filled($request->supply_location_id) ? $request->supply_location_id : null,
                'attention' => filled($request->attention) ? trim($request->attention) : null,
            ]);

            // The default address row needs all of its fields, so only the provided ones are
            // written to an existing row, and a new row is created only when the address is complete.
            $addressFields = array_filter([
                'address' => trim((string) $request->address),
                'city' => trim((string) $request->city),
                'postal_code' => trim((string) $request->postal_code),
                'province' => $request->province,
            ], fn ($value) => filled($value));

            // Update or create default address in customer_addresses table
            $defaultAddress = CustomerAddress::where('customer_id', $customer->id)
                ->where('is_default', 1)
                ->where('is_active', 1)
                ->first();

            if ($defaultAddress) {
                if ($addressFields) {
                    $defaultAddress->update($addressFields);
                }
            } elseif (count($addressFields) === 4) {
                CustomerAddress::create($addressFields + [
                    'customer_id' => $customer->id,
                    'address_label' => 'Primary Address',
                    'country' => 'Canada',
                    'is_default' => 1,
                    'is_active' => 1,
                ]);
            }

            // The pricing section sits on the same page and is saved by the same button.
            if ($request->boolean('pricing_form')) {
                $pricingResult = $this->storePricing((int) $id, $request->only(array_keys(self::PRICING_RULES)));
                if (!$pricingResult['ok']) {
                    DB::rollBack();
                    return back()->withInput()->with('customer_error', $pricingResult['message']);
                }
            }

            DB::commit();

            \Alert::success('Customer updated successfully.')->flash();
            return redirect()->route('customer.view', $id);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Customer update failed (customer ' . $id . '): ' . $e->getMessage());
            \Alert::error('Failed to update customer: ' . $e->getMessage())->flash();
            return back()->withInput()->with('customer_error', 'The customer could not be saved: ' . $e->getMessage());
        }
    }

    /**
     * Get all addresses for a customer (AJAX)
     */
    public function getCustomerAddresses($customerId)
    {
        try {
            $addresses = CustomerAddress::where('customer_id', $customerId)
                ->where('is_active', 1)
                ->orderBy('is_default', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'addresses' => $addresses
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load addresses: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Add new address for customer (AJAX)
     */
    public function addAddress(Request $request, $customerId)
    {
        $request->validate([
            'address_label' => 'required|string|max:100',
            'address' => 'required|string|max:255',
            'city' => 'required|string|max:100',
            'postal_code' => 'required|string|max:20',
            'province' => 'required|in:BC,AB',
            'unit' => 'nullable|string|max:50',
            'location_name' => 'nullable|string|max:255',
            'delivery_instructions' => 'nullable|string',
            'is_default' => 'nullable|boolean',
        ]);

        try {
            DB::beginTransaction();

            // If setting as default, unset other defaults
            if ($request->is_default) {
                CustomerAddress::where('customer_id', $customerId)
                    ->update(['is_default' => 0]);
            }

            $address = CustomerAddress::create([
                'customer_id' => $customerId,
                'address_label' => $request->address_label,
                'location_name' => $request->location_name,
                'address' => $request->address,
                'unit' => $request->unit,
                'city' => $request->city,
                'postal_code' => $request->postal_code,
                'province' => $request->province,
                'country' => 'Canada',
                'delivery_instructions' => $request->delivery_instructions,
                'is_default' => $request->is_default ?? 0,
                'is_active' => 1,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Address added successfully',
                'address' => $address
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to add address: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update existing address (AJAX)
     */
    public function updateAddress(Request $request, $customerId, $addressId)
    {
        $request->validate([
            'address_label' => 'required|string|max:100',
            'address' => 'required|string|max:255',
            'city' => 'required|string|max:100',
            'postal_code' => 'required|string|max:20',
            'province' => 'required|in:BC,AB',
            'unit' => 'nullable|string|max:50',
            'location_name' => 'nullable|string|max:255',
            'delivery_instructions' => 'nullable|string',
            'is_default' => 'nullable|boolean',
        ]);

        try {
            DB::beginTransaction();

            $address = CustomerAddress::where('customer_id', $customerId)
                ->where('id', $addressId)
                ->firstOrFail();

            // If setting as default, unset other defaults
            if ($request->is_default) {
                CustomerAddress::where('customer_id', $customerId)
                    ->where('id', '!=', $addressId)
                    ->update(['is_default' => 0]);
            }

            $address->update([
                'address_label' => $request->address_label,
                'location_name' => $request->location_name,
                'address' => $request->address,
                'unit' => $request->unit,
                'city' => $request->city,
                'postal_code' => $request->postal_code,
                'province' => $request->province,
                'delivery_instructions' => $request->delivery_instructions,
                'is_default' => $request->is_default ?? $address->is_default,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Address updated successfully',
                'address' => $address
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to update address: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete address (soft delete - AJAX)
     */
    public function deleteAddress($customerId, $addressId)
    {
        try {
            $address = CustomerAddress::where('customer_id', $customerId)
                ->where('id', $addressId)
                ->firstOrFail();

            // Check if address is used in any active orders
            $activeOrdersCount = \App\Models\Order::where('address_id', $addressId)
                ->whereIn('status', ['valid', 'skip'])
                ->count();

            if ($activeOrdersCount > 0) {
                return response()->json([
                    'success' => false,
                    'message' => "Cannot delete address. It's used in {$activeOrdersCount} active order(s)."
                ], 422);
            }

            // Soft delete
            $address->update(['is_active' => 0]);

            return response()->json([
                'success' => true,
                'message' => 'Address deleted successfully'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete address: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Set address as default (AJAX)
     */
    public function setDefaultAddress($customerId, $addressId)
    {
        try {
            DB::beginTransaction();

            // Unset all defaults for this customer
            CustomerAddress::where('customer_id', $customerId)
                ->update(['is_default' => 0]);

            // Set new default
            $address = CustomerAddress::where('customer_id', $customerId)
                ->where('id', $addressId)
                ->where('is_active', 1)
                ->firstOrFail();

            $address->update(['is_default' => 1]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Default address updated successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to set default address: ' . $e->getMessage()
            ], 500);
        }
    }

    public function deleteFromView($id)
    {
        $this->crud->hasAccessOrFail('delete');

        \App\Models\Customer::findOrFail($id)->delete();

        \Alert::success('Customer Deleted.')->flash();

        return redirect($this->crud->route);
    }

    public function searchCustomers(Request $request)
    {
        $query = $request->get('q', '');
        $page = $request->get('page', 1);
        $perPage = 20;

        $customersQuery = Customer::select([
            'id',
            'name',
            'email',
            'phone',
            'address',
            'city',
            'postal_code',
            'province'
        ]);

        if (!empty($query)) {
            $customersQuery->where(function($q) use ($query) {
                $q->where('email', 'LIKE', "%{$query}%");
            });
        }

        $customers = $customersQuery
            ->orderBy('email')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'customers' => $customers->items(),
            'has_more' => $customers->hasMorePages(),
            'total' => $customers->total()
        ]);
    }

    protected function setupUpdateOperation()
    {
        $this->setupCreateOperation();
    }


    public function customerPricing(){
        $customers = Customer::with('pricing')
            ->orderBy('name')
            ->get();

        return view('vendor.backpack.crud.customer-pricing', compact('customers'));
    }

    private const PRICING_RULES = [
        'ice_price' => 'nullable|numeric|min:0',
        // 'box_price' => 'nullable|numeric|min:0', // one ice_price now applies to all formats
        'hazmat_fee' => 'nullable|numeric|min:0',
        'delivery_fee' => 'nullable|numeric|min:0',
        'delivery_mode' => 'nullable|in:novex,fixed,none',
        'pickup_fee' => 'nullable|numeric|min:0',
        'other_charges' => 'nullable|numeric|min:0',
    ];

    public function customerPricingUpdate(Request $request, $customerId)
    {
        $result = $this->storePricing((int) $customerId, $request->validate(self::PRICING_RULES));

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Save a customer's pricing from already validated input. Shared by the Customer Pricing
     * grid and the customer page's single Save. Returns ['ok' => bool, 'message' => string].
     */
    private function storePricing(int $customerId, array $validated): array
    {
        $icePrice = (float)($validated['ice_price'] ?? 0);
        // $boxPrice = (float)($validated['box_price'] ?? 0);
        $hazmatFee = (float)($validated['hazmat_fee'] ?? 0);
        $deliveryMode = $validated['delivery_mode'] ?? CustomerPricing::DELIVERY_NOVEX;
        $pickupFee = (float)($validated['pickup_fee'] ?? 0);
        $otherCharges = (float)($validated['other_charges'] ?? 0);

        // The fixed amount only applies in fixed mode.
        $deliveryFee = $deliveryMode === CustomerPricing::DELIVERY_FIXED
            ? (float)($validated['delivery_fee'] ?? 0)
            : 0.0;

        if ($deliveryMode === CustomerPricing::DELIVERY_FIXED && $deliveryFee <= 0) {
            return ['ok' => false, 'message' => 'Enter a delivery amount for Fixed delivery, or choose Novex rate / No delivery.'];
        }

        $total =
            $icePrice +
            // $boxPrice +
            $hazmatFee +
            $deliveryFee +
            $pickupFee +
            $otherCharges;

        $pricing = CustomerPricing::where(
            'customer_id',
            $customerId
        )->first();

        // If everything is zero and delivery is the default (Novex), there is
        // nothing to store, so don't create a record.
        if ($total == 0 && $deliveryMode === CustomerPricing::DELIVERY_NOVEX) {

            if ($pricing) {
                $pricing->delete();
            }

            return ['ok' => true, 'message' => 'Pricing cleared successfully.'];
        }

        CustomerPricing::updateOrCreate(
            [
                'customer_id' => $customerId
            ],
            [
                'ice_price' => $icePrice,
                // 'box_price' => $boxPrice,
                'hazmat_fee' => $hazmatFee,
                'delivery_fee' => $deliveryFee,
                'delivery_mode' => $deliveryMode,
                'pickup_fee' => $pickupFee,
                'other_charges' => $otherCharges,
            ]
        );

        return ['ok' => true, 'message' => 'Customer pricing updated successfully.'];
    }

}

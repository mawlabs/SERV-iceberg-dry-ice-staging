@extends(backpack_view('blank'))

@section('header')
    <section class="container-fluid header d-flex justify-content-between align-items-center">
        <h2 class="title text-capitalize m-0">
            Uninvoiced Deliveries
        </h2>
        <a href="{{ route('admin.invoice-generator.index') }}" class="btn btn-add">
            <i class="la la-plus me-1"></i> Generate New Invoice
        </a>
    </section>
@endsection

@section('after_styles')
    <style>
        .btn-add {
            background-color: var(--tblr-primary);
            border: 1px solid var(--tblr-primary);
            color: var(--tblr-light);
            border-radius: 10px;
            box-shadow: 0px 4px 4px 0px rgba(0, 0, 0, 0.25);
            font-weight: 600;
        }
        .btn-add:hover {
            background-color: #0246a5;
            color: var(--tblr-light);
        }
    </style>
@endsection

@section('content')
    <div class="container-fluid">

        <form method="GET" action="{{ route('admin.invoice-generator.uninvoiced') }}" class="card p-3 mb-3">
            <div class="row g-2 align-items-end">
                <div class="col-md-4">
                    <label class="form-label small mb-0" for="f-customer">Customer</label>
                    <select id="f-customer" name="customer_id" class="form-select form-select-sm">
                        <option value="">All customers</option>
                        @foreach($customers as $customer)
                            <option value="{{ $customer->id }}" @selected((string) $filters['customer_id'] === (string) $customer->id)>{{ $customer->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-0" for="f-from">Delivered from</label>
                    <input type="date" id="f-from" name="from" class="form-control form-control-sm" value="{{ $filters['from'] }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-0" for="f-to">up to (default today)</label>
                    <input type="date" id="f-to" name="to" class="form-control form-control-sm" value="{{ $filters['to'] }}">
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <button type="submit" class="btn btn-primary w-100" title="Apply filters"><i class="la la-search"></i></button>
                    <a href="{{ route('admin.invoice-generator.uninvoiced') }}" class="btn btn-outline-secondary" title="Clear filters"><i class="la la-times"></i></a>
                </div>
            </div>
        </form>

        <div class="d-flex flex-wrap gap-4 mb-3">
            <div><span class="text-muted">Deliveries not yet invoiced:</span> <strong>{{ $total }}</strong></div>
            <div><span class="text-muted">Customers:</span> <strong>{{ count($groups) }}</strong></div>
        </div>

        @forelse($groups as $group)
            <div class="card p-3 mb-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h4 class="m-0">
                        <a href="{{ route('customer.view', $group['customer_id']) }}">{{ $group['customer'] }}</a>
                        <small class="text-muted fs-6">{{ $group['rows']->count() }} {{ \Illuminate\Support\Str::plural('delivery', $group['rows']->count()) }}</small>
                    </h4>
                    <a class="btn btn-add"
                       href="{{ route('admin.invoice-generator.index', [
                           'customer' => $group['customer_id'],
                           'start'    => \Carbon\Carbon::createFromTimestamp($group['first'])->toDateString(),
                           'end'      => \Carbon\Carbon::createFromTimestamp($group['last'])->toDateString(),
                       ]) }}">
                        <i class="la la-file-invoice-dollar me-1"></i> Generate invoice
                    </a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Order</th>
                            <th>Pickup / Delivery</th>
                            <th>PO #</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($group['rows'] as $row)
                            <tr>
                                <td>{{ $row['date']->format('Y-m-d') }} <small class="text-muted">{{ $row['date']->format('D g:i A') }}</small></td>
                                <td>{{ $row['type'] }}</td>
                                <td>{{ $row['summary'] }}</td>
                                <td class="text-capitalize">{{ $row['method'] }}</td>
                                <td>{{ $row['po'] }}</td>
                                <td>
                                    @if(in_array($row['status'], ['completed'], true))
                                        <span class="badge bg-success">Completed</span>
                                    @else
                                        <span class="badge bg-primary">Scheduled</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @empty
            <div class="card p-4 text-center text-muted">
                Every delivery up to {{ \Carbon\Carbon::parse($filters['to'])->format('Y-m-d') }} is on an invoice.
            </div>
        @endforelse
    </div>
@endsection

@push('after_scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (window.jQuery && jQuery.fn.select2) {
                jQuery('#f-customer').select2({ width: '100%', allowClear: true, placeholder: 'All customers' });
            }
        });
    </script>
@endpush

@extends(backpack_view('blank'))

@section('header')
    <section class="container-fluid header d-flex justify-content-between align-items-center">
        <h2 class="title text-capitalize m-0">Automation</h2>
    </section>
@endsection

@section('content')
    <div class="container-fluid">
        <form method="POST" action="{{ route('admin.automation.save') }}" id="automation-form">
            @csrf

            {{-- Settings --}}
            <div class="card p-4 mb-4">
                <div class="row g-4">
                    <div class="col-lg-6">
                        <h4 class="mb-2"><i class="la la-file-alt me-1"></i> Morning bill of lading email</h4>
                        <p class="text-muted small mb-2">
                            Each customer switched on below gets one email a day with a bill of lading for each of that day's deliveries.
                            It goes to their BOL email if one is set, otherwise to their normal email. Customers with no delivery that day get nothing.
                        </p>
                        <label class="form-label fw-bold" for="send_time">Send time (Pacific)</label>
                        <input type="time" class="form-control" id="send_time" name="send_time" value="{{ old('send_time', $sendTime) }}" style="max-width: 160px;" required>
                        <small class="text-muted d-block mt-1">
                            Sent the first time the scheduler runs on or after this time. The server currently runs it once a day just after
                            midnight, so a later time would never be reached; keep 00:00 until it runs more often.
                        </small>
                    </div>
                    <div class="col-lg-6">
                        <h4 class="mb-2"><i class="la la-file-invoice-dollar me-1"></i> Month-end draft invoices</h4>
                        <p class="text-muted small mb-2">
                            When a month ends, a draft invoice is built for each customer switched on below, with everything they have not been
                            invoiced for. You get one email listing them. Nothing is finalized or sent to customers.
                        </p>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="month_end_enabled" name="month_end_enabled" value="1" @checked($monthEndOn)>
                            <label class="form-check-label fw-bold" for="month_end_enabled">Build month-end drafts automatically</label>
                        </div>
                        @if($monthEndOn && $monthEndFrom)
                            <small class="text-muted d-block mt-1">On since {{ \Carbon\Carbon::createFromFormat('Y-m', $monthEndFrom)->format('F Y') }}; the first drafts come when that month ends.</small>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Customers --}}
            <div class="card p-4 mb-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h4 class="m-0">Customers</h4>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle">
                        <thead>
                        <tr>
                            <th>Customer</th>
                            <th class="text-center">BOL email</th>
                            <th style="min-width: 260px;">BOL address <small class="text-muted fw-normal">(blank = normal email)</small></th>
                            <th class="text-center">Deliveries today</th>
                            <th>Last BOL sent</th>
                            <th class="text-center">Month-end draft</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($customers as $customer)
                            <tr>
                                <td>
                                    <input type="hidden" name="customer_ids[]" value="{{ $customer->id }}">
                                    <a href="{{ route('customer.view', $customer->id) }}">{{ $customer->name }}</a>
                                    @if($customer->alias)<small class="text-muted"> ({{ $customer->alias }})</small>@endif
                                    <div class="small text-muted">{{ $customer->email ?: 'no email' }}</div>
                                </td>
                                <td class="text-center">
                                    <input class="form-check-input" type="checkbox" name="bol_auto_email[{{ $customer->id }}]" value="1"
                                           @checked(old('bol_auto_email.' . $customer->id, $customer->bol_auto_email))>
                                </td>
                                <td>
                                    <input type="text" class="form-control form-control-sm @error('bol_email.' . $customer->id) is-invalid @enderror"
                                           name="bol_email[{{ $customer->id }}]" value="{{ old('bol_email.' . $customer->id, $customer->bol_email) }}"
                                           placeholder="{{ $customer->email ?: 'name@company.com' }}">
                                </td>
                                <td class="text-center">{{ $todayCounts[$customer->id] ?? '' }}</td>
                                <td class="small">
                                    {{ isset($lastSent[$customer->id]) ? \Carbon\Carbon::parse($lastSent[$customer->id])->timezone('America/Vancouver')->format('Y-m-d H:i T') : '' }}
                                </td>
                                <td class="text-center">
                                    <input class="form-check-input" type="checkbox" name="auto_monthly_invoice[{{ $customer->id }}]" value="1"
                                           @checked(old('auto_monthly_invoice.' . $customer->id, $customer->auto_monthly_invoice))>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="text-end"><button type="submit" class="btn btn-primary">Save</button></div>
            </div>
        </form>

        {{-- Send now / build now --}}
        <div class="card p-4 mb-4">
            <div class="d-flex flex-wrap gap-3 align-items-center">
                <button type="button" class="btn btn-outline-primary" id="send-bol-now">
                    <i class="la la-paper-plane"></i> Send today's BOLs now
                </button>
                <span class="text-muted small">Sends to the switched-on customers with deliveries today ({{ $today->format('D, M j') }}) who have not had them yet.</span>
            </div>
            <div class="d-flex flex-wrap gap-3 align-items-center mt-3">
                <button type="button" class="btn btn-outline-secondary" id="run-month-end-now" @disabled($lastMonthDone)>
                    <i class="la la-file-invoice"></i> Build {{ \Carbon\Carbon::createFromFormat('Y-m', $lastMonth)->format('F Y') }} drafts now
                </button>
                <span class="text-muted small">
                    @if($lastMonthDone)
                        Already built for {{ \Carbon\Carbon::createFromFormat('Y-m', $lastMonth)->format('F Y') }}.
                    @else
                        Builds the drafts for last month straight away (works even when the automatic switch is off).
                    @endif
                </span>
            </div>
        </div>

        {{-- History --}}
        <div class="row">
            <div class="col-lg-8">
                <div class="card p-4 mb-4">
                    <h5>Recent BOL emails</h5>
                    @if($recentLogs->isEmpty())
                        <p class="text-muted m-0">None sent yet.</p>
                    @else
                        <table class="table table-sm mb-0">
                            <thead><tr><th>When</th><th>Customer</th><th>For</th><th>BOLs</th><th>To</th><th>Status</th></tr></thead>
                            <tbody>
                            @foreach($recentLogs as $log)
                                <tr>
                                    <td class="small">{{ $log->pacificTime() }}</td>
                                    <td>{{ $log->customer->name ?? '' }}</td>
                                    <td>{{ $log->delivery_date->format('M j') }}</td>
                                    <td>{{ $log->deliveries }}</td>
                                    <td class="small">{{ $log->sent_to }}</td>
                                    <td>
                                        @if($log->status === 'sent')
                                            <span class="badge bg-success">Sent{{ $log->sent_by ? ' by hand' : '' }}</span>
                                        @else
                                            <span class="badge bg-danger" title="{{ $log->error_message }}">Failed</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card p-4 mb-4">
                    <h5>Month-end runs</h5>
                    @if($runs->isEmpty())
                        <p class="text-muted m-0">None yet.</p>
                    @else
                        <ul class="list-unstyled m-0">
                            @foreach($runs as $run)
                                <li>{{ \Carbon\Carbon::createFromFormat('Y-m', $run->month)->format('F Y') }}: {{ $run->drafts_created }} draft(s), {{ $run->created_at->timezone('America/Vancouver')->format('M j H:i T') }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection

@push('after_scripts')
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        (function () {
            const csrf = document.querySelector('meta[name="csrf-token"]').content;

            @if($errors->any())
                Swal.fire({ title: 'Not saved', icon: 'error', html: {!! json_encode('<ul style="text-align:left">' . collect($errors->all())->map(fn ($m) => '<li>' . e($m) . '</li>')->implode('') . '</ul>') !!} });
            @endif

            function post(url, title, text, confirm) {
                Swal.fire({ title: title, text: text, icon: 'question', showCancelButton: true, confirmButtonText: confirm })
                    .then(result => {
                        if (!result.isConfirmed) return;
                        fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' } })
                            .then(r => r.json())
                            .then(data => Swal.fire(data.success ? 'Done' : 'Not done', data.message, data.success ? 'success' : 'info')
                                .then(() => window.location.reload()))
                            .catch(() => Swal.fire('Error', 'Something went wrong. Please try again.', 'error'));
                    });
            }

            document.getElementById('send-bol-now').addEventListener('click', () => post(
                '{{ route('admin.automation.send-bol-now') }}',
                "Send today's BOLs now?",
                'Customers switched on for the BOL email who have deliveries today, and have not had today\'s email yet, get it now. Save any changes above first.',
                'Yes, send them'
            ));

            const monthBtn = document.getElementById('run-month-end-now');
            if (!monthBtn.disabled) {
                monthBtn.addEventListener('click', () => post(
                    '{{ route('admin.automation.month-end-now') }}',
                    'Build last month\'s drafts now?',
                    'A draft invoice is built for each switched-on customer with anything not yet invoiced. Nothing is sent to customers; you get a summary email.',
                    'Yes, build them'
                ));
            }
        })();
    </script>
@endpush

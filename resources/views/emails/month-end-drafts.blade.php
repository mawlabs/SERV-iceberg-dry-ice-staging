<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; color: #222; font-size: 14px; line-height: 1.5;">
    <p>Hello,</p>

    @if(count($drafts))
        <p>
            {{ count($drafts) }} draft {{ count($drafts) === 1 ? 'invoice was' : 'invoices were' }} created for {{ $label }}.
            Nothing has been sent to customers. Review each draft, then finalize and email it from the Invoices page.
        </p>

        <table cellpadding="6" cellspacing="0" style="border-collapse: collapse; border: 1px solid #ccc; font-size: 13px;">
            <thead>
            <tr style="background: #f3f4f6;">
                <th align="left" style="border: 1px solid #ccc;">Customer</th>
                <th align="left" style="border: 1px solid #ccc;">Period</th>
                <th align="right" style="border: 1px solid #ccc;">Deliveries</th>
                <th align="right" style="border: 1px solid #ccc;">Total</th>
                <th align="left" style="border: 1px solid #ccc;"></th>
            </tr>
            </thead>
            <tbody>
            @foreach($drafts as $d)
                <tr>
                    <td style="border: 1px solid #ccc;">{{ $d['customer'] }}</td>
                    <td style="border: 1px solid #ccc;">
                        {{ \Carbon\Carbon::parse($d['period_start'])->format('M j') }} &ndash; {{ \Carbon\Carbon::parse($d['period_end'])->format('M j, Y') }}
                    </td>
                    <td align="right" style="border: 1px solid #ccc;">{{ $d['deliveries'] }}</td>
                    <td align="right" style="border: 1px solid #ccc;">${{ number_format($d['total'], 2) }}</td>
                    <td style="border: 1px solid #ccc;">
                        <a href="{{ route('admin.invoice-generator.index', ['draft' => $d['invoice_id']]) }}">Open draft</a>
                        @if($d['needs_price'])
                            <br><span style="color: #b45309;">Delivery price needed (Novex could not quote)</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>

        <p style="margin-top: 16px;">
            Total: <strong>${{ number_format(collect($drafts)->sum('total'), 2) }}</strong> &middot;
            <a href="{{ route('admin.invoice-generator.list', ['status' => 'drafts']) }}">All drafts on the Invoices page</a>
        </p>
    @else
        <p>No draft invoices were needed for {{ $label }}: every delivery was already invoiced.</p>
    @endif

    @if(count($failed))
        <p style="color: #b91c1c;">Drafts could not be built for:</p>
        <ul>
            @foreach($failed as $f)
                <li>{{ $f['customer'] }}: {{ $f['error'] }}</li>
            @endforeach
        </ul>
    @endif
</body>
</html>

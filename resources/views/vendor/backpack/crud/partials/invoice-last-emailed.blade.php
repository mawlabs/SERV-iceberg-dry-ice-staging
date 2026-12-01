{{-- When an invoice was last emailed, and to whom. Expects $invoice with its emailLogs loaded (newest first). --}}
@php
    $isDraftInvoice = $invoice->status === \App\Models\Invoice::STATUS_DRAFT;
    $latestLog      = $invoice->emailLogs->first();
    $lastSent       = $invoice->emailLogs->firstWhere('status', \App\Models\InvoiceEmailLog::STATUS_SENT);
    $lastFailed     = $latestLog && $latestLog->status === \App\Models\InvoiceEmailLog::STATUS_FAILED ? $latestLog : null;
@endphp
@if($isDraftInvoice)
    {{-- drafts are never emailed --}}
@elseif($lastSent)
    <span class="text-success">Sent {{ $lastSent->pacificTime() }}</span>
    <div class="text-muted">{{ $lastSent->sent_to }}</div>
@else
    <span class="text-muted">Never sent</span>
@endif
@if(!$isDraftInvoice && $lastFailed)
    <div class="text-danger">Last attempt failed {{ $lastFailed->pacificTime() }}</div>
@endif

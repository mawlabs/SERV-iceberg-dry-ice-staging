<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceEmailLog extends Model
{
    const STATUS_SENT = 'sent';
    const STATUS_FAILED = 'failed';

    protected $fillable = [
        'invoice_id',
        'sent_to',
        'sent_by',
        'status',
        'error_message',
    ];

    /** Pacific time (PST in winter, PDT in summer), e.g. "2026-11-12 06:30 PST". Stored times are UTC. */
    public function pacificTime(): string
    {
        return $this->created_at->copy()->timezone('America/Vancouver')->format('Y-m-d H:i T');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}

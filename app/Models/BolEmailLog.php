<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BolEmailLog extends Model
{
    public const STATUS_SENT   = 'sent';
    public const STATUS_FAILED = 'failed';

    protected $fillable = ['customer_id', 'delivery_date', 'deliveries', 'sent_to', 'status', 'error_message', 'sent_by'];

    protected $casts = ['delivery_date' => 'date'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** Pacific time, like the invoice send history. */
    public function pacificTime(): string
    {
        return $this->created_at->copy()->timezone(AutomationSetting::TIMEZONE)->format('Y-m-d H:i T');
    }
}

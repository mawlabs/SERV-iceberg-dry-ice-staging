<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One row per month whose draft invoices were built, so a month is never handled twice. */
class MonthEndRun extends Model
{
    protected $fillable = ['month', 'drafts_created', 'details'];

    protected $casts = ['details' => 'array'];
}

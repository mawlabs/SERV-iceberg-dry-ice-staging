<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Settings for the Automation page (BOL send time, month-end switch). Key/value. */
class AutomationSetting extends Model
{
    public const BOL_SEND_TIME      = 'bol_send_time';      // HH:MM, Pacific time
    public const MONTH_END_ENABLED  = 'month_end_enabled';  // '1' / '0'
    public const MONTH_END_FROM     = 'month_end_from';     // YYYY-MM: first month handled after switching on

    // The host's cron runs the scheduler once a day just after midnight (see routes/console.php),
    // so a later default would never be reached. Raise it once the cron runs more often.
    public const DEFAULT_BOL_SEND_TIME = '00:00';
    public const TIMEZONE = 'America/Vancouver';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        return static::where('key', $key)->value('value') ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }

    public static function bolSendTime(): string
    {
        return static::get(self::BOL_SEND_TIME, self::DEFAULT_BOL_SEND_TIME);
    }

    public static function monthEndEnabled(): bool
    {
        return static::get(self::MONTH_END_ENABLED) === '1';
    }
}

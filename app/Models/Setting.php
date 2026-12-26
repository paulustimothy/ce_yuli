<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Setting extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saved(fn () => static::clearCache());
        static::deleted(fn () => static::clearCache());
    }

    protected function casts(): array
    {
        return [
            'show_logo_on_print' => 'boolean',
            'ppn_rate' => 'float',
            'default_ppn_active' => 'boolean',
            'stamp_duty_threshold' => 'integer',
            'default_credit_days' => 'integer',
            'allow_negative_stock' => 'boolean',
            'invoice_digits' => 'integer',
            'invoice_start_number' => 'integer',
            'delivery_note_digits' => 'integer',
            'delivery_note_start_number' => 'integer',
            'quotation_digits' => 'integer',
            'quotation_start_number' => 'integer',
            'stock_in_digits' => 'integer',
            'stock_in_start_number' => 'integer',
            'backup_keep_count' => 'integer',
            'backup_max_total_mb' => 'integer',
            'backup_last_size_pruned_at' => 'datetime',
            'last_backup_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        $key = self::requestCacheKey();
        if (app()->bound($key)) {
            return app($key);
        }

        $setting = static::first() ?? static::create([
            'company_name' => 'PT. NAMA PERUSAHAAN',
            'company_tagline' => 'General Sparepart & Technical Supply',
            'ppn_rate' => 11.00,
            'default_ppn_active' => true,
            'stamp_duty_threshold' => 5000000,
            'default_credit_days' => 30,
            'paper_size' => 'HalfLetter',
            'backup_time' => '17:30',
        ])->refresh();

        app()->instance($key, $setting);

        return $setting;
    }

    public static function clearCache(): void
    {
        app()->forgetInstance(self::requestCacheKey());
    }

    private static function requestCacheKey(): string
    {
        $conn = DB::getDefaultConnection();
        $db = (string) config("database.connections.{$conn}.database", '');

        return "setting.current.{$conn}.{$db}";
    }
}

<?php

namespace Modules\MachineCosts\Support;

use Illuminate\Support\Facades\DB;

/**
 * Settings of the module, kept in core's `system_settings` table and read from
 * the database on every call (Octane workers are long-lived: a cached value
 * would keep applying a choice an administrator has already changed).
 */
class MachineCostSettings
{
    public const AUTO_APPLY = 'machine_costs_auto_apply';

    public const ENERGY_TAG = 'machine_costs_energy_tag';

    public const ENERGY_PRICE = 'machine_costs_energy_price';

    public const DEFAULT_ENERGY_TAG = 'energy_kwh';

    /** Book the costs when a work order is completed. On by default. */
    public static function autoApply(): bool
    {
        return (bool) self::get(self::AUTO_APPLY, true);
    }

    /** Name of the telemetry tag that carries the cumulative kWh meter. */
    public static function energyTag(): string
    {
        $tag = (string) self::get(self::ENERGY_TAG, self::DEFAULT_ENERGY_TAG);

        return preg_match('/^[A-Za-z0-9_]+$/', $tag) ? $tag : self::DEFAULT_ENERGY_TAG;
    }

    /** Price of one kWh, in the installation currency. */
    public static function energyPrice(): float
    {
        return max(0.0, (float) self::get(self::ENERGY_PRICE, 0));
    }

    public static function save(bool $autoApply, string $energyTag, float $energyPrice): void
    {
        foreach ([
            self::AUTO_APPLY => $autoApply,
            self::ENERGY_TAG => $energyTag,
            self::ENERGY_PRICE => $energyPrice,
        ] as $key => $value) {
            DB::table('system_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => json_encode($value), 'updated_at' => now()],
            );
        }
    }

    private static function get(string $key, mixed $default): mixed
    {
        try {
            $row = DB::table('system_settings')->where('key', $key)->first();
        } catch (\Throwable) {
            return $default;
        }

        return $row === null ? $default : (json_decode((string) $row->value, true) ?? $default);
    }
}

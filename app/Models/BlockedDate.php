<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A period when the bakery does no pickups and/or sends no deliveries
 * (e.g. Christmas closure). Customers can still place orders.
 */
class BlockedDate extends Model
{
    protected $fillable = ['name', 'start_date', 'end_date', 'blocks_pickup', 'blocks_delivery', 'customer_message'];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'blocks_pickup' => 'boolean',
        'blocks_delivery' => 'boolean',
    ];

    /** Periods that haven't finished yet. */
    public static function upcoming(): Collection
    {
        return static::whereDate('end_date', '>=', today())->orderBy('start_date')->get();
    }

    public static function pickupBlockedOn($date): ?self
    {
        $day = Carbon::parse($date)->toDateString();

        return static::where('blocks_pickup', true)
            ->whereDate('start_date', '<=', $day)
            ->whereDate('end_date', '>=', $day)
            ->first();
    }

    /** The delivery pause in force today, if any. */
    public static function deliveryPausedNow(): ?self
    {
        return static::where('blocks_delivery', true)
            ->whereDate('start_date', '<=', today())
            ->whereDate('end_date', '>=', today())
            ->orderByDesc('end_date')
            ->first();
    }

    /** First day orders go out again after this period. */
    public function resumesOn(): Carbon
    {
        return $this->end_date->copy()->addDay();
    }

    public function deliveryNotice(): string
    {
        return trim((string) $this->customer_message)
            ?: 'Deliveries are paused until ' . $this->end_date->format('j F') . '. You can still order now: your order will be sent out from '
                . $this->resumesOn()->format('l j F') . '.';
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row of a quotation (Hotel, Ticket, Visa, Transport or Other).
 * Hotel cost/rate are per room per night; totals = cost/rate × nights × rooms.
 * Every other type: totals = cost/rate.
 */
class QuotationItem extends Model
{
    public const TYPES = [
        'hotel' => 'Hotel',
        'ticket' => 'Ticket',
        'visa' => 'Visa',
        'transport' => 'Transport',
        'other' => 'Others',
    ];

    protected $fillable = [
        'quotation_id', 'item_type', 'sort_order',
        'hotel_id', 'room_type', 'nights', 'rooms',
        'airline_id', 'flight_no',
        'visa_type_id', 'visa_date',
        'sector_from', 'sector_to', 'vehicle_id',
        'service_id',
        'cost', 'rate', 'total_cost', 'total_rate', 'notes',
    ];

    protected $casts = [
        'visa_date' => 'date',
        'cost' => 'decimal:2',
        'rate' => 'decimal:2',
        'total_cost' => 'decimal:2',
        'total_rate' => 'decimal:2',
    ];

    public function quotation()
    {
        return $this->belongsTo(Quotation::class);
    }

    public function hotel()
    {
        return $this->belongsTo(Hotel::class);
    }

    public function airline()
    {
        return $this->belongsTo(Airline::class);
    }

    public function visaType()
    {
        return $this->belongsTo(VisaType::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    /** Multiplier for the line total: nights × rooms for hotels, 1 otherwise. */
    public static function quantity(string $type, $nights, $rooms): int
    {
        if ($type !== 'hotel') {
            return 1;
        }

        return max(1, (int) $nights) * max(1, (int) $rooms);
    }

    public function profit(): float
    {
        return (float) $this->total_rate - (float) $this->total_cost;
    }

    /** One-line description, used on the print and when converting to an invoice. */
    public function description(): string
    {
        switch ($this->item_type) {
            case 'hotel':
                $parts = [optional($this->hotel)->name, $this->room_type];
                $qty = [];
                if ($this->nights) {
                    $qty[] = $this->nights . ' night' . ($this->nights == 1 ? '' : 's');
                }
                if ($this->rooms) {
                    $qty[] = $this->rooms . ' room' . ($this->rooms == 1 ? '' : 's');
                }
                $text = implode(' — ', array_filter($parts));

                return trim($text . ($qty ? ' (' . implode(', ', $qty) . ')' : ''));
            case 'ticket':
                return implode(' — ', array_filter([optional($this->airline)->name, $this->flight_no ? 'Flight ' . $this->flight_no : null]));
            case 'visa':
                return implode(' — ', array_filter([optional($this->visaType)->name, optional($this->visa_date)->format('d/m/Y')]));
            case 'transport':
                $sector = trim(($this->sector_from ?? '') . ($this->sector_to ? ' → ' . $this->sector_to : ''));

                return implode(' — ', array_filter([$sector ?: null, optional($this->vehicle)->name]));
            default:
                return (string) optional($this->service)->name;
        }
    }

    /** Supplier to pre-select when the quotation is converted to an invoice. */
    public function supplierId(): ?int
    {
        return match ($this->item_type) {
            'hotel' => optional($this->hotel)->supplier_id,
            'transport' => optional($this->vehicle)->supplier_id,
            'other' => optional($this->service)->default_supplier_id,
            default => null,
        };
    }
}

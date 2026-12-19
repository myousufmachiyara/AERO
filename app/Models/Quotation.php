<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Quotation extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'quotation_no', 'quotation_date', 'valid_until', 'customer_id',
        'visit_type', 'status', 'converted_invoice_type',
        'converted_invoice_id', 'remarks', 'total_receivable',
        'total_payable', 'total_income', 'created_by',
    ];

    protected $casts = [
        'quotation_date' => 'date',
        'valid_until' => 'date',
    ];

    public const STATUSES = ['draft', 'sent', 'approved', 'rejected', 'expired', 'converted'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /** Hotel / Ticket / Visa / Transport / Other rows (client's simple quotation, Dec 2026). */
    public function items()
    {
        return $this->hasMany(QuotationItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function serviceLines()
    {
        return $this->morphMany(ServiceLine::class, 'linkable')->orderBy('sort_order');
    }

    public function passengers()
    {
        return $this->morphMany(TravelPassenger::class, 'passengerable');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'sent'], true);
    }

    /**
     * Summary: total_receivable = Total Rate, total_payable = Total Cost,
     * total_income = Profit. Rolled up from the quotation's rows.
     */
    public function recalculateTotals(): void
    {
        $items = $this->items()->get();

        $this->total_receivable = round($items->sum('total_rate'), 2);
        $this->total_payable = round($items->sum('total_cost'), 2);
        $this->total_income = round($this->total_receivable - $this->total_payable, 2);
        $this->save();
    }

    /**
     * The rows in the shape the Tour Invoice form pre-fills from when an
     * approved quotation is converted (amounts in PKR, rate 1).
     */
    public function invoiceLines(): array
    {
        return $this->items->map(fn (QuotationItem $i) => [
            'service_type' => $i->item_type,
            'supplier_id' => $i->supplierId(),
            'charge_template_id' => null,
            'description' => $i->description() . ($i->notes ? ' — ' . $i->notes : ''),
            'currency' => 'PKR',
            'exchange_rate' => 1.0,
            'receivable_f_amount' => (float) $i->total_rate,
            'payable_f_amount' => (float) $i->total_cost,
            'detail' => null,
            'charges' => [],
        ])->values()->all();
    }
}

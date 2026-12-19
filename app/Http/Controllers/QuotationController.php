<?php

namespace App\Http\Controllers;

use App\Models\Airline;
use App\Models\Customer;
use App\Models\Hotel;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Service;
use App\Models\Vehicle;
use App\Models\VisaType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Simple quotation (client request, Dec 19):
 *   Master: Quotation Date, Valid Until, Customer.
 *   Rows:   Hotel (hotel, room type, nights, rooms, cost, rate, notes),
 *           Ticket (airline, flight #, cost, rate, notes),
 *           Visa (visa type, date, notes),
 *           Transport (sector from/to, vehicle, cost, rate, notes),
 *           Others (service type, cost, rate, notes).
 *   Summary: Total Cost, Total Rate, Profit.
 */
class QuotationController extends Controller
{
    private const RELATIONS = ['customer', 'creator', 'items.hotel', 'items.airline', 'items.visaType', 'items.vehicle', 'items.service'];

    public function index(Request $request)
    {
        $query = Quotation::with('customer')->latest('quotation_date')->latest('id');

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }
        if ($request->filled('search')) {
            $term = $request->search;
            $query->where(function ($q) use ($term) {
                $q->where('quotation_no', 'like', "%{$term}%")
                  ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%"));
            });
        }

        return view('quotations.index', [
            'quotations' => $query->paginate(25)->withQueryString(),
            'customers' => Customer::orderBy('name')->get(),
            'statuses' => Quotation::STATUSES,
        ]);
    }

    public function create()
    {
        return view('quotations.create', $this->referenceData());
    }

    public function store(Request $request)
    {
        $validated = $this->validated($request);

        try {
            $quotation = DB::transaction(function () use ($validated) {
                $quotation = Quotation::create([
                    'quotation_no' => $this->nextNumber(),
                    'quotation_date' => $validated['quotation_date'],
                    'valid_until' => $validated['valid_until'] ?? null,
                    'customer_id' => $validated['customer_id'],
                    'status' => 'draft',
                    'created_by' => auth()->id(),
                ]);
                $this->syncItems($quotation, $validated['items'] ?? []);

                return $quotation;
            });

            return redirect()->route('quotations.show', $quotation->id)->with('success', 'Quotation created successfully.');
        } catch (\Throwable $e) {
            Log::error('[Quotation] store failed: ' . $e->getMessage());

            return back()->withInput()->with('error', 'Could not create quotation: ' . $e->getMessage());
        }
    }

    public function show(string $id)
    {
        $quotation = Quotation::with(self::RELATIONS)->findOrFail($id);

        return view('quotations.show', compact('quotation'));
    }

    public function edit(string $id)
    {
        $quotation = Quotation::with(self::RELATIONS)->findOrFail($id);

        if (!$quotation->isEditable()) {
            return redirect()->route('quotations.show', $id)->with('error', 'Only draft or sent quotations can be edited.');
        }

        return view('quotations.edit', array_merge($this->referenceData(), ['quotation' => $quotation]));
    }

    public function update(Request $request, string $id)
    {
        $quotation = Quotation::findOrFail($id);

        if (!$quotation->isEditable()) {
            return redirect()->route('quotations.show', $id)->with('error', 'Only draft or sent quotations can be edited.');
        }

        $validated = $this->validated($request);

        try {
            DB::transaction(function () use ($quotation, $validated) {
                $quotation->update([
                    'quotation_date' => $validated['quotation_date'],
                    'valid_until' => $validated['valid_until'] ?? null,
                    'customer_id' => $validated['customer_id'],
                ]);
                $this->syncItems($quotation, $validated['items'] ?? []);
            });

            return redirect()->route('quotations.show', $quotation->id)->with('success', 'Quotation updated successfully.');
        } catch (\Throwable $e) {
            Log::error('[Quotation] update failed: ' . $e->getMessage());

            return back()->withInput()->with('error', 'Could not update quotation: ' . $e->getMessage());
        }
    }

    public function destroy(string $id)
    {
        $quotation = Quotation::findOrFail($id);

        if ($quotation->status === 'converted') {
            return redirect()->route('quotations.index')->with('error', 'A converted quotation cannot be deleted.');
        }

        $quotation->items()->delete();
        $quotation->delete();

        return redirect()->route('quotations.index')->with('success', 'Quotation deleted successfully.');
    }

    public function print(string $id)
    {
        $quotation = Quotation::with(self::RELATIONS)->findOrFail($id);

        return view('quotations.print', compact('quotation'));
    }

    /** Status workflow: draft → sent → approved / rejected (approved can be converted to an invoice). */
    public function updateStatus(Request $request, string $id)
    {
        $quotation = Quotation::findOrFail($id);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['draft', 'sent', 'approved', 'rejected', 'expired'])],
        ]);

        if ($quotation->status === 'converted') {
            return back()->with('error', 'A converted quotation\'s status can no longer be changed.');
        }

        $quotation->update(['status' => $validated['status']]);

        return back()->with('success', "Quotation marked as {$validated['status']}.");
    }

    /** Replace the quotation's rows with the submitted ones and refresh the summary. */
    protected function syncItems(Quotation $quotation, array $items): void
    {
        $quotation->items()->delete();

        $order = 0;
        foreach ($items as $row) {
            $type = $row['item_type'] ?? null;
            if (!$type || !array_key_exists($type, QuotationItem::TYPES) || $this->isBlank($type, $row)) {
                continue;
            }

            $cost = $type === 'visa' ? 0 : round((float) ($row['cost'] ?? 0), 2);
            $rate = $type === 'visa' ? 0 : round((float) ($row['rate'] ?? 0), 2);
            $qty = QuotationItem::quantity($type, $row['nights'] ?? null, $row['rooms'] ?? null);
            $pick = fn (array $keys) => array_intersect_key($row, array_flip($keys));

            $fields = match ($type) {
                'hotel' => $pick(['hotel_id', 'room_type', 'nights', 'rooms']),
                'ticket' => $pick(['airline_id', 'flight_no']),
                'visa' => $pick(['visa_type_id', 'visa_date']),
                'transport' => $pick(['sector_from', 'sector_to', 'vehicle_id']),
                'other' => $pick(['service_id']),
            };

            $quotation->items()->create(array_merge(array_map(fn ($v) => $v === '' ? null : $v, $fields), [
                'item_type' => $type,
                'sort_order' => $order++,
                'cost' => $cost,
                'rate' => $rate,
                'total_cost' => round($cost * $qty, 2),
                'total_rate' => round($rate * $qty, 2),
                'notes' => ($row['notes'] ?? '') !== '' ? $row['notes'] : null,
            ]));
        }

        $quotation->recalculateTotals();
    }

    /** An empty row the user added but never filled in is skipped. */
    protected function isBlank(string $type, array $row): bool
    {
        $keys = match ($type) {
            'hotel' => ['hotel_id', 'room_type', 'nights', 'rooms'],
            'ticket' => ['airline_id', 'flight_no'],
            'visa' => ['visa_type_id', 'visa_date'],
            'transport' => ['sector_from', 'sector_to', 'vehicle_id'],
            'other' => ['service_id'],
        };
        $keys = array_merge($keys, ['cost', 'rate', 'notes']);

        foreach ($keys as $k) {
            $v = $row[$k] ?? null;
            if ($v !== null && $v !== '' && !(in_array($k, ['cost', 'rate'], true) && (float) $v == 0)) {
                return false;
            }
        }

        return true;
    }

    protected function referenceData(): array
    {
        return [
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(),
            'hotels' => Hotel::where('is_active', true)->with('rooms')->orderBy('name')->get(),
            'airlines' => Airline::where('is_active', true)->orderBy('name')->get(),
            'visaTypes' => VisaType::where('is_active', true)->orderBy('name')->get(),
            'vehicles' => Vehicle::where('is_active', true)->orderBy('name')->get(),
            'services' => Service::where('is_active', true)->orderBy('name')->get(),
        ];
    }

    protected function validated(Request $request): array
    {
        return $request->validate([
            'quotation_date' => 'required|date',
            'valid_until' => 'nullable|date|after_or_equal:quotation_date',
            'customer_id' => 'required|exists:customers,id',

            'items' => 'nullable|array',
            'items.*.item_type' => ['required', Rule::in(array_keys(QuotationItem::TYPES))],
            'items.*.hotel_id' => 'nullable|exists:hotels,id',
            'items.*.room_type' => 'nullable|string|max:100',
            'items.*.nights' => 'nullable|integer|min:0|max:365',
            'items.*.rooms' => 'nullable|integer|min:0|max:500',
            'items.*.airline_id' => 'nullable|exists:airlines,id',
            'items.*.flight_no' => 'nullable|string|max:50',
            'items.*.visa_type_id' => 'nullable|exists:visa_types,id',
            'items.*.visa_date' => 'nullable|date',
            'items.*.sector_from' => 'nullable|string|max:100',
            'items.*.sector_to' => 'nullable|string|max:100',
            'items.*.vehicle_id' => 'nullable|exists:vehicles,id',
            'items.*.service_id' => 'nullable|exists:services,id',
            'items.*.cost' => 'nullable|numeric|min:0',
            'items.*.rate' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string|max:1000',
        ]);
    }

    protected function nextNumber(): string
    {
        $year = date('y');
        $last = Quotation::withTrashed()->where('quotation_no', 'like', "QTN-{$year}-%")->count();

        return sprintf('QTN-%s-%04d', $year, $last + 1);
    }
}

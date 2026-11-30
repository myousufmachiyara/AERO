<?php

namespace App\Services;

use App\Models\Airline;
use App\Models\Hotel;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Bulk supplier / vendor import from an Excel / CSV sheet (client request, Nov 30).
 *
 * Every row becomes a Supplier (with its payable account in the Chart of
 * Accounts, as Add Supplier does) AND the matching master record, so it can
 * be picked on the invoice tabs:
 *   Airline   → Airlines master (needs the 3-digit ticket prefix, e.g. 214 for PK)
 *   Hotel     → Hotels master (linked to the supplier)
 *   Transport → Vehicles master (linked to the supplier)
 *   Visa      → supplier only (type Visa Agency)
 *   General   → Services master, category Other (default supplier)
 *
 * Columns by header text, any order (only Name is required): Code, Name,
 * Category / Type, Ticket Prefix, Phone, Email, Address, Contact Person,
 * Opening Balance, Credit Limit, Credit Days. A heading row such as
 * "Vendor Category : HOTEL" sets the category for the rows below it.
 *
 * Supplier codes get a category prefix (AIR-PK, HTL-001, TRN-1, VIS-001,
 * GEN-1) because the client's numbering restarts in every category. A code
 * that already exists is skipped, so uploading the same file twice is safe;
 * a master with the same name (or airline prefix) is linked, not duplicated.
 */
class SupplierImportService
{
    public const CATEGORIES = [
        'airline' => ['type' => 'airline', 'prefix' => 'AIR'],
        'hotel' => ['type' => 'hotel', 'prefix' => 'HTL'],
        'transport' => ['type' => 'transport', 'prefix' => 'TRN'],
        'visa' => ['type' => 'visa_agency', 'prefix' => 'VIS'],
        'general' => ['type' => 'other', 'prefix' => 'GEN'],
    ];

    private const ALIASES = [
        'airline' => 'airline', 'airlines' => 'airline', 'hotel' => 'hotel', 'hotels' => 'hotel',
        'transport' => 'transport', 'visa' => 'visa', 'visa agency' => 'visa', 'visa_agency' => 'visa',
        'general' => 'general', 'other' => 'general', 'others' => 'general', 'service' => 'general', 'services' => 'general',
    ];

    private const HEADERS = [
        'code' => ['code', 'supplier code', 'vendor code', 'id'],
        'name' => ['name', 'supplier name', 'vendor name', 'supplier', 'vendor'],
        'category' => ['category', 'type', 'vendor category', 'supplier type'],
        'prefix' => ['ticket prefix', 'airline prefix', 'numeric code', 'prefix'],
        'phone' => ['phone', 'mobile', 'contact no', 'phone no'],
        'email' => ['email', 'e-mail'],
        'address' => ['address'],
        'contact_person' => ['contact person'],
        'opening_balance' => ['opening balance', 'opening'],
        'credit_limit' => ['credit limit'],
        'credit_days' => ['credit days'],
    ];

    public function __construct(protected PartyLedgerService $ledger)
    {
    }

    public function import(UploadedFile $file): array
    {
        $rows = Excel::toArray(null, $file)[0] ?? [];

        [$headerIndex, $map] = $this->findHeader($rows);
        $startAt = 0;
        if ($headerIndex === null) {
            // The client's own export has no header row: Code | Name, under "Vendor Category : X" headings.
            $map = ['code' => 0, 'name' => 1];
        } else {
            $startAt = $headerIndex + 1;
        }

        $existing = Supplier::withTrashed()->pluck('code')->map(fn ($c) => mb_strtolower((string) $c))->flip();
        $result = ['created' => 0, 'masters' => ['airline' => 0, 'hotel' => 0, 'transport' => 0, 'general' => 0], 'skipped' => [], 'notes' => [], 'total' => 0];
        $category = null;

        foreach (array_slice($rows, $startAt, null, true) as $i => $row) {
            $rowNo = $i + 1;
            $texts = collect($row)->map(fn ($v) => $this->clean($v))->filter()->values();
            if ($texts->isEmpty()) {
                continue;
            }

            // "Vendor Category : HOTEL" (possibly split across cells)
            $joined = $texts->implode(' ');
            if (preg_match('/vendor\s*category\s*:?\s*(.+)$/i', $joined, $m)) {
                $category = $this->category($m[1]) ?? $category;
                continue;
            }

            $get = fn (string $key) => isset($map[$key]) ? $this->clean($row[$map[$key]] ?? null) : '';
            $rawCode = str_replace(['`', "'"], '', $get('code'));
            $name = $get('name');
            if ($rawCode === '' && $name === '') {
                if ($texts->count() === 1 && ($c = $this->category($texts[0]))) {
                    $category = $c;
                }
                continue;
            }

            $result['total']++;
            $cat = $this->category($get('category')) ?? $category;
            if ($name === '') {
                $result['skipped'][] = ['row' => $rowNo, 'name' => $rawCode, 'reason' => 'Name is empty'];
                continue;
            }
            if (!$cat) {
                $result['skipped'][] = ['row' => $rowNo, 'name' => $name, 'reason' => 'No category (Airline / Hotel / Transport / Visa / General)'];
                continue;
            }

            $cfg = self::CATEGORIES[$cat];
            $code = $rawCode !== '' ? mb_substr($cfg['prefix'] . '-' . $rawCode, 0, 30) : '';
            if ($code !== '' && $existing->has(mb_strtolower($code))) {
                $result['skipped'][] = ['row' => $rowNo, 'name' => $name, 'reason' => "Code {$code} already exists"];
                continue;
            }

            $email = $get('email');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = '';
            }

            try {
                DB::transaction(function () use (&$code, &$result, $name, $cat, $cfg, $get, $email, $rowNo) {
                    $supplier = Supplier::create([
                        'code' => $code !== '' ? $code : $this->nextCode(),
                        'name' => mb_substr($name, 0, 255),
                        'type' => $cfg['type'],
                        'phone' => mb_substr($get('phone'), 0, 50) ?: null,
                        'email' => $email ?: null,
                        'address' => mb_substr($get('address'), 0, 255) ?: null,
                        'contact_person' => mb_substr($get('contact_person'), 0, 255) ?: null,
                        'opening_balance' => $this->num($get('opening_balance')),
                        'credit_limit' => $this->num($get('credit_limit')),
                        'credit_days' => (int) $this->num($get('credit_days')),
                        'is_active' => true,
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                    ]);
                    $account = $this->ledger->syncSupplier($supplier);
                    $supplier->update(['chart_of_account_id' => $account->id]);
                    $code = $supplier->code;

                    $note = $this->createMaster($cat, $supplier, $name, $get('prefix'));
                    if ($note === true) {
                        $result['masters'][$cat]++;
                    } elseif (is_string($note)) {
                        $result['notes'][] = ['row' => $rowNo, 'name' => $name, 'note' => $note];
                    }
                });
                $existing->put(mb_strtolower($code), true);
                $result['created']++;
            } catch (\Throwable $e) {
                $result['skipped'][] = ['row' => $rowNo, 'name' => $name, 'reason' => $e->getMessage()];
            }
        }

        return $result;
    }

    /** @return true when a master was created, a note string when not, null when not applicable. */
    protected function createMaster(string $cat, Supplier $supplier, string $name, string $prefix)
    {
        $same = fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);

        switch ($cat) {
            case 'airline':
                $prefix = preg_replace('/\D/', '', $prefix);
                if (strlen($prefix) !== 3) {
                    return 'Supplier added; not added to Airlines (no 3-digit ticket prefix). Add it under Airlines when you have it.';
                }
                if (Airline::withTrashed()->where('numeric_code', $prefix)->exists()) {
                    return "Supplier added; airline with prefix {$prefix} is already in Airlines.";
                }
                $airline = Airline::create([
                    'name' => mb_substr($name, 0, 255), 'numeric_code' => $prefix, 'is_active' => true,
                    'created_by' => auth()->id(), 'updated_by' => auth()->id(),
                ]);
                $airline->update(['chart_of_account_id' => $this->ledger->syncAirline($airline)->id]);

                return true;

            case 'hotel':
                if ($same(Hotel::query())->exists()) {
                    return 'Supplier added; a hotel with this name is already in Hotels.';
                }
                Hotel::create(['name' => mb_substr($name, 0, 255), 'supplier_id' => $supplier->id, 'is_active' => true]);

                return true;

            case 'transport':
                if ($same(Vehicle::query())->exists()) {
                    return 'Supplier added; a vehicle with this name is already in Vehicles.';
                }
                Vehicle::create(['name' => mb_substr($name, 0, 255), 'type' => mb_substr($name, 0, 255), 'supplier_id' => $supplier->id, 'is_active' => true]);

                return true;

            case 'general':
                if ($same(Service::query())->exists()) {
                    return 'Supplier added; a service with this name is already in Services.';
                }
                Service::create(['name' => mb_substr($name, 0, 255), 'category' => 'other', 'default_supplier_id' => $supplier->id, 'is_active' => true]);

                return true;
        }

        return null;
    }

    protected function findHeader(array $rows): array
    {
        foreach (array_slice($rows, 0, 20, true) as $i => $row) {
            $map = [];
            foreach ($row as $col => $cell) {
                $label = mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $cell)));
                foreach (self::HEADERS as $key => $aliases) {
                    if (!isset($map[$key]) && in_array($label, $aliases, true)) {
                        $map[$key] = $col;
                    }
                }
            }
            if (isset($map['name'])) {
                return [$i, $map];
            }
        }

        return [null, []];
    }

    protected function category(?string $label): ?string
    {
        return self::ALIASES[mb_strtolower(trim((string) $label))] ?? null;
    }

    protected function clean($v): string
    {
        if (is_float($v) && floor($v) == $v) {
            $v = (string) (int) $v;
        }

        return trim(preg_replace('/\s+/u', ' ', str_replace(['"', "\u{00A0}"], ['', ' '], (string) $v)));
    }

    protected function num(string $v): float
    {
        return (float) str_replace([',', ' '], '', $v);
    }

    protected function nextCode(): string
    {
        $last = Supplier::withTrashed()->orderByDesc('id')->value('id') ?? 0;

        return 'SUP-' . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}

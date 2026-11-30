<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Bulk customer import from an Excel / CSV sheet (client request, Nov 30).
 *
 * Columns are found by their header text, in any order (only Name is
 * required): Code, Name / Customer Name, Type, Phone, Email, Address,
 * Contact Person, CNIC / Passport, Opening Balance, Credit Limit, Credit Days.
 *
 * The client's own list groups customers under heading rows ("Corporate",
 * "Travel Agent", "Walking" …) instead of a Type column — a row holding only
 * such a heading sets the type for the rows below it.
 *
 * Each customer gets its Chart of Accounts receivable account exactly like
 * Add Customer. A code that already exists (in the software or earlier in
 * the file) is skipped and reported, so uploading the same file twice is safe.
 */
class CustomerImportService
{
    public const TYPE_LABELS = [
        'individual' => 'individual', 'corporate' => 'corporate', 'industrial' => 'industrial',
        'travel agent' => 'agent', 'agent' => 'agent', 'travel agents' => 'agent',
        'walking' => 'walking', 'walk in' => 'walking', 'walk-in' => 'walking', 'walkin' => 'walking',
    ];

    private const HEADERS = [
        'code' => ['code', 'customer code', 'id'],
        'name' => ['name', 'customer name', 'customer'],
        'customer_type' => ['type', 'customer type', 'category'],
        'phone' => ['phone', 'mobile', 'contact', 'contact no', 'phone no'],
        'email' => ['email', 'e-mail'],
        'address' => ['address'],
        'contact_person' => ['contact person'],
        'cnic_passport' => ['cnic', 'passport', 'cnic / passport', 'cnic/passport'],
        'opening_balance' => ['opening balance', 'opening'],
        'credit_limit' => ['credit limit'],
        'credit_days' => ['credit days'],
    ];

    public function __construct(protected PartyLedgerService $ledger)
    {
    }

    /** @return array{created:int, skipped:array<int,array{row:int,name:string,reason:string}>, total:int} */
    public function import(UploadedFile $file): array
    {
        $rows = Excel::toArray(null, $file)[0] ?? [];

        [$headerIndex, $map] = $this->findHeader($rows);
        if ($headerIndex === null) {
            throw new \RuntimeException('No header row with a "Name" / "Customer Name" column was found.');
        }

        $existing = Customer::withTrashed()->pluck('code')->map(fn ($c) => mb_strtolower((string) $c))->flip();
        $created = 0;
        $skipped = [];
        $total = 0;
        $currentType = 'individual';

        foreach (array_slice($rows, $headerIndex + 1, null, true) as $i => $row) {
            $rowNo = $i + 1;
            $get = fn (string $key) => isset($map[$key]) ? $this->clean($row[$map[$key]] ?? null) : '';

            $code = $this->cleanCode($get('code'));
            $name = $get('name');

            // Group heading row ("Corporate", "Travel Agent" …): no code, no name.
            if ($code === '' && $name === '') {
                $texts = collect($row)->map(fn ($v) => $this->clean($v))->filter()->values();
                if ($texts->count() === 1 && ($t = $this->type($texts[0]))) {
                    $currentType = $t;
                }
                continue;
            }

            $total++;
            if ($name === '') {
                $skipped[] = ['row' => $rowNo, 'name' => $code, 'reason' => 'Name is empty'];
                continue;
            }

            $type = $this->type($get('customer_type')) ?? $currentType;

            if ($code !== '' && $existing->has(mb_strtolower($code))) {
                $skipped[] = ['row' => $rowNo, 'name' => $name, 'reason' => "Code {$code} already exists"];
                continue;
            }

            $email = $get('email');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = '';
            }

            try {
                DB::transaction(function () use (&$code, $name, $type, $get, $email) {
                    $customer = Customer::create([
                        'code' => $code !== '' ? $code : $this->nextCode(),
                        'name' => mb_substr($name, 0, 255),
                        'customer_type' => $type,
                        'phone' => mb_substr($get('phone'), 0, 50) ?: null,
                        'email' => $email ?: null,
                        'address' => mb_substr($get('address'), 0, 255) ?: null,
                        'contact_person' => mb_substr($get('contact_person'), 0, 255) ?: null,
                        'cnic_passport' => mb_substr($get('cnic_passport'), 0, 100) ?: null,
                        'opening_balance' => $this->num($get('opening_balance')),
                        'credit_limit' => $this->num($get('credit_limit')),
                        'credit_days' => (int) $this->num($get('credit_days')),
                        'is_active' => true,
                        'created_by' => auth()->id(),
                        'updated_by' => auth()->id(),
                    ]);
                    $account = $this->ledger->syncCustomer($customer);
                    $customer->update(['chart_of_account_id' => $account->id]);
                    $code = $customer->code;
                });
                $existing->put(mb_strtolower($code), true);
                $created++;
            } catch (\Throwable $e) {
                $skipped[] = ['row' => $rowNo, 'name' => $name, 'reason' => $e->getMessage()];
            }
        }

        return ['created' => $created, 'skipped' => $skipped, 'total' => $total];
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

    protected function type(?string $label): ?string
    {
        $k = mb_strtolower(trim((string) $label));

        return self::TYPE_LABELS[$k] ?? null;
    }

    protected function clean($v): string
    {
        if (is_float($v) && floor($v) == $v) {
            $v = (string) (int) $v;
        }

        return trim(preg_replace('/\s+/u', ' ', str_replace(['"', "\u{00A0}"], ['', ' '], (string) $v)));
    }

    protected function cleanCode(string $code): string
    {
        return mb_substr(trim(str_replace(['`', "'"], '', $code)), 0, 30);
    }

    protected function num(string $v): float
    {
        return (float) str_replace([',', ' '], '', $v);
    }

    protected function nextCode(): string
    {
        $last = Customer::withTrashed()->orderByDesc('id')->value('id') ?? 0;

        return 'CUS-' . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}

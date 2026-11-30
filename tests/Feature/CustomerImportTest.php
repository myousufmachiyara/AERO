<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\E2E\LedgerHelpers;
use Tests\TestCase;

class CustomerImportTest extends TestCase
{
    use RefreshDatabase;
    use LedgerHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFixtures();
    }

    public function test_client_list_imports_with_codes_types_and_accounts_and_is_safe_to_reupload(): void
    {
        $before = Customer::count();
        $file = fn () => new UploadedFile(base_path('tests/fixtures/customers-import.xlsx'), 'customers.xlsx', null, null, true);

        $this->get(route('customers.import'))->assertOk()->assertSee('Import Customers');
        $this->post(route('customers.import.store'), ['file' => $file()])->assertRedirect(route('customers.import'));
        $this->assertSame(510, session('import_result')['created']);
        $this->assertSame($before + 510, Customer::count());

        $c = Customer::where('code', '9')->first();
        $this->assertSame('Abdul Hammad Lakhani', $c->name);
        $this->assertSame('corporate', $c->customer_type);
        $this->assertNotNull($c->chart_of_account_id);
        $this->assertSame('industrial', Customer::where('code', '192')->value('customer_type'));
        $this->assertSame('agent', Customer::where('code', '261A')->value('customer_type'));
        $this->assertSame('walking', Customer::where('code', '00')->value('customer_type'));
        $this->assertSame('AbduL Rehman Omer c/o Rehan Saim', Customer::where('code', '31')->value('name'));

        // Same file again: nothing duplicated
        $this->post(route('customers.import.store'), ['file' => $file()]);
        $this->assertSame(0, session('import_result')['created']);
        $this->assertCount(510, session('import_result')['skipped']);
        $this->assertSame($before + 510, Customer::count());

        $this->get(route('customers.index', ['search' => 'Counter Sale']))->assertOk()->assertSee('Walking');
    }

    public function test_grouped_layout_with_heading_rows_and_blank_codes(): void
    {
        $csv = "Code,Customer Name,,,Address\n,,Corporate,,\n501x,Alpha Traders,,,Karachi\n,,Travel Agent,,\n,Beta Travel,,,\n502x,,,,\n";
        $path = tempnam(sys_get_temp_dir(), 'cust') . '.csv';
        file_put_contents($path, $csv);

        $this->post(route('customers.import.store'), ['file' => new UploadedFile($path, 'list.csv', 'text/csv', null, true)]);
        $r = session('import_result');
        $this->assertSame(2, $r['created']);
        $this->assertSame('Name is empty', $r['skipped'][0]['reason']);
        $this->assertSame('corporate', Customer::where('code', '501x')->value('customer_type'));
        $this->assertSame('Karachi', Customer::where('code', '501x')->value('address'));
        $beta = Customer::where('name', 'Beta Travel')->first();
        $this->assertSame('agent', $beta->customer_type);
        $this->assertStringStartsWith('CUS-', $beta->code);
    }
}

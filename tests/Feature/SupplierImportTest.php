<?php

namespace Tests\Feature;

use App\Models\Airline;
use App\Models\Hotel;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\E2E\LedgerHelpers;
use Tests\TestCase;

class SupplierImportTest extends TestCase
{
    use RefreshDatabase;
    use LedgerHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFixtures();
    }

    public function test_client_vendor_list_creates_suppliers_and_masters_and_is_safe_to_reupload(): void
    {
        $sup = Supplier::count();
        $air = Airline::count();
        $file = fn () => new UploadedFile(base_path('tests/fixtures/suppliers-import.xlsx'), 'vendors.xlsx', null, null, true);

        $this->get(route('suppliers.import'))->assertOk();
        $this->post(route('suppliers.import.store'), ['file' => $file()])->assertRedirect(route('suppliers.import'));
        $r = session('import_result');
        $this->assertSame(261, $r['created'], json_encode($r['skipped']));
        $this->assertSame($sup + 261, Supplier::count());

        $pk = Supplier::where('code', 'AIR-PK')->first();
        $this->assertSame('airline', $pk->type);
        $this->assertNotNull($pk->chart_of_account_id);
        $existingPk = $air && Airline::where('numeric_code', '214')->where('name', '!=', 'Pakistan International Airlines')->exists();
        $this->assertTrue($existingPk || Airline::where('numeric_code', '214')->where('name', 'Pakistan International Airlines')->exists());
        $this->assertGreaterThanOrEqual(55, $r['masters']['airline']);

        $this->assertSame('hotel', Supplier::where('code', 'HTL-001')->value('type'));
        $h = Hotel::where('name', 'MARRIOTT')->first();
        $this->assertSame(Supplier::where('code', 'HTL-001')->value('id'), $h->supplier_id);
        $this->assertSame(1, Hotel::where('name', 'Dallah Taibah')->count()); // listed twice, one hotel
        $this->assertSame(2, Supplier::where('name', 'Dallah Taibah')->count());
        $this->assertSame(169, $r['masters']['hotel']);

        $this->assertSame('transport', Supplier::where('code', 'TRN-1')->value('type'));
        $this->assertTrue(Vehicle::where('name', 'HIACE')->exists());
        $this->assertSame('visa_agency', Supplier::where('code', 'VIS-001')->value('type'));
        $this->assertSame('other', Service::where('name', 'Umrah Package')->value('category'));
        $this->assertSame(Supplier::where('code', 'GEN-3')->value('id'), Service::where('name', 'Umrah Package')->value('default_supplier_id'));

        $notes = collect($r['notes'])->pluck('name');
        $this->assertTrue($notes->contains('AIR SIAL'));

        // Same file again: nothing duplicated
        $this->post(route('suppliers.import.store'), ['file' => $file()]);
        $this->assertSame(0, session('import_result')['created']);
        $this->assertSame($sup + 261, Supplier::count());
    }

    public function test_heading_row_layout_without_header(): void
    {
        $csv = "Vendor Category :,,HOTEL\n900,Test Inn\n,\nVendor Category :,,VISA\n901,Test Visa Co\n";
        $path = tempnam(sys_get_temp_dir(), 'sup') . '.csv';
        file_put_contents($path, $csv);
        $this->post(route('suppliers.import.store'), ['file' => new UploadedFile($path, 'v.csv', 'text/csv', null, true)]);
        $this->assertSame(2, session('import_result')['created']);
        $this->assertSame('hotel', Supplier::where('code', 'HTL-900')->value('type'));
        $this->assertTrue(Hotel::where('name', 'Test Inn')->exists());
        $this->assertSame('visa_agency', Supplier::where('code', 'VIS-901')->value('type'));
    }
}

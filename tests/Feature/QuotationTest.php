<?php

namespace Tests\Feature;

use App\Models\Airline;
use App\Models\Hotel;
use App\Models\Quotation;
use App\Models\Service;
use App\Models\Vehicle;
use App\Models\VisaType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\E2E\LedgerHelpers;
use Tests\TestCase;

/** Simple quotation (client request, Dec 19) and removal of the Package module. */
class QuotationTest extends TestCase
{
    use RefreshDatabase;
    use LedgerHelpers;

    protected Hotel $hotel;
    protected Airline $airline;
    protected VisaType $visa;
    protected Vehicle $vehicle;
    protected Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFixtures();
        $this->hotel = Hotel::create(['name' => 'Swissotel Makkah', 'supplier_id' => $this->supplier->id, 'is_active' => true]);
        $this->airline = Airline::firstOrCreate(['numeric_code' => '065'], ['name' => 'Saudia', 'is_active' => true]);
        $this->visa = VisaType::firstOrCreate(['name' => 'Umrah'], ['is_active' => true]);
        $this->vehicle = Vehicle::create(['name' => 'HIACE', 'supplier_id' => $this->supplier->id, 'is_active' => true]);
        $this->service = Service::create(['name' => 'Ziyarat', 'category' => 'other', 'default_supplier_id' => $this->supplier->id, 'is_active' => true]);
    }

    protected function payload(array $over = []): array
    {
        return array_merge([
            'quotation_date' => '2026-12-19',
            'valid_until' => '2026-12-31',
            'customer_id' => $this->customer->id,
            'items' => [
                // 4 nights × 2 rooms = 8 room-nights
                ['item_type' => 'hotel', 'hotel_id' => $this->hotel->id, 'room_type' => 'Quad', 'nights' => 4, 'rooms' => 2, 'cost' => 10000, 'rate' => 12000, 'notes' => 'Haram view'],
                ['item_type' => 'ticket', 'airline_id' => $this->airline->id, 'flight_no' => 'SV-701', 'cost' => 95000, 'rate' => 100000],
                ['item_type' => 'visa', 'visa_type_id' => $this->visa->id, 'visa_date' => '2026-12-25', 'notes' => '3 pax'],
                ['item_type' => 'transport', 'sector_from' => 'JED', 'sector_to' => 'MAK', 'vehicle_id' => $this->vehicle->id, 'cost' => 8000, 'rate' => 10000],
                ['item_type' => 'other', 'service_id' => $this->service->id, 'cost' => 3000, 'rate' => 5000],
                // blank row the user added but never filled: ignored
                ['item_type' => 'ticket', 'airline_id' => '', 'flight_no' => '', 'cost' => '', 'rate' => ''],
            ],
        ], $over);
    }

    public function test_create_computes_line_totals_and_summary(): void
    {
        $this->get(route('quotations.create'))->assertOk()
            ->assertSee('Quotation Date')->assertSee('Valid Until')->assertSee('Customer Name')
            ->assertSee('Add Hotel')->assertSee('Add Ticket')->assertSee('Add Visa')->assertSee('Add Transport')->assertSee('Add Service')
            ->assertSee('Total Cost')->assertSee('Total Rate')->assertSee('Profit')
            ->assertDontSee('Package');

        $this->post(route('quotations.store'), $this->payload())->assertRedirect();
        $q = Quotation::with('items')->latest('id')->firstOrFail();

        $this->assertCount(5, $q->items);
        $hotel = $q->items->firstWhere('item_type', 'hotel');
        $this->assertEquals(80000, (float) $hotel->total_cost);   // 10,000 × 4 × 2
        $this->assertEquals(96000, (float) $hotel->total_rate);   // 12,000 × 4 × 2
        $visa = $q->items->firstWhere('item_type', 'visa');
        $this->assertEquals(0, (float) $visa->total_rate);
        $this->assertSame('2026-12-25', $visa->visa_date->format('Y-m-d'));

        // Cost 80,000 + 95,000 + 8,000 + 3,000; Rate 96,000 + 100,000 + 10,000 + 5,000
        $this->assertEquals(186000, (float) $q->total_payable);
        $this->assertEquals(211000, (float) $q->total_receivable);
        $this->assertEquals(25000, (float) $q->total_income);

        $this->get(route('quotations.show', $q->id))->assertOk()
            ->assertSee('Swissotel Makkah')->assertSee('Quad')->assertSee('SV-701')->assertSee('Umrah')
            ->assertSee('JED → MAK')->assertSee('HIACE')->assertSee('Ziyarat')
            ->assertSee('186,000.00')->assertSee('211,000.00')->assertSee('25,000.00');

        // Customer print: rates only
        $this->get(route('quotations.print', $q->id))->assertOk()
            ->assertSee('QUOTATION')->assertSee('211,000.00')->assertSee('96,000.00')
            ->assertDontSee('186,000.00')->assertDontSee('Profit');

        $this->get(route('quotations.index'))->assertOk()->assertSee($q->quotation_no)->assertSee('25,000.00');
    }

    public function test_edit_replaces_rows_and_recalculates(): void
    {
        $this->post(route('quotations.store'), $this->payload());
        $q = Quotation::latest('id')->firstOrFail();

        $this->get(route('quotations.edit', $q->id))->assertOk()->assertSee('Swissotel Makkah');

        $this->put(route('quotations.update', $q->id), $this->payload(['items' => [
            ['item_type' => 'hotel', 'hotel_id' => $this->hotel->id, 'room_type' => 'Double', 'nights' => 3, 'rooms' => 1, 'cost' => 9000, 'rate' => 11000],
        ]]))->assertRedirect(route('quotations.show', $q->id));

        $q->refresh()->load('items');
        $this->assertCount(1, $q->items);
        $this->assertEquals(27000, (float) $q->total_payable);
        $this->assertEquals(33000, (float) $q->total_receivable);
        $this->assertEquals(6000, (float) $q->total_income);
    }

    public function test_approved_quotation_prefills_tour_invoice_lines(): void
    {
        $this->post(route('quotations.store'), $this->payload());
        $q = Quotation::latest('id')->firstOrFail();
        $q->update(['status' => 'approved']);

        $lines = $q->fresh()->load('items.hotel', 'items.airline', 'items.visaType', 'items.vehicle', 'items.service')->invoiceLines();
        $this->assertCount(5, $lines);
        $this->assertSame('hotel', $lines[0]['service_type']);
        $this->assertSame($this->supplier->id, $lines[0]['supplier_id']);
        $this->assertEquals(96000, $lines[0]['receivable_f_amount']);
        $this->assertEquals(80000, $lines[0]['payable_f_amount']);

        $this->get(route('tour_invoices.create', ['quotation_id' => $q->id]))->assertOk()->assertSee($q->quotation_no);
    }

    public function test_package_module_is_gone(): void
    {
        $this->assertFalse(Route::has('packages.index'));
        $this->assertFalse(Schema::hasTable('packages'));
        $this->assertFalse(Schema::hasColumn('quotations', 'package_id'));
        $this->get(route('dashboard'))->assertOk()->assertDontSee('>Packages<', false);
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client request (Dec 19): simple quotation — Date, Valid Until, Customer,
 * then Hotel / Ticket / Visa / Transport / Other rows with Cost and Rate,
 * and a Total Cost / Total Rate / Profit summary. The Package module is
 * removed.
 *
 * Quotation rows live in their own table (quotation_items) instead of the
 * invoice service-line tables, so quoting never touches invoice data.
 *
 * No database-level foreign keys: on some MySQL hosts the existing tables'
 * id columns / engine don't match and MySQL refuses the constraint
 * (errno 150). Links are plain indexed columns; the app deletes a
 * quotation's rows itself. Safe to re-run after a failed attempt.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A failed earlier run on MySQL can leave a half-created table behind.
        Schema::dropIfExists('quotation_items');

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('quotation_id')->index();
            $table->string('item_type', 20); // hotel, ticket, visa, transport, other
            $table->unsignedInteger('sort_order')->default(0);

            // Hotel
            $table->unsignedBigInteger('hotel_id')->nullable()->index();
            $table->string('room_type', 100)->nullable();
            $table->unsignedInteger('nights')->nullable();
            $table->unsignedInteger('rooms')->nullable();
            // Ticket
            $table->unsignedBigInteger('airline_id')->nullable()->index();
            $table->string('flight_no', 50)->nullable();
            // Visa
            $table->unsignedBigInteger('visa_type_id')->nullable()->index();
            $table->date('visa_date')->nullable();
            // Transport
            $table->string('sector_from', 100)->nullable();
            $table->string('sector_to', 100)->nullable();
            $table->unsignedBigInteger('vehicle_id')->nullable()->index();
            // Other
            $table->unsignedBigInteger('service_id')->nullable()->index();

            // Hotel: per room per night; everything else: per item.
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('rate', 15, 2)->default(0);
            // Line totals (hotel = cost/rate × nights × rooms)
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->decimal('total_rate', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        if (Schema::hasColumn('quotations', 'package_id')) {
            $hasFk = collect(Schema::getForeignKeys('quotations'))
                ->contains(fn ($fk) => in_array('package_id', $fk['columns'], true));
            if ($hasFk) {
                Schema::table('quotations', function (Blueprint $table) {
                    $table->dropForeign(['package_id']);
                });
            }
            Schema::table('quotations', function (Blueprint $table) {
                $table->dropColumn('package_id');
            });
        }

        Schema::dropIfExists('package_services');
        Schema::dropIfExists('packages');

        // Package permissions (Spatie) — remove so they no longer show in Roles.
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->where('name', 'like', 'packages.%')->pluck('id');
            if ($ids->isNotEmpty()) {
                if (Schema::hasTable('role_has_permissions')) {
                    DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
                }
                if (Schema::hasTable('model_has_permissions')) {
                    DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
                }
                DB::table('permissions')->whereIn('id', $ids)->delete();
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_items');
        // Packages are not restored.
    }
};

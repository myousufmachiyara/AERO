<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customer types Industrial and Walking (client's customer list, Nov 30): enum → string. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('customer_type', 30)->default('individual')->change();
        });
    }

    public function down(): void
    {
        // Left as a string column; the old enum would reject the new types.
    }
};

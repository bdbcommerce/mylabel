<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A thermal transfer ribbon (CRM-owned). It fits a printer whose ribbon limits allow its width, length, core and
     * winding (RibbonSpec::fitsPrinter()).
     */
    public function up(): void
    {
        Schema::create('ribbon_specs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            // App\Enums\RibbonType: wax | wax_resin | resin.
            $table->string('type', 16);
            $table->decimal('width_mm', 6, 1);
            $table->decimal('length_m', 6, 1);
            $table->decimal('core_mm', 5, 1);
            // App\Enums\RibbonWinding: in (ink side in) | out.
            $table->string('winding', 8)->index();
            // S11b drawings: App\Enums\RibbonColour, App\Enums\CoreNotch, an optional entered roll diameter (wins over
            // the calculated one).
            $table->string('colour', 16)->default('black');
            $table->string('core_notch', 8)->default('none');
            $table->decimal('roll_diameter_mm', 6, 1)->nullable();
            $table->timestamps();

            $table->index(['type', 'width_mm'], 'ribbon_specs_type_width_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ribbon_specs');
    }
};

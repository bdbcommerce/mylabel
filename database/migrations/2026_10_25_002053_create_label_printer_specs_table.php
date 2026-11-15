<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Media limits of a label printer (CRM-owned), used to decide which label rolls and ribbons fit
     * (LabelSpec::fitsPrinter(), RibbonSpec::fitsPrinter()). The ribbon_* columns are null for direct-thermal
     * printers, which take no ribbon.
     */
    public function up(): void
    {
        Schema::create('label_printer_specs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            // App\Enums\PrintMethod: direct_thermal | thermal_transfer (a thermal transfer printer also prints direct thermal).
            $table->string('print_method', 16)->index();
            $table->unsignedSmallInteger('dpi')->index();
            $table->decimal('max_print_width_mm', 6, 1);
            // Widest roll (liner) the printer takes; a label roll fits when its roll_width_mm is not wider.
            $table->decimal('max_media_width_mm', 6, 1)->index();
            // Label roll cores (inner diameter, mm) the printer accepts, e.g. [25, 40].
            $table->json('accepted_core_mm');
            $table->decimal('max_roll_diameter_mm', 6, 1);
            $table->decimal('ribbon_max_width_mm', 6, 1)->nullable();
            $table->decimal('ribbon_max_length_m', 6, 1)->nullable();
            $table->decimal('ribbon_core_mm', 5, 1)->nullable();
            // App\Enums\RibbonWinding values the printer takes: ["out"] or ["in", "out"].
            $table->json('ribbon_windings')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('label_printer_specs');
    }
};

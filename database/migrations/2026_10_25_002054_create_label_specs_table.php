<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A label roll (CRM-owned). The roll (liner) width is split equally into `columns` labels across, with the gaps
     * and margins of config('shop.label_geometry'): label width = (roll width - 2 x side - (N - 1) x gap) / N.
     * Printer fit checks roll_width_mm against the printer's max media width.
     */
    public function up(): void
    {
        Schema::create('label_specs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('roll_width_mm', 6, 1);
            $table->unsignedTinyInteger('columns')->default(1);
            $table->decimal('width_mm', 6, 1);
            $table->decimal('height_mm', 6, 1);
            // App\Enums\LabelMaterial: thermal | thermal_transfer_paper | polypropylene.
            $table->string('material', 32)->index();
            $table->decimal('core_mm', 5, 1);
            $table->unsignedInteger('labels_per_roll');
            $table->decimal('roll_diameter_mm', 6, 1)->nullable();
            // App\Enums\LinerColour (S11b drawings): light_yellow | white | blue | transparent.
            $table->string('liner_colour', 16)->default('light_yellow');
            $table->timestamps();

            $table->index(['width_mm', 'height_mm'], 'label_specs_size_index');
            $table->index(['roll_width_mm', 'core_mm'], 'label_specs_roll_core_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('label_specs');
    }
};

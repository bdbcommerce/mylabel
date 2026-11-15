<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('company_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Fixed role (App\Enums\ContactRole: owner, supply, accountant, it, other) next to the free-text position.
            $table->string('contact_role', 16)->default('other');
            $table->string('position')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('can_order')->default(true);
            // App\Enums\ContactStatus: active | pending. A contact registered through the Telegram Mini App stays
            // pending until the registration is approved. Company::contacts() / User::companies() see active links only.
            $table->string('status', 16)->default('active');
            $table->timestamps();
            // Generated: user_id on the primary row, null otherwise. Its unique index allows at most one primary
            // company per contact (MySQL has no partial indexes; NULLs never collide). Never written by the app.
            // Virtual, not stored: MySQL rejects ON DELETE CASCADE on the base column of a stored generated column.
            $table->unsignedBigInteger('primary_user_id')->nullable()->virtualAs('case when is_primary then user_id end');

            $table->unique(['company_id', 'user_id']);
            $table->unique('primary_user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_user');
    }
};

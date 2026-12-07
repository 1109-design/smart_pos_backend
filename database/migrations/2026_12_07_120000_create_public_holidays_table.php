<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A business's changes to the built-in public holiday calendar
 * (smart_pos core/payroll/public_holidays.dart): an extra holiday, or a
 * built-in one switched off. Leave-day counts skip holidays. Synced from the
 * tills through PayrollSync; rows are never deleted, only switched off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_holidays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('business_id')->index();
            $table->date('holiday_date');
            $table->string('name');
            // true: an extra holiday; false: a built-in one switched off.
            $table->boolean('is_holiday')->default(true);
            $table->boolean('is_active')->default(true);
            $table->string('created_by_user_id')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'holiday_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_holidays');
    }
};

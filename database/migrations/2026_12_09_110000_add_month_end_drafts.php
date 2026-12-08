<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Month-end draft invoices: which customers get one (on by default; the whole feature is off
 * until switched on), and one row per month handled, so a month is never done twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('auto_monthly_invoice')->default(true)->after('bol_email');
        });

        Schema::create('month_end_runs', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->unique(); // YYYY-MM
            $table->unsignedInteger('drafts_created')->default(0);
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('month_end_runs');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('auto_monthly_invoice');
        });
    }
};

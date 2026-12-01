<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Changes that apply to ONE delivery of a standing order only (a different amount, PO, time,
     * etc.). The standing order itself and its other deliveries are not touched. The delivery's
     * date is changed directly on scheduled_delivery_date.
     */
    public function up(): void
    {
        Schema::table('recurring_orders', function (Blueprint $table) {
            $table->json('overrides')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('recurring_orders', function (Blueprint $table) {
            $table->dropColumn('overrides');
        });
    }
};

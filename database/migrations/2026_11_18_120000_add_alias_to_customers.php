<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An internal name for a customer, used in delivery and scheduling emails and the admin screens.
     * The invoice keeps the customer's real name.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('alias')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('alias');
        });
    }
};

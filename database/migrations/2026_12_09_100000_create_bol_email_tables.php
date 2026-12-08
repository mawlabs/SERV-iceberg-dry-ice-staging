<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Automation page's morning bill-of-lading email: who gets it (off until switched on per
 * customer), where it goes, the send time, and a log of what was sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('bol_auto_email')->default(false)->after('attention');
            $table->string('bol_email')->nullable()->after('bol_auto_email');
        });

        Schema::create('automation_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('bol_email_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_id');
            $table->date('delivery_date');
            $table->unsignedInteger('deliveries')->default(0);
            $table->string('sent_to')->nullable();
            $table->string('status', 10); // sent | failed
            $table->text('error_message')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable(); // null = sent automatically
            $table->timestamps();
            $table->index(['customer_id', 'delivery_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bol_email_logs');
        Schema::dropIfExists('automation_settings');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['bol_auto_email', 'bol_email']);
        });
    }
};

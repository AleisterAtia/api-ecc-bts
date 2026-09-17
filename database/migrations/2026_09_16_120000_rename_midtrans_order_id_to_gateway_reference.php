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
        Schema::table('payments', function (Blueprint $table) {
            $table->renameColumn('midtrans_order_id', 'gateway_reference');
        });

        Schema::table('payment_notifications', function (Blueprint $table) {
            $table->renameColumn('midtrans_order_id', 'gateway_reference');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->renameColumn('gateway_reference', 'midtrans_order_id');
        });

        Schema::table('payment_notifications', function (Blueprint $table) {
            $table->renameColumn('gateway_reference', 'midtrans_order_id');
        });
    }
};

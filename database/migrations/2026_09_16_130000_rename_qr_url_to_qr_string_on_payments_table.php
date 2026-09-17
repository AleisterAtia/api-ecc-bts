<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Xendit's QRIS channel returns a raw EMVCo QR payload string to render
     * client-side, not a hosted image URL like Midtrans did — the old
     * 'qr_url' name would be actively misleading now.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->renameColumn('qr_url', 'qr_string');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->renameColumn('qr_string', 'qr_url');
        });
    }
};

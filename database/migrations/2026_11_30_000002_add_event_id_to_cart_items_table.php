<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Drop foreign keys first so MySQL allows dropping the composite unique
        // index (used by cart_id's FK) and altering service_id to nullable.
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropForeign(['cart_id']);
            $table->dropForeign(['service_id']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique(['cart_id', 'service_id']);
            $table->unsignedBigInteger('service_id')->nullable()->change();
            $table->foreignId('event_id')->nullable()->after('service_id')->constrained()->cascadeOnDelete();
            $table->unique(['cart_id', 'service_id', 'event_id']);
            $table->foreign('cart_id')->references('id')->on('carts')->cascadeOnDelete();
            $table->foreign('service_id')->references('id')->on('services');
        });
    }

    public function down(): void
    {
        DB::table('cart_items')->whereNull('service_id')->delete();

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropForeign(['cart_id']);
            $table->dropForeign(['service_id']);
            $table->dropForeign(['event_id']);
            $table->dropUnique(['cart_id', 'service_id', 'event_id']);
            $table->dropColumn('event_id');
            $table->unsignedBigInteger('service_id')->nullable(false)->change();
            $table->unique(['cart_id', 'service_id']);
            $table->foreign('cart_id')->references('id')->on('carts')->cascadeOnDelete();
            $table->foreign('service_id')->references('id')->on('services');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->unsignedInteger('price')->default(0)->after('sort_order');
            $table->unsignedInteger('quota')->nullable()->after('price');
            $table->boolean('registration_open')->default(true)->after('quota');
            $table->dateTime('registration_deadline')->nullable()->after('registration_open');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['price', 'quota', 'registration_open', 'registration_deadline']);
        });
    }
};

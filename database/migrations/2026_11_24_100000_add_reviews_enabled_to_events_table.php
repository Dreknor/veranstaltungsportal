<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veranstalter legen pro Veranstaltung fest, ob Teilnehmende um eine Bewertung gebeten werden.
 * Bestehende Veranstaltungen behalten das bisherige Verhalten (Bewertung erbeten).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('reviews_enabled')->default(true)->after('cancellation_days_before');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('reviews_enabled');
        });
    }
};

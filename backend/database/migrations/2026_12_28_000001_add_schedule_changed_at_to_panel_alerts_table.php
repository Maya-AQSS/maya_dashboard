<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desde cuándo vale el cron de una alerta. Sin este dato, poner o cambiar el cron de una alerta
 * antigua contaba las repeticiones desde su creación y la publicaba en el acto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('panel_alerts', function (Blueprint $table) {
            $table->timestampTz('schedule_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('panel_alerts', function (Blueprint $table) {
            $table->dropColumn('schedule_changed_at');
        });
    }
};

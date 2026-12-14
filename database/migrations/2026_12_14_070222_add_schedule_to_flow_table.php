<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow', function (Blueprint $table): void {
            $table->string('schedule_cron')->nullable()->index();
            $table->string('schedule_timezone', 64)->nullable();
            $table->timestamp('last_scheduled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('flow', function (Blueprint $table): void {
            $table->dropIndex(['schedule_cron']);
            $table->dropColumn(['schedule_cron', 'schedule_timezone', 'last_scheduled_at']);
        });
    }
};

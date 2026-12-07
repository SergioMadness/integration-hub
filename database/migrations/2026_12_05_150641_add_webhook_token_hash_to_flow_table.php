<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow', fn (Blueprint $table) => $table->char('webhook_token_hash', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('flow', fn (Blueprint $table) => $table->dropColumn('webhook_token_hash'));
    }
};

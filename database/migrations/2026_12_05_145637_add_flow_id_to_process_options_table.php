<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_options', function (Blueprint $table): void {
            $table->foreignUuid('flow_id')->nullable()->index()->constrained('flow')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('process_options', function (Blueprint $table): void {
            $table->dropIndex(['flow_id']);
            $table->dropConstrainedForeignId('flow_id');
        });
    }
};

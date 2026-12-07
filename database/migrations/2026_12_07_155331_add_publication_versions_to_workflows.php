<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow', function (Blueprint $table): void {
            // Existing flows are already in service. Newly created drafts start at zero.
            $table->unsignedInteger('published_version')->default(1);
            $table->unsignedInteger('editor_revision')->default(0);
            $table->longText('draft_definition')->nullable();
        });
        Schema::create('workflow_versions', function (Blueprint $table): void {
            $table->foreignUuid('flow_id')->constrained('flow')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->longText('definition');
            $table->unsignedInteger('restored_from')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->primary(['flow_id', 'version']);
        });
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->unsignedInteger('flow_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->dropColumn('flow_version');
        });
        Schema::dropIfExists('workflow_versions');
        Schema::table('flow', function (Blueprint $table): void {
            $table->dropColumn(['published_version', 'editor_revision', 'draft_definition']);
        });
    }
};

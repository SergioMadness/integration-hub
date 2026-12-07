<?php

use Database\Seeders\WorkflowTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        (new WorkflowTemplateSeeder)->run();
    }

    public function down(): void
    {
        DB::table('workflow_templates')->whereIn('id', ['orders', 'web-leads', 'payment-alerts', 'support'])
            ->where('revision', 0)->delete();
    }
};

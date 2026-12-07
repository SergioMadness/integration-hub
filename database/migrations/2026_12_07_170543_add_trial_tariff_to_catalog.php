<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string TRIAL_ID = 'bd255301-90df-4b96-b87f-7a672fb32790';

    public function up(): void
    {
        DB::table('tariffs')->upsert([[
            'id' => self::TRIAL_ID, 'name' => 'Пробный', 'price_minor' => 0,
            'days' => 7, 'run_limit' => 100, 'step_limit' => 1000, 'published' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['id'], ['published', 'updated_at']);
    }

    public function down(): void
    {
        $trial = DB::table('tariffs')->where('id', self::TRIAL_ID);
        if (DB::table('billing_orders')->where('tariff_id', self::TRIAL_ID)->exists()) {
            $trial->update(['published' => false]);
        } else {
            $trial->delete();
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tariffs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->unsignedBigInteger('price_minor');
            $table->unsignedInteger('days');
            $table->unsignedInteger('run_limit');
            $table->unsignedInteger('step_limit');
            $table->boolean('published')->default(false);
            $table->timestamps();
        });
        Schema::create('billing_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('owner_id');
            $table->foreignUuid('tariff_id')->constrained('tariffs');
            $table->uuid('purchase_key');
            $table->unique(['owner_id', 'purchase_key']);
            $table->string('name');
            $table->unsignedBigInteger('price_minor');
            $table->unsignedInteger('days');
            $table->unsignedInteger('run_limit');
            $table->unsignedInteger('step_limit');
            $table->unsignedInteger('runs_used')->default(0);
            $table->unsignedInteger('steps_used')->default(0);
            $table->string('status', 20);
            $table->uuid('provider_id')->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->index(['owner_id', 'status', 'ends_at']);
            $table->timestamps();
        });
        Schema::create('billing_usage', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('owner_id')->index();
            $table->uuid('flow_id')->nullable();
            $table->foreignUuid('order_id')->nullable()->constrained('billing_orders');
            $table->string('source', 16);
            $table->string('status', 16);
            $table->unsignedInteger('steps')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_usage');
        Schema::dropIfExists('billing_orders');
        Schema::dropIfExists('tariffs');
    }
};

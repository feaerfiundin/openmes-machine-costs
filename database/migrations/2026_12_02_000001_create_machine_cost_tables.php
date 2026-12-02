<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Hourly rates of a workstation. Zero (the default) means "not costed".
        Schema::create('machine_cost_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workstation_id')->unique()->constrained('workstations')->cascadeOnDelete();
            $table->decimal('running_rate', 12, 4)->default(0);
            $table->decimal('setup_rate', 12, 4)->default(0);
            $table->decimal('maintenance_rate', 12, 4)->default(0);
            $table->timestamps();
        });

        // What the module booked on a work order, one row per workstation and
        // kind, linked to the additional cost it keeps up to date. The unique
        // key is what makes a recalculation replace instead of duplicate.
        Schema::create('machine_cost_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained('work_orders')->cascadeOnDelete();
            $table->foreignId('workstation_id')->constrained('workstations')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->decimal('quantity', 14, 4);
            $table->string('unit', 10);
            $table->decimal('rate', 12, 4);
            $table->decimal('amount', 14, 2);
            $table->foreignId('additional_cost_id')->nullable()->constrained('additional_costs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['work_order_id', 'workstation_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_cost_entries');
        Schema::dropIfExists('machine_cost_rates');
    }
};

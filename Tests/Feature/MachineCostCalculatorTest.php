<?php

namespace Modules\MachineCosts\Tests\Feature;

use App\Models\AdditionalCost;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\MachineEvent;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Production\ProductionCostService;
use Carbon\Carbon;
use Modules\MachineCosts\Models\MachineCostEntry;
use Modules\MachineCosts\Models\MachineCostRate;
use Modules\MachineCosts\Services\MachineCostCalculator;
use Modules\MachineCosts\Support\MachineCostSettings;
use Modules\MachineCosts\Tests\MachineCostsTestCase;

class MachineCostCalculatorTest extends MachineCostsTestCase
{
    private MachineCostCalculator $calculator;

    private WorkOrder $order;

    private Workstation $press;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = app(MachineCostCalculator::class);
        $this->order = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_IN_PROGRESS, 'produced_qty' => 10]);
        $this->press = Workstation::factory()->create(['code' => 'PRESS', 'line_id' => \App\Models\Line::factory()]);
    }

    private function step(array $attributes = [], ?Batch $batch = null): BatchStep
    {
        $batch ??= Batch::factory()->create(['work_order_id' => $this->order->id]);

        return BatchStep::factory()->create(array_merge([
            'batch_id' => $batch->id,
            'workstation_id' => $this->press->id,
            'status' => BatchStep::STATUS_DONE,
            'started_at' => Carbon::parse('2026-12-01 08:00:00'),
            'completed_at' => Carbon::parse('2026-12-01 10:00:00'),
            'actual_machine_minutes' => 90,
            'actual_setup_minutes' => 30,
        ], $attributes));
    }

    private function rates(float $running = 40, float $setup = 60, float $maintenance = 5): void
    {
        MachineCostRate::create([
            'workstation_id' => $this->press->id,
            'running_rate' => $running, 'setup_rate' => $setup, 'maintenance_rate' => $maintenance,
        ]);
    }

    private function meter(string $at, float $kwh, string $tag = 'energy_kwh'): void
    {
        MachineEvent::create([
            'workstation_id' => $this->press->id,
            'event_type' => MachineEvent::TYPE_TELEMETRY,
            'payload' => [$tag => $kwh],
            'event_timestamp' => Carbon::parse($at),
            'correlation_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
    }

    private function byKind(array $lines): array
    {
        return collect($lines)->keyBy('kind')->all();
    }

    public function test_running_setup_and_maintenance_are_charged_on_the_recorded_minutes(): void
    {
        $this->rates();
        $this->step();

        $lines = $this->byKind($this->calculator->lines($this->order));

        $this->assertEquals(1.5, $lines['running']['quantity']);
        $this->assertEquals(60.0, $lines['running']['amount']);       // 1.5 h × 40
        $this->assertEquals(7.5, $lines['maintenance']['amount']);    // 1.5 h × 5
        $this->assertEquals(30.0, $lines['setup']['amount']);         // 0.5 h × 60
        $this->assertArrayNotHasKey('energy', $lines, 'no price set: no energy cost');
    }

    public function test_run_minutes_are_used_when_no_machine_time_was_recorded(): void
    {
        $this->rates(running: 40, setup: 0, maintenance: 0);
        $this->step(['actual_machine_minutes' => null, 'actual_run_minutes' => 60]);

        $this->assertEquals(40.0, $this->byKind($this->calculator->lines($this->order))['running']['amount']);
    }

    public function test_steps_of_the_same_workstation_add_up(): void
    {
        $this->rates(running: 60, setup: 0, maintenance: 0);
        $this->step(['actual_machine_minutes' => 30]);
        $this->step(['actual_machine_minutes' => 30]);

        $line = $this->byKind($this->calculator->lines($this->order))['running'];
        $this->assertEquals(1.0, $line['quantity']);
        $this->assertEquals(60.0, $line['amount']);
    }

    public function test_a_workstation_without_rates_costs_nothing(): void
    {
        $this->step();

        $this->assertSame([], $this->calculator->lines($this->order));
    }

    public function test_cancelled_batches_and_unfinished_steps_are_ignored(): void
    {
        $this->rates(running: 60, setup: 0, maintenance: 0);
        $this->step(['actual_machine_minutes' => 60], Batch::factory()->create(['work_order_id' => $this->order->id, 'status' => Batch::STATUS_CANCELLED]));
        $this->step(['actual_machine_minutes' => 60, 'status' => BatchStep::STATUS_IN_PROGRESS]);

        $this->assertSame([], $this->calculator->lines($this->order));
    }

    public function test_energy_is_the_meter_difference_over_the_step(): void
    {
        MachineCostSettings::save(true, 'energy_kwh', 0.25);
        $this->step();
        $this->meter('2026-12-01 07:30:00', 1000.0);   // before the start: the starting point
        $this->meter('2026-12-01 09:00:00', 1030.0);
        $this->meter('2026-12-01 10:00:00', 1042.5);   // at the end
        $this->meter('2026-12-01 11:00:00', 1090.0);   // after: not this step

        $line = $this->byKind($this->calculator->lines($this->order))['energy'];

        $this->assertEquals(42.5, $line['quantity']);
        $this->assertEquals(10.63, $line['amount']);   // 42.5 kWh × 0.25
    }

    public function test_energy_starts_from_the_first_reading_after_the_start_when_none_came_before(): void
    {
        MachineCostSettings::save(true, 'energy_kwh', 1);
        $this->step();
        $this->meter('2026-12-01 08:10:00', 500.0);
        $this->meter('2026-12-01 10:00:00', 510.0);

        $this->assertEquals(10.0, $this->byKind($this->calculator->lines($this->order))['energy']['quantity']);
    }

    public function test_a_meter_that_went_back_or_is_missing_counts_as_zero(): void
    {
        MachineCostSettings::save(true, 'energy_kwh', 1);
        $this->step();
        $this->meter('2026-12-01 07:00:00', 900.0);
        $this->meter('2026-12-01 10:00:00', 5.0);       // reset

        $this->assertArrayNotHasKey('energy', $this->byKind($this->calculator->lines($this->order)));
    }

    public function test_only_the_configured_tag_is_read(): void
    {
        MachineCostSettings::save(true, 'meter_a', 1);
        $this->step();
        $this->meter('2026-12-01 07:00:00', 100.0, 'meter_a');
        $this->meter('2026-12-01 10:00:00', 110.0, 'meter_a');
        $this->meter('2026-12-01 07:00:00', 0.0, 'temperature');
        $this->meter('2026-12-01 10:00:00', 900.0, 'temperature');

        $this->assertEquals(10.0, $this->byKind($this->calculator->lines($this->order))['energy']['quantity']);
    }

    public function test_apply_books_additional_costs_and_the_cost_report_sees_them(): void
    {
        $this->rates();
        $this->step();

        $this->calculator->apply($this->order);

        $this->assertSame(3, MachineCostEntry::where('work_order_id', $this->order->id)->count());
        $this->assertEquals(97.5, (float) AdditionalCost::where('work_order_id', $this->order->id)->sum('amount'));

        $breakdown = app(ProductionCostService::class)->breakdown($this->order->fresh(['additionalCosts', 'materialAllocations', 'employeeActivities']));
        $this->assertEquals(97.5, $breakdown['additional']['total']);
        $this->assertStringContainsString('PRESS', collect($breakdown['additional']['items'])->pluck('description')->implode(' '));
    }

    public function test_apply_is_idempotent_and_replaces_changed_amounts(): void
    {
        $this->rates();
        $this->step();

        $this->calculator->apply($this->order);
        $this->calculator->apply($this->order);
        $this->assertSame(3, AdditionalCost::where('work_order_id', $this->order->id)->count());

        MachineCostRate::where('workstation_id', $this->press->id)->update(['running_rate' => 80]);
        $this->calculator->apply($this->order);

        $this->assertSame(3, AdditionalCost::where('work_order_id', $this->order->id)->count());
        $this->assertEquals(120.0, (float) MachineCostEntry::where('kind', 'running')->value('amount'));
        $this->assertEquals(120.0, (float) AdditionalCost::whereIn('id', MachineCostEntry::where('kind', 'running')->pluck('additional_cost_id'))->value('amount'));
    }

    public function test_a_line_that_no_longer_applies_is_removed(): void
    {
        $this->rates();
        $this->step();
        $this->calculator->apply($this->order);

        MachineCostRate::where('workstation_id', $this->press->id)->update(['setup_rate' => 0, 'maintenance_rate' => 0]);
        $this->calculator->apply($this->order);

        $this->assertSame(['running'], MachineCostEntry::pluck('kind')->all());
        $this->assertSame(1, AdditionalCost::where('work_order_id', $this->order->id)->count());
    }

    public function test_clear_removes_everything_the_module_booked_and_nothing_else(): void
    {
        $this->rates();
        $this->step();
        $manual = AdditionalCost::factory()->create(['work_order_id' => $this->order->id, 'amount' => 12]);
        $this->calculator->apply($this->order);

        $this->calculator->clear($this->order);

        $this->assertSame(0, MachineCostEntry::count());
        $this->assertSame([$manual->id], AdditionalCost::where('work_order_id', $this->order->id)->pluck('id')->all());
    }
}

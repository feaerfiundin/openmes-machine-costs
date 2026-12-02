<?php

namespace Modules\MachineCosts\Tests\Feature;

use App\Models\AdditionalCost;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Carbon\Carbon;
use Modules\MachineCosts\Models\MachineCostRate;
use Modules\MachineCosts\Support\MachineCostSettings;
use Modules\MachineCosts\Tests\MachineCostsTestCase;
use Spatie\Permission\Models\Role;

class MachineCostsFlowTest extends MachineCostsTestCase
{
    private User $admin;

    private Workstation $press;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Admin', 'web');
        Role::findOrCreate('Operator', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->press = Workstation::factory()->create(['code' => 'PRESS', 'line_id' => \App\Models\Line::factory()]);
        MachineCostRate::create(['workstation_id' => $this->press->id, 'running_rate' => 60, 'setup_rate' => 0, 'maintenance_rate' => 0]);
    }

    private function inProgressOrder(): WorkOrder
    {
        $order = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_IN_PROGRESS, 'produced_qty' => 5]);
        BatchStep::factory()->create([
            'batch_id' => Batch::factory()->create(['work_order_id' => $order->id])->id,
            'workstation_id' => $this->press->id,
            'status' => BatchStep::STATUS_DONE,
            'started_at' => Carbon::parse('2026-12-01 08:00:00'),
            'completed_at' => Carbon::parse('2026-12-01 09:00:00'),
            'actual_machine_minutes' => 60,
        ]);

        return $order;
    }

    private function complete(WorkOrder $order): void
    {
        $order->update(['status' => WorkOrder::STATUS_DONE, 'completed_at' => now()]);
    }

    public function test_completing_an_order_books_its_machine_costs(): void
    {
        $order = $this->inProgressOrder();

        $this->complete($order);

        $this->assertEquals(60.0, (float) AdditionalCost::where('work_order_id', $order->id)->sum('amount'));
    }

    public function test_nothing_is_booked_when_automatic_booking_is_off(): void
    {
        MachineCostSettings::save(false, 'energy_kwh', 0);
        $order = $this->inProgressOrder();

        $this->complete($order);

        $this->assertSame(0, AdditionalCost::where('work_order_id', $order->id)->count());
    }

    public function test_the_recalculate_command_books_completed_orders(): void
    {
        MachineCostSettings::save(false, 'energy_kwh', 0);
        $order = $this->inProgressOrder();
        $this->complete($order);

        $this->artisan('machine-costs:recalculate')->assertSuccessful();

        $this->assertEquals(60.0, (float) AdditionalCost::where('work_order_id', $order->id)->sum('amount'));
    }

    public function test_the_recalculate_command_can_be_limited_to_an_order_or_a_date(): void
    {
        MachineCostSettings::save(false, 'energy_kwh', 0);
        $order = $this->inProgressOrder();
        $this->complete($order);

        $this->artisan('machine-costs:recalculate', ['--since' => '2999-01-01'])->assertSuccessful();
        $this->assertSame(0, AdditionalCost::where('work_order_id', $order->id)->count());

        $this->artisan('machine-costs:recalculate', ['--order' => $order->order_no])->assertSuccessful();
        $this->assertSame(1, AdditionalCost::where('work_order_id', $order->id)->count());
    }

    public function test_admin_opens_the_page_with_the_workstations_and_their_rates(): void
    {
        $this->actingAs($this->admin)->get(route('admin.machine-costs.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('admin/machine-costs/Index')
                ->where('workstations.0.code', 'PRESS')
                ->where('workstations.0.running_rate', 60)
                ->where('energyTag', 'energy_kwh')
                ->where('autoApply', true));
    }

    public function test_admin_saves_rates_and_energy_settings(): void
    {
        $other = Workstation::factory()->create(['code' => 'OVEN', 'line_id' => \App\Models\Line::factory()]);

        $this->actingAs($this->admin)->put(route('admin.machine-costs.update'), [
            'auto_apply' => false,
            'energy_tag' => 'kwh_total',
            'energy_price' => '0.31',
            'rates' => [
                ['workstation_id' => $this->press->id, 'running_rate' => '75.5', 'setup_rate' => '', 'maintenance_rate' => '4'],
                ['workstation_id' => $other->id, 'running_rate' => '20', 'setup_rate' => '10', 'maintenance_rate' => '0'],
            ],
        ])->assertRedirect(route('admin.machine-costs.index'));

        $this->assertEquals(75.5, MachineCostRate::where('workstation_id', $this->press->id)->value('running_rate'));
        $this->assertEquals(0.0, MachineCostRate::where('workstation_id', $this->press->id)->value('setup_rate'));
        $this->assertEquals(10.0, MachineCostRate::where('workstation_id', $other->id)->value('setup_rate'));
        $this->assertFalse(MachineCostSettings::autoApply());
        $this->assertSame('kwh_total', MachineCostSettings::energyTag());
        $this->assertEquals(0.31, MachineCostSettings::energyPrice());
    }

    public function test_invalid_input_is_refused(): void
    {
        $payload = ['auto_apply' => true, 'energy_tag' => 'energy_kwh', 'energy_price' => 0, 'rates' => []];

        $this->actingAs($this->admin)->put(route('admin.machine-costs.update'), array_merge($payload, ['energy_tag' => 'a.b']))
            ->assertSessionHasErrors('energy_tag');
        $this->actingAs($this->admin)->put(route('admin.machine-costs.update'), array_merge($payload, ['energy_price' => -1]))
            ->assertSessionHasErrors('energy_price');
        $this->actingAs($this->admin)->put(route('admin.machine-costs.update'), array_merge($payload, ['rates' => [['workstation_id' => $this->press->id, 'running_rate' => -5]]]))
            ->assertSessionHasErrors('rates.0.running_rate');
        $this->actingAs($this->admin)->put(route('admin.machine-costs.update'), array_merge($payload, ['rates' => [['workstation_id' => 999999, 'running_rate' => 1]]]))
            ->assertSessionHasErrors('rates.0.workstation_id');

        $this->assertEquals(60.0, MachineCostRate::where('workstation_id', $this->press->id)->value('running_rate'));
    }

    public function test_admin_recalculates_from_the_page(): void
    {
        MachineCostSettings::save(false, 'energy_kwh', 0);
        $order = $this->inProgressOrder();
        $this->complete($order);

        $this->actingAs($this->admin)->post(route('admin.machine-costs.recalculate'))
            ->assertRedirect(route('admin.machine-costs.index'));

        $this->assertSame(1, AdditionalCost::where('work_order_id', $order->id)->count());
    }

    public function test_guests_and_operators_cannot_open_or_change_anything(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole('Operator');

        $this->get(route('admin.machine-costs.index'))->assertRedirect(route('login'));
        $this->put(route('admin.machine-costs.update'), [])->assertRedirect(route('login'));
        $this->post(route('admin.machine-costs.recalculate'))->assertRedirect(route('login'));

        $this->actingAs($operator)->get(route('admin.machine-costs.index'))->assertForbidden();
        $this->actingAs($operator)->put(route('admin.machine-costs.update'), ['auto_apply' => true, 'energy_tag' => 'x', 'energy_price' => 1, 'rates' => []])->assertForbidden();
        $this->actingAs($operator)->post(route('admin.machine-costs.recalculate'))->assertForbidden();
    }
}

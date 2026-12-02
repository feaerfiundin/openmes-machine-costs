<?php

namespace Modules\MachineCosts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Workstation;
use App\Support\CurrencyRegistry;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\MachineCosts\Console\RecalculateMachineCosts;
use Modules\MachineCosts\Http\Requests\UpdateMachineCostsRequest;
use Modules\MachineCosts\Models\MachineCostRate;
use Modules\MachineCosts\Services\MachineCostCalculator;
use Modules\MachineCosts\Support\MachineCostSettings;

/** Admin → Machine costs: hourly rates per workstation, energy price, recalculation. */
class MachineCostController extends Controller
{
    public function index()
    {
        $rates = MachineCostRate::query()->get()->keyBy('workstation_id');

        $workstations = Workstation::query()
            ->with('line:id,code,name')
            ->orderBy('line_id')->orderBy('code')
            ->get(['id', 'code', 'name', 'line_id'])
            ->map(fn (Workstation $w) => [
                'workstation_id' => $w->id,
                'code' => $w->code,
                'name' => $w->name,
                'line' => $w->line?->name,
                'running_rate' => $rates->get($w->id)?->running_rate ?? 0,
                'setup_rate' => $rates->get($w->id)?->setup_rate ?? 0,
                'maintenance_rate' => $rates->get($w->id)?->maintenance_rate ?? 0,
            ])->values();

        return Inertia::render('admin/machine-costs/Index', [
            'workstations' => $workstations,
            'autoApply' => MachineCostSettings::autoApply(),
            'energyTag' => MachineCostSettings::energyTag(),
            'energyPrice' => MachineCostSettings::energyPrice(),
            'currency' => CurrencyRegistry::current(),
        ]);
    }

    public function update(UpdateMachineCostsRequest $request)
    {
        $data = $request->validated();

        MachineCostSettings::save((bool) $data['auto_apply'], $data['energy_tag'], (float) $data['energy_price']);

        foreach ($data['rates'] as $row) {
            MachineCostRate::updateOrCreate(
                ['workstation_id' => $row['workstation_id']],
                [
                    'running_rate' => (float) ($row['running_rate'] ?? 0),
                    'setup_rate' => (float) ($row['setup_rate'] ?? 0),
                    'maintenance_rate' => (float) ($row['maintenance_rate'] ?? 0),
                ],
            );
        }

        return redirect()->route('admin.machine-costs.index')->with('success', __('Machine cost settings saved.'));
    }

    /** Book the costs again on completed orders, after a change of rates. */
    public function recalculate(Request $request, MachineCostCalculator $calculator)
    {
        $validated = $request->validate(['since' => ['nullable', 'date']]);

        $count = app(RecalculateMachineCosts::class)->recalculate($calculator, $validated['since'] ?? null);

        return redirect()->route('admin.machine-costs.index')
            ->with('success', trans_choice(':count work order recalculated.|:count work orders recalculated.', $count, ['count' => $count]));
    }
}

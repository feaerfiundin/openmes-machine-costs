<?php

namespace Modules\MachineCosts\Services;

use App\Models\AdditionalCost;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\CostSource;
use App\Models\MachineEvent;
use App\Models\WorkOrder;
use App\Support\CurrencyRegistry;
use Illuminate\Support\Facades\DB;
use Modules\MachineCosts\Models\MachineCostEntry;
use Modules\MachineCosts\Models\MachineCostRate;
use Modules\MachineCosts\Support\MachineCostSettings;

/**
 * Turns the machine data OpenMES already keeps into additional costs.
 *
 * Per workstation of the work order, from its completed steps:
 *
 *  - running      machine hours × running rate. The hours are the step's
 *                 `actual_machine_minutes` (machine time recorded from the
 *                 machine's RUNNING state), or its `actual_run_minutes` (the
 *                 time the operator confirmed) when no machine time exists.
 *  - maintenance  the same machine hours × maintenance rate: the maintenance
 *                 cost of the machine spread over the hours it works.
 *  - setup        `actual_setup_minutes` × setup rate.
 *  - energy       cumulative kWh meter (a telemetry tag) at the end of the step
 *                 minus at its start, × price per kWh.
 *
 * Each line becomes an additional cost of the work order (so the cost report,
 * its CSV export and the ERP settlement include it) tied to a row of
 * `machine_cost_entries`, which lets a recalculation replace the line instead
 * of adding a second one.
 */
class MachineCostCalculator
{
    public const RUNNING = 'running';

    public const SETUP = 'setup';

    public const MAINTENANCE = 'maintenance';

    public const ENERGY = 'energy';

    /** kind => [cost source code, name, unit] */
    private const SOURCES = [
        self::RUNNING => ['MACHINE-RUNNING', 'Machine running time', 'h'],
        self::SETUP => ['MACHINE-SETUP', 'Machine setup time', 'h'],
        self::MAINTENANCE => ['MACHINE-MAINTENANCE', 'Machine maintenance', 'h'],
        self::ENERGY => ['MACHINE-ENERGY', 'Machine energy', 'kWh'],
    ];

    /**
     * The cost lines of a work order, without writing anything.
     *
     * @return list<array{workstation_id: int, workstation: string, kind: string, quantity: float, unit: string, rate: float, amount: float}>
     */
    public function lines(WorkOrder $workOrder): array
    {
        $steps = BatchStep::query()
            ->whereIn('batch_id', Batch::query()
                ->where('work_order_id', $workOrder->getKey())
                ->where('status', '!=', Batch::STATUS_CANCELLED)
                ->select('id'))
            ->where('status', BatchStep::STATUS_DONE)
            ->whereNotNull('workstation_id')
            ->with('workstation:id,code,name')
            ->get();

        $rates = MachineCostRate::query()
            ->whereIn('workstation_id', $steps->pluck('workstation_id')->unique())
            ->get()->keyBy('workstation_id');

        $tag = MachineCostSettings::energyTag();
        $price = MachineCostSettings::energyPrice();
        $lines = [];

        foreach ($steps->groupBy('workstation_id') as $workstationId => $workstationSteps) {
            $rate = $rates->get($workstationId);
            $name = $workstationSteps->first()->workstation?->code ?? ('#'.$workstationId);

            $runMinutes = $workstationSteps->sum(fn (BatchStep $s) => $this->runMinutes($s));
            $setupMinutes = $workstationSteps->sum(fn (BatchStep $s) => (int) $s->actual_setup_minutes);

            if ($rate) {
                $lines[] = $this->line((int) $workstationId, $name, self::RUNNING, $runMinutes / 60, 'h', $rate->running_rate);
                $lines[] = $this->line((int) $workstationId, $name, self::MAINTENANCE, $runMinutes / 60, 'h', $rate->maintenance_rate);
                $lines[] = $this->line((int) $workstationId, $name, self::SETUP, $setupMinutes / 60, 'h', $rate->setup_rate);
            }

            if ($price > 0) {
                $kwh = $workstationSteps->sum(fn (BatchStep $s) => $this->kwh($s, $tag));
                $lines[] = $this->line((int) $workstationId, $name, self::ENERGY, $kwh, 'kWh', $price);
            }
        }

        // A line with nothing to charge is not a line.
        return array_values(array_filter($lines, fn (array $l) => $l['quantity'] > 0 && $l['rate'] > 0 && $l['amount'] > 0));
    }

    /**
     * Book the lines on the work order and remove what no longer applies.
     * Idempotent: running it twice leaves one additional cost per line.
     *
     * @return list<array<string, mixed>> the lines now booked
     */
    public function apply(WorkOrder $workOrder): array
    {
        $lines = $this->lines($workOrder);
        $currency = CurrencyRegistry::current();

        DB::transaction(function () use ($workOrder, $lines, $currency) {
            $keep = [];

            foreach ($lines as $line) {
                $entry = MachineCostEntry::firstOrNew([
                    'work_order_id' => $workOrder->getKey(),
                    'workstation_id' => $line['workstation_id'],
                    'kind' => $line['kind'],
                ]);

                $cost = $entry->additional_cost_id ? AdditionalCost::find($entry->additional_cost_id) : null;
                $attributes = [
                    'cost_source_id' => $this->source($line['kind'], $currency)->getKey(),
                    'description' => $this->description($line),
                    'amount' => $line['amount'],
                    'currency' => $currency,
                ];
                $cost = $cost ? tap($cost)->update($attributes) : AdditionalCost::create($attributes + ['work_order_id' => $workOrder->getKey()]);

                $entry->fill([
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'],
                    'rate' => $line['rate'],
                    'amount' => $line['amount'],
                    'additional_cost_id' => $cost->getKey(),
                ])->save();
                $keep[] = $entry->getKey();
            }

            $this->forget($workOrder, $keep);
        });

        return $lines;
    }

    /** Remove the lines this module booked on a work order. */
    public function clear(WorkOrder $workOrder): void
    {
        DB::transaction(fn () => $this->forget($workOrder, []));
    }

    /** @param list<int> $keep ids of the entries that stay */
    private function forget(WorkOrder $workOrder, array $keep): void
    {
        $stale = MachineCostEntry::query()
            ->where('work_order_id', $workOrder->getKey())
            ->whereNotIn('id', $keep)
            ->get();

        AdditionalCost::query()->whereIn('id', $stale->pluck('additional_cost_id')->filter())->get()->each->delete();
        MachineCostEntry::query()->whereIn('id', $stale->pluck('id'))->delete();
    }

    private function runMinutes(BatchStep $step): int
    {
        return (int) ($step->actual_machine_minutes ?: $step->actual_run_minutes ?: 0);
    }

    /**
     * kWh used while a step ran: the meter at its end minus at its start. The
     * reading "at" a moment is the last one at or before it, so a step is not
     * charged for what the meter showed hours earlier; with no reading before
     * the start, the first one after it is the starting point. A meter that went
     * down (reset or replaced) cannot be measured and counts as zero.
     */
    private function kwh(BatchStep $step, string $tag): float
    {
        if (! $step->started_at || ! $step->completed_at) {
            return 0.0;
        }

        $end = $this->reading($step->workstation_id, $tag, $step->completed_at, before: true);
        $start = $this->reading($step->workstation_id, $tag, $step->started_at, before: true)
            ?? $this->reading($step->workstation_id, $tag, $step->started_at, before: false);

        if ($start === null || $end === null || $end < $start) {
            return 0.0;
        }

        return round($end - $start, 4);
    }

    private function reading(int $workstationId, string $tag, $at, bool $before): ?float
    {
        $query = MachineEvent::query()
            ->where('workstation_id', $workstationId)
            ->where('event_type', MachineEvent::TYPE_TELEMETRY)
            ->whereNotNull("payload->{$tag}");

        $event = $before
            ? $query->where('event_timestamp', '<=', $at)->orderByDesc('event_timestamp')->first()
            : $query->where('event_timestamp', '>=', $at)->orderBy('event_timestamp')->first();

        $value = $event?->payload[$tag] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    private function line(int $workstationId, string $workstation, string $kind, float $quantity, string $unit, float $rate): array
    {
        $quantity = round($quantity, 4);

        return [
            'workstation_id' => $workstationId,
            'workstation' => $workstation,
            'kind' => $kind,
            'quantity' => $quantity,
            'unit' => $unit,
            'rate' => round($rate, 4),
            'amount' => round($quantity * $rate, 2),
        ];
    }

    private function description(array $line): string
    {
        $label = match ($line['kind']) {
            self::RUNNING => __('Machine running'),
            self::SETUP => __('Machine setup'),
            self::MAINTENANCE => __('Machine maintenance'),
            self::ENERGY => __('Machine energy'),
        };

        return __(':label · :workstation: :quantity :unit × :rate', [
            'label' => $label,
            'workstation' => $line['workstation'],
            'quantity' => rtrim(rtrim(number_format($line['quantity'], 2, '.', ''), '0'), '.'),
            'unit' => $line['unit'],
            'rate' => number_format($line['rate'], 2, '.', ''),
        ]);
    }

    private function source(string $kind, string $currency): CostSource
    {
        [$code, $name, $unit] = self::SOURCES[$kind];

        return CostSource::withTrashed()->firstOrCreate(
            ['code' => $code],
            ['name' => $name, 'unit' => $unit, 'unit_cost' => 0, 'currency' => $currency, 'is_active' => true],
        );
    }
}

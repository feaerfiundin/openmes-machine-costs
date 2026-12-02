<?php

namespace Modules\MachineCosts\Console;

use App\Models\WorkOrder;
use Illuminate\Console\Command;
use Modules\MachineCosts\Services\MachineCostCalculator;

class RecalculateMachineCosts extends Command
{
    protected $signature = 'machine-costs:recalculate {--since= : only work orders completed on or after this date (YYYY-MM-DD)} {--order= : a single order number}';

    protected $description = 'Book the machine costs of completed work orders again, after a change of rates';

    public function handle(MachineCostCalculator $calculator): int
    {
        $count = $this->recalculate($calculator, $this->option('since') ?: null, $this->option('order') ?: null);
        $this->info("Machine costs booked on {$count} work order(s).");

        return self::SUCCESS;
    }

    public function recalculate(MachineCostCalculator $calculator, ?string $since = null, ?string $orderNo = null): int
    {
        $count = 0;
        WorkOrder::query()
            ->where('status', WorkOrder::STATUS_DONE)
            ->when($since, fn ($q) => $q->where('completed_at', '>=', $since))
            ->when($orderNo, fn ($q) => $q->where('order_no', $orderNo))
            ->orderBy('id')
            ->chunkById(100, function ($orders) use ($calculator, &$count) {
                foreach ($orders as $order) {
                    $calculator->apply($order);
                    $count++;
                }
            });

        return $count;
    }
}

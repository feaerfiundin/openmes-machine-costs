<?php

namespace Modules\MachineCosts\Listeners;

use App\Events\WorkOrder\WorkOrderCompleted;
use Illuminate\Support\Facades\Log;
use Modules\MachineCosts\Services\MachineCostCalculator;
use Modules\MachineCosts\Support\MachineCostSettings;

/**
 * Books the machine costs of a work order when it is completed. Like core's own
 * listeners it never breaks the completion it reacts to: on a failure the order
 * stays completed and the costs can be booked later from Admin → Machine costs.
 */
class ApplyMachineCostsOnCompletion
{
    public function __construct(private MachineCostCalculator $calculator) {}

    public function handle(WorkOrderCompleted $event): void
    {
        if (! MachineCostSettings::autoApply()) {
            return;
        }

        try {
            $this->calculator->apply($event->workOrder);
        } catch (\Throwable $e) {
            Log::warning('Could not book machine costs for completed work order', [
                'work_order_id' => $event->workOrder->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}

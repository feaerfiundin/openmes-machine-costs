<?php

namespace Modules\MachineCosts\Models;

use App\Models\AdditionalCost;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MachineCostEntry extends Model
{
    protected $table = 'machine_cost_entries';

    protected $fillable = [
        'work_order_id', 'workstation_id', 'kind', 'quantity', 'unit', 'rate', 'amount', 'additional_cost_id',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'rate' => 'float', 'amount' => 'float'];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    public function additionalCost(): BelongsTo
    {
        return $this->belongsTo(AdditionalCost::class);
    }
}

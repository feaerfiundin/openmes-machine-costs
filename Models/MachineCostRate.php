<?php

namespace Modules\MachineCosts\Models;

use App\Models\Workstation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MachineCostRate extends Model
{
    protected $table = 'machine_cost_rates';

    protected $fillable = ['workstation_id', 'running_rate', 'setup_rate', 'maintenance_rate'];

    protected function casts(): array
    {
        return [
            'running_rate' => 'float',
            'setup_rate' => 'float',
            'maintenance_rate' => 'float',
        ];
    }

    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }
}

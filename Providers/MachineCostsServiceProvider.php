<?php

namespace Modules\MachineCosts\Providers;

use App\Events\WorkOrder\WorkOrderCompleted;
use App\Services\MenuRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\MachineCosts\Console\RecalculateMachineCosts;
use Modules\MachineCosts\Listeners\ApplyMachineCostsOnCompletion;

/**
 * Machine running, setup and maintenance cost and energy cost for OpenMES.
 *
 * Nothing in core is changed: the module reads the machine time and meter
 * readings core already records and writes ordinary additional costs, which the
 * cost report, its CSV export and the ERP settlement already know how to show.
 */
class MachineCostsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');

        $this->app->make(MenuRegistry::class)
            ->addItem('admin', 'Machine costs', '/admin/machine-costs', order: 62, icon: 'calculator');

        Event::listen(WorkOrderCompleted::class, ApplyMachineCostsOnCompletion::class);

        if ($this->app->runningInConsole()) {
            $this->commands([RecalculateMachineCosts::class]);
        }
    }
}

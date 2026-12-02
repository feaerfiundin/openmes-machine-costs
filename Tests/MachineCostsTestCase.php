<?php

namespace Modules\MachineCosts\Tests;

use Modules\MachineCosts\Providers\MachineCostsServiceProvider;
use Tests\Support\ModuleTestCase;

/**
 * Registers the provider on a fresh application and migrates the module's own
 * tables inside each test's transaction (core's suite never sees them).
 */
abstract class MachineCostsTestCase extends ModuleTestCase
{
    protected string $module = 'MachineCosts';

    protected string $provider = MachineCostsServiceProvider::class;

    protected string $probeTable = 'machine_cost_rates';

    protected function setUp(): void
    {
        parent::setUp();

        config(['inertia.pages.paths' => array_merge(
            (array) config('inertia.pages.paths', [resource_path('js/Pages')]),
            [dirname(__DIR__).'/resources/js/Pages'],
        )]);
    }
}

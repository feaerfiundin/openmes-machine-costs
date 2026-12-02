# OpenMES Machine costs module

Adds the cost of the machines to a work order's production cost, for
[OpenMES](https://github.com/Mes-Open/OpenMes), without changing the core.

OpenMES already records, for every completed step, the machine time, the setup
time and (with a machine connection) meter readings; its cost report knows the
*additional costs*. This module connects the two: when a work order is completed
it books additional costs, which then show up in the **Production Cost report**,
its CSV export and the **ERP settlement** (so also in Odoo, with the connector's
option to add OpenMES costs to the manufacturing order cost).

## What is charged

Per workstation of the order, from its completed steps:

| Cost | Quantity | Rate |
|---|---|---|
| **Running** | machine hours¹ | running rate per hour |
| **Maintenance** | the same machine hours | maintenance rate per hour — the maintenance cost of the machine spread over the hours it works |
| **Setup** | `actual_setup_minutes` of the step | setup rate per hour |
| **Energy** | kWh used: cumulative meter at the end of the step minus at its start | price per kWh |

¹ `actual_machine_minutes` (machine time from the machine's RUNNING state), or
`actual_run_minutes` (the time the operator confirmed) when no machine time was
recorded.

The reading "at" a moment is the last one at or before it. A meter that went
down (reset, replaced) cannot be measured and counts as zero. Cancelled batches
and steps that are not done are ignored.

## Configure

**Admin → Machine costs** (administrators only):

1. the three hourly rates of each workstation (0 = not charged);
2. the name of the telemetry tag that carries the cumulative kWh meter
   (default `energy_kwh`) and the price per kWh;
3. whether to book the costs automatically when an order is completed.

The kWh meter has to reach OpenMES as a `telemetry` tag of the machine
connection (MQTT, Modbus or OPC UA), named as above.

## Recalculation

Costs are *replaced*, never added: completing an order again, or recalculating,
leaves one additional cost per line. After a change of rates use the
**Recalculate completed orders** button, or

```bash
php artisan machine-costs:recalculate [--since=2026-12-01] [--order=ORDER-NO]
```

An additional cost booked by this module is overwritten by the next calculation;
costs entered by hand are never touched.

## Requirements and install

OpenMES core `>= 0.29.0`. The module directory must be called `MachineCosts`:

```bash
git clone https://github.com/feaerfiundin/openmes-machine-costs.git modules/MachineCosts
docker compose build backend      # the image copies modules/ and compiles its pages
```

Then enable **Machine costs** under Admin → Modules (this runs the module's
migrations).

## Tests

```bash
./run-tests.sh /path/to/OpenMes      # inside the OpenMES image; needs composer install in backend/
```

## License

AGPL-3.0-only, like the OpenMES core. See `LICENSE`.

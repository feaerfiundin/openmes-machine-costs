import { Head, router, useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import AppLayout from '@core/layouts/AppLayout';
import { __ } from '@core/lib/i18n';

const INPUT = 'w-full rounded-om-sm border border-om-line bg-om-surface px-2 py-1.5 text-right font-mono text-[13px]';

/**
 * Machine costs: hourly rates per workstation, the price of energy and the
 * recalculation of completed orders. The costs themselves appear in the
 * Production Cost report as additional costs.
 */
export default function MachineCostsIndex({ workstations, autoApply, energyTag, energyPrice, currency }) {
    const { data, setData, put, processing, errors } = useForm({
        auto_apply: Boolean(autoApply),
        energy_tag: energyTag,
        energy_price: energyPrice,
        rates: workstations.map((w) => ({
            workstation_id: w.workstation_id,
            running_rate: w.running_rate,
            setup_rate: w.setup_rate,
            maintenance_rate: w.maintenance_rate,
        })),
    });

    const setRate = (index, key, value) =>
        setData('rates', data.rates.map((r, i) => (i === index ? { ...r, [key]: value } : r)));

    const submit = (e) => {
        e.preventDefault();
        put('/admin/machine-costs', { preserveScroll: true });
    };

    const recalculate = () => {
        const since = window.prompt(__('Recalculate completed orders from which date? (YYYY-MM-DD, empty = all)'), '');
        if (since === null) return;
        router.post('/admin/machine-costs/recalculate', since ? { since } : {}, { preserveScroll: true });
    };

    const field = 'mt-1 block text-[13px] text-om-ink';

    return (
        <AppLayout>
            <Head title={__('Machine costs')} />
            <div className="mx-auto max-w-5xl px-4 py-6">
                <h1 className="text-xl font-semibold text-om-ink">{__('Machine costs')}</h1>
                <p className="mt-1 text-[13px] text-om-muted">
                    {__('Rates are in :currency. The cost of each completed work order appears in the Production Cost report as additional costs.', { currency })}
                </p>

                <form onSubmit={submit} className="mt-5 space-y-5">
                    <section className="rounded-lg border border-om-line bg-om-surface p-5">
                        <h2 className="font-medium text-om-ink">{__('Hourly rates per workstation')}</h2>
                        <p className="mt-1 text-[13px] text-om-muted">
                            {__('Running and maintenance are charged on the machine hours of the order, setup on its setup time. Leave 0 for a cost you do not charge.')}
                        </p>
                        <div className="mt-3 overflow-x-auto">
                            <table className="w-full text-[13px]">
                                <thead>
                                    <tr className="text-left text-om-muted">
                                        <th className="py-2 pr-3">{__('Workstation')}</th>
                                        <th className="w-32 py-2 pr-3 text-right">{__('Rate: running')}</th>
                                        <th className="w-32 py-2 pr-3 text-right">{__('Rate: setup')}</th>
                                        <th className="w-32 py-2 text-right">{__('Rate: maintenance')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {workstations.map((w, i) => (
                                        <tr key={w.workstation_id} className="border-t border-om-line">
                                            <td className="py-2 pr-3">
                                                <span className="font-mono text-om-ink">{w.code}</span>
                                                <span className="ml-2 text-om-muted">{w.name}{w.line ? ` · ${w.line}` : ''}</span>
                                            </td>
                                            {['running_rate', 'setup_rate', 'maintenance_rate'].map((key) => (
                                                <td key={key} className="py-2 pr-3">
                                                    <input type="number" min="0" step="0.01" className={INPUT}
                                                        value={data.rates[i][key]} aria-label={`${w.code} ${key}`}
                                                        onChange={(e) => setRate(i, key, e.target.value)} />
                                                    {errors[`rates.${i}.${key}`] && <span className="text-[12px] text-red-600">{errors[`rates.${i}.${key}`]}</span>}
                                                </td>
                                            ))}
                                        </tr>
                                    ))}
                                    {workstations.length === 0 && (
                                        <tr><td colSpan="4" className="py-4 text-om-muted">{__('No workstations yet.')}</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section className="rounded-lg border border-om-line bg-om-surface p-5">
                        <h2 className="font-medium text-om-ink">{__('Energy of the machines')}</h2>
                        <p className="mt-1 text-[13px] text-om-muted">
                            {__('The consumption of a step is the difference between the readings of a cumulative kWh meter at its end and at its start. The meter must reach OpenMES as a telemetry tag of the machine connection.')}
                        </p>
                        <div className="mt-3 grid gap-4 sm:grid-cols-2">
                            <label className={field}>
                                {__('Telemetry tag of the kWh meter')}
                                <input type="text" className={`${INPUT} text-left`} value={data.energy_tag}
                                    onChange={(e) => setData('energy_tag', e.target.value)} />
                                {errors.energy_tag && <span className="text-[12px] text-red-600">{errors.energy_tag}</span>}
                            </label>
                            <label className={field}>
                                {__('Price per kWh')} ({currency})
                                <input type="number" min="0" step="0.0001" className={INPUT} value={data.energy_price}
                                    onChange={(e) => setData('energy_price', e.target.value)} />
                                {errors.energy_price && <span className="text-[12px] text-red-600">{errors.energy_price}</span>}
                            </label>
                        </div>
                    </section>

                    <section className="rounded-lg border border-om-line bg-om-surface p-5">
                        <label className="flex items-start gap-3">
                            <input type="checkbox" className="mt-1" checked={data.auto_apply}
                                onChange={(e) => setData('auto_apply', e.target.checked)} />
                            <span>
                                <span className="block font-medium text-om-ink">{__('Book the costs when a work order is completed')}</span>
                                <span className="mt-1 block text-[13px] text-om-muted">
                                    {__('The costs are replaced, not added, every time an order is completed again. Editing one of these additional costs by hand is overwritten by the next calculation.')}
                                </span>
                            </span>
                        </label>
                    </section>

                    <div className="flex items-center justify-between">
                        <Button type="button" variant="secondary" onClick={recalculate}>{__('Recalculate completed orders')}</Button>
                        <Button type="submit" disabled={processing}>{__('Save')}</Button>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}

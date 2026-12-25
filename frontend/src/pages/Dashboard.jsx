import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { dashboardApi } from '../api/resource';
import { humanize, money, when } from '../lib/format';
import { STATUSES, label } from '../lib/leads';
import { formatMoney } from '../lib/money';

const Figure = ({ title, value, hint }) => (
    <div>
        <div className="text-xs text-gray-500">{title}</div>
        <div className="mt-0.5 text-xl font-semibold tabular-nums tracking-tight text-gray-900">{value}</div>
        {hint && <div className="mt-0.5 text-xs text-gray-500">{hint}</div>}
    </div>
);

const Section = ({ title, to, linkLabel, className = '', children }) => (
    <section className={`card p-5 ${className}`}>
        <div className="mb-4 flex items-baseline justify-between gap-3">
            <h2 className="text-base font-semibold text-gray-900">{title}</h2>
            {to && <Link to={to} className="link text-sm">{linkLabel}</Link>}
        </div>
        {children}
    </section>
);

// Plain CSS bars: created vs won leads per month.
function MonthlyBars({ months }) {
    const max = Math.max(1, ...months.map((m) => m.created));
    return (
        <div className="flex h-40 items-end gap-3">
            {months.map((m) => (
                <div key={m.month} className="flex flex-1 flex-col items-center gap-1" title={`${m.created} created, ${m.won} won`}>
                    <div className="flex h-32 w-full items-end gap-1">
                        <div className="w-1/2 rounded-t-sm bg-indigo-500" style={{ height: `${(m.created / max) * 100}%` }} />
                        <div className="w-1/2 rounded-t-sm bg-green-600" style={{ height: `${(m.won / max) * 100}%` }} />
                    </div>
                    <span className="text-xs text-gray-500">{m.label}</span>
                </div>
            ))}
        </div>
    );
}

export default function Dashboard() {
    const { data, isLoading, isError } = useQuery({ queryKey: ['dashboard'], queryFn: dashboardApi.get });
    if (isLoading) return <p>Loading…</p>;
    if (isError) return <p className="text-sm text-red-600">Could not load the dashboard.</p>;
    const { leads, receivables, contacts, companies, campaigns, recent_activity: activity } = data;

    const currency = receivables?.currency ?? 'INR';
    const pipelineMax = leads ? Math.max(1, ...STATUSES.map((x) => leads.by_status[x.value] ?? 0)) : 1;

    return (
        <div className="space-y-5">
            <h1 className="text-2xl font-semibold">Dashboard</h1>

            <div className="grid gap-5 xl:grid-cols-3">
                <div className="space-y-5 xl:col-span-2">
                    {receivables && (
                        <Section title="Money">
                            <div className="flex flex-wrap items-start gap-x-12 gap-y-4">
                                <div>
                                    <div className="text-xs text-gray-500">Outstanding</div>
                                    <div className="text-4xl font-semibold tabular-nums tracking-tight text-gray-900">{formatMoney(receivables.outstanding_minor, currency)}</div>
                                    <div className="mt-1 text-xs text-gray-500">{receivables.draft_count} draft invoices</div>
                                </div>
                                <Figure title="Overdue" value={formatMoney(receivables.overdue_minor, currency)} hint={`${receivables.overdue_count} invoices`} />
                                <Figure title="Collected this month" value={formatMoney(receivables.collected_this_month_minor, currency)} />
                            </div>
                        </Section>
                    )}

                    {leads && (
                        <Section title="Leads" to="/leads" linkLabel="Open leads">
                            <div className="mb-6 flex flex-wrap gap-x-12 gap-y-4">
                                <Figure title="Total" value={leads.total} hint={`${leads.new_this_month} new this month`} />
                                <Figure title="Conversion rate" value={`${leads.conversion_rate}%`} hint={`${leads.won} won`} />
                                <Figure title="Open pipeline" value={money(leads.open_pipeline_value)} hint="New, contacted, qualified" />
                                <Figure title="Won value" value={money(leads.won_value)} />
                            </div>
                            <div className="mb-3 flex items-center gap-4 text-xs text-gray-600">
                                <span className="font-medium text-gray-900">Per month</span>
                                <span className="inline-flex items-center gap-1.5"><span className="h-2 w-2 rounded-sm bg-indigo-500" />Created</span>
                                <span className="inline-flex items-center gap-1.5"><span className="h-2 w-2 rounded-sm bg-green-600" />Won</span>
                            </div>
                            <MonthlyBars months={leads.per_month} />
                        </Section>
                    )}
                </div>

                <div className="space-y-5">
                    {leads && (
                        <Section title="Pipeline by status">
                            <ul className="space-y-3 text-sm">
                                {STATUSES.map((s) => {
                                    const n = leads.by_status[s.value] ?? 0;
                                    return (
                                        <li key={s.value}>
                                            <div className="flex justify-between"><span className="text-gray-700">{label(STATUSES, s.value)}</span><span className="font-medium tabular-nums">{n}</span></div>
                                            <div className="mt-1 h-1.5 rounded-full bg-gray-100"><div className="h-full rounded-full bg-indigo-500" style={{ width: `${(n / pipelineMax) * 100}%` }} /></div>
                                        </li>
                                    );
                                })}
                            </ul>
                        </Section>
                    )}
                    {(contacts || companies || campaigns) && (
                        <Section title="Audience and email">
                            <div className="grid grid-cols-2 gap-x-6 gap-y-5">
                                {contacts && <Figure title="Contacts" value={contacts.total} hint={`${contacts.unsubscribed} unsubscribed`} />}
                                {companies && <Figure title="Companies" value={companies.total} />}
                                {campaigns && <Figure title="Emails sent (30 days)" value={campaigns.emails_sent_30d} hint={`${campaigns.open_rate_30d}% opened`} />}
                                {campaigns && <Figure title="Campaigns" value={campaigns.total} />}
                            </div>
                        </Section>
                    )}
                </div>
            </div>

            {activity && (
                <Section title="Recent activity" to="/activity-logs" linkLabel="View all">
                    {activity.length === 0 && <p className="text-sm text-gray-500">Nothing yet.</p>}
                    <ul className="divide-y divide-gray-200 text-sm">
                        {activity.map((a) => (
                            <li key={a.id} className="flex justify-between gap-4 py-2.5">
                                <span className="text-gray-700"><span className="font-medium text-gray-900">{a.user?.name ?? 'System'}</span> {a.description || humanize(a.action)}</span>
                                <span className="shrink-0 text-xs text-gray-500">{when(a.created_at)}</span>
                            </li>
                        ))}
                    </ul>
                </Section>
            )}
        </div>
    );
}

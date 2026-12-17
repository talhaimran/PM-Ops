import ApprovalCard from '@/Components/ApprovalCard';
import BarsOrPie from '@/Components/Dashboard/Breakdown';
import ChartTable from '@/Components/Charts/ChartTable';
import LineChart from '@/Components/Charts/LineChart';
import { chartFor, Data } from '@/Components/Charts/ReportChart';
import { ChartSeries, summaryOf } from '@/Components/Charts/shared';
import KpiTile from '@/Components/Dashboard/KpiTile';
import EmptyState from '@/Components/EmptyState';
import StatusLozenge from '@/Components/StatusLozenge';
import { issueUrl } from '@/issueUrl';
import { groupings, sections } from '@/myIssuesGroups';
import { unitLabel } from '@/rollup';
import { ApprovalRequest, EstimateUnit, StatusCategory } from '@/types';
import { selectClass } from '@/Components/IssueFormModal';
import { Link, router } from '@inertiajs/react';
import { ReactNode, useState } from 'react';

/** What the server sends per widget (DashboardService::widgets): `data` is null when `unavailable` says why. */
export interface WidgetData {
    id: number;
    type: string;
    x: number;
    y: number;
    w: number;
    h: number;
    settings: Record<string, unknown> | null;
    project?: string;
    data: any;
    history_limited: boolean;
    unavailable?: string;
}

interface Card {
    key: string;
    title: string;
    status: string;
    category: StatusCategory;
    status_color: string | null;
}

export const titles: Record<string, string> = {
    saved_filter: 'Saved filter',
    assigned_to_me: 'Assigned to me',
    watching: 'Watching',
    my_mentions: 'My mentions',
    sprint_progress: 'Sprint progress',
    burndown: 'Burndown',
    velocity: 'Velocity',
    cumulative_flow: 'Cumulative flow',
    cycle_time: 'Cycle time',
    breakdown: 'Breakdown',
    created_vs_resolved: 'Created vs resolved',
    version_progress: 'Version progress',
    pending_approvals: 'Pending approvals',
    recent_activity: 'Recent activity',
};

/** The widget's one-line scope under its title: a project, the saved filter's name, the version. */
export function subtitle(w: WidgetData): string | null {
    if (w.unavailable) return null;
    const d = w.data;
    const parts = [w.type === 'saved_filter' ? d?.name : null, w.type === 'version_progress' ? d?.version : null, w.type === 'sprint_progress' ? d?.sprint?.name : null, w.project];

    return parts.filter(Boolean).join(' · ') || null;
}

const humanize = (k: string) => k.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
const pct = (done: number, total: number) => (total > 0 ? Math.round((done / total) * 100) : 0);

function IssueRows({ issues, empty }: { issues: Card[]; empty: string }) {
    if (issues.length === 0) return <EmptyState compact title={empty} />;

    return (
        <ul className="grid">
            {issues.map((i) => (
                <li key={i.key} className="flex items-center gap-2 border-b border-line py-2 text-sm last:border-0">
                    <Link href={issueUrl(i.key)} className="shrink-0 text-primary hover:underline">
                        {i.key}
                    </Link>
                    <span className="min-w-0 flex-1 truncate text-text">{i.title}</span>
                    <StatusLozenge status={i.status} category={i.category} color={i.status_color} className="shrink-0" />
                </li>
            ))}
        </ul>
    );
}

function Bar({ label, done, total }: { label: string; done: number; total: number }) {
    return (
        <div className="h-2 overflow-hidden rounded-pill bg-card-2" role="progressbar" aria-label={label} aria-valuenow={pct(done, total)} aria-valuemin={0} aria-valuemax={100}>
            <div className="h-full bg-c-good" style={{ width: `${pct(done, total)}%` }} />
        </div>
    );
}

/** A chart with its "Table" alternative (10-R14): the same numbers, one toggle. */
function ChartOrTable({ chart, rows, columns }: { chart: ReactNode; rows: Record<string, string | number | boolean | null>[]; columns: [string, string][] }) {
    const [table, setTable] = useState(false);
    if (rows.length === 0) return <EmptyState compact title="No issues in this range." />;

    return (
        <div>
            <div className="mb-2 flex justify-end">
                <button type="button" aria-pressed={table} onClick={() => setTable(!table)} className="rounded-ctl border border-line-2 px-2 py-0.5 text-xs text-text hover:bg-card-2">
                    {table ? 'Chart' : 'Table'}
                </button>
            </div>
            {table ? <ChartTable rows={rows} columns={columns} /> : chart}
        </div>
    );
}

export default function WidgetBody({ widget: w }: { widget: WidgetData }) {
    if (w.unavailable) return <EmptyState compact title={w.unavailable} />;
    const d = w.data;
    const note = w.history_limited ? <p className="mt-2 text-sm text-muted">Older history is hidden on the Free plan.</p> : null;

    switch (w.type) {
        case 'saved_filter':
            return (
                <div className="grid gap-3">
                    <KpiTile label={d.name} value={`${d.total} ${d.total === 1 ? 'issue' : 'issues'}`} />
                    {d.issues && <IssueRows issues={d.issues} empty="No issues match this widget's filter." />}
                </div>
            );
        case 'assigned_to_me':
            return (
                <div className="grid gap-3">
                    <KpiTile label="Open issues" value={`${d.open} ${d.open === 1 ? 'issue' : 'issues'}`} />
                    <select
                        aria-label="Group by"
                        className={`${selectClass} !h-control-h-sm w-auto`}
                        value={d.group}
                        // Remembered on the profile, as on the old page.
                        onChange={(e) => router.patch(route('profile.update'), { my_issues_group: e.target.value }, { preserveState: true, preserveScroll: true, only: ['widgets', 'flash', 'errors'] })}
                    >
                        {groupings.map((g) => (
                            <option key={g.value} value={g.value}>
                                Group by {g.label.toLowerCase()}
                            </option>
                        ))}
                    </select>
                    {d.issues.length === 0 ? (
                        <EmptyState compact title="You're all caught up." />
                    ) : (
                        sections<Card & { priority: string; sprint?: string | null; focus?: string }>(d.issues, d.group).map((s) => (
                            <div key={s.name}>
                                <h3 className="mb-1 text-sm font-semibold text-text">
                                    {s.name} <span className="font-normal text-muted">{s.issues.length}</span>
                                </h3>
                                <IssueRows issues={s.issues} empty="" />
                            </div>
                        ))
                    )}
                </div>
            );
        case 'watching':
            return <IssueRows issues={d} empty="You're not watching any open issues." />;
        case 'my_mentions':
            return d.length === 0 ? (
                <EmptyState compact title="Nobody has mentioned you." />
            ) : (
                <ul className="grid">
                    {d.map((m: { issue: Card; comment_id: number | null; by: string | null }, i: number) => (
                        <li key={i} className="flex items-center gap-2 border-b border-line py-2 text-sm last:border-0">
                            <Link href={issueUrl(m.issue.key)} className="shrink-0 text-primary hover:underline">
                                {m.issue.key}
                            </Link>
                            <span className="min-w-0 flex-1 truncate text-text">{m.issue.title}</span>
                            <span className="shrink-0 text-muted">{m.by ? `by ${m.by}` : ''}</span>
                        </li>
                    ))}
                </ul>
            );
        case 'sprint_progress': {
            if (!d.sprint) return <EmptyState compact title="No active sprint." />;
            const unit: EstimateUnit = d.unit;
            return (
                <div className="grid gap-3">
                    <KpiTile label={d.sprint.name} value={`${pct(d.estimate_done, d.estimate_total)}%`} note={`${d.estimate_done} of ${unitLabel(d.estimate_total, unit)} · ${d.issues_done}/${d.issues} issues`} />
                    <Bar label={`${d.sprint.name} estimate done`} done={d.estimate_done} total={d.estimate_total} />
                    {d.sprint.end_date && <p className="text-sm text-muted">Ends {d.sprint.end_date}</p>}
                </div>
            );
        }
        case 'burndown':
        case 'velocity':
        case 'cumulative_flow':
        case 'cycle_time': {
            const data = d as Data;
            const unit = data.measure === 'count' ? 'issues' : data.unit;
            return (
                <div>
                    <ChartOrTable
                        chart={chartFor(data, (series) => summaryOf(titles[w.type], unit, series))}
                        rows={data.rows}
                        columns={data.rows[0] ? Object.keys(data.rows[0]).map((k) => [k, humanize(k)]) : []}
                    />
                    {note}
                </div>
            );
        }
        case 'breakdown':
            return <BarsOrPie by={d.by} chart={d.chart} rows={d.rows} />;
        case 'created_vs_resolved': {
            const series: ChartSeries[] = [
                { name: 'Created', color: 'var(--c-cobalt)', points: d.rows.map((r: { date: string; created: number }) => ({ x: r.date, y: r.created })) },
                { name: 'Resolved', color: 'var(--c-good)', dashed: true, points: d.rows.map((r: { date: string; resolved: number }) => ({ x: r.date, y: r.resolved })) },
            ];
            return (
                <div>
                    <ChartOrTable chart={<LineChart series={series} unit="issues" summary={summaryOf(`Created vs resolved, last ${d.days} days`, 'issues', series)} />} rows={d.rows} columns={[['date', 'Date'], ['created', 'Created'], ['resolved', 'Resolved']]} />
                    {note}
                </div>
            );
        }
        case 'version_progress':
            return (
                <div className="grid gap-3">
                    <KpiTile
                        label={`${d.version} (${humanize(d.status)})`}
                        value={`${pct(d.estimate.done, d.estimate.total)}%`}
                        note={`${d.estimate.done} of ${unitLabel(d.estimate.total, d.estimate.unit)} done · ${d.open} open${d.release_date ? ` · release ${d.release_date}` : ''}`}
                    />
                    <Bar label={`${d.version} estimate done`} done={d.estimate.done} total={d.estimate.total} />
                    {d.warnings.map((x: { code: string; message: string }) => (
                        <p key={x.code} className="text-sm text-muted">
                            {x.message}
                        </p>
                    ))}
                </div>
            );
        case 'pending_approvals':
            return d.requests.length === 0 ? (
                <EmptyState compact title="No requests waiting for you." hint="When an agent asks to move an issue to Done, it shows up here." />
            ) : (
                <div className="grid gap-3">
                    {d.requests.map((a: ApprovalRequest) => (
                        <ApprovalCard key={a.id} approval={a} canDecide linkIssue />
                    ))}
                    {d.more > 0 && <p className="text-sm text-muted">{d.more} more waiting</p>}
                </div>
            );
        case 'recent_activity':
            return d.length === 0 ? (
                <EmptyState compact title="No recent activity." />
            ) : (
                <div>
                    <ul className="grid">
                        {d.map((a: { id: number; issue: string; action: string; created_at: string; user: { name: string } | null; agent: { name: string } | null }) => (
                            <li key={a.id} className="flex items-center gap-2 border-b border-line py-2 text-sm last:border-0">
                                <Link href={issueUrl(a.issue)} className="shrink-0 text-primary hover:underline">
                                    {a.issue}
                                </Link>
                                <span className="min-w-0 flex-1 truncate text-text">{humanize(a.action)}</span>
                                <span className="shrink-0 text-muted">{a.agent?.name ?? a.user?.name ?? ''}</span>
                            </li>
                        ))}
                    </ul>
                    {note}
                </div>
            );
        default:
            return <EmptyState compact title="This widget type isn't available here." />;
    }
}

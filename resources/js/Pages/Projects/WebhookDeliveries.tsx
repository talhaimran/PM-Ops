import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import Pagination, { Paginated } from '@/Components/Pagination';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Project } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { ChevronDown, ChevronRight, ScrollText } from 'lucide-react';
import { Fragment, useState } from 'react';

interface Delivery {
    id: string;
    event: string;
    status: 'pending' | 'delivered' | 'failed' | 'cancelled';
    code: number | null;
    duration_ms: number | null;
    attempts: number;
    error: string | null;
    payload: unknown;
    created_at: string;
}

// Delivered is good, failed is bad, waiting and cancelled are muted; the word is always there too.
const pill: Record<Delivery['status'], string> = { delivered: 'tint-good', failed: 'tint-bad', pending: 'bg-card-2 text-muted', cancelled: 'bg-card-2 text-muted' };

/** Spec 7.14 (7-R20): one webhook's delivery log, newest first, 25 to a page. Expand a row for its payload; Resend sends it again as a new row. */
export default function WebhookDeliveries({ project, webhook, paused, deliveries }: { project: Project; webhook: { id: number; shown_url: string; active: boolean }; paused: boolean; deliveries: Paginated<Delivery> }) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [open, setOpen] = useState<string | null>(null);
    const canResend = webhook.active && !paused;

    return (
        <AuthenticatedLayout
            project={project}
            header={
                <ProjectHeader
                    project={project}
                    title="Delivery log"
                    crumbs={[
                        { label: 'Project settings', href: route('projects.settings', project.key) },
                        { label: 'Webhooks', href: route('projects.webhooks.index', project.key) },
                    ]}
                />
            }
        >
            <Head title={`${project.key} webhook deliveries`} />

            <div className="max-w-5xl space-y-4 px-4 pb-10 md:px-8">
                <p className="break-all text-md text-muted">Sends to {webhook.shown_url}, kept for 30 days.</p>
                {!canResend && deliveries.data.length > 0 && <p className="text-sm text-muted">{paused ? 'Paused by plan.' : 'Turned off.'} Turn the webhook on to resend.</p>}
                <InputError message={errors.webhook} />

                {deliveries.data.length === 0 ? (
                    <EmptyState icon={ScrollText} title="Nothing sent yet." hint="Send a test event from the webhooks page, or make a change that matches its events." />
                ) : (
                    <div className="overflow-x-auto rounded-card bg-card shadow">
                        <table className="min-w-full text-left text-md">
                            <thead className="border-b border-line text-xs text-muted">
                                <tr>
                                    {['Event', 'Status', 'Code', 'Time taken', 'Attempts', 'Created', ''].map((h, i) => (
                                        <th key={i} scope="col" className="whitespace-nowrap px-3 py-2 font-normal">
                                            {h || <span className="sr-only">Actions</span>}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-line">
                                {deliveries.data.map((d) => (
                                    <Fragment key={d.id}>
                                        <tr className="align-top">
                                            <td className="px-3 py-2">
                                                <button type="button" aria-expanded={open === d.id} onClick={() => setOpen(open === d.id ? null : d.id)} className="flex items-center gap-1 text-text hover:underline">
                                                    {open === d.id ? <ChevronDown className="h-4 w-4" aria-hidden="true" /> : <ChevronRight className="h-4 w-4" aria-hidden="true" />}
                                                    {d.event}
                                                    <span className="sr-only"> payload</span>
                                                </button>
                                            </td>
                                            <td className="px-3 py-2">
                                                <span className={`inline-flex rounded-pill px-2.5 text-xs ${pill[d.status]}`}>{d.status}</span>
                                                {d.error && <span className="mt-1 block text-sm text-muted">{d.error}</span>}
                                            </td>
                                            <td className="px-3 py-2 text-muted">{d.code ?? '–'}</td>
                                            <td className="whitespace-nowrap px-3 py-2 text-muted">{d.duration_ms === null ? '–' : `${d.duration_ms} ms`}</td>
                                            <td className="px-3 py-2 text-muted">{d.attempts}</td>
                                            <td className="whitespace-nowrap px-3 py-2 text-muted">
                                                <time dateTime={d.created_at}>{new Date(d.created_at).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })}</time>
                                            </td>
                                            <td className="px-3 py-2 text-end">
                                                <SecondaryButton disabled={!canResend} onClick={() => router.post(route('projects.webhooks.resend', [project.key, webhook.id, d.id]), {}, { preserveScroll: true })}>
                                                    Resend<span className="sr-only"> {d.event}</span>
                                                </SecondaryButton>
                                            </td>
                                        </tr>
                                        {open === d.id && (
                                            <tr>
                                                <td colSpan={7} className="bg-card-2 px-3 py-2">
                                                    <pre className="max-h-96 overflow-auto whitespace-pre-wrap break-words font-mono text-sm text-text">{JSON.stringify(d.payload, null, 2)}</pre>
                                                </td>
                                            </tr>
                                        )}
                                    </Fragment>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {deliveries.data.length > 0 && <Pagination page={deliveries} />}
            </div>
        </AuthenticatedLayout>
    );
}

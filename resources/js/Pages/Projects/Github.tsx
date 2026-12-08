import DangerButton from '@/Components/DangerButton';
import EmptyState from '@/Components/EmptyState';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import { ProjectHeader } from '@/Components/ProjectNav';
import SecondaryButton from '@/Components/SecondaryButton';
import SecretOnce from '@/Components/SecretOnce';
import TextInput from '@/Components/TextInput';
import { useWarningConfirm } from '@/Components/WarningConfirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Project } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { GitBranch } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';

interface Connection {
    id: number;
    repo: string;
    last_event_at: string | null;
}

const when = (iso: string) => new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

/**
 * Spec 7.14 (7-R15, 7-R20): a project's GitHub repos. Project Admins only. The payload URL and webhook secret are shown once, in a
 * dialog; the token is never shown (not even a masked copy), so "Update token" always starts empty.
 */
export default function Github({ project, connections, paused }: { project: Project; connections: Connection[]; paused: boolean }) {
    const { flash, billing, workspace } = usePage().props as unknown as {
        flash?: { githubSecret?: { value: string; url: string; repo: string } | null };
        billing?: { link: string | null } | null;
        workspace?: { role: string | null } | null;
    };
    const [secret, setSecret] = useState(flash?.githubSecret ?? null);
    const [ask, confirmDialog] = useWarningConfirm();

    useEffect(() => {
        if (flash?.githubSecret) setSecret(flash.githubSecret);
    }, [flash?.githubSecret]);

    return (
        <AuthenticatedLayout project={project} header={<ProjectHeader project={project} title="GitHub" crumbs={[{ label: 'Project settings', href: route('projects.settings', project.key) }]} />}>
            <Head title={`${project.key} GitHub`} />

            <div className="max-w-4xl space-y-6 px-4 pb-10 md:px-8">
                <p className="text-md text-muted">
                    Connect a repository and any branch, commit or pull request that names a {project.key} key (like {project.key}-12) shows on that issue.
                </p>

                {paused && (
                    <p role="status" className="rounded-card tint-warn p-4 text-sm">
                        GitHub isn’t included in your plan. Connected repositories and their links stay visible but nothing new arrives.{' '}
                        {workspace?.role === 'owner' && billing?.link && (
                            <a href={billing.link} target="_blank" rel="noopener noreferrer" className="underline">
                                Billing
                            </a>
                        )}
                    </p>
                )}

                {!paused && (
                    <section className="rounded-card bg-card p-5 shadow sm:p-6" aria-label="Connect a repository">
                        <ConnectForm project={project} />
                    </section>
                )}

                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <h2 className="text-lg text-text">Repositories</h2>
                    {connections.length === 0 ? (
                        <div className="mt-4">
                            <EmptyState icon={GitBranch} title="No repository connected yet." />
                        </div>
                    ) : (
                        <ul className="mt-3 divide-y divide-line">
                            {connections.map((c) => (
                                <li key={c.id} className="space-y-2 py-3">
                                    <p className="break-all text-md text-text">{c.repo}</p>
                                    <p className="text-sm text-muted">{c.last_event_at ? `Last event ${when(c.last_event_at)}` : 'No events received yet'}</p>
                                    <div className="flex flex-wrap items-start gap-2">
                                        {!paused && <TokenForm project={project} connection={c} />}
                                        <DangerButton
                                            onClick={() =>
                                                ask({
                                                    title: `Disconnect ${c.repo}?`,
                                                    warnings: [{ text: 'New branches, commits and pull requests stop linking.', reason: 'Links already made stay on the issues. Remove the webhook in GitHub too.' }],
                                                    confirmLabel: 'Disconnect',
                                                    run: () => router.delete(route('projects.github.destroy', [project.key, c.id]), { preserveScroll: true }),
                                                })
                                            }
                                        >
                                            Disconnect<span className="sr-only"> {c.repo}</span>
                                        </DangerButton>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>

            {confirmDialog}
            {secret && (
                <SecretOnce
                    title="Webhook secret"
                    value={secret.value}
                    onClose={() => {
                        setSecret(null);
                        // Drop it from this history entry too, so Back doesn't show it again (PR 3 scan F1).
                        router.replace({ props: (props) => ({ ...props, flash: { ...(props.flash as object), githubSecret: null } }), preserveScroll: true, preserveState: true });
                    }}
                    help={
                        <>
                            In {secret.repo} on GitHub, open Settings, Webhooks, Add webhook. Payload URL:{' '}
                            <code className="break-all rounded-ctl bg-card-2 px-1">{secret.url}</code>. Content type <code className="rounded-ctl bg-card-2 px-1">application/json</code>, paste this secret, and choose these events: Pushes, Pull requests, Branch or tag
                            creation, Branch or tag deletion, Check suites, Check runs, Statuses.
                        </>
                    }
                />
            )}
        </AuthenticatedLayout>
    );
}

function ConnectForm({ project }: { project: Project }) {
    const form = useForm({ repo: '', token: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('projects.github.store', project.key), { preserveScroll: true, preserveState: true, onSuccess: () => form.reset() });
    };

    return (
        <form onSubmit={submit} className="space-y-4">
            <h2 className="text-lg text-text">Connect a repository</h2>
            <div>
                <InputLabel htmlFor="github-repo" value="Repository (owner/name)" />
                <TextInput id="github-repo" className="mt-1 block w-full" value={form.data.repo} onChange={(e) => form.setData('repo', e.target.value)} placeholder="acme/website" autoComplete="off" />
                <InputError className="mt-1" message={form.errors.repo} />
            </div>
            <div>
                <InputLabel htmlFor="github-token" value="Access token" />
                <TextInput id="github-token" type="password" className="mt-1 block w-full" value={form.data.token} onChange={(e) => form.setData('token', e.target.value)} autoComplete="off" />
                <p className="mt-1 text-sm text-muted">A fine-grained token with read-only Metadata on that repository. It only checks the repository exists; it is stored encrypted and never shown again.</p>
                <InputError className="mt-1" message={form.errors.token} />
            </div>
            <PrimaryButton disabled={form.processing}>Connect</PrimaryButton>
        </form>
    );
}

function TokenForm({ project, connection }: { project: Project; connection: Connection }) {
    const form = useForm({ token: '' });
    const [open, setOpen] = useState(false);

    if (!open)
        return (
            <SecondaryButton onClick={() => setOpen(true)}>
                Update token<span className="sr-only"> for {connection.repo}</span>
            </SecondaryButton>
        );

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.patch(route('projects.github.update', [project.key, connection.id]), { preserveScroll: true, preserveState: true, onSuccess: () => (form.reset(), setOpen(false)) });
            }}
            className="space-y-2"
        >
            <InputLabel htmlFor={`token-${connection.id}`} value={`New token for ${connection.repo}`} />
            <TextInput id={`token-${connection.id}`} type="password" className="block w-full" value={form.data.token} onChange={(e) => form.setData('token', e.target.value)} autoComplete="off" isFocused />
            <InputError message={form.errors.token} />
            <div className="flex gap-2">
                <PrimaryButton disabled={form.processing}>Save token</PrimaryButton>
                <SecondaryButton onClick={() => setOpen(false)}>Cancel</SecondaryButton>
            </div>
        </form>
    );
}

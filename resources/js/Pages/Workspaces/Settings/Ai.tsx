import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import WorkspaceSettingsHeader from '@/Components/WorkspaceSettingsHeader';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';

/** Spec 8 (A5): the workspace's AI connection and the Mode C switch. The key is only ever sent to the server, never back. */
interface Connection {
    source: 'env' | 'workspace';
    provider: string;
    model: string;
    endpoint: string | null;
    has_key: boolean;
    cap: number | null;
    used: number;
}

interface RunRow {
    id: number;
    who: string;
    agent: string;
    issue_key: string;
    role: string;
    status: string;
    tokens: number;
    created_at: string;
}
interface Limits {
    max_steps: number;
    token_budget: number;
    timeout_seconds: number;
}

export default function Ai({
    connection,
    providers,
    env_warning,
    mode_c,
    limits,
    by_agent,
    search_tokens,
    recent,
}: {
    connection: Connection | null;
    providers: { value: string; label: string }[];
    env_warning: string | null;
    mode_c: boolean;
    limits: Limits;
    by_agent: { agent: string; tokens: number }[];
    search_tokens: number;
    recent: RunRow[];
}) {
    const fromServer = connection?.source === 'env';
    const form = useForm({
        provider: connection?.provider ?? providers[0].value,
        model: connection?.model ?? '',
        endpoint: connection?.endpoint ?? '',
        api_key: '',
    });
    const cap = useForm({ monthly_token_cap: connection?.cap?.toString() ?? '' });
    const modeC = useForm({ mode_c_enabled: mode_c });
    const runLimits = useForm({ max_steps: String(limits.max_steps), token_budget: String(limits.token_budget), timeout_seconds: String(limits.timeout_seconds) });
    const remove = useForm({});
    const [removing, setRemoving] = useState(false);
    const compatible = form.data.provider === 'openai_compatible';
    const moved = connection && !fromServer && (form.data.provider !== connection.provider || form.data.endpoint !== (connection.endpoint ?? ''));
    const label = providers.find((p) => p.value === connection?.provider)?.label ?? connection?.provider;

    return (
        <AuthenticatedLayout header={<WorkspaceSettingsHeader />}>
            <Head title="AI" />

            <div className="max-w-3xl space-y-6 px-4 pb-10 md:px-8">
                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <h2 className="text-lg text-text">AI provider</h2>
                    <p className="mt-1 text-sm text-muted">
                        One connection serves Mode C, plain-English search and AI release notes. Without it those stay hidden; agents using the API or MCP still work.
                    </p>

                    {env_warning && (
                        <p role="status" className="mt-4 rounded-card tint-warn p-3 text-sm">
                            {env_warning}
                        </p>
                    )}

                    {fromServer && connection ? (
                        <div className="mt-4 space-y-3">
                            <p role="status" className="rounded-card tint-info p-3 text-sm">
                                Configured by your server. Change PM_AI_PROVIDER and the other PM_AI settings in its environment to edit this.
                            </p>
                            <dl className="grid grid-cols-[8rem_1fr] gap-y-2 text-md">
                                <dt className="text-muted">Provider</dt>
                                <dd className="text-text">{label}</dd>
                                <dt className="text-muted">Model</dt>
                                <dd className="break-all text-text">{connection.model}</dd>
                                <dt className="text-muted">Endpoint</dt>
                                <dd className="break-all text-text">{connection.endpoint ?? 'Provider default'}</dd>
                                <dt className="text-muted">API key</dt>
                                <dd className="text-text">{connection.has_key ? 'Set on your server' : 'Not set'}</dd>
                            </dl>
                        </div>
                    ) : (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.patch(route('settings.ai.update'), { preserveScroll: true, onSuccess: () => form.reset('api_key') });
                            }}
                            className="mt-4 space-y-4"
                        >
                            {!connection && <p className="text-sm text-muted">No AI provider yet. Pick one and add its key to turn these on.</p>}
                            <div>
                                <InputLabel htmlFor="provider" value="Provider" />
                                <select id="provider" className={`${selectClass} mt-1 block w-full`} value={form.data.provider} onChange={(e) => form.setData('provider', e.target.value)}>
                                    {providers.map((p) => (
                                        <option key={p.value} value={p.value}>
                                            {p.label}
                                        </option>
                                    ))}
                                </select>
                                <InputError className="mt-2" message={form.errors.provider} />
                            </div>
                            <div>
                                <InputLabel htmlFor="model" value="Model" />
                                <TextInput id="model" className="mt-1 block w-full" value={form.data.model} onChange={(e) => form.setData('model', e.target.value)} required maxLength={100} />
                                <InputError className="mt-2" message={form.errors.model} />
                            </div>
                            <div>
                                <InputLabel htmlFor="endpoint" value={compatible ? 'Endpoint' : 'Endpoint (optional)'} />
                                <TextInput
                                    id="endpoint"
                                    className="mt-1 block w-full"
                                    value={form.data.endpoint}
                                    onChange={(e) => form.setData('endpoint', e.target.value)}
                                    placeholder="https://…"
                                    required={compatible}
                                    maxLength={255}
                                />
                                <p className="mt-1 text-sm text-muted">Use https://, or http://localhost for a model on this machine.</p>
                                <InputError className="mt-2" message={form.errors.endpoint} />
                            </div>
                            <div>
                                <InputLabel htmlFor="api_key" value={compatible ? 'API key (optional)' : 'API key'} />
                                <TextInput
                                    id="api_key"
                                    name="api_key"
                                    type="password"
                                    autoComplete="new-password"
                                    className="mt-1 block w-full"
                                    value={form.data.api_key}
                                    onChange={(e) => form.setData('api_key', e.target.value)}
                                    placeholder={connection?.has_key && !moved ? 'Leave blank to keep the current key' : ''}
                                    maxLength={500}
                                />
                                <p className="mt-1 text-sm text-muted">
                                    {moved ? 'Changing the provider or endpoint needs its key again. The old key is not sent to the new one.' : 'Stored encrypted. It is never shown again, not even to Owners.'}
                                </p>
                                <InputError className="mt-2" message={form.errors.api_key} />
                            </div>
                            <div className="flex justify-end gap-2">
                                {connection && (
                                    <SecondaryButton onClick={() => setRemoving(true)} disabled={remove.processing}>
                                        Remove provider
                                    </SecondaryButton>
                                )}
                                <PrimaryButton disabled={form.processing}>Save changes</PrimaryButton>
                            </div>
                        </form>
                    )}
                </section>

                {connection && (
                    <section className="rounded-card bg-card p-5 shadow sm:p-6">
                        <h2 className="text-lg text-text">Monthly token cap</h2>
                        <p className="mt-1 text-sm text-muted">
                            {connection.used.toLocaleString()} {connection.cap ? `of ${connection.cap.toLocaleString()} ` : ''}tokens used this month. Leave it empty for no cap.
                        </p>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                cap.patch(route('settings.ai.cap'), { preserveScroll: true });
                            }}
                            className="mt-4 space-y-4"
                        >
                            <div>
                                <InputLabel htmlFor="monthly_token_cap" value="Tokens per month" />
                                <TextInput
                                    id="monthly_token_cap"
                                    type="number"
                                    min={1}
                                    className="mt-1 block w-full sm:w-64"
                                    value={cap.data.monthly_token_cap}
                                    onChange={(e) => cap.setData('monthly_token_cap', e.target.value)}
                                />
                                <InputError className="mt-2" message={cap.errors.monthly_token_cap} />
                            </div>
                            <div className="flex justify-end">
                                <PrimaryButton disabled={cap.processing || !cap.isDirty}>Save changes</PrimaryButton>
                            </div>
                        </form>
                    </section>
                )}

                {connection && (
                    <section className="rounded-card bg-card p-5 shadow sm:p-6">
                        <h2 className="text-lg text-text">Usage this month</h2>
                        <p className="mt-1 text-sm text-muted">Tokens used by in-app agent runs and plain-English search, counted from the 1st (UTC).</p>
                        {search_tokens > 0 && <p className="mt-1 text-sm text-text">Plain-English search: {search_tokens.toLocaleString()} tokens</p>}
                        {recent.length === 0 ? (
                            <p className="mt-3 text-sm text-muted">No runs yet.</p>
                        ) : (
                            <div className="mt-3 space-y-5">
                                <div className="overflow-x-auto">
                                    <table className="min-w-full text-left text-md">
                                        <caption className="sr-only">Tokens by agent this month</caption>
                                        <thead className="border-b border-line text-xs text-muted">
                                            <tr>
                                                <th scope="col" className="px-3 py-2 font-normal">
                                                    Agent
                                                </th>
                                                <th scope="col" className="px-3 py-2 text-right font-normal">
                                                    Tokens
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-line">
                                            {by_agent.map((a) => (
                                                <tr key={a.agent}>
                                                    <td className="px-3 py-2 text-text">{a.agent}</td>
                                                    <td className="px-3 py-2 text-right tabular-nums text-text">{a.tokens.toLocaleString()}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                <div className="overflow-x-auto">
                                    <h3 className="text-md text-text">Recent runs</h3>
                                    <table className="mt-1 min-w-full text-left text-md">
                                        <thead className="border-b border-line text-xs text-muted">
                                            <tr>
                                                {['When', 'Who', 'Agent', 'Issue', 'Role', 'Status', 'Tokens'].map((h) => (
                                                    <th key={h} scope="col" className={`px-3 py-2 font-normal ${h === 'Tokens' ? 'text-right' : ''}`}>
                                                        {h}
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-line">
                                            {recent.map((r) => (
                                                <tr key={r.id}>
                                                    <td className="whitespace-nowrap px-3 py-2 text-muted">{new Date(r.created_at).toLocaleString()}</td>
                                                    <td className="px-3 py-2 text-text">{r.who}</td>
                                                    <td className="px-3 py-2 text-text">{r.agent}</td>
                                                    <td className="px-3 py-2 font-mono text-text">{r.issue_key}</td>
                                                    <td className="px-3 py-2 text-text">{r.role}</td>
                                                    <td className="px-3 py-2 capitalize text-muted">{r.status}</td>
                                                    <td className="px-3 py-2 text-right tabular-nums text-text">{r.tokens.toLocaleString()}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </section>
                )}

                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <h2 className="text-lg text-text">Run limits</h2>
                    <p className="mt-1 text-sm text-muted">A run stops when it reaches any of these. Steps and tokens apply from each run’s next step, running ones included; the time limit applies to runs started after saving.</p>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            runLimits.patch(route('settings.ai.run-limits'), { preserveScroll: true });
                        }}
                        className="mt-4 space-y-4"
                    >
                        {(
                            [
                                ['max_steps', 'Steps per run', 1, 50],
                                ['token_budget', 'Tokens per run', 1000, 1000000],
                                ['timeout_seconds', 'Seconds per run', 30, 600],
                            ] as const
                        ).map(([name, label, min, max]) => (
                            <div key={name}>
                                <InputLabel htmlFor={name} value={`${label} (${min.toLocaleString()} to ${max.toLocaleString()})`} />
                                <TextInput
                                    id={name}
                                    type="number"
                                    min={min}
                                    max={max}
                                    required
                                    className="mt-1 block w-full sm:w-64"
                                    value={runLimits.data[name]}
                                    onChange={(e) => runLimits.setData(name, e.target.value)}
                                />
                                <InputError className="mt-2" message={runLimits.errors[name]} />
                            </div>
                        ))}
                        <div className="flex justify-end">
                            <PrimaryButton disabled={runLimits.processing || !runLimits.isDirty}>Save changes</PrimaryButton>
                        </div>
                    </form>
                </section>

                <section className="rounded-card bg-card p-5 shadow sm:p-6">
                    <h2 className="text-lg text-text">Mode C</h2>
                    <p className="mt-1 text-sm text-muted">Mode C sends issue content to the chosen provider.</p>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            modeC.patch(route('settings.ai.mode-c'), { preserveScroll: true });
                        }}
                        className="mt-4 space-y-4"
                    >
                        <label className="flex min-h-control-h items-center gap-3">
                            <Checkbox checked={modeC.data.mode_c_enabled} onChange={(e) => modeC.setData('mode_c_enabled', e.target.checked)} />
                            <span className="text-md text-text">
                                Allow Mode C in this workspace
                                <span className="block text-sm text-muted">
                                    Turned off, no project runs Mode C. Project Admins can also turn it off for one project. It needs a provider above to run.
                                </span>
                            </span>
                        </label>
                        <InputError message={modeC.errors.mode_c_enabled} />
                        <div className="flex justify-end">
                            <PrimaryButton disabled={modeC.processing || !modeC.isDirty}>Save changes</PrimaryButton>
                        </div>
                    </form>
                </section>
            </div>

            <WarningConfirm
                open={removing}
                title="Remove the AI provider?"
                warnings={[
                    { text: 'The stored key is deleted.' },
                    { text: 'Mode C, plain-English search and AI release notes are hidden until a provider is set again.' },
                ]}
                confirmLabel="Remove provider"
                processing={remove.processing}
                onCancel={() => setRemoving(false)}
                onConfirm={() => remove.delete(route('settings.ai.destroy'), { preserveScroll: true, onSuccess: () => setRemoving(false) })}
            />
        </AuthenticatedLayout>
    );
}

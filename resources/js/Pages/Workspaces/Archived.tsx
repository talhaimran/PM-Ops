import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, router } from '@inertiajs/react';
import { Archive, Download } from 'lucide-react';

type ProjectExport = { key: string; name: string; url: string };

/** 3-R17: every page of an archived workspace. Owners restore it; everyone else asks an Owner. Owners and Admins can still export each project (5-R18). */
export default function Archived({ name, restoreUrl, exports = [] }: { name: string; restoreUrl: string | null; exports?: ProjectExport[] }) {
    return (
        <GuestLayout>
            <Head title="Archived" />
            <div className="flex flex-col items-center gap-3 text-center">
                <span className="flex h-10 w-10 items-center justify-center rounded-tile bg-card-2 text-muted">
                    <Archive className="h-5 w-5" aria-hidden="true" />
                </span>
                <h1 className="text-heading-2xl text-text">{name}</h1>
                <p className="text-muted">This workspace was archived after 12 months without activity</p>
                {!restoreUrl && <p className="text-muted">Ask an Owner to restore it</p>}
                {exports.length > 0 && (
                    <div className="mt-3 w-full text-start">
                        <h2 className="text-sm text-muted">Export projects</h2>
                        <ul className="mt-2 divide-y divide-line rounded-ctl border border-line-2">
                            {exports.map((p) => (
                                <li key={p.key}>
                                    {/* A plain link: the JSON is a download, not an Inertia visit. */}
                                    <a href={p.url} download className="flex items-center gap-2 px-3 py-2 text-md text-text hover:bg-card-2">
                                        <Download className="h-4 w-4 shrink-0 text-muted" aria-hidden="true" />
                                        <span className="text-sm text-muted">{p.key}</span>
                                        <span className="min-w-0 truncate">{p.name}</span>
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                <div className="mt-3 flex flex-wrap justify-center gap-3">
                    {restoreUrl && <PrimaryButton onClick={() => router.post(restoreUrl)}>Restore</PrimaryButton>}
                    <SecondaryButton onClick={() => router.visit(route('profile.edit'))}>Profile</SecondaryButton>
                    <SecondaryButton onClick={() => router.post(route('logout'))}>Log out</SecondaryButton>
                </div>
            </div>
        </GuestLayout>
    );
}

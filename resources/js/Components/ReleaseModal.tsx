import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import { selectClass } from '@/Components/IssueFormModal';
import TextInput from '@/Components/TextInput';
import WarningConfirm from '@/Components/WarningConfirm';
import { useForm } from '@inertiajs/react';

export type ReleasePreview = {
    open: number;
    warnings: { code: string; message: string; count: number }[];
    suggested_target?: string | null;
    targets?: string[];
};

/** 8-R9: the release preview (what is still open, warnings), the move target and the date; the button posts with confirm. */
export default function ReleaseModal({
    project,
    version,
    preview,
    open,
    onClose,
}: {
    project: { key: string };
    version: { id: number; name: string };
    preview: ReleasePreview;
    open: boolean;
    onClose: () => void;
}) {
    const form = useForm({ confirm: true, release_date: new Date().toLocaleDateString('en-CA'), move_open_issues_to: preview.suggested_target ?? 'none' });
    const errors = form.errors as Record<string, string>;

    return (
        <WarningConfirm
            open={open}
            title={`Release ${version.name}?`}
            warnings={preview.warnings.map((w) => ({ text: w.message }))}
            confirmLabel={`Release ${version.name}`}
            processing={form.processing}
            onCancel={onClose}
            onConfirm={() => form.post(route('projects.versions.release', [project.key, version.id]), { preserveState: true, preserveScroll: true, onSuccess: onClose })}
        >
            <div>
                <InputLabel htmlFor="release-date" value="Release date" />
                <TextInput id="release-date" type="date" className="mt-1 block w-full" value={form.data.release_date} onChange={(e) => form.setData('release_date', e.target.value)} />
                <InputError className="mt-1" message={form.errors.release_date} />
            </div>
            {preview.open > 0 && (
                <div>
                    <InputLabel htmlFor="move-open" value={`Move ${preview.open} open ${preview.open === 1 ? 'issue' : 'issues'} to`} />
                    <select id="move-open" className={`${selectClass} mt-1 w-full`} value={form.data.move_open_issues_to} onChange={(e) => form.setData('move_open_issues_to', e.target.value)}>
                        <option value="none">Leave them in {version.name}</option>
                        {(preview.targets ?? []).map((t) => (
                            <option key={t} value={t}>
                                {t}
                            </option>
                        ))}
                    </select>
                    <InputError className="mt-1" message={form.errors.move_open_issues_to} />
                </div>
            )}
            <InputError message={errors.version} />
        </WarningConfirm>
    );
}

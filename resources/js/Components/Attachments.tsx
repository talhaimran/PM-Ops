import AgentLabel from '@/Components/AgentLabel';
import AttachmentViewer from '@/Components/AttachmentViewer';
import EmptyState from '@/Components/EmptyState';
import SecondaryButton from '@/Components/SecondaryButton';
import { AttachmentItem } from '@/types';
import { attachmentKind, formatSize, PlanLimitError, uploadAttachment } from '@/uploadAttachment';
import { router } from '@inertiajs/react';
import { File as FileIcon, FileText, Film, Image as ImageIcon, Loader2, Paperclip, Trash2 } from 'lucide-react';
import { ChangeEvent, DragEvent, useRef, useState } from 'react';

const icons = { image: ImageIcon, video: Film, pdf: FileText, file: FileIcon };

/**
 * Spec 7.8 / 5.1: the issue page's Attachments section. Thumbnail or icon, name, size, who and when; images, videos and PDFs open in
 * the viewer, anything else downloads. Upload by button or by dropping files on the section (people who can contribute); Delete
 * only where the server said so, with the Undo toast the redirect flashes. Uploads go one at a time, so a limit refusal stops the rest.
 * The design system has no Attachments page: this is built from Card, EmptyState and Modal.
 */
export default function Attachments({ issueKey, files, canUpload }: { issueKey: string; files: AttachmentItem[]; canUpload: boolean }) {
    const input = useRef<HTMLInputElement>(null);
    const [viewing, setViewing] = useState<AttachmentItem | null>(null);
    const [uploading, setUploading] = useState<string[]>([]);
    const [errors, setErrors] = useState<string[]>([]);
    const [over, setOver] = useState(false);

    const upload = async (picked: File[]) => {
        setErrors([]);
        const failed: string[] = [];
        for (const file of picked) {
            setUploading((u) => [...u, file.name]);
            try {
                await uploadAttachment(issueKey, file);
            } catch (e) {
                failed.push(`${file.name}: ${(e as Error).message}`);
                if (e instanceof PlanLimitError) break;
            } finally {
                setUploading((u) => u.filter((n, i) => i !== u.indexOf(file.name)));
            }
        }
        setErrors(failed);
        router.reload({ only: ['issue', 'activity'] });
    };

    const pick = (e: ChangeEvent<HTMLInputElement>) => {
        const picked = Array.from(e.target.files ?? []);
        e.target.value = '';
        picked.length && upload(picked);
    };
    const hasFiles = (e: DragEvent) => canUpload && e.dataTransfer.types.includes('Files');

    return (
        <section
            aria-label="Attachments"
            className={`rounded-card ${over ? 'ring-2 ring-primary' : ''}`}
            onDragOver={(e) => {
                if (!hasFiles(e)) return;
                e.preventDefault();
                setOver(true);
            }}
            onDragLeave={(e) => !e.currentTarget.contains(e.relatedTarget as Node) && setOver(false)}
            onDrop={(e) => {
                setOver(false);
                if (!hasFiles(e)) return;
                e.preventDefault();
                upload(Array.from(e.dataTransfer.files));
            }}
        >
            <div className="mb-2 flex items-center gap-2">
                <h2 className="font-semibold">
                    Attachments {files.length > 0 && <span className="font-normal text-muted">({files.length})</span>}
                </h2>
                {canUpload && (
                    <>
                        <input ref={input} type="file" multiple hidden onChange={pick} aria-label="Choose files to attach" />
                        <SecondaryButton className="ms-auto !h-control-h-sm" onClick={() => input.current?.click()}>
                            <Paperclip className="h-4 w-4" aria-hidden="true" />
                            Upload
                        </SecondaryButton>
                    </>
                )}
            </div>

            {files.length === 0 && uploading.length === 0 ? (
                <EmptyState title="No attachments." hint={canUpload ? 'Drop files here or upload one.' : undefined} compact />
            ) : (
                <ul className="divide-y divide-line rounded-ctl border border-line">
                    {files.map((f) => (
                        <Row key={f.id} file={f} onOpen={() => setViewing(f)} />
                    ))}
                    {uploading.map((name, i) => (
                        <li key={`${name}-${i}`} role="status" className="flex items-center gap-3 px-3 py-2 text-muted">
                            <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                            Uploading {name}…
                        </li>
                    ))}
                </ul>
            )}
            {errors.length > 0 && (
                <ul role="alert" className="mt-2 space-y-1 text-sm text-t-bad">
                    {errors.map((m) => (
                        <li key={m}>{m}</li>
                    ))}
                </ul>
            )}
            <AttachmentViewer file={viewing} onClose={() => setViewing(null)} />
        </section>
    );
}

function Row({ file, onOpen }: { file: AttachmentItem; onOpen: () => void }) {
    const kind = attachmentKind(file.mime);
    const Icon = icons[kind];
    const tile = (
        <span className="flex h-10 w-10 shrink-0 items-center justify-center overflow-hidden rounded-ctl bg-card-2 text-muted">
            {file.thumb ? <img src={file.thumb} alt="" loading="lazy" className="h-full w-full object-cover" /> : <Icon className="h-5 w-5" aria-hidden="true" />}
        </span>
    );
    const label = (
        <span className="min-w-0 flex-1">
            <span className="block truncate text-text">{file.name}</span>
            <span className="block truncate text-xs text-muted">
                {formatSize(file.size)} · {file.agent ? <AgentLabel agent={file.agent} avatar={false} className="align-bottom" /> : (file.by?.name ?? 'Deleted user')} · {new Date(file.created_at).toLocaleDateString()}
            </span>
        </span>
    );
    const open = 'flex min-w-0 flex-1 items-center gap-3 rounded-ctl text-start hover:bg-card-2';

    return (
        <li className="flex items-center gap-2 px-3 py-2">
            {kind === 'file' ? (
                <a href={file.url} download={file.name} className={open} aria-label={`Download ${file.name}`}>
                    {tile}
                    {label}
                </a>
            ) : (
                <button type="button" onClick={onOpen} className={open} aria-label={`Open ${file.name}`}>
                    {tile}
                    {label}
                </button>
            )}
            {file.can_delete && (
                <button
                    type="button"
                    aria-label={`Delete ${file.name}`}
                    onClick={() => router.delete(route('attachments.destroy', file.id), { preserveScroll: true })}
                    className="flex h-control-h-sm w-control-h-sm shrink-0 items-center justify-center rounded-ctl text-muted hover:bg-card-2 hover:text-text"
                >
                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                </button>
            )}
        </li>
    );
}

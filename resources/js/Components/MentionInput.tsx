import Avatar from '@/Components/Avatar';
import { MentionGroup } from '@/types';
import { removeLine, replaceOnce, uploadAttachment } from '@/uploadAttachment';
import { router } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { ClipboardEvent, DragEvent, TextareaHTMLAttributes, useId, useRef, useState } from 'react';

export interface Mentionable {
    name: string;
    email: string;
}

/** The `@name` being typed just before the caret: where it starts and what follows the "@". */
function tokenAt(text: string, caret: number): { start: number; query: string } | null {
    const m = /(?:^|\s)@([^\s@]*)$/.exec(text.slice(0, caret));
    return m ? { start: caret - m[1].length - 1, query: m[1].toLowerCase() } : null;
}

/**
 * Spec 7.10 (3-D3): a textarea whose `@` opens a list of the project's people; picking one writes `@email`, which is how a mention is stored.
 * 5-R12: the workspace's groups follow the people ("QA · 5 people"); picking one writes `@handle`.
 * Spec 7.8: with `uploadTo`, files pasted or dropped on it are uploaded to that issue (inline in `commentId`'s comment when given):
 * "Uploading photo.png…" stands where the caret was, then becomes the Markdown reference; a refusal removes it and says why.
 * shortcut: Save pressed mid-upload keeps the placeholder text (the file is still on the issue); block Save if that bites.
 */
export default function MentionInput({
    value,
    onChange,
    members,
    groups = [],
    className = '',
    uploadTo,
    ...rest
}: { value: string; onChange: (value: string) => void; members: Mentionable[]; groups?: MentionGroup[]; uploadTo?: { issueKey: string; commentId?: number } } & Omit<TextareaHTMLAttributes<HTMLTextAreaElement>, 'value' | 'onChange'>) {
    const ref = useRef<HTMLTextAreaElement>(null);
    const listId = useId();
    const [token, setToken] = useState<{ start: number; query: string } | null>(null);
    const [active, setActive] = useState(0);
    const has = (...texts: string[]) => texts.some((t) => t.toLowerCase().includes(token!.query));
    const matches: (Mentionable | MentionGroup)[] = token
        ? [...members.filter((m) => has(m.name, m.email)).slice(0, 6), ...groups.filter((g) => has(g.name, g.handle)).slice(0, 4)]
        : [];
    const open = matches.length > 0;

    // The latest text, for uploads that finish after more typing; set here too so back-to-back replacements see each other.
    const latest = useRef(value);
    latest.current = value;
    const put = (text: string) => {
        latest.current = text;
        onChange(text);
    };
    const [dropping, setDropping] = useState(false);
    const [uploadError, setUploadError] = useState<string | null>(null);

    const upload = async (files: File[]) => {
        const el = ref.current;
        if (!uploadTo || !el || files.length === 0) return;
        setUploadError(null);
        const marks = files.map((f) => `Uploading ${f.name}…`);
        const at = el.selectionStart;
        put(latest.current.slice(0, at) + marks.join('\n') + latest.current.slice(at));
        const failed: string[] = [];
        for (const [i, file] of files.entries()) {
            try {
                put(replaceOnce(latest.current, marks[i], (await uploadAttachment(uploadTo.issueKey, file, uploadTo.commentId)).markdown));
            } catch (e) {
                put(removeLine(latest.current, marks[i]));
                failed.push(`${file.name}: ${(e as Error).message}`);
            }
        }
        setUploadError(failed.join(' ') || null);
        // The panel and the activity pick up the new files.
        router.reload({ only: ['issue', 'activity', 'peek'] });
    };
    const hasFiles = (e: DragEvent) => !!uploadTo && e.dataTransfer.types.includes('Files');
    // A rich copy (Word, a web page) carries an image beside its text: that stays a normal paste. A copied image has no text/plain.
    const paste = (e: ClipboardEvent) => {
        if (!uploadTo || e.clipboardData.files.length === 0 || e.clipboardData.types.includes('text/plain')) return;
        e.preventDefault();
        upload(Array.from(e.clipboardData.files));
    };

    const pick = (m: Mentionable | MentionGroup) => {
        const el = ref.current;
        if (!el || !token) return;
        const caret = el.selectionStart;
        const inserted = `@${'handle' in m ? m.handle : m.email} `;
        onChange(value.slice(0, token.start) + inserted + value.slice(caret));
        setToken(null);
        const at = token.start + inserted.length;
        requestAnimationFrame(() => {
            el.focus();
            el.setSelectionRange(at, at);
        });
    };

    return (
        <div className="relative">
            <textarea
                {...rest}
                ref={ref}
                value={value}
                className={`${className} ${dropping ? '!border-primary' : ''}`}
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                onChange={(e) => {
                    onChange(e.target.value);
                    setToken(tokenAt(e.target.value, e.target.selectionStart));
                    setActive(0);
                }}
                onBlur={() => setToken(null)}
                onPaste={paste}
                onDragOver={(e) => {
                    if (!hasFiles(e)) return;
                    e.preventDefault();
                    setDropping(true);
                }}
                onDragLeave={() => setDropping(false)}
                onDrop={(e) => {
                    setDropping(false);
                    if (!hasFiles(e)) return;
                    e.preventDefault();
                    upload(Array.from(e.dataTransfer.files));
                }}
                onKeyDown={(e) => {
                    if (open) {
                        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                            e.preventDefault();
                            setActive((i) => (i + (e.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length);
                            return;
                        }
                        if (e.key === 'Enter' || e.key === 'Tab') {
                            e.preventDefault();
                            pick(matches[active]);
                            return;
                        }
                        if (e.key === 'Escape') {
                            e.preventDefault();
                            setToken(null);
                            return;
                        }
                    }
                    rest.onKeyDown?.(e);
                }}
            />
            {uploadError && (
                <p role="alert" className="mt-1 text-xs text-t-bad">
                    {uploadError}
                </p>
            )}
            {open && (
                <ul id={listId} role="listbox" aria-label="People and groups to mention" className="absolute z-50 mt-1 max-h-56 w-full max-w-sm overflow-auto rounded-ctl border border-line bg-card py-1 shadow-pop">
                    {matches.map((m, i) => (
                        <li
                            key={'handle' in m ? `@${m.handle}` : m.email}
                            role="option"
                            aria-selected={i === active}
                            // mousedown, before the textarea's blur closes the list.
                            onMouseDown={(e) => {
                                e.preventDefault();
                                pick(m);
                            }}
                            className={`flex cursor-pointer items-center gap-2 px-3 py-1.5 ${i === active ? 'bg-card-2' : ''}`}
                        >
                            {'handle' in m ? (
                                <>
                                    <Users className="h-4 w-4 shrink-0 text-muted" aria-hidden />
                                    <span className="min-w-0 flex-1 truncate text-text">
                                        {m.name} · {m.people} {m.people === 1 ? 'person' : 'people'}
                                    </span>
                                    <span className="truncate text-xs text-muted">@{m.handle}</span>
                                </>
                            ) : (
                                <>
                                    <Avatar name={m.name} email={m.email} />
                                    <span className="min-w-0 flex-1 truncate text-text">{m.name}</span>
                                    <span className="truncate text-xs text-muted">{m.email}</span>
                                </>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

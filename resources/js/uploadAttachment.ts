// Spec 7.8 on the web: one upload (the panel, a paste or a drop), and the small pure helpers around it. Pure where it can be, so `node --test` runs it.

/** The types the server serves inline as <img>; the same list as App\Models\Attachment::IMAGES. */
const IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

/** Window event carrying a plan_limit body (PlanLimitDialog opens on it, as it does on the flash a page visit gets). */
export const PLAN_LIMIT_EVENT = 'plan-limit:shown';

/** An upload refused by a plan limit (the dialog is already open); callers stop sending the rest. */
export class PlanLimitError extends Error {}

export type AttachmentRef = { id: number; name: string; mime: string };

/** How a file is shown: a thumbnail or image viewer, a video, the PDF viewer, or just an icon and a download. */
export function attachmentKind(mime: string): 'image' | 'video' | 'pdf' | 'file' {
    if (IMAGES.includes(mime)) return 'image';
    if (mime === 'video/mp4' || mime === 'video/webm') return 'video';
    return mime === 'application/pdf' ? 'pdf' : 'file';
}

/** 6-R10: `attachment:ID` in Markdown, an image for the inline allowlist and a link for the rest; `[ ] ( )` and `\` in the name are escaped. */
export function attachmentMarkdown(a: AttachmentRef): string {
    const label = a.name.replace(/[\\[\]()]/g, '\\$&');
    return `${attachmentKind(a.mime) === 'image' ? '!' : ''}[${label}](attachment:${a.id})`;
}

/** "2.4 MB": 1024-based, one decimal from MB up. */
export function formatSize(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    const units = ['KB', 'MB', 'GB'];
    let value = bytes / 1024;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${unit === 0 ? Math.round(value) : Math.round(value * 10) / 10} ${units[unit]}`;
}

/** `text` with the first copy of `find` swapped for `by` (literally, `$` means nothing); unchanged when `find` is gone. */
export function replaceOnce(text: string, find: string, by: string): string {
    const at = text.indexOf(find);
    return at < 0 ? text : text.slice(0, at) + by + text.slice(at + find.length);
}

/** A failed upload's placeholder out of `text`, with the line break it brought (after it, else before it). */
export function removeLine(text: string, mark: string): string {
    for (const find of [`${mark}\n`, `\n${mark}`]) if (text.includes(find)) return replaceOnce(text, find, '');
    return replaceOnce(text, mark, '');
}

const xsrf = () => (typeof document === 'undefined' ? '' : decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? ''));

/**
 * Uploads `file` to the issue (inline in a comment when `commentId` is given) and returns the Markdown that refers to it.
 * Throws an Error whose message is for the person; a plan limit also opens the plan-limit dialog.
 */
export async function uploadAttachment(issueKey: string, file: File, commentId?: number): Promise<AttachmentRef & { markdown: string }> {
    const body = new FormData();
    body.append('file', file);
    if (commentId) body.append('comment_id', String(commentId));
    let response: Response;
    try {
        response = await fetch(route('issues.attachments.store', issueKey), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() }, body });
    } catch {
        throw new Error('Upload failed. Check your connection and try again.');
    }
    const data = await response.json().catch(() => null);
    if (!response.ok) {
        const fail = data && typeof data === 'object' ? data : {};
        if (fail.error === 'plan_limit') window.dispatchEvent(new CustomEvent(PLAN_LIMIT_EVENT, { detail: fail }));
        const first = fail.errors ? (Object.values(fail.errors)[0] as string[] | undefined)?.[0] : undefined;
        throw new (fail.error === 'plan_limit' ? PlanLimitError : Error)(first ?? fail.message ?? `Upload failed (${response.status}).${response.status === 413 ? ' Try a smaller file.' : ''}`);
    }
    return { id: data.id, name: data.name, mime: data.mime, markdown: attachmentMarkdown(data) };
}

import assert from 'node:assert/strict';
import test from 'node:test';
import { attachmentKind, attachmentMarkdown, formatSize, PLAN_LIMIT_EVENT, removeLine, replaceOnce, uploadAttachment } from './uploadAttachment.ts';

(globalThis as any).route = (name: string, key: string) => `/acme/issues/${key}/attachments`;

test('images in the inline allowlist become ![name](attachment:ID), everything else [name](attachment:ID)', () => {
    assert.equal(attachmentMarkdown({ id: 12, name: 'shot.png', mime: 'image/png' }), '![shot.png](attachment:12)');
    assert.equal(attachmentMarkdown({ id: 3, name: 'a.jpg', mime: 'image/jpeg' }), '![a.jpg](attachment:3)');
    assert.equal(attachmentMarkdown({ id: 4, name: 'spec.pdf', mime: 'application/pdf' }), '[spec.pdf](attachment:4)');
    assert.equal(attachmentMarkdown({ id: 5, name: 'clip.mp4', mime: 'video/mp4' }), '[clip.mp4](attachment:5)');
    assert.equal(attachmentMarkdown({ id: 6, name: 'pic.bmp', mime: 'image/bmp' }), '[pic.bmp](attachment:6)');
});

test('brackets, parentheses and backslashes in a name are escaped', () => {
    assert.equal(attachmentMarkdown({ id: 1, name: 'a]b(c).png', mime: 'image/png' }), '![a\\]b\\(c\\).png](attachment:1)');
    assert.equal(attachmentMarkdown({ id: 2, name: '[x]\\y.txt', mime: 'text/plain' }), '[\\[x\\]\\\\y.txt](attachment:2)');
});

test('sizes read as text', () => {
    assert.equal(formatSize(0), '0 B');
    assert.equal(formatSize(900), '900 B');
    assert.equal(formatSize(2048), '2 KB');
    assert.equal(formatSize(2.4 * 1048576), '2.4 MB');
    assert.equal(formatSize(3 * 1073741824), '3 GB');
});

test('a file is shown by its kind', () => {
    assert.equal(attachmentKind('image/webp'), 'image');
    assert.equal(attachmentKind('video/webm'), 'video');
    assert.equal(attachmentKind('application/pdf'), 'pdf');
    assert.equal(attachmentKind('image/bmp'), 'file');
    assert.equal(attachmentKind('application/zip'), 'file');
});

test('replaceOnce swaps the first copy only, and leaves the text alone when it is gone', () => {
    assert.equal(replaceOnce('a X b X', 'X', 'Y'), 'a Y b X');
    assert.equal(replaceOnce('a b', 'X', 'Y'), 'a b');
    assert.equal(replaceOnce('a $& b', '$&', 'Y'), 'a Y b');
    assert.equal(replaceOnce('a X b', 'X', '$&$1'), 'a $&$1 b');
});

test('removeLine takes a placeholder out with its own line break', () => {
    assert.equal(removeLine('a\nUP1\nUP2\nb', 'UP1'), 'a\nUP2\nb');
    assert.equal(removeLine('a\nUP1\nUP2', 'UP2'), 'a\nUP1');
    assert.equal(removeLine('UP1', 'UP1'), '');
    assert.equal(removeLine('a UP1 b', 'UP1'), 'a  b');
    assert.equal(removeLine('a', 'UP1'), 'a');
});

const file = new File(['x'], 'shot.png', { type: 'image/png' });
const answer = (status: number, body: unknown) => async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

test('uploadAttachment posts the file and returns the reference to insert', async () => {
    let sent: { url: string; init: RequestInit } | undefined;
    (globalThis as any).fetch = async (url: string, init: RequestInit) => {
        sent = { url, init };
        return answer(201, { id: 9, name: 'shot.png', mime: 'image/png', size: 1, comment_id: 4 })();
    };
    const result = await uploadAttachment('WEB-1', file, 4);
    assert.deepEqual(result, { id: 9, name: 'shot.png', mime: 'image/png', markdown: '![shot.png](attachment:9)' });
    assert.equal(sent!.url, '/acme/issues/WEB-1/attachments');
    assert.equal(sent!.init.method, 'POST');
    assert.equal((sent!.init.headers as Record<string, string>).Accept, 'application/json');
    assert.equal((sent!.init.body as FormData).get('comment_id'), '4');
    assert.ok((sent!.init.body as FormData).get('file') instanceof File);
});

test('a refusal throws its message; a plan limit also tells the plan-limit dialog', async () => {
    (globalThis as any).fetch = answer(422, { message: 'x', errors: { file: ['WEB-1: a.txt is 61 megapixels.'] } });
    await assert.rejects(uploadAttachment('WEB-1', file), { message: 'WEB-1: a.txt is 61 megapixels.' });

    const limit = { error: 'plan_limit', limit: 'storage_mb', allowed: 1, current: 1, message: 'Your plan allows 1 MB of storage. Upgrade to add more.', upgrade_url: null };
    (globalThis as any).fetch = answer(403, limit);
    let heard: unknown;
    (globalThis as any).window = new EventTarget();
    (globalThis as any).CustomEvent = CustomEvent;
    window.addEventListener(PLAN_LIMIT_EVENT, (e) => (heard = (e as CustomEvent).detail));
    await assert.rejects(uploadAttachment('WEB-1', file), { message: limit.message });
    assert.deepEqual(heard, limit);

    (globalThis as any).fetch = async () => {
        throw new TypeError('offline');
    };
    await assert.rejects(uploadAttachment('WEB-1', file), { message: 'Upload failed. Check your connection and try again.' });
    (globalThis as any).fetch = answer(413, 'too big');
    await assert.rejects(uploadAttachment('WEB-1', file), { message: 'Upload failed (413). Try a smaller file.' });
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { formatCells } from './chartFormat.ts';

test('instants read as dates; the time shows only where two share a day', () => {
    assert.deepEqual(formatCells(['2026-12-16T08:55:00+00:00', '2026-12-17T00:00:00+00:00']), ['16 Dec 2026', '17 Dec 2026']);
    assert.deepEqual(formatCells(['2026-12-05T00:00:00+00:00', '2026-12-05T18:00:00+00:00']), ['5 Dec 2026, 00:00', '5 Dec 2026, 18:00']);
});

test('other values pass through', () => {
    assert.deepEqual(formatCells(['2026-12-16', 'WEB-1', 3, null, true]), ['2026-12-16', 'WEB-1', 3, null, true]);
});

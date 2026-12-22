import assert from 'node:assert/strict';
import test from 'node:test';
import { cellText, columnsKey, fieldChoices, MAX_COLUMNS, parseSaved, pillText, sortable } from './fieldColumns.ts';

const f = (key: string, type: string, name = key) => ({ key, name, type });

test('fieldChoices is the union of the types’ fields, unique by key, in first-seen order', () => {
    const defs = { Bug: { template: null, fields: [f('severity', 'select'), f('env', 'select')] }, Story: { template: null, fields: [f('severity', 'select'), f('points', 'number')] } };
    assert.deepEqual(fieldChoices(defs as never).map((c) => c.key), ['severity', 'env', 'points']);
    assert.deepEqual(fieldChoices({} as never), []);
});

test('parseSaved keeps known keys only, at most MAX_COLUMNS, and survives junk', () => {
    const valid = Array.from({ length: 12 }, (_, i) => `k${i}`);
    assert.deepEqual(parseSaved('["k1","gone","k2"]', valid), ['k1', 'k2']);
    assert.equal(parseSaved(JSON.stringify(valid), valid).length, MAX_COLUMNS);
    for (const bad of [null, '', 'nope', '{"a":1}', '[1,2]']) assert.deepEqual(parseSaved(bad, valid), [], String(bad));
});

test('columnsKey is per page', () => {
    assert.notEqual(columnsKey('search'), columnsKey('issues:WEB'));
});

test('only select, user, date, number and checkbox columns sort', () => {
    for (const t of ['select', 'user', 'date', 'number', 'checkbox']) assert.equal(sortable(t as never), true, t);
    for (const t of ['multi_select', 'short_text', 'long_text', 'url']) assert.equal(sortable(t as never), false, t);
});

test('cellText reads each kind; empty is blank', () => {
    assert.equal(cellText(f('a', 'multi_select') as never, ['A', 'B']), 'A, B');
    assert.equal(cellText(f('a', 'user') as never, { name: 'Sam', email: 's@x.test' }), 'Sam');
    assert.equal(cellText(f('a', 'checkbox') as never, true), 'Yes');
    assert.equal(cellText(f('a', 'number') as never, 8), '8');
    assert.equal(cellText(f('a', 'select') as never, undefined), '');
    assert.match(cellText(f('a', 'date') as never, '2027-01-31'), /2027/);
});

test('pillText: a ticked checkbox shows the field name, the rest their value', () => {
    assert.equal(pillText(f('approved', 'checkbox', 'Approved') as never, true), 'Approved');
    assert.equal(pillText(f('sev', 'select', 'Severity') as never, 'S1'), 'S1');
    assert.equal(pillText(f('sev', 'select', 'Severity') as never, null), '');
});

test('parseSaved drops duplicate keys', async () => {
    const { parseSaved } = await import('./fieldColumns.ts');
    assert.deepEqual(parseSaved('["a","a","b"]', ['a', 'b']), ['a', 'b']);
});

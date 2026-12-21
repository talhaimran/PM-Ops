// Review attack tests for step 11 PR 4b (field columns, filter chips, export query). One case fails on purpose: see the note.
import assert from 'node:assert/strict';
import test from 'node:test';
import { cellText, parseSaved, pillText } from './fieldColumns.ts';
import { activeFields, chipValue, customDefs, type FilterOptions, flattenFilter, nestFilter, queryFor, queryString } from './filters.ts';

const base = { projects: [], types: [], priorities: [], categories: [], resolutions: [], via: [], statuses: [], labels: [], versions: [], archived_versions: [], sprints: [], members: [{ name: 'Sam', email: 's@example.com' }], groups: [], agents: [] } as FilterOptions;

test('parseSaved survives malformed storage and never returns non-strings', () => {
    const valid = ['a', 'b'];
    for (const bad of ['[', 'null', '"a"', '[["a"]]', '{"length":1,"0":"a"}', 'true', '[null,{}]', '1']) assert.deepEqual(parseSaved(bad, valid), [], bad);
    assert.deepEqual(parseSaved('["a",1,"b",null]', valid), ['a', 'b']);
});

test('parseSaved caps at 8 even with many valid keys, and drops unknown or archived keys', () => {
    const valid = Array.from({ length: 20 }, (_, i) => `k${i}`);
    assert.equal(parseSaved(JSON.stringify([...valid, 'gone']), valid).length, 8);
    assert.deepEqual(parseSaved('["gone","k3"]', valid), ['k3']);
});

test('keys with &, = and [ survive the export query', () => {
    const q = new URLSearchParams(queryString(queryFor({ custom_fields: { 'a&b=c[': ['x&y=z'] } }, '-key', ['a&b', 'c'])));
    assert.deepEqual(q.getAll('custom_fields[a&b=c[][]'), ['x&y=z']);
    assert.equal(q.get('columns'), 'a&b,c');
    assert.equal(q.get('sort'), '-key');
});

test('zero, false and negative values are written; empty ones are not', () => {
    const q = new URLSearchParams(queryString({ custom_fields: { value: { min: 0, max: -2 }, approved: false, gone: null, blank: '' } }));
    assert.equal(q.get('custom_fields[value][min]'), '0');
    assert.equal(q.get('custom_fields[value][max]'), '-2');
    assert.equal(q.get('custom_fields[approved]'), 'false');
    assert.equal(q.has('custom_fields[gone]'), false);
    assert.equal(q.has('custom_fields[blank]'), false);
});

test('the empty keyword and an option named "None" stay distinct', () => {
    const options = { ...base, custom_fields: [{ key: 'impact', name: 'Customer impact', type: 'select' as const, options: ['None', 'Low'] }] };
    const [d] = customDefs(options);
    assert.deepEqual(d.choices!(options).map((c) => c.value), ['none', 'None', 'Low']);
    assert.equal(chipValue(d, ['none'], options), 'Empty');
    assert.equal(chipValue(d, ['None'], options), 'None');
});

test('nested → flat → nested is lossless, other fields untouched', () => {
    const nested = { q: 'x', label: ['a'], created: { from: '-7d' }, custom_fields: { a: ['none'], b: { from: 'today' }, c: true, d: { max: 0 } } };
    assert.deepEqual(nestFilter(flattenFilter(nested as never)), nested);
    // A non-object custom_fields is left as it came.
    assert.deepEqual(flattenFilter({ custom_fields: ['x'] } as never), { custom_fields: ['x'] });
});

test('cell and pill text for odd values', () => {
    const f = (type: string, name = 'F') => ({ key: 'f', name, type }) as never;
    assert.equal(cellText(f('number'), 0), '0');
    assert.equal(pillText(f('checkbox', 'Approved'), false), '');
    assert.equal(cellText(f('user'), { email: 'x@example.com' }), '');
    assert.equal(cellText(f('date'), ''), '');
});

// EXPECTED TO FAIL (review finding): the server keeps an unknown or archived field key in the canonical filter (it matches
// nothing, 4-R4), but the bar only draws chips for live fields in filter_options.custom_fields, so the list empties with no
// chip saying why and no chip-level way to remove it (the bar's Clear button is hidden too: it shows only with active chips).
test('a filter on an archived or unknown field still shows as a chip', () => {
    const options = { ...base, custom_fields: [{ key: 'severity', name: 'Severity', type: 'select' as const, options: ['S1'] }] };
    const flat = flattenFilter({ custom_fields: { gone: ['S1'] } } as never);
    assert.deepEqual(activeFields(flat, customDefs(options)), ['custom_fields.gone']);
});

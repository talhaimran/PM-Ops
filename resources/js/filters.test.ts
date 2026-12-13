import assert from 'node:assert/strict';
import test from 'node:test';
import { activeFields, addable, chipValue, def, queryFor, queryString, withField, type FilterOptions } from './filters.ts';

const options: FilterOptions = {
    projects: ['OPS', 'WEB'],
    types: ['bug', 'story'],
    priorities: ['low', 'high'],
    categories: ['to_do', 'in_progress', 'done'],
    resolutions: ['done', 'wont_do'],
    via: ['web', 'mcp'],
    statuses: ['To Do', 'Done'],
    labels: ['frontend'],
    versions: [],
    archived_versions: [],
    sprints: ['Sprint 1'],
    members: [
        { name: 'Talha', email: 't@example.com' },
        { name: 'Sam', email: 's@example.com' },
    ],
    groups: ['QA'],
    agents: [{ value: 'Triage', label: 'Triage · Talha’s agent' }],
};
const chip = (field: string, value: unknown) => chipValue(def(field)!, value as never, options);

test('a chip lists up to two values by name, then counts them', () => {
    assert.equal(chip('assignee', ['t@example.com']), 'Talha');
    assert.equal(chip('assignee', ['t@example.com', 'me']), 'Talha, Me');
    assert.equal(chip('assignee', ['t@example.com', 's@example.com', 'unassigned']), '3 assignees');
    assert.equal(chip('label', ['a', 'b', 'c', 'd']), '4 labels');
    assert.equal(chip('status', ['a', 'b', 'c']), '3 statuses');
    assert.equal(chip('category', ['in_progress']), 'In progress');
    assert.equal(chip('resolution', ['wont_do']), 'Won’t do');
    assert.equal(chip('group', ['QA', 'Design', 'Ops']), '3 teams');
    assert.equal(chip('by_agent', ['Triage']), 'Triage · Talha’s agent');
});

test('dates, estimates and yes/no read as words', () => {
    assert.equal(chip('created', { from: '-7d' }), 'from 7 days ago');
    assert.equal(chip('due', { to: '2026-12-01' }), 'until 2026-12-01');
    assert.equal(chip('updated', { from: '2026-11-01', to: 'today' }), '2026-11-01 to today');
    assert.equal(chip('created', { from: '-7d', to: 'today' }), 'Last 7 days');
    assert.equal(chip('created', { from: '-30d', to: 'today' }), 'Last 30 days');
    assert.equal(chip('due', { from: 'today', to: 'today' }), 'Today');
    assert.equal(chip('due', { from: 'today', to: '+7d' }), 'Next 7 days');
    assert.equal(chip('due', { from: '-2w', to: '+3d' }), '2 weeks ago to in 3 days');
    assert.equal(chip('due', { to: '+1d' }), 'until in 1 day');
    assert.equal(chip('due', { from: '-1w' }), 'from 1 week ago');
    assert.equal(chip('estimate', { min: 3, max: 8 }), '3 to 8');
    assert.equal(chip('estimate', { min: 3 }), 'at least 3');
    assert.equal(chip('estimate', { max: 8 }), 'at most 8');
    assert.equal(chip('overdue', true), 'Yes');
    assert.equal(chip('blocked', false), 'No');
});

test('withField sets or drops one field without touching the others', () => {
    const filter = { type: ['bug'], q: 'login' };

    assert.deepEqual(withField(filter, 'label', ['frontend']), { type: ['bug'], q: 'login', label: ['frontend'] });
    assert.deepEqual(withField(filter, 'type', []), { q: 'login' });
    assert.deepEqual(withField(filter, 'q', ''), { type: ['bug'] });
    assert.deepEqual(withField(filter, 'created', {}), filter);
    assert.deepEqual(withField(filter, 'overdue', false), { ...filter, overdue: false });
    assert.deepEqual(filter, { type: ['bug'], q: 'login' });
});

test('active fields follow the field order; q is the search box, not a chip', () => {
    assert.deepEqual(activeFields({ q: 'x', label: ['a'], type: ['bug'], overdue: false }), ['type', 'label', 'overdue']);
});

test('Add filter offers the fields not yet in use, without Project where the page is one project', () => {
    const names = (opts: FilterOptions, filter = {}) => addable(filter, opts).map((d) => d.name);

    assert.ok(names(options).includes('project'));
    assert.ok(!names({ ...options, projects: [] }).includes('project'));
    assert.ok(!names(options, { type: ['bug'] }).includes('type'));
    assert.ok(!names(options).includes('q'));
});

test('Add filter leaves out the fields a page excludes', () => {
    const names = addable({}, options, ['watcher', 'project']).map((d) => d.name);

    assert.ok(!names.includes('watcher') && !names.includes('project') && names.includes('assignee'));
});

test('the query carries the filter and the sort, nothing empty', () => {
    assert.deepEqual(queryFor({ type: ['bug'], created: { from: '-7d' } }, '-updated'), { type: ['bug'], created: { from: '-7d' }, sort: '-updated' });
    assert.deepEqual(queryFor({ q: 'x' }, null), { q: 'x' });
});

test('the export query writes arrays and ranges like the page URL', () => {
    const query = queryString({ type: ['bug', 'story'], created: { from: '-7d' }, overdue: false, q: 'a b', sort: '-updated', empty: '' });

    assert.equal(decodeURIComponent(query), 'type[]=bug&type[]=story&created[from]=-7d&overdue=false&q=a+b&sort=-updated');
});

test('the old Epic filter shows as a chip when present but is not offered in Add filter', () => {
    const options = { projects: [] } as unknown as FilterOptions;
    assert.deepEqual(activeFields({ epic: ['WEB-2'] }), ['epic']);
    assert.equal(def('epic')?.label, 'Epic (old name for Parent)');
    assert.equal(addable({}, options).some((d) => d.name === 'epic'), false);
});

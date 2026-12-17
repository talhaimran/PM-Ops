import assert from 'node:assert/strict';
import test from 'node:test';
import { sections } from './myIssuesGroups.ts';

const i = (key: string, o: object = {}) => ({ key, status: 'To Do', priority: 'high', ...o });

test('focus order is fixed and empty groups never appear', () => {
    const s = sections([i('W-1', { focus: 'to_do' }), i('W-2', { focus: 'waiting_on_you' })], 'focus');
    assert.deepEqual(s.map((x) => x.name), ['Waiting on you', 'To do']);
});

test('priority runs highest to lowest; project comes from the key; no sprint goes last', () => {
    assert.deepEqual(sections([i('W-1', { priority: 'low' }), i('W-2', { priority: 'highest' })], 'priority').map((x) => x.name), ['Highest', 'Low']);
    assert.deepEqual(sections([i('WEB-1'), i('OPS-2'), i('WEB-3')], 'project').map((x) => [x.name, x.issues.length]), [['WEB', 2], ['OPS', 1]]);
    assert.deepEqual(sections([i('W-1'), i('W-2', { sprint: 'Sprint 1' })], 'sprint').map((x) => x.name), ['Sprint 1', 'No sprint']);
});

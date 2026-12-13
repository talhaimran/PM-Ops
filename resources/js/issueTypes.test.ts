import assert from 'node:assert/strict';
import { test } from 'node:test';
import { defaultType } from './issueTypes.ts';

// As the shared prop sends them: highest level first, then by id.
const type = (name: string, key: string | null, level: number) => ({ name, key, level, icon: 'SquareCheck', color: 'slate' });
const all = [type('Initiative', 'initiative', 2), type('Epic', 'epic', 1), type('Story', 'story', 0), type('Task', 'task', 0), type('Bug', 'bug', 0)];

test('a new issue defaults to Task (9-R3)', () => {
    assert.equal(defaultType(all)?.name, 'Task');
});

test('without Task it is the first level 0 type, as the server picks, never Initiative (PR 93 review)', () => {
    assert.equal(defaultType(all.filter((t) => t.key !== 'task'))?.name, 'Story');
});

test('a child form offers one level only, so it takes the first of them; none offered is none', () => {
    assert.equal(defaultType([type('Epic', 'epic', 1)])?.name, 'Epic');
    assert.equal(defaultType([]), undefined);
});

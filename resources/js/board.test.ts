import assert from 'node:assert/strict';
import test from 'node:test';
import { cellKey, clearedQuery, dropAnnouncement, isCompact, moveQuestions, splitCell, wipNote, skipReason } from './board.ts';

test('a drop is announced as a move only once the server took it', () => {
    assert.equal(dropAnnouncement('WEB-20', 'In Progress', 2, 10, 'moved'), 'WEB-20 moved to In Progress, position 3 of 10');
    assert.equal(dropAnnouncement('WEB-20', 'In Progress', 2, 10, 'confirm'), 'WEB-20 not moved yet: confirm the move to In Progress.');
    assert.equal(dropAnnouncement('WEB-20', 'In Progress', 2, 10, 'kept'), 'WEB-20 not moved.');
});

test('cells pair a swimlane and a column; column names may hold slashes', () => {
    assert.equal(cellKey('epic:12', 'In Review'), 'epic:12/In Review');
    assert.deepEqual(splitCell(cellKey('none', 'QA / Review')), ['none', 'QA / Review']);
});

test('density: automatic goes compact above 12 cards; a chosen density always wins', () => {
    assert.equal(isCompact(null, 12), false);
    assert.equal(isCompact(null, 13), true);
    assert.equal(isCompact('comfortable', 40), false);
    assert.equal(isCompact('compact', 1), true);
});

test('WIP note: none without a limit, warning only when over', () => {
    assert.equal(wipNote(4, null), null);
    assert.deepEqual(wipNote(3, 3), { text: '3 / 3', over: false });
    assert.deepEqual(wipNote(4, 3), { text: '4 / 3', over: true });
});

test('a refused move asks about blocked links and WIP limits, and nothing else', () => {
    assert.deepEqual(moveQuestions({ wip_limit: 'In Review is at its limit (3 of 3). Move WEB-1 anyway?' }), ['In Review is at its limit (3 of 3). Move WEB-1 anyway?']);
    assert.deepEqual(moveQuestions({ confirm: 'WEB-1 is blocked.', wip_limit: 'At its limit.' }), ['WEB-1 is blocked.', 'At its limit.']);
    assert.deepEqual(moveQuestions({ status: 'Unknown status.' }), []);
});

test('the cleared link keeps the board filters and asks for cleared issues in the column statuses', () => {
    assert.deepEqual(clearedQuery({ assignee: ['ann@example.com'], status: ['Done', 'To Do'], sprint: ['current'] }, ['Done', 'Closed']), {
        assignee: ['ann@example.com'],
        status: ['Done', 'Closed'],
        sprint: ['current'],
        cleared: true,
    });
    assert.deepEqual(clearedQuery({}, ['Done']), { status: ['Done'], cleared: true });
});

test('a skipped issue is named once, whether or not the reason names it', () => {
    const archived = 'WEB is archived. Restore it to make changes.';
    assert.equal(skipReason({ key: 'WEB-3', reason: archived }), `WEB-3: ${archived}`);
    assert.equal(skipReason({ key: 'WEB-3', reason: "You can't edit WEB-3." }), "You can't edit WEB-3.");
    // WEB-36 in the reason doesn't name WEB-3.
    assert.equal(skipReason({ key: 'WEB-3', reason: 'WEB-36 is its parent.' }), 'WEB-3: WEB-36 is its parent.');
});

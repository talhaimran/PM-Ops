import assert from 'node:assert/strict';
import test from 'node:test';
import { type Cell, changed, dropAt, pack, place, step } from './dashboardGrid.ts';

const at = (cells: Cell[], id: number) => cells.find((c) => c.id === id)!;
const cell = (id: number, x: number, y: number, w = 1, h = 1): Cell => ({ id, x, y, w, h });

test('a free layout is left as it is, and gaps close upward', () => {
    assert.deepEqual(pack([cell(1, 0, 0), cell(2, 1, 0, 2, 2)]), [cell(1, 0, 0), cell(2, 1, 0, 2, 2)]);
    assert.equal(at(pack([cell(1, 0, 0), cell(2, 0, 5)]), 2).y, 1);
});

test('dropping onto another widget pushes it down, never over', () => {
    const next = place([cell(1, 0, 0, 1, 2), cell(2, 1, 0, 1, 2)], 2, { x: 0, y: 0 });
    assert.deepEqual([at(next, 2).x, at(next, 2).y], [0, 0]);
    assert.deepEqual([at(next, 1).x, at(next, 1).y], [0, 2]);
});

test('a widget past the right edge is pulled back inside; width and height stay in 1-3 and 1-4', () => {
    assert.equal(at(place([cell(1, 0, 0)], 1, { x: 9 }), 1).x, 2);
    const wide = place([cell(1, 2, 0)], 1, { w: 3 });
    assert.deepEqual([at(wide, 1).x, at(wide, 1).w], [0, 3]);
    assert.equal(at(place([cell(1, 0, 0)], 1, { h: 9 }), 1).h, 4);
});

test('resizing makes room by pushing the widget under it down', () => {
    const next = place([cell(1, 0, 0), cell(2, 0, 1)], 1, { h: 3 });
    assert.equal(at(next, 2).y, 3);
});

test('the menu steps move one cell, and refuse to leave the grid', () => {
    const cells = [cell(1, 0, 0), cell(2, 1, 0)];
    assert.equal(step(cells, 1, 'left'), null);
    assert.equal(step(cells, 1, 'up'), null);
    assert.equal(step(cells, 1, 'narrower'), null);
    assert.equal(step([cell(1, 2, 0)], 1, 'right'), null);
    assert.equal(step([cell(1, 2, 0)], 1, 'wider'), null);
    assert.equal(step([cell(1, 0, 0, 1, 4)], 1, 'taller'), null);
    const right = step(cells, 1, 'right')!;
    assert.deepEqual([at(right, 1).x, at(right, 1).y], [1, 0]);
    assert.equal(at(right, 2).y, 1);
    assert.equal(at(step(cells, 2, 'wider')!, 2).w, 2);
    assert.equal(at(step([cell(1, 0, 0), cell(2, 0, 1)], 2, 'up')!, 2).y, 0);
});

test('a drop rounds the pointer\'s offset to whole cells', () => {
    assert.deepEqual(dropAt(cell(1, 1, 2), 210, -150, 200, 140), { x: 2, y: 1 });
    assert.deepEqual(dropAt(cell(1, 1, 2), 40, 20, 200, 140), { x: 1, y: 2 });
});

test('changed sends the whole layout only when something moved', () => {
    const before = [cell(1, 0, 0), cell(2, 1, 0)];
    assert.equal(changed(before, [cell(1, 0, 0), cell(2, 1, 0)]), null);
    assert.deepEqual(changed(before, [cell(1, 0, 0), cell(2, 2, 0)]), [cell(1, 0, 0), cell(2, 2, 0)]);
});

test('a step on a widget the layout doesn\'t hold yet (just added) is refused, not thrown', () => {
    assert.equal(step([cell(1, 0, 0)], 99, 'right'), null);
    assert.equal(step([], 1, 'down'), null);
});

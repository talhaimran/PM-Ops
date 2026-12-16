import assert from 'node:assert/strict';
import test from 'node:test';
import { dragDates, dragGuard, nextUnit, range, spoken, ticks, unitStart, widthOf, xOf } from './timeline.ts';

test('date to x at each zoom, a bar covering its due day', () => {
    assert.equal(xOf('2026-12-16', '2026-12-14', 'weeks'), 56);
    assert.equal(xOf('2026-12-16', '2026-12-01', 'months'), 120);
    assert.equal(xOf('2026-12-16', '2026-10-01', 'quarters'), 228);
    assert.equal(widthOf('2026-12-01', '2026-12-01', 'weeks'), 28);
    assert.equal(widthOf('2026-12-01', '2026-12-10', 'months'), 80);
});

test('units start on Monday, the 1st and the quarter\'s first month, across year ends', () => {
    assert.equal(unitStart('2026-12-16', 'weeks'), '2026-12-14');
    assert.equal(unitStart('2026-12-14', 'weeks'), '2026-12-14');
    assert.equal(unitStart('2027-01-03', 'weeks'), '2026-12-28');
    assert.equal(unitStart('2026-12-16', 'months'), '2026-12-01');
    assert.equal(unitStart('2026-12-16', 'quarters'), '2026-10-01');
    assert.equal(nextUnit('2026-12-16', 'months'), '2027-01-01');
    assert.equal(nextUnit('2026-11-30', 'quarters'), '2027-01-01');
    assert.equal(nextUnit('2026-12-30', 'weeks'), '2027-01-04');
});

test('the range pads a unit each side of every date and today', () => {
    assert.deepEqual(range(['2026-12-05', null, '2027-01-20'], '2026-12-16', 'months'), { from: '2026-11-01', to: '2027-03-01' });
    assert.deepEqual(range([], '2026-12-16', 'weeks'), { from: '2026-12-07', to: '2026-12-28' });
});

test('ticks label weeks, months and quarters', () => {
    assert.deepEqual(ticks('2026-12-07', '2026-12-21', 'weeks'), [
        { label: '7 Dec', x: 0, width: 196 },
        { label: '14 Dec', x: 196, width: 196 },
    ]);
    assert.deepEqual(ticks('2026-11-01', '2027-01-01', 'months').map((t) => t.label), ['Nov 2026', 'Dec 2026']);
    assert.deepEqual(ticks('2026-10-01', '2027-04-01', 'quarters').map((t) => [t.label, t.width]), [['Q4 2026', 276], ['Q1 2027', 270]]);
});

test('a drag snaps to whole days; a resize never crosses the other end', () => {
    assert.deepEqual(dragDates('2026-12-01', '2026-12-10', 13, 'move', 'weeks'), { start: '2026-12-01', due: '2026-12-10' });
    assert.deepEqual(dragDates('2026-12-01', '2026-12-10', 15, 'move', 'weeks'), { start: '2026-12-02', due: '2026-12-11' });
    assert.deepEqual(dragDates('2026-12-01', '2026-12-10', -43, 'move', 'weeks'), { start: '2026-11-29', due: '2026-12-08' });
    assert.deepEqual(dragDates('2026-12-01', '2026-12-10', 30, 'end', 'months'), { start: '2026-12-01', due: '2026-12-14' });
    assert.deepEqual(dragDates('2026-12-01', '2026-12-10', 300, 'start', 'weeks'), { start: '2026-12-10', due: '2026-12-10' });
    assert.deepEqual(dragDates('2026-12-01', '2026-12-10', -1000, 'end', 'quarters'), { start: '2026-12-01', due: '2026-12-01' });
});

test('bars are spoken as dates', () => {
    assert.equal(spoken('2026-11-03', '2026-12-12'), '3 Nov to 12 Dec');
    assert.equal(spoken('2026-12-12', '2026-12-12'), '12 Dec');
});

test('a click ends a drag once; a later click, Enter, or a press on a bar that can\'t move opens the drawer', () => {
    const g = dragGuard();
    g.press();
    g.move(2);
    assert.equal(g.moved(), false);
    assert.equal(g.click(), false);

    g.press();
    g.move(40);
    assert.equal(g.moved(), true);
    assert.equal(g.click(), true);
    // Enter on any bar after the drag.
    assert.equal(g.click(), false);

    g.press();
    g.move(40);
    // A press on another project's bar (not draggable) still starts clean.
    g.press();
    assert.equal(g.click(), false);
});

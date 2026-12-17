import assert from 'node:assert/strict';
import test from 'node:test';
import { barBox, datesToSave, dragDates, dragGuard, isEmpty, nextUnit, range, spoken, ticks, unitStart, widthOf, xOf } from './timeline.ts';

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

test('one far-off date is clamped to five years from today', () => {
    const r = range(['2206-12-01', '2026-12-01', '0026-01-01'], '2026-12-16', 'weeks');
    assert.ok(r.from >= '2021-11-01' && r.from <= '2021-12-31', r.from);
    assert.ok(r.to >= '2031-12-01' && r.to <= '2032-01-31', r.to);
    assert.ok(ticks(r.from, r.to, 'weeks').length < 600);
});

test('a bar outside the range sits clipped at the edge, still clickable', () => {
    const lane = xOf('2027-01-01', '2026-11-01', 'months'); // 488
    assert.deepEqual(barBox('2206-12-01', '2206-12-20', '2026-11-01', lane, 'months'), { left: lane - 24, width: 24, inner: 24, span: 2, handles: false });
    assert.equal(barBox('2020-01-01', '2026-11-10', '2026-11-01', lane, 'months').left, 0);
    assert.equal(barBox('2020-01-01', '2026-11-10', '2026-11-01', lane, 'months').span, 80);
});

test('a one-day bar gets a 24px button around its exact span and no handles; a wide bar gets handles', () => {
    assert.deepEqual(barBox('2026-12-10', '2026-12-10', '2026-12-01', 400, 'months'), { left: 64, width: 24, inner: 8, span: 8, handles: false });
    assert.deepEqual(barBox('2026-12-01', '2026-12-04', '2026-12-01', 400, 'months'), { left: 0, width: 32, inner: 0, span: 32, handles: true });
});

test('a due-only bar stays due-only, a start-only bar start-only; dragging the other edge sets that date', () => {
    const d = { start: '2026-12-12', due: '2026-12-12' };
    assert.deepEqual(datesToSave('due', 'move', d), { due_date: '2026-12-12' });
    assert.deepEqual(datesToSave('due', 'end', d), { due_date: '2026-12-12' });
    assert.deepEqual(datesToSave('due', 'start', d), { start_date: '2026-12-12', due_date: '2026-12-12' });
    assert.deepEqual(datesToSave('start', 'move', d), { start_date: '2026-12-12' });
    assert.deepEqual(datesToSave('start', 'start', d), { start_date: '2026-12-12' });
    assert.deepEqual(datesToSave('start', 'end', d), { start_date: '2026-12-12', due_date: '2026-12-12' });
    assert.deepEqual(datesToSave('both', 'end', d), { start_date: '2026-12-12', due_date: '2026-12-12' });
    assert.deepEqual(datesToSave(null, 'move', d), { start_date: '2026-12-12', due_date: '2026-12-12' });
    // The edge that stands in for the missing date moves the one-day bar, earlier too.
    assert.deepEqual(dragDates('2026-12-12', '2026-12-12', -16, 'end', 'months', 'due'), { start: '2026-12-10', due: '2026-12-10' });
    assert.deepEqual(dragDates('2026-12-12', '2026-12-12', 16, 'start', 'months', 'start'), { start: '2026-12-14', due: '2026-12-14' });
});

test('a timeline with only dated releases is not empty, so its markers show', () => {
    assert.equal(isEmpty({ rows: [], unscheduled: [], releases: [] }), true);
    assert.equal(isEmpty({ rows: [], unscheduled: [], releases: [{ date: '2027-01-15' }] }), false);
    assert.equal(isEmpty({ rows: [{}], unscheduled: [], releases: [] }), false);
    assert.equal(isEmpty({ rows: [], unscheduled: [{}], releases: [] }), false);
});

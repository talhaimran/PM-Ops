import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dueRange, rollupText, unitLabel } from './rollup.ts';

const rollup = (over = {}) => ({ children: 8, done: 3, percent: 37, points: { total: 21, done: 13 }, estimate: { unit: 'points' as const, total: 21, done: 13 }, due: { earliest: '2026-03-04', latest: '2026-03-19' }, ...over });

test('the rollup line: done, points and the due range', () => {
    assert.equal(rollupText(rollup()), '3 of 8 done · 13 of 21 pts · due 4–19 Mar');
});

test('no points and no dates are left out', () => {
    assert.equal(rollupText(rollup({ estimate: { unit: 'points', total: 0, done: 0 }, due: { earliest: null, latest: null } })), '3 of 8 done');
});

test('due ranges across months, years and a single day', () => {
    assert.equal(dueRange('2026-03-04', '2026-04-19'), '4 Mar–19 Apr');
    assert.equal(dueRange('2026-12-04', '2027-01-19'), '4 Dec 2026–19 Jan 2027');
    assert.equal(dueRange('2026-03-04', '2026-03-04'), '4 Mar');
    assert.equal(dueRange('2026-03-04', null), '4 Mar');
});

test('fractional points keep one decimal', () => {
    assert.equal(rollupText(rollup({ estimate: { unit: 'points', total: 2.5, done: 0.5 } })), '3 of 8 done · 0.5 of 2.5 pts · due 4–19 Mar');
});

test('hours: the rollup and labels use the unit', () => {
    assert.equal(rollupText(rollup({ estimate: { unit: 'hours', total: 6.5, done: 2 }, due: { earliest: null, latest: null } })), '3 of 8 done · 2 of 6.5 h');
    assert.equal(unitLabel(1, 'points'), '1 pt');
    assert.equal(unitLabel(13, 'points'), '13 pts');
});

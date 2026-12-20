import assert from 'node:assert/strict';
import { test } from 'node:test';
import { defaultsFor, displayValue, NUMBER_RULE, numberProblem, splitByValue, templateFor } from './customFields.ts';
import type { FieldDef } from '@/types';

const def = (over: Partial<FieldDef>): FieldDef => ({ key: 'k', name: 'Score', type: 'number', help: null, options: [], catalog: false, required: false, default: null, on_card: false, ...over });

test('numberProblem follows the server rule: 15 digits, 4 after the point, zeros at the ends do not count', () => {
    assert.equal(numberProblem('Score', ''), null);
    assert.equal(numberProblem('Score', ' 12.5 '), null);
    assert.equal(numberProblem('Score', '-0012.5000'), null);
    assert.equal(numberProblem('Score', '999999999999999'), null);
    assert.equal(numberProblem('Score', '12345678901.2345'), null);
    assert.equal(numberProblem('Score', '1.23456'), `Score takes a number with ${NUMBER_RULE}.`);
    assert.equal(numberProblem('Score', '1234567890123456'), `Score takes a number with ${NUMBER_RULE}.`);
    assert.equal(numberProblem('Score', '123456789012.3456'), `Score takes a number with ${NUMBER_RULE}.`);
    for (const bad of ['12abc', '1e5', '.5', '5.', '--1', '1,5']) assert.notEqual(numberProblem('Score', bad), null, bad);
});

test('displayValue reads each kind and is empty for none', () => {
    assert.equal(displayValue(def({ type: 'select' }), 'S1'), 'S1');
    assert.equal(displayValue(def({ type: 'multi_select' }), ['Chrome', 'Safari']), 'Chrome, Safari');
    assert.equal(displayValue(def({ type: 'user' }), { name: 'Sam', email: 's@x.test' }), 'Sam');
    assert.equal(displayValue(def({ type: 'checkbox' }), true), 'Yes');
    assert.equal(displayValue(def({ type: 'number' }), 0), '0');
    for (const none of [null, undefined, '', [], false]) assert.equal(displayValue(def({}), none), '');
});

test('templateFor fills a blank description or one that is still another template, and keeps what a person wrote', () => {
    const bug = '## Steps\n\n1. ';
    const story = '## As a';
    assert.equal(templateFor('', [bug, story], bug), bug);
    assert.equal(templateFor('  \n', [bug, story], bug), bug);
    assert.equal(templateFor(story, [bug, story], bug), bug);
    assert.equal(templateFor(bug, [bug, story], null), '');
    assert.equal(templateFor('My own text', [bug, story], bug), 'My own text');
    assert.equal(templateFor('My own text', [null], null), 'My own text');
});

test('defaultsFor and splitByValue', () => {
    const a = def({ key: 'a', default: 'S2' });
    const b = def({ key: 'b' });
    const c = def({ key: 'c', default: [] });
    assert.deepEqual(defaultsFor([a, b, c]), { a: 'S2' });
    const s = splitByValue([a, b, c], { a: 'S1', c: [] });
    assert.deepEqual([s.filled.map((f) => f.key), s.empty.map((f) => f.key)], [['a'], ['b', 'c']]);
});

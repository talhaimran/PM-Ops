import assert from 'node:assert/strict';
import { test } from 'node:test';
import { defaultsFor, displayValue, linkable, NUMBER_RULE, numberProblem, removalText, sameValue, splitByValue, keepValues, templateFor } from './customFields.ts';
import type { FieldDef } from '@/types';

const def = (over: Partial<FieldDef>): FieldDef => ({ key: 'k', name: 'Score', type: 'number', help: null, options: [], catalog: false, required: false, default: null, on_card: false, fits_on_card: false, takes_default: false, ...over });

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

test('removalText counts what the type keeps (11-R9) and reads right for one, many and none', () => {
    assert.equal(removalText('Bug', 'Severity', 34), '34 Bug issues have a Severity; it is kept and comes back if you add the field again.');
    assert.equal(removalText('Bug', 'Severity', 1), '1 Bug issue has a Severity; it is kept and comes back if you add the field again.');
    assert.equal(removalText('Bug', 'Severity', 0), 'No Bug issue you can see has a Severity yet.');
});

test('sameValue: a blur saves only when the value differs from what the page holds', () => {
    assert.equal(sameValue('sam@x.test', { name: 'Sam', email: 'sam@x.test' }), true);
    assert.equal(sameValue('al@x.test', { name: 'Sam', email: 'sam@x.test' }), false);
    assert.equal(sameValue(['A', 'B'], ['A', 'B']), true);
    assert.equal(sameValue(['B', 'A'], ['A', 'B']), false);
    assert.equal(sameValue('8', 8), true);
    assert.equal(sameValue('9', 8), false);
    assert.equal(sameValue(null, undefined), true);
    assert.equal(sameValue('', null), true);
    assert.equal(sameValue(null, true), false);
    assert.equal(sameValue(true, true), true);
    assert.equal(sameValue('x', null), false);
});

test('keepValues carries typed values over to a type that has the same fields and takes the new defaults for the rest', () => {
    const sev = def({ key: 'severity', default: 'S2' });
    const env = def({ key: 'environment', default: 'Production' });
    assert.deepEqual(keepValues({ severity: 'S1', root: 'x' }, [sev, env]), { severity: 'S1', environment: 'Production' });
    assert.deepEqual(keepValues({ severity: null }, [sev]), { severity: 'S2' });
    assert.deepEqual(keepValues({}, []), {});
});

test('linkable only for http(s) url values', () => {
    assert.equal(linkable(def({ type: 'url' }), 'https://x.test/a'), true);
    assert.equal(linkable(def({ type: 'url' }), 'javascript:alert(1)'), false);
    assert.equal(linkable(def({ type: 'short_text' }), 'https://x.test'), false);
});

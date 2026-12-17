import assert from 'node:assert/strict';
import test from 'node:test';
import { slicePaths } from './pie.ts';

test('one slice is the whole circle: no path, a circle is drawn instead', () => {
    assert.deepEqual(slicePaths([{ count: 7 }]), [{ count: 7, d: null }]);
});

test('two equal slices are two half circles (neither takes the large arc)', () => {
    const [a, b] = slicePaths([{ count: 2 }, { count: 2 }]);
    assert.equal(a.d, 'M60 60 L60 10 A50 50 0 0 1 60 110 Z');
    assert.equal(b.d, 'M60 60 L60 110 A50 50 0 0 1 60 10 Z');
});

test('a zero slice is left out and the rest still fill the circle; a slice over half takes the large arc', () => {
    const rows = slicePaths([{ count: 0 }, { count: 3 }, { count: 1 }]);
    assert.equal(rows.length, 2);
    assert.match(rows[0].d!, / 0 1 1 /);
    assert.match(rows[1].d!, / 0 0 1 /);
});

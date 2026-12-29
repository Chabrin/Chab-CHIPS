import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../public/assets/js/performance-review.js', import.meta.url), 'utf8');
const root = {};
vm.runInNewContext(source, { window: root });
const share = root.PerformanceReview.shareWeights;
const sum = (list) => Math.round(list.reduce((a, b) => a + b, 0) * 100) / 100;

test('weights are shared out in proportion and always add up to the total exactly', () => {
    assert.deepEqual(share([30, 20, 10, 15, 10, 10, 5], 90), [27, 18, 9, 13.5, 9, 9, 4.5]);
    assert.equal(sum(share([30, 20, 10, 15, 10, 10, 5], 90)), 90);
    // Thirds never leave 99.99 or 100.01
    const thirds = share([1, 1, 1], 100);
    assert.equal(sum(thirds), 100);
    assert.deepEqual([...thirds].sort(), [33.33, 33.33, 33.34]);
});

test('adding one criterion of 10 to a set of 100 shrinks the others to 90 between them', () => {
    const others = share([40, 30, 20, 10], 90);
    assert.equal(sum(others), 90);
    assert.deepEqual(others, [36, 27, 18, 9]);
});

test('a set that is too heavy is brought down to the total, and one that is too light is brought up', () => {
    assert.equal(sum(share([60, 60, 30], 100)), 100);
    assert.equal(sum(share([10, 10], 100)), 100);
    assert.deepEqual(share([10, 10], 100), [50, 50]);
});

test('nobody is shrunk to nothing, and zero weights share equally', () => {
    const tiny = share([1000, 1, 1], 100);
    assert.equal(sum(tiny), 100);
    assert.ok(tiny.every((weight) => weight >= 0.01));
    assert.deepEqual(share([0, 0], 100), [50, 50]);
});

test('nothing in, nothing out', () => {
    assert.equal(share([], 100).length, 0);
    assert.equal(share(null, 100).length, 0);
});

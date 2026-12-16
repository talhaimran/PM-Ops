import assert from 'node:assert/strict';
import { test } from 'node:test';
import { exportName, svgDocument } from './chartExport.ts';

test('the file name carries the project, report and UTC date', () => {
    assert.equal(exportName('WEB', 'burndown', 'png', new Date('2026-12-16T23:30:00Z')), 'pmops-WEB-burndown-2026-12-16.png');
    assert.equal(exportName('WEB', 'cumulative_flow', 'svg', new Date('2026-01-02T00:00:00Z')), 'pmops-WEB-cumulative_flow-2026-01-02.svg');
});

test('the SVG document is standalone: namespace, size, background first, then the chart', () => {
    const doc = svgDocument('<g id="chart"/>', 480, 300, 'rgb(255, 255, 255)');
    assert.ok(doc.startsWith('<svg xmlns="http://www.w3.org/2000/svg" width="480" height="300" viewBox="0 0 480 300">'));
    assert.ok(doc.includes('<rect width="480" height="300" fill="rgb(255, 255, 255)"/><g id="chart"/>'));
    assert.ok(doc.endsWith('</svg>'));
});

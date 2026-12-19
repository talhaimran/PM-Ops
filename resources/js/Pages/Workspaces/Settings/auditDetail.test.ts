import assert from 'node:assert/strict';
import test from 'node:test';
import { detail } from './auditDetail.ts';

test('a description-only version edit says the description changed, without the text', () => {
    assert.equal(detail({ project: 'WEB', name: '1.1', before: [], after: [], description_changed: true }), 'description changed');
});

test('a description change is listed after the field changes', () => {
    assert.equal(
        detail({ before: { name: '1.1' }, after: { name: '1.2' }, description_changed: true }),
        'name: 1.1 → 1.2; description changed',
    );
});

test('field changes alone are unchanged', () => {
    assert.equal(detail({ before: { release_date: null }, after: { release_date: '2027-01-01' } }), 'release date: null → 2027-01-01');
    assert.equal(detail({ from: 'member', to: 'admin' }), 'member → admin');
    assert.equal(detail({ before: 'Acme', after: 'Acme Co' }), 'Acme → Acme Co');
    assert.equal(detail({ reason: 'Abuse report' }), 'Abuse report');
    assert.equal(detail(null), null);
});

test('step 11: lists read as lists (a type\'s fields, a field\'s options); a template edit says so without the text', () => {
    assert.equal(
        detail({ before: { fields: ['Severity', 'Environment'] }, after: { fields: ['Severity (required)'] } }),
        'fields: Severity, Environment → Severity (required)',
    );
    assert.equal(detail({ before: { options: ['S1'] }, after: { options: [] } }), 'options: S1 → none');
    assert.equal(detail({ template_changed: true }), 'description template changed');
});

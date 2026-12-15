import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const context = vm.createContext({});
vm.runInContext(readFileSync(new URL('../../blocks/dashboard/sections.js', import.meta.url), 'utf8'), context);
const {merge, update, move} = context.fchubCustomerPortalSections;
const plain = value => JSON.parse(JSON.stringify(value));

test('merge preserves absent records, extra fields and saved order; new keys append visible', () => {
    const saved = [{key: 'addon', label: 'Keep', visible: false, extension: 7}, {key: 'orders', label: ''}];
    const catalogue = [{key: 'dashboard', label: 'Dashboard'}, {key: 'orders', label: 'Orders'}];
    assert.deepEqual(plain(merge(saved, catalogue)), [...saved, {key: 'dashboard', visible: true}]);
    assert.deepEqual(saved, [{key: 'addon', label: 'Keep', visible: false, extension: 7}, {key: 'orders', label: ''}]);
    assert.equal(Object.isFrozen(context.fchubCustomerPortalSections), true);
});

test('label and visibility edits preserve complete records and blank restores the default', () => {
    const rows = [{key: 'addon', label: 'Keep', visible: false, extension: {enabled: true}}, {key: 'orders', visible: true}];
    const edited = update(rows, 'addon', {label: '', visible: true});
    assert.deepEqual(plain(edited), [{...rows[0], label: '', visible: true}, rows[1]]);
    assert.equal(rows[0].label, 'Keep');
    assert.deepEqual(plain(update(rows, 'missing', {visible: false})), rows);
});

test('move preserves complete unknown records, rejects invalid indices and never mutates input', () => {
    const rows = [{key: 'orders', extra: 1}, {key: 'addon', visible: false, extra: 2}, {key: 'dashboard'}];
    assert.deepEqual(plain(move(rows, 1, 0)), [rows[1], rows[0], rows[2]]);
    for (const [from, to] of [[-1, 0], [0, 3], [NaN, 1], ['0', 1], [0.5, 1], [0, Infinity]]) {
        assert.deepEqual(plain(move(rows, from, to)), rows);
    }
    assert.deepEqual(rows.map(row => row.key), ['orders', 'addon', 'dashboard']);
});

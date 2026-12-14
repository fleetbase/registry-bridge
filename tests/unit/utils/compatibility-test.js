import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import compatibilityVerdict, { extensionParams } from '@fleetbase/registry-bridge-engine/utils/compatibility';

const fleetOps = { package: '@fleetbase/fleetops-engine', name: 'Fleet-Ops', range: '>=0.7' };
const record = (compatibility) => ({ meta: { compatibility: { requires: { console: null, api: null, extensions: [] }, current: {}, missing: [], mismatched: [], ...compatibility } } });

module('Unit | Utility | compatibility', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.intl = this.owner.lookup('service:intl');
    });

    test('a missing extension is named, with the range it needs', function (assert) {
        const detail = compatibilityVerdict(
            this.intl,
            record({
                verdict: 'unavailable',
                reason: 'missing_extension',
                missing: [fleetOps],
                requires: { console: null, api: null, extensions: [{ ...fleetOps, installed: null, fit: 'missing' }] },
            })
        );

        assert.strictEqual(detail.label, 'Not available here');
        assert.strictEqual(detail.reason, "This extension needs Fleet-Ops (>=0.7), which isn't installed on this Fleetbase. Install it first.");
        assert.deepEqual(detail.technical, ['Needs Fleet-Ops >=0.7; not installed here']);
    });

    test('an extension that is too old needs its own update, not a Fleetbase update', function (assert) {
        const old = { ...fleetOps, installed: '0.6.4', fit: 'older' };
        const detail = compatibilityVerdict(
            this.intl,
            record({ verdict: 'needs_update', reason: 'extension_too_old', mismatched: [old], requires: { console: null, api: null, extensions: [old] } })
        );

        assert.strictEqual(detail.label, 'Needs an update of Fleet-Ops first');
        assert.strictEqual(detail.reason, 'This extension needs Fleet-Ops >=0.7, and this Fleetbase has 0.6.4. Ask your administrator to update Fleet-Ops, then install it.');
        assert.notOk(detail.label.includes('Fleetbase update'));
        assert.deepEqual(detail.technical, ['Needs Fleet-Ops >=0.7; this instance has 0.6.4']);
    });

    test('an extension that is too new is named with the version installed', function (assert) {
        const newer = { ...fleetOps, range: '^0.6', installed: '0.7.1', fit: 'newer' };
        const detail = compatibilityVerdict(
            this.intl,
            record({ verdict: 'unavailable', reason: 'extension_too_new', mismatched: [newer], requires: { console: null, api: null, extensions: [newer] } })
        );

        assert.strictEqual(detail.reason, "This extension works with Fleet-Ops ^0.6, and this Fleetbase has 0.7.1. It hasn't been updated for that version yet.");
    });

    test('an older API that names no extension falls back to the verdict sentence', function (assert) {
        const detail = compatibilityVerdict(this.intl, record({ verdict: 'needs_update', reason: 'extension_too_old' }));

        assert.strictEqual(detail.reason, 'Fleetbase needs an update before this extension can be installed.');
        assert.strictEqual(detail.label, 'Needs a Fleetbase update first');
    });

    test('extensionParams joins several extensions', function (assert) {
        const params = extensionParams({ missing: [fleetOps, { package: '@acme/x-engine', name: 'X', range: '^1.0' }] }, 'missing_extension');

        assert.deepEqual(params, { name: 'Fleet-Ops, X', range: '>=0.7, ^1.0', installed: '?, ?', count: 2 });
        assert.strictEqual(extensionParams({}, 'ok').count, 0);
    });
});

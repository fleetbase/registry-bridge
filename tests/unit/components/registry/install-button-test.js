import { module, test } from 'qunit';
import InstallButton from '@fleetbase/registry-bridge-engine/components/registry/install-button';

/** The button's `isPrimary` for a given state and args, without rendering it. */
function primary(state, args = {}) {
    const self = Object.create(InstallButton.prototype, {
        args: { value: args },
        state: { value: state },
    });
    return self.isPrimary;
}

module('Unit | Component | registry/install-button', function () {
    test('Open is quiet by default, and primary where it is the main action (the extension sheet)', function (assert) {
        assert.false(primary({ kind: 'open', primary: false }), 'a card or a library row');
        assert.true(primary({ kind: 'open', primary: false }, { openPrimary: true }), 'the sheet header');
    });

    test('@openPrimary only lifts Open: a disabled or blocked state stays secondary', function (assert) {
        assert.false(primary({ kind: 'unavailable', primary: false, disabled: true }, { openPrimary: true }));
        assert.false(primary({ kind: 'blocked', primary: false, disabled: true }, { openPrimary: true }));
    });

    test('a primary state is primary either way', function (assert) {
        assert.true(primary({ kind: 'get', primary: true }));
        assert.true(primary({ kind: 'update', primary: true }, { openPrimary: true }));
    });
});

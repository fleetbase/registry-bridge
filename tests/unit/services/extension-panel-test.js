import { module, test } from 'qunit';
import { setupTest, StubFetchService } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { PANEL_PARAM, setUrlParam } from '@fleetbase/registry-bridge-engine/services/extension-panel';

class HostRouterStub extends Service {
    transitions = [];
    currentRouteName = 'console.extensions.explore.index';
    async transitionTo(...args) {
        this.transitions.push(args);
        this.currentRouteName = args[0];
    }
}

const param = () => new URL(window.location.href).searchParams.get(PANEL_PARAM);

module('Unit | Service | extension-panel', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetchService);
        this.owner.register('service:host-router', HostRouterStub);
        this.panel = this.owner.lookup('service:extension-panel');
        this.router = this.owner.lookup('service:host-router');
        this.fetch = this.owner.lookup('service:fetch');
    });

    hooks.afterEach(function () {
        setUrlParam(PANEL_PARAM, null);
    });

    test('in the store an extension opens as the sheet, then shows the full listing; close takes it away', async function (assert) {
        this.fetch.responses['registry-extensions/ext_1'] = { id: 'ext_1', public_id: 'ext_1', name: 'Pallet', description: 'Warehouses' };

        await this.panel.open({ id: 'ext_1', public_id: 'ext_1', name: 'Pallet' });
        assert.deepEqual(this.router.transitions, [], 'no page change');
        assert.true(this.panel.isOpen);
        assert.strictEqual(param(), 'ext_1', 'the address keeps the sheet');

        await new Promise((resolve) => setTimeout(resolve, 0));
        assert.strictEqual(this.panel.current.description, 'Warehouses');

        this.panel.close();
        assert.false(this.panel.isOpen);
        assert.strictEqual(param(), null);
        assert.strictEqual(await this.panel.open(null), null);
    });

    test('outside the store an extension opens over Discover; on its page it opens as the page', async function (assert) {
        this.fetch.responses['registry-extensions/ext_1'] = { id: 'ext_1', public_id: 'ext_1', name: 'Pallet' };
        this.router.currentRouteName = 'console.fleet-ops.home';
        await this.panel.open({ id: 'ext_1', public_id: 'ext_1', name: 'Pallet' });
        assert.deepEqual(this.router.transitions, [['console.extensions.explore.index']]);
        assert.true(this.panel.isOpen);

        this.router.currentRouteName = 'console.extensions.extension';
        await this.panel.open({ id: 'ext_2', public_id: 'ext_2', name: 'Ledger' });
        assert.deepEqual(this.router.transitions[1], ['console.extensions.extension', 'ext_2']);
        assert.false(this.panel.isOpen);
    });

    test('openById loads the record once and opens it; a failure opens nothing', async function (assert) {
        this.fetch.responses['registry-extensions/ext_2'] = { id: 'ext_2', public_id: 'ext_2', name: 'Loconav' };

        const extension = await this.panel.openById('ext_2');
        assert.strictEqual(extension.name, 'Loconav');
        assert.strictEqual(this.panel.current.name, 'Loconav');
        assert.strictEqual(this.fetch.calls.filter((call) => call.path === 'registry-extensions/ext_2').length, 1);

        this.fetch.responses['registry-extensions/ext_3'] = new Error('Extension not found.');
        assert.strictEqual(await this.panel.openById('ext_3'), null);
        assert.strictEqual(await this.panel.openById(null), null);
    });

    test('reload refreshes the open sheet after a purchase, and keeps the record when it fails', async function (assert) {
        this.fetch.responses['registry-extensions/ext_1'] = { id: 'ext_1', public_id: 'ext_1', name: 'Pallet' };
        assert.strictEqual(await this.panel.reload(), null, 'nothing opened yet');
        await this.panel.openById('ext_1');

        this.fetch.responses['registry-extensions/ext_1'] = { id: 'ext_1', public_id: 'ext_1', name: 'Pallet', is_purchased: true };
        await this.panel.reload();
        assert.true(this.panel.current.is_purchased);

        this.fetch.responses['registry-extensions/ext_1'] = new Error('down');
        const kept = await this.panel.reload();
        assert.true(kept.is_purchased);
    });
});

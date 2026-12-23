import { module, test } from 'qunit';
import { setupTest, StubFetchService } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { matchesQuery } from '@fleetbase/registry-bridge-engine/services/library';

class AbilitiesStub extends Service {
    denied = [];
    can(permission) {
        return !this.denied.includes(permission);
    }
}

class ContextStub extends Service {
    countLoads = 0;
    counts = { installed: 3, updates: 1, purchased: 2 };
    countOf(key) {
        return this.counts[key] ?? 0;
    }
    loadCounts() {
        this.countLoads++;
    }
}

class SubscriptionsStub extends Service {
    canManage = true;
}

const subscribed = { id: 'ext_3', name: 'Registry Demo Pro', meta: { licence: { status: 'active' }, subscription: { id: 'sub_1', status: 'active', interval: 'month', amount: 4900 } } };

module('Unit | Service | library', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetchService);
        this.owner.register('service:abilities', AbilitiesStub);
        this.owner.register('service:registry-context', ContextStub);
        this.owner.register('service:extension-subscriptions', SubscriptionsStub);
        this.fetch = this.owner.lookup('service:fetch');
        this.library = this.owner.lookup('service:library');
    });

    test('search matches name, publisher, category and slug', function (assert) {
        const extension = { name: 'Flespi Connector', publisher_name: 'Fleetbase', category_name: 'Telematics', slug: 'flespi' };
        assert.true(matchesQuery(extension, ''));
        assert.true(matchesQuery(extension, 'flespi'));
        assert.true(matchesQuery(extension, 'TELEMATICS'));
        assert.false(matchesQuery(extension, 'warehouse'));
    });

    test('All lists each extension once, the bought one keeping its licence; the views count and search the same lists', async function (assert) {
        this.fetch.responses['registry-extensions/installed'] = [
            { id: 'ext_1', name: 'LocoNav' },
            { id: 'ext_2', name: 'Ledger', update_available: true },
            { id: 'ext_4', name: 'Pallet', meta: { licence: { status: 'active' } } },
        ];
        this.fetch.responses['registry-extensions/purchased'] = [
            { id: 'ext_2', name: 'Ledger', meta: { licence: { status: 'active' } } },
            subscribed,
            { id: 'ext_4', name: 'Pallet', meta: {} },
        ];

        assert.strictEqual(this.library.countOf('installed'), 3, 'the registry counts before the lists load');
        assert.strictEqual(this.library.countOf('all'), null);

        await this.library.load.perform();
        assert.deepEqual(
            this.library.all.map((extension) => extension.id),
            ['ext_1', 'ext_2', 'ext_4', 'ext_3']
        );
        assert.ok(this.library.all[1].meta.licence, 'the installed record without its licence takes the bought one');
        assert.strictEqual(this.library.all[2].meta.licence.status, 'active', 'an installed record with its licence stays');
        assert.deepEqual(
            ['all', 'installed', 'updates', 'purchased'].map((view) => this.library.countOf(view)),
            [4, 3, 1, 3]
        );
        assert.strictEqual(this.owner.lookup('service:registry-context').countLoads, 1);

        this.library.setQuery('ledger');
        assert.deepEqual(
            this.library.rowsOf('all').map((extension) => extension.id),
            ['ext_2']
        );
        assert.strictEqual(this.library.rowsOf('updates').length, 1);
        assert.strictEqual(this.library.rowsOf('installed').length, 1);
        assert.strictEqual(this.library.rowsOf('purchased').length, 1);
        this.library.setQuery(null);
        assert.strictEqual(this.library.query, '');

        assert.true(this.library.canManageBilling, 'a subscription to manage');
        this.owner.lookup('service:extension-subscriptions').canManage = false;
        assert.false(this.library.canManageBilling);
    });

    test('a list the user may not see is not asked for, and a failed load keeps the error', async function (assert) {
        this.owner.lookup('service:abilities').denied = ['registry-bridge list extension-purchase'];
        this.fetch.responses['registry-extensions/installed'] = null;

        await this.library.load.perform();
        assert.deepEqual(
            this.fetch.calls.map((call) => call.path),
            ['registry-extensions/installed']
        );
        assert.deepEqual(this.library.purchased, []);
        assert.deepEqual(this.library.installed, []);
        assert.false(this.library.canManageBilling);

        this.fetch.responses['registry-extensions/installed'] = new Error('503');
        await this.library.load.perform();
        assert.strictEqual(this.library.error.message, '503');
    });
});

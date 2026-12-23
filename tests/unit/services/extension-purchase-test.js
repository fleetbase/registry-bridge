import { module, test } from 'qunit';
import { setupTest, CurrentUserStub, NotificationsStub, StubFetchService } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { HANDOFF_STORAGE_KEY, checkoutReturnUrl } from '@fleetbase/registry-bridge-engine/services/extension-purchase';

class UrlSearchParamsStub extends Service {
    params = {};
    get(name) {
        return this.params[name] ?? null;
    }
}

class PanelStub extends Service {
    opened = [];
    current = null;
    async open(extension) {
        this.opened.push(extension.id);
        this.current = extension;
        return extension;
    }
    reloads = 0;
    async openById(id) {
        this.opened.push(id);
        return { id, public_id: id, name: 'Acme Route Planner' };
    }
    async reload() {
        this.reloads++;
        return { id: 'ext_1', public_id: 'ext_1', name: 'Acme Route Planner', is_purchased: true };
    }
}

class ContextStub extends Service {
    countLoads = 0;
    organizationName = 'Registry Demo Buyer';
    async load() {}
    loadCounts() {
        this.countLoads++;
    }
}

// The hand-off as the bridge describes it (ServiceCheckout::describe) for the recorded `complete` response
const COMPLETED = {
    status: 'completed',
    service_status: 'complete',
    handoff: 'chk_3tampcinhk',
    extension: { id: 'ext_qo76q0el02', slug: 'acme-route-planner', name: 'Acme Route Planner' },
    purchase: { id: 'pur_rqcusnwvoh', amount_total: 3190, currency: 'USD', receipt_url: 'https://pay.stripe.com/receipts/payment/bridge_test' },
    receipt_url: 'https://pay.stripe.com/receipts/payment/bridge_test',
    amount: 2900,
    currency: 'USD',
};

module('Unit | Service | extension-purchase', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:current-user', CurrentUserStub);
        this.owner.register('service:fetch', StubFetchService);
        this.owner.register('service:url-search-params', UrlSearchParamsStub);
        this.owner.register('service:extension-panel', PanelStub);
        this.owner.register('service:registry-context', ContextStub);
        this.service = this.owner.lookup('service:extension-purchase');
        this.service.pollInterval = 1;
        this.service.schedule = (fn) => setTimeout(fn, 0);
        this.redirects = [];
        this.service.redirect = (url) => this.redirects.push(url);
        this.fetch = this.owner.lookup('service:fetch');
        this.params = this.owner.lookup('service:url-search-params').params;
        window.sessionStorage.removeItem(HANDOFF_STORAGE_KEY);
    });

    hooks.afterEach(function () {
        window.sessionStorage.removeItem(HANDOFF_STORAGE_KEY);
    });

    test('the return URL keeps the page and adds the panel extension and a return marker', function (assert) {
        const url = new URL(checkoutReturnUrl('https://fleet.example.test/extensions/telematics?pricing=paid&handoff=old&cancelled=1', 'ext_1'));

        assert.strictEqual(url.pathname, '/extensions/telematics');
        assert.strictEqual(url.searchParams.get('pricing'), 'paid');
        assert.strictEqual(url.searchParams.get('extension_id'), 'ext_1');
        assert.strictEqual(url.searchParams.get('purchase_return'), '1');
        assert.strictEqual(url.searchParams.get('handoff'), null, 'a stale hand-off is dropped');
        assert.strictEqual(url.searchParams.get('cancelled'), null);
    });

    test('a purchase starts a hosted checkout with return and cancel URLs and redirects to it', async function (assert) {
        this.fetch.responses['purchases/checkout'] = { url: 'https://checkout.stripe.com/c/pay/cs_test', handoff: 'chk_1', status: 'open' };

        await this.service.purchase({ id: 'ext_1', public_id: 'ext_1' });

        const { data } = this.fetch.calls[0];
        assert.strictEqual(this.fetch.calls[0].path, 'purchases/checkout');
        assert.strictEqual(data.extension, 'ext_1');
        assert.true(data.return_url.includes('purchase_return=1'));
        assert.strictEqual(data.cancel_url, data.return_url);
        assert.deepEqual(this.redirects, ['https://checkout.stripe.com/c/pay/cs_test']);
        assert.strictEqual(JSON.parse(window.sessionStorage.getItem(HANDOFF_STORAGE_KEY)).handoff, 'chk_1');
        assert.strictEqual(this.service.lastError, null);
    });

    test('a refused checkout keeps the service message for the panel and does not redirect', async function (assert) {
        this.fetch.responses['purchases/checkout'] = new Error('Acme Route Planner cannot be bought right now: its publisher has not finished setting up payouts.');

        const result = await this.service.purchase({ id: 'ext_1', public_id: 'ext_1' });

        assert.strictEqual(result, null);
        assert.deepEqual(this.redirects, []);
        assert.deepEqual(this.service.lastError, { extension: 'ext_1', message: 'Acme Route Planner cannot be bought right now: its publisher has not finished setting up payouts.' });
        assert.false(this.service.isStarting);
    });

    test('returning from Stripe shows Finalizing and polls the hand-off until it completes', async function (assert) {
        this.params.extension_id = 'ext_1';
        this.params.purchase_return = '1';
        this.params.handoff = 'chk_3tampcinhk';
        const statuses = [{ status: 'pending', service_status: 'open' }, { status: 'pending', service_status: 'open' }, COMPLETED];
        this.fetch.responses['purchases/chk_3tampcinhk'] = () => statuses.shift();

        const status = await this.service.resume();

        assert.strictEqual(status, 'completed');
        assert.strictEqual(this.fetch.calls.filter((call) => call.path === 'purchases/chk_3tampcinhk').length, 3);
        assert.strictEqual(this.service.checkout.phase, 'success');
        assert.strictEqual(this.service.checkout.receiptUrl, 'https://pay.stripe.com/receipts/payment/bridge_test');
        assert.strictEqual(this.service.checkout.amount, 3190, 'the amount paid, tax included');
        assert.true(this.service.checkout.extension.is_purchased, 'the panel extension is reloaded');
        assert.strictEqual(this.owner.lookup('service:registry-context').countLoads, 1, 'the sidebar counts refresh');
        assert.strictEqual(this.service.checkout.organizationName, 'Registry Demo Buyer', 'the licence belongs to the registry organization');
        assert.strictEqual(this.service.checkout.companyName, undefined, 'not the console company');
    });

    test('the hand-off falls back to session storage when Stripe drops it', async function (assert) {
        this.params.extension_id = 'ext_1';
        this.params.purchase_return = '1';
        window.sessionStorage.setItem(HANDOFF_STORAGE_KEY, JSON.stringify({ handoff: 'chk_stored', extension: 'ext_1' }));
        this.fetch.responses['purchases/chk_stored'] = COMPLETED;

        assert.strictEqual(await this.service.resume(), 'completed');
        assert.strictEqual(window.sessionStorage.getItem(HANDOFF_STORAGE_KEY), null);
    });

    test('an expired hand-off offers Try again', async function (assert) {
        this.params.purchase_return = '1';
        this.params.handoff = 'chk_2';
        this.fetch.responses['purchases/chk_2'] = { status: 'failed', service_status: 'expired' };

        assert.strictEqual(await this.service.resume(), 'failed');
        assert.strictEqual(this.service.checkout.phase, 'failed');
        assert.strictEqual(this.service.checkout.serviceStatus, 'expired');
    });

    test('a cancelled checkout says so without polling', async function (assert) {
        this.params.extension_id = 'ext_1';
        this.params.purchase_return = '1';
        this.params.handoff = 'chk_4';
        this.params.cancelled = '1';

        assert.strictEqual(await this.service.resume(), 'cancelled');
        assert.strictEqual(this.service.checkout.phase, 'cancelled');
        assert.strictEqual(this.fetch.calls.length, 0);
    });

    test('a webhook that has not landed in time leaves the purchase processing', async function (assert) {
        this.service.pollTimeout = 5;
        this.params.handoff = 'chk_3';
        this.fetch.responses['purchases/chk_3'] = { status: 'pending', service_status: 'open' };

        assert.strictEqual(await this.service.resume(), 'pending');
        assert.strictEqual(this.service.checkout.phase, 'processing');
    });

    test('Buy opens the checkout over the extension at Choose a plan; Try again goes back to it and Install now installs', async function (assert) {
        const installs = [];
        this.owner.lookup('service:install-jobs').start = (action, extension) => installs.push([action, extension.id]);
        const extension = { id: 'ext_1', public_id: 'ext_1', name: 'Acme Route Planner' };

        await this.service.startCheckout(extension);
        assert.deepEqual(this.owner.lookup('service:extension-panel').opened, ['ext_1'], 'the extension sheet opens under it');
        assert.strictEqual(this.service.checkout.phase, 'choose');

        await this.service.startCheckout(extension);
        assert.strictEqual(this.owner.lookup('service:extension-panel').opened.length, 1, 'an open sheet is not opened again');

        this.service.checkout = { extension, phase: 'failed' };
        this.service.retryCheckout();
        assert.strictEqual(this.service.checkout.phase, 'choose');

        this.fetch.responses['purchases/checkout'] = { url: 'https://checkout.stripe.test/c/1', handoff: 'chk_1' };
        await this.service.continueCheckout();
        assert.deepEqual(this.redirects, ['https://checkout.stripe.test/c/1']);

        this.service.checkout = { extension, phase: 'success' };
        this.service.installPurchased();
        assert.deepEqual(installs, [['install', 'ext_1']]);
        assert.strictEqual(this.service.checkout, null);

        this.service.checkout = { extension, phase: 'choose' };
        this.service.lastError = { message: 'x' };
        this.service.closeCheckout();
        assert.strictEqual(this.service.checkout, null);
        assert.strictEqual(this.service.lastError, null);
        assert.strictEqual(await this.service.startCheckout(null), null);
    });

    test('nothing to resume without a return marker', async function (assert) {
        assert.strictEqual(await this.service.resume(), null);
        assert.strictEqual(this.service.checkout, null);
    });

    test('the cutover freeze refuses a checkout with its message and calls nothing', async function (assert) {
        const context = this.owner.lookup('service:registry-context');
        context.inMaintenance = true;
        context.maintenanceMessage = 'Back at 14:00 UTC.';

        const result = await this.service.purchase({ id: 'ext_1', public_id: 'ext_1' });

        assert.strictEqual(result, null);
        assert.deepEqual(this.service.lastError, { extension: 'ext_1', message: 'Back at 14:00 UTC.' });
        assert.strictEqual(this.fetch.calls.length, 0);
        assert.deepEqual(this.redirects, []);
    });
});

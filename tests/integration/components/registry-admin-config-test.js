import { module, test } from 'qunit';
import { setupRenderingTest, StubFetchService, NotificationsStub } from 'dummy/tests/helpers';
import { render, click, fillIn, findAll, waitFor } from '@ember/test-helpers';
import Service from '@ember/service';
import { hbs } from 'ember-cli-htmlbars';

// The component renders its action buttons through ember-wormhole into the
// console's section header, so the test supplies that target.
const TEMPLATE = hbs`
    <div id="next-view-section-subheader-actions"></div>
    <RegistryAdminConfig />
`;

function buttonLabelled(text) {
    return findAll('button').find((button) => button.textContent.includes(text));
}

const UNREGISTERED = {
    service_url: 'https://registry.example.test',
    publisher_url: 'https://registry.example.test',
    instance_kind: 'self_hosted',
    instance: { registered: false, id: null, name: null, organization: null, token_hint: null, registered_at: null },
};

const REGISTERED = {
    ...UNREGISTERED,
    instance: {
        registered: true,
        id: 'inst_rsmdtgevid',
        name: 'Acme Fleet (self-hosted)',
        organization: { id: 'org_qqymqcyvgv', slug: 'registry-demo-buyer', name: 'Registry Demo Buyer' },
        token_hint: 'flbi_…0000',
        registered_at: '2026-10-22T07:09:47+00:00',
    },
};

/** An instance that registered itself: no owner confirmed yet. */
const SELF_REGISTERED = {
    ...REGISTERED,
    instance: { ...REGISTERED.instance, organization: { id: 'org_self', slug: 'acme-fleet-k3x9', name: 'Acme Fleet' }, linked: false, owner_status: 'none' },
    auto_register: {
        enabled: true,
        mode: 'admin',
        paused: false,
        retry_after: null,
        last_error: null,
        refusal: null,
        owner_asked_at: null,
        first_admin: { name: 'Pat Admin', email: 'pat@fleet.example.test' },
    },
};

module('Integration | Component | registry-admin-config', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', StubFetchService);
        this.fetch = this.owner.lookup('service:fetch');
        this.fetch.responses['registry-extensions/config'] = UNREGISTERED;
    });

    test('it loads the saved service URL with the actions', async function (assert) {
        await render(TEMPLATE);

        assert.strictEqual(this.fetch.calls[0].path, 'registry-extensions/config', 'loads the saved config');
        assert.dom('[data-test-service-url]').hasValue('https://registry.example.test');
        assert.dom(this.element).doesNotContainText('Registry Token', 'no v1 registry token any more');
        assert.ok(buttonLabelled('Test Connection'), 'test connection action renders');
        assert.ok(buttonLabelled('Save Changes'), 'save action renders');
    });

    test('it saves the service URL only', async function (assert) {
        await render(TEMPLATE);
        await fillIn('[data-test-service-url]', 'https://registry.other.test');
        await click(buttonLabelled('Save Changes'));

        const call = this.fetch.calls.find((call) => call.path === 'registry-extensions/config' && call.method === 'POST');
        assert.deepEqual(call.data, { service_url: 'https://registry.other.test' });
    });

    test('it reports a failed connection', async function (assert) {
        this.fetch.responses['registry-extensions/config/test'] = {
            ok: false,
            latency_ms: 8,
            status: 503,
            extension_count: null,
            host: 'https://registry.example.test',
            error: 'Registry responded with HTTP 503.',
        };

        await render(TEMPLATE);
        await click(buttonLabelled('Test Connection'));
        await waitFor('[data-test-connection-result]');

        assert.dom('[data-test-connection-result]').containsText('Unable to connect to the registry');
        assert.dom('[data-test-connection-result]').containsText('Registry responded with HTTP 503.');
    });

    test('it shows the registry service registration with a masked token only', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = REGISTERED;

        await render(TEMPLATE);

        const values = [...this.element.querySelectorAll('input')].map((input) => input.value);
        assert.true(
            values.some((value) => value === 'https://registry.example.test'),
            'service URL is editable'
        );
        assert.dom('[data-test-registration-status]').containsText('Acme Fleet (self-hosted)');
        assert.dom('[data-test-registration-status]').containsText('Registry Demo Buyer');
        assert.dom('[data-test-token-hint]').hasText('flbi_…0000');
        assert.ok(buttonLabelled('Unregister'), 'unregister action renders');
        assert.notOk(buttonLabelled('Register this instance'), 'no registration form once registered');
    });

    test('an instance that registers itself can be registered now, without a code', async function (assert) {
        this.owner.register('service:notifications', NotificationsStub);
        this.fetch.responses['registry-extensions/config'] = {
            ...UNREGISTERED,
            auto_register: {
                enabled: true,
                mode: 'admin',
                paused: false,
                retry_after: '2026-12-08T10:00:00+00:00',
                last_error: 'The Registry Service could not be reached.',
                first_admin: null,
            },
        };
        this.fetch.responses['registry-extensions/instance/auto-register'] = SELF_REGISTERED;

        await render(TEMPLATE);
        assert.dom('[data-test-auto-register]').containsText('no code needed');
        assert.dom('[data-test-auto-register]').containsText('nothing about its users', 'says what is sent');
        assert.dom('[data-test-auto-register-error]').containsText('could not be reached');
        assert.ok(buttonLabelled('Register this instance'), 'the code form stays');

        await click(buttonLabelled('Register now'));
        await waitFor('[data-test-registration-status]');

        const call = this.fetch.calls.find((call) => call.path === 'registry-extensions/instance/auto-register');
        assert.strictEqual(call.method, 'POST');
        assert.deepEqual(call.data, {}, 'sends nothing typed');
        assert.dom('[data-test-owner-status]').hasText('Not confirmed');
    });

    test('it hides registering without a code where that is off', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = { ...UNREGISTERED, auto_register: { enabled: false } };

        await render(TEMPLATE);

        assert.notOk(this.element.querySelector('[data-test-auto-register]'));
        assert.notOk(buttonLabelled('Register now'));
    });

    test('it sends the owner confirmation link to the first admin, or to another address', async function (assert) {
        this.owner.register('service:notifications', NotificationsStub);
        this.fetch.responses['registry-extensions/config'] = SELF_REGISTERED;
        this.fetch.responses['registry-extensions/instance/owner'] = { ...SELF_REGISTERED, instance: { ...SELF_REGISTERED.instance, owner_status: 'pending' } };

        await render(TEMPLATE);
        assert.dom('[data-test-owner-status]').hasText('Not confirmed');
        assert.dom('[data-test-owner-confirmation]').containsText('pat@fleet.example.test', 'names who the link goes to');
        assert.dom('[data-test-owner-confirmation]').containsText('name and email address', 'says what the registry is given');

        await click(buttonLabelled('Send confirmation link'));
        await waitFor('[data-test-owner-status]');
        assert.dom('[data-test-owner-status]').hasText('Confirmation link sent, not used yet');
        assert.deepEqual(this.fetch.calls.filter((call) => call.path === 'registry-extensions/instance/owner')[0].data, {}, 'the first admin: nothing typed is sent');

        await fillIn('[data-test-owner-email]', ' owner@fleet.example.test ');
        await click(buttonLabelled('Send again'));
        assert.deepEqual(this.fetch.calls.filter((call) => call.path === 'registry-extensions/instance/owner')[1].data, { email: 'owner@fleet.example.test' });
        assert.dom('[data-test-owner-email]').hasValue('');
    });

    test('an instance with a confirmed owner shows no confirmation form', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = { ...REGISTERED, instance: { ...REGISTERED.instance, linked: true, owner_status: 'confirmed' } };

        await render(TEMPLATE);

        assert.dom('[data-test-owner-status]').hasText('Confirmed');
        assert.notOk(this.element.querySelector('[data-test-owner-confirmation]'));

        // An API older than self-registration says nothing about the owner: confirmed
        this.fetch.responses['registry-extensions/config'] = REGISTERED;
        await render(TEMPLATE);
        assert.dom('[data-test-owner-status]').hasText('Confirmed');
    });

    test('it registers the instance with a code', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = UNREGISTERED;
        this.fetch.responses['registry-extensions/instance/register'] = REGISTERED;

        await render(TEMPLATE);
        assert.true(buttonLabelled('Register this instance').disabled, 'register needs a code');

        await fillIn('input[placeholder="XXXX-XXXX-XXXX-XXXX"]', ' w9qa-sc8r-37jt-9pa8 ');
        await click(buttonLabelled('Register this instance'));
        await waitFor('[data-test-registration-status]');

        const call = this.fetch.calls.find((call) => call.path === 'registry-extensions/instance/register');
        assert.strictEqual(call.method, 'POST');
        assert.deepEqual(
            call.data,
            { code: 'w9qa-sc8r-37jt-9pa8', service_url: 'https://registry.example.test', host: window.location.origin },
            'sends the trimmed code, service URL and the console origin'
        );
        assert.dom('[data-test-token-hint]').hasText('flbi_…0000');
    });

    test('it registers again with a new code and says the same instance was rotated', async function (assert) {
        this.owner.register('service:notifications', NotificationsStub);
        this.fetch.responses['registry-extensions/config'] = REGISTERED;
        this.fetch.responses['registry-extensions/instance/register'] = {
            ...REGISTERED,
            instance: { ...REGISTERED.instance, token_hint: 'flbi_…ated', registered_at: '2026-10-24T09:10:00+00:00', rotated: true },
        };

        await render(TEMPLATE);
        assert.notOk(this.element.querySelector('[data-test-reregister]'), 'no code field until asked');

        await click(buttonLabelled('Register again'));
        assert.dom('[data-test-reregister]').containsText('only its token is replaced');
        assert.true(buttonLabelled('Register again').disabled, 'registering again needs a code');
        assert.notOk(buttonLabelled('Unregister'), 'unregister is hidden while registering again');

        await fillIn('input[placeholder="XXXX-XXXX-XXXX-XXXX"]', 'k2pq-7tzm-4hwd-x9cv');
        await click(buttonLabelled('Register again'));
        await waitFor('[data-test-token-hint]');

        const call = this.fetch.calls.find((call) => call.path === 'registry-extensions/instance/register');
        assert.deepEqual(call.data, { code: 'k2pq-7tzm-4hwd-x9cv', service_url: 'https://registry.example.test', host: window.location.origin });
        assert.dom('[data-test-token-hint]').hasText('flbi_…ated');
        assert.notOk(this.element.querySelector('[data-test-reregister]'), 'the code field closes');
        const [toast] = this.owner.lookup('service:notifications').messages;
        assert.strictEqual(toast.type, 'success');
        assert.true(toast.message.includes('Re-registered Acme Fleet (self-hosted) (inst_rsmdtgevid)'), toast.message);
        assert.true(toast.message.includes('licence seats are kept'), toast.message);
    });

    test('registering again can be cancelled', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = REGISTERED;

        await render(TEMPLATE);
        await click(buttonLabelled('Register again'));
        await click(buttonLabelled('Cancel'));

        assert.notOk(this.element.querySelector('[data-test-reregister]'));
        assert.ok(buttonLabelled('Unregister'));
    });

    test('it unregisters after confirmation', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = REGISTERED;
        this.fetch.responses['registry-extensions/instance'] = UNREGISTERED;
        this.owner.register(
            'service:modals-manager',
            class extends Service {
                confirm(options) {
                    return options.confirm({ startLoading() {}, done() {} });
                }
            }
        );

        await render(TEMPLATE);
        await click(buttonLabelled('Unregister'));
        await waitFor('input[placeholder="XXXX-XXXX-XXXX-XXXX"]');

        const call = this.fetch.calls.find((call) => call.path === 'registry-extensions/instance');
        assert.strictEqual(call.method, 'DELETE');
        assert.notOk(this.element.querySelector('[data-test-registration-status]'), 'registration status is gone');
    });

    test('it tests the registry service and reports the instance token check', async function (assert) {
        this.fetch.responses['registry-extensions/config'] = REGISTERED;
        this.fetch.responses['registry-extensions/config/test'] = {
            ok: true,
            latency_ms: 12,
            status: 200,
            extension_count: 2,
            host: 'https://registry.example.test',
            error: null,
            api_version: 'v2',
            instance: { ok: true, status: 200, id: 'inst_rsmdtgevid', name: 'Acme Fleet (self-hosted)', organization: 'Registry Demo Buyer', error: null },
        };

        await render(TEMPLATE);
        await click(buttonLabelled('Test Connection'));
        await waitFor('[data-test-instance-check]');

        const testCall = this.fetch.calls.find((call) => call.path === 'registry-extensions/config/test');
        assert.deepEqual(testCall.data, { service_url: 'https://registry.example.test' }, 'tests the service URL');
        assert.dom('[data-test-instance-check]').containsText('Accepted (Acme Fleet (self-hosted), Registry Demo Buyer)');
    });
});

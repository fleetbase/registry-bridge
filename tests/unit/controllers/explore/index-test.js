import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Controller | explore/index', function (hooks) {
    setupTest(hooks);

    test('it exists', function (assert) {
        let controller = this.owner.lookup('controller:explore/index');
        assert.ok(controller);
    });

    test('registryHost names the configured service, never a default host', function (assert) {
        const controller = this.owner.lookup('controller:explore/index');
        const registryContext = this.owner.lookup('service:registry-context');

        registryContext.context = {};
        assert.strictEqual(controller.registryHost, 'The extensions registry', 'unknown until the context arrives');

        registryContext.context = { service_url: 'https://registry.example.test' };
        assert.strictEqual(controller.registryHost, 'https://registry.example.test');
    });

    test('the notices: not registered yet, and registered with no confirmed owner (admins only)', function (assert) {
        const controller = this.owner.lookup('controller:explore/index');
        const registryContext = this.owner.lookup('service:registry-context');
        const currentUser = this.owner.lookup('service:current-user');
        const asAdmin = (isAdmin) => Object.defineProperty(currentUser, 'isAdmin', { value: isAdmin, configurable: true });

        asAdmin(true);
        registryContext.context = { service_url: 'https://registry.example.test', registered: false, auto_register: true };
        assert.false(controller.needsRegistration, 'nothing is said before the context loaded');

        registryContext.loaded = true;
        assert.true(controller.needsRegistration);
        assert.true(controller.registersItself, 'the notice says it registers itself, not what to paste');
        assert.false(controller.needsOwner);

        registryContext.context = { service_url: 'https://registry.example.test', registered: true, linked: false, owner_status: 'pending', auto_register: true };
        assert.false(controller.needsRegistration);
        assert.true(controller.needsOwner);
        assert.true(controller.ownerPending);

        asAdmin(false);
        assert.false(controller.needsOwner, 'only admins can send the link');

        asAdmin(true);
        registryContext.context = { service_url: 'https://registry.example.test', registered: true, linked: true, owner_status: 'confirmed' };
        assert.false(controller.needsOwner);
    });
});

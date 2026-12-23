import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setOwner } from '@ember/application';
import ExtensionDetail from '@fleetbase/registry-bridge-engine/components/registry/extension-detail';

const release = (version) => ({ id: `rel_${version}`, version, channel: 'stable', published_at: '2026-11-20T00:00:00.000000Z' });

/** The component's getters and actions without rendering it: its prototype with the owner (for services) and args. */
function build(Klass, owner, args) {
    const component = Object.create(Klass.prototype, { args: { value: args } });
    setOwner(component, owner);
    return component;
}

module('Unit | Component | registry/extension-detail', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.args = { extension: null };
        this.detail = build(ExtensionDetail, this.owner, this.args);
    });

    test("What's new lists the releases the detail sent, however the lists loaded since replaced meta", function (assert) {
        this.args.extension = { versions: [release('1.1.0'), release('1.0.0')], meta: { hosting: 'both' } };
        assert.deepEqual(
            this.detail.versions.map((entry) => entry.version),
            ['1.1.0', '1.0.0']
        );

        // An API from before the `versions` attribute sends them in meta only.
        this.args.extension = { meta: { versions: [release('0.9.0')] } };
        assert.deepEqual(
            this.detail.versions.map((entry) => entry.version),
            ['0.9.0']
        );

        // The attribute wins when both are there, an empty list included.
        this.args.extension = { versions: [], meta: { versions: [release('0.9.0')] } };
        assert.deepEqual(this.detail.versions, []);
    });

    test('no releases known, and at most ten shown', function (assert) {
        this.args.extension = null;
        assert.deepEqual(this.detail.versions, []);

        this.args.extension = { meta: {} };
        assert.deepEqual(this.detail.versions, []);

        this.args.extension = { versions: Array.from({ length: 12 }, (_, i) => release(`1.${i}.0`)) };
        assert.strictEqual(this.detail.versions.length, 10);
    });

    test('links and languages come from the detail fields', function (assert) {
        this.args.extension = { website_url: 'https://flespi.test', support_url: 'https://flespi.test/support', repo_url: 'ftp://nope', languages: ['en', 'fr'] };
        assert.deepEqual(this.detail.links, [
            { id: 'website', url: 'https://flespi.test' },
            { id: 'support', url: 'https://flespi.test/support' },
        ]);
        assert.true(this.detail.facts.some((fact) => fact.value === 'en, fr'));

        // A listing only seen in a list has neither: no card, no Languages fact.
        this.args.extension = { name: 'Flespi', latest_version: '1.0.0' };
        assert.deepEqual(this.detail.links, []);
        assert.false(this.detail.facts.some((fact) => fact.value === 'en, fr'));
    });
});

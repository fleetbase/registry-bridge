import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

const release = (version) => ({ id: `rel_${version}`, version, channel: 'stable', published_at: '2026-11-20T00:00:00.000000Z' });

module('Unit | Controller | extension', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.controller = this.owner.lookup('controller:extension');
    });

    test("What's new lists the releases the detail sent, however the lists loaded since replaced meta", function (assert) {
        this.controller.extension = { versions: [release('1.1.0'), release('1.0.0')], meta: { hosting: 'both' } };
        assert.deepEqual(
            this.controller.versions.map((entry) => entry.version),
            ['1.1.0', '1.0.0']
        );

        // An API from before the `versions` attribute sends them in meta only.
        this.controller.extension = { meta: { versions: [release('0.9.0')] } };
        assert.deepEqual(
            this.controller.versions.map((entry) => entry.version),
            ['0.9.0']
        );

        // The attribute wins when both are there, an empty list included.
        this.controller.extension = { versions: [], meta: { versions: [release('0.9.0')] } };
        assert.deepEqual(this.controller.versions, []);
    });

    test('no releases known, and at most ten shown', function (assert) {
        this.controller.extension = null;
        assert.deepEqual(this.controller.versions, []);

        this.controller.extension = { meta: {} };
        assert.deepEqual(this.controller.versions, []);

        this.controller.extension = { versions: Array.from({ length: 12 }, (_, i) => release(`1.${i}.0`)) };
        assert.strictEqual(this.controller.versions.length, 10);
    });

    test('links and languages come from the detail fields', function (assert) {
        this.controller.extension = { website_url: 'https://flespi.test', support_url: 'https://flespi.test/support', repo_url: 'ftp://nope', languages: ['en', 'fr'] };
        assert.deepEqual(this.controller.links, [
            { id: 'website', url: 'https://flespi.test' },
            { id: 'support', url: 'https://flespi.test/support' },
        ]);
        assert.true(this.controller.facts.some((fact) => fact.value === 'en, fr'));

        // A listing only seen in a list has neither: no card, no Languages fact.
        this.controller.extension = { name: 'Flespi', latest_version: '1.0.0' };
        assert.deepEqual(this.controller.links, []);
        assert.false(this.controller.facts.some((fact) => fact.value === 'en, fr'));
    });
});

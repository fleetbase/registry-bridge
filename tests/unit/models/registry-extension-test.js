import { module, test } from 'qunit';

import { setupTest } from 'dummy/tests/helpers';

const VERSIONS = [
    { id: 'rel_2', version: '1.1.0', channel: 'stable', published_at: '2026-11-20T00:00:00.000000Z' },
    { id: 'rel_1', version: '1.0.0', channel: 'stable', published_at: '2026-10-22T00:00:00.000000Z' },
];

/** The extension page's payload (`GET registry-extensions/{id}`): the listing's detail. */
const DETAIL = {
    id: 'ext_1',
    uuid: 'ext_1',
    public_id: 'ext_1',
    name: 'Flespi',
    subtitle: 'Telematics gateway',
    description: 'Connect every tracker flespi supports.',
    promotional_text: '<p>Two months free.</p>',
    languages: ['en', 'fr'],
    primary_language: 'en',
    website_url: 'https://flespi.test',
    repo_url: 'https://github.com/acme/flespi',
    support_url: 'https://flespi.test/support',
    privacy_policy_url: 'https://flespi.test/privacy',
    tos_url: 'https://flespi.test/terms',
    copyright: '© Acme',
    latest_version: '1.1.0',
    category: { id: 'cat_1', uuid: 'cat_1' },
    screenshots: [
        { id: 'file_1', uuid: 'file_1' },
        { id: 'file_2', uuid: 'file_2' },
    ],
    versions: VERSIONS,
    meta: { hosting: 'both', versions: VERSIONS },
};

/** The same listing in a list (`GET registry-extensions?explore=1&category=…`): none of the detail's own keys. */
const ENTRY = {
    id: 'ext_1',
    uuid: 'ext_1',
    public_id: 'ext_1',
    name: 'Flespi',
    subtitle: 'Telematics gateway for Fleet-Ops',
    latest_version: '1.2.0',
    category: { id: 'cat_1', uuid: 'cat_1' },
    meta: { hosting: 'self_hosted' },
};

module('Unit | Model | registry extension', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.store = this.owner.lookup('service:store');
        // As the fetch service loads the detail, and as `store.query` loads a list.
        this.pushDetail = (payload) => this.store.push(this.store.normalize('registry-extension', payload));
        this.pushList = (entries) => {
            const serializer = this.store.serializerFor('registry-extension');
            return this.store.push(serializer.normalizeResponse(this.store, this.store.modelFor('registry-extension'), { registryExtensions: entries }, null, 'query'));
        };
    });

    test('it exists', function (assert) {
        let model = this.store.createRecord('registry-extension', {});
        assert.ok(model);
    });

    test('a list loaded after the detail keeps what only the detail carries', function (assert) {
        const record = this.pushDetail(DETAIL);
        assert.deepEqual(record.hasMany('screenshots').ids(), ['file_1', 'file_2']);
        assert.deepEqual(record.versions, VERSIONS);

        // "More in this category" lists the page's own extension.
        const [listed] = this.pushList([ENTRY]);
        assert.strictEqual(listed, record, 'one record per listing');

        assert.strictEqual(record.description, 'Connect every tracker flespi supports.');
        assert.strictEqual(record.promotional_text, '<p>Two months free.</p>');
        assert.deepEqual(record.languages, ['en', 'fr']);
        assert.strictEqual(record.primary_language, 'en');
        assert.strictEqual(record.website_url, 'https://flespi.test');
        assert.strictEqual(record.repo_url, 'https://github.com/acme/flespi');
        assert.strictEqual(record.support_url, 'https://flespi.test/support');
        assert.strictEqual(record.privacy_policy_url, 'https://flespi.test/privacy');
        assert.strictEqual(record.tos_url, 'https://flespi.test/terms');
        assert.strictEqual(record.copyright, '© Acme');
        assert.deepEqual(record.hasMany('screenshots').ids(), ['file_1', 'file_2']);
        assert.deepEqual(record.versions, VERSIONS);

        // What the list does carry is the newer value.
        assert.strictEqual(record.subtitle, 'Telematics gateway for Fleet-Ops');
        assert.strictEqual(record.latest_version, '1.2.0');
        // `meta` is replaced whole, which is why the releases are not kept there.
        assert.deepEqual(record.meta, { hosting: 'self_hosted' });
    });

    test('a listing first seen in a list has none of the detail fields until its page loads', function (assert) {
        const [record] = this.pushList([ENTRY]);
        assert.strictEqual(record.description, undefined);
        assert.strictEqual(record.languages, undefined);
        assert.strictEqual(record.versions, undefined);
        assert.deepEqual(record.hasMany('screenshots').ids(), []);

        this.pushDetail(DETAIL);
        assert.deepEqual(record.languages, ['en', 'fr']);
        assert.deepEqual(record.versions, VERSIONS);
        assert.deepEqual(record.hasMany('screenshots').ids(), ['file_1', 'file_2']);
    });

    test('a detail that says a value is empty does replace it', function (assert) {
        const record = this.pushDetail(DETAIL);

        this.pushDetail({ ...DETAIL, description: null, languages: [], screenshots: [], versions: [], website_url: null });
        assert.strictEqual(record.description, null);
        assert.deepEqual(record.languages, []);
        assert.deepEqual(record.versions, []);
        assert.strictEqual(record.website_url, null);
        assert.deepEqual(record.hasMany('screenshots').ids(), []);
    });
});

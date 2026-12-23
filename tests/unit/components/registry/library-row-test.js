import { module, test } from 'qunit';
import LibraryRow from '@fleetbase/registry-bridge-engine/components/registry/library-row';

/** The row's getters on a plain object: `extension` from the args, and the plan strings by key. */
function row(extension) {
    const self = Object.create(LibraryRow.prototype, {
        args: { value: { extension } },
        extension: { value: extension },
        intl: { value: { t: (key, options) => (options?.date ? `${key.split('.').pop()} ${options.date}` : key.split('.').pop()) } },
    });
    return self;
}

module('Unit | Component | registry/library-row', function () {
    test('a free extension with no licence reads Free', function (assert) {
        assert.strictEqual(row({ payment_required: false, meta: {} }).plan, 'free');
    });

    test('a paid licence stays Bought after its extension turns free', function (assert) {
        const licence = { kind: 'paid', expires_at: null, purchase: { amount_total: 4900, currency: 'USD' } };
        assert.strictEqual(row({ payment_required: false, price: 0, meta: { licence } }).plan, 'bought');
        assert.strictEqual(row({ payment_required: false, meta: { licence: { kind: 'paid' } } }).plan, 'bought', 'a paid kind is enough');
        assert.strictEqual(row({ payment_required: false, meta: { licence: { kind: 'free', purchase: { id: 'pur_1' } } } }).plan, 'bought', 'so is a purchase');
        assert.strictEqual(row({ payment_required: false, meta: { licence: { kind: 'free' } } }).plan, 'free', 'a free licence is Free');
    });

    test('a refunded or revoked paid licence says so after its extension turns free', function (assert) {
        const licence = { kind: 'paid' };
        assert.strictEqual(row({ payment_required: false, meta: { licence, licence_state: 'refunded' } }).plan, 'refunded');
        assert.strictEqual(row({ payment_required: false, meta: { licence, licence_state: 'revoked' } }).plan, 'revoked');
    });

    test('a paid extension: Bought, or Renews with the licence expiry', function (assert) {
        assert.strictEqual(row({ payment_required: true, meta: { licence: { kind: 'paid' } } }).plan, 'bought');
        assert.true(row({ payment_required: true, meta: { licence: { kind: 'paid', expires_at: '2027-03-01T00:00:00Z' } } }).plan.startsWith('renews '));
    });
});

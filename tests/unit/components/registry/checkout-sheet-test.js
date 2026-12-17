import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { setOwner } from '@ember/application';
import Service from '@ember/service';
import CheckoutSheet from '@fleetbase/registry-bridge-engine/components/registry/checkout-sheet';
import { noteLines, releasedAgo } from '@fleetbase/registry-bridge-engine/components/registry/updates-table';

class ContextStub extends Service {
    organizationName = 'Fleetbase';
}

const pro = {
    id: 'ext_pro',
    public_id: 'ext_pro',
    name: 'Registry Demo Pro',
    payment_required: true,
    price_model: 'subscription',
    currency: 'USD',
    trial_days: 14,
    plans: [
        { interval: 'month', amount: 4900 },
        { interval: 'year', amount: 49000 },
    ],
};

/** The component's getters and actions without rendering it: its prototype with the owner (for services) and args. */
function build(Klass, owner, args) {
    const component = Object.create(Klass.prototype, { args: { value: args } });
    setOwner(component, owner);
    return component;
}

module('Unit | Component | registry/checkout-sheet', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:registry-context', ContextStub);
        this.purchase = this.owner.lookup('service:extension-purchase');
        this.sheet = build(CheckoutSheet, this.owner, {});
    });

    test('a subscription starts at Choose a plan with both plans, the yearly saving, and its terms', function (assert) {
        this.purchase.checkout = { extension: pro, phase: 'choose' };
        assert.strictEqual(this.sheet.title, 'Subscribe to Registry Demo Pro');
        assert.deepEqual(
            this.sheet.steps.map((step) => step.state),
            ['current', 'todo', 'todo', 'todo']
        );
        assert.deepEqual(
            this.sheet.plans.map((plan) => [plan.interval, plan.checked, plan.saving]),
            [
                ['month', true, null],
                ['year', false, 'Save 17%'],
            ]
        );
        assert.deepEqual(
            this.sheet.facts.map((fact) => fact.label),
            ['Plan', 'Trial', 'Licence', 'Cancel']
        );
        assert.strictEqual(this.sheet.facts[1].value, '14 days, then $49.00/mo');
        assert.strictEqual(this.sheet.outcome, null);
        assert.true(this.sheet.canClose);

        this.sheet.choose('year');
        assert.true(this.sheet.plans[1].checked);
    });

    test('Confirming holds Close back; Ready, a failure and a cancel each say so', function (assert) {
        this.purchase.checkout = { extension: pro, phase: 'finalizing' };
        assert.deepEqual(
            this.sheet.steps.map((step) => step.state),
            ['done', 'done', 'current', 'todo']
        );
        assert.true(this.sheet.outcome.progress);
        assert.false(this.sheet.canClose);
        this.sheet.close();
        assert.ok(this.purchase.checkout, 'still open');

        this.purchase.checkout = { extension: pro, phase: 'failed', serviceStatus: 'expired' };
        assert.strictEqual(this.sheet.steps[2].state, 'failed');
        assert.strictEqual(this.sheet.outcome.tone, 'critical');

        this.purchase.checkout = { extension: pro, phase: 'cancelled' };
        assert.strictEqual(this.sheet.outcome.tone, 'neutral');

        this.purchase.checkout = { extension: pro, phase: 'processing' };
        assert.strictEqual(this.sheet.outcome.tone, 'warn');

        this.purchase.checkout = {
            extension: pro,
            phase: 'success',
            mode: 'subscription',
            amount: 0,
            subscription: { status: 'trialing', interval: 'month', amount: 4900, trial_ends_at: '2026-12-31T00:00:00Z' },
        };
        assert.deepEqual(
            this.sheet.steps.map((step) => step.state),
            ['done', 'done', 'done', 'done']
        );
        assert.strictEqual(this.sheet.outcome.badge, 'Trial started');
        assert.strictEqual(this.sheet.amountText, null, 'nothing paid during a trial');

        this.sheet.close();
        assert.strictEqual(this.purchase.checkout, null);
    });

    test('a one-time purchase shows its price, and a refusal for this extension only', function (assert) {
        const route = { id: 'ext_r', public_id: 'ext_r', name: 'Route Pro Analytics', payment_required: true, price: 12000, currency: 'USD' };
        this.purchase.checkout = { extension: route, phase: 'success', amount: 12900, currency: 'USD' };
        assert.strictEqual(this.sheet.title, 'Buy Route Pro Analytics');
        assert.deepEqual(this.sheet.plans, []);
        assert.strictEqual(this.sheet.facts[0].value, '$120.00');
        assert.strictEqual(this.sheet.amountText, 'Paid $129.00, tax included.');

        this.purchase.lastError = { extension: 'ext_other', message: 'No.' };
        assert.strictEqual(this.sheet.error, null);
        this.purchase.lastError = { extension: 'ext_r', message: 'Publisher not set up.' };
        assert.strictEqual(this.sheet.error, 'Publisher not set up.');
    });

    test('release notes read as lines, and a release date as how long ago', function (assert) {
        assert.deepEqual(noteLines('- Statements\n* Invoices\n\n1. Rounding'), ['Statements', 'Invoices', 'Rounding']);
        assert.deepEqual(noteLines(null), []);
        assert.strictEqual(releasedAgo(null), null);
        assert.strictEqual(releasedAgo('not a date'), null);
        assert.ok(releasedAgo(new Date(Date.now() - 3 * 864e5).toISOString()).includes('3 days'));
    });
});

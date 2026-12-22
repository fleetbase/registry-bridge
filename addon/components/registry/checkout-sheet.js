import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import formatDate from '@fleetbase/ember-ui/utils/format-date';
import { planOf, priceOf } from '../../utils/extension-state';

export const STEPS = ['choose', 'pay', 'confirm', 'ready'];

function dateText(value) {
    const date = value ? new Date(value) : null;
    return date && !isNaN(date) ? formatDate(date, 'dd MMM yyyy') : null;
}

/**
 * `Registry::CheckoutSheet` — buying or subscribing (E5b), stacked over the extension's sheet: the four steps
 * (Choose a plan, Pay on Stripe, Confirming, Ready), what the buyer gets, and the one next action. Stripe takes the
 * payment in between; on the way back the sheet shows Confirming until the licence is recorded, then Ready with
 * Install now, or what went wrong with Try again.
 *
 * @argument {Number} stackIndex
 * @argument {Number} stackSize
 */
export default class RegistryCheckoutSheetComponent extends Component {
    @service extensionPurchase;
    @service registryContext;
    @service intl;

    get checkout() {
        return this.extensionPurchase.checkout ?? {};
    }

    get extension() {
        return this.checkout.extension ?? {};
    }

    get phase() {
        return this.checkout.phase ?? 'choose';
    }

    get price() {
        return priceOf(this.extension);
    }

    get isSubscription() {
        return this.price.subscription === true;
    }

    get title() {
        const name = this.extension.name ?? '';
        return this.intl.t(`registry-bridge.checkout.${this.isSubscription ? 'subscribe-title' : 'buy-title'}`, { name });
    }

    get organization() {
        return this.checkout.organizationName ?? this.registryContext.organizationName ?? this.intl.t('registry-bridge.purchase.your-organization');
    }

    /** Where the checkout is: the current step, and whether it stopped there (a payment that did not go through). */
    get current() {
        return { choose: 0, finalizing: 2, processing: 2, failed: 2, cancelled: 2, success: 3 }[this.phase] ?? 0;
    }

    get stopped() {
        return this.phase === 'failed' || this.phase === 'cancelled';
    }

    get steps() {
        return STEPS.map((step, index) => {
            let state = index < this.current ? 'done' : index === this.current ? 'current' : 'todo';
            if (index === this.current && this.stopped) {
                state = 'failed';
            }
            if (index === this.current && this.phase === 'success') {
                state = 'done';
            }
            return { number: index + 1, label: this.intl.t(`registry-bridge.checkout.steps.${step}`), state };
        });
    }

    get plans() {
        if (!this.isSubscription) {
            return [];
        }
        const selected = this.extensionPurchase.intervalFor(this.extension);
        const monthly = this.price.plans.find((plan) => plan.interval === 'month');
        return this.price.plans.map((plan) => {
            // A yearly plan says what it saves against twelve monthly payments
            const saving = plan.interval === 'year' && monthly ? Math.round((1 - plan.amount / (monthly.amount * 12)) * 100) : 0;
            return {
                interval: plan.interval,
                label: this.intl.t(`registry-bridge.store.plans.${plan.interval}`),
                price: this.priceOfPlan(plan),
                saving: saving > 0 ? this.intl.t('registry-bridge.store.plans.saving', { percent: saving }) : null,
                checked: plan.interval === selected,
            };
        });
    }

    priceOfPlan(plan) {
        return this.intl.t(`registry-bridge.store.button.per-${plan.interval}`, { price: formatCurrency(plan.amount, this.price.currency) });
    }

    /** Plan, trial and cancelling for a subscription; the price and who holds the licence for a one-time purchase. */
    get facts() {
        const t = (key, options) => this.intl.t(`registry-bridge.checkout.facts.${key}`, options);
        if (this.isSubscription) {
            const plan = planOf(this.extension, this.extensionPurchase.intervalFor(this.extension));
            const price = this.priceOfPlan(plan);
            return [
                { label: t('plan'), value: `${this.intl.t(`registry-bridge.store.plans.${plan.interval}`)} · ${price}` },
                this.price.trialDays > 0 ? { label: t('trial'), value: t('trial-value', { days: this.price.trialDays, price }) } : null,
                { label: t('licence'), value: t('licence-value', { organization: this.organization }) },
                { label: t('cancel'), value: t('cancel-value') },
            ].filter(Boolean);
        }
        return [
            { label: t('price'), value: this.price.free ? this.intl.t('registry-bridge.store.library.plan.free') : formatCurrency(this.price.amount, this.price.currency) },
            { label: t('licence'), value: t('licence-value', { organization: this.organization }) },
            { label: t('reinstall'), value: t('reinstall-value') },
        ];
    }

    /** The outcome card's badge and words, by phase. */
    get outcome() {
        const t = (key, options) => this.intl.t(`registry-bridge.purchase.${key}`, options);
        const name = this.extension.name;
        switch (this.phase) {
            case 'finalizing':
                return {
                    tone: 'info',
                    progress: true,
                    badge: t('finalizing.title'),
                    title: this.intl.t('registry-bridge.checkout.confirming'),
                    body: this.intl.t('registry-bridge.checkout.confirming-body', { organization: this.organization }),
                };
            case 'success': {
                const subscription = this.subscription;
                return {
                    tone: 'ok',
                    badge: subscription?.badge ?? t('success.badge'),
                    title: t('success.title', { name }),
                    body: subscription ? subscription.terms : t('success.body', { organization: this.organization }),
                };
            }
            case 'failed':
                return {
                    tone: 'critical',
                    badge: t('failed.badge'),
                    title: t('failed.title'),
                    body: t('failed.body', { status: this.checkout.serviceStatus ?? t('failed.unknown-status') }),
                };
            case 'cancelled':
                return { tone: 'neutral', badge: t('cancelled.badge'), title: t('cancelled.title'), body: t('cancelled.body') };
            case 'processing':
                return { tone: 'warn', badge: this.intl.t('registry-bridge.checkout.still-confirming'), title: t('processing.title'), body: t('processing.body') };
            default:
                return null;
        }
    }

    get amountText() {
        const amount = this.checkout.amount;
        return this.phase === 'success' && amount ? this.intl.t('registry-bridge.purchase.success.paid', { amount: formatCurrency(amount, this.checkout.currency ?? 'USD') }) : null;
    }

    /** The badge and terms line of a completed subscription checkout; null for a one-time purchase. */
    get subscription() {
        const subscription = this.checkout.subscription;
        if (this.checkout.mode !== 'subscription' || !subscription) {
            return null;
        }
        const t = (key, params) => this.intl.t(`registry-bridge.purchase.subscription.${key}`, params);
        const interval = subscription.interval === 'year' ? 'year' : 'month';
        const price = this.intl.t(`registry-bridge.store.button.per-${interval}`, {
            price: formatCurrency(subscription.amount ?? 0, subscription.currency ?? this.checkout.currency ?? 'USD'),
        });
        const trialEnds = subscription.status === 'trialing' ? dateText(subscription.trial_ends_at ?? subscription.current_period_end) : null;
        const renews = dateText(subscription.current_period_end);
        return {
            badge: trialEnds ? t('trial-badge') : t('badge'),
            terms: trialEnds ? t('trial-terms', { price, date: trialEnds }) : renews ? t('terms', { price, date: renews }) : price,
        };
    }

    get error() {
        const error = this.extensionPurchase.lastError;
        const id = this.extension.public_id ?? this.extension.id;
        return error && (!error.extension || error.extension === id) ? error.message : null;
    }

    /** Close is held back while the payment is being confirmed, so the result is not missed. */
    get canClose() {
        return this.phase !== 'finalizing';
    }

    @action choose(interval) {
        this.extensionPurchase.chooseInterval(this.extension, interval);
    }

    @action close() {
        if (this.canClose) {
            this.extensionPurchase.closeCheckout();
        }
    }
}

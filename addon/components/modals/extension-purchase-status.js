import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { get } from '@ember/object';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import formatDate from '@fleetbase/ember-ui/utils/format-date';

function dateText(value) {
    const date = value ? new Date(value) : null;
    return date && !isNaN(date) ? formatDate(date, 'dd MMM yyyy') : null;
}

/**
 * After a checkout redirect (canvas C6): Finalizing while the hand-off is
 * polled, then Paid (Install now), Not completed or Cancelled (Try again), or
 * Still processing when the webhook has not landed in time. A subscription
 * checkout says Subscribed or Trial started, with the plan and the date of
 * the first charge or the renewal.
 */
export default class ModalsExtensionPurchaseStatusComponent extends Component {
    @service intl;

    get phase() {
        return get(this.args.options ?? {}, 'phase') ?? 'finalizing';
    }

    /** The badge and terms line of a completed subscription checkout; null for a one-time purchase. */
    get subscription() {
        const options = this.args.options ?? {};
        const subscription = get(options, 'subscription');
        if (get(options, 'mode') !== 'subscription' || !subscription) {
            return null;
        }

        const t = (key, params) => this.intl.t(`registry-bridge.purchase.subscription.${key}`, params);
        const interval = subscription.interval === 'year' ? 'year' : 'month';
        const price = this.intl.t(`registry-bridge.store.button.per-${interval}`, {
            price: formatCurrency(subscription.amount ?? 0, subscription.currency ?? get(options, 'currency') ?? 'USD'),
        });
        const trialEnds = subscription.status === 'trialing' ? dateText(subscription.trial_ends_at ?? subscription.current_period_end) : null;
        const renews = dateText(subscription.current_period_end);

        return {
            badge: trialEnds ? t('trial-badge') : t('badge'),
            terms: trialEnds ? t('trial-terms', { price, date: trialEnds }) : renews ? t('terms', { price, date: renews }) : price,
        };
    }
}

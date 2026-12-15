import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { guidFor } from '@ember/object/internals';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import { priceOf } from '../../utils/extension-state';

/**
 * The plans of a listing sold as a subscription, under its Subscribe button:
 * monthly or yearly (when it has both), what each costs, the free trial and
 * that it can be cancelled any time. The choice is what Subscribe checks out.
 * Renders nothing for other listings or once subscribed.
 *
 * @argument {Object} extension
 */
export default class RegistryPlanPickerComponent extends Component {
    @service extensionPurchase;
    @service intl;

    name = `${guidFor(this)}-plan`;

    get extension() {
        return this.args.extension ?? {};
    }

    get price() {
        return priceOf(this.extension);
    }

    get isShown() {
        return this.price.subscription && this.extension.is_purchased !== true;
    }

    get selected() {
        return this.extensionPurchase.intervalFor(this.extension);
    }

    get plans() {
        const t = (key, options) => this.intl.t(`registry-bridge.store.plans.${key}`, options);
        const monthly = this.price.plans.find((plan) => plan.interval === 'month');
        return this.price.plans.map((plan) => {
            // A yearly plan says what it saves against twelve monthly payments
            const saving = plan.interval === 'year' && monthly ? Math.round((1 - plan.amount / (monthly.amount * 12)) * 100) : 0;
            return {
                interval: plan.interval,
                label: t(plan.interval),
                price: this.intl.t(`registry-bridge.store.button.per-${plan.interval}`, { price: formatCurrency(plan.amount, this.price.currency) }),
                saving: saving > 0 ? t('saving', { percent: saving }) : null,
                checked: plan.interval === this.selected,
            };
        });
    }

    get hasChoice() {
        return this.plans.length > 1;
    }

    @action choose(interval) {
        this.extensionPurchase.chooseInterval(this.extension, interval);
    }
}

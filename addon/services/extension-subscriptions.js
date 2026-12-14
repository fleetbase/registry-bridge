import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import formatDate from '@fleetbase/ember-ui/utils/format-date';
import { PURCHASE_NAMESPACE } from './extension-purchase';
import { PERMISSIONS, subscriptionOf } from '../utils/extension-state';

function dateText(value) {
    const date = value ? new Date(value) : null;
    return date && !isNaN(date) ? formatDate(date, 'dd MMM yyyy') : null;
}

/**
 * The organization's subscriptions to extensions, through the Registry Service
 * (`~registry/v1/subscriptions/{id}/cancel|resume`, `~registry/v1/billing/portal`):
 * stop a renewal, undo that before the period ends, and open Stripe's portal
 * for the card and invoices. Subscribing is a checkout (`extension-purchase`).
 * Offered to users who may buy extensions; the registry does not know which
 * console user asks.
 */
export default class ExtensionSubscriptionsService extends Service {
    @service fetch;
    @service intl;
    @service notifications;
    @service modalsManager;
    @service abilities;
    @service registryContext;
    /** The subscription id a change is running for */
    @tracked busy = null;
    @tracked isOpeningPortal = false;

    /** Replaced in tests. */
    redirect = (url) => window.location.assign(url);

    get canManage() {
        return this.abilities.can(PERMISSIONS.purchase);
    }

    /**
     * Ask before stopping the renewal: the extension keeps working until the
     * paid period (or the trial) ends, then its licence lapses.
     *
     * @param {Object} extension
     * @param {Function} [onChanged] called with the subscription after the change
     */
    @action cancel(extension, onChanged) {
        const subscription = subscriptionOf(extension);
        if (!subscription?.canCancel) {
            return;
        }
        const t = (key, options) => this.intl.t(`registry-bridge.subscriptions.cancel.${key}`, options);
        const date = dateText(subscription.state === 'trialing' ? (subscription.trialEndsAt ?? subscription.periodEnd) : subscription.periodEnd);

        return this.modalsManager.confirm({
            title: t('title', { name: extension.name }),
            body: date ? t('body', { name: extension.name, date }) : t('body-undated', { name: extension.name }),
            acceptButtonText: t('accept'),
            acceptButtonScheme: 'danger',
            declineButtonText: t('keep'),
            confirm: async (modal) => {
                modal.startLoading();
                const changed = await this.change(extension, subscription, 'cancel');
                modal.done();
                if (changed && typeof onChanged === 'function') {
                    onChanged(changed);
                }
            },
        });
    }

    /** Undo a pending cancellation, before the period ends. */
    @action async resume(extension, onChanged) {
        const subscription = subscriptionOf(extension);
        if (!subscription?.canResume) {
            return;
        }
        const changed = await this.change(extension, subscription, 'resume');
        if (changed && typeof onChanged === 'function') {
            onChanged(changed);
        }
        return changed;
    }

    async change(extension, subscription, change) {
        this.busy = subscription.id;
        try {
            const changed = await this.fetch.post(`subscriptions/${encodeURIComponent(subscription.id)}/${change}`, {}, { namespace: PURCHASE_NAMESPACE });
            this.notifications.success(this.intl.t(`registry-bridge.subscriptions.${change}.done`, { name: extension.name }));
            this.registryContext.loadCounts();
            return changed ?? true;
        } catch (error) {
            this.notifications.error(error?.message ?? this.intl.t('registry-bridge.subscriptions.failed'));
            return null;
        } finally {
            this.busy = null;
        }
    }

    /** Send the user to Stripe's portal for the organization's card and invoices; Stripe brings them back here. */
    @action async openPortal() {
        this.isOpeningPortal = true;
        try {
            const { url } = await this.fetch.post('billing/portal', { return_url: window.location.href }, { namespace: PURCHASE_NAMESPACE });
            if (url) {
                this.redirect(url);
            }
            return url ?? null;
        } catch (error) {
            this.notifications.error(error?.message ?? this.intl.t('registry-bridge.subscriptions.portal-failed'));
            return null;
        } finally {
            this.isOpeningPortal = false;
        }
    }
}

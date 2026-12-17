import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { later } from '@ember/runloop';
import { planOf } from '../utils/extension-state';

export const PURCHASE_NAMESPACE = '~registry/v1';
/** Stripe appends these to the return URL (service contract); `purchase_return` is ours. */
export const HANDOFF_PARAM = 'handoff';
export const CANCELLED_PARAM = 'cancelled';
export const RETURN_PARAM = 'purchase_return';
export const HANDOFF_STORAGE_KEY = 'registry-bridge:purchase-handoff';

/** Hand-off polling: every 2 s for about a minute, then the purchase is left to the webhook. */
export const POLL_INTERVAL = 2000;
export const POLL_TIMEOUT = 60000;

function readStorage(key) {
    try {
        return JSON.parse(window.sessionStorage.getItem(key) ?? 'null');
    } catch {
        return null;
    }
}

function writeStorage(key, value) {
    try {
        if (value === null) {
            window.sessionStorage.removeItem(key);
        } else {
            window.sessionStorage.setItem(key, JSON.stringify(value));
        }
    } catch {
        // Private windows can refuse storage; the hand-off then comes back in the URL only
    }
}

function removeUrlParams(...names) {
    const url = new URL(window.location.href);
    names.forEach((name) => url.searchParams.delete(name));
    if (url.href !== window.location.href) {
        window.history.replaceState({ path: url.href }, '', url.href);
    }
}

/**
 * The URL Stripe sends the buyer back to: the current page with the panel's
 * extension and a return marker. Stripe adds `handoff` (and `cancelled=1`
 * when the buyer cancels); a stale one is dropped first.
 */
export function checkoutReturnUrl(href, extensionId) {
    const url = new URL(href);
    url.searchParams.set('extension_id', extensionId);
    url.searchParams.set(RETURN_PARAM, '1');
    url.searchParams.delete(HANDOFF_PARAM);
    url.searchParams.delete(CANCELLED_PARAM);
    return url.href;
}

/**
 * Buying or subscribing to a paid extension (E5b) through the Registry Service's hosted Stripe Checkout
 * (`POST ~registry/v1/purchases/checkout`), in a checkout sheet stacked over the extension's sheet: Choose a plan,
 * Pay on Stripe, Confirming, Ready. On the way back from Stripe, Confirming polls the hand-off until the service's
 * webhook has recorded the licence; then Ready offers Install now, and a payment that did not go through, a
 * cancelled checkout or one still being confirmed say so with Try again. A refusal (already licensed, publisher not
 * set up, hosting) is kept in `lastError` for the sheet to show.
 *
 * A listing sold as a subscription is subscribed to on the plan chosen in the sheet (`chooseInterval`; the
 * listing's first plan otherwise).
 */
export default class ExtensionPurchaseService extends Service {
    @service notifications;
    @service fetch;
    @service intl;
    @service urlSearchParams;
    @service extensionPanel;
    @service installJobs;
    @service registryContext;
    @tracked lastError = null;
    @tracked isStarting = false;
    /** The plan chosen per listing id, `month` or `year` */
    @tracked intervals = {};
    /**
     * The checkout sheet (E5b), or null: `{ extension, phase }`, phase `choose`, `finalizing`, `success`, `failed`,
     * `cancelled` or `processing`, with the outcome once known (receipt, amount, subscription, service status).
     */
    @tracked checkout = null;

    pollInterval = POLL_INTERVAL;
    pollTimeout = POLL_TIMEOUT;

    /** Replaced in tests. */
    redirect = (url) => window.location.assign(url);
    schedule = (fn, ms) => later(fn, ms);

    /** The plan a subscription checkout takes for this listing: the one chosen on its page, else its first. */
    intervalFor(extension) {
        const id = extension?.public_id ?? extension?.id;
        return planOf(extension, this.intervals[id] ?? null)?.interval ?? null;
    }

    @action chooseInterval(extension, interval) {
        const id = extension?.public_id ?? extension?.id;
        if (id) {
            this.intervals = { ...this.intervals, [id]: interval };
        }
    }

    /** Buy or Subscribe: the checkout sheet over the extension's sheet, at Choose a plan. */
    @action async startCheckout(extension) {
        if (!extension) {
            return null;
        }
        this.lastError = null;
        const id = extension.public_id ?? extension.id;
        const current = this.extensionPanel.current;
        if (!current || (current.public_id ?? current.id) !== id) {
            await this.extensionPanel.open(extension);
        }
        // An extension opened as its page has no sheet to stack on: the checkout opens on its own.
        this.checkout = { extension: this.extensionPanel.current ?? extension, phase: 'choose' };
        return this.checkout;
    }

    @action closeCheckout() {
        this.checkout = null;
        this.lastError = null;
    }

    /** Continue to Stripe, from Choose a plan or Try again. */
    @action continueCheckout() {
        const extension = this.checkout?.extension;
        return extension ? this.purchase(extension) : null;
    }

    /** Ready's Install now: the checkout closes and the install runs where the extension's sheet shows it. */
    @action installPurchased() {
        const extension = this.checkout?.extension;
        this.checkout = null;
        return extension ? this.installJobs.start('install', extension) : null;
    }

    /** Try again after a payment that did not go through or a cancelled checkout: back to Choose a plan. */
    @action retryCheckout() {
        if (this.checkout) {
            this.checkout = { extension: this.checkout.extension, phase: 'choose' };
        }
    }

    /**
     * Ask the service for a hosted checkout and send the buyer there.
     */
    @action async purchase(extension) {
        const extensionId = extension.public_id ?? extension.id;
        const interval = this.intervalFor(extension);
        const returnUrl = checkoutReturnUrl(window.location.href, extensionId);
        this.lastError = null;

        // The cutover freeze: the server refuses the checkout too
        if (this.registryContext.inMaintenance) {
            this.lastError = { extension: extensionId, message: this.registryContext.maintenanceMessage ?? this.intl.t('registry-bridge.maintenance.title') };
            return null;
        }
        this.isStarting = true;

        try {
            const payload = { extension: extensionId, return_url: returnUrl, cancel_url: returnUrl, ...(interval ? { interval } : {}) };
            const { url, handoff } = await this.fetch.post('purchases/checkout', payload, { namespace: PURCHASE_NAMESPACE });
            writeStorage(HANDOFF_STORAGE_KEY, { handoff, extension: extensionId, startedAt: Date.now() });
            this.redirect(url);
            return { url, handoff };
        } catch (error) {
            this.lastError = { extension: extensionId, message: error?.message ?? this.intl.t('registry-bridge.purchase.failed.title') };
            return null;
        } finally {
            this.isStarting = false;
        }
    }

    /**
     * Resume after a checkout redirect. Called once the console has loaded.
     *
     * @return {Promise<String|null>} the final status, or null when there was nothing to resume
     */
    @action async resume() {
        if (!this.urlSearchParams.get(RETURN_PARAM) && !this.urlSearchParams.get(HANDOFF_PARAM)) {
            return null;
        }

        const extensionId = this.urlSearchParams.get('extension_id');
        const stored = readStorage(HANDOFF_STORAGE_KEY);
        const handoff = this.urlSearchParams.get(HANDOFF_PARAM) || (stored && (!extensionId || stored.extension === extensionId) ? stored.handoff : null);
        const cancelled = this.urlSearchParams.get(CANCELLED_PARAM) === '1';
        removeUrlParams(HANDOFF_PARAM, CANCELLED_PARAM, RETURN_PARAM);
        writeStorage(HANDOFF_STORAGE_KEY, null);
        if (!handoff) {
            return null;
        }

        if (cancelled) {
            const extension = extensionId ? await this.extensionPanel.openById(extensionId) : null;
            this.showStatus({ phase: 'cancelled', extension, handoff });
            return 'cancelled';
        }

        return this.finalize(handoff, extensionId);
    }

    /**
     * Show Finalizing and poll the hand-off until it completes, expires, or
     * the timeout leaves it to the webhook.
     */
    async finalize(handoff, extensionId) {
        const extension = extensionId ? await this.extensionPanel.openById(extensionId) : null;
        this.showStatus({ phase: 'finalizing', extension, handoff });

        const started = Date.now();
        let result = { status: 'pending' };
        while (result.status === 'pending' && Date.now() - started < this.pollTimeout) {
            try {
                result = await this.fetch.get(`purchases/${encodeURIComponent(handoff)}`, {}, { namespace: PURCHASE_NAMESPACE });
            } catch (error) {
                result = { status: 'pending', message: error?.message };
            }
            if (result?.status === 'pending') {
                await new Promise((resolve) => this.schedule(resolve, this.pollInterval));
            }
        }

        const status = result?.status ?? 'pending';
        const phase = status === 'completed' ? 'success' : status === 'failed' ? 'failed' : 'processing';
        const refreshed = status === 'completed' ? await this.extensionPanel.reload() : extension;
        if (status === 'completed') {
            this.registryContext.loadCounts();
        }
        // The context may still have been loading when Finalizing opened
        await this.registryContext.load();
        this.checkout = {
            ...this.checkout,
            phase,
            extension: refreshed ?? extension,
            organizationName: this.registryContext.organizationName,
            receiptUrl: result?.receipt_url ?? null,
            serviceStatus: result?.service_status ?? null,
            amount: result?.purchase?.amount_total ?? null,
            currency: result?.purchase?.currency ?? result?.currency ?? null,
            // A subscription checkout: its status (trialing or active), plan and trial end
            mode: result?.mode ?? 'payment',
            subscription: result?.subscription ?? null,
        };

        return status;
    }

    showStatus({ phase, extension, handoff = null }) {
        this.checkout = { phase, extension, handoff, organizationName: this.registryContext.organizationName };
        return this.checkout;
    }
}

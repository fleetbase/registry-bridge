/**
 * What an extension card and the detail panel show for a Registry Service
 * listing: one of the card states (canvas C2) and the call to action in the
 * detail panel (canvas C4). Pure functions over the record's fields so they
 * can be tested without the app.
 *
 * Labels are returned as `{ key, params }` under `registry-bridge.*`; the
 * components translate them.
 */

export const CARD_STATES = ['free', 'paid', 'on-sale', 'installed', 'update', 'purchased', 'unavailable'];

/** Install blocks that mean "not on this instance" rather than "not yet": the card says so. */
export const UNAVAILABLE_CODES = ['hosting', 'no_release', 'needs_console_build', 'not_on_cloud', 'not_shipped'];

export const CTA = {
    INSTALL: 'install',
    PURCHASE: 'purchase',
    INSTALLED: 'installed',
    UPDATE: 'update',
    UNAUTHORIZED: 'unauthorized',
    AUTHOR: 'author',
    REGISTRATION: 'registration-required',
    BLOCKED: 'blocked',
};

export const PERMISSIONS = {
    install: 'registry-bridge install extension',
    uninstall: 'registry-bridge uninstall extension',
    purchase: 'registry-bridge purchase extension',
};

const label = (key, params = {}) => ({ key: `registry-bridge.${key}`, params });

function get(record, path) {
    return path.split('.').reduce((value, key) => (value === null || value === undefined ? undefined : value[key]), record);
}

function toNumber(value) {
    const number = Number(value);
    return Number.isFinite(number) ? number : 0;
}

/** How often a subscription plan bills. */
export const INTERVALS = ['month', 'year'];

/** Subscription statuses that mean it has ended (the registry's `Subscription::ENDED`). */
export const SUBSCRIPTION_ENDED = ['canceled', 'incomplete_expired', 'unpaid'];

function plansOf(extension = {}) {
    const plans = Array.isArray(extension.plans) ? extension.plans : [];
    return plans.filter((plan) => INTERVALS.includes(plan?.interval) && toNumber(plan?.amount) > 0).map((plan) => ({ interval: plan.interval, amount: toNumber(plan.amount) }));
}

/**
 * The price shown on a card: free, the list price, or the sale price with the
 * list price struck through. Amounts are in the currency's minor unit, as
 * `format-currency` expects.
 *
 * A listing sold as a subscription (`subscription: true`) has `plans`
 * (`{ interval, amount }`, monthly first), its first plan as `amount` and
 * `interval`, and `trialDays` before the first charge. Sales apply to
 * one-time prices only.
 */
export function priceOf(extension = {}) {
    const currency = extension.currency || 'USD';
    if (extension.payment_required !== true) {
        return { free: true, amount: 0, original: null, currency, subscription: false };
    }

    const plans = extension.price_model === 'subscription' ? plansOf(extension) : [];
    if (plans.length) {
        return {
            free: false,
            amount: plans[0].amount,
            original: null,
            currency,
            subscription: true,
            interval: plans[0].interval,
            plans,
            trialDays: Math.max(0, toNumber(extension.trial_days)),
        };
    }

    const price = toNumber(extension.price);
    const sale = toNumber(extension.sale_price);
    if (extension.on_sale === true && sale > 0 && sale < price) {
        return { free: false, amount: sale, original: price, currency, subscription: false };
    }

    return { free: false, amount: price, original: null, currency, subscription: false };
}

/** The plan billed every `interval`, else the listing's first plan; null when it is not a subscription. */
export function planOf(extension = {}, interval = null) {
    const price = priceOf(extension);
    if (!price.subscription) {
        return null;
    }
    return price.plans.find((plan) => plan.interval === interval) ?? price.plans[0];
}

/**
 * The organization's subscription to a listing, from its licence: what the
 * Purchased row says and which of Cancel and Resume it offers. Null when the
 * licence did not come from a subscription.
 *
 * `state` is one of `trialing`, `active`, `past_due` (a renewal failed and
 * Stripe is retrying), `ending` (set to end with the period) or `ended`.
 */
export function subscriptionOf(extension = {}) {
    const subscription = get(extension, 'meta.subscription');
    if (!subscription || typeof subscription !== 'object' || !subscription.id) {
        return null;
    }

    const expired = get(extension, 'meta.licence_state') === 'expired';
    const ended = expired || SUBSCRIPTION_ENDED.includes(subscription.status) || Boolean(subscription.ended_at);
    let state = subscription.status === 'trialing' ? 'trialing' : subscription.status === 'past_due' ? 'past_due' : 'active';
    if (ended) {
        state = 'ended';
    } else if (subscription.cancel_at_period_end === true) {
        state = 'ending';
    }

    return {
        id: subscription.id,
        state,
        status: subscription.status ?? null,
        interval: subscription.interval ?? null,
        amount: toNumber(subscription.amount),
        currency: subscription.currency || extension.currency || 'USD',
        periodEnd: subscription.current_period_end ?? null,
        trialEndsAt: subscription.trial_ends_at ?? null,
        endedAt: subscription.ended_at ?? get(extension, 'meta.licence.expires_at') ?? null,
        canCancel: !ended && subscription.cancel_at_period_end !== true,
        canResume: !ended && subscription.cancel_at_period_end === true,
    };
}

/** Why this instance cannot install the listing, when it is about the instance rather than a licence. */
export function unavailableReason(extension = {}) {
    const code = get(extension, 'meta.install_blocked_code');
    return extension.is_installed !== true && UNAVAILABLE_CODES.includes(code) ? get(extension, 'meta.install_blocked_reason') || null : null;
}

export function cardState(extension = {}) {
    if (extension.is_installed === true && extension.update_available === true) {
        return 'update';
    }
    if (extension.is_installed === true) {
        return 'installed';
    }
    if (UNAVAILABLE_CODES.includes(get(extension, 'meta.install_blocked_code'))) {
        return 'unavailable';
    }

    const price = priceOf(extension);
    if (!price.free && (extension.is_purchased === true || extension.is_licensed === true)) {
        return 'purchased';
    }
    if (!price.free && price.original !== null) {
        return 'on-sale';
    }

    return price.free ? 'free' : 'paid';
}

/**
 * Everything a card renders besides the record's own text: the state, the
 * price badge, the state badges (an unavailable listing's badge carries the
 * reason as `help`) and the footer action.
 *
 * `action.kind` is what the card does when the action is pressed:
 * `details` (open the panel), `install`, `update` or `none`.
 */
export function cardModel(extension = {}) {
    const state = cardState(extension);
    const price = priceOf(extension);
    const latest = extension.latest_version || extension.current_bundle_version || extension.version;
    const hosting = get(extension, 'meta.hosting');
    const badges = [];
    let priceBadge = price.free
        ? { label: label('card.free'), status: 'success' }
        : { amount: price.amount, original: price.original, currency: price.currency, interval: price.interval ?? null, status: 'info' };
    let action = { kind: 'details', label: label('card.view-details'), type: 'default' };

    switch (state) {
        case 'on-sale':
            badges.push({ label: label('card.on-sale'), status: 'warning' });
            break;
        case 'installed':
            badges.push({ label: label('card.installed'), status: 'success' });
            action = { kind: 'none', label: label('card.installed'), type: 'default', disabled: true };
            break;
        case 'update':
            badges.push({ label: label('card.update', { version: latest }), status: 'info' });
            if (extension.installed_version) {
                badges.push({ label: label('card.installed-version', { version: extension.installed_version }), status: 'success' });
            }
            action = { kind: 'update', label: label('card.update-to', { version: latest }), type: 'primary', permission: PERMISSIONS.install };
            break;
        case 'purchased':
            // Bought, or given access by the publisher (a grant)
            priceBadge = { label: label(extension.is_subscribed === true ? 'card.subscribed' : extension.is_purchased === true ? 'card.purchased' : 'card.licensed'), status: 'success' };
            badges.push({ label: label('card.ready-to-install'), status: 'info' });
            action =
                extension.is_installable === false
                    ? { kind: 'details', label: label('card.view-details'), type: 'default' }
                    : { kind: 'install', label: label('card.install'), type: 'primary', permission: PERMISSIONS.install };
            break;
        case 'unavailable':
            badges.push({
                label: label(get(extension, 'meta.install_blocked_code') === 'not_on_cloud' ? 'card.not-on-cloud' : 'card.unavailable'),
                status: 'warning',
                help: unavailableReason(extension),
            });
            break;
    }

    if (get(extension, 'meta.publisher.is_verified') === true) {
        badges.push({ label: label('card.verified'), status: 'default' });
    }

    if (hosting === 'self_hosted' || hosting === 'cloud') {
        badges.push({ label: label(hosting === 'cloud' ? 'card.cloud-only' : 'card.self-hosted-only'), status: 'default' });
    }

    return { state, priceBadge, badges, action, version: latest || null, unavailableReason: unavailableReason(extension) };
}

/**
 * The call to action in the detail panel (canvas C4 CTA matrix).
 *
 * @param {Object} extension
 * @param {Object} context
 * @param {Boolean} context.canInstall the user may install, update and uninstall
 * @param {Boolean} context.canPurchase the user may purchase
 * @return {{ kind: String, permission?: String, reason?: String, code?: String, version?: String, installedVersion?: String }}
 */
export function detailCta(extension = {}, { canInstall = true, canPurchase = true } = {}) {
    const latest = extension.latest_version || extension.current_bundle_version || extension.version || null;
    const reason = get(extension, 'meta.install_blocked_reason') || null;
    const code = get(extension, 'meta.install_blocked_code') || null;

    if (extension.is_author === true) {
        return { kind: CTA.AUTHOR };
    }

    if (extension.is_installed === true) {
        if (extension.update_available !== true) {
            return { kind: CTA.INSTALLED, version: extension.installed_version || latest };
        }
        if (!canInstall) {
            return { kind: CTA.UNAUTHORIZED, permission: PERMISSIONS.install };
        }
        return { kind: CTA.UPDATE, version: latest, installedVersion: extension.installed_version || null };
    }

    if (code === 'licence_required' && get(extension, 'meta.purchase_available') === true) {
        // Nobody should pay for an extension this Fleetbase cannot run: the verdict comes before Buy
        const verdict = get(extension, 'meta.compatibility.verdict');
        if (verdict === 'needs_update' || verdict === 'unavailable') {
            return { kind: CTA.BLOCKED, reason: null, code: get(extension, 'meta.compatibility.reason') || code };
        }
        return canPurchase ? { kind: CTA.PURCHASE } : { kind: CTA.UNAUTHORIZED, permission: PERMISSIONS.purchase };
    }

    if (extension.is_installable === false || reason) {
        if (code === 'not_registered') {
            return { kind: CTA.REGISTRATION, reason, code };
        }
        return { kind: CTA.BLOCKED, reason: reason || null, code };
    }

    if (!canInstall) {
        return { kind: CTA.UNAUTHORIZED, permission: PERMISSIONS.install };
    }

    return { kind: CTA.INSTALL, version: latest };
}

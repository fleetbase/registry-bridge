import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { guidFor } from '@ember/object/internals';
import { htmlSafe } from '@ember/template';
import formatDate from '@fleetbase/ember-ui/utils/format-date';
import { PERMISSIONS, subscriptionOf } from '../../utils/extension-state';
import { isVerified } from '../../utils/store-model';
import locateExtension from '../../utils/extension-location';

/**
 * One row of the Library's table (E6c, E8a): the extension, then in All and Installed its status, plan, version
 * and receipt, or in Purchased its plan, whether it is installed here and its receipt; then the action (Open,
 * Update, Install) and the ⋯ menu (Details, Receipt, Cancel or Keep a subscription, Remove…). Remove asks on the
 * row what stops and what stays; while the uninstall runs the row dims with a thin bar, and a failure stays under
 * the row with Try again.
 *
 * A subscription's plan says when it renews, when its trial or its last period ends; one whose payment failed is
 * flagged, with what to do in its tooltip.
 *
 * @argument {Object} extension
 * @argument {String} [variant] all (default) | purchased
 * @argument {Function} [onChanged] called after a subscription was cancelled or resumed
 */
export default class RegistryLibraryRowComponent extends Component {
    @service installJobs;
    @service abilities;
    @service hostRouter;
    @service extensionPanel;
    @service universe;
    @service intl;
    @service extensionSubscriptions;
    @tracked confirming = false;
    @tracked menuOpen = false;

    popoverId = `${guidFor(this)}-remove`;
    menuId = `${guidFor(this)}-menu`;

    get extension() {
        return this.args.extension ?? {};
    }

    get isPurchasedView() {
        return this.args.variant === 'purchased';
    }

    get verified() {
        return isVerified(this.extension);
    }

    /** "Fleet-Ops → Settings → LocoNav" for an installed extension, else its one-line description. */
    get note() {
        if (this.extension.is_installed === true) {
            const location = locateExtension(this.universe, this.extension);
            if (location) {
                return location.path.join(' → ');
            }
        }
        return this.extension.subtitle || this.extension.description || null;
    }

    get licence() {
        return this.extension.meta?.licence ?? null;
    }

    /** The organization paid for this extension: a paid licence, or one that came with a purchase. */
    get hasPaidLicence() {
        const licence = this.licence;
        return Boolean(licence) && (licence.kind === 'paid' || Boolean(licence.purchase));
    }

    get subscription() {
        return subscriptionOf(this.extension);
    }

    /** Free, Bought, Renews <date>, Refunded or Revoked: what the organization has, in plain words. */
    get plan() {
        const t = (key, options) => this.intl.t(`registry-bridge.store.library.plan.${key}`, options);
        if (this.subscription) {
            return this.subscriptionPlan;
        }
        // What the organization bought decides, not today's price: a paid licence stays Bought (or
        // Renews, Refunded, Revoked) after its extension turns free.
        if (this.extension.payment_required !== true && !this.hasPaidLicence) {
            return t('free');
        }
        const state = this.extension.meta?.licence_state;
        if (state === 'refunded' || state === 'revoked') {
            return t(state);
        }
        const expires = this.licence?.expires_at;
        const date = expires ? new Date(expires) : null;
        return date && !isNaN(date) ? t('renews', { date: formatDate(date, 'dd MMM yyyy') }) : t('bought');
    }

    /** Monthly or Yearly, then trial ends, renews, ends or ended with the date. */
    get subscriptionPlan() {
        const subscription = this.subscription;
        const t = (key, options) => this.intl.t(`registry-bridge.store.library.plan.${key}`, options);
        const dateOf = (value) => {
            const date = value ? new Date(value) : null;
            return date && !isNaN(date) ? formatDate(date, 'dd MMM yyyy') : null;
        };
        const plan = subscription.interval === 'year' ? t('yearly') : t('monthly');
        const key = { trialing: 'trial-ends', active: 'renews', past_due: 'past-due', ending: 'ends', ended: 'ended' }[subscription.state];
        const date = dateOf(
            subscription.state === 'ended' ? subscription.endedAt : subscription.state === 'trialing' ? (subscription.trialEndsAt ?? subscription.periodEnd) : subscription.periodEnd
        );
        if (!date && key !== 'ended' && key !== 'past-due') {
            return plan;
        }
        return t(`subscription.${key}`, { plan, date: date ?? '' });
    }

    /** Cancel or Resume, for users who may buy extensions, in Purchased only. */
    get subscriptionAction() {
        const subscription = this.subscription;
        if (!subscription || !this.extensionSubscriptions.canManage) {
            return null;
        }
        if (subscription.canCancel) {
            return 'cancel';
        }
        return subscription.canResume ? 'resume' : null;
    }

    /** A subscription whose payment failed: the plan is flagged, with what to do in its tooltip. */
    get paymentFailed() {
        return this.subscription?.state === 'past_due' ? this.intl.t('registry-bridge.store.library.subscription-note.past_due') : null;
    }

    get isChanging() {
        return this.subscription !== null && this.extensionSubscriptions.busy === this.subscription.id;
    }

    @action cancelSubscription() {
        this.menuOpen = false;
        return this.extensionSubscriptions.cancel(this.extension, this.args.onChanged);
    }

    @action resumeSubscription() {
        this.menuOpen = false;
        return this.extensionSubscriptions.resume(this.extension, this.args.onChanged);
    }

    /** All and Installed: Installed, Update ready or Not installed. */
    get status() {
        const t = (key) => this.intl.t(`registry-bridge.store.library.status.${key}`);
        if (this.extension.is_installed !== true) {
            return { text: t('not-installed'), tone: 'neutral' };
        }
        return this.extension.update_available === true ? { text: t('update'), tone: 'info' } : { text: t('installed'), tone: 'ok' };
    }

    /** Purchased: whether it is installed here, with its version. */
    get here() {
        if (this.extension.is_installed !== true) {
            return { text: this.intl.t('registry-bridge.store.library.status.not-installed'), tone: 'neutral' };
        }
        const version = this.extension.installed_version;
        return { text: version ? this.intl.t('registry-bridge.purchased.status.installed', { version }) : this.intl.t('registry-bridge.store.library.status.installed'), tone: 'ok' };
    }

    /** The installed version, with the one an update brings: "0.6.2 → 0.7.0"; nothing when not installed. */
    get version() {
        const installed = this.extension.is_installed === true ? this.extension.installed_version : null;
        if (!installed) {
            return null;
        }
        return this.extension.update_available === true && this.extension.latest_version ? `${installed} → ${this.extension.latest_version}` : installed;
    }

    get receiptUrl() {
        const url = this.licence?.receipt_url ?? this.extension.meta?.receipt_url;
        return typeof url === 'string' && /^https?:\/\//i.test(url) ? url : null;
    }

    get canRemove() {
        return this.extension.is_installed === true && this.abilities.can(PERMISSIONS.uninstall);
    }

    get removal() {
        return this.installJobs.removalFor(this.extension);
    }

    get barStyle() {
        return htmlSafe(`width:${Math.max(4, this.removal?.percent ?? 0)}%`);
    }

    get failure() {
        const failure = this.installJobs.failureFor(this.extension);
        return failure?.action === 'uninstall' ? failure : null;
    }

    get canSeeDetails() {
        return this.installJobs.canSeeDetails('uninstall');
    }

    /** What stops and what stays, for the popover. */
    get effect() {
        const name = this.extension.name;
        const where = this.extension.is_installed === true ? locateExtension(this.universe, this.extension)?.path?.[0] : null;
        const key = this.extension.is_subscribed === true ? 'subscription' : this.extension.payment_required === true ? 'paid' : where ? 'in-app' : 'default';
        return this.intl.t(`registry-bridge.store.library.remove.effect.${key}`, { name, app: where ?? '' });
    }

    @action open() {
        this.menuOpen = false;
        return this.extensionPanel.open(this.extension);
    }

    @action toggleMenu() {
        this.menuOpen = !this.menuOpen;
    }

    @action closeMenu(event) {
        if (!event || !event.currentTarget.contains(event.relatedTarget)) {
            this.menuOpen = false;
        }
    }

    @action askRemove() {
        this.menuOpen = false;
        this.confirming = true;
    }

    @action closeConfirm() {
        this.confirming = false;
    }

    @action onKeydown(event) {
        if (event.key === 'Escape') {
            this.confirming = false;
            this.menuOpen = false;
        }
    }

    @action focusFirst(element) {
        element.querySelector('button')?.focus();
    }

    @action remove() {
        this.confirming = false;
        return this.installJobs.start('uninstall', this.extension);
    }

    @action retry() {
        this.installJobs.dismiss(this.extension);
        return this.installJobs.start('uninstall', this.extension);
    }

    @action dismiss() {
        this.installJobs.dismiss(this.extension);
    }
}

import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';
import { guidFor } from '@ember/object/internals';
import { task } from 'ember-concurrency';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import { PERMISSIONS, priceOf } from '../../utils/extension-state';
import { isVerified, screenshotsOf } from '../../utils/store-model';
import locateExtension from '../../utils/extension-location';
import sanitizeHtml from '../../utils/sanitize-html';

export const TABS = ['overview', 'whats-new', 'support'];

/**
 * `Registry::ExtensionDetail` — one extension (E3a): the header with its install button and the ⋯ menu (open it
 * where it lives, docs, remove), the install under way (E4a) or its failure, then Overview, What's new and Support
 * beside a facts column (how it works with this Fleetbase, version, price, help and links).
 *
 * The same body is the extension's sheet over a list and its page in a window of its own.
 *
 *     <Registry::ExtensionDetail @extension={{this.extension}} @onClose={{this.close}} @onOpenPage={{this.openPage}} />
 *
 * @argument {Object} extension
 * @argument {Function} [onClose] shows × (the sheet)
 * @argument {Function} [onOpenPage] shows ↗: open it in a window of its own (the sheet)
 */
export default class RegistryExtensionDetailComponent extends Component {
    @service installJobs;
    @service abilities;
    @service store;
    @service universe;
    @service hostRouter;
    @service intl;

    @tracked tab = 'overview';
    @tracked confirmingRemove = false;
    @tracked menuOpen = false;
    @tracked more = [];

    menuId = `${guidFor(this)}-menu`;
    removeId = `${guidFor(this)}-remove`;
    #loadedFor = null;

    get extension() {
        return this.args.extension ?? null;
    }

    get tabs() {
        return TABS.map((id) => ({ id, current: id === this.tab }));
    }

    /** The listing's promotional text comes from the publisher, so it is sanitised before it is rendered as HTML. */
    get promotionalHtml() {
        return htmlSafe(sanitizeHtml(this.extension?.promotional_text));
    }

    get verified() {
        return isVerified(this.extension);
    }

    get publisher() {
        return this.extension?.publisher_name ?? this.extension?.meta?.publisher?.name ?? null;
    }

    get addsTo() {
        const targets = this.extension?.adds_to;
        return Array.isArray(targets) ? targets.map((target) => target?.name).filter(Boolean) : [];
    }

    get highlights() {
        return Array.isArray(this.extension?.highlights) ? this.extension.highlights.filter(Boolean) : [];
    }

    get setupSteps() {
        return Array.isArray(this.extension?.setup_steps) ? this.extension.setup_steps.filter(Boolean) : [];
    }

    get screenshots() {
        return screenshotsOf(this.extension);
    }

    get releaseNotes() {
        return this.extension?.meta?.latest_release?.notes ?? null;
    }

    /** The listing's releases. `meta.versions` is where an API from before the `versions` attribute put them. */
    get versions() {
        const versions = this.extension?.versions ?? this.extension?.meta?.versions;
        return Array.isArray(versions) ? versions.slice(0, 10) : [];
    }

    get links() {
        const e = this.extension ?? {};
        return [
            ['website', e.website_url],
            ['support', e.support_url],
            ['privacy', e.privacy_policy_url],
            ['terms', e.tos_url],
            ['source', e.repo_url],
        ]
            .filter(([, url]) => typeof url === 'string' && /^https?:\/\//i.test(url))
            .map(([id, url]) => ({ id, url }));
    }

    /** Free, or what it costs: "$120", "$49/mo". */
    get priceText() {
        const price = priceOf(this.extension ?? {});
        if (price.free) {
            return this.intl.t('registry-bridge.store.library.plan.free');
        }
        const amount = formatCurrency(price.amount, price.currency);
        return price.subscription ? this.intl.t(`registry-bridge.store.button.per-${price.interval}`, { price: amount }) : amount;
    }

    get facts() {
        const e = this.extension ?? {};
        const t = (key, options) => this.intl.t(`registry-bridge.store.page.facts.${key}`, options);
        const languages = Array.isArray(e.languages) && e.languages.length ? e.languages.join(', ') : null;
        const installed = e.is_installed === true && e.installed_version;
        return [
            { label: t('version'), value: installed ? t('version-installed', { version: e.installed_version }) : e.latest_version },
            { label: t('updated'), value: e.updatedAgo ?? null },
            { label: t('languages'), value: languages },
            { label: t('adds-to'), value: this.addsTo.join(', ') || null },
            { label: t('category'), value: e.category_name ?? null },
            { label: t('price'), value: this.extension ? this.priceText : null },
        ].filter((fact) => fact.value);
    }

    /** The header's badge: Installed, or Update ready. */
    get badge() {
        const e = this.extension ?? {};
        if (e.is_installed !== true) {
            return null;
        }
        const t = (key) => this.intl.t(`registry-bridge.store.library.status.${key}`);
        return e.update_available === true ? { text: t('update'), tone: 'info' } : { text: t('installed'), tone: 'ok' };
    }

    get failure() {
        return this.installJobs.failureFor(this.extension);
    }

    get canSeeDetails() {
        return this.installJobs.canSeeDetails(this.failure?.action);
    }

    /** Where the installed extension shows up in the console, as `Fleet-Ops → Settings → LocoNav`. */
    get location() {
        return this.extension?.is_installed === true ? locateExtension(this.universe, this.extension) : null;
    }

    get locationPath() {
        return this.location?.path?.join(' › ') ?? null;
    }

    /** "Open in Fleet-Ops" in the ⋯ menu. */
    get openInLabel() {
        const app = this.location?.path?.[0];
        return app ? this.intl.t('registry-bridge.store.page.open-in', { app }) : null;
    }

    get canRemove() {
        return this.extension?.is_installed === true && this.abilities.can(PERMISSIONS.uninstall);
    }

    get docsUrl() {
        return this.links.find((link) => link.id === 'website')?.url ?? null;
    }

    get hasMenu() {
        return Boolean(this.openInLabel || this.docsUrl || this.canRemove);
    }

    /** A running uninstall: the header shows "Removing…" instead of the buttons. */
    get removal() {
        return this.installJobs.removalFor(this.extension);
    }

    /** What stops and what stays, as in the library's popover. */
    get removeEffect() {
        const name = this.extension?.name;
        const app = this.location?.path?.[0] ?? null;
        const key = this.extension?.is_subscribed === true ? 'subscription' : this.extension?.payment_required === true ? 'paid' : app ? 'in-app' : 'default';
        return this.intl.t(`registry-bridge.store.library.remove.effect.${key}`, { name, app: app ?? '' });
    }

    // ── More like this ─────────────────────────────────────────────────

    /** Loads "More like this" once per extension shown. */
    @action loadMoreFor() {
        const id = this.extension?.id;
        if (id && id !== this.#loadedFor) {
            this.#loadedFor = id;
            this.tab = 'overview';
            this.confirmingRemove = false;
            this.menuOpen = false;
            this.loadMore.perform();
        }
    }

    /** "More like this": the same category, without this extension. */
    @task({ restartable: true }) *loadMore() {
        this.more = [];
        const category = this.extension?.category?.id ?? this.extension?.category_uuid;
        if (!category) {
            return;
        }
        try {
            const records = yield this.store.query('registry-extension', { explore: 1, category, limit: 5 });
            this.more = records
                .slice()
                .filter((record) => record.id !== this.extension?.id)
                .slice(0, 4);
        } catch {
            this.more = [];
        }
    }

    // ── Actions ────────────────────────────────────────────────────────

    @action selectTab(tab) {
        this.tab = TABS.includes(tab) ? tab : 'overview';
    }

    @action retry() {
        const failure = this.failure;
        this.installJobs.dismiss(this.extension);
        return this.installJobs.start(['update', 'uninstall'].includes(failure?.action) ? failure.action : 'install', this.extension);
    }

    @action dismissFailure() {
        this.installJobs.dismiss(this.extension);
    }

    @action toggleMenu() {
        this.menuOpen = !this.menuOpen;
    }

    @action closeMenu(event) {
        if (!event || !event.currentTarget.contains(event.relatedTarget)) {
            this.menuOpen = false;
        }
    }

    @action openIn() {
        this.menuOpen = false;
        const location = this.location;
        return this.hostRouter.transitionTo(location.route, ...location.models, { queryParams: location.queryParams });
    }

    @action askRemove() {
        this.menuOpen = false;
        this.confirmingRemove = true;
    }

    @action cancelRemove() {
        this.confirmingRemove = false;
    }

    @action onKeydown(event) {
        if (event.key === 'Escape' && (this.confirmingRemove || this.menuOpen)) {
            event.stopPropagation();
            this.confirmingRemove = false;
            this.menuOpen = false;
        }
    }

    @action focusFirst(element) {
        element.querySelector('button, a')?.focus();
    }

    @action remove() {
        this.confirmingRemove = false;
        this.installJobs.dismiss(this.extension);
        return this.installJobs.start('uninstall', this.extension);
    }
}

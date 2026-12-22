import Component from '@glimmer/component';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { next } from '@ember/runloop';

/**
 * `Registry::ShellContext` — the store page's place in the Map-Canvas+ context bar (N1–N5): its crumbs, which also
 * title its window and workspace tab, and the store's status chips (updates ready, registry paused, not registered).
 *
 *     <Registry::ShellContext @crumbs={{array (t "registry-bridge.store.nav.installed")}} />
 *
 * `@crumbs` follow the "Extensions" crumb; each is a label or `{ label, route, models }`. The bar is set after
 * render and again after each transition, which clears what a page set before it.
 */
export default class RegistryShellContextComponent extends Component {
    @service contextBar;
    @service registryContext;
    @service hostRouter;
    @service intl;

    constructor() {
        super(...arguments);
        this.hostRouter.on('routeDidChange', this, this.queue);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.hostRouter.off('routeDidChange', this, this.queue);
    }

    get crumbs() {
        const own = (this.args.crumbs ?? []).filter(Boolean);
        return [{ label: this.intl.t('registry-bridge.store.nav.label'), route: 'console.extensions' }, ...own];
    }

    get chips() {
        const context = this.registryContext;
        const chips = [];
        if (context.inMaintenance) {
            chips.push({ label: this.intl.t('registry-bridge.store.context.paused'), tone: 'warn' });
        } else if (context.loaded && context.usesService && !context.registered) {
            chips.push({ label: this.intl.t('registry-bridge.store.context.not-registered'), tone: 'warn' });
        }

        const updates = context.countOf('updates');
        if (updates > 0) {
            chips.push({ label: this.intl.t('registry-bridge.store.context.updates', { count: updates }), tone: 'info' });
        }
        return chips;
    }

    /** What the bar shows; a change re-sets it. */
    get signature() {
        return JSON.stringify([this.crumbs, this.chips]);
    }

    /** After this render: the bar is drawn in the same one, so it is not changed under it. */
    @action queue() {
        next(this, this.sync);
    }

    sync() {
        if (this.isDestroying || this.isDestroyed) {
            return;
        }
        this.contextBar.setCrumbs(this.crumbs);
        this.contextBar.setChips(this.chips);
    }
}

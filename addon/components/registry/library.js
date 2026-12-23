import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { VIEWS } from '../../services/library';

/**
 * `Registry::Library` — the Library (E6c): All, Installed, Updates and Purchased as one segmented control over the
 * same lists, with search, Manage billing and a way back to Discover. All and Installed are one table (status,
 * plan, version, receipt); Updates is the updates table with selection and release notes (E7b); Purchased is the
 * table of plans and where each is installed (E8a).
 *
 *     <Registry::Library @view="updates" />
 *
 * @argument {String} view all | installed | updates | purchased
 */
export default class RegistryLibraryComponent extends Component {
    @service library;
    @service registryContext;
    @service extensionSubscriptions;
    @service intl;

    get view() {
        return VIEWS.includes(this.args.view) ? this.args.view : 'all';
    }

    get views() {
        const routes = { all: 'library', installed: 'installed', updates: 'updates', purchased: 'purchased' };
        return VIEWS.filter((view) => (view === 'purchased' ? this.library.canSeePurchased : view === 'all' || this.library.canSeeInstalled)).map((view) => ({
            id: view,
            route: routes[view],
            current: view === this.view,
            count: this.library.countOf(view),
            attention: view === 'updates' && this.library.countOf('updates') > 0,
        }));
    }

    get crumbs() {
        const t = (key) => this.intl.t(`registry-bridge.store.nav.${key}`);
        return this.view === 'all' ? [t('library')] : [t('library'), t(this.view)];
    }

    get rows() {
        return this.library.rowsOf(this.view);
    }

    get isPurchased() {
        return this.view === 'purchased';
    }

    get organizationName() {
        return this.registryContext.organizationName ?? null;
    }

    /** Nothing in this view at all (not merely nothing matching the search). */
    get isEmpty() {
        return this.library.loaded && this.library.rowsOf(this.view).length === 0 && !this.library.query;
    }

    @action search(event) {
        this.library.setQuery(event.target.value);
    }

    @action retry() {
        return this.library.load.perform();
    }

    @action changed() {
        return this.library.load.perform();
    }
}

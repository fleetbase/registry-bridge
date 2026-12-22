import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

const LIBRARY_ROUTES = ['library', 'installed', 'updates', 'purchased'];

/**
 * The store's two places, Discover and Library (E6c), as a switch in the store window's bar. The extension page
 * belongs to Discover; Installed, Updates and Purchased are views of the Library, which counts the updates ready.
 * Replaces the module sidebar (the application route switches it off).
 */
export default class RegistryStoreNavComponent extends Component {
    @service registryContext;
    @service abilities;
    @service hostRouter;

    get canSeeLibrary() {
        return this.abilities.can('registry-bridge list extension-install') || this.abilities.can('registry-bridge list extension-purchase');
    }

    /** Library while one of its views is open, else Discover (the catalog, a category, an extension's page). */
    get place() {
        const route = (this.hostRouter.currentRouteName ?? '').replace(/^console\.extensions\./, '').split('.')[0];
        return LIBRARY_ROUTES.includes(route) ? 'library' : 'discover';
    }

    get tabs() {
        const tabs = [{ id: 'discover', route: 'explore', currentWhen: 'explore extension', count: null }];
        if (this.canSeeLibrary) {
            tabs.push({ id: 'library', route: 'library', currentWhen: LIBRARY_ROUTES.join(' '), count: this.registryContext.countOf('updates') || null });
        }
        return tabs.map((tab) => ({ ...tab, current: tab.id === this.place }));
    }
}

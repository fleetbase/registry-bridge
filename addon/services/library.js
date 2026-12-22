import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { task, all } from 'ember-concurrency';
import { subscriptionOf } from '../utils/extension-state';

export const NAMESPACE = '~registry/v1';
export const VIEWS = ['all', 'installed', 'updates', 'purchased'];

/** Whether an extension matches the Library's search: its name, publisher, category or slug. */
export function matchesQuery(extension, query) {
    const needle = (query ?? '').trim().toLowerCase();
    if (!needle) {
        return true;
    }
    return [extension.name, extension.publisher_name, extension.category_name, extension.slug].some((value) => typeof value === 'string' && value.toLowerCase().includes(needle));
}

/**
 * The Library (E6c): what this Fleetbase has installed and what its registry organization bought, in one place.
 * All, Installed, Updates and Purchased are views of the same two lists, loaded once for all four, so their counts
 * and rows agree. Each list is only asked for when the user may see it.
 */
export default class LibraryService extends Service {
    @service fetch;
    @service abilities;
    @service registryContext;
    @service extensionSubscriptions;

    @tracked installed = [];
    @tracked purchased = [];
    @tracked error = null;
    @tracked loaded = false;
    /** The Library's search, shared by its four views. */
    @tracked query = '';

    get canSeeInstalled() {
        return this.abilities.can('registry-bridge list extension-install');
    }

    get canSeePurchased() {
        return this.abilities.can('registry-bridge list extension-purchase');
    }

    get isLoading() {
        return this.load.isRunning && !this.loaded;
    }

    /** Installed first, then what was bought and is not installed, each once. A bought one that is installed keeps its licence. */
    get all() {
        const byId = new Map();
        for (const extension of this.installed ?? []) {
            byId.set(extension.id, extension);
        }
        for (const extension of this.purchased ?? []) {
            const installed = byId.get(extension.id);
            if (!installed) {
                byId.set(extension.id, extension);
            } else if (!installed.meta?.licence && extension.meta?.licence) {
                // The installed record may not carry the licence; the purchased one does.
                byId.set(extension.id, extension);
            }
        }
        return [...byId.values()];
    }

    get updates() {
        return (this.installed ?? []).filter((extension) => extension.update_available === true);
    }

    /** The rows of a view, searched. */
    rowsOf(view) {
        const rows = view === 'installed' ? this.installed : view === 'updates' ? this.updates : view === 'purchased' ? this.purchased : this.all;
        return (rows ?? []).filter((extension) => matchesQuery(extension, this.query));
    }

    /** A view's count: from the lists once loaded, else the registry's counts. */
    countOf(view) {
        if (this.loaded) {
            return view === 'installed' ? this.installed.length : view === 'updates' ? this.updates.length : view === 'purchased' ? this.purchased.length : this.all.length;
        }
        return view === 'all' ? null : this.registryContext.countOf(view);
    }

    /** Manage billing (Stripe's portal), once the organization subscribes to something and the user may buy. */
    get canManageBilling() {
        return this.extensionSubscriptions.canManage && (this.purchased ?? []).some((extension) => subscriptionOf(extension) !== null);
    }

    @action setQuery(query) {
        this.query = query ?? '';
    }

    @task({ restartable: true }) *load() {
        this.error = null;
        const get = (path) => this.fetch.get(path, {}, { namespace: NAMESPACE, normalizeToEmberData: true, modelType: 'registry-extension' });
        try {
            const [installed, purchased] = yield all([
                this.canSeeInstalled ? get('registry-extensions/installed') : Promise.resolve([]),
                this.canSeePurchased ? get('registry-extensions/purchased') : Promise.resolve([]),
            ]);
            this.installed = toArray(installed);
            this.purchased = toArray(purchased);
            this.loaded = true;
            // A refund, revoke or a new install changes the counts; keep the store's chips in step with the list.
            this.registryContext.loadCounts();
        } catch (error) {
            this.error = error;
        }
    }
}

function toArray(records) {
    if (!records) {
        return [];
    }
    return typeof records.toArray === 'function' ? records.toArray() : Array.from(records);
}

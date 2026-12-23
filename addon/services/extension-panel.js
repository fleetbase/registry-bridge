import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import isModel from '@fleetbase/ember-core/utils/is-model';

/** The URL parameter that keeps an open extension sheet across a reload (and a checkout's return). */
export const PANEL_PARAM = 'extension_id';

export const PAGE_ROUTE = 'console.extensions.extension';
export const STORE_ROUTE = 'console.extensions';
export const DISCOVER_ROUTE = 'console.extensions.explore.index';

/** Put a parameter in the address (or take it out) without a new history entry or a transition. */
export function setUrlParam(name, value, win = typeof window === 'undefined' ? null : window) {
    if (!win) {
        return;
    }
    const url = new URL(win.location.href);
    if (value === null || value === undefined) {
        url.searchParams.delete(name);
    } else {
        url.searchParams.set(name, value);
    }
    if (url.href !== win.location.href) {
        win.history.replaceState(win.history.state, '', url.href);
    }
}

/**
 * The extension sheet (E3a): an extension opened from Discover, a category, the Library or the jobs panel slides
 * over the list as a sheet, in the store's window. `current` is what the sheet shows; it is first the record the
 * list had, then the full listing once it has loaded. From anywhere outside the store, opening one goes to Discover
 * first. `?extension_id=` keeps the sheet across a reload and a checkout's return.
 *
 * The extension's page (`extension/:id`) stays for links and "Open in its own window"; there an extension opens as
 * its page.
 */
export default class ExtensionPanelService extends Service {
    @service fetch;
    @service hostRouter;
    /** The extension last opened or loaded, for reload() after a purchase. */
    @tracked extension = null;
    /** The extension the sheet shows, or null when it is closed. */
    @tracked current = null;

    #token = 0;

    get isOpen() {
        return this.current !== null;
    }

    /** Where an extension opens from here: its page on the extension page or outside the store, else the sheet. */
    get opensAsPage() {
        return (this.hostRouter.currentRouteName ?? '') === PAGE_ROUTE;
    }

    get inStore() {
        return (this.hostRouter.currentRouteName ?? '').startsWith(STORE_ROUTE);
    }

    idOf(extension) {
        return extension?.public_id ?? extension?.id ?? extension?.slug ?? null;
    }

    /** Open an extension: as the sheet over the store page, or as its page when that is where the user is. */
    @action async open(extension, { loaded = false } = {}) {
        const id = this.idOf(extension);
        if (!id) {
            return null;
        }
        this.extension = extension;
        if (this.opensAsPage) {
            // A sheet's listing still loading must not reopen it over the page.
            this.close();
            return this.hostRouter.transitionTo(PAGE_ROUTE, id);
        }
        if (!this.inStore) {
            await this.hostRouter.transitionTo(DISCOVER_ROUTE);
        }
        this.show(extension, { loaded });
        return extension;
    }

    /** Show a record in the sheet now, and the full listing once it loads (unless it is the full listing). */
    show(extension, { loaded = false } = {}) {
        const id = this.idOf(extension);
        const token = ++this.#token;
        this.current = extension;
        setUrlParam(PANEL_PARAM, id);
        if (loaded) {
            return extension;
        }
        this.load(id)
            .then((full) => {
                if (token === this.#token && full) {
                    this.current = full;
                    this.extension = full;
                }
            })
            .catch(() => {
                // The list's record stays on the sheet.
            });
        return extension;
    }

    @action close() {
        this.#token++;
        this.current = null;
        setUrlParam(PANEL_PARAM, null);
    }

    /** Load an extension by public id or slug, then open it. */
    @action async openById(id) {
        if (!id) {
            return null;
        }
        try {
            const extension = await this.load(id);
            if (extension) {
                await this.open(extension, { loaded: true });
            }
            return extension;
        } catch {
            return null;
        }
    }

    /** Reload the last extension (after a purchase completes), keeping the old record if that fails. */
    @action async reload() {
        const id = this.extension?.public_id ?? this.extension?.id;
        if (!id) {
            return null;
        }
        try {
            this.extension = await this.load(id);
            if (this.current && this.idOf(this.current) === this.idOf(this.extension)) {
                this.current = this.extension;
            }
        } catch {
            // keep the record we have
        }
        return this.extension;
    }

    async load(id) {
        const extension = await this.fetch.get(`registry-extensions/${id}`, {}, { namespace: '~registry/v1', normalizeToEmberData: true });
        return isModel(extension) ? extension : (extension ?? null);
    }
}

import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';

/** Categories shown before "N more categories" (E1a). */
export const RAIL_VISIBLE = 10;

/** A category's listing count, from the registry (`meta.extensions_count`), or null. */
export function categoryCount(category) {
    const count = Number(category?.meta?.extensions_count);
    return Number.isFinite(count) && count >= 0 ? count : null;
}

/**
 * The left rail of Discover and the category pages: "Only what works with my
 * Fleetbase" (not on Fleetbase Cloud, where a company does not run the
 * platform), price, and every category (the current one marked). `@catalog`
 * is the Explore or category controller (compatible, pricing,
 * toggleCompatible, setPricing, railCategories, slug).
 *
 * @argument {Object} catalog
 */
export default class RegistryCatalogRailComponent extends Component {
    @service registryContext;
    @tracked expanded = false;

    /** "All extensions" goes to Discover with nothing searched, filtered or sorted. */
    resetQuery = { query: null, category: null, pricing: null, hosting: null, hide_installed: null, compatible: null, sort: null, page: 1 };

    /**
     * Keep the current category in view: on a phone the categories are one
     * scrolling row of chips (centre it); on desktop the rail scrolls on its
     * own (bring it into view inside the rail). Runs when the rail renders and
     * when the category changes.
     */
    @action revealCurrent(element) {
        window.requestAnimationFrame(() => {
            const current = element.querySelector('.is-current');
            if (!current) {
                return;
            }
            if (element.scrollWidth > element.clientWidth) {
                element.scrollLeft = Math.max(0, current.offsetLeft - element.offsetLeft - (element.clientWidth - current.offsetWidth) / 2);
                return;
            }
            const rail = element.closest('.rb-rail');
            if (rail && rail.scrollHeight > rail.clientHeight) {
                const top = current.getBoundingClientRect().top - rail.getBoundingClientRect().top + rail.scrollTop;
                if (top < rail.scrollTop || top + current.offsetHeight > rail.scrollTop + rail.clientHeight) {
                    rail.scrollTop = Math.max(0, top - rail.clientHeight / 2);
                }
            }
        });
    }

    /** The filter is for someone who runs their own Fleetbase and wants what its version can take. */
    get showCompatible() {
        return !this.registryContext.isCloud;
    }

    /** The first categories, the current one always among them, until the rest are shown. */
    get categories() {
        const all = this.args.catalog?.railCategories ?? [];
        if (this.expanded || all.length <= RAIL_VISIBLE) {
            return all;
        }
        const shown = all.slice(0, RAIL_VISIBLE);
        const current = all.find((category, index) => category.current && index >= RAIL_VISIBLE);
        return current ? [...shown, current] : shown;
    }

    get hiddenCount() {
        const all = this.args.catalog?.railCategories ?? [];
        return this.expanded ? 0 : all.length - this.categories.length;
    }

    /** Every listing: the categories' counts added up, when the registry sends them. */
    get allCount() {
        const counts = (this.args.catalog?.railCategories ?? []).map((category) => category.count);
        return counts.length && counts.every((count) => count !== null && count !== undefined) ? counts.reduce((sum, count) => sum + count, 0) : null;
    }

    @action toggleMore() {
        this.expanded = !this.expanded;
    }

    /** On Discover (no category in the URL) "All extensions" is the current item. */
    get allCurrent() {
        return !this.args.catalog?.slug;
    }
}

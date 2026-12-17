import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/**
 * Discover's toolbar (E1a, E2a): search the catalog, and cards or list. A search shows its results on Discover.
 */
export default class RegistryDiscoverBarComponent extends Component {
    @service hostRouter;
    @service storeView;
    @tracked draft = null;

    get query() {
        return this.draft ?? this.hostRouter.currentRoute?.queryParams?.query ?? '';
    }

    @action setView(view) {
        this.storeView.set(view);
    }

    @action input(event) {
        this.draft = event.target.value;
    }

    @action submit(event) {
        event.preventDefault();
        const query = (this.draft ?? this.query ?? '').trim();
        this.draft = null;
        return this.hostRouter.transitionTo('console.extensions.explore.index', { queryParams: { query: query === '' ? null : query, page: 1 } });
    }
}

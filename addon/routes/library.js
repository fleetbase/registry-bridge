import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

/**
 * The Library (E6c): what this Fleetbase installed and what its organization bought. This route is All; Installed,
 * Updates and Purchased extend it with their view and the permission it needs. The lists load once for all four
 * (the library service) and refresh each time the Library opens.
 */
export default class LibraryRoute extends Route {
    @service library;
    @service notifications;
    @service hostRouter;
    @service abilities;
    @service intl;

    /** The permissions that open this view: any one of them. */
    permissions = ['registry-bridge list extension-install', 'registry-bridge list extension-purchase'];

    beforeModel() {
        if (!this.permissions.some((permission) => this.abilities.can(permission))) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console');
        }
    }

    setupController() {
        super.setupController(...arguments);
        this.library.load.perform();
    }
}

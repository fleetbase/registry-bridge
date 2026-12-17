import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { getOwner } from '@ember/application';
import { canPopOut, popOut } from '@fleetbase/ember-ui/utils/pop-out';
import { optionalService } from '@fleetbase/ember-ui/utils/shell';
import { PAGE_ROUTE } from '../../services/extension-panel';

/**
 * `Registry::ExtensionSheet` — the extension sheet (E3a) over the store page, in the store's window: the header with
 * the install button, then the extension's details. A checkout (E5b) stacks over it. It closes with ×, Escape, or as
 * the store goes to another page; ↗ opens the extension's page in a window of its own.
 */
export default class RegistryExtensionSheetComponent extends Component {
    @service extensionPanel;
    @service extensionPurchase;
    @service hostRouter;

    constructor() {
        super(...arguments);
        this.hostRouter.on('routeDidChange', this, this.onRouteChange);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.hostRouter.off('routeDidChange', this, this.onRouteChange);
    }

    get extension() {
        return this.extensionPanel.current;
    }

    get checkout() {
        return this.extensionPurchase.checkout;
    }

    get stackSize() {
        return this.checkout && this.extension ? 2 : 1;
    }

    /** Another page of the store closes the sheet; the same page with other query params (a search) keeps it. */
    onRouteChange(transition) {
        if (transition?.from?.name !== transition?.to?.name && this.extensionPanel.isOpen) {
            this.extensionPanel.close();
        }
    }

    get opensBeside() {
        return canPopOut(getOwner(this));
    }

    @action close() {
        this.extensionPurchase.closeCheckout();
        this.extensionPanel.close();
    }

    /** ↗: the extension's page beside this window (or as a tab of its own), and the sheet closes. */
    @action openPage() {
        const extension = this.extension;
        const id = this.extensionPanel.idOf(extension);
        const url = this.hostRouter.urlFor(PAGE_ROUTE, id);
        const owner = getOwner(this);
        this.close();
        if (canPopOut(owner)) {
            return popOut(owner, url, { title: extension.name, router: this.hostRouter });
        }
        const workspace = optionalService(owner, 'workspace');
        if (typeof workspace?.openTab === 'function') {
            return workspace.openTab(url, { title: extension.name });
        }
        return this.hostRouter.transitionTo(PAGE_ROUTE, id);
    }
}

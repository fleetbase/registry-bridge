import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * The extension in a window of its own (the sheet's ↗, or a link to it): the same header and body as the sheet
 * (Registry::ExtensionHeader, Registry::ExtensionDetail), on a page.
 */
export default class ExtensionController extends Controller {
    @service extensionPanel;

    @tracked extension = null;
    @tracked error = null;

    get isLoading() {
        return this.load.isRunning;
    }

    @task({ restartable: true }) *load(id) {
        this.error = null;
        try {
            this.extension = yield this.extensionPanel.load(id);
        } catch (error) {
            this.error = error;
            this.extension = null;
        }
    }

    @action reload() {
        return this.load.perform(this.model?.id);
    }
}

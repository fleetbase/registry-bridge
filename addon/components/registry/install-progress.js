import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { htmlSafe } from '@ember/template';

/**
 * `Registry::InstallProgress` — an install, update or removal under way, on the extension's page (K8): one bar and
 * the plain steps, done, current and still to come. The work runs on the server, so the page says you can keep
 * working; the taskbar carries the same progress everywhere else (install-jobs).
 *
 *     <Registry::InstallProgress @extension={{this.extension}} />
 */
export default class RegistryInstallProgressComponent extends Component {
    @service installJobs;
    @service intl;

    /** A job under way, or finishing (waiting for the API to come back); a failure and a done job show elsewhere. */
    get entry() {
        const entry = this.installJobs.entryFor(this.args.extension);
        return entry?.status === 'running' || entry?.status === 'completed' ? entry : null;
    }

    get action() {
        return this.entry?.action ?? 'install';
    }

    get percent() {
        return Math.round(Math.min(100, Math.max(0, this.entry?.percent ?? 0)));
    }

    get barStyle() {
        return htmlSafe(`width: ${this.percent}%`);
    }

    get title() {
        return this.intl.t(`registry-bridge.store.progress.${this.action === 'update' ? 'updating' : this.action === 'uninstall' ? 'removing' : 'installing'}`);
    }

    get status() {
        return this.installJobs.statusOf(this.entry);
    }

    /** The steps with where the job is (`{ label, state: 'done' | 'current' | 'todo', number }`), as the jobs panel shows them. */
    get steps() {
        return this.installJobs.stepsOf(this.entry).map((step, index) => ({ ...step, number: index + 1 }));
    }
}

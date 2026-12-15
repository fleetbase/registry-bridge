import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { htmlSafe } from '@ember/template';
import { INSTALLER_PHASES } from '../../utils/installer-job';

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

    get entry() {
        const entry = this.installJobs.entryFor(this.args.extension);
        return entry?.status === 'running' ? entry : null;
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
        const phase = this.entry?.phase;
        return phase && this.intl.exists(`registry-bridge.installer.status.${phase}`) ? this.intl.t(`registry-bridge.installer.status.${phase}`, { name: this.entry.name }) : null;
    }

    /** The steps with where the job is: `{ label, state: 'done' | 'current' | 'todo', number }`. */
    get steps() {
        const phases = INSTALLER_PHASES[this.action] ?? INSTALLER_PHASES.install;
        const current = Math.max(0, phases.indexOf(this.entry?.phase));
        return phases.map((phase, index) => {
            // An update's install step is the update itself.
            const key = this.action === 'update' && phase === 'install' ? 'update' : phase;
            return {
                number: index + 1,
                label: this.intl.t(`registry-bridge.installer.phases.${key}`),
                state: index < current ? 'done' : index === current ? 'current' : 'todo',
            };
        });
    }
}

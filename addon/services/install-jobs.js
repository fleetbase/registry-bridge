import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { taskbarState } from '@fleetbase/ember-ui/utils/taskbar';
import InstallerJobTracker, { INSTALLER_PHASES, describeInstallerFailure, installerChannel, jobPercent, jobPhase, technicalStages } from '../utils/installer-job';
import { monogram } from '../utils/store-model';
import { DEFAULT_EXTENSION_ICON } from '../models/registry-extension';

/** Remembers a finished job across the reload that mounts the new extension, to say so once the console is back. */
export const FINISHED_KEY = 'registry-bridge:finished-job';

const PERMISSIONS = { install: 'registry-bridge install extension', update: 'registry-bridge install extension', uninstall: 'registry-bridge uninstall extension' };

/**
 * Installs and updates without a modal (design: "the button is the progress
 * bar"). Each running job is tracked per extension, pushed over the socket
 * and polled as a fallback (utils/installer-job), so every Install button for
 * that extension shows its progress, wherever it is.
 *
 * When a job finishes the console reloads to mount the new extension, and
 * says "<name> is ready" once it is back. A failure stays on the extension,
 * with a plain sentence and the technical details for whoever may see them.
 */
export default class InstallJobsService extends Service {
    @service extensionInstaller;
    @service registryContext;
    @service notifications;
    @service currentUser;
    @service abilities;
    @service socket;
    @service fetch;
    @service intl;
    @service extensionPanel;

    /** id → { action, name, status: running|completed|failed, phase, percent, failure, details } */
    @tracked jobs = {};

    /** Wait after a finished job before the reload, so "Reloading in 5 seconds" can be read or put off. Replaced in tests. */
    reloadDelay = 5000;
    reload = () => window.location.reload();

    entryFor(extension) {
        const id = extension?.id;
        return id ? (this.jobs[id] ?? null) : null;
    }

    /** What the install button draws while a job runs: `{ action, phase, percent }`, else null. */
    progressFor(extension) {
        const entry = this.entryFor(extension);
        return entry && entry.status !== 'failed' ? { action: entry.action, phase: entry.phase, percent: entry.percent } : null;
    }

    /** A running uninstall on an extension (the library row dims and shows "Removing…"), else null. */
    removalFor(extension) {
        const entry = this.entryFor(extension);
        return entry?.action === 'uninstall' && entry.status !== 'failed' ? entry : null;
    }

    /** The last failure on an extension, until it is dismissed or retried. */
    failureFor(extension) {
        const entry = this.entryFor(extension);
        return entry?.status === 'failed' ? entry : null;
    }

    get running() {
        return Object.values(this.jobs).filter((entry) => entry.status === 'running');
    }

    /** Every job in the order they started, for whatever lists them. */
    get all() {
        return Object.values(this.jobs);
    }

    canSeeDetails(action = 'install') {
        return this.currentUser.isAdmin === true || this.abilities.can(PERMISSIONS[action] ?? PERMISSIONS.install);
    }

    set(id, patch) {
        this.jobs = { ...this.jobs, [id]: { ...(this.jobs[id] ?? {}), ...patch } };
        this.#mirror(id);
    }

    /** Taskbar jobs (K8, E4b), by extension id. */
    #taskbar = new Map();

    /** The steps of a job with where it is: `{ label, state }`, as the progress card draws them. */
    stepsOf(entry) {
        const action = entry?.action ?? 'install';
        const phases = INSTALLER_PHASES[action] ?? INSTALLER_PHASES.install;
        const current = entry?.status === 'completed' ? phases.length - 1 : Math.max(0, phases.indexOf(entry?.phase));
        return phases.map((phase, index) => ({
            phase,
            // An update's install step is the update itself.
            label: this.intl.t(`registry-bridge.installer.phases.${action === 'update' && phase === 'install' ? 'update' : phase}`),
            state: index < current ? 'done' : index === current ? 'current' : 'todo',
        }));
    }

    /** The plain sentence under a running job: "Downloading LocoNav…". */
    statusOf(entry) {
        const phase = entry?.phase;
        return phase && this.intl.exists(`registry-bridge.installer.status.${phase}`) ? this.intl.t(`registry-bridge.installer.status.${phase}`, { name: entry.name }) : null;
    }

    /**
     * Every job is also in the taskbar, in the "Extension jobs" group (K8, E4b): a chip with its percent that opens
     * the jobs panel, where it shows its steps while it runs, Try again, Details and Dismiss when it failed, and
     * Reload now when it is done. The panel and the extension's own progress card both read `jobs`, so they agree.
     */
    #mirror(id) {
        const entry = this.jobs[id];
        const handle = this.#taskbar.get(id);
        if (!entry) {
            if (handle) {
                handle.finish();
                this.#taskbar.delete(id);
            }
            return;
        }

        const job = this.taskbarJob(entry);
        if (handle) {
            handle.update(job);
        } else {
            this.#taskbar.set(id, taskbarState.startJob(`registry-bridge:${id}`, job));
        }
    }

    /** What the taskbar and its jobs panel show for a job. */
    taskbarJob(entry) {
        const t = (key, options) => this.intl.t(`registry-bridge.store.${key}`, options);
        const verb = entry.action === 'update' ? 'updating' : entry.action === 'uninstall' ? 'removing' : 'installing';
        const extension = entry.extension ?? {};
        const url = extension.icon_url && extension.icon_url !== DEFAULT_EXTENSION_ICON ? extension.icon_url : null;
        const mark = monogram(extension.name ? extension : { name: entry.name });
        const base = {
            group: t('jobs.group'),
            groupNote: t('jobs.note'),
            icon: url ? { url } : { letter: mark.letter, color: mark.color },
            onSelect: () => this.extensionPanel.openById(extension.public_id ?? entry.id),
            actions: [],
        };

        if (entry.status === 'failed') {
            const title = t(entry.action === 'update' ? 'failure.update-title' : entry.action === 'uninstall' ? 'jobs.remove-failed' : 'failure.title', { name: entry.name });
            return {
                ...base,
                status: 'failed',
                label: title,
                title,
                detail: entry.failure?.summary ?? null,
                progress: null,
                steps: [],
                onSelect: null,
                actions: [
                    { label: t('failure.retry'), onClick: () => this.retry(entry) },
                    { label: t('jobs.details'), kind: 'ghost', icon: 'chevron-right', onClick: base.onSelect },
                    { label: t('failure.dismiss'), kind: 'ghost', align: 'end', onClick: () => this.dismiss({ id: entry.id }) },
                ],
            };
        }

        if (entry.status === 'done') {
            const title = t(`done.${entry.action === 'update' ? 'updated' : entry.action === 'uninstall' ? 'removed' : 'installed'}`, { name: entry.name });
            return {
                ...base,
                status: 'done',
                label: title,
                title,
                detail: entry.reloadPending ? t('jobs.reloading') : t('jobs.reload-needed'),
                progress: null,
                steps: [],
                actions: [
                    { label: t('jobs.reload-now'), kind: 'primary', onClick: () => this.reload() },
                    ...(entry.reloadPending ? [{ label: t('jobs.later'), kind: 'ghost', onClick: () => this.later(entry.id) }] : []),
                ],
            };
        }

        if (entry.status === 'queued') {
            const ahead = Math.max(1, this.queuedAhead(entry.id));
            return {
                ...base,
                status: 'running',
                label: t(`taskbar.${verb}`, { name: entry.name }),
                title: t(`taskbar.${verb}`, { name: entry.name }),
                detail: t('jobs.waiting', { count: ahead }),
                progress: null,
                steps: [],
            };
        }

        return {
            ...base,
            status: 'running',
            label: t(`taskbar.${verb}`, { name: entry.name }),
            title: t(`taskbar.${verb}`, { name: entry.name }),
            detail: this.statusOf(entry),
            progress: entry.percent ?? 0,
            steps: this.stepsOf(entry),
        };
    }

    /** How many jobs run or wait before a queued one. */
    queuedAhead(id) {
        const order = Object.values(this.jobs).filter((entry) => entry.status === 'running' || entry.status === 'queued');
        return order.findIndex((entry) => entry.id === id);
    }

    /** Whether another job still runs or waits: the console reloads only once none does. */
    busyBesides(id) {
        return Object.values(this.jobs).some((entry) => entry.id !== id && (entry.status === 'running' || entry.status === 'queued'));
    }

    /**
     * Several jobs one after another (Update selected): each waits, listed as such, until the one before it has
     * finished or failed.
     */
    async startQueue(action, extensions = []) {
        const queue = (extensions ?? []).filter((extension) => extension?.id && !['running', 'queued'].includes(this.jobs[extension.id]?.status));
        queue.forEach((extension) =>
            this.set(extension.id, { id: extension.id, action, name: extension.name, extension, status: 'queued', phase: null, percent: 0, failure: null, details: [] })
        );
        const results = [];
        for (const extension of queue) {
            if (this.jobs[extension.id]?.status !== 'queued') {
                // Dismissed while it waited.
                continue;
            }
            this.set(extension.id, { status: 'idle' });
            const result = await this.start(action, extension);
            if (this.jobs[extension.id]?.status === 'idle') {
                // It could not start (the registry paused, no permission): it leaves the list.
                this.dismiss(extension);
            }
            results.push(result);
        }
        return results;
    }

    /** Try a failed job again, from the jobs panel. */
    retry(entry) {
        const extension = entry.extension;
        this.dismiss({ id: entry.id });
        return extension ? this.start(entry.action, extension) : null;
    }

    /** Keep working: the console reloads when the user says so (Reload now) instead of in a few seconds. */
    later(id) {
        clearTimeout(this.#reloadTimer);
        this.#reloadTimer = null;
        Object.values(this.jobs)
            .filter((entry) => entry.status === 'done' || entry.id === id)
            .forEach((entry) => this.set(entry.id, { reloadPending: false }));
    }

    #reloadTimer = null;

    dismiss(extension) {
        const id = extension?.id;
        const { [id]: _removed, ...rest } = this.jobs; // eslint-disable-line no-unused-vars
        this.jobs = rest;
        this.#mirror(id);
    }

    /**
     * Start an install, update or uninstall and follow it.
     *
     * @param {String} action install | update | uninstall
     * @param {Object} extension a catalog record
     * @param {String} [version] a specific release
     * @return {Promise<Object|null>} the finished job, or null when it could not start
     */
    async start(action, extension, version = null) {
        const id = extension?.id;
        if (!id || this.jobs[id]?.status === 'running') {
            return null;
        }
        if (this.registryContext.inMaintenance) {
            this.notifications.warning(this.registryContext.maintenanceMessage ?? this.intl.t('registry-bridge.maintenance.title'));
            return null;
        }
        if (this.abilities.cannot(PERMISSIONS[action] ?? PERMISSIONS.install)) {
            this.notifications.warning(this.intl.t('registry-bridge.store.button.hint.unauthorized'));
            return null;
        }

        const target = action === 'uninstall' ? null : (version ?? extension.latest_version ?? extension.current_bundle_version ?? null);
        this.set(id, { id, action, name: extension.name, extension, status: 'running', phase: 'prepare', percent: 0, failure: null, details: [] });

        const tracker = new InstallerJobTracker({
            fetch: this.fetch,
            socket: this.socket,
            channel: installerChannel(action, this.currentUser.companyId, id),
            onUpdate: (job) => this.set(id, { phase: jobPhase(action, job), percent: jobPercent(action, job) }),
        }).listen();

        let job;
        try {
            const response = await this.extensionInstaller.request(action, extension, target);
            job = await tracker.track(response?.job);
        } catch (error) {
            tracker.stop();
            this.set(id, { status: 'failed', percent: 0, failure: { summary: error?.message ?? this.intl.t('registry-bridge.installer.failed'), message: null, log: [] }, details: [] });
            this.notifications.serverError(error);
            return null;
        }

        if (job.status === 'failed') {
            const failure = describeInstallerFailure(this.intl, job, { action });
            this.set(id, { status: 'failed', percent: 0, failure, details: technicalStages(this.intl, action, job) });
            this.notifications.error(this.intl.t(`registry-bridge.store.done.${action === 'uninstall' ? 'remove-failed' : 'failed'}`, { name: extension.name }));
            return job;
        }

        this.set(id, { status: 'completed', phase: 'finish', percent: 99 });
        this.remember({ action, name: extension.name, id, paid: extension.payment_required === true });
        // The job ends by reloading the API's workers; reloading the console before the API answers again would
        // fail its session check and sign the user out. Wait for it, still on "Finishing up…".
        await this.waitForApi();
        // Done (E4a): the panel says so with Reload now and Later, and the console reloads by itself after a moment,
        // once no other job is running or waiting.
        const last = !this.busyBesides(id);
        this.set(id, { status: 'done', percent: 100, reloadPending: last });
        if (last) {
            taskbarState.openJobPanel(this.intl.t('registry-bridge.store.jobs.group'));
            Object.values(this.jobs)
                .filter((entry) => entry.status === 'done' && entry.id !== id)
                .forEach((entry) => this.set(entry.id, { reloadPending: true }));
            this.#reloadTimer = setTimeout(() => this.reload(), this.reloadDelay);
        }

        return job;
    }

    /** How long to wait for the API after a job, and how often to ask. Replaced in tests. */
    apiWaitTimeout = 120000;
    apiWaitInterval = 3000;
    wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    /**
     * Resolve once the API answers again (the public runtime engine list), or after `apiWaitTimeout`.
     */
    async waitForApi() {
        const started = Date.now();
        await this.wait(this.apiWaitInterval);
        while (Date.now() - started < this.apiWaitTimeout) {
            try {
                await this.fetch.get('engines/runtime', {}, { namespace: '~registry/v1' });
                return true;
            } catch {
                await this.wait(this.apiWaitInterval);
            }
        }
        return false;
    }

    remember(note) {
        try {
            window.sessionStorage.setItem(FINISHED_KEY, JSON.stringify(note));
        } catch {
            // Only the "is ready" notice after the reload is lost.
        }
    }

    /** After the reload: "<name> is ready" (or updated), once. */
    announce() {
        let note = null;
        try {
            note = JSON.parse(window.sessionStorage.getItem(FINISHED_KEY) ?? 'null');
            window.sessionStorage.removeItem(FINISHED_KEY);
        } catch {
            return;
        }
        if (note?.name) {
            const key = note.action === 'update' ? 'updated' : note.action === 'uninstall' ? (note.paid ? 'removed-paid' : 'removed') : 'installed';
            this.notifications.success(this.intl.t(`registry-bridge.store.done.${key}`, { name: note.name }));
        }
    }
}

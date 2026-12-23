import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Admin → Extensions Registry → Registry Config: the Registry Service URL, this instance's registration
 * (masked token) and a connection test.
 */
export default class RegistryAdminConfigComponent extends Component {
    @service fetch;
    @service notifications;
    @service modalsManager;
    @service intl;
    @tracked testResult;
    @tracked serviceUrl;
    @tracked savedServiceUrl;
    @tracked instanceKind;
    @tracked instance;
    /** Registering without a code: `{enabled, mode, paused, retry_after, last_error, refusal, owner_asked_at, first_admin}`. */
    @tracked autoRegister;
    /** Another address for the owner confirmation link than the first admin's; empty sends it to the first admin. */
    @tracked ownerEmail = '';
    @tracked registrationCode = '';
    /** Registering an instance that is already registered: the service rotates its token on the same instance. */
    @tracked isReregistering = false;

    constructor() {
        super(...arguments);
        this.getConfigValues.perform();
    }

    get isBusy() {
        return (
            this.getConfigValues.isRunning ||
            this.saveConfigValues.isRunning ||
            this.testConnection.isRunning ||
            this.registerInstance.isRunning ||
            this.unregisterInstance.isRunning ||
            this.autoRegisterInstance.isRunning ||
            this.sendOwnerLink.isRunning
        );
    }

    /** This instance registers itself with the registry; a code is then only for moving it to an organization. */
    get registersItself() {
        return this.autoRegister?.enabled === true;
    }

    /** An instance that registered itself and whose owner has not confirmed it with the registry yet. */
    get needsOwner() {
        return this.isRegistered && this.instance?.linked === false;
    }

    get ownerPending() {
        return this.instance?.owner_status === 'pending';
    }

    get ownerStatusLabel() {
        const status = this.instance?.linked === false ? (this.ownerPending ? 'pending' : 'none') : 'confirmed';
        return this.t(`registration.owner-${status}`);
    }

    get firstAdminEmail() {
        return this.autoRegister?.first_admin?.email ?? null;
    }

    get canSendOwnerLink() {
        return !this.isBusy && Boolean((this.ownerEmail && this.ownerEmail.trim()) || this.firstAdminEmail);
    }

    get isRegistered() {
        return this.instance?.registered === true;
    }

    get canRegister() {
        return !this.isBusy && Boolean(this.serviceUrl) && Boolean(this.registrationCode && this.registrationCode.trim());
    }

    /** The service URL as typed differs from the saved one: the save bar shows. */
    get isDirty() {
        return (this.serviceUrl ?? '') !== (this.savedServiceUrl ?? '');
    }

    /** What the page's settings bar counts. */
    get changes() {
        return this.isDirty ? [this.t('service.url')] : [];
    }

    /** The last test as one line: "registry.fleetbase.io · HTTP 200 · 142 ms · 41 published · token accepted". */
    get testLine() {
        const result = this.testResult;
        if (!result) {
            return '';
        }
        const parts = [result.host, result.status ? `HTTP ${result.status}` : null, result.latency_ms !== undefined && result.latency_ms !== null ? `${result.latency_ms} ms` : null];
        if (result.extension_count !== undefined && result.extension_count !== null) {
            parts.push(this.t('result.published', { count: result.extension_count }));
        }
        if (result.instance) {
            parts.push(result.instance.ok ? this.t('result.token-ok') : this.t('result.token-bad'));
        }
        if (result.error) {
            parts.push(result.error);
        }
        return parts.filter(Boolean).join(' · ');
    }

    /** "inst_8f2a91…c41": the start and end of the instance id. */
    get shortInstanceId() {
        const id = String(this.instance?.id ?? '');
        return id.length > 14 ? `${id.slice(0, 9)}…${id.slice(-3)}` : id;
    }

    get registeredOn() {
        const date = new Date(this.instance?.registered_at);
        return Number.isNaN(date.getTime()) ? this.instance?.registered_at : date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
    }

    @action setServiceUrl(event) {
        this.serviceUrl = event.target.value;
        this.testResult = null;
    }

    @action setRegistrationCode(event) {
        this.registrationCode = event.target.value;
    }

    @action setOwnerEmail(event) {
        this.ownerEmail = event.target.value;
    }

    @action discard() {
        this.serviceUrl = this.savedServiceUrl;
        this.testResult = null;
    }

    /** Where this console is served; the service only returns buyers from checkout to this host. */
    get consoleOrigin() {
        return window.location.origin;
    }

    t(key, params) {
        return this.intl.t(`registry-bridge.admin.config.${key}`, params);
    }

    applyConfig(config = {}) {
        this.serviceUrl = config.service_url;
        this.savedServiceUrl = config.service_url;
        this.instanceKind = config.instance_kind;
        this.instance = config.instance ?? { registered: false };
        this.autoRegister = config.auto_register ?? { enabled: false };
    }

    @task *getConfigValues() {
        try {
            const config = yield this.fetch.get('registry-extensions/config', {}, { namespace: '~registry/v1' });
            this.applyConfig(config);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *saveConfigValues() {
        try {
            const config = yield this.fetch.post('registry-extensions/config', { service_url: this.serviceUrl ?? '' }, { namespace: '~registry/v1' });
            this.applyConfig(config);
            this.testResult = null;
            this.notifications.success(this.t('saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *testConnection() {
        this.testResult = null;

        try {
            const result = yield this.fetch.post('registry-extensions/config/test', this.serviceUrl ? { service_url: this.serviceUrl } : {}, { namespace: '~registry/v1' });
            this.testResult = result;

            if (result && result.ok) {
                this.notifications.success(this.t('result.ok-toast', { host: result.host, ms: result.latency_ms }));
            } else {
                this.notifications.warning((result && result.error) || this.t('result.failed'));
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *registerInstance() {
        try {
            const config = yield this.fetch.post(
                'registry-extensions/instance/register',
                { code: this.registrationCode.trim(), service_url: this.serviceUrl, host: this.consoleOrigin },
                { namespace: '~registry/v1' }
            );
            this.applyConfig(config);
            this.registrationCode = '';
            this.isReregistering = false;
            this.testResult = null;
            const name = config.instance?.name ?? this.t('this-instance');
            if (config.instance?.rotated) {
                this.notifications.success(this.t('reregistered-toast', { host: config.service_url, name, id: config.instance?.id ?? '' }));
            } else {
                this.notifications.success(this.t('registered-toast', { host: config.service_url, name }));
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Register without a code, now: what the instance does by itself on boot and from the scheduler. */
    @task *autoRegisterInstance() {
        try {
            const config = yield this.fetch.post('registry-extensions/instance/auto-register', {}, { namespace: '~registry/v1' });
            this.applyConfig(config);
            this.testResult = null;
            this.notifications.success(this.t('registered-toast', { host: config.service_url, name: config.instance?.name ?? this.t('this-instance') }));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Have the registry email the link that confirms who owns this instance: the first admin, or the address typed. */
    @task *sendOwnerLink() {
        try {
            const email = (this.ownerEmail ?? '').trim();
            const config = yield this.fetch.post('registry-extensions/instance/owner', email ? { email } : {}, { namespace: '~registry/v1' });
            this.applyConfig(config);
            this.ownerEmail = '';
            if (config.instance?.linked === false) {
                this.notifications.success(this.t('registration.link-sent-toast'));
            } else {
                this.notifications.info(this.t('registration.owner-confirmed'));
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action startReregister() {
        this.registrationCode = '';
        this.isReregistering = true;
    }

    @action cancelReregister() {
        this.registrationCode = '';
        this.isReregistering = false;
    }

    @action confirmUnregister() {
        this.modalsManager.confirm({
            title: this.t('unregister.title'),
            body: this.t('unregister.body'),
            acceptButtonText: this.t('unregister.accept'),
            acceptButtonScheme: 'danger',
            confirm: async (modal) => {
                modal.startLoading();
                await this.unregisterInstance.perform();
                modal.done();
            },
        });
    }

    @task *unregisterInstance() {
        try {
            const config = yield this.fetch.delete('registry-extensions/instance', {}, { namespace: '~registry/v1' });
            this.applyConfig(config);
            this.testResult = null;
            this.notifications.info(this.t('unregistered-toast'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}

<?php

namespace Fleetbase\RegistryBridge\Console\Commands;

use Fleetbase\RegistryBridge\Support\AutoRegistration;
use Fleetbase\RegistryBridge\Support\CloudRegistration;
use Fleetbase\RegistryBridge\Support\VersionReport;
use Illuminate\Console\Command;

/**
 * Run by deploy scripts when the API starts. Installs from the Registry Service inject package credentials per
 * process, so there is no `.npmrc` or `auth.json` to write any more; on Fleetbase Cloud
 * (`REGISTRY_CLOUD_AUTO_REGISTER=true`) it registers this API with the service as the cloud instance.
 *
 * A self-hosted instance registers itself the same way, without a code (`REGISTRY_AUTO_REGISTER`, on by default; see
 * `AutoRegistration`): an upgrade to this version registers the instance on its first boot.
 *
 * An instance on a placeholder host (`localhost`, `.test`, …) or with `APP_ENV=testing` is not registered here: it
 * registers on demand (see `AutoRegistration::onDemandReason()`).
 *
 * A registered instance then tells the service its versions when they changed since it last did (an upgrade; see
 * `VersionReport`), so updates and compatibility are answered for what it runs now.
 *
 * It never fails the boot: a registration that does not succeed is reported, and the scheduler tries again
 * (`registry:cloud-register` every five minutes, `registry:auto-register` every thirty).
 */
class Initialize extends Command
{
    protected $signature = 'registry:init';

    protected $description = 'Prepare the registry bridge on boot: registers this instance with the Registry Service (self-hosted without a code, Fleetbase Cloud with its platform secret).';

    public function handle()
    {
        try {
            $result = CloudRegistration::ensure();
        } catch (\Throwable $e) {
            $this->warn('Cloud registration with the Registry Service failed: ' . $e->getMessage() . ' The scheduler retries it every five minutes.');

            return 0;
        }

        if ($result['status'] === CloudRegistration::STATUS_DISABLED) {
            // Never throws: a failure is the result's message
            $self = AutoRegistration::attempt(AutoRegistration::TRIGGER_DEPLOY);
            if ($self['status'] === AutoRegistration::STATUS_DISABLED) {
                $this->info('Nothing to initialize: installs from the Registry Service carry their own credentials.');
                $this->reportVersions();

                return 0;
            }

            in_array($self['status'], [AutoRegistration::STATUS_UNAVAILABLE, AutoRegistration::STATUS_REFUSED, AutoRegistration::STATUS_FAILED], true)
                ? $this->warn($self['message'] . ' The scheduler tries again (registry:auto-register).')
                : $this->info($self['message']);
            $this->reportVersions();

            return 0;
        }

        $this->info($result['message']);
        $this->reportVersions();

        return 0;
    }

    /**
     * After an upgrade, tell the service the versions this instance runs now. Never throws; quiet when nothing changed.
     */
    protected function reportVersions(): void
    {
        $report = VersionReport::sync();
        if (in_array($report['status'], [VersionReport::STATUS_REPORTED, VersionReport::STATUS_NOT_SUPPORTED, VersionReport::STATUS_FAILED], true)) {
            $report['status'] === VersionReport::STATUS_FAILED ? $this->warn($report['message']) : $this->info($report['message']);
        }
    }
}

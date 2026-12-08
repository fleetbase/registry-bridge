<?php

namespace Fleetbase\RegistryBridge\Console\Commands;

use Fleetbase\RegistryBridge\Support\AutoRegistration;
use Fleetbase\RegistryBridge\Support\CloudRegistration;
use Illuminate\Console\Command;

/**
 * Run by deploy scripts when the API starts. Installs from the Registry Service inject package credentials per
 * process, so there is no `.npmrc` or `auth.json` to write any more; on Fleetbase Cloud
 * (`REGISTRY_CLOUD_AUTO_REGISTER=true`) it registers this API with the service as the cloud instance.
 *
 * A self-hosted instance registers itself the same way, without a code (`REGISTRY_AUTO_REGISTER`, on by default; see
 * `AutoRegistration`): an upgrade to this version registers the instance on its first boot.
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

                return 0;
            }

            in_array($self['status'], [AutoRegistration::STATUS_UNAVAILABLE, AutoRegistration::STATUS_REFUSED, AutoRegistration::STATUS_FAILED], true)
                ? $this->warn($self['message'] . ' The scheduler tries again (registry:auto-register).')
                : $this->info($self['message']);

            return 0;
        }

        $this->info($result['message']);

        return 0;
    }
}

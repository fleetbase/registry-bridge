<?php

namespace Fleetbase\RegistryBridge\Console\Commands;

use Fleetbase\RegistryBridge\Support\AutoRegistration;
use Fleetbase\RegistryBridge\Support\VersionReport;
use Illuminate\Console\Command;

/**
 * A self-hosted instance registers itself with the Registry Service (see `AutoRegistration`): the scheduler runs this
 * every 30 minutes (`--scheduled`), `registry:init` does the same on boot. It does nothing once the instance is
 * registered, and waits between attempts that fail. Run by hand (without `--scheduled`) it is a request: an instance
 * on a placeholder host, which the scheduler leaves alone, registers.
 *
 * A registered instance also tells the service its versions when they changed (see `VersionReport`).
 */
class AutoRegisterInstance extends Command
{
    protected $signature = 'registry:auto-register
                            {--force : Try now: skip the wait after a failed attempt, register again after an admin unregistered, and check the stored token with the service}
                            {--owner : Also ask the service to email the first admin the link that confirms who owns this instance}
                            {--scheduled : Run as the scheduler does: an instance on a placeholder host is not registered}
                            {--json : Print the result as JSON}';

    protected $description = 'Register this self-hosted instance with the Registry Service without a code (REGISTRY_AUTO_REGISTER).';

    public function handle(): int
    {
        $trigger = $this->option('scheduled') ? AutoRegistration::TRIGGER_SCHEDULE : AutoRegistration::TRIGGER_COMMAND;
        $result  = AutoRegistration::attempt($trigger, (bool) $this->option('force'));

        if ($this->option('owner') && in_array($result['status'], [AutoRegistration::STATUS_CURRENT, AutoRegistration::STATUS_REGISTERED, AutoRegistration::STATUS_ROTATED], true) && $result['owner'] === null) {
            try {
                $owner            = AutoRegistration::askOwner();
                $result['owner']  = $owner['status'];
                $result['message'] .= ' ' . $owner['message'];
            } catch (\Throwable $e) {
                $result['owner'] = 'failed';
            }
        }

        if (in_array($result['status'], [AutoRegistration::STATUS_CURRENT, AutoRegistration::STATUS_REGISTERED, AutoRegistration::STATUS_ROTATED, AutoRegistration::STATUS_DISABLED], true)) {
            $versions           = VersionReport::sync();
            $result['versions'] = $versions['status'];
            if ($versions['status'] === VersionReport::STATUS_REPORTED) {
                $result['message'] .= ' ' . $versions['message'];
            }
        }

        $failed = in_array($result['status'], [AutoRegistration::STATUS_UNAVAILABLE, AutoRegistration::STATUS_REFUSED, AutoRegistration::STATUS_FAILED, AutoRegistration::STATUS_BUSY], true);

        if ($this->option('json')) {
            $summary = $result['summary'] ?? null;
            unset($summary['token']);
            $this->line((string) json_encode([...$result, 'summary' => $summary], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $failed ? $this->error($result['message']) : $this->info($result['message']);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

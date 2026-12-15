<?php

namespace Fleetbase\RegistryBridge\Support;

use Fleetbase\RegistryBridge\Exceptions\RegistryServiceException;
use Fleetbase\RegistryBridge\Exceptions\RegistryUnavailableException;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * Keep the versions the Registry Service has for this instance current after an upgrade, without a new token.
 *
 * The service stores the console and API versions when an instance registers, and answers updates and compatibility
 * from them. An instance that keeps its token never registers again, so after an upgrade the service would go on
 * filtering releases for the old versions. This compares the versions detected now with the ones the service last
 * returned (`reported_versions` in the stored instance summary) and, when they differ, sends them
 * (`PATCH /v1/instances/me`). The service's answer becomes the new `reported_versions`.
 *
 * It runs on boot (`registry:init`) and with the scheduled registration checks (`registry:auto-register --scheduled`
 * every 30 minutes, `registry:cloud-register` every 5), for a self-hosted instance and for Fleetbase Cloud alike.
 * One request after an upgrade, none otherwise. A service without the endpoint (before registry v2.3.0) answers 404
 * or 405: that is remembered for a day and nothing else changes, so a new bridge works with an older registry.
 * It never throws.
 */
class VersionReport
{
    public const STATUS_CURRENT = 'current';

    public const STATUS_REPORTED = 'reported';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_NOT_SUPPORTED = 'not_supported';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_REFUSED = 'refused';

    public const STATUS_FAILED = 'failed';

    /** Minutes before asking again a service that does not take the report (no endpoint, or it refused the values). */
    public const RETRY_MINUTES = 1440;

    /**
     * Send the detected versions when they differ from what the service has.
     *
     * @param array{console_version?: string|null, api_version?: string|null}|null $detected the versions now (tests); detected when null
     *
     * @return array{status: string, message: string}
     */
    public static function sync(?RegistryConfig $config = null, ?array $detected = null): array
    {
        try {
            return static::report($config ?? RegistryConfig::current(), static::clean($detected ?? static::detect()));
        } catch (\Throwable $e) {
            try {
                Log::warning('registry-bridge: reporting this instance\'s versions to the Registry Service failed: ' . $e->getMessage());
            } catch (\Throwable) {
                // Nothing to log to this early in a boot
            }

            return static::result(self::STATUS_FAILED, 'Reporting this instance\'s versions to the Registry Service failed: ' . $e->getMessage());
        }
    }

    /**
     * Whether the detected versions differ from the ones the service has: a version that cannot be detected here is
     * left out of the comparison (and of the report).
     *
     * @param array<string, string> $detected
     * @param array<mixed>          $reported
     */
    public static function differs(array $detected, array $reported): bool
    {
        foreach ($detected as $key => $version) {
            if (($reported[$key] ?? null) !== $version) {
                return true;
            }
        }

        return false;
    }

    /**
     * The versions this instance runs now.
     *
     * @return array{console_version: string|null, api_version: string|null}
     */
    public static function detect(): array
    {
        $consolePath = config('fleetbase.console.path');

        return [
            'console_version' => InstanceRegistration::detectConsoleVersion(is_string($consolePath) ? $consolePath : null),
            'api_version'     => InstanceRegistration::detectApiVersion(),
        ];
    }

    /**
     * @param array<string, string> $detected
     *
     * @return array{status: string, message: string}
     */
    protected static function report(RegistryConfig $config, array $detected): array
    {
        $summary = $config->instance();
        if (!$config->isRegistered() || $summary === [] || ($summary['service_url'] ?? $config->serviceUrl()) !== $config->serviceUrl()) {
            return static::result(self::STATUS_SKIPPED, 'Not registered with the Registry Service.');
        }

        if ($detected === []) {
            return static::result(self::STATUS_SKIPPED, 'No console or API version could be detected.');
        }

        $reported = is_array($summary['reported_versions'] ?? null) ? $summary['reported_versions'] : [];
        if (!static::differs($detected, $reported)) {
            return static::result(self::STATUS_CURRENT, 'The Registry Service has this instance\'s versions.');
        }

        $retryAfter = $summary['versions_retry_after'] ?? null;
        if (is_string($retryAfter) && (int) strtotime($retryAfter) > time()) {
            return static::result(self::STATUS_NOT_SUPPORTED, 'The Registry Service did not take the versions; asked again after ' . $retryAfter . '.');
        }

        try {
            $instance = RegistryClient::fromConfig($config)->reportVersions($detected);
        } catch (RegistryUnavailableException $e) {
            return static::result(self::STATUS_UNAVAILABLE, 'The Registry Service could not be reached; the versions are sent next time.');
        } catch (RegistryServiceException $e) {
            $status = $e->status();
            if ($status === 429 || $status >= 500) {
                return static::result(self::STATUS_UNAVAILABLE, 'The Registry Service could not take the versions now (HTTP ' . $status . '); they are sent next time.');
            }

            // A refused token is for the registration checks to deal with; the versions go once it is current again
            if (in_array($status, [401, 403], true)) {
                return static::result(self::STATUS_REFUSED, 'The Registry Service refused the instance token.');
            }

            // No endpoint (an older registry) or values it will not take: ask again tomorrow, not every few minutes
            static::remember([...$summary, 'versions_retry_after' => date(DATE_ATOM, time() + self::RETRY_MINUTES * 60)]);

            return static::result(self::STATUS_NOT_SUPPORTED, in_array($status, [404, 405], true)
                ? 'This Registry Service does not take version reports yet; the versions it has are from the registration.'
                : 'The Registry Service did not take the versions: ' . $e->getMessage());
        }

        $now = InstanceRegistration::reportedVersions($instance);
        unset($summary['versions_retry_after']);
        // An answer without versions still means the report was taken: keep what was sent
        static::remember([...$summary, 'reported_versions' => $now !== [] ? $now : $detected]);

        return static::result(self::STATUS_REPORTED, 'Told the Registry Service this instance runs ' . static::describe($detected) . '.');
    }

    /**
     * @param array<string, mixed> $versions
     *
     * @return array<string, string>
     */
    protected static function clean(array $versions): array
    {
        $clean = [];
        foreach (['console_version', 'api_version'] as $key) {
            $version = InstanceRegistration::cleanVersion($versions[$key] ?? null);
            if ($version !== null) {
                $clean[$key] = $version;
            }
        }

        return $clean;
    }

    /**
     * @param array<string, string> $versions
     */
    protected static function describe(array $versions): string
    {
        return implode(' and ', array_filter([
            isset($versions['console_version']) ? 'console ' . $versions['console_version'] : null,
            isset($versions['api_version']) ? 'core API ' . $versions['api_version'] : null,
        ]));
    }

    /**
     * @param array<string, mixed> $summary
     */
    protected static function remember(array $summary): void
    {
        $container = Container::getInstance();
        $store     = $container->bound(InstanceRegistration::class) ? $container->make(InstanceRegistration::class) : new InstanceRegistration();
        $store::remember(InstanceRegistration::SETTING_INSTANCE, $summary);
    }

    /**
     * @return array{status: string, message: string}
     */
    protected static function result(string $status, string $message): array
    {
        return ['status' => $status, 'message' => $message];
    }
}

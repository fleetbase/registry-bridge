<?php

namespace Fleetbase\RegistryBridge\Support;

use Fleetbase\RegistryBridge\Exceptions\RegistryServiceException;
use Fleetbase\RegistryBridge\Exceptions\RegistryUnavailableException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;

/**
 * A self-hosted instance registering itself with the Registry Service: no code to paste and no sign-up first.
 *
 * What it sends (`POST /v1/instances/register/auto`): the app name, the app URL, the API and console versions, a
 * random key this instance generated for itself (kept in settings) and, when it has one, its current token. The
 * service answers with the instance token, creating the instance and an organization for it the first time and
 * finding the same instance again afterwards (the token, else the key and the host).
 *
 * The first admin's name and email, and their company's name for the organization, are sent only when
 * `REGISTRY_AUTO_REGISTER_OWNER` allows it for the trigger (see `ownerAllowed()`). The service emails that address a
 * link that confirms who owns the instance; until it is used the instance installs free extensions and cannot buy.
 * The address is sent by itself at most once: after that only an admin's "Send confirmation link" sends it again.
 *
 * Where it runs:
 *   onboarding  the first admin was just created (`Fleetbase\Events\AccountCreated`), after the response
 *   deploy      `registry:init`, which the deploy script runs on every boot
 *   schedule    `registry:auto-register --scheduled`, every 30 minutes
 *   admin       an admin opened Extensions, after the response
 *   install     an install or update was asked for (console or `registry:install`) while unregistered
 *   command     someone ran `registry:auto-register`
 *   manual      an admin pressed the button, or ran `registry:auto-register --force`
 *
 * An instance whose address is not a public host (`localhost`, a loopback address, a `.test`, `.local` or other
 * placeholder name, no `APP_URL` at all) or that runs with `APP_ENV=testing` is a developer's machine or a CI run:
 * onboarding, deploy and schedule never register it, so a CI run that starts a fresh stack does not add an instance
 * to the registry every time. It registers on demand (`admin`, `install`, `command`, `manual`), which is all local
 * development needs, and its first admin's address goes only when an admin presses "Send confirmation link".
 *
 * It never throws from `attempt()`, so a failure breaks none of them. A service that cannot be reached is tried
 * again with a growing wait (5 minutes up to 6 hours); a refusal (the service has it turned off, the instance was
 * revoked there) is tried again after a day. An admin who unregisters the instance pauses it until they register
 * again themselves. `REGISTRY_AUTO_REGISTER=false` turns all of it off; registering with a code always works.
 */
class AutoRegistration
{
    public const SETTING_KEY = 'registry-bridge.registry.instance_key';

    public const SETTING_STATE = 'registry-bridge.registry.auto_registration';

    public const LOCK = 'registry-bridge:auto-register';

    /** Seconds the lock is held at most, and how long a manual run waits for it (the others do not wait). */
    public const LOCK_SECONDS = 60;

    public const WAIT_SECONDS = 20;

    public const TRIGGER_ONBOARDING = 'onboarding';

    public const TRIGGER_DEPLOY = 'deploy';

    public const TRIGGER_SCHEDULE = 'schedule';

    public const TRIGGER_ADMIN = 'admin';

    public const TRIGGER_MANUAL = 'manual';

    public const TRIGGER_INSTALL = 'install';

    public const TRIGGER_COMMAND = 'command';

    /** Triggers that are someone asking: they register an instance that only registers on demand (see `onDemandReason()`). */
    public const ON_DEMAND_TRIGGERS = [self::TRIGGER_ADMIN, self::TRIGGER_INSTALL, self::TRIGGER_COMMAND, self::TRIGGER_MANUAL];

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_CURRENT = 'current';

    public const STATUS_REGISTERED = 'registered';

    public const STATUS_ROTATED = 'rotated';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_BUSY = 'busy';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_REFUSED = 'refused';

    public const STATUS_FAILED = 'failed';

    /** Not registered by this trigger: the instance registers only on demand (a placeholder host, `APP_ENV=testing`). */
    public const STATUS_ON_DEMAND = 'on_demand';

    /** Minutes to wait after the first, second, … failed attempt; the last one repeats. */
    public const BACKOFF_MINUTES = [5, 15, 60, 180, 360];

    /** Minutes to wait after the service refused. */
    public const REFUSED_MINUTES = 1440;

    /** Minutes between checks that the service still accepts the stored token (the scheduler; a deploy always checks). */
    public const CHECK_MINUTES = 360;

    /** Domains that are not anyone's mailbox: a placeholder address is never sent. */
    public const PLACEHOLDER_DOMAINS = ['localhost', 'example.com', 'example.org', 'example.net'];

    public const PLACEHOLDER_SUFFIXES = ['.local', '.localhost', '.test', '.example', '.invalid', '.internal', '.lan'];

    /** Environments that are never someone's install (`APP_ENV`). */
    public const ON_DEMAND_ENVIRONMENTS = ['testing'];

    /** @var (\Closure(): array<int, array<string, mixed>>)|null */
    protected static ?\Closure $adminResolver = null;

    /**
     * Try to register, and never throw: what happened comes back as the result.
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    public static function attempt(string $trigger = self::TRIGGER_MANUAL, bool $force = false): array
    {
        try {
            return static::ensure($trigger, $force);
        } catch (\Throwable $e) {
            try {
                Log::warning('registry-bridge: registering this instance with the Registry Service failed: ' . $e->getMessage());
            } catch (\Throwable) {
                // Nothing to log to this early in a boot
            }

            return static::result(static::STATUS_FAILED, 'Registering this instance with the Registry Service failed: ' . $e->getMessage());
        }
    }

    /**
     * Make sure this instance holds a token the service accepts and, when the trigger allows it, that the service
     * was told who to ask to confirm the owner.
     *
     * @param bool $force ignore the wait after a failure and check the token with the service
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    public static function ensure(string $trigger = self::TRIGGER_MANUAL, bool $force = false): array
    {
        $config = RegistryConfig::current();
        if (!$config->autoRegister()) {
            return static::result(static::STATUS_DISABLED, static::disabledReason($config));
        }

        $manual = $force || $trigger === static::TRIGGER_MANUAL;
        $state  = $config->autoRegistration();
        if (($state['paused'] ?? false) === true && !$manual) {
            return static::result(static::STATUS_PAUSED, 'An admin unregistered this instance; it registers again when an admin asks it to.');
        }

        if (!static::needsRegistration($config, $state, $trigger, $manual)) {
            return static::settleOwner($config, $trigger, static::result(static::STATUS_CURRENT, 'Already registered with the Registry Service.', $config->instance()));
        }

        if (!$manual && !in_array($trigger, static::ON_DEMAND_TRIGGERS, true) && ($reason = static::onDemandReason()) !== null) {
            return static::result(static::STATUS_ON_DEMAND, sprintf('Not registered with the Registry Service by %s: %s. It registers when an admin opens Extensions, before an install, or with php artisan registry:auto-register.', $trigger, $reason));
        }

        if (!$manual && static::waiting($state['retry_after'] ?? null)) {
            return static::result(static::STATUS_WAITING, 'The last attempt failed; the next one is after ' . $state['retry_after'] . '.' . (is_string($state['last_error'] ?? null) ? ' ' . $state['last_error'] : ''));
        }

        $seen = $config->instanceToken();

        return static::locked($manual, fn () => static::registerUnlessCurrent($trigger, $seen));
    }

    /**
     * Whether a registration request is needed: no token, a token from another service, or (on a deploy, a forced
     * run, and every few hours from the scheduler) a token the service no longer accepts.
     *
     * The token is only checked for an instance that registered itself: the service finds that one again by its key.
     * An instance registered with a code is left alone, as before; registering it again takes a code.
     *
     * @param array<string, mixed> $state
     */
    protected static function needsRegistration(RegistryConfig $config, array $state, string $trigger, bool $manual): bool
    {
        $serviceUrl = $config->serviceUrl();
        if (!$config->isRegistered() || ($config->instance()['service_url'] ?? $serviceUrl) !== $serviceUrl) {
            return true;
        }

        $check = $manual || in_array($trigger, [static::TRIGGER_DEPLOY, static::TRIGGER_COMMAND], true)
            || ($trigger === static::TRIGGER_SCHEDULE && !static::waiting(static::after($state['checked_at'] ?? null, static::CHECK_MINUTES)));
        if (!$check || !is_string($state['registered_at'] ?? null)) {
            return false;
        }

        $accepted = RegistryClient::fromConfig($config)->instanceTokenAccepted();
        if ($accepted !== null) {
            static::remember(['checked_at' => static::now()]);
        }

        // Unreachable: keep the token and say nothing; the next check asks again
        return $accepted === false;
    }

    /**
     * Inside the lock: read the settings again (another process may have registered meanwhile), then register.
     *
     * @param string|null $seen the token this process held when it decided to register
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    protected static function registerUnlessCurrent(string $trigger, ?string $seen): array
    {
        RegistrySettings::forgetCached();
        RegistrySettings::instance()->apply();
        $config     = RegistryConfig::current();
        $state      = $config->autoRegistration();
        $serviceUrl = $config->serviceUrl() ?? RegistryConfig::DEFAULT_SERVICE_URL;

        // Another process registered while this one waited for the lock: it stored a token this one had not seen
        if ($config->isRegistered() && $config->instanceToken() !== $seen && ($config->instance()['service_url'] ?? $serviceUrl) === $serviceUrl) {
            return static::settleOwner($config, $trigger, static::result(static::STATUS_CURRENT, 'Already registered with the Registry Service.', $config->instance()));
        }

        $owner      = static::ownerAllowed($trigger, $config->autoRegisterOwner(), static::onDemandReason() !== null) && !static::ownerAsked($state) ? static::firstAdmin() : null;
        $client     = new RegistryClient($serviceUrl, null, $config);
        $key        = static::key($config);

        try {
            try {
                $registration = $client->registerSelf(static::payload($config, $serviceUrl, $key, $owner));
            } catch (RegistryServiceException $e) {
                // An address the service will not take must not keep the instance from registering
                if ($owner === null || $e->status() !== 422) {
                    throw $e;
                }

                $registration = $client->registerSelf(static::payload($config, $serviceUrl, $key, null));
                $owner        = null;
            }
        } catch (RegistryUnavailableException $e) {
            return static::failed($state, static::STATUS_UNAVAILABLE, 'The Registry Service could not be reached; this instance registers itself when it can.', null);
        } catch (RegistryServiceException $e) {
            if ($e->status() >= 500 || $e->status() === 429) {
                return static::failed($state, static::STATUS_UNAVAILABLE, 'The Registry Service could not register this instance now (HTTP ' . $e->status() . '); it is tried again later.', null);
            }

            return static::failed($state, static::STATUS_REFUSED, $e->getMessage(), $e->serviceCode() ?? (in_array($e->status(), [404, 405], true) ? 'not_supported' : 'refused'));
        }

        $summary = static::store()::store($registration, $serviceUrl);
        $rotated = ($summary['rotated'] ?? false) === true;
        static::remember([
            'registered_at' => static::now(),
            'trigger'       => $trigger,
            'checked_at'    => static::now(),
            'attempts'      => 0,
            'retry_after'   => null,
            'last_error'    => null,
            'refusal'       => null,
            'paused'        => false,
            // A new instance (another service, a new host) has not asked anyone yet, whatever an earlier one did
            'owner'         => $owner !== null ? ['asked_at' => static::now(), 'user' => $owner['id'] ?? null] : ($rotated ? ($state['owner'] ?? null) : null),
        ]);

        return static::settleOwner(RegistryConfig::current(), $trigger, static::result(
            $rotated ? static::STATUS_ROTATED : static::STATUS_REGISTERED,
            sprintf('%s %s (%s) with %s.', $rotated ? 'Re-registered' : 'Registered', $summary['name'] ?? 'this instance', $summary['id'] ?? 'unknown id', $serviceUrl),
            $summary,
            $owner !== null ? 'asked' : null
        ));
    }

    /**
     * After a registration or on a registered instance: tell the service who to ask to confirm the owner, when the
     * instance has none, the trigger allows it and it was not asked before. Failures here never change the result.
     *
     * @param array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null} $result
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    protected static function settleOwner(RegistryConfig $config, string $trigger, array $result): array
    {
        if ($result['owner'] !== null || $config->isLinked() || !$config->isRegistered()) {
            return $result;
        }

        $state = $config->autoRegistration();
        if (!static::ownerAllowed($trigger, $config->autoRegisterOwner(), static::onDemandReason() !== null) || static::ownerAsked($state) || static::waiting($state['owner']['retry_after'] ?? null)) {
            return $result;
        }

        $outcome = static::askOwner($config);

        return [...$result, 'owner' => $outcome['status'], 'summary' => RegistryConfig::current()->instance() ?: $result['summary']];
    }

    /**
     * Ask the service to email the link that confirms who owns this instance: the first admin, or the address an
     * admin typed. Used by `settleOwner()` and by the admin's "Send confirmation link".
     *
     * @return array{status: string, message: string} status is `asked`, `linked`, `no_admin`, `not_registered`, `limited`, `unavailable` or `refused`
     */
    public static function askOwner(?RegistryConfig $config = null, ?string $email = null, ?string $name = null): array
    {
        $config ??= RegistryConfig::current();
        if (!$config->isRegistered()) {
            return ['status' => 'not_registered', 'message' => 'Register this instance with the Registry Service first.'];
        }

        $owner = is_string($email) && trim($email) !== '' ? ['id' => null, 'email' => trim($email), 'name' => $name, 'company' => null] : static::firstAdmin();
        if ($owner === null || !static::usableEmail($owner['email'] ?? null)) {
            return ['status' => 'no_admin', 'message' => 'No admin with an email address the confirmation link can be sent to.'];
        }

        $state = $config->autoRegistration();

        try {
            $status = RegistryClient::fromConfig($config)->nameOwner($owner['email'], $owner['name'] ?? null, $owner['company'] ?? null);
        } catch (RegistryUnavailableException $e) {
            static::remember(['owner' => [...(is_array($state['owner'] ?? null) ? $state['owner'] : []), 'retry_after' => static::after(static::now(), static::BACKOFF_MINUTES[1])]]);

            return ['status' => 'unavailable', 'message' => 'The Registry Service could not be reached; try again in a few minutes.'];
        } catch (RegistryServiceException $e) {
            if ($e->status() === 409) {
                static::observe(['linked' => true, 'owner_status' => 'confirmed']);

                return ['status' => 'linked', 'message' => 'This instance already has a confirmed owner.'];
            }

            $limited = $e->status() === 429;
            static::remember(['owner' => [...(is_array($state['owner'] ?? null) ? $state['owner'] : []), 'retry_after' => static::after(static::now(), $limited ? static::REFUSED_MINUTES : static::BACKOFF_MINUTES[2])]]);

            return ['status' => $limited ? 'limited' : 'refused', 'message' => $e->getMessage()];
        }

        static::remember(['owner' => ['asked_at' => static::now(), 'user' => $owner['id'] ?? null]]);
        static::observe(['linked' => false, 'owner_status' => $status]);

        return ['status' => 'asked', 'message' => 'The Registry Service emails the confirmation link to the address it was given.'];
    }

    /**
     * Keep what is stored about the instance in step with what the service says now (`GET /v1/instances/me`): the
     * owner confirming on the service's website is seen here the next time the catalog reads the instance.
     *
     * @param array<string, mixed> $instance `instance` from the service
     */
    public static function observe(array $instance): void
    {
        if (!array_key_exists('linked', $instance)) {
            return;
        }

        try {
            $summary = RegistryConfig::current()->instance();
            if ($summary === []) {
                return;
            }

            $linked = $instance['linked'] !== false;
            $status = is_string($instance['owner_status'] ?? null) ? $instance['owner_status'] : ($linked ? 'confirmed' : 'none');
            if (($summary['linked'] ?? true) === $linked && ($summary['owner_status'] ?? null) === $status) {
                return;
            }

            static::store()::remember(InstanceRegistration::SETTING_INSTANCE, [...$summary, 'linked' => $linked, 'owner_status' => $status]);
        } catch (\Throwable $e) {
            // What is shown about the owner is a convenience; the service decides what the instance may do
        }
    }

    /**
     * An admin unregistered the instance: stay unregistered until an admin registers it again.
     */
    public static function pause(): void
    {
        static::remember(['paused' => true, 'retry_after' => null, 'attempts' => 0, 'last_error' => null, 'refusal' => null]);
    }

    /**
     * Whether an automatic trigger has something to do now, without asking the service: used to decide whether an
     * admin opening Extensions starts an attempt after the response.
     */
    public static function due(string $trigger = self::TRIGGER_ADMIN, ?RegistryConfig $config = null): bool
    {
        $config ??= RegistryConfig::current();
        if (!$config->autoRegister()) {
            return false;
        }

        $state = $config->autoRegistration();
        if (($state['paused'] ?? false) === true) {
            return false;
        }

        $onDemand = static::onDemandReason() !== null;
        if (!$config->isRegistered()) {
            return !static::waiting($state['retry_after'] ?? null) && (!$onDemand || in_array($trigger, static::ON_DEMAND_TRIGGERS, true));
        }

        return !$config->isLinked()
            && static::ownerAllowed($trigger, $config->autoRegisterOwner(), $onDemand)
            && !static::ownerAsked($state)
            && !static::waiting($state['owner']['retry_after'] ?? null);
    }

    /**
     * What the onboarding form can say before the first admin exists: whether this instance registers itself, and
     * whether creating the first admin sends their name and email to the registry (for the owner confirmation link).
     *
     * `on_demand`: it registers only when an admin opens Extensions or installs (a placeholder host, `APP_ENV=testing`).
     *
     * @return array{registers: bool, sends_owner: bool, on_demand: bool, service_url: string|null}
     */
    public static function notice(?RegistryConfig $config = null): array
    {
        $config ??= RegistryConfig::current();
        $state     = $config->autoRegistration();
        $registers = $config->autoRegister() && ($state['paused'] ?? false) !== true;
        $onDemand  = $registers && static::onDemandReason() !== null;

        return [
            'registers'   => $registers,
            'on_demand'   => $onDemand,
            'sends_owner' => $registers
                && static::ownerAllowed(static::TRIGGER_ONBOARDING, $config->autoRegisterOwner(), $onDemand)
                && !static::ownerAsked($state)
                && (!$config->isRegistered() || !$config->isLinked()),
            'service_url' => $registers ? $config->serviceUrl() : null,
        ];
    }

    /**
     * Onboarding created an account: when it is an admin's (the first user of an install) and there is something to
     * do, register after the response. Later sign-ups are not admins and start nothing.
     */
    public static function onAccountCreated(mixed $user): void
    {
        try {
            if (!is_object($user) || ($user->type ?? null) !== 'admin' || !static::due(static::TRIGGER_ONBOARDING)) {
                return;
            }

            static::later(static::TRIGGER_ONBOARDING);
        } catch (\Throwable $e) {
            // Onboarding never fails over the registry
        }
    }

    /**
     * Attempt after the response was sent, so the request that started it never waits for the service. In a console
     * command, and where the application cannot defer, it runs now.
     */
    public static function later(string $trigger): void
    {
        $app = Container::getInstance();
        if (method_exists($app, 'terminating') && method_exists($app, 'runningInConsole') && !$app->runningInConsole()) {
            $app->terminating(fn () => static::attempt($trigger));

            return;
        }

        static::attempt($trigger);
    }

    /**
     * Whether the trigger may send the first admin's name and email under the configured mode. On an instance that
     * registers only on demand (`$onDemand`) the default mode sends it only when an admin asks (`manual`).
     */
    public static function ownerAllowed(string $trigger, string $mode, bool $onDemand = false): bool
    {
        return match ($mode) {
            RegistryConfig::OWNER_ALWAYS => true,
            RegistryConfig::OWNER_ASK    => $trigger === static::TRIGGER_MANUAL,
            default                      => in_array($trigger, $onDemand ? [static::TRIGGER_MANUAL] : [static::TRIGGER_ONBOARDING, static::TRIGGER_ADMIN, static::TRIGGER_MANUAL], true),
        };
    }

    /**
     * Why this instance registers only on demand, or null when every trigger may register it: `APP_ENV=testing`, or
     * an `APP_URL` whose host is not public (see `placeholderHost()`).
     */
    public static function onDemandReason(): ?string
    {
        try {
            $env = config('app.env');
            if (is_string($env) && in_array(strtolower(trim($env)), static::ON_DEMAND_ENVIRONMENTS, true)) {
                return 'APP_ENV is ' . trim($env);
            }

            $url = config('app.url');
        } catch (\Throwable $e) {
            return null;
        }

        if (!static::placeholderHost($url)) {
            return null;
        }

        $host = static::hostOf($url);

        return $host === null ? 'APP_URL is not set' : sprintf('its address (%s) is not a public host', $host);
    }

    /**
     * Whether a URL or host names no public host: none at all, `localhost`, a loopback or other reserved address, a
     * name without a dot, or a name under a placeholder domain or suffix (`.test`, `.local`, `.localhost`, …).
     * A private network address (10.x, 192.168.x) is someone's install and is not a placeholder.
     */
    public static function placeholderHost(mixed $url): bool
    {
        $host = static::hostOf($url);
        if ($host === null) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false;
        }

        if (!str_contains($host, '.') || in_array($host, static::PLACEHOLDER_DOMAINS, true)) {
            return true;
        }

        foreach ([...static::PLACEHOLDER_SUFFIXES, ...array_map(fn (string $domain) => '.' . $domain, static::PLACEHOLDER_DOMAINS)] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The lower-cased host of a URL or bare host name (IPv6 without brackets), or null.
     */
    protected static function hostOf(mixed $url): ?string
    {
        if (!is_string($url) || trim($url) === '') {
            return null;
        }

        $url  = trim($url);
        $host = parse_url(str_contains($url, '://') ? $url : 'http://' . $url, PHP_URL_HOST);
        $host = is_string($host) ? strtolower(rtrim(trim($host, '[]'), '.')) : '';

        return $host !== '' ? $host : null;
    }

    /**
     * Before an install or update: an instance that is not registered yet registers now, so the install does not
     * fail on it. Never throws; the install reports what is still missing.
     */
    public static function beforeInstall(): void
    {
        try {
            $config = RegistryConfig::current();
            if ($config->isRegistered() || !static::due(static::TRIGGER_INSTALL, $config)) {
                return;
            }

            static::attempt(static::TRIGGER_INSTALL);
        } catch (\Throwable $e) {
            // The install goes on and says the instance is not registered
        }
    }

    /**
     * Body of `POST /v1/instances/register/auto`.
     *
     * @param array{id?: string|null, email?: string|null, name?: string|null, company?: string|null}|null $owner
     *
     * @return array<string, mixed>
     */
    public static function payload(RegistryConfig $config, string $serviceUrl, string $key, ?array $owner = null): array
    {
        $name = config('app.name');
        $name = is_string($name) && trim($name) !== '' ? trim($name) : 'Fleetbase';

        $payload = array_filter([
            'name'              => $name,
            'kind'              => RegistryConfig::KIND_SELF_HOSTED,
            'host'              => is_string(config('app.url')) ? trim((string) config('app.url')) : null,
            'console_version'   => InstanceRegistration::detectConsoleVersion(is_string(config('fleetbase.console.path')) ? config('fleetbase.console.path') : null),
            'api_version'       => InstanceRegistration::detectApiVersion(),
            'instance_key'      => $key,
            'previous_token'    => InstanceRegistration::previousToken($config, $serviceUrl),
            'organization_name' => $owner !== null && is_string($owner['company'] ?? null) && trim($owner['company']) !== '' ? mb_substr(trim($owner['company']), 0, 120) : null,
        ], fn ($value) => is_string($value) && $value !== '');

        if ($owner !== null && static::usableEmail($owner['email'] ?? null)) {
            $payload['owner'] = array_filter([
                'email' => trim((string) $owner['email']),
                'name'  => is_string($owner['name'] ?? null) && trim($owner['name']) !== '' ? mb_substr(trim($owner['name']), 0, 120) : null,
            ]);
        }

        return $payload;
    }

    /**
     * The first admin: the earliest created user of type `admin` that has an address mail can reach (the oldest id
     * breaks a tie, a placeholder such as admin@localhost is passed over). Null when there is none yet, as on a
     * fresh install before onboarding: the instance then registers without an owner and names one later.
     *
     * @return array{id: string|null, email: string, name: string|null, company: string|null}|null
     */
    public static function firstAdmin(): ?array
    {
        try {
            $admins = static::$adminResolver ? (static::$adminResolver)() : static::admins();
        } catch (\Throwable $e) {
            return null;
        }

        return static::pickOwner($admins);
    }

    /**
     * Pick the first admin from candidate rows (`id`, `email`, `name`, `company`, `created_at`, `sequence`).
     *
     * @param array<int, array<string, mixed>> $admins
     *
     * @return array{id: string|null, email: string, name: string|null, company: string|null}|null
     */
    public static function pickOwner(array $admins): ?array
    {
        $admins = array_values(array_filter($admins, fn ($admin) => is_array($admin) && static::usableEmail($admin['email'] ?? null)));
        usort($admins, fn (array $a, array $b) => [static::timestamp($a['created_at'] ?? null), (int) ($a['sequence'] ?? 0)] <=> [static::timestamp($b['created_at'] ?? null), (int) ($b['sequence'] ?? 0)]);

        $first = $admins[0] ?? null;
        if ($first === null) {
            return null;
        }

        $text = fn (mixed $value) => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return ['id' => $text($first['id'] ?? null), 'email' => trim((string) $first['email']), 'name' => $text($first['name'] ?? null), 'company' => $text($first['company'] ?? null)];
    }

    /**
     * Whether mail could reach the address: well formed, and not on a placeholder domain.
     */
    public static function usableEmail(mixed $email): bool
    {
        if (!is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $domain = strtolower(substr(strrchr(trim($email), '@') ?: '@', 1));
        if (!str_contains($domain, '.') || in_array($domain, static::PLACEHOLDER_DOMAINS, true)) {
            return false;
        }

        foreach (static::PLACEHOLDER_SUFFIXES as $suffix) {
            if (str_ends_with($domain, $suffix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replace how the admins are read (tests, which have no database).
     *
     * @param (\Closure(): array<int, array<string, mixed>>)|null $resolver
     */
    public static function resolveAdminsUsing(?\Closure $resolver): void
    {
        static::$adminResolver = $resolver;
    }

    /**
     * The admins of this instance, oldest first, as rows for `pickOwner()`.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function admins(): array
    {
        $users = \Fleetbase\Models\User::query()
            ->where('type', 'admin')
            ->whereNotNull('email')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(25)
            ->get(['id', 'uuid', 'email', 'name', 'company_uuid', 'created_at']);

        $companies = \Fleetbase\Models\Company::query()
            ->whereIn('uuid', $users->pluck('company_uuid')->filter()->unique()->values()->all())
            ->pluck('name', 'uuid');

        return $users->map(fn ($user) => [
            'id'         => $user->uuid,
            'email'      => $user->email,
            'name'       => $user->name,
            'company'    => $companies[$user->company_uuid] ?? null,
            'created_at' => $user->created_at,
            'sequence'   => $user->id,
        ])->all();
    }

    /**
     * This instance's key: generated once and kept in settings. With the host it finds the same instance again on
     * the service when the token was lost.
     */
    public static function key(?RegistryConfig $config = null): string
    {
        $key = ($config ?? RegistryConfig::current())->instanceKey();
        if ($key !== null && strlen($key) >= 32) {
            return $key;
        }

        $key = bin2hex(random_bytes(32));
        static::store()::remember(static::SETTING_KEY, $key);

        return $key;
    }

    /**
     * The owner details an admin sees in Registry config: who the link goes to, and where it stands.
     *
     * `on_demand` says why this instance registers only when someone asks (a placeholder host, `APP_ENV=testing`).
     *
     * @return array{enabled: bool, mode: string, paused: bool, on_demand: string|null, retry_after: string|null, last_error: string|null, refusal: string|null, owner_asked_at: string|null}
     */
    public static function describe(?RegistryConfig $config = null): array
    {
        $config ??= RegistryConfig::current();
        $state = $config->autoRegistration();
        $text  = fn (mixed $value) => is_string($value) && $value !== '' ? $value : null;

        return [
            'enabled'        => $config->autoRegister(),
            'mode'           => $config->autoRegisterOwner(),
            'paused'         => ($state['paused'] ?? false) === true,
            'on_demand'      => $config->autoRegister() ? static::onDemandReason() : null,
            'retry_after'    => static::waiting($state['retry_after'] ?? null) ? $text($state['retry_after']) : null,
            'last_error'     => $text($state['last_error'] ?? null),
            'refusal'        => $text($state['refusal'] ?? null),
            'owner_asked_at' => $text($state['owner']['asked_at'] ?? null),
        ];
    }

    /**
     * Record a failed attempt and when to try again.
     *
     * @param array<string, mixed> $state
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    protected static function failed(array $state, string $status, string $message, ?string $refusal): array
    {
        $attempts = (int) ($state['attempts'] ?? 0) + 1;
        $minutes  = $status === static::STATUS_REFUSED ? static::REFUSED_MINUTES : static::BACKOFF_MINUTES[min($attempts, count(static::BACKOFF_MINUTES)) - 1];

        static::remember([
            'attempts'    => $attempts,
            'retry_after' => static::after(static::now(), $minutes),
            'last_error'  => mb_substr($message, 0, 300),
            'refusal'     => $refusal,
        ]);

        return static::result($status, $message);
    }

    /**
     * Run inside the cache lock, so replicas and overlapping triggers send one registration. A manual run waits for
     * the lock; the others give way.
     *
     * @param \Closure(): array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null} $callback
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    protected static function locked(bool $wait, \Closure $callback): array
    {
        $cache = Container::getInstance()->make('cache');
        $store = ($cache instanceof CacheFactory ? $cache->store() : $cache)->getStore();
        if (!$store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock(static::LOCK, static::LOCK_SECONDS);

        try {
            if ($wait) {
                return $lock->block(static::WAIT_SECONDS, $callback);
            }

            $result = $lock->get($callback);
        } catch (LockTimeoutException $e) {
            $result = false;
        }

        return is_array($result) ? $result : static::result(static::STATUS_BUSY, 'Another process is registering this instance.');
    }

    /**
     * @param array<string, mixed> $state
     */
    protected static function ownerAsked(array $state): bool
    {
        return is_string($state['owner']['asked_at'] ?? null) && $state['owner']['asked_at'] !== '';
    }

    /**
     * Merge changes into the stored state.
     *
     * @param array<string, mixed> $changes
     */
    protected static function remember(array $changes): void
    {
        $state = array_filter([...RegistryConfig::current()->autoRegistration(), ...$changes], fn ($value) => $value !== null);
        // Never an empty array: the settings reader treats that as "not stored" and would keep the old value
        static::store()::remember(static::SETTING_STATE, $state !== [] ? $state : ['attempts' => 0]);
    }

    /**
     * The settings writer, from the container so tests can record the writes.
     *
     * @return class-string<InstanceRegistration>|InstanceRegistration
     */
    protected static function store(): InstanceRegistration|string
    {
        $container = Container::getInstance();

        return $container->bound(InstanceRegistration::class) ? $container->make(InstanceRegistration::class) : new InstanceRegistration();
    }

    protected static function disabledReason(RegistryConfig $config): string
    {
        return match (true) {
            !$config->usesService()                                        => 'No Registry Service URL is set.',
            $config->isCloudDeployment()                                   => 'Only a self-hosted instance registers itself; Fleetbase Cloud registers through its platform registration (registry:cloud-register).',
            default                                                        => 'Automatic registration is off (REGISTRY_AUTO_REGISTER=false). Register with a code: php artisan registry:register <code>.',
        };
    }

    protected static function now(): string
    {
        return date(DATE_ATOM);
    }

    /**
     * A time `$minutes` after an ISO time, or null without one.
     */
    protected static function after(mixed $time, int $minutes): ?string
    {
        $from = static::timestamp($time);

        return $from > 0 ? date(DATE_ATOM, $from + $minutes * 60) : null;
    }

    /**
     * Whether an ISO time is still in the future.
     */
    protected static function waiting(mixed $until): bool
    {
        return static::timestamp($until) > time();
    }

    protected static function timestamp(mixed $time): int
    {
        if ($time instanceof \DateTimeInterface) {
            return $time->getTimestamp();
        }

        return is_string($time) && $time !== '' ? (int) (strtotime($time) ?: 0) : 0;
    }

    /**
     * @param array<string, mixed>|null $summary
     *
     * @return array{status: string, message: string, summary: array<string, mixed>|null, owner: string|null}
     */
    protected static function result(string $status, string $message, ?array $summary = null, ?string $owner = null): array
    {
        return ['status' => $status, 'message' => $message, 'summary' => $summary !== [] ? $summary : null, 'owner' => $owner];
    }
}

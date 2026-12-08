<?php

namespace Fleetbase\RegistryBridge\Support;

use Fleetbase\Support\Utils as SupportUtils;

/**
 * Resolved Registry Service settings for this instance.
 *
 * The Registry Service (`registry.service_url`) serves the catalog, the npm and Composer package endpoints
 * and the instance API. Built from the merged `registry-bridge.registry` config (settings override env), or
 * from a plain array in tests. The stored settings are read again once per Octane request or queued job
 * (`RegistrySettings`), so a registration made in another process or worker applies without restarting workers.
 *
 * @phpstan-consistent-constructor
 */
class RegistryConfig
{
    public const V2 = 'v2';

    public const DEFAULT_SERVICE_URL = 'https://registry.fleetbase.io';

    public const KIND_SELF_HOSTED = 'self_hosted';

    public const KIND_CLOUD = 'cloud';

    public const OWNER_ALWAYS = 'always';

    public const OWNER_ADMIN = 'admin';

    public const OWNER_ASK = 'ask';

    /** Shown while the cutover freeze is on and no message was given. */
    public const DEFAULT_MAINTENANCE_MESSAGE = 'Extensions are being moved to the new Fleetbase registry. Installing, updating, uninstalling and buying extensions are paused until the move is finished.';

    /**
     * @param array<string, mixed> $registry the `registry-bridge.registry` config array
     */
    public function __construct(protected array $registry = [])
    {
    }

    /**
     * Settings for the running application, with the stored settings applied for this request or job.
     */
    public static function current(): static
    {
        RegistrySettings::instance()->ensureApplied();

        $registry = config('registry-bridge.registry', []);

        return new static(is_array($registry) ? $registry : []);
    }

    /**
     * Registry Service base URL without a trailing slash, or null when none is configured.
     */
    public function serviceUrl(): ?string
    {
        $url = $this->string('service_url');

        return $url !== '' ? static::normalizeUrl($url) : null;
    }

    /**
     * Whether the catalog, installs and updates go through the Registry Service.
     */
    public function usesService(): bool
    {
        return $this->serviceUrl() !== null;
    }

    /**
     * Instance token (`flbi_…`) issued at registration, already decrypted.
     */
    public function instanceToken(): ?string
    {
        return $this->string('instance_token') ?: null;
    }

    /**
     * Whether this instance holds an instance token for the service.
     */
    public function isRegistered(): bool
    {
        return $this->instanceToken() !== null;
    }

    /**
     * What the service returned about this instance at registration (`id`, `name`, `organization`, …).
     *
     * @return array<string, mixed>
     */
    public function instance(): array
    {
        $instance = $this->registry['instance'] ?? [];

        return is_array($instance) ? $instance : [];
    }

    /**
     * The registry organization this instance is registered to (`id`, `slug`, `name`): it owns the licences
     * bought here, not the console company. Null before registration.
     *
     * @return array{id: string|null, slug: string|null, name: string|null}|null
     */
    public function organization(): ?array
    {
        $organization = $this->instance()['organization'] ?? null;
        if (!is_array($organization)) {
            return null;
        }

        $value = fn (string $key) => is_string($organization[$key] ?? null) && $organization[$key] !== '' ? $organization[$key] : null;
        $out   = ['id' => $value('id'), 'slug' => $value('slug'), 'name' => $value('name')];

        return array_filter($out) !== [] ? $out : null;
    }

    /**
     * Instance kind reported at registration and used to match an extension's hosting. Always `cloud` when this API
     * registers itself as the cloud instance.
     */
    public function instanceKind(): string
    {
        if ($this->cloudAutoRegister()) {
            return static::KIND_CLOUD;
        }

        $kind = $this->string('instance_kind');

        return in_array($kind, [static::KIND_SELF_HOSTED, static::KIND_CLOUD], true) ? $kind : static::KIND_SELF_HOSTED;
    }

    /**
     * Whether this API is a cloud instance that serves many companies: requests to the instance API then name the
     * company they are for (`X-Registry-Tenant`), whose organization owns the licences and installs.
     */
    public function actsForCompanies(): bool
    {
        return $this->instanceKind() === static::KIND_CLOUD;
    }

    /**
     * Shared secret that signs the cloud registration, or null.
     */
    public function platformSecret(): ?string
    {
        $secret = $this->registry['cloud']['platform_secret'] ?? null;

        return is_string($secret) && trim($secret) !== '' ? trim($secret) : null;
    }

    /**
     * Whether this API registers itself with the service as the cloud instance (`REGISTRY_CLOUD_AUTO_REGISTER` and the
     * platform secret both set).
     */
    public function cloudAutoRegister(): bool
    {
        return SupportUtils::castBoolean($this->registry['cloud']['auto_register'] ?? false) === true && $this->platformSecret() !== null;
    }

    /**
     * Whether this instance registers itself with the service (`REGISTRY_AUTO_REGISTER`, on by default): only a
     * self-hosted instance with a service URL. Fleetbase Cloud registers through its signed platform registration.
     */
    public function autoRegister(): bool
    {
        $enabled = $this->registry['auto_register']['enabled'] ?? true;

        return SupportUtils::castBoolean($enabled) !== false && $this->usesService() && !$this->isCloudDeployment();
    }

    /**
     * Whether this API is, or is set up to be, Fleetbase Cloud: the cloud instance kind, or cloud registration
     * switched on. A cloud deployment whose platform secret is missing must not register as a self-hosted instance.
     */
    public function isCloudDeployment(): bool
    {
        return $this->instanceKind() !== static::KIND_SELF_HOSTED
            || SupportUtils::castBoolean($this->registry['cloud']['auto_register'] ?? false) === true;
    }

    /**
     * When the first admin's name and email go to the service (`REGISTRY_AUTO_REGISTER_OWNER`): `always`, `admin`
     * (the default, also for a value that is not one of the three) or `ask`.
     */
    public function autoRegisterOwner(): string
    {
        $mode = $this->registry['auto_register']['owner'] ?? null;
        $mode = is_string($mode) ? strtolower(trim($mode)) : '';

        return in_array($mode, [static::OWNER_ALWAYS, static::OWNER_ADMIN, static::OWNER_ASK], true) ? $mode : static::OWNER_ADMIN;
    }

    /**
     * The random key this instance generated for itself, which with its host finds its instance again on the service.
     */
    public function instanceKey(): ?string
    {
        return $this->string('instance_key') ?: null;
    }

    /**
     * What the bridge remembers about registering itself (`AutoRegistration`): attempts, when to try again, whether
     * an admin unregistered it, and where the owner confirmation stands.
     *
     * @return array<string, mixed>
     */
    public function autoRegistration(): array
    {
        $state = $this->registry['auto_registration'] ?? [];

        return is_array($state) ? $state : [];
    }

    /**
     * False for an instance that registered itself until its owner confirmed it on the service: it installs free
     * extensions and cannot buy. True for an instance registered with a code, and when the service did not say.
     */
    public function isLinked(): bool
    {
        return ($this->instance()['linked'] ?? true) !== false;
    }

    /**
     * `confirmed`, `pending` (a confirmation link is out) or `none`; null when not registered.
     */
    public function ownerStatus(): ?string
    {
        if (!$this->isRegistered()) {
            return null;
        }

        $status = $this->instance()['owner_status'] ?? null;

        return is_string($status) && $status !== '' ? $status : ($this->isLinked() ? 'confirmed' : 'none');
    }

    /**
     * The cutover freeze: on when `registry:maintenance on` stored it or `REGISTRY_MAINTENANCE` forces it.
     *
     * @return array{enabled: bool, forced: bool, message: string, since: string|null}
     */
    public function maintenance(): array
    {
        $env    = is_array($this->registry['maintenance'] ?? null) ? $this->registry['maintenance'] : [];
        $stored = is_array($this->registry['maintenance_window'] ?? null) ? $this->registry['maintenance_window'] : [];
        $forced = SupportUtils::castBoolean($env['enabled'] ?? false) === true;
        $text   = fn (mixed $value) => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return [
            'enabled' => $forced || ($stored['enabled'] ?? false) === true,
            'forced'  => $forced,
            'message' => $text($stored['message'] ?? null) ?? $text($env['message'] ?? null) ?? static::DEFAULT_MAINTENANCE_MESSAGE,
            'since'   => $text($stored['since'] ?? null),
        ];
    }

    public function inMaintenance(): bool
    {
        return $this->maintenance()['enabled'];
    }

    /**
     * npm registry root served by the service (`<service>/npm/`).
     */
    public function npmRegistryUrl(): ?string
    {
        $url = $this->serviceUrl();

        return $url ? $url . '/npm/' : null;
    }

    /**
     * Composer repository root served by the service (`<service>/composer`).
     */
    public function composerRepositoryUrl(): ?string
    {
        $url = $this->serviceUrl();

        return $url ? $url . '/composer' : null;
    }

    /**
     * Publisher portal URL (the service's website), or null without a service.
     */
    public function publisherUrl(): ?string
    {
        $url = $this->string('publisher_url');
        if ($url !== '') {
            return static::normalizeUrl($url);
        }

        return $this->usesService() ? $this->serviceUrl() : null;
    }

    /**
     * Whether purchases go through the service checkout (`POST /v1/instances/me/purchases/checkout`).
     *
     * `checkout` is `auto` (on for a registered instance unless the service answered that it has no
     * checkout), or a boolean to force it.
     *
     * @param bool $serviceSupportsCheckout false once the service answered 404 or 405 to a checkout
     */
    public function checkoutEnabled(bool $serviceSupportsCheckout = true): bool
    {
        // An instance that registered itself buys nothing until its owner confirmed it (the service refuses the checkout)
        if (!$this->usesService() || !$this->isRegistered() || !$this->isLinked()) {
            return false;
        }

        $mode = $this->registry['checkout'] ?? 'auto';
        if (is_string($mode) && in_array(strtolower(trim($mode)), ['', 'auto'], true)) {
            return $serviceSupportsCheckout;
        }

        return SupportUtils::castBoolean($mode) === true;
    }

    /**
     * Prefix a URL with https:// when it has no scheme and drop the trailing slash.
     */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if (!preg_match('/^https?:\/\//i', $url)) {
            $url = 'https://' . $url;
        }

        return rtrim($url, '/');
    }

    protected function string(string $key): string
    {
        $value = $this->registry[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}

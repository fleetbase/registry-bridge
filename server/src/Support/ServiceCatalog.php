<?php

namespace Fleetbase\RegistryBridge\Support;

use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Fleetbase\RegistryBridge\Exceptions\RegistryException;
use Fleetbase\RegistryBridge\Support\Installer\Files;
use Fleetbase\RegistryBridge\Support\Installer\InstallerConfig;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineManifest;
use Fleetbase\Support\Utils;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;

/**
 * Explore, Installed and Purchased data read from the Registry Service (v2).
 *
 * Service listings are mapped into the shape the console's `registry-extension` model reads. Instance state
 * comes from the instance API:
 *
 * - `is_installed` and `update_available` from `GET /v1/instances/me/updates` (plus local install records),
 * - `is_purchased` from the organization's paid licences in `GET /v1/instances/me`,
 * - `is_licensed` from any licence there that lets it install a paid listing (bought, or an access grant),
 * - `current_bundle_version` from the listing's latest release.
 *
 * Everything here except `query()` and the client-backed helpers is pure, so it can be tested with recorded
 * service responses.
 */
class ServiceCatalog
{
    /** Subscription statuses that mean it has ended. */
    public const SUBSCRIPTION_ENDED = ['canceled', 'incomplete_expired', 'unpaid'];

    public const SOURCE = 'registry-service';

    /** Why a paid extension cannot be bought from an instance that registered itself and whose owner has not confirmed yet. */
    public const OWNER_UNCONFIRMED_REASON = 'Buying extensions needs a confirmed registry account for this Fleetbase. The registry emails a confirmation link to the first admin; an admin can send it again from Admin → Registry config.';

    public const DEFAULT_LIMIT = 30;

    public const MAX_LIMIT = 100;

    /** Product names of the core console extensions, by package name without scope and `-engine`. */
    public const CORE_EXTENSION_NAMES = [
        'fleetops'        => 'Fleet-Ops',
        'storefront'      => 'Storefront',
        'ledger'          => 'Ledger',
        'customer-portal' => 'Customer Portal',
        'pallet'          => 'Pallet',
        'valhalla'        => 'Valhalla',
        'vroom'           => 'VROOM',
        'ai'              => 'AI',
    ];

    /**
     * Record keys only the service's detail (`GET /v1/catalog/extensions/{slug}`) can fill, by the listing key each
     * comes from. Its lists (`GET /v1/catalog/extensions`) carry none of them, so `transform()` leaves these keys
     * out of a list entry instead of sending them empty.
     */
    public const DETAIL_FIELDS = [
        'description'        => 'description',
        'promotional_text'   => 'promotional_text',
        'languages'          => 'languages',
        'primary_language'   => 'languages',
        'website_url'        => 'website_url',
        'repo_url'           => 'repo_url',
        'support_url'        => 'support_url',
        'privacy_policy_url' => 'privacy_url',
        'tos_url'            => 'tos_url',
        'copyright'          => 'copyright',
        'screenshots'        => 'screenshots',
        'versions'           => 'versions',
    ];

    /**
     * One page of Explore, mapped, with the Explore request parameters (`query`, `category`, `page`, `limit`).
     *
     * Every published listing is returned, including those whose hosting excludes this instance's kind: they
     * carry `install_blocked_code` `hosting` and the reason, so the console can show why they cannot be
     * installed here.
     *
     * @param array<int, string> $localPackages package names installed on this instance according to local records
     *
     * @return LengthAwarePaginator<array<string, mixed>>
     *
     * @throws RegistryException
     */
    public static function query(Request $request, RegistryClient $client, RegistryConfig $config, array $localPackages = []): LengthAwarePaginator
    {
        $limit         = static::int($request->input('limit', static::DEFAULT_LIMIT), static::DEFAULT_LIMIT);
        $page          = max(1, static::int($request->input('page', 1), 1));
        $hideInstalled = Utils::castBoolean($request->input('hide_installed', false)) === true;
        $filters       = static::catalogFilters($request);

        $state = static::state($client, $config, $localPackages);

        // "Works with my Fleetbase": the registry keeps listings whose newest compatible release fits this console
        $console = static::str($state['versions']['console'] ?? '');
        if (Utils::castBoolean($request->input('compatible', false)) === true && $console !== '') {
            $filters['compatible'] = '1';
            $filters['console']    = $console;
        }

        // Installed state is only known here, so hiding installed listings pages over the whole filtered catalog
        if ($hideInstalled) {
            $items = array_values(array_filter(
                static::transformMany($client->allCatalogExtensions($filters), $state, $client->host()),
                fn (array $item) => $item['is_installed'] !== true
            ));
            $limit = $limit === -1 ? max(1, count($items)) : max(1, min($limit, static::MAX_LIMIT));

            return new LengthAwarePaginator(array_slice($items, ($page - 1) * $limit, $limit), count($items), $limit, $page, [
                'path'  => $request->url(),
                'query' => $request->query(),
            ]);
        }

        if ($limit === -1) {
            $listings = $client->allCatalogExtensions($filters);
            $items    = static::transformMany($listings, $state, $client->host());

            return new LengthAwarePaginator($items, count($items), max(1, count($items)), 1, [
                'path'  => $request->url(),
                'query' => $request->query(),
            ]);
        }

        $limit  = max(1, min($limit, static::MAX_LIMIT));
        $result = $client->catalogExtensions(array_merge($filters, ['page' => $page, 'limit' => $limit]));
        $meta   = $result['meta'];

        return new LengthAwarePaginator(
            static::transformMany($result['data'], $state, $client->host()),
            static::int($meta['total'] ?? count($result['data'])),
            max(1, static::int($meta['per_page'] ?? $limit, $limit)),
            max(1, static::int($meta['current_page'] ?? $page, $page)),
            ['path' => $request->url(), 'query' => $request->query()]
        );
    }

    /**
     * Categories from the service, shaped like the `Category` resource.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RegistryException
     */
    public static function categories(RegistryClient $client): array
    {
        $categories = [];
        foreach ($client->catalogCategories() as $category) {
            $mapped = static::transformCategory($category);
            if ($mapped !== null) {
                $categories[] = $mapped;
            }
        }

        return $categories;
    }

    /**
     * One mapped listing by slug or `ext_` id, or null when the service does not have it.
     *
     * @param array<int, string> $localPackages
     *
     * @return array<string, mixed>|null
     *
     * @throws RegistryException
     */
    public static function find(string $id, RegistryClient $client, RegistryConfig $config, array $localPackages = []): ?array
    {
        $listing = $client->catalogExtension($id);
        if ($listing === null) {
            return null;
        }

        return static::transform($listing, static::state($client, $config, $localPackages), $client->host());
    }

    /**
     * Extensions installed on this instance: what the service reports in `updates` plus local install records
     * (an install whose report did not reach the service still shows), each joined with its catalog listing.
     *
     * @param array<int, array<string, mixed>> $localInstalls local records: `extension_id`, `slug`, `name`, `npm_package`, `composer_package`, `version`
     * @param array<int, string>               $localPackages
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RegistryException
     */
    public static function installed(RegistryClient $client, RegistryConfig $config, array $localInstalls = [], array $localPackages = []): array
    {
        $state    = static::state($client, $config, $localPackages);
        $listings = static::listingsById(static::safeCatalog($client));

        $installed = [];
        foreach ($state['installed'] as $id => $entry) {
            $installed[$id] = $listings[$id] ?? static::listingFromReference(static::arr($entry['extension'] ?? null), static::arr($entry['installed'] ?? null) ?: null);
        }

        foreach ($localInstalls as $local) {
            $id = static::str($local['extension_id'] ?? '');
            if ($id === '' || isset($installed[$id])) {
                continue;
            }

            $installed[$id]       = $listings[$id] ?? static::listingFromLocalInstall($local);
            $state['local_ids'][] = $id;
        }

        return static::transformMany(array_values($installed), $state, $client->host());
    }

    /**
     * Extensions the instance's organization bought: active paid licences, and paid licences the service has
     * since revoked (refund, dispute, staff) so their state and receipt stay visible. A revoked licence does
     * not entitle installs; `is_purchased` stays false for it and `meta.licence_state` says why.
     *
     * @param array<int, string> $localPackages
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RegistryException
     */
    public static function purchased(RegistryClient $client, RegistryConfig $config, array $localPackages = []): array
    {
        $state    = static::state($client, $config, $localPackages);
        $listings = static::listingsById(static::safeCatalog($client));

        $purchased = [];
        foreach ($state['licences'] as $id => $licence) {
            if (!static::isPaidKind($licence)) {
                continue;
            }

            $purchased[] = $listings[$id] ?? static::listingFromReference(static::arr($licence['extension'] ?? null), null);
        }

        return static::transformMany($purchased, $state, $client->host());
    }

    /**
     * Resolve a package name, slug or `ext_` id to a published listing and its package names.
     *
     * @return array{extension: array<string, mixed>, npm: string|null, composer: string|null}|null
     *
     * @throws RegistryException
     */
    public static function lookup(string $package, RegistryClient $client): ?array
    {
        $package = trim($package);
        if ($package === '') {
            return null;
        }

        $listing = static::findListingByPackage($client->allCatalogExtensions(RegistryClient::WITH_PRIVATE), $package);
        if ($listing === null && !str_contains($package, '/')) {
            $listing = $client->catalogExtension($package);
        }

        if ($listing === null) {
            return null;
        }

        $packages = static::packages($listing);

        return ['extension' => $listing, 'npm' => $packages['npm'], 'composer' => $packages['composer']];
    }

    /**
     * The service catalog filters from the Explore request: `q` (from `query`), `category`, `pricing`, `hosting`,
     * `sort` and `featured` (`1`: staff-featured listings only; `sort=featured` lists them first instead).
     *
     * @return array<string, string>
     */
    public static function catalogFilters(Request $request): array
    {
        return array_filter([
            'q'        => trim(static::str($request->input('query', ''))),
            'category' => trim(static::str($request->input('category', ''))),
            'pricing'  => static::pricingFilter($request->input('pricing')),
            'hosting'  => static::hostingFilter($request->input('hosting')),
            'sort'     => static::sortFilter($request->input('sort')),
            'featured' => Utils::castBoolean($request->input('featured', false)) === true ? '1' : '',
        ], fn ($value) => $value !== '');
    }

    /**
     * Instance state used to decorate listings, read best-effort from the instance API.
     *
     * Without a registration (or when the service cannot be reached) the state is empty and listings show as
     * not installed and not purchased.
     *
     * @param array<int, string> $localPackages
     *
     * @return array{registered: bool, kind: string, checkout: bool, installed: array<string, array<string, mixed>>, licences: array<string, array<string, mixed>>, local_packages: array<int, string>, local_ids: array<int, string>, error: string|null}
     */
    public static function state(RegistryClient $client, RegistryConfig $config, array $localPackages = []): array
    {
        $me      = [];
        $updates = [];
        $error   = null;

        if ($client->hasToken()) {
            try {
                $me      = $client->instance();
                $updates = $client->updates();
            } catch (RegistryException $e) {
                $error = $e->getMessage();
            }
        }

        // The owner of an instance that registered itself confirms on the registry's website: what the service says
        // now replaces what was stored at registration, so buying opens up here without registering again.
        $linked = ($me['instance']['linked'] ?? $config->isLinked()) !== false;
        if (is_array($me['instance'] ?? null) && array_key_exists('linked', $me['instance'])) {
            AutoRegistration::observe($me['instance']);
            $config = $linked !== $config->isLinked() ? RegistryConfig::current() : $config;
        }

        $state             = static::buildState($me, $updates, $localPackages, $client->hasToken(), $config->instanceKind(), ServiceCheckout::available($config));
        $state['linked']   = $linked;
        $state['receipts'] = ServiceReceipts::all($config);
        $state['error']    = $error;
        $state['console']  = app()->bound(InstallerConfig::class) ? static::consoleState(app(InstallerConfig::class)) : null;
        // Fleetbase Cloud: extensions ship in the image, and an install only switches one on.
        $state['preinstalled'] = app()->bound('config') && (bool) config('registry-bridge.extensions.preinstalled', false);
        $state['versions']     = [
            'api'        => InstanceRegistration::detectApiVersion(),
            'console'    => $state['console']['console_version'] ?? InstanceRegistration::detectConsoleVersion(static::consolePath()),
            'extensions' => static::installedExtensions($state['console'], $state['local_packages']),
        ];

        return $state;
    }

    /**
     * The console path from config, when config is available (it is not in framework-free unit tests).
     */
    protected static function consolePath(): ?string
    {
        if (!function_exists('app') || !app()->bound('config')) {
            return null;
        }
        $path = config('fleetbase.console.path');

        return is_string($path) ? $path : null;
    }

    /**
     * What this API knows about the console build: the module versions in its host-modules.json (null when the
     * build has none, so it cannot load prebuilt engines), the engines built into it according to its package.json
     * (`built_in`, empty when the console's files are not on this host, as in Docker) and according to its
     * extensions.json (`engines`, package name => version; null when that file cannot be read).
     *
     * @return array{host_versions: array<string, string>|null, built_in: array<int, string>, can_build: bool, console_version: string|null, engines: array<string, string|null>|null}
     */
    public static function consoleState(InstallerConfig $config): array
    {
        $hostModules = Files::readJson($config->hostModulesFile());
        $package     = Files::readJson(rtrim($config->consolePath, '/') . '/package.json') ?? [];

        return [
            'host_versions' => is_array($hostModules) ? array_filter((array) ($hostModules['versions'] ?? []), 'is_string') : null,
            'built_in'      => array_keys(array_merge((array) ($package['dependencies'] ?? []), (array) ($package['devDependencies'] ?? []))),
            // The console release the build came from (host-modules.json `console`, fleetbase#730), which `compat.console` ranges name.
            'can_build'       => $config->consoleBuild,
            'console_version' => is_array($hostModules) && is_string($hostModules['console'] ?? null) && $hostModules['console'] !== '' ? $hostModules['console'] : null,
            'engines'         => static::consoleEngines(Files::readJson($config->extensionsFile())),
        ];
    }

    /**
     * The engines a console's extensions.json lists (`[{name, version, route}]`), as package name => version (null
     * for an entry without one). Null when there is no such list, an empty array when the console has no engines.
     *
     * @return array<string, string|null>|null
     */
    public static function consoleEngines(mixed $extensions): ?array
    {
        if (!is_array($extensions) || !array_is_list($extensions)) {
            return null;
        }

        $engines = [];
        foreach ($extensions as $extension) {
            $name = is_array($extension) ? static::str($extension['name'] ?? null) : '';
            if ($name !== '') {
                $engines[$name] = static::str($extension['version'] ?? null) ?: null;
            }
        }

        return $engines;
    }

    /**
     * The console extensions on this instance, for `compat.extensions`: package name => installed version (null
     * when it is there but its version is unknown).
     *
     * Which engines the console loads comes from its extensions.json (`engines`, with versions) or, when the
     * console's files are on this host, its package.json (`built_in`, without versions). host-modules.json does
     * not say: its `versions` are the console's shared modules (ember-ui, ember-core, ember-source and the like),
     * not its engines (they are in the result with their versions all the same, so a requirement that names one
     * of them is checked). Packages the installer recorded count as installed without a version.
     *
     * Null when neither source could be read (an API that cannot see the console and was not given its
     * extensions.json): the engines are then unknown, not missing, and nothing is held against the instance.
     *
     * @param array{host_versions: array<string, string>|null, built_in: array<int, string>, engines?: array<string, string|null>|null}|null $console
     * @param array<int, string>                                                                                                             $localPackages
     *
     * @return array<string, string|null>|null
     */
    public static function installedExtensions(?array $console, array $localPackages = []): ?array
    {
        $engines = is_array($console['engines'] ?? null) ? $console['engines'] : null;
        if ($console === null || ($engines === null && $console['built_in'] === [])) {
            return null;
        }

        $installed = [];
        foreach (array_merge($console['built_in'], array_values(array_filter($localPackages, 'is_string'))) as $package) {
            $installed[$package] = null;
        }
        foreach (array_merge((array) $console['host_versions'], (array) $engines) as $package => $version) {
            $installed[(string) $package] = static::str($version) ?: ($installed[(string) $package] ?? null);
        }

        return $installed;
    }

    /**
     * A plain name for another extension's console package: the catalog's name when known, the core modules by
     * their product names, else the package name title-cased without its scope and `-engine`
     * (`@acme/route-tools-engine` → `Route Tools`).
     */
    public static function extensionName(string $package, ?string $known = null): string
    {
        if (is_string($known) && trim($known) !== '') {
            return trim($known);
        }

        $base = preg_replace('/-engine$/', '', (string) preg_replace('#^@[^/]+/#', '', $package)) ?? $package;
        if (isset(static::CORE_EXTENSION_NAMES[$base])) {
            return static::CORE_EXTENSION_NAMES[$base];
        }

        return implode(' ', array_map('ucfirst', array_filter(preg_split('/[-_.\s]+/', $base) ?: []))) ?: $package;
    }

    /**
     * `compat.extensions` as a list: `[{package, name, range}]`, named from `$names` (package => catalog name,
     * from the listing's `requires_extensions`) or humanized.
     *
     * @param array<string, string> $names
     *
     * @return array<int, array{package: string, name: string, range: string}>
     */
    public static function requiredExtensions(mixed $compat, array $names = []): array
    {
        $required = is_array($compat) && is_array($compat['extensions'] ?? null) ? $compat['extensions'] : [];
        $list     = [];
        foreach ($required as $package => $range) {
            if (!is_string($package) || $package === '' || !is_string($range)) {
                continue;
            }
            $list[] = ['package' => $package, 'name' => static::extensionName($package, $names[$package] ?? null), 'range' => $range];
        }

        return $list;
    }

    /**
     * Whether a preinstalled image carries an extension: its Composer package is installed in this API (core's
     * vendor or api/extensions), or, for an extension with no server package, its engine is built into the console
     * or is one of the runtime engines this API serves. An install on such an image only records that the
     * extension is switched on, so one the image lacks must not be offered.
     *
     * @param array{npm: string|null, composer: string|null}                                      $packages
     * @param array{host_versions: array<string, string>|null, built_in: array<int, string>}|null $console  null when unknown
     * @param array<int, string>|null                                                             $shipped  package names to use instead of looking (tests)
     */
    public static function shipped(array $packages, ?array $console, ?array $shipped = null): bool
    {
        $composer = static::str($packages['composer'] ?? null);
        $npm      = static::str($packages['npm'] ?? null);

        if ($shipped !== null) {
            return count(array_intersect(array_filter([$composer, $npm]), $shipped)) > 0;
        }
        if ($composer !== '') {
            return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($composer);
        }

        if ($npm === '') {
            return false;
        }
        if ($console !== null && in_array($npm, (array) ($console['built_in'] ?? []), true)) {
            return true;
        }

        return app()->bound(RuntimeEngineManifest::class) && app(RuntimeEngineManifest::class)->has($npm);
    }

    /**
     * How the installer will most likely install a release, for the console's time estimate: `runtime` when it
     * has a prebuilt dist this console can load (a host-modules.json, the same ember-ui and ember-core minor, the
     * engine not already built in), `build` when it needs a console rebuild, `server` without an engine. The
     * installer decides for real (ExtensionInstaller); this mirrors its checks without the dist in hand.
     *
     * @param array{host_versions: array<string, string>|null, built_in: array<int, string>}|null $console null when unknown
     */
    public static function installMode(?string $engine, mixed $dist, ?array $console): string
    {
        if ($engine === null) {
            return 'server';
        }
        if (!is_array($dist) || static::str($dist['sha256'] ?? null) === '') {
            return 'build';
        }
        if ($console === null) {
            return 'runtime';
        }
        if ($console['host_versions'] === null || in_array($engine, $console['built_in'], true)) {
            return 'build';
        }
        foreach ((array) ($dist['built_against'] ?? []) as $package => $built) {
            $host = $console['host_versions'][$package] ?? null;
            if (is_string($host) && is_string($built) && static::minor($host) !== static::minor($built)) {
                return 'build';
            }
        }

        return 'runtime';
    }

    protected static function minor(string $version): string
    {
        return preg_match('/^\D*(\d+)\.(\d+)/', $version, $match) ? $match[1] . '.' . $match[2] : $version;
    }

    /**
     * Can this instance install the listing, in the terms the console shows a non-technical user:
     *
     *   ready         nothing stands in the way (a licence may still have to be bought: that is the purchase flow)
     *   needs_update  the latest release needs a newer Fleetbase (console or core API), or a newer version of an
     *                 extension it builds on, than this instance has
     *   unavailable   it cannot be installed here: the wrong hosting, no published release, not connected to the
     *                 registry, a release made only for an older Fleetbase, an extension it needs is not installed
     *                 (`missing_extension`) or is newer than it allows (`extension_too_new`)
     *
     * `reason` is a code the console turns into one plain sentence; `requires` and `current` are the technical
     * breakdown it keeps behind "details". `requires.extensions` lists every extension the release needs
     * (`compat.extensions`) with what this instance has (`installed`, `fit`); `missing` and `mismatched` are the
     * ones in the way. A version this instance cannot detect is not held against it.
     *
     * @param array<string, mixed>|mixed $compat   the release's `compat` ranges (`console`, `api`, `extensions`)
     * @param array<string, mixed>       $versions this instance's `console` and `api` versions, and `extensions`
     *                                             (package => version or null, from `installedExtensions()`;
     *                                             absent or null when unknown)
     * @param array<string, string>      $names    catalog names of required extensions, by package
     *
     * @return array{verdict: string, reason: string, requires: array{console: string|null, api: string|null, extensions: array<int, array<string, mixed>>}, current: array{console: string|null, api: string|null}, missing: array<int, array<string, string>>, mismatched: array<int, array<string, mixed>>}
     */
    public static function compatibility(?string $blockedCode, mixed $compat, array $versions = [], array $names = []): array
    {
        $compat    = is_array($compat) ? $compat : [];
        $installed = is_array($versions['extensions'] ?? null) ? $versions['extensions'] : null;
        $required  = array_map(function (array $extension) use ($installed) {
            $known   = $installed !== null && array_key_exists($extension['package'], $installed);
            $version = $known ? (static::str($installed[$extension['package']]) ?: null) : null;
            $fit     = $installed === null ? 'unknown' : (!$known ? 'missing' : ($version === null ? 'unknown' : static::versionFit($version, $extension['range'])));

            return $extension + ['installed' => $version, 'fit' => $fit];
        }, static::requiredExtensions($compat, $names));

        $requires = [
            'console'    => static::str($compat['console'] ?? $compat['fleetbase'] ?? $compat['@fleetbase/console'] ?? null) ?: null,
            'api'        => static::str($compat['api'] ?? $compat['core-api'] ?? $compat['fleetbase/core-api'] ?? null) ?: null,
            'extensions' => $required,
        ];
        $current    = ['console' => static::str($versions['console'] ?? null) ?: null, 'api' => static::str($versions['api'] ?? null) ?: null];
        $missing    = array_values(array_map(fn (array $e) => ['package' => $e['package'], 'name' => $e['name'], 'range' => $e['range']], array_filter($required, fn (array $e) => $e['fit'] === 'missing')));
        $mismatched = array_values(array_filter($required, fn (array $e) => in_array($e['fit'], ['older', 'newer'], true)));
        $verdict    = fn (string $verdict, string $reason) => ['verdict' => $verdict, 'reason' => $reason, 'requires' => $requires, 'current' => $current, 'missing' => $missing, 'mismatched' => $mismatched];

        if (in_array($blockedCode, ['hosting', 'no_release', 'not_registered', 'needs_console_build', 'not_on_cloud', 'not_shipped'], true)) {
            return $verdict('unavailable', $blockedCode);
        }

        // An extension it builds on that is not here (or too new) cannot be fixed by updating Fleetbase.
        if ($missing !== []) {
            return $verdict('unavailable', 'missing_extension');
        }
        foreach ($mismatched as $extension) {
            if ($extension['fit'] === 'newer') {
                return $verdict('unavailable', 'extension_too_new');
            }
        }

        foreach (['api', 'console'] as $part) {
            $fit = static::versionFit($current[$part], $requires[$part]);
            if ($fit === 'older') {
                return $verdict('needs_update', $part === 'api' ? 'core_too_old' : 'console_too_old');
            }
            if ($fit === 'newer') {
                return $verdict('unavailable', $part === 'api' ? 'core_too_new' : 'console_too_new');
            }
        }

        if ($mismatched !== []) {
            return $verdict('needs_update', 'extension_too_old');
        }

        return $verdict('ready', 'ok');
    }

    /**
     * Whether $version satisfies $range (`ok`), is below it (`older`) or past it (`newer`); `ok` when either is
     * unknown or cannot be parsed.
     */
    public static function versionFit(?string $version, ?string $range): string
    {
        if ($version === null || $range === null || trim($range) === '' || trim($range) === '*' || !class_exists(Semver::class)) {
            return 'ok';
        }

        try {
            $version = ltrim($version, 'vV');
            if (Semver::satisfies($version, $range)) {
                return 'ok';
            }
            $parser = new VersionParser();
            $lower  = $parser->parseConstraints($range)->getLowerBound();
            $normal = $parser->normalize($version);

            return $lower->isZero() || version_compare($normal, $lower->getVersion(), $lower->isInclusive() ? '>=' : '>') ? 'newer' : 'older';
        } catch (\Throwable) {
            return 'ok';
        }
    }

    /**
     * Index the instance API responses by extension id.
     *
     * @param array<string, mixed> $me            `GET /v1/instances/me` body
     * @param array<string, mixed> $updates       `GET /v1/instances/me/updates` body
     * @param array<int, string>   $localPackages
     * @param bool                 $checkout      whether paid listings can be bought through the service checkout
     *
     * @return array{registered: bool, kind: string, checkout: bool, installed: array<string, array<string, mixed>>, licences: array<string, array<string, mixed>>, access: array<string, list<string>>, local_packages: array<int, string>, local_ids: array<int, string>, error: string|null}
     */
    public static function buildState(array $me = [], array $updates = [], array $localPackages = [], bool $registered = false, string $kind = RegistryConfig::KIND_SELF_HOSTED, bool $checkout = false): array
    {
        $installed = [];
        foreach ((array) ($updates['data'] ?? []) as $entry) {
            $id = is_array($entry) ? static::str(Arr::get($entry, 'extension.id')) : '';
            if ($id !== '' && is_array($entry)) {
                $installed[$id] = $entry;
            }
        }

        $licences = [];
        $access   = [];
        foreach ((array) ($me['licences'] ?? []) as $licence) {
            $id = is_array($licence) ? static::str(Arr::get($licence, 'extension.id')) : '';
            if ($id === '' || !is_array($licence)) {
                continue;
            }

            // The kinds of the active licences, which decide whether a paid listing may be installed (see hasAccess())
            if (static::isActiveLicence($licence)) {
                $access[$id][] = static::str($licence['kind'] ?? '');
            }

            // Prefer an active paid licence, then a revoked paid one (kept for its state and receipt), then any other
            if (!isset($licences[$id]) || static::licenceRank($licence) > static::licenceRank($licences[$id])) {
                $licences[$id] = $licence;
            }
        }

        return [
            'registered'     => $registered,
            'kind'           => $kind,
            'checkout'       => $checkout,
            'receipts'       => [],
            'installed'      => $installed,
            'licences'       => $licences,
            'access'         => $access,
            'local_packages' => array_values(array_filter($localPackages, fn ($name) => is_string($name) && $name !== '')),
            'local_ids'      => [],
            'error'          => null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $listings
     * @param array<string, mixed>             $state
     *
     * @return array<int, array<string, mixed>>
     */
    public static function transformMany(array $listings, array $state = [], ?string $serviceUrl = null): array
    {
        return array_values(array_map(fn (array $listing) => static::transform($listing, $state, $serviceUrl), array_filter($listings, 'is_array')));
    }

    /**
     * Map one service listing (summary or full) into the console's `registry-extension` shape.
     *
     * The console keeps one record per listing and loads lists after a detail (the extension page's "More in this
     * category" often holds the page's own extension). A key that is in the payload replaces the record's value;
     * one that is absent leaves it alone. So a list entry carries no `DETAIL_FIELDS` key at all, and `versions` is
     * a key of its own rather than part of `meta`, which the console replaces whole.
     *
     * @param array<string, mixed> $listing entry from `GET /v1/catalog/extensions[/{slug}]`
     * @param array<string, mixed> $state   from `buildState()`
     *
     * @return array<string, mixed>
     */
    public static function transform(array $listing, array $state = [], ?string $serviceUrl = null): array
    {
        $id         = static::str(Arr::get($listing, 'id'));
        $slug       = static::str(Arr::get($listing, 'slug'));
        $category   = static::transformCategory(Arr::get($listing, 'category'));
        $packages   = static::packages($listing);
        $names      = array_values(array_filter([$packages['npm'], $packages['composer']]));
        $release    = is_array(Arr::get($listing, 'latest_release')) ? Arr::get($listing, 'latest_release') : [];
        $latest     = static::str(Arr::get($release, 'version')) ?: static::str(Arr::get($listing, 'latest_version'));
        $price      = is_array(Arr::get($listing, 'price')) ? Arr::get($listing, 'price') : [];
        $isPaid     = (bool) Arr::get($listing, 'is_paid', ($price['model'] ?? 'free') !== 'free');
        $hosting    = static::str(Arr::get($listing, 'hosting')) ?: 'both';
        $kind       = static::str($state['kind'] ?? RegistryConfig::KIND_SELF_HOSTED);
        $registered = (bool) ($state['registered'] ?? false);

        $update      = static::arr(static::arr($state['installed'] ?? null)[$id] ?? null) ?: null;
        $licence     = static::arr(static::arr($state['licences'] ?? null)[$id] ?? null) ?: null;
        if ($licence !== null) {
            $licence = static::withReceipt($licence, static::arr(static::arr($state['receipts'] ?? null)[$id] ?? null));
        }
        $local       = (array) ($state['local_packages'] ?? []);
        $isLocal     = in_array($id, (array) ($state['local_ids'] ?? []), true)
            || ($id !== '' && in_array($id, $local, true))
            || count(array_intersect($names, $local)) > 0;
        $isInstalled = $update !== null || $isLocal;
        $isPurchased = $licence !== null && static::isPaidLicence($licence);
        // The subscription behind the licence, if it was subscribed to: status, plan, renewal or end date
        $subscription = $licence !== null ? (static::arr($licence['subscription'] ?? null) ?: null) : null;
        $plans        = static::plans($price);
        // A grant (or, on a public listing, any active licence) lets the organization install a paid listing it never bought
        $isLicensed  = $isPurchased || static::hasAccess((array) (static::arr($state['access'] ?? null)[$id] ?? []), static::str(Arr::get($listing, 'visibility')) === 'private');

        $installedVersion = $update ? static::str(Arr::get($update, 'installed.version')) : '';
        $updateVersion    = $update ? static::str(Arr::get($update, 'latest.version')) : '';
        $console          = is_array($state['console'] ?? null) ? $state['console'] : null;
        $nextDist         = $updateVersion !== '' ? Arr::get($update, 'latest.dist') : Arr::get($release, 'dist');

        $compat        = Arr::get($listing, 'compat', Arr::get($release, 'compat'));
        // Catalog names of the extensions it needs (the detail's `requires_extensions`); the rest are humanized.
        $requiredNames = [];
        foreach ((array) Arr::get($listing, 'requires_extensions', []) as $required) {
            if (is_array($required) && is_string($required['package'] ?? null) && is_string($required['name'] ?? null) && $required['name'] !== '') {
                $requiredNames[$required['package']] = $required['name'];
            }
        }

        $checkout      = (bool) ($state['checkout'] ?? false);
        $blocked       = static::installBlock($registered, $hosting, $kind, $isPaid, $isLicensed, $names, $latest, $checkout, ($state['linked'] ?? true) !== false);
        if (($state['preinstalled'] ?? false) === true) {
            // A preinstalled image never downloads or builds anything, so a console rebuild is not the question:
            // the extension can be switched on if the image carries it, and not at all if it does not. That comes
            // before a licence to buy: nobody should pay for an extension this image cannot run.
            if (($blocked === null || $blocked['code'] === 'licence_required') && !$isInstalled && !static::shipped($packages, $console, is_array($state['shipped_packages'] ?? null) ? $state['shipped_packages'] : null)) {
                $blocked = $kind === RegistryConfig::KIND_CLOUD
                    ? ['code' => 'not_on_cloud', 'reason' => "This extension hasn't been added to Fleetbase Cloud yet."]
                    : ['code' => 'not_shipped', 'reason' => "This extension isn't included in this Fleetbase installation. Ask whoever runs your Fleetbase to add it."];
            }
        } elseif ($blocked === null && (!$isInstalled || $updateVersion !== '') && $console !== null && ($console['can_build'] ?? true) === false
            && static::installMode($packages['npm'], $nextDist, $console) === 'build') {
            // Without ready-built console files the install rebuilds the console; say so up front where that can't happen
            $blocked = ['code' => 'needs_console_build', 'reason' => "This extension needs the console to be rebuilt, which this Fleetbase can't do on its own. Where the console's source is on the API's server, REGISTRY_INSTALLER_CONSOLE_BUILD=true allows it."];
        }
        $blockedReason = $blocked['reason'] ?? null;

        $record = [
            'id'                       => $id,
            'uuid'                     => $id,
            'public_id'                => $id,
            'category_uuid'            => $category['id'] ?? null,
            'name'                     => Arr::get($listing, 'name'),
            'subtitle'                 => Arr::get($listing, 'subtitle'),
            'description'              => Arr::get($listing, 'description'),
            'promotional_text'         => Arr::get($listing, 'promotional_text'),
            'fa_icon'                  => Arr::get($listing, 'fa_icon'),
            'icon_url'                 => Arr::get($listing, 'icon_url'),
            'slug'                     => $slug,
            'version'                  => $latest ?: null,
            'status'                   => Arr::get($listing, 'status', 'published'),
            'tags'                     => array_values((array) Arr::get($listing, 'tags', [])),
            'languages'                => array_values((array) Arr::get($listing, 'languages', [])),
            'primary_language'         => Arr::get($listing, 'languages.0'),
            'website_url'              => Arr::get($listing, 'website_url'),
            'repo_url'                 => Arr::get($listing, 'repo_url'),
            'support_url'              => Arr::get($listing, 'support_url'),
            'privacy_policy_url'       => Arr::get($listing, 'privacy_url'),
            'tos_url'                  => Arr::get($listing, 'tos_url'),
            'copyright'                => Arr::get($listing, 'copyright'),
            'payment_required'         => $isPaid,
            'price'                    => static::int($price['amount'] ?? 0),
            'sale_price'               => isset($price['sale_amount']) ? static::int($price['sale_amount']) : null,
            'on_sale'                  => (bool) ($price['on_sale'] ?? false),
            'currency'                 => static::str($price['currency'] ?? '') ?: 'USD',
            // `one_time` or `subscription` (`free` when free); a subscription's `price` is its first plan, billed every `price_interval`
            'price_model'              => $isPaid ? ($plans !== [] ? 'subscription' : 'one_time') : 'free',
            'price_interval'           => $plans[0]['interval'] ?? null,
            // Each plan (`interval`, `amount`), monthly first, and the free trial before the first charge
            'plans'                    => $plans,
            'trial_days'               => $plans !== [] ? static::int($price['trial_days'] ?? 0) : 0,
            'installs_count'           => static::int(Arr::get($listing, 'installs_count', 0)),
            'category_name'            => $category['name'] ?? null,
            'publisher_name'           => Arr::get($listing, 'publisher.name'),
            'current_bundle_version'   => $latest ?: null,
            'category'                 => $category,
            'screenshots'              => static::screenshots(Arr::get($listing, 'screenshots', [])),
            // Published releases, newest first, for "What's new"
            'versions'                 => array_values((array) Arr::get($listing, 'versions', [])),
            'is_installed'             => $isInstalled,
            'is_purchased'             => $isPurchased,
            'is_licensed'              => $isLicensed,
            // Subscribed and not ended: a trial, a paid period, or a period that ends without renewing
            'is_subscribed'            => $isPurchased && $subscription !== null && !in_array(static::str($subscription['status'] ?? ''), static::SUBSCRIPTION_ENDED, true),
            'is_author'                => false,
            'is_installable'           => $blockedReason === null,
            'installed_version'        => $installedVersion ?: null,
            'latest_version'           => $updateVersion ?: ($latest ?: null),
            'update_available'         => (bool) ($update['update_available'] ?? false),
            // Staff-featured in the catalog
            'is_featured'              => (bool) Arr::get($listing, 'is_featured', Arr::get($listing, 'featured_at') !== null),
            'featured_at'              => Arr::get($listing, 'featured_at'),
            // "What you'll get" and "After you install": short lines from the listing
            'highlights'               => static::lines(Arr::get($listing, 'highlights')),
            'setup_steps'              => static::lines(Arr::get($listing, 'setup_steps')),
            // The extensions this one adds to (`compat.extensions`), named for people
            'adds_to'                  => array_map(fn (array $e) => ['package' => $e['package'], 'name' => $e['name']], static::requiredExtensions($compat, $requiredNames)),
            'source'                   => static::SOURCE,
            'meta'                     => [
                'source'                 => static::SOURCE,
                'registry_host'          => $serviceUrl,
                'packages'               => $names,
                'package_names'          => $packages,
                'publisher'              => Arr::get($listing, 'publisher'),
                'hosting'                => $hosting,
                'compat'                 => $compat,
                'latest_release'         => $release ?: null,
                'licence'                => $licence,
                'licence_state'          => static::licenceState($licence),
                'subscription'           => $subscription,
                'install_blocked_reason' => $blockedReason,
                'install_blocked_code'   => $blocked['code'] ?? null,
                // The plain verdict the console shows first (ready / needs_update / unavailable), the technical ranges behind it.
                'compatibility'          => static::compatibility($blocked['code'] ?? null, $compat, static::arr($state['versions'] ?? null), $requiredNames),
                'purchase_available'     => ($blocked['code'] ?? null) === 'licence_required' && $checkout,
                // Read by consoles from before the top-level `versions`; like it, only the detail sends this.
                'versions'               => array_values((array) Arr::get($listing, 'versions', [])),
                // the time estimate in the install and uninstall dialogs: `runtime` (minutes), `build` (a rebuild)
                'install_mode'           => static::installMode($packages['npm'], $nextDist, $console),
                'uninstall_mode'         => $packages['npm'] !== null && $console !== null && in_array($packages['npm'], $console['built_in'], true) ? 'build' : 'runtime',
            ],
            'published_at'             => Arr::get($listing, 'published_at'),
            'created_at'               => Arr::get($listing, 'created_at'),
            'updated_at'               => Arr::get($listing, 'updated_at'),
        ];

        // What the listing does not carry is left out, not sent empty (not null, not `[]`, not the subtitle for a
        // description): an empty value from a list would replace what the detail gave the console.
        foreach (self::DETAIL_FIELDS as $key => $source) {
            if (!array_key_exists($source, $listing)) {
                unset($record[$key]);
            }
        }
        if (!array_key_exists('versions', $listing)) {
            unset($record['meta']['versions']);
        }

        return $record;
    }

    /**
     * Map a service category into the `Category` resource shape.
     *
     * @return array<string, mixed>|null
     */
    public static function transformCategory(mixed $category): ?array
    {
        if (!is_array($category)) {
            return null;
        }

        $id   = static::str(Arr::get($category, 'id'));
        $name = Arr::get($category, 'name');
        if ($id === '' || !$name) {
            return null;
        }

        return [
            'id'               => $id,
            'uuid'             => $id,
            'public_id'        => $id,
            'company_uuid'     => null,
            'owner_uuid'       => null,
            'owner_type'       => null,
            'parent_uuid'      => null,
            'name'             => $name,
            'slug'             => Arr::get($category, 'slug'),
            'description'      => Arr::get($category, 'description'),
            'icon'             => Arr::get($category, 'icon'),
            'icon_color'       => null,
            'icon_url'         => null,
            'tags'             => array_values((array) Arr::get($category, 'tags', [])),
            'translations'     => [],
            'meta'             => ['source' => static::SOURCE, 'extensions_count' => Arr::get($category, 'extensions_count')],
            'for'              => 'extension_category',
            'core_category'    => 1,
            'order'            => Arr::get($category, 'sort', 0),
        ];
    }

    /**
     * Sidebar counts from the instance state: installed extensions (service records and local installs),
     * those with an update, and active paid licences.
     *
     * @param array<string, mixed> $state    from `buildState()`
     * @param array<int, string>   $localIds extension ids installed according to local records
     *
     * @return array{installed: int, updates: int, purchased: int}
     */
    public static function counts(array $state, array $localIds = []): array
    {
        $installed = static::arr($state['installed'] ?? null);
        $ids       = array_unique(array_merge(array_map('strval', array_keys($installed)), array_values(array_filter($localIds, 'is_string'))));
        $updates   = array_filter($installed, fn ($entry) => is_array($entry) && ($entry['update_available'] ?? false) === true);
        $purchased = array_filter(static::arr($state['licences'] ?? null), fn ($licence) => is_array($licence) && static::isPaidLicence($licence));

        return ['installed' => count($ids), 'updates' => count($updates), 'purchased' => count($purchased)];
    }

    /**
     * A licence with `receipt_url` (and `purchase`) filled in: from the licence itself when the service sends it
     * (`receipt_url`, or a `purchase` object with one), else from the receipt this instance kept when its
     * checkout completed.
     *
     * @param array<string, mixed> $licence
     * @param array<string, mixed> $stored  `ServiceReceipts` record: `receipt_url`, `purchase`, `amount_total`, `currency`, `purchased_at`
     *
     * @return array<string, mixed>
     */
    public static function withReceipt(array $licence, array $stored = []): array
    {
        $purchase = is_array($licence['purchase'] ?? null) ? $licence['purchase'] : [];
        $receipt  = static::str($licence['receipt_url'] ?? '') ?: (static::str($purchase['receipt_url'] ?? '') ?: (static::str($stored['receipt_url'] ?? '') ?: null));

        $licence['receipt_url'] = $receipt;
        if ($purchase === [] && $stored !== []) {
            $licence['purchase'] = array_filter([
                'id'           => $stored['purchase'] ?? (is_string($licence['purchase'] ?? null) ? $licence['purchase'] : null),
                'amount_total' => $stored['amount_total'] ?? null,
                'currency'     => $stored['currency'] ?? null,
                'receipt_url'  => $receipt,
                'created_at'   => $stored['purchased_at'] ?? null,
            ], fn ($value) => $value !== null);
        }

        return $licence;
    }

    /**
     * The service `pricing` filter: `free`, `paid`, or empty for both.
     */
    public static function pricingFilter(mixed $pricing): string
    {
        $pricing = strtolower(trim(static::str($pricing)));

        return in_array($pricing, ['free', 'paid'], true) ? $pricing : '';
    }

    /**
     * The service `hosting` filter: `cloud` or `self_hosted` (listings for that kind, `both` included) or `both`
     * (listings for either kind); empty for every listing.
     */
    public static function hostingFilter(mixed $hosting): string
    {
        $hosting = strtolower(trim(static::str($hosting)));

        return in_array($hosting, [RegistryConfig::KIND_CLOUD, RegistryConfig::KIND_SELF_HOSTED, 'both'], true) ? $hosting : '';
    }

    /**
     * The service `sort`: `popular` (default), `featured` (staff-featured first), `newest`, `updated`, `name` or `price`.
     */
    public static function sortFilter(mixed $sort): string
    {
        $sort = strtolower(trim(static::str($sort)));

        return in_array($sort, ['popular', 'featured', 'newest', 'updated', 'name', 'price'], true) ? $sort : '';
    }

    /**
     * Releases of a listing for the console's Versions tab, newest first, or null when the service does not
     * have the listing.
     *
     * @return array{latest: string|null, channels: array<string, string>, releases: array<int, array<string, mixed>>}|null
     *
     * @throws RegistryException
     */
    public static function releases(string $id, RegistryClient $client, ?string $installedVersion = null): ?array
    {
        $payload = $client->catalogReleases($id);
        if ($payload === null) {
            return null;
        }

        return static::transformReleases($payload, $installedVersion);
    }

    /**
     * Map a releases payload: each release with `is_latest`, `is_installed` and `is_yanked` flags.
     *
     * @param array<string, mixed> $payload `{latest, channels, releases}` from the service
     *
     * @return array{latest: string|null, channels: array<string, string>, releases: array<int, array<string, mixed>>}
     */
    public static function transformReleases(array $payload, ?string $installedVersion = null): array
    {
        $latest   = static::str($payload['latest'] ?? '') ?: null;
        $releases = [];
        foreach ((array) ($payload['releases'] ?? []) as $release) {
            if (!is_array($release) || static::str($release['version'] ?? '') === '') {
                continue;
            }

            $version    = static::str($release['version']);
            $releases[] = [
                'id'           => $release['id'] ?? null,
                'version'      => $version,
                'channel'      => static::str($release['channel'] ?? '') ?: 'stable',
                'status'       => static::str($release['status'] ?? '') ?: 'published',
                'compat'       => is_array($release['compat'] ?? null) ? $release['compat'] : [],
                'size_bytes'   => static::int($release['size_bytes'] ?? 0),
                'notes'        => $release['notes'] ?? null,
                'published_at' => $release['published_at'] ?? null,
                'yanked_at'    => $release['yanked_at'] ?? null,
                'is_latest'    => $version === $latest,
                'is_installed' => $installedVersion !== null && $version === $installedVersion,
                'is_yanked'    => ($release['status'] ?? null) === 'yanked' || ($release['yanked_at'] ?? null) !== null,
            ];
        }

        return [
            'latest'   => $latest,
            'channels' => array_filter((array) ($payload['channels'] ?? []), 'is_string'),
            'releases' => $releases,
        ];
    }

    /**
     * `{npm, composer}` package names a listing declares.
     *
     * @param array<string, mixed> $listing
     *
     * @return array{npm: string|null, composer: string|null}
     */
    public static function packages(array $listing): array
    {
        $npm      = static::str(Arr::get($listing, 'packages.npm'));
        $composer = static::str(Arr::get($listing, 'packages.composer'));

        return ['npm' => $npm ?: null, 'composer' => $composer ?: null];
    }

    /**
     * The listing whose package names, slug or id match.
     *
     * @param array<int, array<string, mixed>> $listings
     *
     * @return array<string, mixed>|null
     */
    public static function findListingByPackage(array $listings, string $package): ?array
    {
        foreach ($listings as $listing) {
            $packages   = static::packages($listing);
            $candidates = [$packages['npm'], $packages['composer'], Arr::get($listing, 'slug'), Arr::get($listing, 'id')];
            if (in_array($package, array_filter($candidates, 'is_string'), true)) {
                return $listing;
            }
        }

        return null;
    }

    /**
     * Why this instance cannot install a listing, or null when it can.
     *
     * @param array<int, string> $packageNames
     */
    public static function installBlockedReason(bool $registered, string $hosting, string $kind, bool $isPaid, bool $isLicensed, array $packageNames, string $version, bool $checkout = false): ?string
    {
        return static::installBlock($registered, $hosting, $kind, $isPaid, $isLicensed, $packageNames, $version, $checkout)['reason'] ?? null;
    }

    /**
     * Why this instance cannot install a listing, as a code the console branches on (`not_registered`,
     * `hosting`, `licence_required`, `no_release`) and the sentence it shows, or null when it can.
     *
     * An instance that registered itself (`$linked` false) installs free extensions; a paid one waits until its owner
     * confirmed it with the registry, and says so.
     *
     * @param array<int, string> $packageNames
     *
     * @return array{code: string, reason: string}|null
     */
    public static function installBlock(bool $registered, string $hosting, string $kind, bool $isPaid, bool $isLicensed, array $packageNames, string $version, bool $checkout = false, bool $linked = true): ?array
    {
        if (!$registered) {
            return ['code' => 'not_registered', 'reason' => 'Register this instance with the registry service to install extensions.'];
        }

        if ($hosting !== 'both' && $hosting !== $kind) {
            return ['code' => 'hosting', 'reason' => $hosting === RegistryConfig::KIND_CLOUD
                ? 'This extension is only available on Fleetbase Cloud.'
                : 'This extension is only available on self-hosted Fleetbase.'];
        }

        if ($isPaid && !$isLicensed && !$linked) {
            return ['code' => 'licence_required', 'reason' => static::OWNER_UNCONFIRMED_REASON];
        }

        if ($isPaid && !$isLicensed) {
            return ['code' => 'licence_required', 'reason' => $checkout
                ? 'Purchase a licence for your organization to install this extension.'
                : 'Your organization does not hold a licence for this extension. Purchasing through the registry service is not available yet.'];
        }

        if ($packageNames === [] || $version === '') {
            return ['code' => 'no_release', 'reason' => 'This extension has no published release to install.'];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $licence
     */
    public static function isPaidLicence(array $licence): bool
    {
        return static::isPaidKind($licence) && static::isActiveLicence($licence);
    }

    /**
     * Whether a licence entitles installs now: active, and not past `expires_at`. A subscription's licence expires
     * when the subscription ends (after a short grace period) and stays `active` in the registry's records.
     *
     * @param array<string, mixed> $licence
     */
    public static function isActiveLicence(array $licence): bool
    {
        if (($licence['status'] ?? null) !== 'active') {
            return false;
        }

        $expires = static::str($licence['expires_at'] ?? '');
        if ($expires === '') {
            return true;
        }

        $time = strtotime($expires);

        return $time === false || $time > time();
    }

    /**
     * A subscription price's plans, `[{interval, amount}]` with the monthly plan first; empty for any other price.
     *
     * @param array<string, mixed> $price the listing's `price`
     *
     * @return array<int, array{interval: string, amount: int}>
     */
    public static function plans(array $price): array
    {
        if (($price['model'] ?? null) !== 'subscription') {
            return [];
        }

        $plans = [];
        foreach ((array) ($price['plans'] ?? []) as $plan) {
            $interval = is_array($plan) ? static::str($plan['interval'] ?? '') : '';
            if (in_array($interval, ['month', 'year'], true) && is_numeric($plan['amount'] ?? null)) {
                $plans[] = ['interval' => $interval, 'amount' => (int) $plan['amount']];
            }
        }

        // A registry that sends only the first plan
        if ($plans === [] && is_numeric($price['amount'] ?? null)) {
            $plans[] = ['interval' => static::str($price['interval'] ?? '') === 'year' ? 'year' : 'month', 'amount' => (int) $price['amount']];
        }

        return $plans;
    }

    /**
     * Whether active licences of these kinds let the organization install a paid listing, as the Registry Service
     * decides it: a paid licence or an access grant always, and on a public listing any active licence (a free one
     * taken while the listing was free keeps working). The service has the last word: a grant limited to other
     * instances still lets the service refuse the install.
     *
     * @param array<mixed> $kinds the `kind` of each active licence
     */
    public static function hasAccess(array $kinds, bool $private = false): bool
    {
        $kinds = array_values(array_filter($kinds, fn ($kind) => is_string($kind) && $kind !== ''));
        if ($kinds === []) {
            return false;
        }

        return !$private || array_intersect($kinds, ['paid', 'grant']) !== [];
    }

    /**
     * Whether the licence was bought, whatever its status now. Not an entitlement: see `isPaidLicence()`.
     *
     * @param array<string, mixed> $licence
     */
    public static function isPaidKind(array $licence): bool
    {
        return ($licence['kind'] ?? null) === 'paid';
    }

    /**
     * What the console shows for a licence: `active`, `refunded` (revoked by a refund), `revoked` (dispute,
     * staff or a reason this bridge does not know), `expired` (an ended subscription's), or the service's status as
     * is; null without a licence.
     *
     * @param array<string, mixed>|null $licence
     */
    public static function licenceState(?array $licence): ?string
    {
        $status = static::str($licence['status'] ?? '');
        if ($status === '') {
            return null;
        }

        if ($status === 'revoked') {
            return static::str($licence['revoked_reason'] ?? '') === 'refunded' ? 'refunded' : 'revoked';
        }

        // An ended subscription's licence: still `active` in the registry, past its end
        if ($status === 'active' && !static::isActiveLicence($licence)) {
            return 'expired';
        }

        return $status;
    }

    /**
     * Which licence `buildState()` keeps when an organization holds several for one extension.
     *
     * @param array<string, mixed> $licence
     */
    protected static function licenceRank(array $licence): int
    {
        return static::isPaidLicence($licence) ? 2 : (static::isPaidKind($licence) ? 1 : 0);
    }

    /**
     * Catalog listings or none when the service is unreachable, for joins that can degrade to references. With the
     * private listings this instance (on the cloud: this company) may see, which Discover never lists.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function safeCatalog(RegistryClient $client): array
    {
        try {
            return $client->allCatalogExtensions(RegistryClient::WITH_PRIVATE);
        } catch (RegistryException $e) {
            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $listings
     *
     * @return array<string, array<string, mixed>>
     */
    protected static function listingsById(array $listings): array
    {
        $indexed = [];
        foreach ($listings as $listing) {
            $id = static::str(Arr::get($listing, 'id'));
            if ($id !== '') {
                $indexed[$id] = $listing;
            }
        }

        return $indexed;
    }

    /**
     * A minimal listing from an `{id, slug, name}` reference, for extensions no longer in the catalog.
     *
     * @param array<string, mixed>      $reference
     * @param array<string, mixed>|null $release
     *
     * @return array<string, mixed>
     */
    protected static function listingFromReference(array $reference, ?array $release): array
    {
        return [
            'id'             => Arr::get($reference, 'id'),
            'slug'           => Arr::get($reference, 'slug'),
            'name'           => Arr::get($reference, 'name'),
            'status'         => 'unlisted',
            'latest_release' => $release,
        ];
    }

    /**
     * @param array<string, mixed> $local
     *
     * @return array<string, mixed>
     */
    protected static function listingFromLocalInstall(array $local): array
    {
        return [
            'id'             => Arr::get($local, 'extension_id'),
            'slug'           => Arr::get($local, 'slug'),
            'name'           => Arr::get($local, 'name'),
            'status'         => 'unlisted',
            'packages'       => ['npm' => Arr::get($local, 'npm_package'), 'composer' => Arr::get($local, 'composer_package')],
            'latest_release' => ['id' => Arr::get($local, 'release_id'), 'version' => Arr::get($local, 'version')],
        ];
    }

    /**
     * Service screenshots (`{id, url, name, mime}`) as file-like records.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function screenshots(mixed $screenshots): array
    {
        if (!is_array($screenshots)) {
            return [];
        }

        $files = [];
        foreach ($screenshots as $screenshot) {
            if (!is_array($screenshot) || !isset($screenshot['url'])) {
                continue;
            }

            $files[] = [
                'id'                => $screenshot['id'] ?? null,
                'uuid'              => $screenshot['id'] ?? null,
                'public_id'         => $screenshot['id'] ?? null,
                'url'               => $screenshot['url'],
                'original_filename' => $screenshot['name'] ?? null,
                'content_type'      => $screenshot['mime'] ?? null,
            ];
        }

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * A list of short non-empty strings.
     *
     * @return array<int, string>
     */
    protected static function lines(mixed $value): array
    {
        return array_values(array_filter(array_map(fn ($line) => is_string($line) ? trim($line) : '', is_array($value) ? $value : []), fn (string $line) => $line !== ''));
    }

    protected static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    protected static function str(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }

    protected static function int(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }
}

<?php

namespace Fleetbase\RegistryBridge\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Models\Setting;
use Fleetbase\RegistryBridge\Exceptions\RegistryException;
use Fleetbase\RegistryBridge\Exceptions\RegistryServiceException;
use Fleetbase\RegistryBridge\Http\Requests\AutoUpdatePolicyRequest;
use Fleetbase\RegistryBridge\Models\RegistryServiceInstall;
use Fleetbase\RegistryBridge\Support\AutoRegistration;
use Fleetbase\RegistryBridge\Support\AutoUpdate\UpdatePolicy;
use Fleetbase\RegistryBridge\Support\InstanceRegistration;
use Fleetbase\RegistryBridge\Support\RegistryClient;
use Fleetbase\RegistryBridge\Support\RegistryConfig;
use Fleetbase\RegistryBridge\Support\ServiceCatalog;
use Fleetbase\RegistryBridge\Support\ServiceCheckout;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Registry Service catalog and this instance's place in it, for the console's Extensions module.
 */
class RegistryExtensionController extends Controller
{
    /**
     * One page of Explore: `query`, `category`, `pricing`, `hosting`, `hide_installed`, `sort`, `page`, `limit`.
     *
     * @return \Illuminate\Http\JsonResponse `{registryExtensions, meta}`
     */
    public function query(Request $request)
    {
        $config = RegistryConfig::current();

        try {
            $page = ServiceCatalog::query($request, RegistryClient::fromConfig($config), $config, RegistryServiceInstall::packageNames(session('company')));
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }

        return response()->json(['registryExtensions' => $page->items(), 'meta' => static::paginationMeta($page)]);
    }

    /**
     * One listing by `ext_` id or slug, decorated with this instance's install and licence state.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function find(string $id)
    {
        $config = RegistryConfig::current();

        try {
            $extension = ServiceCatalog::find($id, RegistryClient::fromConfig($config), $config, RegistryServiceInstall::packageNames(session('company')));
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }

        if ($extension === null) {
            return response()->error('Extension not found.', 404);
        }

        return response()->json(['registryExtension' => $extension]);
    }

    /**
     * Published and yanked releases of a listing for the Versions tab.
     *
     * @return \Illuminate\Http\JsonResponse `{latest, channels, releases}`
     */
    public function releases(Request $request, string $id)
    {
        $installed = $request->input('installed_version');

        try {
            $releases = ServiceCatalog::releases($id, RegistryClient::fromConfig(RegistryConfig::current()), is_string($installed) && $installed !== '' ? $installed : null);
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }

        if ($releases === null) {
            return response()->error('Extension not found.', 404);
        }

        return response()->json($releases);
    }

    /**
     * What every console user needs to know about the registry: the service URL, whether this instance is
     * registered, its kind, the registry organization that owns its licences, the publisher portal and whether
     * paid extensions can be bought here. No secrets.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function context()
    {
        $config = RegistryConfig::current();

        $maintenance = $config->maintenance();

        // An admin opening Extensions is one of the moments a self-hosted instance registers itself, after this
        // response and only when there is something to do; it never fails or delays the page.
        try {
            if (AutoRegistration::due(AutoRegistration::TRIGGER_ADMIN, $config) && request()->user()?->isAdmin()) {
                AutoRegistration::later(AutoRegistration::TRIGGER_ADMIN);
            }
        } catch (\Throwable $e) {
            // The context is still served
        }

        return response()->json([
            'service_url'        => $config->serviceUrl(),
            'registered'         => $config->isRegistered(),
            // False while an instance that registered itself waits for its owner to confirm it with the registry:
            // free extensions install, buying waits. `owner_status` is `confirmed`, `pending` (a link is out) or `none`.
            'linked'             => $config->isRegistered() ? $config->isLinked() : null,
            'owner_status'       => $config->ownerStatus(),
            'auto_register'      => $config->autoRegister() && ($config->autoRegistration()['paused'] ?? false) !== true,
            'instance_kind'      => $config->instanceKind(),
            // On the cloud instance licences belong to each company's own registry organization
            'organization'       => $config->actsForCompanies() ? null : $config->organization(),
            'publisher_url'      => $config->publisherUrl(),
            'checkout_available' => ServiceCheckout::available($config) && !$maintenance['enabled'],
            'maintenance'        => ['enabled' => $maintenance['enabled'], 'message' => $maintenance['enabled'] ? $maintenance['message'] : null],
        ]);
    }

    /**
     * Sidebar counts: installed extensions, updates available and purchased (active paid) licences.
     *
     * @return \Illuminate\Http\JsonResponse `{installed, updates, purchased}`
     */
    public function counts()
    {
        $config   = RegistryConfig::current();
        $localIds = RegistryServiceInstall::where('company_uuid', session('company'))->pluck('extension_id')->filter()->values()->all();
        $state    = ServiceCatalog::state(RegistryClient::fromConfig($config), $config);

        return response()->json(ServiceCatalog::counts($state, $localIds));
    }

    /**
     * Extensions installed on this instance: what the service reports in `updates` plus local install records,
     * with installed and latest versions.
     *
     * @return \Illuminate\Http\JsonResponse `{registryExtensions}`
     */
    public function installed()
    {
        $config  = RegistryConfig::current();
        $records = RegistryServiceInstall::where('company_uuid', session('company'))->get();

        try {
            $extensions = ServiceCatalog::installed(RegistryClient::fromConfig($config), $config, $records->map(fn ($install) => $install->toLocalInstall())->all(), RegistryServiceInstall::packageNames(session('company')));
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }

        $policies = $records->mapWithKeys(fn (RegistryServiceInstall $install) => [$install->extension_id => ['policy' => $install->auto_update, 'last' => $install->meta['auto_update'] ?? null]])->all();

        return response()->json(['registryExtensions' => UpdatePolicy::decorate($extensions, $policies)]);
    }

    /**
     * Set the automatic update policy of an extension installed for the current company: `none`, `patch` or
     * `minor` (see UpdatePolicy). `registry:auto-update` applies it on its schedule.
     *
     * @return \Illuminate\Http\JsonResponse `{extension, auto_update}`
     */
    public function autoUpdate(AutoUpdatePolicyRequest $request, string $id)
    {
        $install = RegistryServiceInstall::where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('extension_id', $id)->orWhere('slug', $id))
            ->first();
        if ($install === null) {
            return response()->error('This extension is not installed from the registry service here.', 404);
        }

        $install->auto_update = UpdatePolicy::normalize($request->input('policy'));
        $install->save();

        return response()->json(['extension' => $install->extension_id, 'auto_update' => $install->auto_update]);
    }

    /**
     * Extensions the instance's organization bought: active paid licences, and refunded or revoked ones with
     * their state and receipt. Only active ones entitle installs.
     *
     * @return \Illuminate\Http\JsonResponse `{registryExtensions}`
     */
    public function purchased()
    {
        $config = RegistryConfig::current();

        try {
            $extensions = ServiceCatalog::purchased(RegistryClient::fromConfig($config), $config, RegistryServiceInstall::packageNames(session('company')));
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }

        return response()->json(['registryExtensions' => $extensions]);
    }

    /**
     * The registry configuration for the admin page.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getConfig(AdminRequest $request)
    {
        return response()->json($this->configPayload(RegistryConfig::current()));
    }

    /**
     * Save the Registry Service URL. Pointing the instance at a different service forgets its registration,
     * since the instance token belongs to the service that issued it.
     *
     * @return \Illuminate\Http\JsonResponse the saved configuration (see `getConfig()`)
     */
    public function saveConfig(AdminRequest $request)
    {
        $current = RegistryConfig::current();

        if ($request->exists('service_url')) {
            $serviceUrl = trim((string) $request->input('service_url'));
            $serviceUrl = $serviceUrl !== '' ? RegistryConfig::normalizeUrl($serviceUrl) : null;

            if ($serviceUrl !== $current->serviceUrl() && $current->isRegistered()) {
                InstanceRegistration::forget();
            }

            Setting::configure(InstanceRegistration::SETTING_SERVICE_URL, $serviceUrl);
            config(['registry-bridge.registry.service_url' => $serviceUrl]);
        }

        // Drop any catalog cached for the previous service
        RegistryClient::flush();

        return response()->json($this->configPayload(RegistryConfig::current()));
    }

    /**
     * Call the Registry Service once, uncached: the saved URL, or `service_url` from the request so an unsaved
     * value can be tried. The saved instance token is checked too when the URL tested is the saved one.
     *
     * @return \Illuminate\Http\JsonResponse `{ok, latency_ms, status, extension_count, host, error, api_version, instance}`
     */
    public function testConfig(AdminRequest $request)
    {
        $config     = RegistryConfig::current();
        $serviceUrl = trim((string) $request->input('service_url', ''));
        $serviceUrl = $serviceUrl !== '' ? RegistryConfig::normalizeUrl($serviceUrl) : (string) ($config->serviceUrl() ?? RegistryConfig::DEFAULT_SERVICE_URL);
        $token      = $serviceUrl === $config->serviceUrl() ? $config->instanceToken() : null;

        return response()->json((new RegistryClient($serviceUrl, $token, $config))->testConnection());
    }

    /**
     * Register this instance with the Registry Service: exchanges a one-time registration code (minted by an
     * organization owner or admin on the service) for an instance token, stored encrypted and never returned.
     *
     * An instance that is already registered sends its current token, and the service matches it by that token or
     * by its host, so registering again rotates the same instance (same id, installs and licence seats) and
     * `instance.rotated` is true in the response.
     *
     * @return \Illuminate\Http\JsonResponse the configuration (see `getConfig()`)
     */
    public function registerInstance(AdminRequest $request)
    {
        try {
            InstanceRegistration::register(
                (string) $request->input('code', ''),
                (string) $request->input('service_url', ''),
                (string) $request->input('name', ''),
                (string) $request->input('host', ''),
                (string) $request->input('console_version', '')
            );
        } catch (RegistryServiceException $e) {
            return response()->error($e->getMessage(), $e->status() >= 400 && $e->status() < 500 ? 422 : 502);
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }

        return response()->json($this->configPayload(RegistryConfig::current()));
    }

    /**
     * Forget this instance's registration (instance token and details) on this side.
     *
     * @return \Illuminate\Http\JsonResponse the configuration (see `getConfig()`)
     */
    public function unregisterInstance(AdminRequest $request)
    {
        InstanceRegistration::forget();
        // Otherwise the instance would register itself again within minutes
        if (RegistryConfig::current()->autoRegister()) {
            AutoRegistration::pause();
        }

        return response()->json($this->configPayload(RegistryConfig::current()));
    }

    /**
     * For the onboarding form, before anyone is signed in: whether this instance registers itself with the registry
     * and whether creating the first admin sends their name and email there. Two booleans and the registry's URL.
     *
     * @return \Illuminate\Http\JsonResponse `{registers, sends_owner, service_url}`
     */
    public function registrationNotice()
    {
        try {
            return response()->json(AutoRegistration::notice());
        } catch (\Throwable $e) {
            return response()->json(['registers' => false, 'sends_owner' => false, 'service_url' => null]);
        }
    }

    /**
     * Register this instance now, without a code: what the instance does by itself, started by an admin (after a
     * failed attempt, or after unregistering).
     *
     * @return \Illuminate\Http\JsonResponse the configuration (see `getConfig()`)
     */
    public function autoRegisterInstance(AdminRequest $request)
    {
        $result = AutoRegistration::attempt(AutoRegistration::TRIGGER_MANUAL);

        return match ($result['status']) {
            AutoRegistration::STATUS_DISABLED, AutoRegistration::STATUS_REFUSED                                  => response()->error($result['message'], 422),
            AutoRegistration::STATUS_UNAVAILABLE, AutoRegistration::STATUS_FAILED, AutoRegistration::STATUS_BUSY => response()->error($result['message'], 503),
            default                                                                                              => response()->json($this->configPayload(RegistryConfig::current())),
        };
    }

    /**
     * Have the registry email the link that confirms who owns this instance: to the first admin, or to the `email`
     * (and `name`) an admin typed. Also sends it again.
     *
     * @return \Illuminate\Http\JsonResponse the configuration (see `getConfig()`)
     */
    public function askInstanceOwner(AdminRequest $request)
    {
        $email = trim((string) $request->input('email', ''));
        if ($email !== '' && !AutoRegistration::usableEmail($email)) {
            return response()->error('Enter an email address the confirmation link can be sent to.', 422);
        }

        try {
            $result = AutoRegistration::askOwner(null, $email !== '' ? $email : null, trim((string) $request->input('name', '')) ?: null);
        } catch (\Throwable $e) {
            return response()->error('The confirmation link could not be asked for: ' . $e->getMessage(), 503);
        }

        return match ($result['status']) {
            'asked', 'linked' => response()->json($this->configPayload(RegistryConfig::current())),
            'unavailable'     => response()->error($result['message'], 503),
            'limited'         => response()->error($result['message'], 429),
            'not_registered'  => response()->error($result['message'], 409),
            default           => response()->error($result['message'], 422),
        };
    }

    /**
     * Pagination meta in the shape the console's `Pagination` component reads.
     *
     * @param LengthAwarePaginator<array<string, mixed>> $page
     *
     * @return array<string, int|null>
     */
    public static function paginationMeta(LengthAwarePaginator $page): array
    {
        return [
            'total'        => $page->total(),
            'per_page'     => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page'    => $page->lastPage(),
            'from'         => $page->firstItem(),
            'to'           => $page->lastItem(),
        ];
    }

    /**
     * Configuration as returned to the admin page.
     *
     * @return array<string, mixed>
     */
    protected function configPayload(RegistryConfig $config): array
    {
        $instance = $config->instance();

        return [
            'service_url'   => $config->serviceUrl(),
            'publisher_url' => $config->publisherUrl(),
            'instance_kind' => $config->instanceKind(),
            'instance'      => [
                'registered'    => $config->isRegistered(),
                'id'            => $instance['id'] ?? null,
                'name'          => $instance['name'] ?? null,
                'organization'  => $instance['organization'] ?? null,
                'token_hint'    => $config->isRegistered() ? InstanceRegistration::maskToken($config->instanceToken()) : null,
                'registered_at' => $instance['registered_at'] ?? null,
                'rotated'       => ($instance['rotated'] ?? false) === true,
                'linked'        => $config->isRegistered() ? $config->isLinked() : null,
                'owner_status'  => $config->ownerStatus(),
            ],
            // Registering without a code: whether it is on, what stopped the last attempt, and who the confirmation
            // link goes to (the first admin; shown to admins only, on this page)
            'auto_register' => [
                ...AutoRegistration::describe($config),
                'first_admin' => $config->autoRegister() && ($admin = AutoRegistration::firstAdmin()) !== null ? ['name' => $admin['name'], 'email' => $admin['email']] : null,
            ],
        ];
    }
}

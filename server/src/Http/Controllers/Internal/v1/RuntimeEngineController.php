<?php

namespace Fleetbase\RegistryBridge\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\RegistryBridge\Support\Installer\InstallerConfig;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineManifest;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class RuntimeEngineController extends Controller
{
    /** Content types for the files a prebuilt engine release holds; anything else is not served. */
    public const CONTENT_TYPES = [
        'js'    => 'application/javascript; charset=utf-8',
        'mjs'   => 'application/javascript; charset=utf-8',
        'css'   => 'text/css; charset=utf-8',
        'json'  => 'application/json; charset=utf-8',
        'map'   => 'application/json; charset=utf-8',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'webp'  => 'image/webp',
        'ico'   => 'image/x-icon',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'otf'   => 'font/otf',
        'eot'   => 'application/vnd.ms-fontobject',
        'txt'   => 'text/plain; charset=utf-8',
    ];

    /**
     * The runtime engines installed on this instance (prebuilt engine
     * releases). Public: the console reads it at boot, before sign-in, to
     * build its route map (ember-core utils/runtime-engines.js). When this API
     * serves the engines (no runtime_engines.base_url), each baseUrl points at
     * `files` below, on this API's public URL (see filesUrl()). Each engine's `config` carries this instance's settings for it
     * (REGISTRY_RUNTIME_ENGINES_CONFIG), merged over what the engine was built with.
     */
    public function index(RuntimeEngineManifest $manifest, InstallerConfig $config): JsonResponse
    {
        $filesUrl = $config->serveRuntimeEngines ? static::filesUrl($config) : null;

        // An image that ships its extensions has every engine for everyone; an organization's install record
        // decides whether the console sets one up.
        $perOrganization = (bool) config('registry-bridge.extensions.preinstalled', false);

        return new JsonResponse($manifest->toResponse($filesUrl, $perOrganization, static::settings()), 200, ['Cache-Control' => 'no-cache']);
    }

    /**
     * This instance's settings for its runtime engines. A value that cannot be read is logged once per process
     * and the engines are served as they were built.
     */
    protected static function settings(): RuntimeEngineSettings
    {
        static $warned = false;

        $settings = RuntimeEngineSettings::from(config('registry-bridge.installer.runtime_engines.config'));
        if ($settings->error !== null && !$warned) {
            $warned = true;
            Log::warning('registry-bridge: REGISTRY_RUNTIME_ENGINES_CONFIG was not fully applied: ' . $settings->error . '.');
        }

        return $settings;
    }

    /**
     * The public URL of `files` below: REGISTRY_RUNTIME_ENGINES_FILES_URL when set (an API behind a path prefix,
     * where APP_URL is not the API's public URL), else APP_URL plus the route. APP_URL before the request: behind
     * the Docker httpd proxy the request's Host header has no port (`localhost` for `localhost:8000`), so `url()`
     * alone would point the console at the wrong origin.
     */
    public static function filesUrl(?InstallerConfig $config = null): string
    {
        $prefix = (string) config('registry-bridge.api.routing.prefix', '~registry');
        $config ??= app(InstallerConfig::class);

        return $config->servedFilesUrl((string) config('app.url'), $prefix) ?? url(InstallerConfig::filesRoute($prefix));
    }

    /**
     * GET ~registry/v1/engines/files/<name>/<version>/<file>: a file of an installed runtime engine, for consoles
     * that cannot see the runtime engines folder (Docker, a separate console host). Public like the manifest, and
     * only for the installed version of an installed engine; a version in the URL makes the files immutable.
     */
    public function file(RuntimeEngineManifest $manifest, InstallerConfig $config, string $path): BinaryFileResponse|Response
    {
        $file = $config->serveRuntimeEngines ? $manifest->servedFile($config->runtimeEnginesPath, $path) : null;
        $type = $file === null ? null : (self::CONTENT_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null);
        if ($file === null || $type === null) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Access-Control-Allow-Origin' => '*']);
        }

        return new BinaryFileResponse($file, 200, [
            'Content-Type'                => $type,
            'Cache-Control'               => 'public, max-age=31536000, immutable',
            'Access-Control-Allow-Origin' => '*',
            'X-Content-Type-Options'      => 'nosniff',
        ], true, null, true, true);
    }
}

<?php

namespace Fleetbase\RegistryBridge\Support\Installer;

use Fleetbase\RegistryBridge\Support\Installer\Contracts\ReleaseSource;
use Fleetbase\RegistryBridge\Support\PackageAuth;

/**
 * Puts the ready-built console files of extensions into this API's runtime engines folder, without installing
 * anything: for an image that ships its extensions (`registry-bridge.extensions.preinstalled`), where the server
 * packages are installed when the image is built and an install only records that an extension is switched on.
 *
 * With the files in place the API lists the engines at GET ~registry/v1/engines/runtime and serves them, so the
 * console loads them at boot. The console then needs no entry for them in its package.json and no rebuild.
 *
 * Each engine is fetched at the version of its installed server package, checked against the release's sha256
 * (when the catalog gave one) and against the file list in its manifest, and replaces any other version of it.
 * Nothing here touches the database, so it can run while an image is built.
 */
class RuntimeEngineFetcher
{
    /** The files were downloaded and are now served. */
    public const FETCHED = 'fetched';
    /** This version was already in place. */
    public const CURRENT = 'current';
    /** The extension has no console half. */
    public const NO_ENGINE = 'no_engine';
    /** The release has no ready-built console files. */
    public const NO_DIST = 'no_dist';
    /** The registry does not list the package or that version of it. */
    public const NOT_LISTED = 'not_listed';
    public const FAILED     = 'failed';

    public function __construct(
        private readonly InstallerConfig $config,
        private readonly ReleaseSource $source,
        private readonly ArtifactDownloader $downloader,
        private readonly RuntimeEngineManifest $manifest,
        private readonly PackageAuth $auth,
    ) {
    }

    /**
     * The Composer packages the extensions manifest requires, with the version its lock file installed (null when
     * the lock does not have the package). Empty on a core without an extensions manifest.
     *
     * @return array<string, string|null>
     */
    public function extensionPackages(): array
    {
        $manifest = ExtensionsManifest::find($this->config->extensionsDirectory());
        if ($manifest === null) {
            return [];
        }

        $locked = [];
        foreach ((array) ((Files::readJson($manifest->lockFile()) ?? [])['packages'] ?? []) as $package) {
            if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                $locked[strtolower($package['name'])] = static::plainVersion($package['version']);
            }
        }

        $packages = [];
        foreach (array_keys((array) ($manifest->read()['require'] ?? [])) as $name) {
            $name = (string) $name;
            if ($name === ExtensionsManifest::CORE_PLATFORM || !str_contains($name, '/')) {
                continue;
            }
            $packages[$name] = $locked[strtolower($name)] ?? null;
        }

        return $packages;
    }

    /**
     * Fetch the console half of the extension a Composer package belongs to, at that package's version.
     *
     * @return array{package: string, engine: string|null, version: string|null, status: string, message: string}
     */
    public function forPackage(string $package, ?string $version): array
    {
        $result = fn (string $status, string $message, ?string $engine = null) => ['package' => $package, 'engine' => $engine, 'version' => $version, 'status' => $status, 'message' => $message];
        if ($version === null || $version === '') {
            return $result(self::FAILED, 'No installed version was found for it. Is it in the extensions lock file?');
        }

        try {
            $extension = $this->source->find($package);
            if ($extension === null) {
                return $result(self::NOT_LISTED, 'The registry does not list this package.');
            }
            $release = $this->source->resolve($extension, $version);
        } catch (ReleaseNotFoundException $e) {
            return $result(self::NOT_LISTED, $e->getMessage());
        } catch (\Throwable $e) {
            return $result(self::FAILED, $e->getMessage());
        }

        if ($release->enginePackage === null) {
            return $result(self::NO_ENGINE, 'The extension has no console half.');
        }

        $dist = null;
        foreach ($release->artifacts as $artifact) {
            if ($artifact->role === Artifact::DIST) {
                $dist = $artifact;
                break;
            }
        }
        if ($dist === null) {
            return $result(self::NO_DIST, sprintf('%s %s has no ready-built console files on the registry.', $release->enginePackage, $version), $release->enginePackage);
        }

        // The catalog names the instance route for the files, which is for an install by one organization. This
        // fetch is for the image, so it takes the package route (open for free public extensions, the token for
        // the rest) and keeps the catalog's checksum.
        $url = $this->auth->npmDistUrl($release->enginePackage, $version);
        if ($url !== null) {
            $dist = new Artifact(Artifact::DIST, $url, $dist->checksum, $dist->filename);
        }

        return ['package' => $package, ...$this->engine($release->enginePackage, $version, $dist)];
    }

    /**
     * Fetch one engine at one version. Without `$dist` the files come from the registry's package route for that
     * engine and version, with no archive checksum to compare (the manifest's file list is still checked).
     *
     * @return array{engine: string, version: string, status: string, message: string}
     */
    public function engine(string $engine, string $version, ?Artifact $dist = null): array
    {
        $result = fn (string $status, string $message) => ['engine' => $engine, 'version' => $version, 'status' => $status, 'message' => $message];

        try {
            PackageName::assertNpm($engine);
            $target  = $this->config->engineDirectory($engine);
            $current = $this->manifest->get($engine);
            if ($current !== null && (string) ($current['version'] ?? '') === $version && is_file($target . '/manifest.json')) {
                return $result(self::CURRENT, 'Already in place.');
            }

            if ($dist === null) {
                $url = $this->auth->npmDistUrl($engine, $version);
                if ($url === null) {
                    return $result(self::FAILED, 'No registry service is configured to fetch from.');
                }
                $dist = new Artifact(Artifact::DIST, $url, null, basename($engine) . '-' . $version . '-dist.tar.gz');
            }
        } catch (\Throwable $e) {
            return $result(self::FAILED, $e->getMessage());
        }

        $work = $this->config->jobDirectory('fetch-' . bin2hex(random_bytes(6)));
        try {
            $archive  = $this->downloader->download($dist, $work . '/download');
            $release  = EngineRelease::extract($archive, $work . '/engine', $engine);
            $unpacked = (string) $release->version();
            if ($unpacked !== $version) {
                throw new \RuntimeException(sprintf('The files are for version %s, not %s.', $unpacked === '' ? 'unknown' : $unpacked, $version));
            }

            Files::delete($target);
            Files::move($release->path, $target);
            $this->manifest->put($release->manifest);
        } catch (\Throwable $e) {
            return $result(self::FAILED, $e->getMessage());
        } finally {
            Files::delete($work);
        }

        return $result(self::FETCHED, sprintf('Unpacked into %s.', $target));
    }

    /**
     * A lock file version as the registry names it: `v0.2.1` is `0.2.1`.
     */
    public static function plainVersion(string $version): string
    {
        return preg_match('/^v\d/', $version) ? substr($version, 1) : $version;
    }
}

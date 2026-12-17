<?php

namespace Fleetbase\RegistryBridge\Support\Installer;

use Fleetbase\RegistryBridge\Support\Installer\Contracts\EngineCompatChecker;
use Fleetbase\RegistryBridge\Support\Installer\Contracts\InstallRecorder;
use Fleetbase\RegistryBridge\Support\Installer\Contracts\InstallReporter;
use Fleetbase\RegistryBridge\Support\Installer\Contracts\PackageCredentials;
use Fleetbase\RegistryBridge\Support\Installer\Contracts\ProcessRunner;
use Fleetbase\RegistryBridge\Support\Installer\Contracts\ProgressPublisher;
use Fleetbase\RegistryBridge\Support\Installer\Contracts\ReleaseSource;

/**
 * Runs one installer job as a sequence of stages, publishing progress on the
 * install channel and rolling back every change when a stage fails.
 *
 * Install and update:
 *
 *   resolve   release.resolve   the release from the ReleaseSource, then the InstallReporter
 *                               (the Registry Service checks the licence and claims a seat here)
 *   download  release.download  artifacts, checksums, and the prebuilt dist unpacked and verified
 *   snapshot  snapshot.create   the extensions manifest's composer.json/lock, console package.json/pnpm-lock.yaml,
 *                               the runtime manifest and the engine's engines-dist folder
 *   composer  server.install    the release's repository (if any) and package written to the extensions
 *                               manifest, then `composer update <package> fleetbase/core-platform` there
 *   engine    engine.install    prebuilt: compat check against host-modules.json, unpack,
 *                               add to the runtime manifest; otherwise pnpm add
 *   build     console.build     pnpm build (only without a prebuilt dist)
 *   caches    cache.clear       php artisan config/route/view/event:clear, queue:restart (configurable;
 *                               never cache:clear, which flushes a shared Redis database)
 *   migrate   database.migrate  php artisan migrate --force, so the extension's tables exist before anyone uses
 *                               it (only with a server package, and unless `installer.migrate` is off)
 *   record    install.record    the company's install record
 *
 * Uninstall runs resolve, snapshot, the package's removal from the manifest
 * (server.uninstall), the engine removal (engine.uninstall, plus console.build
 * for built engines), caches and record. Packages stay when another company
 * still has the extension installed.
 *
 * Composer packages go into the extensions manifest (api/extensions, see
 * ExtensionsManifest), a Composer project of its own, so an install never
 * edits core's composer.json or composer.lock. A core from before the manifest
 * has none; there the installer runs composer require/remove in the API as it
 * always did.
 *
 * Composer and pnpm run with the PackageCredentials environment for their
 * command; nothing writes credentials to disk. The InstallReporter hears
 * about the outcome after the job succeeds or is rolled back.
 *
 * Socket events (`v: 2`) carry `job`, `action`, `status`, the user-facing
 * `phase` and overall `percent` (InstallProgress), a `seq` number that grows
 * by one per event, and the technical `stage`, `step` and per-step `progress`
 * (0-100) with `process` as before. The final event goes out only after the
 * job record is stored as finished, so a console that reads the record on it
 * sees the result. A failure event also carries the message and the last log
 * lines. Each stage's duration is kept in `timings` (seconds).
 */
class ExtensionInstaller
{
    private readonly InstallReporter $reporter;

    private readonly PackageCredentials $credentials;

    public function __construct(
        private readonly InstallerConfig $config,
        private readonly ReleaseSource $releases,
        private readonly ProcessRunner $runner,
        private readonly ProgressPublisher $publisher,
        private readonly EngineCompatChecker $compat,
        private readonly InstallRecorder $recorder,
        private readonly ArtifactDownloader $downloader,
        ?InstallReporter $reporter = null,
        ?PackageCredentials $credentials = null,
    ) {
        $this->reporter    = $reporter ?? new NullInstallReporter();
        $this->credentials = $credentials ?? new NoPackageCredentials();
    }

    /**
     * Run a job record (`id`, `action`, `extension`, `version`, `company`).
     *
     * @param array<string, mixed>                              $job
     * @param callable(array<string, mixed> $patch): void|null  $onProgress called with stage/step/progress updates
     * @param callable(array<string, mixed> $result): void|null $onFinished called with the result before the final event is published
     *
     * @return array<string, mixed> the job result: `status` completed or failed, plus details
     */
    public function run(array $job, ?callable $onProgress = null, ?callable $onFinished = null): array
    {
        $ctx = new InstallContext($job, $onProgress, $onFinished);

        try {
            if ($ctx->action === 'uninstall') {
                $this->uninstall($ctx);
            } else {
                $this->install($ctx);
            }
        } catch (\Throwable $e) {
            return $this->fail($ctx, $e);
        }

        return $this->succeed($ctx);
    }

    /**
     * Roll back a job whose worker died before it finished, from the snapshot
     * it left on disk.
     *
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    public function recover(array $job, string $reason = 'The installer stopped before this job finished (worker restart or timeout).', ?callable $onFinished = null): array
    {
        $ctx           = new InstallContext($job, null, $onFinished);
        $ctx->stage    = (string) ($job['stage'] ?? 'interrupted');
        $ctx->step     = isset($job['step']) ? (string) $job['step'] : null;
        $ctx->snapshot = Snapshot::load($this->config->jobDirectory($ctx->id) . '/snapshot');

        return $this->fail($ctx, new StageFailedException($ctx->stage, $reason));
    }

    private function install(InstallContext $ctx): void
    {
        $this->stage($ctx, 'resolve', 'release.resolve', function () use ($ctx) {
            $release = $this->releases->resolve($ctx->extension, $ctx->version);
            $this->validate($release);
            $ctx->release            = $release;
            $ctx->result['release']  = $release->toArray();
            $ctx->result['version']  = $release->version;
            if ($ctx->action === 'update') {
                $ctx->result['previous_version'] = $this->recorder->installedVersion($ctx->company, $ctx->extension)
                    ?? ($release->enginePackage ? $this->manifest()->get($release->enginePackage)['version'] ?? null : null);
            }

            $ctx->plan = InstallProgress::installPlan($release, false, $this->migrates($release));

            $this->reporter->starting($ctx->action, $ctx->extension, $release, $ctx->company, $ctx->user);
            $ctx->reportedStart = true;
        });

        $release = $ctx->release();
        $this->stage($ctx, 'download', 'release.download', function () use ($ctx, $release) {
            $directory = $this->config->jobDirectory($ctx->id);
            foreach ($release->artifacts as $artifact) {
                $ctx->log->add(sprintf('Downloading %s artifact', $artifact->role));
                try {
                    $ctx->downloads[$artifact->role] = $this->downloader->download($artifact, $directory . '/downloads');
                } catch (ChecksumMismatchException $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    // The service always has the engine package too, so a dist it cannot serve right now (unreachable,
                    // 404, a licence refusal on a host the token is not sent to) costs a rebuild, not the install.
                    if ($artifact->role !== Artifact::DIST || $release->source !== ExtensionRef::REGISTRY_SERVICE) {
                        throw $e;
                    }
                    $this->skipPrebuilt($ctx, sprintf('The prebuilt dist could not be downloaded: %s', $e->getMessage()));
                }
            }
            if ($release->hasPrebuiltEngine() && isset($ctx->downloads[Artifact::DIST])) {
                $ctx->engineRelease = EngineRelease::extract($ctx->downloads[Artifact::DIST], $directory . '/dist', (string) $release->enginePackage);
                $ctx->log->add(sprintf('Verified %s@%s (%d files)', $ctx->engineRelease->name(), $ctx->engineRelease->version(), count($ctx->engineRelease->manifest['files'] ?? [])));
            }
            $this->refuseConsoleBuild($ctx, $release);
        });

        $this->stage($ctx, 'snapshot', 'snapshot.create', function () use ($ctx, $release) {
            $ctx->snapshot = Snapshot::capture($this->config->jobDirectory($ctx->id) . '/snapshot', $this->snapshotPaths($release));
        });

        if ($release->composerPackage !== null) {
            $this->stage($ctx, 'composer', 'server.install', function () use ($ctx, $release) {
                $ctx->snapshot()->flag('composer', $this->composerProjectPath());
                $manifest = $this->extensionsManifest();
                if ($manifest !== null) {
                    $this->requireInManifest($ctx, $manifest, $release);

                    return;
                }
                if ($release->composerRepository !== null) {
                    // composer.json is in the snapshot, so a rollback removes the repository again
                    $repository = $release->composerRepository;
                    $name       = $repository['name'];
                    unset($repository['name']);
                    $this->exec($ctx, [$this->config->composerBinary, 'config', 'repositories.' . $name, (string) json_encode($repository, JSON_UNESCAPED_SLASHES)], $this->config->apiPath);
                }
                // Core's own composer.json: its scripts (package discovery, asset publishing) still run.
                $this->exec($ctx, $this->composer(['require', (string) $release->composerRequirement()]), $this->config->apiPath, 'server.install', [OutputProgress::class, 'composerInstallOutputProgress']);
            });
        }

        if ($release->enginePackage !== null) {
            $rebuild = $ctx->engineRelease === null;
            $this->stage($ctx, 'engine', 'engine.install', function () use ($ctx, $release, &$rebuild) {
                if (!$rebuild) {
                    $refusal = $this->prebuiltRefusal($ctx, $release);
                    if ($refusal === null) {
                        $this->installPrebuiltEngine($ctx);

                        return;
                    }
                    // A Registry Service release always has its engine package on the service, so a console that
                    // cannot take the prebuilt dist installs that and rebuilds instead (D3: rebuild only as fallback).
                    if ($release->source !== ExtensionRef::REGISTRY_SERVICE) {
                        throw new \RuntimeException($refusal);
                    }
                    $this->skipPrebuilt($ctx, $refusal);
                    $rebuild = true;
                } elseif ($release->source === ExtensionRef::REGISTRY_SERVICE && !isset($ctx->result['prebuilt_skipped'])) {
                    $this->skipPrebuilt($ctx, sprintf('%s %s has no prebuilt dist on the registry service.', $release->enginePackage, $release->version));
                }
                $this->addEnginePackage($ctx, $release);
            });
            if ($rebuild) {
                $ctx->plan = InstallProgress::installPlan($release, true, $this->migrates($release));
                $this->stage($ctx, 'build', 'console.build', fn () => $this->buildConsole($ctx));
            }
        }

        $this->stage($ctx, 'caches', 'cache.clear', fn () => $this->refreshApi($ctx, $ctx->discover));

        if ($this->migrates($release)) {
            $this->stage($ctx, 'migrate', 'database.migrate', fn () => $this->migrate($ctx));
        }

        $this->stage($ctx, 'record', 'install.record', function () use ($ctx, $release) {
            $this->recorder->record($ctx->company, $ctx->extension, $release, [
                'version'      => $release->version,
                'mode'         => $ctx->result['mode'] ?? 'server',
                'source'       => $release->source,
                'job'          => $ctx->id,
                'installed_at' => date(DATE_ATOM),
            ]);
        });
    }

    private function uninstall(InstallContext $ctx): void
    {
        $this->stage($ctx, 'resolve', 'release.resolve', function () use ($ctx) {
            $release = $this->releases->resolve($ctx->extension, null);
            $this->validate($release);
            $ctx->release                  = $release;
            $ctx->result['release']        = $release->toArray();
            $ctx->result['packages_kept']  = $this->recorder->installedElsewhere($ctx->company, $ctx->extension);
            $ctx->plan                     = $ctx->result['packages_kept'] ? ['resolve', 'record'] : array_values(array_filter([
                'resolve', 'snapshot', $release->composerPackage !== null ? 'composer' : null, $release->enginePackage !== null ? 'engine' : null, 'caches', 'record',
            ]));
        });

        $release = $ctx->release();
        if (!$ctx->result['packages_kept']) {
            $this->stage($ctx, 'snapshot', 'snapshot.create', function () use ($ctx, $release) {
                $ctx->snapshot = Snapshot::capture($this->config->jobDirectory($ctx->id) . '/snapshot', $this->snapshotPaths($release));
            });

            $manifest = $this->extensionsManifest();
            if ($release->composerPackage !== null && $manifest !== null && $manifest->requires($release->composerPackage)) {
                $this->stage($ctx, 'composer', 'server.uninstall', function () use ($ctx, $release, $manifest) {
                    $ctx->snapshot()->flag('composer', $manifest->directory);
                    $manifest->remove((string) $release->composerPackage);
                    $ctx->log->add(sprintf('Removed %s from %s', $release->composerPackage, $manifest->file()));
                    $ctx->result['composer_project'] = $manifest->directory;
                    $this->updateManifest($ctx, $manifest, [(string) $release->composerPackage], 'server.uninstall', [OutputProgress::class, 'composerUninstallOutputProgress']);
                });
            } elseif ($release->composerPackage !== null && $this->composerRequires($release->composerPackage)) {
                if ($manifest !== null) {
                    // Installed into core before the manifest existed: core's composer.json is not the installer's to change.
                    $ctx->result['server_package_kept'] = sprintf('%s is required by the API\'s own composer.json, so it stays installed. Run `php artisan extensions:migrate-manifest` to move it into the extensions manifest.', $release->composerPackage);
                    $ctx->log->add($ctx->result['server_package_kept']);
                } else {
                    $this->stage($ctx, 'composer', 'server.uninstall', function () use ($ctx, $release) {
                        $ctx->snapshot()->flag('composer', $this->config->apiPath);
                        $this->exec($ctx, $this->composer(['remove', (string) $release->composerPackage]), $this->config->apiPath, 'server.uninstall', [OutputProgress::class, 'composerUninstallOutputProgress']);
                    });
                }
            }

            $engine = $release->enginePackage;
            if ($engine !== null && $this->manifest()->has($engine)) {
                $this->stage($ctx, 'engine', 'engine.uninstall', function () use ($ctx, $engine) {
                    $this->manifest()->remove($engine);
                    Files::delete($this->config->engineDirectory($engine));
                    $ctx->result['mode'] = 'runtime';
                });
            } elseif ($engine !== null && $this->consoleDepends($engine)) {
                $this->stage($ctx, 'engine', 'engine.uninstall', function () use ($ctx, $engine) {
                    $ctx->snapshot()->flag('pnpm');
                    $this->exec($ctx, [$this->config->pnpmBinary, 'remove', $engine], $this->config->consolePath, 'engine.uninstall', [OutputProgress::class, 'pnpmUninstallOutputProgress']);
                    $ctx->result['mode'] = 'build';
                });
                $ctx->plan = [...array_diff($ctx->plan, ['caches', 'record']), 'build', 'caches', 'record'];
                $this->stage($ctx, 'build', 'console.build', fn () => $this->buildConsole($ctx));
            }

            $this->stage($ctx, 'caches', 'cache.clear', fn () => $this->refreshApi($ctx, $ctx->discover));
        }

        $this->stage($ctx, 'record', 'install.record', fn () => $this->recorder->remove($ctx->company, $ctx->extension));
    }

    /**
     * Stop before anything changes when the release would need a console rebuild and this instance may not rebuild
     * its console (`REGISTRY_INSTALLER_CONSOLE_BUILD`, see `InstallerConfig::consoleCanBuild()`): the same verdict
     * the console shows as "Not available here", now also for `registry:install` and the API.
     */
    private function refuseConsoleBuild(InstallContext $ctx, Release $release): void
    {
        if ($release->enginePackage === null || $this->config->consoleBuild) {
            return;
        }

        $why = $ctx->engineRelease === null
            ? (is_string($ctx->result['prebuilt_skipped'] ?? null) ? $ctx->result['prebuilt_skipped'] : sprintf('%s %s has no prebuilt dist.', $release->enginePackage, $release->version))
            : $this->prebuiltRefusal($ctx, $release);
        if ($why === null) {
            return;
        }

        throw new \RuntimeException(sprintf('%s needs the console to be rebuilt, and this instance does not rebuild its console: %s Set REGISTRY_INSTALLER_CONSOLE_BUILD=true where the console\'s source checkout is on this host (REGISTRY_INSTALLER_CONSOLE_PATH) and pnpm can build it.', $release->enginePackage, rtrim($why, '.') . '.'));
    }

    /**
     * Why this console cannot take the unpacked prebuilt engine, or null when it can.
     */
    private function prebuiltRefusal(InstallContext $ctx, Release $release): ?string
    {
        $engine = $ctx->engineRelease ?? throw new \LogicException('The prebuilt engine is unpacked in the download stage.');

        // Every Registry Service install before prebuilt dists were served was built into the console; a runtime
        // copy beside the built one would load the engine twice, so those keep updating by rebuild.
        if ($release->source === ExtensionRef::REGISTRY_SERVICE && $this->consoleDepends($engine->name()) && !$this->manifest()->has($engine->name())) {
            return sprintf('%s is built into this console, so it is updated by a rebuild.', $engine->name());
        }

        $hostModules = $this->config->hostModulesFile();
        if (!is_file($hostModules)) {
            return sprintf('The console build has no host-modules.json (looked for %s). Rebuild the console with a version that writes it before installing prebuilt engines.', $hostModules);
        }

        $compat                 = $this->compat->check($engine->manifestPath(), $hostModules, $this->config->compatPolicy);
        $ctx->result['compat']  = $compat->toArray();
        $ctx->log->add(sprintf('Compatibility (%s policy): %s', $this->config->compatPolicy, $compat->compatible ? 'compatible' : $compat->summary()));

        return $compat->compatible ? null : 'The prebuilt engine is not compatible with this console: ' . $compat->summary();
    }

    /**
     * Record why a release installs by rebuild instead of from its prebuilt dist: in the job log, in the result as
     * `prebuilt_skipped`, and in the application log, so an operator can see what cost the rebuild.
     */
    private function skipPrebuilt(InstallContext $ctx, string $reason): void
    {
        $ctx->log->add($reason . ' Installing the engine package and rebuilding the console instead.');
        $ctx->result['prebuilt_skipped'] = $reason;
        if (function_exists('logger')) {
            try {
                logger()->warning('[registry-bridge] Prebuilt dist not used, rebuilding the console', ['job' => $ctx->id, 'reason' => $reason]);
            } catch (\Throwable) {
                // Outside a Laravel application (tests, scripts) the job log is the record.
            }
        }
    }

    /**
     * `pnpm add` the engine package for a console build. A runtime copy of the same engine is removed (the
     * snapshot restores it on failure), so the rebuilt console does not load it twice.
     */
    private function addEnginePackage(InstallContext $ctx, Release $release): void
    {
        $engine = (string) $release->enginePackage;
        if ($this->manifest()->has($engine)) {
            $this->manifest()->remove($engine);
            Files::delete($this->config->engineDirectory($engine));
            $ctx->log->add(sprintf('Removed the runtime copy of %s', $engine));
        }

        $ctx->snapshot()->flag('pnpm');
        // A console whose pnpm-workspace.yaml lists packages (local engine links in development) is a
        // workspace root, and pnpm refuses a root `add` without this (ERR_PNPM_ADDING_TO_ROOT).
        $this->exec($ctx, [$this->config->pnpmBinary, 'add', (string) $release->engineRequirement(), '--config.ignore-workspace-root-check=true'], $this->config->consolePath, 'engine.install', [OutputProgress::class, 'pnpmInstallOutputProgress']);
        $ctx->result['mode'] = 'build';
    }

    private function installPrebuiltEngine(InstallContext $ctx): void
    {
        $engine = $ctx->engineRelease ?? throw new \LogicException('The prebuilt engine is unpacked in the download stage.');
        $this->emit($ctx, 'engine.install', 40);

        $target = $this->config->engineDirectory($engine->name());
        $ctx->snapshot()->flag('unpacked', $target);
        Files::move($engine->path, $target);
        $ctx->log->add(sprintf('Unpacked %s into %s', $engine->name(), $target));
        $this->emit($ctx, 'engine.install', 80);

        $ctx->result['runtime_engine'] = $this->manifest()->put($engine->manifest);
        $ctx->result['mode']           = 'runtime';
    }

    /**
     * pnpm build replaces the console's dist folder. Runtime engines unpacked
     * inside it are moved aside for the build and put back afterwards.
     */
    private function buildConsole(InstallContext $ctx): void
    {
        $dist      = rtrim($this->config->consolePath, '/') . '/dist/';
        $preserve  = str_starts_with(rtrim($this->config->runtimeEnginesPath, '/') . '/', $dist);
        $aside     = $this->config->jobDirectory($ctx->id) . '/preserved';
        $preserved = [];

        if ($preserve) {
            $paths = [$this->config->runtimeManifestFile()];
            foreach ($this->manifest()->all() as $engine) {
                $paths[] = $this->config->engineDirectory($engine['name']);
            }
            foreach ($paths as $index => $path) {
                if (file_exists($path)) {
                    Files::move($path, $aside . '/' . $index);
                    $preserved[$path] = $aside . '/' . $index;
                }
            }
        }

        try {
            $ctx->snapshot?->flag('built');
            // FLEETBASE_HOST_MODULES=1 keeps dist/host-modules.json in every environment: without it a non-production
            // rebuild drops the file and the console refuses every prebuilt engine afterwards.
            $this->exec($ctx, [$this->config->pnpmBinary, 'build', '--environment', $this->config->buildEnvironment], $this->config->consolePath, 'console.build', [OutputProgress::class, 'pnpmBuildOutputProgress'], ['FLEETBASE_HOST_MODULES' => '1']);
        } finally {
            foreach ($preserved as $path => $copy) {
                Files::move($copy, $path);
            }
        }
    }

    /**
     * Bring the API up to date with the packages now installed: package discovery (when Composer ran without
     * its scripts), the cache commands, then the Octane reload. With `batch_artisan` (the default) that is one
     * `php artisan registry:installer-refresh` process instead of one boot of the API per command, which is
     * most of what this stage costs.
     */
    private function refreshApi(InstallContext $ctx, bool $discover): void
    {
        if (!$this->config->batchArtisan) {
            if ($discover) {
                $this->exec($ctx, [$this->config->phpBinary, 'artisan', 'package:discover'], $this->config->apiPath);
            }
            foreach ($this->config->cacheCommands as $command) {
                $this->exec($ctx, [$this->config->phpBinary, 'artisan', ...$command], $this->config->apiPath);
            }
            $this->reloadOctane($ctx);

            return;
        }

        $command = [$this->config->phpBinary, 'artisan', 'registry:installer-refresh'];
        if ($discover) {
            $command[] = '--discover';
        }
        foreach ($this->config->cacheCommands as $cacheCommand) {
            $command[] = '--run=' . implode(' ', $cacheCommand);
        }
        if ($this->config->reloadOctane) {
            // The command reports a failed reload and carries on: it never fails the job.
            $command[] = '--octane';
        }
        $this->exec($ctx, $command, $this->config->apiPath);
    }

    /**
     * A Composer command with the configured flags (`composer_flags`).
     *
     * @param array<int, string> $arguments
     *
     * @return array<int, string>
     */
    private function composer(array $arguments, bool $noScripts = false): array
    {
        return [$this->config->composerBinary, ...$arguments, ...$this->config->composerFlags, ...($noScripts ? ['--no-scripts'] : [])];
    }

    /**
     * Whether an install or update of $release runs the database migrations: only a release with a server package
     * can bring migrations, and `installer.migrate` can turn the step off.
     */
    private function migrates(Release $release): bool
    {
        return $this->config->migrate && $release->composerPackage !== null;
    }

    /**
     * Run the database migrations in a fresh artisan process, after package discovery, so the new package's service
     * provider is loaded and its migrations are found. Without this an extension's tables only appear at the next
     * deploy. A failure fails the job and rolls the files back; tables a migration already made stay, and Laravel
     * skips those migrations when the install is tried again.
     */
    private function migrate(InstallContext $ctx): void
    {
        $this->exec($ctx, [$this->config->phpBinary, 'artisan', 'migrate', '--force', '--no-interaction'], $this->config->apiPath);
    }

    /**
     * Restart the Octane workers serving this API, so they load the packages just installed or removed (new
     * service providers and routes), when the installer runs beside them (`reload_octane`). Never fails the job:
     * where no Octane server runs here the workers pick the change up when they next restart.
     */
    private function reloadOctane(InstallContext $ctx): void
    {
        if (!$this->config->reloadOctane) {
            return;
        }
        try {
            $this->exec($ctx, [$this->config->phpBinary, 'artisan', 'octane:reload'], $this->config->apiPath);
        } catch (\Throwable $e) {
            $ctx->log->add('Octane was not reloaded (' . $e->getMessage() . '); its workers load the change when they next restart.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function succeed(InstallContext $ctx): array
    {
        $ctx->snapshot?->discard();
        Files::delete($this->config->jobDirectory($ctx->id));

        if ($ctx->release !== null && ($ctx->action === 'uninstall' || $ctx->reportedStart)) {
            $this->report($ctx, fn () => $this->reporter->finished($ctx->action, $ctx->extension, $ctx->release(), $ctx->company, $ctx->user, !($ctx->result['packages_kept'] ?? false)));
        }

        $ctx->percent = 100;
        $ctx->log->add(sprintf('Finished in %.1fs', $ctx->elapsed()));
        $result = [...$ctx->result, 'status' => 'completed', 'stages' => $ctx->completed, 'timings' => $ctx->timings, 'duration' => $ctx->elapsed(), 'log' => $ctx->log->tail($this->config->logLines)];
        $ctx->finished($result);

        $step = ($ctx->action === 'uninstall' ? 'uninstall' : 'install') . '.complete';
        $this->publish($ctx, $this->event($ctx, $step, 100, 'completed', ['stage' => null, 'phase' => 'finish']));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function fail(InstallContext $ctx, \Throwable $e): array
    {
        $stage   = $e instanceof StageFailedException ? $e->stage : ($ctx->stage ?? 'unknown');
        $step    = $ctx->step;
        $message = $e->getMessage();
        $ctx->log->add(sprintf('!! %s failed: %s', $stage, $message));
        // The tail as it was when the stage failed; rollback output would push the error out of it.
        $log = $ctx->log->tail($this->config->logLines);

        $rollback = $this->rollback($ctx);
        Files::delete($this->config->jobDirectory($ctx->id));

        if ($ctx->reportedStart && $ctx->release !== null) {
            $this->report($ctx, fn () => $this->reporter->failed($ctx->action, $ctx->extension, $ctx->release(), $ctx->company, $message, $ctx->user));
        }

        $phase  = InstallProgress::phase($ctx->action, $stage);
        $result = [...$ctx->result, 'status' => 'failed', 'failed_stage' => $stage, 'failed_phase' => $phase, 'step' => $step, 'message' => $message, 'stages' => $ctx->completed, 'rollback' => $rollback, 'timings' => $ctx->timings, 'duration' => $ctx->elapsed(), 'log' => $log];
        $ctx->finished($result);

        $this->publish($ctx, $this->event($ctx, (string) $step, 100, 'failed', ['step' => $step, 'stage' => $stage, 'phase' => $phase, 'message' => $message, 'log' => $log]));

        return $result;
    }

    /**
     * Restore the snapshot, then bring vendor/ and node_modules back in line
     * with the restored lock files. Rollback errors are reported, never thrown,
     * so the original failure stays the job's error.
     *
     * @return array<string, mixed>
     */
    private function rollback(InstallContext $ctx): array
    {
        $snapshot = $ctx->snapshot;
        if (!$snapshot) {
            return ['performed' => false, 'restored' => [], 'errors' => [], 'console_rebuild_required' => false];
        }

        $ctx->step = 'rollback';
        $this->emit($ctx, 'rollback', 0);
        $errors   = [];
        $restored = [];

        try {
            $restored = $snapshot->restore();
            $ctx->log->add(sprintf('Restored %d snapshot path(s)', count($restored)));
        } catch (\Throwable $e) {
            $errors[] = 'restore: ' . $e->getMessage();
        }

        $commands = [];
        $discover = false;
        if ($snapshot->flagged('composer')) {
            // The project composer ran in (the extensions manifest, or the API on a core without one); jobs
            // snapshotted before the manifest only flagged `true`.
            $project    = $snapshot->flagged('composer');
            $project    = is_string($project) ? $project : $this->config->apiPath;
            $manifest   = ExtensionsManifest::find($project);
            $discover   = $manifest !== null && rtrim($project, '/') !== rtrim($this->config->apiPath, '/') && $this->noScripts($manifest);
            $commands[] = [$this->composer(['install'], $discover), $project];
        }
        if ($snapshot->flagged('pnpm')) {
            $commands[] = [[$this->config->pnpmBinary, 'install', '--frozen-lockfile'], $this->config->consolePath];
        }
        foreach ($commands as [$command, $cwd]) {
            try {
                $this->exec($ctx, $command, $cwd);
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($snapshot->flagged('composer')) {
            try {
                $this->refreshApi($ctx, $discover);
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        $this->emit($ctx, 'rollback', 100);
        $snapshot->discard();

        return [
            'performed'                => true,
            'restored'                 => $restored,
            'errors'                   => $errors,
            // A finished pnpm build already replaced the console's dist; the restored lock files only take effect on the next build.
            'console_rebuild_required' => (bool) $snapshot->flagged('built') && in_array('build', $ctx->completed, true),
        ];
    }

    /**
     * @param callable(): void $callback
     */
    private function stage(InstallContext $ctx, string $stage, string $step, callable $callback): void
    {
        $ctx->stage = $stage;
        $ctx->step  = $step;
        $ctx->log->add(sprintf('==> %s (%s) at +%.1fs', $stage, $step, $ctx->elapsed()));
        $this->emit($ctx, $step, 0);
        $started = microtime(true);

        try {
            $callback();
        } catch (StageFailedException $e) {
            $ctx->timings[$stage] = round(microtime(true) - $started, 1);
            throw $e;
        } catch (\Throwable $e) {
            $ctx->timings[$stage] = round(microtime(true) - $started, 1);
            throw new StageFailedException($stage, $e->getMessage(), $e);
        }

        $ctx->timings[$stage] = round(microtime(true) - $started, 1);
        $ctx->log->add(sprintf('<== %s took %.1fs', $stage, $ctx->timings[$stage]));
        $ctx->completed[] = $stage;
        $this->emit($ctx, $step, 100);
    }

    /**
     * @param array<int, string>         $command
     * @param callable(string): int|null $progress maps an output line to a percentage
     * @param array<string, string>      $env      extra environment for this command, over the credentials'
     */
    private function exec(InstallContext $ctx, array $command, string $cwd, ?string $step = null, ?callable $progress = null, array $env = []): ProcessResult
    {
        $ctx->log->add('$ ' . implode(' ', $command));
        $last = 0;

        $env    = array_merge($this->credentials->environment($command), $env);
        $result = $this->runner->run($command, $cwd, function (string $line) use ($ctx, $step, $progress, &$last) {
            $ctx->log->add($line);
            if ($step && $progress) {
                $value = min(99, (int) $progress($line));
                if ($value > $last) {
                    $last = $value;
                    $this->emit($ctx, $step, $value);
                }
            }
        }, $this->config->processTimeout, $env);

        if (!$result->successful()) {
            $summary = $command[0] === $this->config->composerBinary ? ' ' . OutputProgress::composerOutputFriendly($result->output) : '';
            throw new \RuntimeException(static::failureMessage($command, $result->exitCode) . $summary);
        }

        return $result;
    }

    /**
     * "`<full command>` exited with code N." with every argument, so a failure names exactly what ran. Exit 137
     * is SIGKILL, which during an install is almost always the kernel's out-of-memory killer (a console build
     * needs several GB).
     *
     * @param array<int, string> $command
     */
    public static function failureMessage(array $command, int $exitCode): string
    {
        $quoted  = implode(' ', array_map(fn ($arg) => preg_match('/^[\w@%+=:,.\/\-^~]+$/', (string) $arg) ? (string) $arg : escapeshellarg((string) $arg), $command));
        $message = sprintf('`%s` exited with code %d.', $quoted, $exitCode);

        if ($exitCode === 137) {
            $message .= ' The process was killed, most likely because the machine ran out of memory; give the installer more memory and try again.';
        }

        return $message;
    }

    /**
     * Run a reporter call that must not change the job's outcome.
     *
     * @param callable(): void $call
     */
    private function report(InstallContext $ctx, callable $call): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            $ctx->log->add('(registry not told about the outcome: ' . $e->getMessage() . ')');
            $ctx->result['report_error'] = $e->getMessage();
        }
    }

    private function emit(InstallContext $ctx, string $step, int $progress): void
    {
        if ($step !== 'rollback') {
            $ctx->advance($progress);
        }
        $event = $this->event($ctx, $step, $progress, 'running');
        $ctx->notify(['stage' => $ctx->stage, 'step' => $step, 'progress' => $progress, 'phase' => $event['phase'], 'percent' => $event['percent'], 'seq' => $event['seq'], 'timings' => $ctx->timings]);
        $this->publish($ctx, $event);
    }

    /**
     * A socket event for the job, numbered with the next `seq`.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function event(InstallContext $ctx, string $step, int $progress, string $status, array $extra = []): array
    {
        return [
            'v'        => 2,
            'job'      => $ctx->id,
            'action'   => $ctx->action,
            'status'   => $status,
            'phase'    => $ctx->phase(),
            'percent'  => $ctx->percent,
            'process'  => $ctx->process($step),
            'step'     => $step,
            'stage'    => $ctx->stage,
            'progress' => $progress,
            'seq'      => ++$ctx->seq,
            ...$extra,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function publish(InstallContext $ctx, array $payload): void
    {
        try {
            $this->publisher->publish($ctx->channel, $payload);
        } catch (\Throwable $e) {
            // Progress is best effort; a socket outage must not fail an install.
            $ctx->log->add('(progress event not delivered: ' . $e->getMessage() . ')');
        }
    }

    private function validate(Release $release): void
    {
        if ($release->composerPackage !== null) {
            PackageName::assertComposer($release->composerPackage);
            PackageName::assertConstraint($release->composerConstraint);
        }
        if ($release->enginePackage !== null) {
            PackageName::assertNpm($release->enginePackage);
            PackageName::assertConstraint($release->engineConstraint);
            PackageName::assertTarballUrl($release->engineTarball);
        }
        if ($release->composerRepository !== null && (!PackageName::isRepositoryName($release->composerRepository['name']) || !preg_match('#^https?://#', $release->composerRepository['url']))) {
            throw new \RuntimeException('The release names an invalid Composer repository.');
        }
        if ($release->composerPackage === null && $release->enginePackage === null) {
            throw new \RuntimeException('The release has neither a Composer nor an engine package.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function snapshotPaths(Release $release): array
    {
        $project = $this->composerProjectPath();
        $console = rtrim($this->config->consolePath, '/');
        $paths   = [$project . '/composer.json', $project . '/composer.lock', $console . '/package.json', $console . '/pnpm-lock.yaml', $this->config->runtimeManifestFile()];
        if ($release->enginePackage !== null) {
            $paths[] = $this->config->engineDirectory($release->enginePackage);
        }

        return $paths;
    }

    /**
     * Write the release's repository and package to the manifest, then resolve just that package (and
     * core-platform, so a core changed since the last resolve is taken into account) in the manifest's project.
     */
    private function requireInManifest(InstallContext $ctx, ExtensionsManifest $manifest, Release $release): void
    {
        $package = (string) $release->composerPackage;
        if ($release->composerRepository !== null) {
            // The manifest is in the snapshot, so a rollback removes the repository again.
            $repository = $release->composerRepository;
            $name       = $repository['name'];
            unset($repository['name']);
            $manifest->setRepository($name, $repository);
            $ctx->log->add(sprintf('Repository %s set to %s in %s', $name, $repository['url'], $manifest->file()));
            $url = (string) ($repository['url'] ?? '');
            if (str_starts_with(strtolower($url), 'http://')) {
                if (!ExtensionsManifest::allowsPlainHttp($url)) {
                    throw new InstallerException(sprintf('The registry service is at %s, over plain http, and Composer only downloads over https from a public address. Use the https URL of the registry service (REGISTRY_SERVICE_URL).', $url));
                }
                // A local or private registry (development, an internal network): let Composer use plain http in this project only.
                $manifest->allowPlainHttp();
                $ctx->log->add(sprintf('Allowed plain http in %s for the registry on a local or private address', $manifest->file()));
            }
        }
        $manifest->require($package, $release->composerConstraint);
        $ctx->log->add(sprintf('Required %s in %s', (string) $release->composerRequirement(), $manifest->file()));
        $ctx->result['composer_project'] = $manifest->directory;

        $allow = $manifest->requires(ExtensionsManifest::CORE_PLATFORM) ? [$package, ExtensionsManifest::CORE_PLATFORM] : [$package];
        // No --with-dependencies, like the `composer require` this replaces: packages already locked keep their versions.
        $this->updateManifest($ctx, $manifest, $allow, 'server.install', [OutputProgress::class, 'composerInstallOutputProgress']);
    }

    /**
     * `composer update <packages>` in the manifest's project, after excluding core's packages from Packagist (the
     * manifest is in the snapshot, so a rollback undoes that too). When the manifest's only script is package
     * discovery, Composer runs without scripts and the caches stage discovers packages in its artisan process.
     *
     * @param array<int, string>   $packages
     * @param callable(string):int $progress
     */
    private function updateManifest(InstallContext $ctx, ExtensionsManifest $manifest, array $packages, string $step, callable $progress): void
    {
        $excluded = $manifest->excludeCorePackagesFromPackagist();
        if ($excluded > 0) {
            $ctx->log->add(sprintf('Composer resolves core\'s %d packages from core-platform only (excluded from Packagist)', $excluded));
        }

        $noScripts     = $this->noScripts($manifest);
        $ctx->discover = $ctx->discover || $noScripts;
        $this->exec($ctx, $this->composer(['update', ...$packages], $noScripts), $manifest->directory, $step, $progress);
    }

    private function noScripts(ExtensionsManifest $manifest): bool
    {
        return $this->config->batchArtisan && $manifest->scriptsOnlyDiscoverPackages();
    }

    private function extensionsManifest(): ?ExtensionsManifest
    {
        return ExtensionsManifest::find($this->config->extensionsDirectory());
    }

    /**
     * Where Composer runs: the extensions manifest, or the API on a core without one.
     */
    private function composerProjectPath(): string
    {
        return $this->extensionsManifest()?->directory ?? rtrim($this->config->apiPath, '/');
    }

    private function composerRequires(string $package): bool
    {
        return isset((Files::readJson(rtrim($this->config->apiPath, '/') . '/composer.json') ?? [])['require'][$package]);
    }

    private function consoleDepends(string $package): bool
    {
        $json = Files::readJson(rtrim($this->config->consolePath, '/') . '/package.json') ?? [];

        return isset($json['dependencies'][$package]) || isset($json['devDependencies'][$package]);
    }

    private function manifest(): RuntimeEngineManifest
    {
        return new RuntimeEngineManifest($this->config->runtimeManifestFile(), $this->config->runtimeEnginesBaseUrl);
    }
}

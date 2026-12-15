<?php

namespace Fleetbase\RegistryBridge\Console\Commands;

use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineFetcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * For an image that ships its extensions (REGISTRY_PREINSTALLED_EXTENSIONS=true): after the server packages are
 * installed in api/extensions, fetch the ready-built console files of those extensions from the registry, so
 * the API serves them and the console loads them at boot. Run it when the image is built, or when the API
 * starts. It needs no database. Private and paid extensions need a token: REGISTRY_INSTANCE_TOKEN, or the
 * token this instance registered with.
 */
class FetchRuntimeEngines extends Command
{
    protected $signature = 'registry:fetch-engines
                            {--package=* : Composer package of an extension, as name or name@version (default: every package api/extensions requires, at its installed version)}
                            {--engine=* : An engine to fetch directly, as name@version, without asking the catalog}
                            {--strict : Fail when an extension has no ready-built console files or is not listed}
                            {--json : Print the results as JSON}';

    protected $description = 'Fetch the ready-built console files of the extensions this image ships, so the API serves them as runtime engines.';

    public function handle(): int
    {
        // One run, nothing worth keeping between runs: the catalog answers stay in memory, so an image build
        // needs no cache server.
        Cache::setDefaultDriver('array');

        /** @var RuntimeEngineFetcher $fetcher */
        $fetcher   = app(RuntimeEngineFetcher::class);
        $installed = $fetcher->extensionPackages();
        $packages  = [];
        foreach ((array) $this->option('package') as $spec) {
            [$name, $version] = static::split((string) $spec);
            if ($name !== '') {
                $packages[$name] = $version ?? $installed[$name] ?? null;
            }
        }
        $engines = array_values(array_filter(array_map(fn ($spec) => static::split((string) $spec), (array) $this->option('engine')), fn (array $pair) => $pair[0] !== ''));
        if ($packages === [] && $engines === []) {
            $packages = $installed;
        }

        $results = [];
        foreach ($packages as $name => $version) {
            $results[] = $fetcher->forPackage((string) $name, $version);
        }
        foreach ($engines as [$name, $version]) {
            $results[] = $version === null
                ? ['package' => null, 'engine' => $name, 'version' => null, 'status' => RuntimeEngineFetcher::FAILED, 'message' => 'Give the engine as name@version.']
                : ['package' => null, ...$fetcher->engine($name, $version)];
        }

        $failing = $this->option('strict')
            ? [RuntimeEngineFetcher::FAILED, RuntimeEngineFetcher::NO_DIST, RuntimeEngineFetcher::NOT_LISTED]
            : [RuntimeEngineFetcher::FAILED];
        $failed  = count(array_filter($results, fn (array $result) => in_array($result['status'], $failing, true)));

        if ($this->option('json')) {
            $this->line((string) json_encode(['results' => $results, 'failed' => $failed], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($results === []) {
            $this->line('No extensions to fetch for: api/extensions requires none.');
        } else {
            $this->table(['Package', 'Engine', 'Version', 'Result', ''], array_map(
                fn (array $result) => [$result['package'] ?? '', $result['engine'] ?? '', $result['version'] ?? '', $result['status'], $result['message']],
                $results
            ));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * `name@version` into its two parts; a scoped npm name keeps its leading `@`.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function split(string $spec): array
    {
        $spec = trim($spec);
        $at   = strrpos($spec, '@');
        if ($at === false || $at === 0) {
            return [$spec, null];
        }

        $version = substr($spec, $at + 1);

        return [substr($spec, 0, $at), $version === '' ? null : RuntimeEngineFetcher::plainVersion($version)];
    }
}

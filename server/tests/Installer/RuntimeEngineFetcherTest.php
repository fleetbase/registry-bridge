<?php

use Fleetbase\RegistryBridge\Console\Commands\FetchRuntimeEngines;
use Fleetbase\RegistryBridge\Support\Installer\ArtifactDownloader;
use Fleetbase\RegistryBridge\Support\Installer\ExtensionRef;
use Fleetbase\RegistryBridge\Support\Installer\Files;
use Fleetbase\RegistryBridge\Support\Installer\Release;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineFetcher;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineManifest;
use Fleetbase\RegistryBridge\Support\PackageAuth;
use Fleetbase\RegistryBridge\Support\RegistryConfig;
use Fleetbase\RegistryBridge\Tests\Installer\Fakes\InstallerSandbox;

beforeEach(function () {
    $this->sandbox = new InstallerSandbox();
    // The release source finds an extension by its Composer package, as the Registry Service's does.
    $this->sandbox->extension = new ExtensionRef('ext-uuid-1', 'extension_widgets', InstallerSandbox::COMPOSER);
    /* @var array<int, array{0: string, 1: array<string, string>}> */
    $this->fetched = [];
    // The registry's package route, answered from the sandbox's releases: <service>/npm/<engine>/-/dist/<version>.
    $this->serve = function (string $url, string $target, array $headers): void {
        $this->fetched[] = [$url, $headers];
        $version         = rawurldecode(substr($url, strrpos($url, '/') + 1));
        foreach ($this->sandbox->releases->releases['ext-uuid-1'][$version]->artifacts ?? [] as $artifact) {
            Files::copy($artifact->uri, $target);

            return;
        }
        throw new RuntimeException('Could not download ' . $url . '.');
    };
    $this->fetcher = function (?callable $http = null): RuntimeEngineFetcher {
        $config = $this->sandbox->config();
        $auth   = new PackageAuth(new RegistryConfig(['service_url' => 'https://registry.test', 'instance_token' => 'flbi_test']));

        return new RuntimeEngineFetcher(
            $config,
            $this->sandbox->releases,
            new ArtifactDownloader(false, null, $http ?? $this->serve, fn (string $url) => $auth->downloadHeaders($url)),
            $this->sandbox->manifest(),
            $auth,
        );
    };
});

afterEach(function () {
    $this->sandbox->cleanup();
});

test('the packages to fetch for are what the extensions manifest requires, at their locked versions', function () {
    expect(($this->fetcher)()->extensionPackages())->toBe([], 'a core without an extensions manifest');

    $directory = $this->sandbox->withExtensionsManifest(['require' => ['fleetbase/core-platform' => '*', 'php' => '^8.2', 'acme/widgets-api' => '^1.0', 'acme/unlocked-api' => '*']]);
    Files::write($directory . '/composer.lock', (string) json_encode(['packages' => [
        ['name' => 'acme/widgets-api', 'version' => 'v1.2.0'],
        ['name' => 'acme/a-dependency', 'version' => '3.0.0'],
    ]]));

    expect(($this->fetcher)()->extensionPackages())->toBe(['acme/widgets-api' => '1.2.0', 'acme/unlocked-api' => null]);
});

test('an extension\'s ready-built console files are unpacked and listed as a runtime engine', function () {
    $this->sandbox->release('1.0.0');

    $result = ($this->fetcher)()->forPackage(InstallerSandbox::COMPOSER, '1.0.0');

    expect($result)->toMatchArray(['package' => InstallerSandbox::COMPOSER, 'engine' => InstallerSandbox::ENGINE, 'version' => '1.0.0', 'status' => RuntimeEngineFetcher::FETCHED])
        ->and(is_file($this->sandbox->config()->engineDirectory(InstallerSandbox::ENGINE) . '/manifest.json'))->toBeTrue()
        ->and($this->sandbox->manifest()->get(InstallerSandbox::ENGINE)['version'])->toBe('1.0.0')
        ->and($this->sandbox->releases->resolved)->toBe([['ext-uuid-1', '1.0.0']], 'the installed version, not the newest')
        ->and($this->fetched)->toBe([['https://registry.test/npm/' . InstallerSandbox::ENGINE . '/-/dist/1.0.0', ['Authorization' => 'Bearer flbi_test']]], 'from the package route, not the instance route')
        ->and(glob($this->sandbox->root . '/work/*'))->toBe([], 'the work folder is cleaned up');

    // Run again: nothing to do.
    expect(($this->fetcher)()->forPackage(InstallerSandbox::COMPOSER, '1.0.0')['status'])->toBe(RuntimeEngineFetcher::CURRENT);

    // The image moved to another version: its files replace the old ones.
    $this->sandbox->release('1.1.0');
    expect(($this->fetcher)()->forPackage(InstallerSandbox::COMPOSER, '1.1.0')['status'])->toBe(RuntimeEngineFetcher::FETCHED)
        ->and($this->sandbox->manifest()->get(InstallerSandbox::ENGINE)['version'])->toBe('1.1.0')
        ->and(count($this->sandbox->manifest()->all()))->toBe(1);
});

test('what cannot be fetched says why and leaves the runtime engines alone', function () {
    $fetcher = ($this->fetcher)();

    expect($fetcher->forPackage('acme/unknown-api', '1.0.0')['status'])->toBe(RuntimeEngineFetcher::NOT_LISTED)
        ->and($fetcher->forPackage(InstallerSandbox::COMPOSER, null)['status'])->toBe(RuntimeEngineFetcher::FAILED);

    // listed, but not at the installed version
    $this->sandbox->release('1.0.0');
    expect($fetcher->forPackage(InstallerSandbox::COMPOSER, '9.9.9')['status'])->toBe(RuntimeEngineFetcher::NOT_LISTED);

    // a release with no ready-built console files
    $this->sandbox->release('1.2.0', false);
    expect($fetcher->forPackage(InstallerSandbox::COMPOSER, '1.2.0'))->toMatchArray(['status' => RuntimeEngineFetcher::NO_DIST, 'engine' => InstallerSandbox::ENGINE]);

    // a server-only extension
    $this->sandbox->releases->add(new Release($this->sandbox->extension, '1.3.0', InstallerSandbox::COMPOSER, '1.3.0', null, null, []), false);
    expect($fetcher->forPackage(InstallerSandbox::COMPOSER, '1.3.0')['status'])->toBe(RuntimeEngineFetcher::NO_ENGINE);

    // an archive that does not match the release's checksum, or holds another version
    $this->sandbox->release('1.4.0', true, 'sha256-' . str_repeat('0', 64));
    expect($fetcher->forPackage(InstallerSandbox::COMPOSER, '1.4.0'))->toMatchArray(['status' => RuntimeEngineFetcher::FAILED])
        ->and($fetcher->forPackage(InstallerSandbox::COMPOSER, '1.4.0')['message'])->toContain('Checksum mismatch');
    $this->sandbox->release('1.5.0', $this->sandbox->buildDist('1.4.9'));
    expect($fetcher->forPackage(InstallerSandbox::COMPOSER, '1.5.0')['message'])->toBe('The files are for version 1.4.9, not 1.5.0.');

    expect($this->sandbox->manifest()->all())->toBe([])
        ->and(glob($this->sandbox->root . '/work/*'))->toBe([]);
});

test('an engine named directly comes from the registry\'s package route, with the instance token', function () {
    $archive = $this->sandbox->buildDist('2.0.0');
    $fetcher = ($this->fetcher)(function (string $url, string $target, array $headers) use ($archive) {
        $this->fetched[] = [$url, $headers];
        Files::copy($archive, $target);
    });

    expect($fetcher->engine(InstallerSandbox::ENGINE, '2.0.0'))->toMatchArray(['engine' => InstallerSandbox::ENGINE, 'version' => '2.0.0', 'status' => RuntimeEngineFetcher::FETCHED])
        ->and($this->fetched)->toBe([['https://registry.test/npm/' . InstallerSandbox::ENGINE . '/-/dist/2.0.0', ['Authorization' => 'Bearer flbi_test']]])
        ->and($this->sandbox->manifest()->has(InstallerSandbox::ENGINE))->toBeTrue()
        ->and($fetcher->engine('Not A Package', '1.0.0')['status'])->toBe(RuntimeEngineFetcher::FAILED);
});

test('runtime engines on a preinstalled image are marked as per organization', function () {
    $manifest = new RuntimeEngineManifest($this->sandbox->root . '/runtime/runtime-engines.json');
    $manifest->put(['name' => '@acme/widgets-engine', 'version' => '1.0.0', 'runtime' => ['routes' => 'routes.js']]);

    expect($manifest->toResponse()['engines'][0])->not->toHaveKey('scope')
        ->and($manifest->toResponse(null, true)['engines'][0]['scope'])->toBe('organization')
        ->and($manifest->toResponse('http://api.test/files', true)['engines'][0])->toMatchArray(['scope' => 'organization', 'baseUrl' => 'http://api.test/files/@acme/widgets-engine/1.0.0/'])
        ->and($manifest->all()[0])->not->toHaveKey('scope', 'the stored entry is unchanged');
});

test('name@version splits for Composer and scoped npm names', function () {
    expect(FetchRuntimeEngines::split('acme/widgets-api@v1.2.0'))->toBe(['acme/widgets-api', '1.2.0'])
        ->and(FetchRuntimeEngines::split('acme/widgets-api'))->toBe(['acme/widgets-api', null])
        ->and(FetchRuntimeEngines::split('@acme/widgets-engine@0.2.1'))->toBe(['@acme/widgets-engine', '0.2.1'])
        ->and(FetchRuntimeEngines::split('@acme/widgets-engine'))->toBe(['@acme/widgets-engine', null])
        ->and(FetchRuntimeEngines::split(' plain-engine@ '))->toBe(['plain-engine', null]);
});

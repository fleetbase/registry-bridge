<?php

use Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\RuntimeEngineController;
use Fleetbase\RegistryBridge\Support\Installer\Artifact;
use Fleetbase\RegistryBridge\Support\Installer\ArtifactDownloader;
use Fleetbase\RegistryBridge\Support\Installer\Checksum;
use Fleetbase\RegistryBridge\Support\Installer\EngineRelease;
use Fleetbase\RegistryBridge\Support\Installer\Files;
use Fleetbase\RegistryBridge\Support\Installer\InstallerConfig;
use Fleetbase\RegistryBridge\Support\Installer\InstallerException;
use Fleetbase\RegistryBridge\Support\Installer\NodeEngineCompat;
use Fleetbase\RegistryBridge\Support\Installer\OutputProgress;
use Fleetbase\RegistryBridge\Support\Installer\PhpEngineCompat;
use Fleetbase\RegistryBridge\Support\Installer\ProcessResult;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineManifest;
use Fleetbase\RegistryBridge\Support\Installer\RuntimeEngineSettings;
use Fleetbase\RegistryBridge\Tests\Installer\Fakes\FakeProcessRunner;
use Fleetbase\RegistryBridge\Tests\Installer\Fakes\InstallerSandbox;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;

beforeEach(function () {
    $this->sandbox = new InstallerSandbox();
});

afterEach(function () {
    $this->sandbox->cleanup();
});

// The cases mirror @fleetbase/ember-core node-tests for lib/engine-compat.js (ember-core#99).
test('the PHP compat check refuses missing modules and a different ember-ui minor', function () {
    $host     = ['versions' => ['@fleetbase/ember-ui' => '0.4.6', '@fleetbase/ember-core' => '0.3.26', 'ember-source' => '5.4.0'], 'modules' => ['a/index', 'b']];
    $manifest = ['builtAgainst' => ['@fleetbase/ember-ui' => '0.4.9', '@fleetbase/ember-core' => '0.3.26', 'ember-source' => '5.8.0'], 'requires' => ['modules' => ['a', 'b', 'c']]];

    $minor = PhpEngineCompat::compare($manifest, $host, 'minor');
    expect($minor->compatible)->toBeFalse();
    expect($minor->missing)->toBe(['c']);
    expect($minor->reasons)->toBe(['the console does not define 1 module(s) the engine needs']);
    expect($minor->versions[0])->toBe(['package' => '@fleetbase/ember-ui', 'built' => '0.4.9', 'host' => '0.4.6', 'ok' => true, 'note' => 'differs, allowed by policy']);
    expect($minor->versions[2]['ok'])->toBeTrue('recorded packages only need the same major');

    $manifest['requires']['modules'] = ['a', 'b'];
    expect(PhpEngineCompat::compare($manifest, $host, 'minor')->compatible)->toBeTrue();
    expect(PhpEngineCompat::compare($manifest, $host, 'exact')->reasons)->toBe(['@fleetbase/ember-ui 0.4.9 (built against) is not compatible with 0.4.6 (console)']);

    $manifest['builtAgainst']['@fleetbase/ember-core'] = '0.4.0';
    expect(PhpEngineCompat::compare($manifest, $host, 'minor')->compatible)->toBeFalse();
    expect(PhpEngineCompat::compare($manifest, $host, 'modules')->compatible)->toBeTrue();

    $manifest['builtAgainst']['ember-source'] = '6.0.0';
    expect(PhpEngineCompat::compare($manifest, $host, 'modules')->compatible)->toBeFalse();

    $unknown = PhpEngineCompat::compareVersion('@fleetbase/ember-ui', null, '0.4.6', 'minor');
    expect($unknown)->toMatchArray(['ok' => true, 'note' => 'unknown version, not compared']);
});

test('the Node compat driver parses the CLI JSON and treats other exit codes as errors', function () {
    $runner = new FakeProcessRunner();
    $runner->on(['node'], fn () => new ProcessResult(0, "{\n  \"name\": \"x\",\n  \"compatible\": true,\n  \"missing\": [],\n  \"versions\": [],\n  \"reasons\": []\n}\n"));
    $compat = new NodeEngineCompat($runner, '/ember-core/bin/check-engine-compat.js', '/console');

    expect($compat->check('/m.json', '/h.json', 'exact')->compatible)->toBeTrue();
    expect($runner->commands()[0])->toBe('node /ember-core/bin/check-engine-compat.js --manifest /m.json --host /h.json --policy exact --json');

    $runner->on(['node'], fn () => new ProcessResult(2, 'Usage: check-engine-compat ...'));
    expect(fn () => $compat->check('/m.json', '/h.json'))->toThrow(RuntimeException::class, 'check-engine-compat failed (exit 2)');
});

test('the runtime manifest entry is the release runtime block plus name, version, baseUrl, manifest and requires', function () {
    $manifest = new RuntimeEngineManifest($this->sandbox->root . '/runtime/runtime-engines.json', '/engines-dist');
    expect($manifest->toResponse())->toBe(['engines' => []]);

    $release = ['name' => '@fleetbase/pallet-engine', 'version' => '0.0.2', 'runtime' => ['mount' => ['as' => 'pallet', 'path' => 'pallet', 'root' => false], 'bundle' => ['assets' => [['uri' => 'assets/engine.js', 'type' => 'js']], 'dependencies' => []], 'config' => ['modulePrefix' => '@fleetbase/pallet-engine'], 'routes' => 'routes.js', 'hostApp' => 'host-app.js', 'translations' => 'translations.json', 'extension' => 'extension.js'], 'requires' => ['modules' => ['@fleetbase/ember-ui/components/button']], 'files' => ['routes.js' => 'sha256-x']];

    $entry = $manifest->put($release);
    expect(array_keys($entry))->toBe(['name', 'version', 'baseUrl', 'mount', 'bundle', 'config', 'routes', 'hostApp', 'translations', 'extension', 'manifest', 'requires']);
    expect($entry['baseUrl'])->toBe('/engines-dist/@fleetbase/pallet-engine/');
    expect($entry['manifest'])->toBe('manifest.json');

    $manifest->put(['name' => '@acme/alpha-engine', 'version' => '1.0.0', 'runtime' => ['bundle' => ['assets' => [['uri' => 'a.js']]], 'routes' => 'routes.js']]);
    $manifest->put([...$release, 'version' => '0.0.3']);
    expect(array_column($manifest->all(), 'version', 'name'))->toBe(['@acme/alpha-engine' => '1.0.0', '@fleetbase/pallet-engine' => '0.0.3']);

    expect($manifest->remove('@acme/alpha-engine'))->toBeTrue();
    expect($manifest->remove('@acme/alpha-engine'))->toBeFalse();
    expect(json_decode(file_get_contents($manifest->file()), true)['schema'])->toBe(1);
    expect(fn () => $manifest->put(['name' => '../../etc']))->toThrow(InstallerException::class);
});

test('prebuilt releases unpack from tar.gz and zip archives', function (string $format) {
    $archive = $this->sandbox->buildDist('1.0.0', format: $format);

    $release = EngineRelease::extract($archive, $this->sandbox->root . '/x', InstallerSandbox::ENGINE);

    expect($release->name())->toBe(InstallerSandbox::ENGINE);
    expect($release->version())->toBe('1.0.0');
    expect($release->path)->toEndWith('/x/package');
    expect(is_file($release->manifestPath()))->toBeTrue();
})->with(['tgz', 'zip']);

test('a release is refused when its files do not match the manifest', function (callable $tamper, string $message) {
    $archive = $this->sandbox->buildDist('1.0.0', tamper: $tamper);

    expect(fn () => EngineRelease::extract($archive, $this->sandbox->root . '/x', InstallerSandbox::ENGINE))->toThrow(RuntimeException::class, $message);
})->with([
    'changed file'    => [fn (string $dir) => file_put_contents($dir . '/routes.js', 'evil()'), 'Checksum mismatch for routes.js'],
    'missing file'    => [fn (string $dir) => unlink($dir . '/host-app.js'), 'missing host-app.js'],
    'unlisted file'   => [fn (string $dir) => file_put_contents($dir . '/assets/extra.js', 'x'), 'files its manifest does not list: assets/extra.js'],
]);

test('a release for another package or without a runtime entry is refused', function () {
    $other = $this->sandbox->buildDist('1.0.0', ['name' => '@acme/other-engine']);
    expect(fn () => EngineRelease::extract($other, $this->sandbox->root . '/x', InstallerSandbox::ENGINE))->toThrow(RuntimeException::class, 'is for "@acme/other-engine"');

    $noRuntime = $this->sandbox->buildDist('1.0.0', ['runtime' => ['routes' => null]]);
    expect(fn () => EngineRelease::extract($noRuntime, $this->sandbox->root . '/y', InstallerSandbox::ENGINE))->toThrow(RuntimeException::class, 'no runtime entry');
});

test('archives with paths outside the release are refused', function () {
    $archive = $this->sandbox->root . '/evil.zip';
    $zip     = new ZipArchive();
    $zip->open($archive, ZipArchive::CREATE);
    $zip->addFromString('package/manifest.json', '{}');
    $zip->addFromString('../escape.txt', 'x');
    $zip->close();

    expect(fn () => EngineRelease::extract($archive, $this->sandbox->root . '/x', InstallerSandbox::ENGINE))->toThrow(RuntimeException::class, 'unsafe path');
    expect(file_exists($this->sandbox->root . '/escape.txt'))->toBeFalse();
});

test('checksums accept sha256 hex, sha512 base64 integrity strings and bare digests', function () {
    $file = $this->sandbox->root . '/a.txt';
    Files::write($file, 'hello');

    expect(Checksum::matches($file, 'sha256-' . hash('sha256', 'hello')))->toBeTrue();
    expect(Checksum::matches($file, 'sha256:' . strtoupper(hash('sha256', 'hello'))))->toBeTrue();
    expect(Checksum::matches($file, hash('sha256', 'hello')))->toBeTrue();
    expect(Checksum::matches($file, 'sha512-' . base64_encode(hash('sha512', 'hello', true))))->toBeTrue();
    expect(Checksum::matches($file, 'sha256-' . hash('sha256', 'other')))->toBeFalse();
    expect(fn () => Checksum::matches($file, 'md5-abc'))->toThrow(InvalidArgumentException::class);
});

test('the downloader copies local and disk artifacts and enforces checksums when required', function () {
    $source = $this->sandbox->root . '/release.tgz';
    Files::write($source, 'archive');

    $downloader = new ArtifactDownloader(false, fn (string $disk, string $path) => $disk === 's3' && $path === 'releases/a.tgz' ? fopen($source, 'rb') : null);
    expect(file_get_contents($downloader->download(new Artifact('dist', 'file://' . $source), $this->sandbox->root . '/dl')))->toBe('archive');
    expect(file_get_contents($downloader->download(new Artifact('dist', 'disk://s3/releases/a.tgz', Checksum::sha256($source)), $this->sandbox->root . '/dl')))->toBe('archive');
    expect(fn () => $downloader->download(new Artifact('dist', 'relative/path.tgz'), $this->sandbox->root . '/dl'))->toThrow(RuntimeException::class, 'does not exist');

    $strict = new ArtifactDownloader(true);
    expect(fn () => $strict->download(new Artifact('dist', $source), $this->sandbox->root . '/dl'))->toThrow(RuntimeException::class, 'checksums are required');
});

test('output progress still maps composer, pnpm and build lines', function () {
    expect(OutputProgress::composerInstallOutputProgress('  - Downloading acme/widgets (1.0.0)'))->toBe(75);
    expect(OutputProgress::pnpmInstallOutputProgress('Progress: resolved 1200, reused 1200'))->toBe(60);
    expect(OutputProgress::pnpmBuildOutputProgress('Built project successfully. Stored in "dist/".'))->toBe(100);
    expect(OutputProgress::composerOutputFriendly("Problem 1\n - x"))->toBe('Unable to install due to dependency compatibility issues.');
});

test('served by the API, each engine points at its files under the API with its version in the URL', function () {
    $root     = $this->sandbox->root . '/runtime';
    $manifest = new RuntimeEngineManifest($root . '/runtime-engines.json');
    $manifest->put(['name' => '@fleetbase/pallet-engine', 'version' => '0.0.2', 'runtime' => ['routes' => 'routes.js']]);
    $manifest->put(['name' => 'plain-engine', 'version' => '1.0.0+build.1', 'runtime' => ['routes' => 'routes.js']]);
    Files::write($root . '/@fleetbase/pallet-engine/routes.js', 'define("x", [], function () {});');
    Files::write($root . '/@fleetbase/pallet-engine/assets/engine.css', 'body{}');
    Files::write($root . '/plain-engine/routes.js', '//');
    Files::write($root . '/secret.txt', 'outside any engine');

    $served = $manifest->toResponse('http://api.test/~registry/v1/engines/files/');
    expect(array_column($served['engines'], 'baseUrl', 'name'))->toBe([
        '@fleetbase/pallet-engine' => 'http://api.test/~registry/v1/engines/files/@fleetbase/pallet-engine/0.0.2/',
        'plain-engine'             => 'http://api.test/~registry/v1/engines/files/plain-engine/1.0.0%2Bbuild.1/',
    ]);
    expect($manifest->toResponse()['engines'][0]['baseUrl'])->toBe('/engines-dist/@fleetbase/pallet-engine/', 'the stored entry is unchanged');

    expect($manifest->servedFile($root, '@fleetbase/pallet-engine/0.0.2/routes.js'))->toBe(realpath($root . '/@fleetbase/pallet-engine/routes.js'))
        ->and($manifest->servedFile($root, '@fleetbase/pallet-engine/0.0.2/assets/engine.css'))->toBe(realpath($root . '/@fleetbase/pallet-engine/assets/engine.css'))
        ->and($manifest->servedFile($root, 'plain-engine/1.0.0%2Bbuild.1/routes.js'))->toBe(realpath($root . '/plain-engine/routes.js'))
        ->and($manifest->servedFile($root, '@fleetbase/pallet-engine/0.0.1/routes.js'))->toBeNull('another version')
        ->and($manifest->servedFile($root, '@acme/missing-engine/1.0.0/routes.js'))->toBeNull('not installed')
        ->and($manifest->servedFile($root, '@fleetbase/pallet-engine/0.0.2/../../secret.txt'))->toBeNull('leaves the folder')
        ->and($manifest->servedFile($root, '@fleetbase/pallet-engine/0.0.2/assets'))->toBeNull('a directory')
        ->and($manifest->servedFile($root, '@fleetbase/pallet-engine/0.0.2'))->toBeNull('no file');
});

test('this instance\'s settings are merged over the config an engine was built with', function () {
    $manifest = new RuntimeEngineManifest($this->sandbox->root . '/runtime/runtime-engines.json');
    $built    = ['modulePrefix' => '@acme/widgets-engine', 'analytics' => ['enabled' => true, 'key' => null, 'host' => 'https://a.test'], 'prices' => ['annual' => null, 'monthly' => null], 'locales' => ['en', 'fr']];
    $manifest->put(['name' => '@acme/widgets-engine', 'version' => '1.0.0', 'runtime' => ['routes' => 'routes.js', 'config' => $built]]);
    $manifest->put(['name' => '@acme/other-engine', 'version' => '1.0.0', 'runtime' => ['routes' => 'routes.js', 'config' => ['modulePrefix' => '@acme/other-engine']]]);
    $manifest->put(['name' => 'plain-engine', 'version' => '1.0.0', 'runtime' => ['routes' => 'routes.js']]);

    // As the environment variable gives it: one JSON object keyed by engine package.
    $settings = RuntimeEngineSettings::from((string) json_encode([
        '@acme/widgets-engine' => ['analytics' => ['key' => 'pk_123', 'enabled' => false], 'prices' => ['annual' => 'price_1'], 'locales' => ['de'], 'support' => ['chat' => 'app_1']],
        'plain-engine'         => ['feature' => true],
        '@acme/not-installed'  => ['x' => 1],
    ]));
    expect($settings->error)->toBeNull()
        ->and($settings->engines())->toBe(['@acme/widgets-engine', 'plain-engine', '@acme/not-installed']);

    $engines = array_column($manifest->toResponse('http://api.test/files', true, $settings)['engines'], null, 'name');
    expect($engines['@acme/widgets-engine']['config'])->toBe([
        'modulePrefix' => '@acme/widgets-engine',
        'analytics'    => ['enabled' => false, 'key' => 'pk_123', 'host' => 'https://a.test'],
        'prices'       => ['annual' => 'price_1', 'monthly' => null],
        'locales'      => ['de'],
        'support'      => ['chat' => 'app_1'],
    ], 'objects merge key by key, a list replaces')
        ->and($engines['@acme/widgets-engine'])->toMatchArray(['scope' => 'organization', 'baseUrl' => 'http://api.test/files/@acme/widgets-engine/1.0.0/'])
        ->and($engines['@acme/other-engine']['config'])->toBe(['modulePrefix' => '@acme/other-engine'], 'an engine with no settings is served as built')
        ->and($engines['plain-engine']['config'])->toBe(['feature' => true], 'an engine built without a config gets one')
        ->and(array_keys($engines))->toBe(['@acme/other-engine', '@acme/widgets-engine', 'plain-engine'], 'settings add no engine')
        ->and($manifest->get('@acme/widgets-engine')['config'])->toBe($built, 'the stored entry is unchanged')
        ->and($manifest->toResponse()['engines'][1]['config'])->toBe($built, 'and nothing changes without settings');
});

test('runtime engine settings are read from an array or JSON, and a bad value is reported, not served', function () {
    expect(RuntimeEngineSettings::from(null)->isEmpty())->toBeTrue()
        ->and(RuntimeEngineSettings::from('')->error)->toBeNull()
        ->and(RuntimeEngineSettings::from(['@acme/widgets-engine' => ['a' => ['b' => 1]]])->apply(['name' => '@acme/widgets-engine', 'config' => ['a' => ['c' => 2]]])['config'])->toBe(['a' => ['c' => 2, 'b' => 1]]);

    $notJson = RuntimeEngineSettings::from('{"@acme/widgets-engine": ');
    expect($notJson->isEmpty())->toBeTrue()
        ->and($notJson->error)->toContain('not valid JSON');

    expect(RuntimeEngineSettings::from('"a string"')->error)->toContain('JSON object keyed by engine package')
        ->and(RuntimeEngineSettings::from('[{"analytics": {}}]')->error)->toContain('JSON object keyed by engine package');

    // Entries that are not an engine with an object of settings are left out and named; the rest still apply.
    $mixed = RuntimeEngineSettings::from('{"@acme/widgets-engine": {"a": 1}, "Not A Package": {"a": 1}, "@acme/other-engine": "x", "plain-engine": [1, 2]}');
    expect($mixed->engines())->toBe(['@acme/widgets-engine'])
        ->and($mixed->error)->toContain('Not A Package, @acme/other-engine, plain-engine');

    // A scalar replaces an object and an object replaces a scalar; null is a value.
    expect(RuntimeEngineSettings::merge(['a' => ['b' => 1], 'c' => 'x', 'd' => 1], ['a' => 'off', 'c' => ['y' => 1], 'd' => null]))->toBe(['a' => 'off', 'c' => ['y' => 1], 'd' => null]);
});

test('without a runtime engines base URL the API serves the engines; with one the console does', function () {
    $served = InstallerConfig::fromArray(['console_path' => '/c', 'runtime_engines' => ['path' => '/data/runtime']]);
    expect($served->serveRuntimeEngines)->toBeTrue()
        ->and($served->runtimeEnginesPath)->toBe('/data/runtime');

    $console = InstallerConfig::fromArray(['console_path' => '/c', 'runtime_engines' => ['base_url' => '/engines-dist/']]);
    expect($console->serveRuntimeEngines)->toBeFalse()
        ->and($console->runtimeEnginesPath)->toBe('/c/dist/engines-dist')
        ->and($console->runtimeEnginesBaseUrl)->toBe('/engines-dist/');

    expect(InstallerConfig::fromArray(['console_path' => '/c'])->hostModulesFile())->toBe('/c/dist/host-modules.json')
        ->and(InstallerConfig::fromArray(['compat' => ['host_modules' => '/h.json']])->hostModulesFile())->toBe('/h.json');
});

test('the engine files URL is APP_URL plus the route unless the instance sets its own', function () {
    // Unset, or blank as an empty environment variable gives it: APP_URL plus the route, as before the setting.
    foreach ([[], ['files_url' => null], ['files_url' => ''], ['files_url' => '  '], ['files_url' => '/']] as $unset) {
        $config = InstallerConfig::fromArray(['runtime_engines' => $unset]);
        expect($config->runtimeEnginesFilesUrl)->toBeNull()
            ->and($config->servedFilesUrl('https://example.com'))->toBe('https://example.com/~registry/v1/engines/files')
            ->and($config->servedFilesUrl('https://example.com/'))->toBe('https://example.com/~registry/v1/engines/files')
            ->and($config->servedFilesUrl('http://localhost:8000', '/int/~registry/'))->toBe('http://localhost:8000/int/~registry/v1/engines/files')
            ->and($config->servedFilesUrl(''))->toBeNull('no APP_URL: the caller uses the request')
            ->and($config->servedFilesUrl(null))->toBeNull();
    }

    // An API under a path the proxy strips (https://example.com/api, APP_URL the site root): the setting wins.
    $prefixed = InstallerConfig::fromArray(['runtime_engines' => ['files_url' => 'https://example.com/api/~registry/v1/engines/files']]);
    expect($prefixed->serveRuntimeEngines)->toBeTrue('the API still serves the engines')
        ->and($prefixed->runtimeEnginesFilesUrl)->toBe('https://example.com/api/~registry/v1/engines/files')
        ->and($prefixed->servedFilesUrl('https://example.com'))->toBe('https://example.com/api/~registry/v1/engines/files')
        ->and($prefixed->servedFilesUrl(''))->toBe('https://example.com/api/~registry/v1/engines/files');

    // Trailing slashes and spaces are dropped, so an engine's baseUrl has exactly one slash at each joint.
    foreach (['https://example.com/api/~registry/v1/engines/files/', ' https://example.com/api/~registry/v1/engines/files// '] as $value) {
        expect(InstallerConfig::fromArray(['runtime_engines' => ['files_url' => $value]])->servedFilesUrl('https://example.com'))
            ->toBe('https://example.com/api/~registry/v1/engines/files');
    }

    // A path on the console's own origin is kept as it is.
    expect(InstallerConfig::fromArray(['runtime_engines' => ['files_url' => '/api/~registry/v1/engines/files/']])->servedFilesUrl('https://example.com'))
        ->toBe('/api/~registry/v1/engines/files');

    $manifest = new RuntimeEngineManifest($this->sandbox->root . '/runtime/runtime-engines.json');
    $manifest->put(['name' => '@acme/widgets-engine', 'version' => '1.2.0', 'runtime' => ['routes' => 'routes.js']]);
    expect($manifest->toResponse($prefixed->servedFilesUrl('https://example.com'))['engines'][0]['baseUrl'])
        ->toBe('https://example.com/api/~registry/v1/engines/files/@acme/widgets-engine/1.2.0/');

    // When the console serves the files (base_url), nothing is served from the API and the setting has no part.
    expect(InstallerConfig::fromArray(['runtime_engines' => ['base_url' => '/engines-dist/', 'files_url' => 'https://example.com/api/files']])->serveRuntimeEngines)->toBeFalse();
});

test('the runtime manifest endpoint builds the files URL from the instance\'s config', function () {
    $container = new Container();
    $container->instance('config', new Config(['app' => ['url' => 'https://example.com/'], 'registry-bridge' => ['api' => ['routing' => ['prefix' => '~registry']]]]));
    Container::setInstance($container);

    try {
        $container->instance(InstallerConfig::class, InstallerConfig::fromArray([]));
        expect(RuntimeEngineController::filesUrl())->toBe('https://example.com/~registry/v1/engines/files');

        $prefixed = InstallerConfig::fromArray(['runtime_engines' => ['files_url' => 'https://example.com/api/~registry/v1/engines/files/']]);
        $container->instance(InstallerConfig::class, $prefixed);
        expect(RuntimeEngineController::filesUrl())->toBe('https://example.com/api/~registry/v1/engines/files')
            ->and(RuntimeEngineController::filesUrl($prefixed))->toBe('https://example.com/api/~registry/v1/engines/files')
            ->and(RuntimeEngineController::filesUrl(InstallerConfig::fromArray([])))->toBe('https://example.com/~registry/v1/engines/files');
    } finally {
        Container::setInstance(null);
    }
});

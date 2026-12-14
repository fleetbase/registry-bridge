<?php

use Fleetbase\RegistryBridge\Support\Installer\Files;
use Fleetbase\RegistryBridge\Support\Installer\InstallerConfig;
use Fleetbase\RegistryBridge\Support\RegistryClient;
use Fleetbase\RegistryBridge\Support\RegistryConfig;
use Fleetbase\RegistryBridge\Support\ServiceCatalog;
use Fleetbase\RegistryBridge\Tests\Support\RegistryServiceFake;
use Illuminate\Http\Request;

function serviceListing(string $slug): array
{
    foreach (RegistryServiceFake::body('catalog-extensions')['data'] as $listing) {
        if ($listing['slug'] === $slug) {
            return $listing;
        }
    }

    throw new RuntimeException('No recorded listing ' . $slug);
}

function registeredState(): array
{
    return ServiceCatalog::buildState(
        RegistryServiceFake::body('instances-me-installed'),
        RegistryServiceFake::body('instances-me-updates'),
        [],
        true
    );
}

beforeEach(function () {
    $this->service = new RegistryServiceFake();
});

test('a listing maps into the RegistryExtension resource shape', function () {
    $mapped = ServiceCatalog::transform(RegistryServiceFake::body('catalog-extension'), [], RegistryServiceFake::SERVICE_URL);

    expect($mapped['id'])->toBe('ext_gzh4wgc9nr')
        ->and($mapped['uuid'])->toBe('ext_gzh4wgc9nr')
        ->and($mapped['public_id'])->toBe('ext_gzh4wgc9nr')
        ->and($mapped['slug'])->toBe('registry-demo-pro')
        ->and($mapped['description'])->toBe('Demo listing used to exercise the npm and Composer endpoints.')
        ->and($mapped['publisher_name'])->toBe('Registry Demo')
        ->and($mapped['category_name'])->toBe('Telematics')
        ->and($mapped['category_uuid'])->toBe('cat_3a9uznxr8s')
        ->and($mapped['current_bundle_version'])->toBe('1.0.0')
        ->and($mapped['meta']['latest_release']['id'])->toBe('rel_gjrc6mixp0')
        ->and($mapped['payment_required'])->toBeTrue()
        ->and($mapped['price'])->toBe(4900)
        ->and($mapped['currency'])->toBe('USD')
        ->and($mapped['languages'])->toBe(['en'])
        ->and($mapped['source'])->toBe('registry-service')
        ->and($mapped['meta']['package_names'])->toBe(['npm' => '@registry-demo/pro-engine', 'composer' => 'registry-demo/pro-api'])
        ->and($mapped['meta']['registry_host'])->toBe(RegistryServiceFake::SERVICE_URL)
        ->and($mapped['versions'])->toBe([['id' => 'rel_gjrc6mixp0', 'version' => '1.0.0', 'channel' => 'stable', 'published_at' => '2026-10-22T07:09:37.000000Z']])
        ->and($mapped['meta']['versions'])->toBe($mapped['versions']);
});

test('every recorded listing maps with the keys the console reads', function () {
    $keys = [
        'id', 'public_id', 'name', 'subtitle', 'icon_url', 'slug', 'status', 'tags', 'payment_required', 'price', 'sale_price',
        'on_sale', 'currency', 'category', 'category_name', 'publisher_name', 'current_bundle_version', 'is_installed',
        'is_purchased', 'is_author', 'is_installable', 'installed_version', 'latest_version', 'update_available', 'source', 'meta',
        'is_licensed', 'installs_count', 'updated_at',
    ];

    foreach (RegistryServiceFake::body('catalog-extensions')['data'] as $listing) {
        expect(array_keys(ServiceCatalog::transform($listing)))->toContain(...$keys);
    }

    // The detail adds what only it carries.
    expect(array_keys(ServiceCatalog::transform(RegistryServiceFake::body('catalog-extension'))))->toContain(...$keys, ...array_keys(ServiceCatalog::DETAIL_FIELDS));
});

test('a list entry sends nothing only the detail knows, so it cannot replace what the detail gave the console', function () {
    $detail = array_merge(RegistryServiceFake::body('catalog-extension'), [
        'promotional_text' => '<p>Two months free.</p>',
        'languages'        => ['en', 'fr'],
        'website_url'      => 'https://demo.test',
        'repo_url'         => 'https://github.com/registry-demo/pro',
        'support_url'      => 'https://demo.test/support',
        'privacy_url'      => 'https://demo.test/privacy',
        'tos_url'          => 'https://demo.test/terms',
        'copyright'        => '© Registry Demo',
        'screenshots'      => [['id' => 'file_1', 'url' => 'https://cdn.test/one.png', 'name' => 'one.png', 'mime' => 'image/png']],
    ]);
    $list   = RegistryServiceFake::body('catalog-extensions')['data'];

    $full = ServiceCatalog::transform($detail);
    expect($full['description'])->toBe('Demo listing used to exercise the npm and Composer endpoints.')
        ->and($full['promotional_text'])->toBe('<p>Two months free.</p>')
        ->and($full['languages'])->toBe(['en', 'fr'])
        ->and($full['primary_language'])->toBe('en')
        ->and($full['website_url'])->toBe('https://demo.test')
        ->and($full['repo_url'])->toBe('https://github.com/registry-demo/pro')
        ->and($full['support_url'])->toBe('https://demo.test/support')
        ->and($full['privacy_policy_url'])->toBe('https://demo.test/privacy')
        ->and($full['tos_url'])->toBe('https://demo.test/terms')
        ->and($full['copyright'])->toBe('© Registry Demo')
        ->and($full['screenshots'])->toHaveCount(1)
        ->and($full['screenshots'][0]['url'])->toBe('https://cdn.test/one.png')
        ->and($full['versions'])->toHaveCount(1)
        ->and($full['meta']['versions'])->toHaveCount(1);

    // The same listing as the catalog list sends it (it is in the recorded list too): none of those keys, at any value.
    $entry = ServiceCatalog::transform(serviceListing('registry-demo-pro'));
    expect($entry['id'])->toBe($full['id'])
        ->and(array_intersect(array_keys($entry), array_keys(ServiceCatalog::DETAIL_FIELDS)))->toBe([])
        ->and($entry['meta'])->not->toHaveKey('versions');

    foreach ($list as $listing) {
        $mapped = ServiceCatalog::transform($listing);

        expect(array_intersect(array_keys($listing), array_values(ServiceCatalog::DETAIL_FIELDS)))->toBe([])
            ->and(array_intersect(array_keys($mapped), array_keys(ServiceCatalog::DETAIL_FIELDS)))->toBe([])
            ->and($mapped['meta'])->not->toHaveKey('versions')
            ->and($mapped)->toHaveKey('subtitle');
    }

    // What the list does carry is still sent, and still replaces the record's value.
    expect($entry)->toHaveKeys(['name', 'subtitle', 'tags', 'highlights', 'setup_steps', 'adds_to', 'category', 'is_installed', 'latest_version', 'meta']);
});

test('a detail says so when a value only it knows is empty', function () {
    $detail = RegistryServiceFake::body('catalog-extension');

    $mapped = ServiceCatalog::transform([...$detail, 'description' => null, 'languages' => [], 'screenshots' => [], 'versions' => [], 'website_url' => null]);
    expect($mapped)->toHaveKey('description', null)
        ->and($mapped)->toHaveKey('languages', [])
        ->and($mapped)->toHaveKey('primary_language', null)
        ->and($mapped)->toHaveKey('screenshots', [])
        ->and($mapped)->toHaveKey('versions', [])
        ->and($mapped)->toHaveKey('website_url', null)
        ->and($mapped['meta'])->toHaveKey('versions', []);

    // Each key follows its own listing key: a detail without screenshots loaded still sends the rest.
    unset($detail['screenshots']);
    expect(ServiceCatalog::transform($detail))->not->toHaveKey('screenshots')
        ->toHaveKeys(['description', 'languages', 'versions']);
});

test('Installed and Purchased send list entries, which leave the detail fields alone', function () {
    $this->service
        ->on('GET', 'v1/catalog/extensions', 'catalog-extensions')
        ->on('GET', 'v1/instances/me', 'instances-me-installed')
        ->on('GET', 'v1/instances/me/updates', 'instances-me-updates');
    $client = RegistryClient::fromConfig(RegistryServiceFake::config());
    $config = RegistryServiceFake::config();

    // A catalog listing, and an install whose listing is gone (built from the local record).
    $installed = ServiceCatalog::installed($client, $config, [['extension_id' => 'ext_gone', 'slug' => 'gone', 'name' => 'Gone', 'npm_package' => '@acme/gone-engine', 'version' => '1.0.0']]);
    $purchased = ServiceCatalog::purchased($client, $config);
    expect($installed)->toHaveCount(2)
        ->and($purchased)->toHaveCount(1);

    foreach ([...$installed, ...$purchased] as $mapped) {
        expect(array_intersect(array_keys($mapped), array_keys(ServiceCatalog::DETAIL_FIELDS)))->toBe([])
            ->and($mapped['meta'])->not->toHaveKey('versions');
    }
});

test('install mode: runtime only for a prebuilt dist this console can load, otherwise a rebuild', function () {
    $dist    = ['sha256' => str_repeat('a', 64), 'built_against' => ['@fleetbase/ember-ui' => '0.4.6', '@fleetbase/ember-core' => '0.3.26']];
    $console = ['host_versions' => ['@fleetbase/ember-ui' => '0.4.9', '@fleetbase/ember-core' => '0.3.30'], 'built_in' => ['@fleetbase/ember-core']];

    expect(ServiceCatalog::installMode('@acme/a-engine', $dist, $console))->toBe('runtime')
        ->and(ServiceCatalog::installMode('@acme/a-engine', $dist, null))->toBe('runtime')
        ->and(ServiceCatalog::installMode(null, null, $console))->toBe('server')
        ->and(ServiceCatalog::installMode('@acme/a-engine', null, $console))->toBe('build')
        ->and(ServiceCatalog::installMode('@acme/a-engine', ['sha256' => ''], $console))->toBe('build')
        ->and(ServiceCatalog::installMode('@acme/a-engine', $dist, ['host_versions' => null, 'built_in' => []]))->toBe('build')
        ->and(ServiceCatalog::installMode('@acme/a-engine', $dist, [...$console, 'built_in' => ['@acme/a-engine']]))->toBe('build')
        ->and(ServiceCatalog::installMode('@acme/a-engine', $dist, [...$console, 'host_versions' => ['@fleetbase/ember-ui' => '0.5.0']]))->toBe('build');
});

test('the console state comes from its host-modules.json and package.json', function () {
    $root = sys_get_temp_dir() . '/registry-console-state-' . bin2hex(random_bytes(4));
    Files::write($root . '/package.json', json_encode(['dependencies' => ['@acme/built-engine' => '1.0.0'], 'devDependencies' => ['ember-source' => '5.4.0']]));
    $config = InstallerConfig::fromArray(['api_path' => $root . '/api', 'console_path' => $root, 'work_path' => $root . '/work']);

    // A console checkout (its package.json) on this host can be rebuilt by default, as on a source install
    expect(ServiceCatalog::consoleState($config))->toBe(['host_versions' => null, 'built_in' => ['@acme/built-engine', 'ember-source'], 'can_build' => true, 'console_version' => null, 'engines' => null]);

    Files::write($root . '/dist/host-modules.json', json_encode(['console' => '0.8.1', 'versions' => ['@fleetbase/ember-ui' => '0.4.6'], 'modules' => []]));
    expect(ServiceCatalog::consoleState($config)['host_versions'])->toBe(['@fleetbase/ember-ui' => '0.4.6'])
        ->and(ServiceCatalog::consoleState($config)['console_version'])->toBe('0.8.1')
        ->and(ServiceCatalog::consoleState($config)['engines'])->toBeNull();

    // The engines the console loads are in the extensions.json its build writes next to host-modules.json.
    Files::write($root . '/dist/extensions.json', json_encode([['name' => '@fleetbase/fleetops-engine', 'version' => '0.6.42', 'route' => 'fleet-ops'], ['name' => '@fleetbase/iam-engine', 'version' => '0.1.13', 'route' => 'iam']]));
    expect(ServiceCatalog::consoleState($config)['engines'])->toBe(['@fleetbase/fleetops-engine' => '0.6.42', '@fleetbase/iam-engine' => '0.1.13']);

    Files::delete($root);
});

test('a console in another container: its engines come from the extensions.json beside the configured host-modules.json', function () {
    $root = sys_get_temp_dir() . '/registry-console-state-' . bin2hex(random_bytes(4));
    Files::write($root . '/served/host-modules.json', json_encode(['console' => '0.9.2', 'versions' => ['@fleetbase/ember-ui' => '0.5.1', '@fleetbase/ember-core' => '0.4.2', 'ember-source' => '5.4.1'], 'modules' => []]));
    // No console checkout on this host, as in the API container.
    $config = InstallerConfig::fromArray(['api_path' => $root . '/api', 'console_path' => $root . '/no-console', 'work_path' => $root . '/work', 'compat' => ['host_modules' => $root . '/served/host-modules.json']]);

    // A console that says nothing about its engines: they are unknown, and a listing that builds on one is not blocked.
    $state = ServiceCatalog::consoleState($config);
    expect($state)->toMatchArray(['built_in' => [], 'console_version' => '0.9.2', 'engines' => null])
        ->and(ServiceCatalog::installedExtensions($state, ['@acme/installed-engine']))->toBeNull();

    // A free listing with ready-built console files, so nothing else stands in the way of the install.
    $listing                           = serviceListing('registry-demo-hello');
    $listing['latest_release']['dist'] = ['sha256' => str_repeat('c', 64), 'built_against' => ['@fleetbase/ember-ui' => '0.5.1', '@fleetbase/ember-core' => '0.4.2']];
    $verdict                           = function (array $extensions) use ($listing, $config) {
        $console = ServiceCatalog::consoleState($config);
        $state   = array_merge(ServiceCatalog::buildState([], [], [], true), ['console' => $console, 'versions' => ['console' => '0.9.2', 'extensions' => ServiceCatalog::installedExtensions($console)]]);

        return ServiceCatalog::transform([...$listing, 'compat' => ['console' => '>=0.9.0', 'extensions' => $extensions]], $state)['meta']['compatibility'];
    };

    expect($verdict(['@fleetbase/fleetops-engine' => '>=0.6.0']))->toMatchArray(['verdict' => 'ready', 'reason' => 'ok', 'missing' => []])
        ->and($verdict(['@fleetbase/fleetops-engine' => '>=0.6.0'])['requires']['extensions'][0])->toMatchArray(['installed' => null, 'fit' => 'unknown']);

    // With its extensions.json the range is checked against the real version.
    Files::write($root . '/served/extensions.json', json_encode([['name' => '@fleetbase/fleetops-engine', 'version' => '0.6.42', 'route' => 'fleet-ops']]));
    expect($verdict(['@fleetbase/fleetops-engine' => '>=0.6.0']))->toMatchArray(['verdict' => 'ready', 'reason' => 'ok'])
        ->and($verdict(['@fleetbase/fleetops-engine' => '>=0.6.0'])['requires']['extensions'][0])->toMatchArray(['installed' => '0.6.42', 'fit' => 'ok']);

    // Now a requirement the console does not meet is real, whether an older version or no such engine.
    expect($verdict(['@fleetbase/fleetops-engine' => '>=0.7.0']))->toMatchArray(['verdict' => 'needs_update', 'reason' => 'extension_too_old'])
        ->and($verdict(['@fleetbase/storefront-engine' => '>=0.4.0']))->toMatchArray(['verdict' => 'unavailable', 'reason' => 'missing_extension']);

    Files::delete($root);
});

test('where the console files are: beside a configured host-modules.json, else in the console build', function () {
    expect(InstallerConfig::fromArray(['console_path' => '/c'])->extensionsFile())->toBe('/c/dist/extensions.json')
        ->and(InstallerConfig::fromArray(['compat' => ['host_modules' => '/srv/console/host-modules.json']])->extensionsFile())->toBe('/srv/console/extensions.json')
        ->and(InstallerConfig::siblingUrl('http://console:4200/host-modules.json', 'extensions.json'))->toBe('http://console:4200/extensions.json')
        ->and(InstallerConfig::siblingUrl('https://app.example.com/console/host-modules.json?v=2#top', 'extensions.json'))->toBe('https://app.example.com/console/extensions.json')
        ->and(InstallerConfig::siblingUrl('http://console:4200', 'extensions.json'))->toBe('http://console:4200/extensions.json');
});

test('listings carry the install mode of the release an install or update would take', function () {
    $console = ['host_versions' => ['@fleetbase/ember-ui' => '0.4.6', '@fleetbase/ember-core' => '0.3.26'], 'built_in' => []];
    $dist    = ['sha256' => str_repeat('b', 64), 'built_against' => ['@fleetbase/ember-ui' => '0.4.6']];
    $listing = serviceListing('registry-demo-hello');

    expect(ServiceCatalog::transform($listing, ['console' => $console])['meta']['install_mode'])->toBe('build');

    $listing['latest_release']['dist'] = $dist;
    $mapped                            = ServiceCatalog::transform($listing, ['console' => $console]);
    expect($mapped['meta']['install_mode'])->toBe('runtime')
        ->and($mapped['meta']['uninstall_mode'])->toBe('runtime')
        ->and($mapped['meta']['latest_release']['dist'])->toBe($dist);

    // an installed extension: the update's release decides, and an engine built into the console uninstalls by rebuild
    $state            = registeredState();
    $state['console'] = [...$console, 'built_in' => [$listing['packages']['npm']]];
    $mapped           = ServiceCatalog::transform($listing, $state);
    expect($mapped['update_available'])->toBeTrue()
        ->and($mapped['meta']['install_mode'])->toBe('build')
        ->and($mapped['meta']['uninstall_mode'])->toBe('build');
});

test('a preinstalled image offers the extensions it carries and names the ones it lacks', function () {
    $listing = serviceListing('registry-demo-hello');
    // An API with no console beside it and no way to build one: what Fleetbase Cloud's API sees.
    $console = ['host_versions' => null, 'built_in' => [], 'can_build' => false, 'console_version' => null];
    $cloud   = [...ServiceCatalog::buildState([], [], [], true, RegistryConfig::KIND_CLOUD), 'console' => $console];

    // Installs are real here, and this one would need a console rebuild.
    expect(ServiceCatalog::transform($listing, $cloud)['meta']['install_blocked_code'])->toBe('needs_console_build');

    // Preinstalled, and the image has the extension: an install switches it on. A console rebuild is not asked for.
    $carried = ServiceCatalog::transform($listing, [...$cloud, 'preinstalled' => true, 'shipped_packages' => ['registry-demo/hello-api']]);
    expect($carried['is_installable'])->toBeTrue()
        ->and($carried['meta']['install_blocked_code'])->toBeNull()
        ->and($carried['meta']['compatibility']['verdict'])->toBe('ready');

    // Preinstalled, and the image lacks it: Fleetbase Cloud has not added it yet.
    $lacking = ServiceCatalog::transform($listing, [...$cloud, 'preinstalled' => true, 'shipped_packages' => []]);
    expect($lacking['is_installable'])->toBeFalse()
        ->and($lacking['meta']['install_blocked_code'])->toBe('not_on_cloud')
        ->and($lacking['meta']['install_blocked_reason'])->toBe("This extension hasn't been added to Fleetbase Cloud yet.")
        ->and($lacking['meta']['compatibility'])->toMatchArray(['verdict' => 'unavailable', 'reason' => 'not_on_cloud']);

    // The same on a self-hosted image built with its extensions.
    $selfHosted = [...ServiceCatalog::buildState([], [], [], true), 'console' => $console, 'preinstalled' => true, 'shipped_packages' => []];
    expect(ServiceCatalog::transform($listing, $selfHosted)['meta']['install_blocked_code'])->toBe('not_shipped');

    // A paid extension the image lacks is not offered for sale; one it carries is.
    $selling = [...ServiceCatalog::buildState([], [], [], true, RegistryConfig::KIND_CLOUD, true), 'console' => $console, 'preinstalled' => true];
    $pro     = serviceListing('registry-demo-pro');
    expect(ServiceCatalog::transform($pro, [...$selling, 'shipped_packages' => []])['meta'])->toMatchArray(['install_blocked_code' => 'not_on_cloud', 'purchase_available' => false])
        ->and(ServiceCatalog::transform($pro, [...$selling, 'shipped_packages' => ['registry-demo/pro-api']])['meta'])->toMatchArray(['install_blocked_code' => 'licence_required', 'purchase_available' => true]);

    // Already switched on: nothing to block.
    $installed = [...registeredState(), 'console' => $console, 'preinstalled' => true, 'shipped_packages' => []];
    expect(ServiceCatalog::transform($listing, $installed)['meta']['install_blocked_code'])->toBeNull();
});

test('an image carries an extension by its server package, or by its engine when it has none', function () {
    $console = ['host_versions' => null, 'built_in' => ['@acme/built-engine'], 'can_build' => false, 'console_version' => null];

    expect(ServiceCatalog::shipped(['npm' => '@acme/a-engine', 'composer' => 'acme/a-api'], $console, ['acme/a-api']))->toBeTrue()
        ->and(ServiceCatalog::shipped(['npm' => '@acme/a-engine', 'composer' => 'acme/a-api'], $console, ['acme/other-api']))->toBeFalse()
        // looked up for real: Composer knows what is installed, core's vendor and api/extensions alike
        ->and(ServiceCatalog::shipped(['npm' => null, 'composer' => 'illuminate/support'], $console))->toBeTrue()
        ->and(ServiceCatalog::shipped(['npm' => '@acme/a-engine', 'composer' => 'acme/not-installed-api'], $console))->toBeFalse()
        // an engine-only extension: built into the console
        ->and(ServiceCatalog::shipped(['npm' => '@acme/built-engine', 'composer' => null], $console))->toBeTrue()
        ->and(ServiceCatalog::shipped(['npm' => null, 'composer' => null], $console))->toBeFalse();
});

test('an installed free extension shows its update from the instance API', function () {
    $mapped = ServiceCatalog::transform(serviceListing('registry-demo-hello'), registeredState());

    expect($mapped['is_installed'])->toBeTrue()
        ->and($mapped['is_purchased'])->toBeFalse()
        ->and($mapped['is_installable'])->toBeTrue()
        ->and($mapped['installed_version'])->toBe('1.0.0')
        ->and($mapped['latest_version'])->toBe('1.1.0')
        ->and($mapped['update_available'])->toBeTrue()
        ->and($mapped['meta']['licence']['kind'])->toBe('free');
});

test('a paid licence held by the organization marks the extension purchased', function () {
    $mapped = ServiceCatalog::transform(serviceListing('registry-demo-pro'), registeredState());

    expect($mapped['is_purchased'])->toBeTrue()
        ->and($mapped['is_installed'])->toBeFalse()
        ->and($mapped['update_available'])->toBeFalse()
        ->and($mapped['is_installable'])->toBeTrue()
        ->and($mapped['meta']['install_blocked_reason'])->toBeNull();
});

test('a paid extension without a licence is listed but not installable', function () {
    $state             = ServiceCatalog::buildState(RegistryServiceFake::body('instances-me'), [], [], true);
    $state['licences'] = [];
    $state['access']   = [];
    $mapped            = ServiceCatalog::transform(serviceListing('registry-demo-pro'), $state);

    expect($mapped['is_purchased'])->toBeFalse()
        ->and($mapped['is_licensed'])->toBeFalse()
        ->and($mapped['payment_required'])->toBeTrue()
        ->and($mapped['is_installable'])->toBeFalse()
        ->and($mapped['meta']['install_blocked_reason'])->toContain('does not hold a licence');
});

test('an organization granted access to a paid listing may install it without buying it', function () {
    $listing = serviceListing('registry-demo-pro');
    $me      = ['licences' => [['extension' => ['id' => $listing['id']], 'kind' => 'grant', 'status' => 'active']]];
    $mapped  = ServiceCatalog::transform($listing, ServiceCatalog::buildState($me, [], [], true, checkout: true));

    expect($mapped['is_purchased'])->toBeFalse()
        ->and($mapped['is_licensed'])->toBeTrue()
        ->and($mapped['is_installable'])->toBeTrue()
        ->and($mapped['meta']['install_blocked_code'])->toBeNull()
        ->and($mapped['meta']['purchase_available'])->toBeFalse();

    // The same on a private listing
    $mapped = ServiceCatalog::transform(['visibility' => 'private'] + $listing, ServiceCatalog::buildState($me, [], [], true, checkout: true));
    expect($mapped['is_installable'])->toBeTrue();
});

test('a free licence counts on a public paid listing but not on a private one, and only while active', function () {
    $listing = serviceListing('registry-demo-pro');
    $state   = fn (string $kind, string $status) => ServiceCatalog::buildState(['licences' => [['extension' => ['id' => $listing['id']], 'kind' => $kind, 'status' => $status]]], [], [], true, checkout: true);

    expect(ServiceCatalog::transform($listing, $state('free', 'active'))['is_installable'])->toBeTrue()
        ->and(ServiceCatalog::transform(['visibility' => 'private'] + $listing, $state('free', 'active')))->toMatchArray(['is_licensed' => false, 'is_installable' => false])
        ->and(ServiceCatalog::transform($listing, $state('grant', 'revoked')))->toMatchArray(['is_licensed' => false, 'is_installable' => false])
        ->and(ServiceCatalog::transform($listing, $state('grant', 'revoked'))['meta']['install_blocked_code'])->toBe('licence_required');
});

test('hasAccess follows the Registry Service rule', function () {
    expect(ServiceCatalog::hasAccess([]))->toBeFalse()
        ->and(ServiceCatalog::hasAccess(['']))->toBeFalse()
        ->and(ServiceCatalog::hasAccess(['grant']))->toBeTrue()
        ->and(ServiceCatalog::hasAccess(['paid'], true))->toBeTrue()
        ->and(ServiceCatalog::hasAccess(['grant'], true))->toBeTrue()
        ->and(ServiceCatalog::hasAccess(['free']))->toBeTrue()
        ->and(ServiceCatalog::hasAccess(['free'], true))->toBeFalse();
});

test('an unregistered instance can browse but not install', function () {
    $mapped = ServiceCatalog::transform(serviceListing('registry-demo-hello'), ServiceCatalog::buildState());

    expect($mapped['is_installed'])->toBeFalse()
        ->and($mapped['is_installable'])->toBeFalse()
        ->and($mapped['meta']['install_blocked_reason'])->toBe('Register this instance with the registry service to install extensions.');
});

test('hosting that excludes the instance kind blocks the install', function () {
    $listing            = serviceListing('registry-demo-hello');
    $listing['hosting'] = 'cloud';

    expect(ServiceCatalog::transform($listing, registeredState())['meta']['install_blocked_reason'])->toBe('This extension is only available on Fleetbase Cloud.');
});

test('local install records mark an extension installed by package name or id', function () {
    $byPackage = ServiceCatalog::transform(serviceListing('registry-demo-pro'), ServiceCatalog::buildState([], [], ['registry-demo/pro-api'], true));
    $byId      = ServiceCatalog::transform(serviceListing('registry-demo-pro'), ServiceCatalog::buildState([], [], ['ext_gzh4wgc9nr'], true));

    expect($byPackage['is_installed'])->toBeTrue()
        ->and($byId['is_installed'])->toBeTrue()
        ->and($byPackage['update_available'])->toBeFalse();
});

test('categories map into the Category resource shape', function () {
    $this->service->on('GET', 'v1/catalog/categories', 'catalog-categories');

    $categories = ServiceCatalog::categories(RegistryClient::fromConfig(RegistryServiceFake::config()));

    expect($categories[0])->toMatchArray([
        'id'            => 'cat_3a9uznxr8s',
        'name'          => 'Telematics',
        'slug'          => 'telematics',
        'icon'          => 'satellite-dish',
        'for'           => 'extension_category',
        'core_category' => 1,
    ])->and($categories[0]['meta']['extensions_count'])->toBe(2);
});

test('Explore passes search and category to the service, lists every hosting, and decorates the page', function () {
    $this->service
        ->on('GET', 'v1/catalog/extensions', 'catalog-extensions')
        ->on('GET', 'v1/instances/me', 'instances-me-installed')
        ->on('GET', 'v1/instances/me/updates', 'instances-me-updates');
    $client = RegistryClient::fromConfig(RegistryServiceFake::config());

    $page = ServiceCatalog::query(Request::create('/registry-extensions', 'GET', ['explore' => 1, 'query' => 'demo', 'category' => 'cat_3a9uznxr8s', 'limit' => 10]), $client, RegistryServiceFake::config());

    $url = $this->service->requestsTo('GET', 'v1/catalog/extensions')[0]->url();
    expect($url)->toContain('q=demo')
        ->and($url)->toContain('category=cat_3a9uznxr8s')
        ->and($url)->not->toContain('hosting=')
        ->and($url)->toContain('limit=10')
        ->and($page->total())->toBe(2)
        ->and($page->items()[0]['is_installed'])->toBeTrue()
        ->and($page->items()[0]['update_available'])->toBeTrue()
        ->and($page->items()[1]['is_purchased'])->toBeTrue();
});

test('Explore still lists the catalog when the instance API is unreachable', function () {
    $this->service
        ->on('GET', 'v1/catalog/extensions', 'catalog-extensions')
        ->on('GET', 'v1/instances/me', 'instances-me-unauthenticated');
    $client = RegistryClient::fromConfig(RegistryServiceFake::config());

    $page = ServiceCatalog::query(Request::create('/registry-extensions', 'GET', ['explore' => 1]), $client, RegistryServiceFake::config());

    expect($page->items())->toHaveCount(2)
        ->and($page->items()[0]['is_installed'])->toBeFalse();
});

test('Installed joins the instance updates and local records with the catalog', function () {
    $this->service
        ->on('GET', 'v1/catalog/extensions', 'catalog-extensions')
        ->on('GET', 'v1/instances/me', 'instances-me-installed')
        ->on('GET', 'v1/instances/me/updates', 'instances-me-updates');
    $client = RegistryClient::fromConfig(RegistryServiceFake::config());

    $installed = ServiceCatalog::installed($client, RegistryServiceFake::config(), [
        ['extension_id' => 'ext_lx52k33erf', 'slug' => 'registry-demo-hello', 'npm_package' => '@registry-demo/hello-engine', 'version' => '1.0.0'],
        ['extension_id' => 'ext_gone', 'slug' => 'gone', 'name' => 'Removed Listing', 'npm_package' => '@acme/gone-engine', 'version' => '0.1.0'],
    ]);

    expect(array_column($installed, 'id'))->toBe(['ext_lx52k33erf', 'ext_gone'])
        ->and($installed[0]['name'])->toBe('Registry Demo Hello')
        ->and($installed[0]['update_available'])->toBeTrue()
        ->and($installed[1]['name'])->toBe('Removed Listing')
        ->and($installed[1]['is_installed'])->toBeTrue()
        ->and($installed[1]['status'])->toBe('unlisted')
        ->and($installed[1]['current_bundle_version'])->toBe('0.1.0');
});

test('Purchased leaves out free licences', function () {
    $this->service
        ->on('GET', 'v1/catalog/extensions', 'catalog-extensions')
        ->on('GET', 'v1/instances/me', 'instances-me-installed')
        ->on('GET', 'v1/instances/me/updates', 'instances-me-updates');

    $purchased = ServiceCatalog::purchased(RegistryClient::fromConfig(RegistryServiceFake::config()), RegistryServiceFake::config());

    expect(array_column($purchased, 'slug'))->toBe(['registry-demo-pro'])
        ->and($purchased[0]['is_purchased'])->toBeTrue();
});

test('Purchased keeps refunded and revoked paid licences with their state, without entitling installs', function () {
    $me                                  = RegistryServiceFake::body('instances-me-installed');
    $me['licences'][1]['status']         = 'revoked';
    $me['licences'][1]['revoked_reason'] = 'refunded';
    $me['licences'][]                    = ['id' => 'lic_gone', 'extension' => ['id' => 'ext_delisted', 'slug' => 'delisted-pro', 'name' => 'Delisted Pro'], 'kind' => 'paid', 'status' => 'revoked', 'revoked_reason' => 'disputed', 'max_activations' => 5, 'seats_used' => 1, 'created_at' => '2026-10-01T00:00:00Z'];
    $this->service
        ->on('GET', 'v1/catalog/extensions', 'catalog-extensions')
        ->respondWith('GET', 'v1/instances/me', 200, $me)
        ->on('GET', 'v1/instances/me/updates', 'instances-me-updates');

    $purchased = ServiceCatalog::purchased(RegistryClient::fromConfig(RegistryServiceFake::config()), RegistryServiceFake::config());
    $bySlug    = array_column($purchased, null, 'slug');

    expect(array_keys($bySlug))->toBe(['registry-demo-pro', 'delisted-pro'])
        ->and($bySlug['registry-demo-pro']['is_purchased'])->toBeFalse()
        ->and($bySlug['registry-demo-pro']['is_installable'])->toBeFalse()
        ->and($bySlug['registry-demo-pro']['meta']['install_blocked_code'])->toBe('licence_required')
        ->and($bySlug['registry-demo-pro']['meta']['licence_state'])->toBe('refunded')
        ->and($bySlug['registry-demo-pro']['meta']['licence']['revoked_reason'])->toBe('refunded')
        ->and($bySlug['delisted-pro']['meta']['licence_state'])->toBe('revoked')
        ->and($bySlug['delisted-pro']['is_purchased'])->toBeFalse();

    $state = ServiceCatalog::buildState($me, [], [], true);
    expect(ServiceCatalog::counts($state)['purchased'])->toBe(0);
});

test('an active paid licence wins over a revoked one for the same extension, in either order', function () {
    $active  = ['id' => 'lic_new', 'extension' => ['id' => 'ext_1'], 'kind' => 'paid', 'status' => 'active'];
    $revoked = ['id' => 'lic_old', 'extension' => ['id' => 'ext_1'], 'kind' => 'paid', 'status' => 'revoked', 'revoked_reason' => 'refunded'];
    $free    = ['id' => 'lic_free', 'extension' => ['id' => 'ext_1'], 'kind' => 'free', 'status' => 'active'];

    foreach ([[$revoked, $active], [$active, $revoked], [$free, $revoked, $active]] as $licences) {
        $state = ServiceCatalog::buildState(['licences' => $licences], [], [], true);
        expect($state['licences']['ext_1']['id'])->toBe('lic_new')
            ->and(ServiceCatalog::counts($state)['purchased'])->toBe(1);
    }

    expect(ServiceCatalog::buildState(['licences' => [$free, $revoked]], [], [], true)['licences']['ext_1']['id'])->toBe('lic_old');
});

test('licence states the console shows', function () {
    expect(ServiceCatalog::licenceState(null))->toBeNull()
        ->and(ServiceCatalog::licenceState(['kind' => 'paid', 'status' => 'active']))->toBe('active')
        ->and(ServiceCatalog::licenceState(['kind' => 'paid', 'status' => 'revoked', 'revoked_reason' => 'refunded']))->toBe('refunded')
        ->and(ServiceCatalog::licenceState(['kind' => 'paid', 'status' => 'revoked', 'revoked_reason' => 'staff']))->toBe('revoked')
        ->and(ServiceCatalog::licenceState(['kind' => 'paid', 'status' => 'revoked']))->toBe('revoked')
        ->and(ServiceCatalog::isPaidLicence(['kind' => 'paid', 'status' => 'revoked', 'revoked_reason' => 'refunded']))->toBeFalse();
});

test('the registry organization comes from the registration, not the console company', function () {
    $config = RegistryServiceFake::config(['instance' => ['id' => 'inst_1', 'organization' => ['id' => 'org_9sz9sh8ivz', 'slug' => 'registry-demo-buyer', 'name' => 'Registry Demo Buyer']]]);

    expect($config->organization())->toBe(['id' => 'org_9sz9sh8ivz', 'slug' => 'registry-demo-buyer', 'name' => 'Registry Demo Buyer'])
        ->and(RegistryServiceFake::config()->organization())->toBeNull()
        ->and(RegistryServiceFake::config(['instance' => ['organization' => ['name' => '']]])->organization())->toBeNull();
});

test('lookup resolves npm and Composer names, slugs and ids from the catalog', function () {
    $this->service->on('GET', 'v1/catalog/extensions', 'catalog-extensions');
    $client = RegistryClient::fromConfig(RegistryServiceFake::config());

    foreach (['@registry-demo/pro-engine', 'registry-demo/pro-api', 'registry-demo-pro', 'ext_gzh4wgc9nr'] as $name) {
        $resolved = ServiceCatalog::lookup($name, $client);
        expect($resolved['npm'])->toBe('@registry-demo/pro-engine')
            ->and($resolved['composer'])->toBe('registry-demo/pro-api')
            ->and($resolved['extension']['slug'])->toBe('registry-demo-pro');
    }

    $this->service->on('GET', 'v1/catalog/extensions/unknown', 'catalog-extension-not-found');
    expect(ServiceCatalog::lookup('@acme/unknown-engine', $client))->toBeNull()
        ->and(ServiceCatalog::lookup('unknown', $client))->toBeNull();
});

test('a listing carries featured, highlights, setup steps and the extensions it adds to', function () {
    $listing = array_merge(RegistryServiceFake::body('catalog-extension'), [
        'is_featured'         => true,
        'featured_at'         => '2026-11-24T05:37:31.000000Z',
        'highlights'          => ['Live vehicle positions', '  ', 'Trips and fuel'],
        'setup_steps'         => ['Open Settings', 'Paste your key'],
        'compat'              => ['console' => '>=0.7', 'extensions' => ['@fleetbase/fleetops-engine' => '>=0.6', '@acme/route-tools-engine' => '^1.0']],
        'requires_extensions' => [['package' => '@acme/route-tools-engine', 'range' => '^1.0', 'name' => 'Acme Routes', 'slug' => 'acme-routes']],
    ]);
    $state = array_merge(registeredState(), ['versions' => ['console' => '0.8.1', 'extensions' => ['@fleetbase/fleetops-engine' => '0.6.4']]]);

    $mapped = ServiceCatalog::transform($listing, $state);

    expect($mapped['is_featured'])->toBeTrue()
        ->and($mapped['featured_at'])->toBe('2026-11-24T05:37:31.000000Z')
        ->and($mapped['highlights'])->toBe(['Live vehicle positions', 'Trips and fuel'])
        ->and($mapped['setup_steps'])->toBe(['Open Settings', 'Paste your key'])
        ->and($mapped['adds_to'])->toBe([['package' => '@fleetbase/fleetops-engine', 'name' => 'Fleet-Ops'], ['package' => '@acme/route-tools-engine', 'name' => 'Acme Routes']])
        ->and($mapped['meta']['compatibility'])->toMatchArray(['verdict' => 'unavailable', 'reason' => 'missing_extension'])
        ->and($mapped['meta']['compatibility']['missing'])->toBe([['package' => '@acme/route-tools-engine', 'name' => 'Acme Routes', 'range' => '^1.0']]);

    // Without them: not featured, empty lists, adds to nothing.
    $plain = ServiceCatalog::transform(RegistryServiceFake::body('catalog-extension'));
    expect($plain['is_featured'])->toBeFalse()
        ->and($plain['featured_at'])->toBeNull()
        ->and($plain['highlights'])->toBe([])
        ->and($plain['setup_steps'])->toBe([])
        ->and($plain['adds_to'])->toBe([]);
});

test('Explore passes featured and the featured sort to the service', function () {
    expect(ServiceCatalog::catalogFilters(Request::create('/registry-extensions', 'GET', ['explore' => 1, 'query' => ' demo ', 'featured' => 'true', 'sort' => 'featured'])))
        ->toBe(['q' => 'demo', 'sort' => 'featured', 'featured' => '1'])
        ->and(ServiceCatalog::catalogFilters(Request::create('/registry-extensions', 'GET', ['featured' => '0', 'sort' => 'bogus'])))->toBe([])
        ->and(ServiceCatalog::sortFilter('Featured'))->toBe('featured');
});

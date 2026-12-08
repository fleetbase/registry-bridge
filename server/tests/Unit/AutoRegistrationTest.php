<?php

use Fleetbase\RegistryBridge\Console\Commands\AutoRegisterInstance;
use Fleetbase\RegistryBridge\Console\Commands\Initialize;
use Fleetbase\RegistryBridge\Exceptions\RegistryServiceException;
use Fleetbase\RegistryBridge\Providers\RegistryBridgeServiceProvider;
use Fleetbase\RegistryBridge\Support\AutoRegistration;
use Fleetbase\RegistryBridge\Support\InstanceRegistration;
use Fleetbase\RegistryBridge\Support\RegistryClient;
use Fleetbase\RegistryBridge\Support\RegistryConfig;
use Fleetbase\RegistryBridge\Support\RegistrySettings;
use Fleetbase\RegistryBridge\Support\ServiceCatalog;
use Fleetbase\RegistryBridge\Support\ServiceCheckout;
use Fleetbase\RegistryBridge\Tests\Support\RecordingInstanceRegistration;
use Fleetbase\RegistryBridge\Tests\Support\RegistryServiceFake;
use Fleetbase\RegistryBridge\Tests\Support\StoredRegistrySettings;
use Illuminate\Config\Repository as Config;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Events\Dispatcher as Events;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

const SELF_TOKEN    = 'flbi_self0000000000000000000000000000000000000';
const SELF_ROTATED  = 'flbi_self000000000000000000000000000000rotated';
const SELF_KEY      = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
const AUTO_PATH     = 'v1/instances/register/auto';
const OWNER_PATH    = 'v1/instances/me/owner';
const FIRST_ADMIN   = ['id' => 'user-1', 'email' => 'pat@acme-logistics.com', 'name' => 'Pat Admin', 'company' => 'Acme Logistics', 'created_at' => '2024-03-01T10:00:00+00:00', 'sequence' => 1];

/**
 * Boot the container the support classes need for a self-hosted instance, with the given registry settings (the
 * config file) and stored settings (the settings table).
 *
 * @param array<string, mixed> $registry
 * @param array<string, mixed> $stored
 */
function bootSelfHosted(RegistryServiceFake $service, array $registry = [], array $stored = []): Container
{
    $container = new class extends Container {
        public function runningUnitTests(): bool
        {
            return true;
        }
    };
    $container->instance('cache', $service->cache);
    $container->instance(Factory::class, $service->http);
    $container->instance('log', new Psr\Log\NullLogger());
    $container->instance('config', new Config([
        'app'             => ['name' => 'Acme Fleet', 'url' => 'https://fleet.example.test'],
        'registry-bridge' => ['registry' => array_merge(['service_url' => RegistryServiceFake::SERVICE_URL], $registry)],
    ]));
    $container->instance('encrypter', new class implements StringEncrypter {
        public function encryptString($value)
        {
            return 'enc:' . base64_encode(strrev($value));
        }

        public function decryptString($payload)
        {
            return strrev((string) base64_decode(substr($payload, 4)));
        }
    });
    // Writes land in the "settings table" the reader reads, as they do in the database
    $container->instance(InstanceRegistration::class, new class extends RecordingInstanceRegistration {
        protected static function configure(string $key, mixed $value): void
        {
            parent::configure($key, $value);
            StoredRegistrySettings::$stored[$key] = $value;
        }
    });
    $container->instance(RegistrySettings::class, new StoredRegistrySettings());
    StoredRegistrySettings::$stored = $stored;
    $service->cache->forget(RegistrySettings::CACHE_KEY);
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    return $container;
}

/**
 * Settings table rows for an instance that registered itself earlier.
 *
 * @param array<string, mixed> $instance
 * @param array<string, mixed> $state
 *
 * @return array<string, mixed>
 */
function storedSelfRegistration(array $instance = [], array $state = [], string $token = SELF_TOKEN): array
{
    return [
        InstanceRegistration::SETTING_SERVICE_URL    => RegistryServiceFake::SERVICE_URL,
        InstanceRegistration::SETTING_INSTANCE_TOKEN => 'enc:' . base64_encode(strrev($token)),
        InstanceRegistration::SETTING_INSTANCE       => array_merge(['id' => 'inst_self', 'kind' => 'self_hosted', 'service_url' => RegistryServiceFake::SERVICE_URL, 'linked' => false, 'owner_status' => 'none'], $instance),
        AutoRegistration::SETTING_KEY                => SELF_KEY,
        AutoRegistration::SETTING_STATE              => array_merge(['registered_at' => '2026-12-01T00:00:00+00:00', 'checked_at' => date(DATE_ATOM)], $state),
    ];
}

/**
 * Run an artisan command in the booted container.
 *
 * @return array{0: int, 1: string}
 */
function runSelfCommand(Container $container, Illuminate\Console\Command $command, array $input = []): array
{
    $app = new Artisan($container, new Events($container), 'test');
    $app->setAutoExit(false);
    $command->setLaravel($container);
    $app->add($command);
    $output = new BufferedOutput();

    return [$app->run(new ArrayInput(['command' => $command->getName(), ...$input]), $output), $output->fetch()];
}

/**
 * A schedule that needs no cache: its mutexes always grant.
 */
function selfSchedule(Container $container): Schedule
{
    $container->instance(Illuminate\Console\Scheduling\EventMutex::class, new class implements Illuminate\Console\Scheduling\EventMutex {
        public function create(Illuminate\Console\Scheduling\Event $event)
        {
            return true;
        }

        public function exists(Illuminate\Console\Scheduling\Event $event)
        {
            return false;
        }

        public function forget(Illuminate\Console\Scheduling\Event $event)
        {
        }
    });
    $container->instance(Illuminate\Console\Scheduling\SchedulingMutex::class, new class implements Illuminate\Console\Scheduling\SchedulingMutex {
        public function create(Illuminate\Console\Scheduling\Event $event, DateTimeInterface $time)
        {
            return true;
        }

        public function exists(Illuminate\Console\Scheduling\Event $event, DateTimeInterface $time)
        {
            return false;
        }
    });

    return new Schedule();
}

/** What the bridge remembers about registering itself, as last written. */
function autoState(): array
{
    return RecordingInstanceRegistration::$settings[AutoRegistration::SETTING_STATE] ?? [];
}

beforeEach(function () {
    $this->service                           = new RegistryServiceFake();
    RecordingInstanceRegistration::$settings = [];
    StoredRegistrySettings::$reads           = 0;
    RegistrySettings::flush();
    AutoRegistration::resolveAdminsUsing(fn () => [FIRST_ADMIN]);
});

afterEach(function () {
    AutoRegistration::resolveAdminsUsing(null);
    RegistrySettings::flush();
    Container::setInstance(null);
});

test('an instance registers itself with no code: its name, URL, versions and a key it generates, and stores the token', function () {
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');

    $result = AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY);

    [$request] = $this->service->requestsTo('POST', AUTO_PATH);
    $sent      = $request->data();
    $settings  = RecordingInstanceRegistration::$settings;

    expect($result['status'])->toBe(AutoRegistration::STATUS_REGISTERED)
        ->and($result['summary'])->toMatchArray(['kind' => 'self_hosted', 'linked' => false, 'owner_status' => 'none', 'token_hint' => 'flbi_…0000'])
        ->and($request->hasHeader('Authorization'))->toBeFalse()
        // Nothing about a person, and no token to replace: a deploy registers the instance, not its admin
        ->and(array_diff(array_keys($sent), ['api_version', 'console_version']))->toEqualCanonicalizing(['name', 'kind', 'host', 'instance_key'])
        ->and($sent)->toMatchArray(['name' => 'Acme Fleet', 'kind' => 'self_hosted', 'host' => 'https://fleet.example.test'])
        ->and(strlen($sent['instance_key']))->toBe(64)
        // The key is kept, the token is stored encrypted and applied to the running config
        ->and($settings[AutoRegistration::SETTING_KEY])->toBe($sent['instance_key'])
        ->and($settings[InstanceRegistration::SETTING_INSTANCE_TOKEN])->toBe('enc:' . base64_encode(strrev(SELF_TOKEN)))
        ->and(RegistryConfig::current()->instanceToken())->toBe(SELF_TOKEN)
        ->and(RegistryConfig::current()->isLinked())->toBeFalse()
        ->and(autoState())->toMatchArray(['trigger' => 'deploy', 'attempts' => 0, 'paused' => false])
        ->and(autoState())->not->toHaveKey('owner');
});

test('it sends nothing once registered, and keeps the same key and its token for the next registration', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration());
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto-rotated');

    // The scheduler and an admin opening Extensions: nothing to do, nothing sent
    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_SCHEDULE)['status'])->toBe(AutoRegistration::STATUS_CURRENT)
        ->and(AutoRegistration::due(AutoRegistration::TRIGGER_SCHEDULE))->toBeFalse()
        ->and($this->service->requests)->toBe([]);

    // A deploy checks the token; the service refuses it, so the instance registers again as itself
    $this->service->respondWith('GET', 'v1/instances/me', 401, ['errors' => ['Unauthenticated.']]);
    $result = AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY);

    [$request] = $this->service->requestsTo('POST', AUTO_PATH);
    expect($result['status'])->toBe(AutoRegistration::STATUS_ROTATED)
        ->and($request->data())->toMatchArray(['instance_key' => SELF_KEY, 'previous_token' => SELF_TOKEN])
        ->and(RecordingInstanceRegistration::$settings)->not->toHaveKey(AutoRegistration::SETTING_KEY)
        ->and(RegistryConfig::current()->instanceToken())->toBe(SELF_ROTATED);
});

test('a token the service cannot be asked about is kept', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration());
    $this->service->unreachable();

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY)['status'])->toBe(AutoRegistration::STATUS_CURRENT)
        ->and($this->service->requestsTo('POST', AUTO_PATH))->toBe([])
        ->and(RegistryConfig::current()->instanceToken())->toBe(SELF_TOKEN);
});

test('the scheduler checks the token of an instance that registered itself every few hours, not every run', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration([], ['checked_at' => date(DATE_ATOM, time() - 3600)]));
    $this->service->on('GET', 'v1/instances/me', 'instances-me-unlinked');

    AutoRegistration::ensure(AutoRegistration::TRIGGER_SCHEDULE);
    expect($this->service->requests)->toBe([]);

    bootSelfHosted($this->service, [], storedSelfRegistration([], ['checked_at' => date(DATE_ATOM, time() - 7 * 3600)]));
    AutoRegistration::ensure(AutoRegistration::TRIGGER_SCHEDULE);
    expect($this->service->requestsTo('GET', 'v1/instances/me'))->toHaveCount(1)
        ->and(strtotime(autoState()['checked_at']))->toBeGreaterThan(time() - 60);
});

test('an instance registered with a code is left alone: no request, whatever the trigger', function (string $trigger) {
    $stored = storedSelfRegistration(['linked' => true, 'owner_status' => 'confirmed']);
    unset($stored[AutoRegistration::SETTING_STATE], $stored[AutoRegistration::SETTING_KEY]);
    bootSelfHosted($this->service, [], $stored);

    expect(AutoRegistration::ensure($trigger)['status'])->toBe(AutoRegistration::STATUS_CURRENT)
        ->and(AutoRegistration::due($trigger))->toBeFalse()
        ->and($this->service->requests)->toBe([])
        ->and(RecordingInstanceRegistration::$settings)->toBe([]);
})->with([AutoRegistration::TRIGGER_DEPLOY, AutoRegistration::TRIGGER_SCHEDULE, AutoRegistration::TRIGGER_ADMIN, AutoRegistration::TRIGGER_ONBOARDING]);

test('the first admin is sent only when the mode allows it for the trigger', function (string $mode, string $trigger, bool $sent) {
    bootSelfHosted($this->service, ['auto_register' => ['owner' => $mode]]);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');

    $result = AutoRegistration::ensure($trigger);

    $data = $this->service->requestsTo('POST', AUTO_PATH)[0]->data();
    expect(AutoRegistration::ownerAllowed($trigger, $mode))->toBe($sent)
        ->and(array_key_exists('owner', $data))->toBe($sent)
        ->and(array_key_exists('organization_name', $data))->toBe($sent)
        ->and($result['owner'])->toBe($sent ? 'asked' : null)
        ->and(isset(autoState()['owner']['asked_at']))->toBe($sent);

    if ($sent) {
        expect($data['owner'])->toBe(['email' => FIRST_ADMIN['email'], 'name' => 'Pat Admin'])
            ->and($data['organization_name'])->toBe('Acme Logistics')
            ->and(autoState()['owner']['user'])->toBe('user-1');
    }
})->with([
    'always, deploy'       => ['always', 'deploy', true],
    'always, schedule'     => ['always', 'schedule', true],
    'admin, deploy'        => ['admin', 'deploy', false],
    'admin, schedule'      => ['admin', 'schedule', false],
    'admin, onboarding'    => ['admin', 'onboarding', true],
    'admin, admin opens'   => ['admin', 'admin', true],
    'admin, manual'        => ['admin', 'manual', true],
    'ask, onboarding'      => ['ask', 'onboarding', false],
    'ask, admin opens'     => ['ask', 'admin', false],
    'ask, manual'          => ['ask', 'manual', true],
    'unknown mode, deploy' => ['everyone', 'deploy', false],
    'unknown mode, admin'  => ['everyone', 'admin', true],
]);

test('the first admin is the earliest created admin with a usable address; the lowest id breaks a tie', function () {
    $admin = fn (array $row) => array_merge(['name' => null, 'company' => null], $row);

    expect(AutoRegistration::pickOwner([
        $admin(['id' => 'c', 'email' => 'third@acme-logistics.com', 'created_at' => '2024-05-01T00:00:00+00:00', 'sequence' => 9]),
        $admin(['id' => 'b', 'email' => 'second@acme-logistics.com', 'created_at' => '2024-03-01T00:00:00+00:00', 'sequence' => 7]),
        $admin(['id' => 'a', 'email' => 'first@acme-logistics.com', 'created_at' => '2024-03-01T00:00:00+00:00', 'sequence' => 4]),
    ])['id'])->toBe('a')
        // A placeholder, a malformed or a missing address is passed over for the next admin
        ->and(AutoRegistration::pickOwner([
            $admin(['id' => 'a', 'email' => 'admin@localhost', 'created_at' => '2024-01-01T00:00:00+00:00', 'sequence' => 1]),
            $admin(['id' => 'b', 'email' => 'admin@fleetbase.local', 'created_at' => '2024-01-02T00:00:00+00:00', 'sequence' => 2]),
            $admin(['id' => 'c', 'email' => 'admin@example.com', 'created_at' => '2024-01-03T00:00:00+00:00', 'sequence' => 3]),
            $admin(['id' => 'd', 'email' => 'not an address', 'created_at' => '2024-01-04T00:00:00+00:00', 'sequence' => 4]),
            $admin(['id' => 'e', 'email' => null, 'created_at' => '2024-01-05T00:00:00+00:00', 'sequence' => 5]),
            $admin(['id' => 'f', 'email' => ' real@acme-logistics.com ', 'name' => ' Pat ', 'created_at' => '2024-01-06T00:00:00+00:00', 'sequence' => 6]),
        ]))->toBe(['id' => 'f', 'email' => 'real@acme-logistics.com', 'name' => 'Pat', 'company' => null])
        ->and(AutoRegistration::pickOwner([]))->toBeNull()
        ->and(AutoRegistration::pickOwner([$admin(['id' => 'a', 'email' => 'admin@localhost'])]))->toBeNull();

    // Reading the admins fails (no users table yet): there is no first admin, and nothing throws
    AutoRegistration::resolveAdminsUsing(fn () => throw new RuntimeException('no table'));
    expect(AutoRegistration::firstAdmin())->toBeNull();
});

test('with no admin yet the instance registers without an owner, and onboarding names the first admin afterwards', function () {
    AutoRegistration::resolveAdminsUsing(fn () => []);
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner');

    // A fresh install: `registry:init` runs before anyone onboarded, even where every trigger may send the owner
    config(['registry-bridge.registry.auto_register.owner' => 'always']);
    $result = AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY);
    expect($result['status'])->toBe(AutoRegistration::STATUS_REGISTERED)
        ->and($result['owner'])->toBe('no_admin')
        ->and($this->service->requestsTo('POST', AUTO_PATH)[0]->data())->not->toHaveKey('owner')
        ->and($this->service->requestsTo('PUT', OWNER_PATH))->toBe([]);

    // Onboarding creates the first admin
    AutoRegistration::resolveAdminsUsing(fn () => [FIRST_ADMIN]);
    AutoRegistration::onAccountCreated((object) ['type' => 'admin']);

    [$request] = $this->service->requestsTo('PUT', OWNER_PATH);
    expect($request->data())->toBe(['email' => FIRST_ADMIN['email'], 'name' => 'Pat Admin', 'organization_name' => 'Acme Logistics'])
        ->and($request->header('Authorization'))->toBe(['Bearer ' . SELF_TOKEN])
        ->and($this->service->requestsTo('POST', AUTO_PATH))->toHaveCount(1)
        ->and(RegistryConfig::current()->ownerStatus())->toBe('pending')
        ->and(autoState()['owner']['user'])->toBe('user-1');
});

test('onboarding can say beforehand whether the first admin\'s details go to the registry', function (array $registry, array $stored, bool $registers, bool $sendsOwner) {
    bootSelfHosted($this->service, $registry, $stored);

    expect(AutoRegistration::notice())->toBe(['registers' => $registers, 'sends_owner' => $sendsOwner, 'service_url' => $registers ? RegistryServiceFake::SERVICE_URL : null])
        ->and($this->service->requests)->toBe([]);
})->with([
    'a fresh install'                => [[], [], true, true],
    'registered on boot, no owner'   => [[], storedSelfRegistration(), true, true],
    'mode always'                    => [['auto_register' => ['owner' => 'always']], [], true, true],
    'mode ask'                       => [['auto_register' => ['owner' => 'ask']], [], true, false],
    'the owner was already asked'    => [[], storedSelfRegistration([], ['owner' => ['asked_at' => '2026-12-01T00:00:00+00:00']]), true, false],
    'the owner already confirmed'    => [[], storedSelfRegistration(['linked' => true, 'owner_status' => 'confirmed']), true, false],
    'turned off'                     => [['auto_register' => ['enabled' => false]], [], false, false],
    'paused by an admin'             => [[], [AutoRegistration::SETTING_STATE => ['paused' => true]], false, false],
    'Fleetbase Cloud'                => [['instance_kind' => 'cloud'], [], false, false],
]);

test('a later sign-up that is not an admin starts nothing', function () {
    bootSelfHosted($this->service);

    AutoRegistration::onAccountCreated((object) ['type' => 'user']);
    AutoRegistration::onAccountCreated(null);

    expect($this->service->requests)->toBe([]);
});

test('the owner is asked for once by itself; after that only an admin sends the link again', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration());
    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner');

    expect(AutoRegistration::due(AutoRegistration::TRIGGER_ADMIN))->toBeTrue()
        ->and(AutoRegistration::due(AutoRegistration::TRIGGER_SCHEDULE))->toBeFalse();

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_ADMIN)['owner'])->toBe('asked');
    expect(AutoRegistration::due(AutoRegistration::TRIGGER_ADMIN))->toBeFalse();
    AutoRegistration::ensure(AutoRegistration::TRIGGER_ADMIN);
    AutoRegistration::ensure(AutoRegistration::TRIGGER_ONBOARDING);
    expect($this->service->requestsTo('PUT', OWNER_PATH))->toHaveCount(1);

    // "Send confirmation link" in Registry config: the first admin again, or an address the admin typed
    expect(AutoRegistration::askOwner()['status'])->toBe('asked')
        ->and(AutoRegistration::askOwner(null, 'owner@acme-logistics.com', 'Sam Owner')['status'])->toBe('asked');
    $requests = $this->service->requestsTo('PUT', OWNER_PATH);
    expect($requests)->toHaveCount(3)
        ->and($requests[2]->data())->toBe(['email' => 'owner@acme-logistics.com', 'name' => 'Sam Owner']);
});

test('a new instance asks its owner even when an earlier registration already had', function () {
    // The token is gone (the service URL changed, an admin registered again): what was asked before was another instance's
    bootSelfHosted($this->service, [], [
        AutoRegistration::SETTING_KEY   => SELF_KEY,
        AutoRegistration::SETTING_STATE => ['registered_at' => '2026-11-01T00:00:00+00:00', 'owner' => ['asked_at' => '2026-11-01T00:00:00+00:00', 'user' => 'user-1']],
    ]);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner');

    // A deploy registers it without the owner, and forgets the earlier request
    AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY);
    expect(autoState())->not->toHaveKey('owner')
        ->and(AutoRegistration::due(AutoRegistration::TRIGGER_ADMIN))->toBeTrue();

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_ADMIN)['owner'])->toBe('asked')
        ->and($this->service->requestsTo('PUT', OWNER_PATH))->toHaveCount(1);
});

test('asking for the owner reports what the service answered and never throws', function () {
    bootSelfHosted($this->service);
    expect(AutoRegistration::askOwner()['status'])->toBe('not_registered');

    bootSelfHosted($this->service, [], storedSelfRegistration());
    AutoRegistration::resolveAdminsUsing(fn () => []);
    expect(AutoRegistration::askOwner()['status'])->toBe('no_admin')
        ->and($this->service->requests)->toBe([]);
    AutoRegistration::resolveAdminsUsing(fn () => [FIRST_ADMIN]);

    // The instance already has an owner: what is stored is corrected
    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner-linked');
    expect(AutoRegistration::askOwner()['status'])->toBe('linked')
        ->and(RegistryConfig::current()->isLinked())->toBeTrue()
        ->and(RegistryConfig::current()->ownerStatus())->toBe('confirmed');

    // Too many emails asked for: no automatic retry for a day
    bootSelfHosted($this->service, [], storedSelfRegistration());
    $this->service->respondWith('PUT', OWNER_PATH, 429, ['errors' => ['Too many confirmation emails were asked for today. Try again tomorrow.'], 'code' => 'too_many_owner_requests']);
    expect(AutoRegistration::askOwner())->toBe(['status' => 'limited', 'message' => 'Too many confirmation emails were asked for today. Try again tomorrow.'])
        ->and(strtotime(autoState()['owner']['retry_after']))->toBeGreaterThan(time() + 23 * 3600)
        ->and(AutoRegistration::due(AutoRegistration::TRIGGER_ADMIN))->toBeFalse();

    bootSelfHosted($this->service, [], storedSelfRegistration());
    $this->service->unreachable();
    expect(AutoRegistration::askOwner()['status'])->toBe('unavailable')
        ->and(AutoRegistration::due(AutoRegistration::TRIGGER_ADMIN))->toBeFalse()
        ->and(AutoRegistration::ensure(AutoRegistration::TRIGGER_ADMIN)['owner'])->toBeNull();
});

test('an address the service will not take never keeps the instance from registering', function () {
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto-validation', 'instances-register-auto');

    $result = AutoRegistration::ensure(AutoRegistration::TRIGGER_ONBOARDING);

    $requests = $this->service->requestsTo('POST', AUTO_PATH);
    expect($result['status'])->toBe(AutoRegistration::STATUS_REGISTERED)
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]->data())->toHaveKey('owner')
        ->and($requests[1]->data())->not->toHaveKey('owner')
        ->and($requests[1]->data())->not->toHaveKey('organization_name')
        ->and($requests[1]->data()['instance_key'])->toBe($requests[0]->data()['instance_key']);
});

test('a service that cannot be reached is tried again later, with a growing wait', function () {
    bootSelfHosted($this->service);
    $this->service->unreachable();

    $first = AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY);
    expect($first['status'])->toBe(AutoRegistration::STATUS_UNAVAILABLE)
        ->and(autoState()['attempts'])->toBe(1)
        ->and(strtotime(autoState()['retry_after']) - time())->toBeGreaterThan(4 * 60)->toBeLessThanOrEqual(5 * 60)
        ->and(RegistryConfig::current()->isRegistered())->toBeFalse();

    // Inside the wait nothing is sent, by any automatic trigger
    $this->service->unreachable(false);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    foreach ([AutoRegistration::TRIGGER_SCHEDULE, AutoRegistration::TRIGGER_ADMIN, AutoRegistration::TRIGGER_DEPLOY, AutoRegistration::TRIGGER_ONBOARDING] as $trigger) {
        expect(AutoRegistration::ensure($trigger)['status'])->toBe(AutoRegistration::STATUS_WAITING)
            ->and(AutoRegistration::due($trigger))->toBeFalse();
    }
    expect($this->service->requests)->toHaveCount(1);

    // Each failure waits longer, up to six hours
    $this->service->unreachable();
    foreach ([2 => 15, 3 => 60, 4 => 180, 5 => 360, 6 => 360] as $attempt => $minutes) {
        // The wait is over
        StoredRegistrySettings::$stored[AutoRegistration::SETTING_STATE]['retry_after'] = date(DATE_ATOM, time() - 1);
        config(['registry-bridge.registry.auto_registration' => StoredRegistrySettings::$stored[AutoRegistration::SETTING_STATE]]);
        AutoRegistration::ensure(AutoRegistration::TRIGGER_SCHEDULE);
        expect(autoState()['attempts'])->toBe($attempt)
            ->and(strtotime(autoState()['retry_after']) - time())->toBeGreaterThan(($minutes - 1) * 60)->toBeLessThanOrEqual($minutes * 60);
    }

    // An admin pressing the button, or --force, tries now; success clears the wait
    $this->service->unreachable(false);
    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_MANUAL)['status'])->toBe(AutoRegistration::STATUS_REGISTERED)
        ->and(autoState())->toMatchArray(['attempts' => 0])
        ->and(autoState())->not->toHaveKey('retry_after')
        ->and(autoState())->not->toHaveKey('last_error');
});

test('a server error or a rate limit counts as unreachable', function (int $status) {
    bootSelfHosted($this->service);
    $this->service->respondWith('POST', AUTO_PATH, $status, ['errors' => ['Try later.']]);

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY)['status'])->toBe(AutoRegistration::STATUS_UNAVAILABLE)
        ->and(autoState()['attempts'])->toBe(1)
        ->and(autoState())->not->toHaveKey('refusal');
})->with([429, 500, 503]);

test('a refusal waits a day and says why', function (string $fixture, string $code, string $message) {
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, $fixture);

    $result = AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY);

    expect($result['status'])->toBe(AutoRegistration::STATUS_REFUSED)
        ->and($result['message'])->toContain($message)
        ->and(autoState()['refusal'])->toBe($code)
        ->and(strtotime(autoState()['retry_after']) - time())->toBeGreaterThan(23 * 3600)
        ->and(AutoRegistration::describe())->toMatchArray(['enabled' => true, 'refusal' => $code, 'paused' => false])
        ->and(AutoRegistration::ensure(AutoRegistration::TRIGGER_SCHEDULE)['status'])->toBe(AutoRegistration::STATUS_WAITING)
        ->and($this->service->requestsTo('POST', AUTO_PATH))->toHaveCount(1);
})->with([
    'the service has it turned off' => ['instances-register-auto-disabled', 'auto_register_disabled', 'does not let instances register themselves'],
    'the instance was revoked'      => ['instances-register-auto-revoked', 'instance_revoked', 'was revoked on the registry'],
]);

test('a service without the endpoint is a refusal too', function () {
    bootSelfHosted($this->service);
    $this->service->respondWith('POST', AUTO_PATH, 404, ['errors' => ['Not found.']]);

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY)['status'])->toBe(AutoRegistration::STATUS_REFUSED)
        ->and(autoState()['refusal'])->toBe('not_supported');
});

test('it can be turned off, and never runs on Fleetbase Cloud or without a service', function (array $registry, string $reason) {
    $container = bootSelfHosted($this->service, $registry);

    expect(RegistryConfig::current()->autoRegister())->toBeFalse()
        ->and(AutoRegistration::due())->toBeFalse()
        ->and(AutoRegistration::ensure(AutoRegistration::TRIGGER_MANUAL, true))->toMatchArray(['status' => AutoRegistration::STATUS_DISABLED])
        ->and(AutoRegistration::ensure()['message'])->toContain($reason)
        ->and(runSelfCommand($container, new AutoRegisterInstance(), ['--force' => true, '--owner' => true])[0])->toBe(0);

    AutoRegistration::onAccountCreated((object) ['type' => 'admin']);

    $schedule = selfSchedule($container);
    RegistryBridgeServiceProvider::scheduleAutoRegistration($schedule);
    $due = array_filter($schedule->events(), fn ($event) => $event->filtersPass($container));

    expect($this->service->requests)->toBe([])
        ->and(RecordingInstanceRegistration::$settings)->toBe([])
        ->and($due)->toBe([]);
})->with([
    'REGISTRY_AUTO_REGISTER=false'       => [['auto_register' => ['enabled' => false]], 'REGISTRY_AUTO_REGISTER=false'],
    'the string false'                   => [['auto_register' => ['enabled' => 'false']], 'REGISTRY_AUTO_REGISTER=false'],
    'Fleetbase Cloud'                    => [['cloud' => ['auto_register' => true, 'platform_secret' => 'secret-secret-secret-secret-secret']], 'Fleetbase Cloud'],
    'Fleetbase Cloud without its secret' => [['cloud' => ['auto_register' => true, 'platform_secret' => '']], 'Fleetbase Cloud'],
    'a cloud instance kind'              => [['instance_kind' => 'cloud'], 'Fleetbase Cloud'],
    'no service URL'                     => [['service_url' => ''], 'No Registry Service URL'],
]);

test('an admin who unregisters pauses it until an admin registers again', function () {
    bootSelfHosted($this->service, [], [AutoRegistration::SETTING_KEY => SELF_KEY]);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');

    AutoRegistration::pause();

    foreach ([AutoRegistration::TRIGGER_DEPLOY, AutoRegistration::TRIGGER_SCHEDULE, AutoRegistration::TRIGGER_ADMIN, AutoRegistration::TRIGGER_ONBOARDING] as $trigger) {
        expect(AutoRegistration::ensure($trigger)['status'])->toBe(AutoRegistration::STATUS_PAUSED)
            ->and(AutoRegistration::due($trigger))->toBeFalse();
    }
    expect($this->service->requests)->toBe([])
        ->and(AutoRegistration::describe()['paused'])->toBeTrue();

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_MANUAL)['status'])->toBe(AutoRegistration::STATUS_REGISTERED)
        ->and($this->service->requestsTo('POST', AUTO_PATH)[0]->data()['instance_key'])->toBe(SELF_KEY)
        ->and(AutoRegistration::describe()['paused'])->toBeFalse();
});

test('only one process registers at a time: the others give way', function () {
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    $lock = $this->service->cache->getStore()->lock(AutoRegistration::LOCK, 60);
    $lock->get();

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY)['status'])->toBe(AutoRegistration::STATUS_BUSY)
        ->and($this->service->requests)->toBe([]);

    $lock->release();
    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY)['status'])->toBe(AutoRegistration::STATUS_REGISTERED);
});

test('a process that waited for the lock uses the token another one stored', function () {
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    $this->service->http->fake();

    // The settings table gains a registration between the first look and the lock
    $settings = new class extends StoredRegistrySettings {
        protected function query(): ?array
        {
            return static::$reads++ === 0 ? [] : storedSelfRegistration();
        }
    };
    Container::getInstance()->instance(RegistrySettings::class, $settings);

    expect(AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY)['status'])->toBe(AutoRegistration::STATUS_CURRENT)
        ->and($this->service->requests)->toBe([])
        ->and(RegistryConfig::current()->instanceToken())->toBe(SELF_TOKEN);
});

test('attempt never throws: a failure is the result', function () {
    bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    Container::getInstance()->instance(InstanceRegistration::class, new class extends RecordingInstanceRegistration {
        protected static function configure(string $key, mixed $value): void
        {
            throw new RuntimeException('SQLSTATE[42S02]: settings table not found');
        }
    });

    expect(fn () => AutoRegistration::ensure(AutoRegistration::TRIGGER_DEPLOY))->toThrow(RuntimeException::class);

    $result = AutoRegistration::attempt(AutoRegistration::TRIGGER_DEPLOY);
    expect($result['status'])->toBe(AutoRegistration::STATUS_FAILED)
        ->and($result['message'])->toContain('settings table not found');
});

test('registry:init registers a self-hosted instance on boot and never fails it', function () {
    $container = bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');

    [$code, $output] = runSelfCommand($container, new Initialize());
    expect($code)->toBe(0)->and($output)->toContain('Registered Acme Fleet')->and($output)->not->toContain(SELF_TOKEN);

    // The deploy script runs it on every boot: an unreachable service is a warning, exit 0
    $container = bootSelfHosted($this->service);
    $this->service->unreachable();
    [$code, $output] = runSelfCommand($container, new Initialize());
    expect($code)->toBe(0)->and($output)->toContain('could not be reached')->and($output)->toContain('registry:auto-register');

    $container       = bootSelfHosted($this->service, ['auto_register' => ['enabled' => false]]);
    [$code, $output] = runSelfCommand($container, new Initialize());
    expect($code)->toBe(0)->and($output)->toContain('Nothing to initialize');
});

test('registry:auto-register reports the result without the token; --force and --owner are the manual run', function () {
    $container = bootSelfHosted($this->service);
    $this->service->on('POST', AUTO_PATH, 'instances-register-auto');
    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner');

    [$code, $output] = runSelfCommand($container, new AutoRegisterInstance(), ['--json' => true]);
    $json            = json_decode($output, true);
    expect($code)->toBe(0)
        ->and($json['status'])->toBe('registered')
        ->and($json['owner'])->toBeNull()
        ->and($json['summary']['token_hint'])->toBe('flbi_…0000')
        ->and($output)->not->toContain(SELF_TOKEN)->not->toContain(FIRST_ADMIN['email'])
        ->and($this->service->requestsTo('POST', AUTO_PATH)[0]->data())->not->toHaveKey('owner');

    // --owner asks the service to email the first admin, whatever the mode
    config(['registry-bridge.registry.auto_register.owner' => 'ask']);
    [$code, $output] = runSelfCommand($container, new AutoRegisterInstance(), ['--owner' => true, '--json' => true]);
    expect($code)->toBe(0)
        ->and(json_decode($output, true)['owner'])->toBe('asked')
        ->and($output)->not->toContain(FIRST_ADMIN['email'])
        ->and($this->service->requestsTo('PUT', OWNER_PATH))->toHaveCount(1);

    // A failure is exit 1 for the scheduler's log; --force skips the wait
    $container = bootSelfHosted($this->service);
    $this->service->unreachable();
    expect(runSelfCommand($container, new AutoRegisterInstance())[0])->toBe(1)
        ->and(runSelfCommand($container, new AutoRegisterInstance())[1])->toContain('The last attempt failed');
    $this->service->unreachable(false);
    expect(runSelfCommand($container, new AutoRegisterInstance(), ['--force' => true])[1])->toContain('Registered Acme Fleet');
});

test('the scheduler runs registry:auto-register beside registry:auto-update', function () {
    $container = bootSelfHosted($this->service, ['auto_register' => ['schedule' => '7 * * * *']]);

    $schedule = selfSchedule($container);
    RegistryBridgeServiceProvider::scheduleAutoRegistration($schedule);

    expect($schedule->events())->toHaveCount(1)
        ->and($schedule->events()[0]->command)->toContain('registry:auto-register')
        ->and($schedule->events()[0]->expression)->toBe('7 * * * *')
        ->and($schedule->events()[0]->withoutOverlapping)->toBeTrue()
        ->and($schedule->events()[0]->onOneServer)->toBeTrue()
        ->and($schedule->events()[0]->filtersPass($container))->toBeTrue();

    config(['registry-bridge.registry.auto_register.enabled' => false]);
    $schedule = selfSchedule($container);
    RegistryBridgeServiceProvider::scheduleAutoRegistration($schedule);
    expect($schedule->events())->toBe([]);
});

test('an unlinked instance installs free extensions and cannot buy until its owner confirmed', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration());
    $config = RegistryConfig::current();

    expect($config->isRegistered())->toBeTrue()
        ->and($config->isLinked())->toBeFalse()
        ->and($config->ownerStatus())->toBe('none')
        ->and($config->checkoutEnabled())->toBeFalse()
        ->and(ServiceCheckout::available($config))->toBeFalse()
        ->and(ServiceCatalog::installBlock(true, 'both', 'self_hosted', false, false, ['@acme/free'], '1.0.0', false, false))->toBeNull()
        ->and(ServiceCatalog::installBlock(true, 'both', 'self_hosted', true, false, ['@acme/paid'], '1.0.0', false, false))->toBe(['code' => 'licence_required', 'reason' => ServiceCatalog::OWNER_UNCONFIRMED_REASON])
        // A licence it already holds still installs
        ->and(ServiceCatalog::installBlock(true, 'both', 'self_hosted', true, true, ['@acme/paid'], '1.0.0', false, false))->toBeNull();

    expect(fn () => ServiceCheckout::start(RegistryClient::fromConfig($config), $config, 'acme-paid', 'https://fleet.example.test/return'))
        ->toThrow(RegistryServiceException::class, 'confirmed registry account')
        ->and($this->service->requests)->toBe([]);

    // An instance registered with a code, and one whose service does not say, are linked
    expect((new RegistryConfig(['service_url' => 'https://r.test', 'instance_token' => 'flbi_x', 'instance' => ['id' => 'inst_1']]))->isLinked())->toBeTrue()
        ->and((new RegistryConfig(['service_url' => 'https://r.test', 'instance_token' => 'flbi_x', 'instance' => ['id' => 'inst_1']]))->ownerStatus())->toBe('confirmed')
        ->and((new RegistryConfig(['service_url' => 'https://r.test']))->ownerStatus())->toBeNull();
});

test('the owner confirming on the registry is seen the next time the catalog reads the instance', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration(['owner_status' => 'pending']));
    $this->service->on('GET', 'v1/instances/me', 'instances-me-owner-confirmed');
    $this->service->on('GET', 'v1/instances/me/updates', 'instances-me-updates-current');
    $config = RegistryConfig::current();

    $state = ServiceCatalog::state(RegistryClient::fromConfig($config), $config);

    expect($state['linked'])->toBeTrue()
        ->and($state['checkout'])->toBeTrue()
        ->and(RegistryConfig::current()->isLinked())->toBeTrue()
        ->and(RegistryConfig::current()->ownerStatus())->toBe('confirmed')
        ->and(RecordingInstanceRegistration::$settings[InstanceRegistration::SETTING_INSTANCE])->toMatchArray(['id' => 'inst_self', 'linked' => true, 'owner_status' => 'confirmed']);

    // Nothing is written when nothing changed
    RecordingInstanceRegistration::$settings = [];
    ServiceCatalog::state(RegistryClient::fromConfig(RegistryConfig::current()), RegistryConfig::current());
    expect(RecordingInstanceRegistration::$settings)->toBe([]);
});

test('a pending link that ran out shows as not asked again', function () {
    bootSelfHosted($this->service, [], storedSelfRegistration(['owner_status' => 'pending']));

    AutoRegistration::observe(['linked' => false, 'owner_status' => 'none']);
    expect(RegistryConfig::current()->ownerStatus())->toBe('none');

    // A service older than self-registration says nothing about it: nothing changes
    RecordingInstanceRegistration::$settings = [];
    AutoRegistration::observe(['id' => 'inst_self']);
    expect(RecordingInstanceRegistration::$settings)->toBe([]);
});

test('the client sends the owner request with the instance token and refuses a registration without a token', function () {
    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner');
    $this->service->respondWith('POST', AUTO_PATH, 201, ['instance' => ['id' => 'inst_1']]);
    $client = new RegistryClient(RegistryServiceFake::SERVICE_URL, SELF_TOKEN, RegistryServiceFake::config());

    expect($client->nameOwner('pat@acme-logistics.com'))->toBe('pending')
        ->and($this->service->requestsTo('PUT', OWNER_PATH)[0]->data())->toBe(['email' => 'pat@acme-logistics.com'])
        ->and(fn () => $client->registerSelf(['name' => 'x']))->toThrow(RegistryServiceException::class, 'did not return an instance token')
        ->and(fn () => (new RegistryClient(RegistryServiceFake::SERVICE_URL, null, RegistryServiceFake::config(['instance_token' => null])))->nameOwner('pat@acme-logistics.com'))->toThrow(RegistryServiceException::class);

    $this->service->on('PUT', OWNER_PATH, 'instances-me-owner-linked');
    try {
        $client->nameOwner('pat@acme-logistics.com');
    } catch (RegistryServiceException $e) {
        expect($e->status())->toBe(409)->and($e->serviceCode())->toBe('instance_linked');
    }
});

<?php

use Fleetbase\RegistryBridge\Auth\Schemas\RegistryBridge;
use Fleetbase\RegistryBridge\Http\Requests\AutoUpdatePolicyRequest;
use Fleetbase\RegistryBridge\Http\Requests\InstallExtensionRequest;
use Fleetbase\RegistryBridge\Http\Requests\PurchaseExtensionRequest;
use Fleetbase\RegistryBridge\Http\Requests\UninstallExtensionRequest;
use Fleetbase\RegistryBridge\Support\ExtensionPermissions;
use Illuminate\Support\Collection;

/**
 * A user as the check sees it: admin or not, and the permission names it holds (directly, by role or by policy).
 */
function permissionsUser(bool $admin, array $holds = []): object
{
    return new class($admin, $holds) {
        public function __construct(private bool $admin, private array $holds)
        {
        }

        public function isAdmin(): bool
        {
            return $this->admin;
        }

        public function hasPermissions(Collection $permissions): bool
        {
            return $permissions->contains(fn ($permission) => in_array($permission->name, $this->holds, true));
        }
    };
}

/**
 * Looks names up as if every permission of the schema existed.
 */
function permissionsLookup(): Closure
{
    return fn (array $names) => collect($names)->map(fn ($name) => (object) ['name' => $name]);
}

test('a user without the permission may not install, uninstall or buy', function () {
    $user = permissionsUser(false, ['registry-bridge see extension', 'registry-bridge list extension']);

    foreach (ExtensionPermissions::ACTIONS as $action) {
        expect(ExtensionPermissions::allows($user, $action, permissionsLookup()))->toBeFalse();
    }
});

test('each action needs its own permission', function () {
    $installer = permissionsUser(false, ['registry-bridge install extension']);

    expect(ExtensionPermissions::allows($installer, ExtensionPermissions::INSTALL, permissionsLookup()))->toBeTrue()
        ->and(ExtensionPermissions::allows($installer, ExtensionPermissions::UNINSTALL, permissionsLookup()))->toBeFalse()
        ->and(ExtensionPermissions::allows($installer, ExtensionPermissions::PURCHASE, permissionsLookup()))->toBeFalse()
        ->and(ExtensionPermissions::allows(permissionsUser(false, ['registry-bridge uninstall extension']), ExtensionPermissions::UNINSTALL, permissionsLookup()))->toBeTrue()
        ->and(ExtensionPermissions::allows(permissionsUser(false, ['registry-bridge purchase extension']), ExtensionPermissions::PURCHASE, permissionsLookup()))->toBeTrue();
});

test('the wildcards allow every action, like the core authorization guard', function () {
    foreach (['registry-bridge * extension', 'registry-bridge *'] as $wildcard) {
        foreach (ExtensionPermissions::ACTIONS as $action) {
            expect(ExtensionPermissions::allows(permissionsUser(false, [$wildcard]), $action, permissionsLookup()))->toBeTrue();
        }
    }
});

test('admins may do everything without a lookup', function () {
    $lookup = fn () => throw new RuntimeException('admins are not looked up');

    foreach (ExtensionPermissions::ACTIONS as $action) {
        expect(ExtensionPermissions::allows(permissionsUser(true), $action, $lookup))->toBeTrue();
    }
});

test('it fails closed: no user, no permission rows, or an error while checking', function () {
    $holder = permissionsUser(false, ['registry-bridge install extension']);

    expect(ExtensionPermissions::allows(null, ExtensionPermissions::INSTALL, permissionsLookup()))->toBeFalse()
        ->and(ExtensionPermissions::allows($holder, ExtensionPermissions::INSTALL, fn () => collect()))->toBeFalse()
        ->and(ExtensionPermissions::allows($holder, ExtensionPermissions::INSTALL, fn () => throw new RuntimeException('database down')))->toBeFalse()
        ->and(ExtensionPermissions::allows(new stdClass(), ExtensionPermissions::INSTALL, permissionsLookup()))->toBeFalse();
});

test('an unknown action is a programming error', function () {
    ExtensionPermissions::names('publish');
})->throws(InvalidArgumentException::class);

test('every request maps to a permission the schema defines', function () {
    $schema  = new RegistryBridge();
    $defined = collect($schema->resources)->firstWhere('name', 'extension')['actions'];

    $expected = [
        InstallExtensionRequest::class   => ExtensionPermissions::INSTALL,
        UninstallExtensionRequest::class => ExtensionPermissions::UNINSTALL,
        AutoUpdatePolicyRequest::class   => ExtensionPermissions::INSTALL,
        PurchaseExtensionRequest::class  => ExtensionPermissions::PURCHASE,
    ];

    foreach ($expected as $class => $action) {
        expect((new $class())->permissionAction())->toBe($action)
            ->and($defined)->toContain($action)
            ->and(collect($schema->policies)->firstWhere('name', 'ExtensionOperator')['permissions'])->toContain("{$action} extension")
            ->and(ExtensionPermissions::names($action)[0])->toBe($schema->name . " {$action} extension");
    }
});

test('the controllers take the guarded requests', function () {
    $parameter = fn (string $class, string $method) => (new ReflectionMethod($class, $method))->getParameters()[0]->getType()->getName();
    $installer = Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\ExtensionInstallerController::class;

    expect($parameter($installer, 'install'))->toBe(InstallExtensionRequest::class)
        ->and($parameter($installer, 'update'))->toBe(InstallExtensionRequest::class)
        ->and($parameter($installer, 'uninstall'))->toBe(UninstallExtensionRequest::class)
        ->and($parameter(Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\ServicePurchaseController::class, 'checkout'))->toBe(PurchaseExtensionRequest::class)
        ->and($parameter(Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\ServiceSubscriptionController::class, 'cancel'))->toBe(PurchaseExtensionRequest::class)
        ->and($parameter(Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\ServiceSubscriptionController::class, 'resume'))->toBe(PurchaseExtensionRequest::class)
        ->and($parameter(Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\ServiceSubscriptionController::class, 'portal'))->toBe(PurchaseExtensionRequest::class)
        ->and($parameter(Fleetbase\RegistryBridge\Http\Controllers\Internal\v1\RegistryExtensionController::class, 'autoUpdate'))->toBe(AutoUpdatePolicyRequest::class);
});

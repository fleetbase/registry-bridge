<?php

namespace Fleetbase\RegistryBridge\Support;

use Fleetbase\Models\Permission;
use Illuminate\Support\Collection;

/**
 * The server-side check for the Extensions module's actions: install (also update and the auto-update policy),
 * uninstall and purchase, as defined in `Auth\Schemas\RegistryBridge`.
 *
 * The bridge controllers have no resource name, so core-api's `AuthorizationGuard` resolves no permission for their
 * routes and lets every signed-in user through. The requests call this instead, with the same rule as the guard:
 * admins always pass; anyone else needs the action's permission, its `registry-bridge * extension` wildcard or
 * `registry-bridge *`. It fails closed: no user, no permission rows or an error while checking means no.
 */
class ExtensionPermissions
{
    public const INSTALL   = 'install';
    public const UNINSTALL = 'uninstall';
    public const PURCHASE  = 'purchase';

    public const ACTIONS = [self::INSTALL, self::UNINSTALL, self::PURCHASE];

    /**
     * The permission names that allow an action, most specific first.
     *
     * @return list<string>
     */
    public static function names(string $action): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException("Unknown extension action [{$action}].");
        }

        return ["registry-bridge {$action} extension", 'registry-bridge * extension', 'registry-bridge *'];
    }

    /**
     * Whether a user may perform an action.
     *
     * @param object|null                        $user    a `Fleetbase\Models\User` (`isAdmin()`, `hasPermissions()`)
     * @param callable(list<string>): mixed|null $resolve looks the permission names up (default: `Permission::findByNames`)
     */
    public static function allows(?object $user, string $action, ?callable $resolve = null): bool
    {
        $names = static::names($action);
        if ($user === null) {
            return false;
        }

        try {
            if (method_exists($user, 'isAdmin') && $user->isAdmin() === true) {
                return true;
            }

            $resolve ??= static fn (array $names) => Permission::findByNames($names);
            $permissions = $resolve($names);
            if (!$permissions instanceof Collection || $permissions->isEmpty()) {
                return false;
            }

            // Users proxy permission checks to their company membership through __call
            $check = [$user, 'hasPermissions'];

            return is_callable($check) && $check($permissions) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

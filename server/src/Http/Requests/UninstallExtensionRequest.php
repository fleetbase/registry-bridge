<?php

namespace Fleetbase\RegistryBridge\Http\Requests;

use Fleetbase\RegistryBridge\Support\ExtensionPermissions;

/**
 * Uninstall: needs `registry-bridge uninstall extension` (admins always pass).
 */
class UninstallExtensionRequest extends InstallExtensionRequest
{
    /**
     * The permission action this request needs (see `ExtensionPermissions`).
     */
    public function permissionAction(): string
    {
        return ExtensionPermissions::UNINSTALL;
    }
}

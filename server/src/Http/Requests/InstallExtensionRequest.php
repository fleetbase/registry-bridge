<?php

namespace Fleetbase\RegistryBridge\Http\Requests;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Fleetbase\RegistryBridge\Support\ExtensionPermissions;
use Fleetbase\Support\Auth;

/**
 * Install and update: needs `registry-bridge install extension` (admins always pass).
 */
class InstallExtensionRequest extends FleetbaseRequest
{
    /**
     * The permission action this request needs (see `ExtensionPermissions`).
     */
    public function permissionAction(): string
    {
        return ExtensionPermissions::INSTALL;
    }

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return (bool) session('company') && ExtensionPermissions::allows(Auth::getUserFromSession($this), $this->permissionAction());
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            // A local public id or a Registry Service id, slug or package name; the installer resolves it
            'extension' => ['required', 'string', 'max:255'],
            'version'   => ['nullable', 'string', 'max:64'],
        ];
    }
}

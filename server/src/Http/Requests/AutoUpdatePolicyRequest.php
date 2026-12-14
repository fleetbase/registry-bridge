<?php

namespace Fleetbase\RegistryBridge\Http\Requests;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Fleetbase\RegistryBridge\Support\AutoUpdate\UpdatePolicy;
use Fleetbase\RegistryBridge\Support\ExtensionPermissions;
use Fleetbase\Support\Auth;
use Illuminate\Validation\Rule;

/**
 * An extension's auto-update policy: it decides which updates install by themselves, so it needs
 * `registry-bridge install extension` like an update (admins always pass).
 */
class AutoUpdatePolicyRequest extends FleetbaseRequest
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
            'policy' => ['required', 'string', Rule::in(UpdatePolicy::ALL)],
        ];
    }
}

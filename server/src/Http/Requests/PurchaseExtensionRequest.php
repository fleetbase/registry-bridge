<?php

namespace Fleetbase\RegistryBridge\Http\Requests;

use Fleetbase\Http\Requests\FleetbaseRequest;
use Fleetbase\RegistryBridge\Support\ExtensionPermissions;
use Fleetbase\Support\Auth;

/**
 * Starting a checkout: needs `registry-bridge purchase extension` (admins always pass). The controller validates the
 * input itself, so its messages stay as they were.
 */
class PurchaseExtensionRequest extends FleetbaseRequest
{
    /**
     * The permission action this request needs (see `ExtensionPermissions`).
     */
    public function permissionAction(): string
    {
        return ExtensionPermissions::PURCHASE;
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
     * @return array<string, mixed>
     */
    public function rules()
    {
        return [];
    }
}

<?php

namespace Fleetbase\RegistryBridge\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\RegistryBridge\Exceptions\RegistryException;
use Fleetbase\RegistryBridge\Exceptions\RegistryMaintenanceException;
use Fleetbase\RegistryBridge\Exceptions\RegistryServiceException;
use Fleetbase\RegistryBridge\Http\Requests\PurchaseExtensionRequest;
use Fleetbase\RegistryBridge\Support\RegistryClient;
use Fleetbase\RegistryBridge\Support\RegistryConfig;
use Fleetbase\RegistryBridge\Support\RegistryMaintenance;

/**
 * Subscriptions of the instance's organization (on the cloud: the company's), through the Registry Service: stop a
 * renewal, undo that before the period ends, and open Stripe's portal for the card and invoices. Subscribing itself
 * is a checkout (`ServicePurchaseController`). The registry does not know which console user asks; the console
 * offers these to users who may buy extensions.
 */
class ServiceSubscriptionController extends Controller
{
    /**
     * Stop the renewal: the subscription, and the licence with it, ends with the paid period.
     *
     * @return \Illuminate\Http\JsonResponse the subscription as it stands now
     */
    public function cancel(PurchaseExtensionRequest $request, string $subscription)
    {
        return $this->change($subscription, 'cancel');
    }

    /**
     * Undo a pending cancellation, before the period ends.
     *
     * @return \Illuminate\Http\JsonResponse the subscription as it stands now
     */
    public function resume(PurchaseExtensionRequest $request, string $subscription)
    {
        return $this->change($subscription, 'resume');
    }

    /**
     * A Stripe customer portal session for the organization's card and invoices. `return_url` is where Stripe sends
     * the user back; like the checkout URLs it must be on the host this instance registered.
     *
     * @return \Illuminate\Http\JsonResponse `{url}`
     */
    public function portal(PurchaseExtensionRequest $request)
    {
        $returnUrl = trim((string) $request->input('return_url', ''));
        if ($returnUrl === '' || !preg_match('#^https?://#i', $returnUrl)) {
            return response()->error('A return URL is required.', 422);
        }

        return $this->call(fn (RegistryClient $client) => ['url' => $client->billingPortal($returnUrl)]);
    }

    protected function change(string $subscription, string $change)
    {
        return $this->call(fn (RegistryClient $client) => $client->changeSubscription($subscription, $change), true);
    }

    /**
     * Run a registry call for a registered, linked instance and answer with its result or the registry's refusal.
     */
    protected function call(\Closure $callback, bool $write = false)
    {
        $config = RegistryConfig::current();
        if (!$config->isRegistered()) {
            return response()->error('Register this instance with the registry service first.', 409);
        }

        if ($write) {
            try {
                RegistryMaintenance::guard($config);
            } catch (RegistryMaintenanceException $e) {
                return response()->error($e->getMessage(), 503, ['maintenance' => true]);
            }
        }

        try {
            return response()->json($callback(RegistryClient::fromConfig($config)));
        } catch (RegistryServiceException $e) {
            return response()->error($e->getMessage(), static::status($e));
        } catch (RegistryException $e) {
            return response()->error($e->getMessage(), 503);
        }
    }

    /**
     * HTTP status for a refusal: the service's own 4xx and 503 pass through (404 unknown subscription, 409 already
     * ended, 422 return URL off the instance's host), other failures are 502.
     */
    protected static function status(RegistryServiceException $e): int
    {
        $status = $e->status();

        return ($status >= 400 && $status < 500) || $status === 503 ? $status : 502;
    }
}

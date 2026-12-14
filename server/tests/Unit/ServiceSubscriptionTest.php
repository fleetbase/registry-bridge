<?php

use Fleetbase\RegistryBridge\Exceptions\RegistryServiceException;
use Fleetbase\RegistryBridge\Support\RegistryClient;
use Fleetbase\RegistryBridge\Support\ServiceCatalog;
use Fleetbase\RegistryBridge\Support\ServiceCheckout;
use Fleetbase\RegistryBridge\Tests\Support\RegistryServiceFake;

/*
 * Listings sold as subscriptions ("Subscriptions from a console" in the Registry Service's commerce docs): the plans
 * and trial on a listing, a subscription checkout, the licence a subscription keeps while it runs and loses when it
 * ends, and cancel, resume and the billing portal.
 */

const SUBSCRIPTION_CHECKOUT_PATH = 'v1/instances/me/purchases/checkout';

function subscriptionListing(array $price = []): array
{
    foreach (RegistryServiceFake::body('catalog-extensions')['data'] as $listing) {
        if ($listing['slug'] === 'registry-demo-pro') {
            $listing['price'] = array_merge([
                'model'            => 'subscription',
                'amount'           => 1900,
                'currency'         => 'USD',
                'on_sale'          => false,
                'sale_amount'      => null,
                'effective_amount' => 1900,
                'interval'         => 'month',
                'plans'            => [['interval' => 'month', 'amount' => 1900], ['interval' => 'year', 'amount' => 19000]],
                'trial_days'       => 14,
            ], $price);

            return $listing;
        }
    }

    throw new RuntimeException('No recorded listing registry-demo-pro');
}

/** The recorded instance state with the paid licence turned into a subscription's. */
function subscribedState(array $licence = [], array $subscription = []): array
{
    $me = RegistryServiceFake::body('instances-me-installed');
    foreach ($me['licences'] as $i => $held) {
        if (($held['extension']['slug'] ?? null) === 'registry-demo-pro') {
            $me['licences'][$i] = array_merge($held, [
                'subscription' => array_merge([
                    'id'                   => 'sub_test',
                    'status'               => 'active',
                    'interval'             => 'month',
                    'amount'               => 1900,
                    'currency'             => 'USD',
                    'cancel_at_period_end' => false,
                    'current_period_end'   => date(DATE_ATOM, time() + 20 * 86400),
                    'trial_ends_at'        => null,
                    'ended_at'             => null,
                ], $subscription),
            ], $licence);
        }
    }

    return ServiceCatalog::buildState($me, [], [], true, checkout: true);
}

beforeEach(function () {
    $this->service = new RegistryServiceFake();
    $this->config  = RegistryServiceFake::config();
    $this->client  = RegistryClient::fromConfig($this->config);
});

test('a subscription listing carries its plans, its trial and its billing interval', function () {
    $mapped = ServiceCatalog::transform(subscriptionListing(), subscribedState());

    expect($mapped)->toMatchArray([
        'payment_required' => true,
        'price'            => 1900,
        'price_model'      => 'subscription',
        'price_interval'   => 'month',
        'trial_days'       => 14,
        'plans'            => [['interval' => 'month', 'amount' => 1900], ['interval' => 'year', 'amount' => 19000]],
    ]);
});

test('one-time and free listings say so and carry no plans', function () {
    $paid = ServiceCatalog::transform(subscriptionListing(['model' => 'one_time', 'plans' => null, 'interval' => null, 'trial_days' => null]), []);
    $free = ServiceCatalog::transform(array_merge(subscriptionListing(['model' => 'free', 'amount' => 0]), ['is_paid' => false]), []);

    expect($paid)->toMatchArray(['price_model' => 'one_time', 'plans' => [], 'trial_days' => 0, 'price_interval' => null])
        ->and($free)->toMatchArray(['price_model' => 'free', 'plans' => [], 'payment_required' => false]);
});

test('a registry that sends only the first plan still gives one plan', function () {
    expect(ServiceCatalog::plans(['model' => 'subscription', 'amount' => 19000, 'interval' => 'year']))->toBe([['interval' => 'year', 'amount' => 19000]])
        ->and(ServiceCatalog::plans(['model' => 'one_time', 'amount' => 4900]))->toBe([]);
});

test('a running subscription licenses the extension, also while it is set to end', function (array $subscription) {
    $mapped = ServiceCatalog::transform(subscriptionListing(), subscribedState([], $subscription));

    expect($mapped['is_purchased'])->toBeTrue()
        ->and($mapped['is_subscribed'])->toBeTrue()
        ->and($mapped['is_installable'])->toBeTrue()
        ->and($mapped['meta']['licence_state'])->toBe('active')
        ->and($mapped['meta']['subscription']['id'])->toBe('sub_test');
})->with([
    'active'           => [[]],
    'in its trial'     => [['status' => 'trialing', 'trial_ends_at' => date(DATE_ATOM, time() + 7 * 86400)]],
    'ending at period' => [['cancel_at_period_end' => true]],
    'payment past due' => [['status' => 'past_due']],
]);

test('an ended subscription keeps its row in Purchased but licenses nothing', function () {
    $state  = subscribedState(['expires_at' => date(DATE_ATOM, time() - 3600)], ['status' => 'canceled', 'ended_at' => date(DATE_ATOM, time() - 4 * 86400)]);
    $mapped = ServiceCatalog::transform(subscriptionListing(), $state);

    expect($mapped['is_purchased'])->toBeFalse()
        ->and($mapped['is_licensed'])->toBeFalse()
        ->and($mapped['is_subscribed'])->toBeFalse()
        ->and($mapped['is_installable'])->toBeFalse()
        ->and($mapped['meta']['install_blocked_code'])->toBe('licence_required')
        ->and($mapped['meta']['licence_state'])->toBe('expired')
        ->and($mapped['meta']['purchase_available'])->toBeTrue()
        ->and(ServiceCatalog::counts($state)['purchased'] ?? null)->toBe(0);
});

test('a licence counts until its expiry, not after', function () {
    expect(ServiceCatalog::isActiveLicence(['status' => 'active', 'expires_at' => null]))->toBeTrue()
        ->and(ServiceCatalog::isActiveLicence(['status' => 'active', 'expires_at' => date(DATE_ATOM, time() + 60)]))->toBeTrue()
        ->and(ServiceCatalog::isActiveLicence(['status' => 'active', 'expires_at' => date(DATE_ATOM, time() - 60)]))->toBeFalse()
        ->and(ServiceCatalog::isActiveLicence(['status' => 'revoked', 'expires_at' => null]))->toBeFalse()
        ->and(ServiceCatalog::licenceState(['kind' => 'paid', 'status' => 'active', 'expires_at' => date(DATE_ATOM, time() - 60)]))->toBe('expired');
});

test('a checkout says this console supports subscriptions and sends the chosen plan', function () {
    $this->service->respondWith('POST', SUBSCRIPTION_CHECKOUT_PATH, 201, array_merge(RegistryServiceFake::body('purchases-handoff-open'), ['mode' => 'subscription', 'amount' => 19000]));

    $checkout = ServiceCheckout::start($this->client, $this->config, 'registry-demo-pro', 'https://fleet.example.test/extensions?purchase_return=1', null, null, 'year');

    expect($checkout)->toMatchArray(['mode' => 'subscription', 'amount' => 19000])
        ->and($this->service->requestsTo('POST', SUBSCRIPTION_CHECKOUT_PATH)[0]->data())->toMatchArray(['supports' => ['subscriptions'], 'interval' => 'year']);
});

test('a plan the registry does not know is left out, so it picks the listing\'s first', function () {
    $this->service->respondWith('POST', SUBSCRIPTION_CHECKOUT_PATH, 201, RegistryServiceFake::body('purchases-handoff-open'));

    $checkout = ServiceCheckout::start($this->client, $this->config, 'registry-demo-pro', 'https://fleet.example.test/extensions?purchase_return=1', null, null, 'week');

    expect($checkout['mode'])->toBe('payment')
        ->and($this->service->requestsTo('POST', SUBSCRIPTION_CHECKOUT_PATH)[0]->data())->not->toHaveKey('interval');
});

test('a completed subscription hand-off carries the subscription, with no purchase during a trial', function () {
    $body = array_merge(RegistryServiceFake::body('purchases-handoff-complete'), [
        'mode'         => 'subscription',
        'purchase'     => null,
        'subscription' => ['status' => 'trialing', 'interval' => 'month', 'amount' => 1900, 'trial_ends_at' => '2027-01-01T00:00:00Z', 'licence' => ['kind' => 'paid', 'max_activations' => 5]],
    ]);

    expect(ServiceCheckout::describe($body))->toMatchArray(['status' => 'completed', 'mode' => 'subscription', 'purchase' => null, 'receipt_url' => null])
        ->and(ServiceCheckout::describe($body)['subscription']['status'])->toBe('trialing')
        ->and(ServiceCheckout::describe(RegistryServiceFake::body('purchases-handoff-complete'))['mode'])->toBe('payment');
});

test('cancel and resume post to the registry and refresh the instance state', function (string $change) {
    $path = 'v1/instances/me/subscriptions/sub_test/' . $change;
    $this->service->respondWith('POST', $path, 200, ['id' => 'sub_test', 'status' => 'active', 'cancel_at_period_end' => $change === 'cancel']);

    $subscription = $this->client->changeSubscription('sub_test', $change);

    expect($subscription['cancel_at_period_end'])->toBe($change === 'cancel')
        ->and($this->service->requestsTo('POST', $path))->toHaveCount(1);
})->with(['cancel', 'resume']);

test('a subscription can only be cancelled or resumed', function () {
    $this->client->changeSubscription('sub_test', 'delete');
})->throws(InvalidArgumentException::class);

test('the registry refusing a change passes through with its status', function () {
    $this->service->respondWith('POST', 'v1/instances/me/subscriptions/sub_test/resume', 409, ['errors' => ['This subscription has already ended.']]);

    try {
        $this->client->changeSubscription('sub_test', 'resume');
        $this->fail('Expected a refusal');
    } catch (RegistryServiceException $e) {
        expect($e->status())->toBe(409)->and($e->getMessage())->toContain('already ended');
    }
});

test('the billing portal returns Stripe\'s URL and sends the return URL', function () {
    $this->service->respondWith('POST', 'v1/instances/me/billing/portal', 200, ['url' => 'https://billing.stripe.com/p/session/test']);

    expect($this->client->billingPortal('https://fleet.example.test/extensions/purchased'))->toBe('https://billing.stripe.com/p/session/test')
        ->and($this->service->requestsTo('POST', 'v1/instances/me/billing/portal')[0]->data())->toBe(['return_url' => 'https://fleet.example.test/extensions/purchased']);
});

test('a portal answer without a URL is an error', function () {
    $this->service->respondWith('POST', 'v1/instances/me/billing/portal', 200, []);

    $this->client->billingPortal('https://fleet.example.test/extensions/purchased');
})->throws(RegistryServiceException::class);

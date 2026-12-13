<?php

use Carbon\Carbon;
use Danestves\LaravelPolar\Enums\OrderStatus;
use Danestves\LaravelPolar\Enums\SubscriptionStatus;
use Danestves\LaravelPolar\Order;
use Danestves\LaravelPolar\Subscription;
use Danestves\LaravelPolar\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Relations\Relation;

beforeEach(function () {
    Relation::enforceMorphMap(['users' => User::class]);
});

function fakeSucceededCheckout(array $subscriptionMetadata, array $orderMetadata, array $checkoutMetadata = []): void
{
    fakePolar('v1/checkouts/checkout_123', polarFixture('Checkout', [
        'id' => 'checkout_123',
        'status' => 'succeeded',
        'subscription_id' => 'sub_123',
        'customer_metadata' => $checkoutMetadata,
    ]));

    fakePolar('v1/subscriptions/sub_123', polarFixture('Subscription', [
        'id' => 'sub_123',
        'status' => 'active',
        'customer' => ['metadata' => $subscriptionMetadata],
    ]));

    fakePolarList('v1/orders/?checkout_id=checkout_123', [
        polarFixture('Order', [
            'id' => 'order_123',
            'status' => 'paid',
            'product_id' => 'product_123',
            'customer' => ['metadata' => $orderMetadata],
        ]),
    ]);
}

it('syncs the subscription and order once across repeated redirects', function () {
    $user = User::factory()->create();
    $metadata = ['billable_type' => 'users', 'billable_id' => (string) $user->getKey()];
    fakeSucceededCheckout($metadata, $metadata);

    $synced = $user->syncCheckout('checkout_123');
    $subscription = $user->subscription();
    $order = $user->orders()->sole();

    expect($synced)->toBeTrue()
        ->and($user->subscribed())->toBeTrue()
        ->and($subscription->polar_id)->toBe('sub_123')
        ->and($subscription->status)->toBe(SubscriptionStatus::Active)
        ->and($order->polar_id)->toBe('order_123')
        ->and($order->status)->toBe(OrderStatus::Paid);

    $user->syncCheckout('checkout_123');

    expect(Subscription::query()->count())->toBe(1)
        ->and(Order::query()->count())->toBe(1);
});

it('ignores records belonging to another user even if the checkout names the caller', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $metadata = ['billable_type' => 'users', 'billable_id' => (string) $other->getKey()];
    fakeSucceededCheckout($metadata, $metadata, ['billable_type' => 'users', 'billable_id' => (string) $user->getKey()]);

    expect($user->syncCheckout('checkout_123'))->toBeFalse()
        ->and(Subscription::query()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('checks ownership independently when a record has no customer metadata', function (bool $ownsSubscription) {
    $user = User::factory()->create();
    $metadata = ['billable_type' => 'users', 'billable_id' => (string) $user->getKey()];
    fakeSucceededCheckout($ownsSubscription ? $metadata : [], $ownsSubscription ? [] : $metadata, $metadata);

    $user->syncCheckout('checkout_123');

    expect($user->subscribed())->toBe($ownsSubscription)
        ->and($user->orders()->exists())->toBe(! $ownsSubscription);
})->with(['missing order metadata' => true, 'missing subscription metadata' => false]);

it('reports nothing synced for an open checkout', function () {
    $user = User::factory()->create();
    fakePolar('v1/checkouts/checkout_open', polarFixture('Checkout', ['id' => 'checkout_open', 'status' => 'open']));
    fakePolarList('v1/orders/?checkout_id=checkout_open', []);

    expect($user->syncCheckout('checkout_open'))->toBeFalse()
        ->and(Subscription::query()->count())->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('recovers when a webhook inserts the same subscription first', function () {
    $user = User::factory()->create();
    $metadata = ['billable_type' => 'users', 'billable_id' => (string) $user->getKey()];
    fakeSucceededCheckout($metadata, $metadata);

    // Insert the same subscription right before our own insert, as a concurrent webhook would.
    // The test transaction's savepoint rollback discards it too, so the retry inserts afresh.
    $raced = false;
    Subscription::creating(function (Subscription $subscription) use ($user, &$raced) {
        if ($raced) {
            return;
        }

        $raced = true;
        Subscription::withoutEvents(fn() => Subscription::query()->create([
            'billable_id' => $user->getKey(),
            'billable_type' => 'users',
            'type' => 'default',
            'polar_id' => $subscription->polar_id,
            'status' => SubscriptionStatus::Incomplete,
            'product_id' => $subscription->product_id,
        ]));
    });

    $user->syncCheckout('checkout_123');

    expect(Subscription::query()->count())->toBe(1)
        ->and($user->subscription()->status)->toBe(SubscriptionStatus::Active);
});

it('does not roll back a newer local state with a never-modified snapshot', function () {
    $user = User::factory()->create();
    $metadata = ['billable_type' => 'users', 'billable_id' => (string) $user->getKey()];

    fakePolar('v1/checkouts/checkout_123', polarFixture('Checkout', ['id' => 'checkout_123', 'subscription_id' => 'sub_123']));
    fakePolar('v1/subscriptions/sub_123', polarFixture('Subscription', [
        'id' => 'sub_123',
        'status' => 'active',
        'created_at' => '2026-01-01T00:00:00Z',
        'modified_at' => null,
        'customer' => ['metadata' => $metadata],
    ]));
    fakePolarList('v1/orders/?checkout_id=checkout_123', []);

    $user->subscriptions()->create([
        'type' => 'default',
        'polar_id' => 'sub_123',
        'status' => SubscriptionStatus::Canceled,
        'product_id' => 'product_123',
        'polar_updated_at_us' => (int) Carbon::parse('2026-01-02T00:00:00Z')->getPreciseTimestamp(6),
    ]);

    $user->syncCheckout('checkout_123');

    expect(Subscription::query()->sole()->status)->toBe(SubscriptionStatus::Canceled);
});

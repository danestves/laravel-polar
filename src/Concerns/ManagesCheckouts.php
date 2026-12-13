<?php

namespace Danestves\LaravelPolar\Concerns;

use Danestves\LaravelPolar\Checkout;
use Danestves\LaravelPolar\Data\AddressInput;
use Danestves\LaravelPolar\Enums\CountryAlpha2;
use Danestves\LaravelPolar\Enums\PresentmentCurrency;
use Danestves\LaravelPolar\Exceptions\PolarApiError;
use Danestves\LaravelPolar\LaravelPolar;
use Danestves\LaravelPolar\Support\PolarRecords;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Support\Facades\Log;

trait ManagesCheckouts // @phpstan-ignore-line trait.unused - ManagesCheckouts is used in Billable trait
{
    /**
     * Create a new checkout instance to sell a product.
     *
     * @param  array<string>  $products
     * @param  array<string, string|int>|null  $options
     * @param  array<string, string|int|bool>|null  $customerMetadata
     * @param  array<string, string|int|bool>|null  $metadata
     */
    public function checkout(array $products, ?array $options = [], ?array $customerMetadata = [], ?array $metadata = []): Checkout
    {
        /** @var string|int $key */
        $key = $this->getKey();

        // We'll need a way to identify the user in any webhook we're catching so before
        // we make an API request we'll attach the authentication identifier to this
        // checkout so we can match it back to a user when handling Polar webhooks.
        $customerMetadata = [...($customerMetadata ?? []), 'billable_id' => (string) $key,
            'billable_type' => $this->getMorphClass()];

        $billingAddress = null;
        if (isset($options['country'])) {
            $countryCode = (string) $options['country'];
            $upperCode = strtoupper($countryCode);
            if ($upperCode === 'UK') {
                $upperCode = 'GB';
            }
            $country = CountryAlpha2::tryFrom($upperCode);
            if ($country === null) {
                Log::warning("Invalid country code '{$upperCode}' provided, defaulting to US");
                $country = CountryAlpha2::US;
            }

            $billingAddress = new AddressInput(
                country: $country,
                line1: isset($options['line1']) ? (string) $options['line1'] : null,
                line2: isset($options['line2']) ? (string) $options['line2'] : null,
                postalCode: isset($options['zip']) ? (string) $options['zip'] : null,
                city: isset($options['city']) ? (string) $options['city'] : null,
                state: isset($options['state']) ? (string) $options['state'] : null,
            );
        }

        $checkout = Checkout::make($products)
            ->withCustomerName((string) ($options['customer_name'] ?? $this->polarName() ?? ''))
            ->withCustomerEmail((string) ($options['customer_email'] ?? $this->polarEmail() ?? ''))
            ->withCustomerBillingAddress($billingAddress)
            ->withCustomerMetadata($customerMetadata)
            ->withMetadata($metadata);

        // Prefer the external id when we know it: Polar links the customer if it still exists
        // and creates one on confirm otherwise. Fall back to the stored id for older customers
        // that were created before external ids were persisted locally.
        $externalId = $this->customer?->external_id;

        if (is_string($externalId) && $externalId !== '') {
            $checkout->withCustomerExternalId($externalId);
        } elseif ($this->hasPolarCustomer()) {
            $checkout->withCustomerId((string) $this->customer->polar_id);
        } else {
            $checkout->withCustomerExternalId($this->polarExternalId());
        }

        if (isset($options['tax_id'])) {
            $checkout->withCustomerTaxId((string) $options['tax_id']);
        }

        if (isset($options['discount_id'])) {
            $checkout->withDiscountId((string) $options['discount_id']);
        }

        if (isset($options['amount']) && is_numeric($options['amount'])) {
            $checkout->withAmount((int) $options['amount']);
        }

        if (isset($options['currency'])) {
            $currency = PresentmentCurrency::tryFrom((string) $options['currency']);
            if ($currency !== null) {
                $checkout->withCurrency($currency);
            }
        }

        return $checkout;
    }

    /**
     * Sync the checkout's subscription and orders that belong to this billable.
     *
     * Returns whether any record was synced. The checkout itself is not returned because the
     * id usually comes from the query string and may belong to another customer.
     *
     * @throws PolarApiError
     */
    public function syncCheckout(string $checkoutId): bool
    {
        $checkout = LaravelPolar::getCheckoutSession($checkoutId);
        $synced = false;

        if ($checkout->subscriptionId !== null) {
            $subscription = LaravelPolar::getSubscription($checkout->subscriptionId);

            if ($this->ownsCheckoutRecord($subscription->customer->metadata)) {
                PolarRecords::syncSubscription($subscription, $this);
                $synced = true;
            }
        }

        foreach (LaravelPolar::listOrders(['checkout_id' => $checkout->id]) as $order) {
            if ($this->ownsCheckoutRecord($order->customer->metadata)) {
                PolarRecords::syncOrder($order, $this);
                $synced = true;
            }
        }

        return $synced;
    }

    /**
     * @param  array<string, mixed>  $customerMetadata
     */
    private function ownsCheckoutRecord(array $customerMetadata): bool
    {
        $billable = PolarRecords::billableFor($customerMetadata);

        try {
            return $billable !== null
                && $billable->getMorphClass() === $this->getMorphClass()
                && (string) $billable->getKey() === (string) $this->getKey();
        } catch (ClassMorphViolationException) {
            return false;
        }
    }

    /**
     * Create a new checkout instance to sell a product with a custom price.
     *
     * @param  array<string>  $products
     * @param  array<string, string|int>|null  $options
     * @param  array<string, string|int|bool>|null  $customerMetadata
     * @param  array<string, string|int|bool>|null  $metadata
     */
    public function charge(int $amount, array $products, ?array $options = [], ?array $customerMetadata = [], ?array $metadata = []): Checkout
    {
        return $this->checkout($products, [...($options ?? []), 'amount' => $amount], $customerMetadata, $metadata);
    }

    /**
     * Subscribe the customer to a new plan variant.
     *
     * @param  array<string, string|int>|null  $options
     * @param  array<string, string|int|bool>|null  $customerMetadata
     * @param  array<string, string|int|bool>|null  $metadata
     */
    public function subscribe(string $productId, string $type = "default", ?array $options = [], ?array $customerMetadata = [], ?array $metadata = []): Checkout
    {
        return $this->checkout([$productId], $options, [...($customerMetadata ?? []), 'subscription_type' => $type], $metadata);
    }
}

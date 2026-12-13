<?php

namespace Danestves\LaravelPolar\Support;

use Danestves\LaravelPolar\Data;
use Danestves\LaravelPolar\LaravelPolar;
use Danestves\LaravelPolar\Order;
use Danestves\LaravelPolar\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Eloquent\Relations\Relation;

final class PolarRecords
{
    /**
     * Resolve the local billable model from Polar's customer metadata.
     *
     * @param  array<string, mixed>  $customerMetadata
     */
    public static function billableFor(array $customerMetadata): ?Model
    {
        $id = $customerMetadata['billable_id'] ?? null;
        $type = $customerMetadata['billable_type'] ?? null;

        if ($id === null || ! is_string($type) || $type === '') {
            return null;
        }

        $class = Relation::getMorphedModel($type) ?? (class_exists($type) ? $type : null);

        if ($class === null || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        $model = $class::query()->find($id);

        return $model instanceof Model ? $model : null;
    }

    public static function syncOrder(Data\Order $order, Model $billable): Order
    {
        return self::write(LaravelPolar::$orderModel, fn(): Order => self::writeOrder($order, $billable));
    }

    public static function syncSubscription(Data\Subscription $subscription, Model $billable): Subscription
    {
        return self::write(LaravelPolar::$subscriptionModel, fn(): Subscription => self::writeSubscription($subscription, $billable));
    }

    /**
     * Webhooks for the same record can land at the same moment. Each attempt locks the row so
     * the stale check in sync() sees whatever a webhook already committed, and when a webhook
     * inserts the row first, the unique polar_id index rejects ours and one retry updates it.
     * Deadlocks between two concurrent syncs of a missing row are retried by transaction().
     *
     * @template TRecord
     *
     * @param  class-string<Model>  $modelClass
     * @param  \Closure(): TRecord  $write
     * @return TRecord
     */
    private static function write(string $modelClass, \Closure $write): mixed
    {
        $connection = (new $modelClass())->getConnection();

        try {
            return $connection->transaction($write, 3);
        } catch (UniqueConstraintViolationException) {
            return $connection->transaction($write, 3);
        }
    }

    private static function writeOrder(Data\Order $order, Model $billable): Order
    {
        $local = LaravelPolar::$orderModel::query()->lockForUpdate()->firstOrNew(['polar_id' => $order->id]);

        if (! $local->exists) {
            $local->fill(self::orderSeed($order, $billable));
        }

        $local->fill([
            'billable_id' => $billable->getKey(),
            'billable_type' => $billable->getMorphClass(),
        ]);

        $local->save();

        return $local->sync(self::orderAttributes($order));
    }

    private static function writeSubscription(Data\Subscription $subscription, Model $billable): Subscription
    {
        $local = LaravelPolar::$subscriptionModel::query()->lockForUpdate()->firstOrNew(['polar_id' => $subscription->id]);

        if (! $local->exists) {
            $metadata = $subscription->customer->metadata;
            $type = isset($metadata['subscription_type']) && is_string($metadata['subscription_type'])
                ? $metadata['subscription_type']
                : 'default';

            $local->fill(self::subscriptionSeed($subscription, $billable, $type));
        }

        $local->fill([
            'billable_id' => $billable->getKey(),
            'billable_type' => $billable->getMorphClass(),
        ]);

        $local->save();

        return $local->sync(self::subscriptionAttributes($subscription));
    }

    /**
     * Required attributes for a brand-new order row, before {@see Order::sync()}.
     *
     * @return array<string, mixed>
     */
    private static function orderSeed(Data\Order $order, Model $billable): array
    {
        return [
            'billable_id' => $billable->getKey(),
            'billable_type' => $billable->getMorphClass(),
            'status' => $order->status,
            'amount' => $order->netAmount,
            'tax_amount' => $order->taxAmount,
            'refunded_amount' => $order->refundedAmount,
            'refunded_tax_amount' => $order->refundedTaxAmount,
            'currency' => $order->currency,
            'billing_reason' => $order->billingReason->value,
            'customer_id' => $order->customerId,
            'product_id' => $order->productId,
            'ordered_at' => $order->createdAt,
        ];
    }

    /**
     * The snake_case shape {@see Order::sync()} expects.
     *
     * @return array<string, mixed>
     */
    private static function orderAttributes(Data\Order $order): array
    {
        return [
            'id' => $order->id,
            'status' => $order->status->value,
            'net_amount' => $order->netAmount,
            'tax_amount' => $order->taxAmount,
            'refunded_amount' => $order->refundedAmount,
            'refunded_tax_amount' => $order->refundedTaxAmount,
            'currency' => $order->currency,
            'billing_reason' => $order->billingReason->value,
            'customer_id' => $order->customerId,
            'product_id' => $order->productId,
            'created_at' => $order->createdAt,
            // Never-modified resources have no modified_at; created_at keeps the stale check active.
            'modified_at' => $order->modifiedAt ?? $order->createdAt,
        ];
    }

    /**
     * Required attributes for a brand-new subscription row, before {@see Subscription::sync()}.
     *
     * @return array<string, mixed>
     */
    private static function subscriptionSeed(Data\Subscription $subscription, Model $billable, string $type): array
    {
        return [
            'billable_id' => $billable->getKey(),
            'billable_type' => $billable->getMorphClass(),
            'type' => $type,
            'status' => $subscription->status,
            'product_id' => $subscription->productId,
            'discount_id' => $subscription->discountId,
            'current_period_start' => $subscription->currentPeriodStart,
            'current_period_end' => $subscription->currentPeriodEnd,
            'trial_ends_at' => $subscription->trialEnd,
            'cancel_at_period_end' => $subscription->cancelAtPeriodEnd,
            'canceled_at' => $subscription->canceledAt,
            'ends_at' => $subscription->endsAt ?? $subscription->endedAt,
            'pause_at_period_end' => $subscription->pauseAtPeriodEnd,
            'paused_at' => $subscription->pausedAt,
            'resumes_at' => $subscription->resumesAt,
            'started_at' => $subscription->startedAt,
            'past_due_at' => $subscription->pastDueAt,
            'polar_updated_at_us' => (int) ($subscription->modifiedAt ?? $subscription->createdAt)->getPreciseTimestamp(6),
        ];
    }

    /**
     * The snake_case shape {@see Subscription::sync()} expects.
     *
     * @return array<string, mixed>
     */
    private static function subscriptionAttributes(Data\Subscription $subscription): array
    {
        return [
            'status' => $subscription->status->value,
            'product_id' => $subscription->productId,
            'discount_id' => $subscription->discountId,
            'current_period_start' => $subscription->currentPeriodStart,
            'current_period_end' => $subscription->currentPeriodEnd,
            'trial_end' => $subscription->trialEnd,
            'cancel_at_period_end' => $subscription->cancelAtPeriodEnd,
            'canceled_at' => $subscription->canceledAt,
            'ends_at' => $subscription->endsAt ?? $subscription->endedAt,
            'pause_at_period_end' => $subscription->pauseAtPeriodEnd,
            'paused_at' => $subscription->pausedAt,
            'resumes_at' => $subscription->resumesAt,
            'started_at' => $subscription->startedAt,
            'past_due_at' => $subscription->pastDueAt,
            'modified_at' => $subscription->modifiedAt ?? $subscription->createdAt,
        ];
    }
}

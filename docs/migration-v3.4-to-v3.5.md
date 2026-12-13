# Migrating from v3.4 to v3.5

`v3.5` moves the package from Polar API version `2026-04` to `2026-10`. Polar removes `2026-04` in the first week of January 2027, so upgrade before then.

## 1. API version

Requests now send `Polar-Version: 2026-10`. If you pinned `POLAR_API_VERSION` in your `.env`, remove it or set it to `2026-10`; the data classes no longer match `2026-04`.

## 2. Webhook endpoints

Webhook endpoints keep the API version they were created with. Move existing endpoints to `2026-10`, either in the Polar dashboard or with:

```php
LaravelPolar::updateWebhook($endpointId, ['api_version' => '2026-10']);
```

`createWebhook()` now pins new endpoints to the package's API version unless you pass `api_version`.

Signature verification now also accepts Standard Webhooks signatures. Endpoints whose secret Polar generated on or after September 8, 2026 use that scheme, and until now the package rejected their deliveries. Nothing to change: keep `POLAR_WEBHOOK_SECRET` set to the `whsec_…` value.

## 3. Data class changes

The classes are now generated from Polar's versioned spec (`https://polar.sh/docs/openapi/2026-10.openapi.json`) rather than the unversioned document, which no longer matches the public API. Most changes are additive. These are not:

- Every webhook payload class has a required `apiVersion`. Payloads built by the package are unaffected; if you construct payload classes yourself, for example in tests, pass `apiVersion` or use `LaravelPolar::fakeWebhook()`.
- `BenefitDiscordCreateProperties::$guildToken` is replaced by `$guildId`. `BenefitDiscordProperties::$guildToken` is removed.
- `BenefitPublic` (the benefits listed on `CheckoutProduct` and `CheckoutLinkProduct`) is now an abstract base resolved to `BenefitCustomPublic`, `BenefitDiscordPublic`, and so on, and its `type` is a string.
- `Organization::$embedHostsEnforced` and `OrganizationFeatureSettings::$seatBasedPricingEnabled` are removed.
- Constructor parameters follow the spec's order, which moved in a few request classes (for example `WebhookEndpointCreate` and `WebhookEndpointUpdate` gained `apiVersion`). Construct data classes with named arguments, as the README does.

Additions include `units` on checkouts, orders and subscriptions, the `metered_tiers` and `unit_based` price types, `member` and `memberId` on license keys, `apiVersion` and `usesStandardWebhookSignature` on `WebhookEndpoint`, and new enum cases: `SubscriptionStatus::TrialEnded`, `RefundReason::TaxRefund` and `VatReverseChargeCorrection`, `WebhookEventType::DisputeCreated` and `DisputeUpdated`, and `WebhookFormat::Mcp`.

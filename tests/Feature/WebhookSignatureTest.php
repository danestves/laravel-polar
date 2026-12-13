<?php

use Danestves\LaravelPolar\Handlers\PolarSignature;
use Illuminate\Http\Request;
use Spatie\WebhookClient\WebhookConfig;
use StandardWebhooks\Webhook;

function signedPolarRequest(Webhook $signer, string $body = '{"type":"order.created"}'): Request
{
    $id = 'msg_1';
    $timestamp = time();

    return Request::create('/polar/webhook', 'POST', server: [
        'HTTP_WEBHOOK_ID' => $id,
        'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
        'HTTP_WEBHOOK_SIGNATURE' => $signer->sign($id, $timestamp, $body),
    ], content: $body);
}

function polarSignatureConfig(string $secret): WebhookConfig
{
    return new WebhookConfig([...config('webhook-client.configs.0'), 'signing_secret' => $secret]);
}

it('accepts Standard Webhooks signatures from endpoints created since 2026-09-08', function () {
    $secret = 'whsec_' . base64_encode(random_bytes(24));

    expect((new PolarSignature())->isValid(signedPolarRequest(new Webhook($secret)), polarSignatureConfig($secret)))->toBeTrue();
});

it('accepts legacy signatures keyed on the full secret string', function () {
    $secret = 'whsec_legacy_secret';

    expect((new PolarSignature())->isValid(signedPolarRequest(new Webhook(base64_encode($secret))), polarSignatureConfig($secret)))->toBeTrue();
});

it('rejects a signature made with another secret', function () {
    $request = signedPolarRequest(new Webhook('whsec_' . base64_encode('other')));

    expect((new PolarSignature())->isValid($request, polarSignatureConfig('whsec_' . base64_encode('mine'))))->toBeFalse();
});

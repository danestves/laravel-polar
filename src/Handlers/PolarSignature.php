<?php

namespace Danestves\LaravelPolar\Handlers;

use Illuminate\Http\Request;
use Spatie\WebhookClient\SignatureValidator\SignatureValidator;
use Spatie\WebhookClient\WebhookConfig;
use StandardWebhooks\Exception\EmptyWebhookSecretException;
use StandardWebhooks\Exception\WebhookVerificationException;
use StandardWebhooks\Webhook;

class PolarSignature implements SignatureValidator
{
    public function isValid(Request $request, WebhookConfig $config): bool
    {
        $headers = [
            'webhook-id' => $request->header('webhook-id'),
            'webhook-signature' => $request->header('webhook-signature'),
            'webhook-timestamp' => $request->header('webhook-timestamp'),
        ];

        // Secrets Polar generated since 2026-09-08 sign per Standard Webhooks (the `whsec_` value
        // as-is); older ones use the base64 of the whole string. Try both, like Polar's SDKs.
        foreach ([$config->signingSecret, base64_encode($config->signingSecret)] as $key) {
            try {
                (new Webhook($key))->verify($request->getContent(), $headers);

                return true;
            } catch (WebhookVerificationException|EmptyWebhookSecretException) {
                continue;
            }
        }

        return false;
    }
}

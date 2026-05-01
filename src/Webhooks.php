<?php

declare(strict_types=1);

namespace PyrxSynapse;

class Webhooks
{
    private const TOLERANCE_SECONDS = 300; // 5 minutes

    /**
     * Verify a webhook signature from Synapse (Svix format).
     *
     * @param string $payload     The raw request body as a string.
     * @param array  $headers     Must contain svix-id, svix-timestamp, svix-signature.
     * @param string $secret      The webhook signing secret (optionally prefixed with "whsec_").
     * @param bool   $disableTimestampCheck  Skip timestamp tolerance check (testing only).
     * @return array The parsed webhook event payload.
     * @throws \InvalidArgumentException If signature is invalid, timestamp expired, or headers missing.
     */
    public static function verify(
        string $payload,
        array $headers,
        string $secret,
        bool $disableTimestampCheck = false,
    ): array {
        $svixId = $headers['svix-id'] ?? '';
        $svixTimestamp = $headers['svix-timestamp'] ?? '';
        $svixSignature = $headers['svix-signature'] ?? '';

        if ($svixId === '' || $svixTimestamp === '' || $svixSignature === '') {
            throw new \InvalidArgumentException(
                'Missing required webhook headers: svix-id, svix-timestamp, svix-signature'
            );
        }

        // Validate timestamp (prevent replay attacks)
        if (!$disableTimestampCheck) {
            if (!is_numeric($svixTimestamp)) {
                throw new \InvalidArgumentException('Invalid svix-timestamp header');
            }

            $timestampSec = (int) $svixTimestamp;
            $nowSec = time();
            $diff = abs($nowSec - $timestampSec);

            if ($diff > self::TOLERANCE_SECONDS) {
                throw new \InvalidArgumentException(
                    "Webhook timestamp too old ({$diff}s > " . self::TOLERANCE_SECONDS . "s tolerance)"
                );
            }
        }

        // Decode secret: strip "whsec_" prefix and base64-decode
        $secretRaw = $secret;
        if (str_starts_with($secretRaw, 'whsec_')) {
            $secretRaw = substr($secretRaw, 6);
        }
        $secretBytes = base64_decode($secretRaw, true);
        if ($secretBytes === false) {
            throw new \InvalidArgumentException('Invalid webhook secret: base64 decode failed');
        }

        // Compute expected signature
        $signedContent = "{$svixId}.{$svixTimestamp}.{$payload}";
        $expectedBytes = hash_hmac('sha256', $signedContent, $secretBytes, true);

        // Compare against all provided signatures (svix sends multiple for key rotation)
        $signatures = explode(' ', $svixSignature);
        $verified = false;

        foreach ($signatures as $sig) {
            $parts = explode(',', $sig, 2);
            if (count($parts) < 2) {
                continue;
            }

            $sigValue = $parts[1];
            $sigBytes = base64_decode($sigValue, true);
            if ($sigBytes === false) {
                continue;
            }

            if (strlen($sigBytes) === strlen($expectedBytes) && hash_equals($expectedBytes, $sigBytes)) {
                $verified = true;
                break;
            }
        }

        if (!$verified) {
            throw new \InvalidArgumentException('Webhook signature verification failed');
        }

        // Parse and return the event
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Failed to parse webhook payload as JSON');
        }

        return $decoded;
    }
}

<?php

namespace App\Services\Payments\Providers;

use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ProviderTransaction;

/**
 * MTN MoMo Open API, Collection product ("Request to Pay").
 *
 * - Token: POST /collection/token/ with Basic auth (API user : API key) and the Collection subscription key.
 * - Request: POST /collection/v1_0/requesttopay. X-Reference-Id is our UUID v4 (the same value is sent as
 *   externalId), so a retried request can never create a second debit. 202 Accepted only means "received".
 * - Status: GET /collection/v1_0/requesttopay/{X-Reference-Id} → PENDING | SUCCESSFUL | FAILED (+ reason).
 * - Callback: sent to X-Callback-Url, possibly only once, so the status is always polled as well.
 *
 * Refunds: not automated. The refund operation of the MTN Open API belongs to a different product with its own
 * subscription and permissions, and its contract could not be confirmed for MTN Rwanda (docs/PAYMENT_PROVIDERS.md).
 * MoMo reversals therefore stay "refund due" until staff record the refund made in the MTN merchant portal.
 */
final class MtnMomoProvider extends HttpProvider
{
    public function key(): string
    {
        return 'mtn_momo';
    }

    public function missingSettings(): array
    {
        $c = $this->config();
        $required = ['collection_subscription_key', 'api_user', 'api_key', 'target_environment', 'currency'];
        $missing = array_values(array_filter($required, fn ($k) => blank($c[$k] ?? null)));
        if ($this->environment() === 'production') {
            if (blank($c['base_url']['production'] ?? null)) {
                $missing[] = 'production base URL';
            }
            if (blank($c['callback_host'] ?? null)) {
                $missing[] = 'callback_host';
            }
        }

        return $missing;
    }

    private function token(): string
    {
        return $this->cachedToken(function () {
            $c = $this->config();
            $response = $this->send('token', fn () => $this->http()
                ->withBasicAuth((string) $c['api_user'], (string) $c['api_key'])
                ->withHeaders(['Ocp-Apim-Subscription-Key' => $c['collection_subscription_key']])
                ->post('/collection/token/'));
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new ProviderUnavailable("mtn_momo: token request refused (HTTP {$response->status()}).");
            }

            return [$response->json('access_token'), (int) ($response->json('expires_in') ?? 3600)];
        });
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->token(),
            'X-Target-Environment' => (string) $this->config()['target_environment'],
            'Ocp-Apim-Subscription-Key' => (string) $this->config()['collection_subscription_key'],
        ];
    }

    public function submit(ProviderTransaction $transaction, array $context): SubmitResult
    {
        $headers = [...$this->headers(), 'X-Reference-Id' => $transaction->merchant_reference];
        if ($callback = $this->callbackUrl($transaction)) {
            $headers['X-Callback-Url'] = $callback;
        }
        $response = $this->send('requesttopay', fn () => $this->http()->withHeaders($headers)->post('/collection/v1_0/requesttopay', [
            'amount' => (string) $transaction->amount,
            'currency' => $transaction->currency,
            'externalId' => $transaction->merchant_reference,
            'payer' => ['partyIdType' => 'MSISDN', 'partyId' => (string) $transaction->payer],
            'payerMessage' => $this->safe($context['description'], 160),
            'payeeNote' => $this->safe($context['description'], 160),
        ]));

        if ($response->status() === 401) {
            $this->forgetToken();
            throw new ProviderUnavailable('mtn_momo: the access token was refused; it will be renewed on the next try.');
        }
        // 409: this X-Reference-Id was already received (a retried request). The status call settles it.
        if ($response->status() === 202 || $response->status() === 409) {
            return new SubmitResult(true, $transaction->merchant_reference);
        }

        return new SubmitResult(false, reason: $this->safe(($response->json('code') ?? 'HTTP '.$response->status()).' '.($response->json('message') ?? '')));
    }

    public function status(ProviderTransaction $transaction): ProviderStatus
    {
        $reference = $transaction->provider_reference ?? $transaction->merchant_reference;
        $response = $this->send('requesttopay status', fn () => $this->http()->withHeaders($this->headers())->get("/collection/v1_0/requesttopay/{$reference}"));

        if ($response->status() === 401) {
            $this->forgetToken();
            throw new ProviderUnavailable('mtn_momo: the access token was refused; it will be renewed on the next try.');
        }
        if ($response->status() === 404) {
            return new ProviderStatus(ProviderStatus::NOT_FOUND, 'NOT_FOUND', evidence: ['http' => 404]);
        }
        if (! $response->successful() || ! is_string($response->json('status'))) {
            throw new ProviderUnavailable("mtn_momo: unexpected status answer (HTTP {$response->status()}).");
        }

        $raw = strtoupper($response->json('status'));
        $amount = $response->json('amount');
        $reason = $response->json('reason');

        return new ProviderStatus(
            state: match ($raw) {
                'SUCCESSFUL' => ProviderStatus::SUCCESSFUL,
                'FAILED' => ProviderStatus::FAILED,
                'PENDING' => ProviderStatus::PENDING,
                default => ProviderStatus::PENDING, // unknown wording: never concluded, checked again
            },
            providerStatus: $raw,
            amount: self::wholeAmount($amount),
            currency: is_string($response->json('currency')) ? strtoupper($response->json('currency')) : null,
            financialReference: $response->json('financialTransactionId') ? (string) $response->json('financialTransactionId') : null,
            merchantReference: $response->json('externalId') ? (string) $response->json('externalId') : null,
            reason: is_array($reason) ? $this->safe(($reason['code'] ?? '').' '.($reason['message'] ?? '')) : ($reason ? $this->safe((string) $reason) : null),
            evidence: [
                'status' => $raw, 'amount' => $amount, 'currency' => $response->json('currency'),
                'externalId' => $response->json('externalId'), 'financialTransactionId' => $response->json('financialTransactionId'),
                'reason' => $reason,
            ],
        );
    }

    public function refundBlocker(Payment $payment, ProviderTransaction $transaction, PaymentReversal $reversal): ?string
    {
        return 'mtn_refund_manual';
    }

    public function refund(Payment $payment, ProviderTransaction $transaction, PaymentReversal $reversal): RefundResult
    {
        return new RefundResult(false, 'MTN MoMo refunds are made in the MTN merchant portal and recorded here.');
    }

    public function cancel(ProviderTransaction $transaction): bool
    {
        return false; // Request to Pay has no cancel operation; the customer's approval window simply runs out.
    }

    /** Signed per attempt, so the endpoint only reacts to URLs we issued (the status is still verified). */
    public function callbackUrl(ProviderTransaction $transaction): ?string
    {
        $host = $this->config()['callback_host'] ?? null;
        if (blank($host)) {
            return null;
        }

        return rtrim($host, '/')."/api/providers/mtn-momo/callback/{$transaction->merchant_reference}/".self::signature($transaction->merchant_reference);
    }

    public static function signature(string $reference): string
    {
        return substr(hash_hmac('sha256', "mtn_momo|{$reference}", (string) config('app.key')), 0, 32);
    }

    /** "1000", 1000 or "1000.00" → 1000; anything with real decimals or non-numeric → null (a mismatch). */
    public static function wholeAmount(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount;
        }
        if (is_string($amount) || is_float($amount)) {
            $s = (string) $amount;
            if (preg_match('/^\d+(\.0+)?$/', $s)) {
                return (int) $s;
            }
        }

        return null;
    }
}

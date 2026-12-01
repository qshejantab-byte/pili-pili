<?php

namespace App\Services\Payments\Providers;

use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\ProviderRefund;
use App\Models\ProviderTransaction;
use Carbon\CarbonImmutable;

/**
 * Pesapal API 3.0 (REST/JSON). API 2.0 is not used.
 *
 * - Token: POST /api/Auth/RequestToken {consumer_key, consumer_secret} → {token, expiryDate}.
 * - IPN: registered once (POST /api/URLSetup/RegisterIPN) by `payments:pesapal-register-ipn`; its ipn_id is config.
 * - Order: POST /api/Transactions/SubmitOrderRequest → {order_tracking_id, merchant_reference, redirect_url}.
 *   The customer pays on redirect_url; submitting an order never means it is paid.
 * - Status: GET /api/Transactions/GetTransactionStatus?orderTrackingId= → status_code 0 INVALID, 1 COMPLETED,
 *   2 FAILED, 3 REVERSED, with amount, currency, confirmation_code, merchant_reference, payment_method.
 *   Only a verified COMPLETED with matching reference, amount and currency confirms a payment.
 * - Refund: POST /api/Transactions/RefundRequest {confirmation_code, amount, username, remarks}. Pesapal rules:
 *   merchant approval required, completed payments only, at most the amount collected, card payments full or
 *   partial, mobile-money payments full only, and one refund request per payment.
 */
final class PesapalProvider extends HttpProvider
{
    public function key(): string
    {
        return 'pesapal';
    }

    public function missingSettings(): array
    {
        $c = $this->config();

        return array_values(array_filter(['consumer_key', 'consumer_secret', 'ipn_id', 'currency', 'public_url'], fn ($k) => blank($c[$k] ?? null)));
    }

    /** Registering the IPN only needs the keys (it is how the ipn_id is obtained). */
    public function canAuthenticate(): bool
    {
        $c = $this->config();

        return ! blank($c['consumer_key'] ?? null) && ! blank($c['consumer_secret'] ?? null) && $this->liveAllowed();
    }

    private function token(): string
    {
        return $this->cachedToken(function () {
            $c = $this->config();
            $response = $this->send('RequestToken', fn () => $this->http()->post('/api/Auth/RequestToken', [
                'consumer_key' => $c['consumer_key'], 'consumer_secret' => $c['consumer_secret'],
            ]));
            $token = $response->json('token');
            if (! $response->successful() || ! is_string($token) || $token === '') {
                $code = $response->json('error.code') ?? $response->json('status') ?? $response->status();
                throw new ProviderUnavailable("pesapal: token request refused ({$this->safe((string) $code, 60)}).");
            }
            $expiry = $response->json('expiryDate');
            $seconds = $expiry ? max(60, (int) CarbonImmutable::now('UTC')->diffInSeconds(CarbonImmutable::parse($expiry, 'UTC'), false)) : 240;

            return [$token, $seconds];
        });
    }

    private function authed()
    {
        return $this->http()->withToken($this->token());
    }

    /** @return array{ipn_id: string, url: string} */
    public function registerIpn(string $url): array
    {
        $response = $this->send('RegisterIPN', fn () => $this->authed()->post('/api/URLSetup/RegisterIPN', ['url' => $url, 'ipn_notification_type' => 'POST']));
        if (! $response->successful() || ! $response->json('ipn_id')) {
            throw new ProviderUnavailable('pesapal: RegisterIPN refused ('.$this->safe((string) ($response->json('error.message') ?? $response->status()), 120).').');
        }

        return ['ipn_id' => (string) $response->json('ipn_id'), 'url' => (string) $response->json('url')];
    }

    /** @return list<array{ipn_id: string, url: string}> */
    public function ipnList(): array
    {
        $response = $this->send('GetIpnList', fn () => $this->authed()->get('/api/URLSetup/GetIpnList'));
        if (! $response->successful() || ! is_array($response->json())) {
            throw new ProviderUnavailable("pesapal: GetIpnList failed (HTTP {$response->status()}).");
        }

        return array_values(array_map(fn ($r) => ['ipn_id' => (string) ($r['ipn_id'] ?? ''), 'url' => (string) ($r['url'] ?? '')], $response->json()));
    }

    public function submit(ProviderTransaction $transaction, array $context): SubmitResult
    {
        $c = $this->config();
        $billing = array_filter([
            'phone_number' => $context['payer'] ?? null,
            'email_address' => $context['email'] ?? null,
            'country_code' => 'RW',
        ]);
        $response = $this->send('SubmitOrderRequest', fn () => $this->authed()->post('/api/Transactions/SubmitOrderRequest', [
            'id' => $transaction->merchant_reference,
            'currency' => $transaction->currency,
            'amount' => $transaction->amount,
            'description' => $this->safe($context['description'], 100),
            'callback_url' => $this->returnUrl(),
            'notification_id' => $c['ipn_id'],
            'billing_address' => $billing,
        ]));

        if ($response->status() === 401) {
            $this->forgetToken();
            throw new ProviderUnavailable('pesapal: the access token was refused; it will be renewed on the next try.');
        }
        $tracking = $response->json('order_tracking_id');
        $redirect = $response->json('redirect_url');
        if ($response->successful() && is_string($tracking) && $tracking !== '' && is_string($redirect) && ! $response->json('error')) {
            return new SubmitResult(true, $tracking, $redirect);
        }

        return new SubmitResult(false, reason: $this->safe(($response->json('error.code') ?? 'HTTP '.$response->status()).' '.($response->json('error.message') ?? '')));
    }

    public function status(ProviderTransaction $transaction): ProviderStatus
    {
        if (! $transaction->provider_reference) {
            return new ProviderStatus(ProviderStatus::NOT_FOUND, 'NO_TRACKING_ID');
        }
        $response = $this->send('GetTransactionStatus', fn () => $this->authed()->get('/api/Transactions/GetTransactionStatus', ['orderTrackingId' => $transaction->provider_reference]));
        if ($response->status() === 401) {
            $this->forgetToken();
            throw new ProviderUnavailable('pesapal: the access token was refused; it will be renewed on the next try.');
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new ProviderUnavailable("pesapal: unexpected status answer (HTTP {$response->status()}).");
        }
        $code = $response->json('status_code');
        if (! is_numeric($code)) {
            throw new ProviderUnavailable('pesapal: status answer without status_code.');
        }
        $code = (int) $code;
        $label = match ($code) {
            0 => 'INVALID', 1 => 'COMPLETED', 2 => 'FAILED', 3 => 'REVERSED', default => "CODE_{$code}"
        };

        return new ProviderStatus(
            state: match ($code) {
                1 => ProviderStatus::SUCCESSFUL,
                2 => ProviderStatus::FAILED,
                3 => ProviderStatus::REVERSED,
                default => ProviderStatus::PENDING, // INVALID: not paid (yet); checked again, never concluded
            },
            providerStatus: $label,
            amount: MtnMomoProvider::wholeAmount($response->json('amount')),
            currency: is_string($response->json('currency')) ? strtoupper($response->json('currency')) : null,
            financialReference: $response->json('confirmation_code') ? (string) $response->json('confirmation_code') : null,
            merchantReference: $response->json('merchant_reference') ? (string) $response->json('merchant_reference') : null,
            reason: $response->json('payment_status_description') ? $this->safe((string) $response->json('payment_status_description')) : null,
            paymentMethod: $response->json('payment_method') ? $this->safe((string) $response->json('payment_method'), 50) : null,
            evidence: [
                'status_code' => $code, 'payment_status_description' => $response->json('payment_status_description'),
                'amount' => $response->json('amount'), 'currency' => $response->json('currency'),
                'merchant_reference' => $response->json('merchant_reference'), 'confirmation_code' => $response->json('confirmation_code'),
                'payment_method' => $response->json('payment_method'), 'payment_account' => $this->mask($response->json('payment_account')),
                'error' => $response->json('error.code'),
            ],
        );
    }

    public function refundBlocker(Payment $payment, ProviderTransaction $transaction, PaymentReversal $reversal): ?string
    {
        return match (true) {
            blank($this->config()['refund_username'] ?? null) => 'refund_not_configured',
            $transaction->state !== 'successful' || ! $transaction->financial_reference => 'not_completed',
            ProviderRefund::where('payment_id', $payment->id)->where('provider', 'pesapal')->exists() => 'one_refund_only',
            $reversal->amount > $transaction->amount => 'over_collected',
            ! self::isCard($transaction->payment_method) && $reversal->amount !== $transaction->amount => 'mobile_money_full_only',
            default => null,
        };
    }

    public function refund(Payment $payment, ProviderTransaction $transaction, PaymentReversal $reversal): RefundResult
    {
        $response = $this->send('RefundRequest', fn () => $this->authed()->post('/api/Transactions/RefundRequest', [
            'confirmation_code' => $transaction->financial_reference,
            'amount' => (string) $reversal->amount,
            'username' => $this->config()['refund_username'],
            'remarks' => $this->safe($reversal->reason, 200),
        ]));
        $ok = $response->successful() && (string) $response->json('status') === '200';

        return new RefundResult($ok, $this->safe((string) ($response->json('message') ?? $response->json('error.message') ?? 'HTTP '.$response->status())));
    }

    public function cancel(ProviderTransaction $transaction): bool
    {
        if (! $transaction->provider_reference) {
            return false;
        }
        $response = $this->send('CancelOrder', fn () => $this->authed()->post('/api/Transactions/CancelOrder', ['order_tracking_id' => $transaction->provider_reference]));

        return $response->successful() && (string) $response->json('status') === '200';
    }

    public function returnUrl(): string
    {
        return rtrim((string) $this->config()['public_url'], '/').'/payments/return/pesapal';
    }

    public function ipnUrl(): string
    {
        return rtrim((string) $this->config()['public_url'], '/').'/api/providers/pesapal/ipn';
    }

    /** Pesapal reports the method by name (Visa, MasterCard, MTNRW…). Unknown names are treated as mobile money: full refunds only. */
    public static function isCard(?string $method): bool
    {
        return (bool) preg_match('/visa|master|amex|american express|card|discover|diners|union ?pay|jcb/i', (string) $method);
    }

    private function mask(mixed $account): ?string
    {
        $s = (string) $account;

        return $s === '' ? null : str_repeat('*', max(0, mb_strlen($s) - 4)).mb_substr($s, -4);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\ProviderTransaction;
use App\Services\Payments\Providers\MtnMomoProvider;
use App\Services\Payments\ProviderVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Public endpoints the providers (and the customer's browser) call. None of them is proof of payment: each one
 * only identifies an attempt we created and triggers a fresh status query (ProviderVerifier). Unknown
 * references are acknowledged and logged without revealing anything.
 */
class ProviderWebhookController extends Controller
{
    public function __construct(private readonly ProviderVerifier $verifier) {}

    /**
     * MTN MoMo callback (PUT or POST to the X-Callback-Url we issued). MTN may send it only once and does not
     * retry, which is why pending payments are also polled.
     */
    public function mtnCallback(string $reference, string $signature): Response
    {
        if (! hash_equals(MtnMomoProvider::signature($reference), $signature)) {
            Log::notice('MTN MoMo callback with an invalid signature', ['reference' => mb_substr($reference, 0, 64)]);

            return response()->noContent(); // nothing to tell an unknown caller
        }
        $transaction = ProviderTransaction::where('provider', 'mtn_momo')->where('merchant_reference', $reference)->first();
        if ($transaction) {
            ProviderTransaction::query()->whereKey($transaction->id)->update(['notified_at' => now()]);
            $this->verifier->verify($transaction->refresh(), 'callback');
        }

        return response()->noContent();
    }

    /**
     * Pesapal IPN (registered as POST; GET is accepted too). Answers with the acknowledgement Pesapal expects:
     * {orderNotificationType, orderTrackingId, orderMerchantReference, status: 200}. The acknowledgement means
     * "received"; the payment is only changed by the verified status query.
     */
    public function pesapalIpn(Request $request): JsonResponse
    {
        $tracking = (string) $request->input('OrderTrackingId', '');
        $merchant = (string) $request->input('OrderMerchantReference', '');
        $type = (string) $request->input('OrderNotificationType', 'IPNCHANGE');
        $ack = ['orderNotificationType' => $type, 'orderTrackingId' => $tracking, 'orderMerchantReference' => $merchant];

        $transaction = $tracking === '' ? null : ProviderTransaction::where('provider', 'pesapal')->where('provider_reference', $tracking)->first();
        if (! $transaction || $transaction->merchant_reference !== $merchant) {
            Log::notice('Pesapal IPN for an unknown order', ['tracking' => mb_substr($tracking, 0, 64)]);

            return response()->json([...$ack, 'status' => 200]); // acknowledged; nothing of ours to change
        }

        ProviderTransaction::query()->whereKey($transaction->id)->update(['notified_at' => now()]);
        $this->verifier->verify($transaction->refresh(), 'ipn');

        return response()->json([...$ack, 'status' => 200]);
    }

    /**
     * Where Pesapal sends the customer's browser after paying. Shows a neutral page (no order details) and asks
     * the provider for the real status; the browser's arrival proves nothing.
     */
    public function pesapalReturn(Request $request): Response
    {
        $tracking = (string) $request->query('OrderTrackingId', '');
        $merchant = (string) $request->query('OrderMerchantReference', '');
        $transaction = $tracking === '' ? null : ProviderTransaction::where('provider', 'pesapal')->where('provider_reference', $tracking)->first();
        if ($transaction && $transaction->merchant_reference === $merchant && ! in_array($transaction->state, ProviderTransaction::FINAL, true)
            && (! $transaction->last_checked_at || $transaction->last_checked_at->lt(now()->subSeconds(5)))) {
            $this->verifier->verify($transaction, 'browser_return');
        }

        return response()->view('payments.return', [], 200);
    }
}

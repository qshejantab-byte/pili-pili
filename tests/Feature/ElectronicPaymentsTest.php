<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\DiningTable;
use App\Models\Payment;
use App\Models\PaymentReversal;
use App\Models\PrintJob;
use App\Models\ProviderRefund;
use App\Models\ProviderTransaction;
use App\Models\ReconciliationIncident;
use App\Services\Payments\Providers\MtnMomoProvider;
use App\Services\Payments\ProviderVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BillingFixtures;
use Tests\TestCase;

/**
 * Phase 4b: automatic MTN MoMo and Pesapal payments through HTTP fakes (no real provider is called; stray
 * requests fail the test). The standard bill is 14 850 RWF.
 */
class ElectronicPaymentsTest extends TestCase
{
    use BillingFixtures;
    use RefreshDatabase;

    private int $orderId;

    private Bill $bill;

    /** @var array<string, mixed> what the fake MTN says about a request */
    private array $mtn = ['status' => 'PENDING', 'amount' => '14850', 'currency' => 'RWF', 'financialTransactionId' => '7771234', 'reason' => null];

    /** @var array<string, mixed> what the fake Pesapal says */
    private array $pesapal = ['status_code' => 0, 'amount' => 14850, 'currency' => 'RWF', 'confirmation_code' => 'PSP-CONF-1', 'payment_method' => 'Visa'];

    private mixed $rtpResponse = null;

    private mixed $submitResponse = null;

    private mixed $refundResponse = null;

    private int $tokenCalls = 0;

    private int $statusCalls = 0;

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBilling();
        $this->seedControls();
        $this->orderId = $this->sentOrder();
        $this->bill = Bill::findOrFail($this->actingAs($this->waiterUser)->billOrder($this->orderId)->json('bills.0.id'));
        $this->openShift($this->cashier);

        config([
            'payments.mtn_momo' => [...config('payments.mtn_momo'), 'enabled' => true, 'environment' => 'sandbox', 'target_environment' => 'sandbox', 'currency' => 'RWF',
                'collection_subscription_key' => 'sub-key', 'api_user' => 'api-user', 'api_key' => 'api-key', 'callback_host' => 'https://pos.example.test'],
            'payments.pesapal' => [...config('payments.pesapal'), 'enabled' => true, 'environment' => 'sandbox', 'consumer_key' => 'ck', 'consumer_secret' => 'cs',
                'ipn_id' => 'ipn-123', 'currency' => 'RWF', 'public_url' => 'https://pos.example.test', 'refund_username' => 'merchant@example.test'],
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->sent[] = $request;
            $url = $request->url();

            return match (true) {
                str_ends_with($url, '/collection/token/') => ++$this->tokenCalls ? Http::response(['access_token' => 'mtn-token', 'token_type' => 'access_token', 'expires_in' => 3600]) : null,
                (bool) preg_match('#/collection/v1_0/requesttopay/[0-9a-f-]+$#', $url) => ++$this->statusCalls ? $this->mtnStatus($request) : null,
                str_ends_with($url, '/collection/v1_0/requesttopay') => $this->rtpResponse ?? Http::response(null, 202),
                str_ends_with($url, '/api/Auth/RequestToken') => Http::response(['token' => 'psp-token', 'expiryDate' => now('UTC')->addMinutes(5)->toIso8601String(), 'error' => null, 'status' => '200']),
                str_ends_with($url, '/api/Transactions/SubmitOrderRequest') => $this->submitResponse ?? Http::response([
                    'order_tracking_id' => 'TRK-'.substr($request['id'], 0, 8), 'merchant_reference' => $request['id'],
                    'redirect_url' => 'https://cybqa.pesapal.com/pesapaliframe/PesapalIframe3/Index?OrderTrackingId=x', 'error' => null, 'status' => '200']),
                str_contains($url, '/api/Transactions/GetTransactionStatus') => ++$this->statusCalls ? $this->pesapalStatus() : null,
                str_ends_with($url, '/api/Transactions/RefundRequest') => $this->refundResponse ?? Http::response(['status' => '200', 'message' => 'Refund request successfully']),
                str_ends_with($url, '/api/Transactions/CancelOrder') => Http::response(['status' => '200', 'message' => 'cancelled']),
                default => Http::response(['unexpected' => $url], 599),
            };
        });
    }

    private function mtnStatus(Request $request)
    {
        if ($this->mtn['status'] === 'NOT_FOUND') {
            return Http::response(['code' => 'RESOURCE_NOT_FOUND'], 404);
        }
        $t = ProviderTransaction::where('merchant_reference', basename($request->url()))->first();

        return Http::response(['amount' => $this->mtn['amount'], 'currency' => $this->mtn['currency'], 'financialTransactionId' => $this->mtn['financialTransactionId'],
            'externalId' => $this->mtn['externalId'] ?? $t?->merchant_reference, 'payer' => ['partyIdType' => 'MSISDN', 'partyId' => '250788123456'],
            'status' => $this->mtn['status'], 'reason' => $this->mtn['reason']]);
    }

    private function pesapalStatus()
    {
        $t = ProviderTransaction::where('provider', 'pesapal')->latest('id')->first();

        return Http::response([...$this->pesapal, 'merchant_reference' => $this->pesapal['merchant_reference'] ?? $t?->merchant_reference,
            'payment_status_description' => [0 => 'INVALID', 1 => 'Completed', 2 => 'Failed', 3 => 'Reversed'][$this->pesapal['status_code']] ?? 'x',
            'payment_account' => '411111******1111', 'error' => ['error_type' => null, 'code' => null, 'message' => null], 'status' => '200']);
    }

    private function payMomo(array $extra = [])
    {
        return $this->actingAs($this->cashier)->pay($this->bill->id, 'momo', 14_850, ['payer_phone' => '0788 123 456', ...$extra]);
    }

    private function payCard(int $amount = 14_850, array $extra = [])
    {
        return $this->actingAs($this->cashier)->pay($this->bill->id, 'card', $amount, ['payer_phone' => '0788123456', ...$extra]);
    }

    private function mtnCallback(ProviderTransaction $t)
    {
        return $this->putJson("/api/providers/mtn-momo/callback/{$t->merchant_reference}/".MtnMomoProvider::signature($t->merchant_reference), [
            'financialTransactionId' => '7771234', 'externalId' => $t->merchant_reference, 'status' => 'SUCCESSFUL', 'amount' => '14850', 'currency' => 'RWF',
        ]);
    }

    private function receipts(): int
    {
        return PrintJob::where('kind', 'receipt')->count();
    }

    // ── MTN MoMo ──

    public function test_a_momo_request_is_sent_with_the_documented_headers_and_stays_pending(): void
    {
        $payment = $this->payMomo()->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('provider.state', 'pending')->json();
        $t = ProviderTransaction::where('payment_id', $payment['id'])->sole();

        $token = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/collection/token/'));
        $this->assertSame('Basic '.base64_encode('api-user:api-key'), $token->header('Authorization')[0]);
        $this->assertSame('sub-key', $token->header('Ocp-Apim-Subscription-Key')[0]);

        $rtp = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/collection/v1_0/requesttopay'));
        $this->assertSame('https://sandbox.momodeveloper.mtn.com/collection/v1_0/requesttopay', $rtp->url());
        $this->assertSame(['Bearer mtn-token', $t->merchant_reference, 'sandbox', 'sub-key'],
            [$rtp->header('Authorization')[0], $rtp->header('X-Reference-Id')[0], $rtp->header('X-Target-Environment')[0], $rtp->header('Ocp-Apim-Subscription-Key')[0]]);
        $this->assertSame("https://pos.example.test/api/providers/mtn-momo/callback/{$t->merchant_reference}/".MtnMomoProvider::signature($t->merchant_reference), $rtp->header('X-Callback-Url')[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $t->merchant_reference);
        $this->assertSame(['amount' => '14850', 'currency' => 'RWF', 'externalId' => $t->merchant_reference, 'payer' => ['partyIdType' => 'MSISDN', 'partyId' => '250788123456']],
            array_intersect_key($rtp->data(), array_flip(['amount', 'currency', 'externalId', 'payer'])));

        $this->assertSame('pending', Payment::find($payment['id'])->status, 'accepted by MTN is not paid');
        $this->assertSame(0, $this->receipts());
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('bills.0.pending_total', 14_850)->assertJsonPath('bills.0.available', 0);
    }

    public function test_the_access_token_is_reused_until_it_expires_and_never_stored_in_the_database(): void
    {
        $this->payMomo()->assertCreated();
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->assertSame(1, $this->tokenCalls);
        $this->assertFalse(ProviderTransaction::query()->where('last_response', 'like', '%mtn-token%')->exists());
        $this->assertFalse(AuditLog::query()->where('after', 'like', '%mtn-token%')->orWhere('context', 'like', '%api-key%')->exists());
    }

    public function test_a_callback_only_triggers_a_status_query_and_a_verified_success_is_applied_once(): void
    {
        $id = $this->payMomo()->json('id');
        $t = ProviderTransaction::where('payment_id', $id)->sole();

        // The callback body says SUCCESSFUL, but the provider still says PENDING: nothing changes.
        $this->mtnCallback($t)->assertNoContent();
        $this->assertSame('pending', Payment::find($id)->status);

        $this->mtn['status'] = 'SUCCESSFUL';
        $this->mtnCallback($t)->assertNoContent();
        $this->mtnCallback($t)->assertNoContent(); // duplicate
        $this->artisan('payments:reconcile');      // and a poll at the same time

        $payment = Payment::find($id);
        $this->assertSame(['confirmed', 'provider', null, '7771234'], [$payment->status, $payment->confirmation_source, $payment->confirmed_by, $payment->provider_reference]);
        $this->assertSame(1, $this->receipts(), 'one receipt, whatever the number of callbacks');
        $this->assertSame(1, AuditLog::where('action', 'payment.confirmed')->count());
        $this->assertSame('paid', Bill::find($this->bill->id)->status);
        $this->assertNotNull(ProviderTransaction::find($t->id)->notified_at);
    }

    public function test_a_forged_callback_is_ignored(): void
    {
        $t = ProviderTransaction::where('payment_id', $this->payMomo()->json('id'))->sole();
        $calls = $this->statusCalls;
        $this->putJson("/api/providers/mtn-momo/callback/{$t->merchant_reference}/".str_repeat('a', 32), ['status' => 'SUCCESSFUL'])->assertNoContent();
        $this->assertSame($calls, $this->statusCalls);
        $this->assertSame('pending', Payment::find($t->payment_id)->status);
    }

    public function test_polling_confirms_a_payment_whose_callback_never_arrived(): void
    {
        $id = $this->payMomo()->json('id');
        $this->mtn['status'] = 'SUCCESSFUL';
        $this->travel(1)->minutes();
        $this->artisan('payments:reconcile')->expectsOutputToContain('Checked 1 payment attempt(s)');
        $this->assertSame('confirmed', Payment::find($id)->status);
    }

    public function test_wrong_amount_currency_or_reference_never_confirms_and_opens_an_incident(): void
    {
        foreach ([['amount', '14000', 'amount_mismatch'], ['currency', 'EUR', 'currency_mismatch'], ['externalId', '00000000-0000-4000-8000-000000000000', 'reference_mismatch']] as $i => [$field, $value, $kind]) {
            if ($i > 0) {
                Payment::where('status', 'pending')->each(fn ($p) => $this->actingAs($this->manager)->postJson('/api/incidents/'.ReconciliationIncident::where('payment_id', $p->id)->value('id').'/resolve', ['resolution' => 'no_action', 'note' => 'test']));
                $this->bill = Bill::findOrFail($this->bill->id);
            }
            $this->mtn = [...$this->mtn, 'status' => 'SUCCESSFUL', 'amount' => '14850', 'currency' => 'RWF', $field => $value];
            unset($this->mtn['externalId']);
            if ($field === 'externalId') {
                $this->mtn['externalId'] = $value;
            }
            $order = $this->sentOrderOn($i);
            $id = $this->actingAs($this->cashier)->pay($order->id, 'momo', 14_850, ['payer_phone' => '0788123456'])->assertCreated()->json('id');
            app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $id)->sole(), 'test');

            $this->assertSame('pending', Payment::find($id)->status, $kind);
            $this->assertSame('mismatch', ProviderTransaction::where('payment_id', $id)->value('state'));
            $this->assertTrue(ReconciliationIncident::where('payment_id', $id)->where('kind', $kind)->where('status', 'open')->exists(), $kind);
        }
    }

    /** A fresh billed order (own table) so several attempts do not share a bill. */
    private function sentOrderOn(int $i): Bill
    {
        $table = DiningTable::create(['name' => "X{$i}", 'area' => 'Test']);
        $this->assign($this->waiterUser, $table);
        $orderId = $this->openOrder($this->waiterUser, $table);
        $this->addLine($orderId, $this->brochette, 2);
        $this->addLine($orderId, $this->primus, 3);
        $this->addLine($orderId, $this->cake, 1);
        $this->send($orderId)->assertCreated();

        return Bill::findOrFail($this->billOrder($orderId)->json('bills.0.id'));
    }

    public function test_a_failed_request_frees_the_amount_with_the_providers_reason(): void
    {
        $id = $this->payMomo()->json('id');
        $this->mtn = [...$this->mtn, 'status' => 'FAILED', 'reason' => ['code' => 'APPROVAL_REJECTED', 'message' => 'Customer declined']];
        $this->actingAs($this->cashier)->postJson("/api/payments/{$id}/check")->assertOk()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('APPROVAL_REJECTED', Payment::find($id)->failure_reason);
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('bills.0.available', 14_850);
    }

    public function test_a_refused_request_fails_at_once_and_a_timeout_is_resolved_by_polling(): void
    {
        $this->rtpResponse = Http::response(['code' => 'PAYER_NOT_FOUND', 'message' => 'Payer not found'], 400);
        $refused = $this->payMomo()->assertCreated()->json();
        $this->assertSame('failed', $refused['status']);

        $this->rtpResponse = Http::failedConnection();
        $id = $this->payMomo()->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('provider.state', 'error')->json('id');
        $this->mtn['status'] = 'NOT_FOUND';
        $this->travel(1)->minutes();
        $this->artisan('payments:reconcile');
        $this->assertSame('pending', Payment::find($id)->status, 'within the grace period MTN may still show it');
        $this->travel(11)->minutes();
        $this->artisan('payments:reconcile');
        $this->assertSame('failed', Payment::find($id)->status, 'never received by MTN: nobody can pay it');
    }

    public function test_provider_payments_never_expire_on_the_timer_and_a_stuck_one_is_reported_once(): void
    {
        $id = $this->payMomo()->json('id');
        $this->travel(20)->minutes();
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('bills.0.payments.0.status', 'pending')->assertJsonPath('bills.0.available', 0);
        $this->travel(15)->minutes();
        $this->artisan('payments:reconcile');
        $this->travel(10)->minutes();
        $this->artisan('payments:reconcile');
        $this->assertSame(1, ReconciliationIncident::where('payment_id', $id)->where('kind', 'stuck_pending')->count());
        $this->assertSame('pending', Payment::find($id)->status);
        $this->actingAs($this->supervisor)->getJson('/api/day-close')->assertJsonPath('report.pending_payments', 1);
    }

    public function test_nobody_can_confirm_or_fail_a_provider_payment_by_hand(): void
    {
        $id = $this->payMomo()->json('id');
        $this->actingAs($this->manager)->postJson("/api/payments/{$id}/confirm", ['provider_reference' => 'X1'])->assertStatus(409)->assertJsonPath('code', 'provider_managed');
        $this->postJson("/api/payments/{$id}/fail", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('code', 'provider_managed');
    }

    public function test_cancelling_checks_the_provider_first_and_a_late_success_becomes_an_incident(): void
    {
        $id = $this->payMomo()->json('id');
        $this->mtn['status'] = 'SUCCESSFUL';
        $this->actingAs($this->cashier)->postJson("/api/payments/{$id}/cancel")->assertStatus(409)->assertJsonPath('code', 'payment_already_received');
        $this->assertSame('confirmed', Payment::find($id)->status);

        $order = $this->sentOrderOn(9);
        $this->mtn['status'] = 'PENDING';
        $second = $this->actingAs($this->cashier)->pay($order->id, 'momo', 14_850, ['payer_phone' => '0788123456'])->json('id');
        $this->postJson("/api/payments/{$second}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->mtn['status'] = 'SUCCESSFUL';
        $this->mtn['financialTransactionId'] = '7779999';
        $this->travel(3)->minutes();
        $this->artisan('payments:reconcile');
        $this->assertSame('cancelled', Payment::find($second)->status, 'a closed payment is never reopened silently');
        $this->assertTrue(ReconciliationIncident::where('payment_id', $second)->where('kind', 'late_success')->exists());
    }

    public function test_a_contradicting_later_answer_never_flips_a_settled_payment(): void
    {
        $id = $this->payMomo()->json('id');
        $this->mtn['status'] = 'SUCCESSFUL';
        $t = ProviderTransaction::where('payment_id', $id)->sole();
        app(ProviderVerifier::class)->verify($t, 'test');
        $this->mtn['status'] = 'FAILED';
        app(ProviderVerifier::class)->verify($t->refresh(), 'stale');
        $this->assertSame('confirmed', Payment::find($id)->status);
        $this->assertSame('successful', $t->refresh()->state);
        $this->assertTrue(ReconciliationIncident::where('payment_id', $id)->where('kind', 'status_conflict')->exists());
    }

    public function test_a_retried_cashier_request_sends_one_request_to_mtn(): void
    {
        $uuid = (string) Str::uuid();
        $this->payMomo(['client_uuid' => $uuid])->assertCreated();
        $this->payMomo(['client_uuid' => $uuid])->assertOk();
        $this->assertSame(1, collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/collection/v1_0/requesttopay'))->count());
        $this->assertSame(1, ProviderTransaction::count());
    }

    public function test_a_provider_transaction_id_seen_twice_settles_once_and_opens_an_incident(): void
    {
        $first = $this->payMomo()->json('id');
        $this->mtn['status'] = 'SUCCESSFUL';
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $first)->sole(), 'test');
        $order = $this->sentOrderOn(4);
        $second = $this->actingAs($this->cashier)->pay($order->id, 'momo', 14_850, ['payer_phone' => '0788123456'])->json('id');
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $second)->sole(), 'test'); // same financialTransactionId

        $this->assertSame(['confirmed', 'pending'], [Payment::find($first)->status, Payment::find($second)->status]);
        $this->assertTrue(ReconciliationIncident::where('payment_id', $second)->where('kind', 'duplicate_reference')->exists());
    }

    public function test_the_same_mtn_transaction_can_never_settle_two_payments(): void
    {
        $first = $this->payMomo()->json('id');
        $this->mtn['status'] = 'SUCCESSFUL';
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $first)->sole(), 'test');

        $this->expectException(QueryException::class);
        ProviderTransaction::where('payment_id', '!=', $first)->first() ?? ProviderTransaction::create([
            'payment_id' => Payment::create([...Payment::find($first)->only(['bill_id', 'order_id', 'shift_id', 'method', 'recorded_by']), 'status' => 'pending', 'amount' => 1,
                'client_uuid' => (string) Str::uuid()])->id,
            'provider' => 'mtn_momo', 'environment' => 'sandbox', 'merchant_reference' => (string) Str::uuid(), 'amount' => 1, 'currency' => 'RWF',
            'state' => 'successful', 'financial_reference' => '7771234',
        ]);
    }

    public function test_production_is_never_reached_from_a_non_production_deployment(): void
    {
        config(['payments.mtn_momo.environment' => 'production', 'payments.mtn_momo.base_url.production' => 'https://live.example.test', 'payments.allow_live' => true]);
        $this->sent = [];
        // Not a live deployment (APP_ENV=testing): MoMo falls back to manual confirmation; nothing is sent.
        $this->payMomo()->assertCreated()->assertJsonPath('provider', null);
        $this->assertSame([], $this->sent);
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('automatic.momo', false);
    }

    // ── Pesapal ──

    public function test_a_card_order_is_submitted_with_the_ipn_id_and_rwf_and_returns_the_payment_page(): void
    {
        $this->payCard(14_850, ['payer_phone' => null])->assertJsonValidationErrors('payer_phone');
        $payment = $this->payCard()->assertCreated()->assertJsonPath('status', 'pending')->json();
        $t = ProviderTransaction::where('payment_id', $payment['id'])->sole();

        $submit = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/api/Transactions/SubmitOrderRequest'));
        $this->assertSame('https://cybqa.pesapal.com/pesapalv3/api/Transactions/SubmitOrderRequest', $submit->url());
        $this->assertSame('Bearer psp-token', $submit->header('Authorization')[0]);
        $this->assertSame([$t->merchant_reference, 'RWF', 14_850, 'ipn-123', 'https://pos.example.test/payments/return/pesapal'],
            [$submit['id'], $submit['currency'], $submit['amount'], $submit['notification_id'], $submit['callback_url']]);
        $this->assertSame('250788123456', $submit['billing_address']['phone_number']);
        $this->assertSame([$t->provider_reference, 'pesapal'], [$payment['provider']['provider_reference'], $payment['provider']['name']]);
        $this->assertStringStartsWith('https://cybqa.pesapal.com/', $payment['provider']['redirect_url']);
    }

    public function test_the_ipn_is_acknowledged_and_only_a_verified_completed_status_confirms(): void
    {
        $id = $this->payCard()->json('id');
        $t = ProviderTransaction::where('payment_id', $id)->sole();
        $ipn = ['OrderTrackingId' => $t->provider_reference, 'OrderMerchantReference' => $t->merchant_reference, 'OrderNotificationType' => 'IPNCHANGE'];

        $this->postJson('/api/providers/pesapal/ipn', $ipn)->assertOk()
            ->assertExactJson(['orderNotificationType' => 'IPNCHANGE', 'orderTrackingId' => $t->provider_reference, 'orderMerchantReference' => $t->merchant_reference, 'status' => 200]);
        $this->assertSame('pending', Payment::find($id)->status, 'INVALID is not paid');

        $this->pesapal['status_code'] = 1;
        $this->postJson('/api/providers/pesapal/ipn', $ipn)->assertOk();
        $this->getJson('/api/providers/pesapal/ipn?'.http_build_query($ipn))->assertOk(); // duplicate, as GET
        $payment = Payment::find($id);
        $this->assertSame(['confirmed', 'PSP-CONF-1', 'Visa'], [$payment->status, $payment->provider_reference, $t->refresh()->payment_method]);
        $this->assertSame(1, $this->receipts());
    }

    public function test_an_ipn_for_an_unknown_or_mismatched_order_changes_nothing(): void
    {
        $id = $this->payCard()->json('id');
        $t = ProviderTransaction::where('payment_id', $id)->sole();
        $this->pesapal['status_code'] = 1;
        $calls = $this->statusCalls;
        $this->postJson('/api/providers/pesapal/ipn', ['OrderTrackingId' => 'NOPE', 'OrderMerchantReference' => 'x', 'OrderNotificationType' => 'IPNCHANGE'])->assertOk()->assertJsonPath('status', 200);
        $this->postJson('/api/providers/pesapal/ipn', ['OrderTrackingId' => $t->provider_reference, 'OrderMerchantReference' => 'someone-else', 'OrderNotificationType' => 'IPNCHANGE'])->assertOk();
        $this->assertSame($calls, $this->statusCalls);
        $this->assertSame('pending', Payment::find($id)->status);
    }

    public function test_the_customer_return_page_proves_nothing_but_triggers_a_check(): void
    {
        $id = $this->payCard()->json('id');
        $t = ProviderTransaction::where('payment_id', $id)->sole();
        $this->get('/payments/return/pesapal?'.http_build_query(['OrderTrackingId' => $t->provider_reference, 'OrderMerchantReference' => $t->merchant_reference, 'OrderNotificationType' => 'CALLBACKURL']))
            ->assertOk()->assertSee('being verified')->assertDontSee((string) $t->amount);
        $this->assertSame('pending', Payment::find($id)->status);

        $this->pesapal['status_code'] = 2;
        $this->travel(10)->seconds();
        $this->get('/payments/return/pesapal?'.http_build_query(['OrderTrackingId' => $t->provider_reference, 'OrderMerchantReference' => $t->merchant_reference]))->assertOk();
        $this->assertSame('failed', Payment::find($id)->status);
    }

    public function test_a_refused_order_fails_and_a_submission_timeout_fails_once_it_cannot_be_paid(): void
    {
        $this->submitResponse = Http::response(['order_tracking_id' => null, 'error' => ['error_type' => 'api_error', 'code' => 'invalid_currency', 'message' => 'Currency not supported'], 'status' => '500']);
        $this->payCard()->assertCreated()->assertJsonPath('status', 'failed')->assertJsonPath('provider.reason', 'invalid_currency Currency not supported');

        $order = $this->sentOrderOn(5);
        $this->submitResponse = Http::failedConnection();
        $id = $this->actingAs($this->cashier)->pay($order->id, 'card', 14_850, ['payer_email' => 'guest@example.test'])->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $this->travel(11)->minutes();
        $this->artisan('payments:reconcile');
        $this->assertSame('failed', Payment::find($id)->status, 'no payment page was ever given: nobody can pay it');
    }

    // ── Refunds ──

    private function confirmedCard(int $amount = 14_850, string $method = 'Visa'): Payment
    {
        $this->pesapal = [...$this->pesapal, 'status_code' => 1, 'amount' => $amount, 'payment_method' => $method];
        $id = $this->payCard($amount)->json('id');
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $id)->sole(), 'test');

        return Payment::findOrFail($id);
    }

    public function test_a_card_payment_is_refunded_through_pesapal_once_and_only_verified_completion_counts(): void
    {
        $payment = $this->confirmedCard(10_000); // part payment: the bill stays open, so a reversal is allowed
        $this->actingAs($this->supervisor)->openShift($this->supervisor);
        $reversal = $this->reverse($payment->id, 4_000)->assertCreated()->json('id');
        $this->getJson("/api/orders/{$this->orderId}/billing")->assertJsonPath('bills.0.reversals.0.auto_refund_blocker', null);

        $this->postJson("/api/reversals/{$reversal}/provider-refund")->assertOk()->assertJsonPath('refund_status', 'refund_requested');
        $refund = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/api/Transactions/RefundRequest'));
        $this->assertSame(['PSP-CONF-1', '4000', 'merchant@example.test'], [$refund['confirmation_code'], $refund['amount'], $refund['username']]);
        $this->assertSame('refund_requested', PaymentReversal::find($reversal)->refund_status, 'accepted is not refunded');

        // A second reversal on the same payment cannot go through Pesapal again: one refund per payment.
        $second = $this->reverse($payment->id, 1_000)->assertCreated()->json('id');
        $this->postJson("/api/reversals/{$second}/provider-refund")->assertStatus(409)->assertJsonPath('code', 'refund_not_possible');
        $this->assertSame('refund_due', PaymentReversal::find($second)->refund_status);

        // Still owed to the customer: the requested 4 000 (not refunded yet) and the 1 000 not sent.
        $this->getJson('/api/day-close')->assertJsonPath('report.money.refunds_due', 5_000)->assertJsonPath('report.money.refunds_requested', 4_000);

        // A partial refund cannot be recognised in the status: staff record it once done.
        $this->postJson("/api/reversals/{$reversal}/refunded", ['refund_reference' => 'PSP-RF-1'])->assertOk()->assertJsonPath('refund_status', 'refunded');
        $this->assertSame('completed', ProviderRefund::sole()->state);
    }

    public function test_mobile_money_through_pesapal_refunds_in_full_only_and_completion_is_read_from_the_status(): void
    {
        $payment = $this->confirmedCard(10_000, 'MTNRW');
        $this->actingAs($this->supervisor)->openShift($this->supervisor);
        $part = $this->reverse($payment->id, 4_000)->json('id');
        $this->postJson("/api/reversals/{$part}/provider-refund")->assertStatus(409);
        $this->assertStringContainsString('only be refunded in full', $this->postJson("/api/reversals/{$part}/provider-refund")->json('message'));

        $order = $this->sentOrderOn(7);
        $this->pesapal = [...$this->pesapal, 'status_code' => 1, 'confirmation_code' => 'PSP-CONF-2'];
        $full = $this->actingAs($this->cashier)->pay($order->id, 'card', 10_000, ['payer_phone' => '0788123456'])->json('id');
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $full)->sole(), 'test');
        $reversal = $this->actingAs($this->supervisor)->reverse($full, 10_000)->assertCreated()->json('id');
        $this->postJson("/api/reversals/{$reversal}/provider-refund")->assertOk();

        $this->pesapal['status_code'] = 3; // REVERSED
        $this->travel(2)->minutes();
        $this->artisan('payments:reconcile')->expectsOutputToContain('refund request(s)');
        $this->assertSame(['refunded', 'provider'], [PaymentReversal::find($reversal)->refund_status, PaymentReversal::find($reversal)->refund_source]);
    }

    public function test_a_refused_or_unanswered_refund_is_never_shown_as_refunded(): void
    {
        $payment = $this->confirmedCard(10_000);
        $this->actingAs($this->supervisor)->openShift($this->supervisor);
        $this->refundResponse = Http::response(['status' => '500', 'message' => 'Refund not allowed'], 200);
        $refused = $this->reverse($payment->id, 2_000)->json('id');
        $this->postJson("/api/reversals/{$refused}/provider-refund")->assertOk()->assertJsonPath('refund_status', 'refund_failed');
        $this->postJson("/api/reversals/{$refused}/refunded", ['refund_reference' => 'MANUAL-9'])->assertOk()->assertJsonPath('refund_status', 'refunded');

        $order = $this->sentOrderOn(8);
        $this->pesapal = [...$this->pesapal, 'status_code' => 1, 'confirmation_code' => 'PSP-CONF-3'];
        $other = $this->actingAs($this->cashier)->pay($order->id, 'card', 10_000, ['payer_phone' => '0788123456'])->json('id');
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $other)->sole(), 'test');
        $this->refundResponse = Http::failedConnection();
        $unknown = $this->actingAs($this->supervisor)->reverse($other, 10_000)->json('id');
        $this->postJson("/api/reversals/{$unknown}/provider-refund")->assertOk()->assertJsonPath('refund_status', 'refund_requested');
        $this->assertTrue(ReconciliationIncident::where('payment_id', $other)->where('kind', 'refund_unverified')->exists());
        $this->postJson("/api/reversals/{$unknown}/provider-refund")->assertStatus(409); // never sent twice
    }

    public function test_mtn_refunds_stay_manual(): void
    {
        $id = $this->payMomo(['amount' => 10_000])->json('id');
        Payment::find($id); // 14 850 requested by payMomo; use a part payment instead
        $this->mtn['status'] = 'SUCCESSFUL';
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $id)->sole(), 'test');
        $order = $this->sentOrderOn(6);
        $this->mtn = [...$this->mtn, 'status' => 'SUCCESSFUL', 'amount' => '10000', 'financialTransactionId' => '7775555'];
        $part = $this->actingAs($this->cashier)->pay($order->id, 'momo', 10_000, ['payer_phone' => '0788123456'])->json('id');
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $part)->sole(), 'test');
        $this->actingAs($this->supervisor)->openShift($this->supervisor);
        $reversal = $this->reverse($part, 1_000)->assertCreated()->json('id');
        $this->postJson("/api/reversals/{$reversal}/provider-refund")->assertStatus(409);
        $this->assertStringContainsString('MTN merchant portal', $this->postJson("/api/reversals/{$reversal}/provider-refund")->json('message'));
        $this->postJson("/api/reversals/{$reversal}/refunded", ['refund_reference' => 'MTN-RF-77'])->assertOk()->assertJsonPath('refund_status', 'refunded');
        $this->assertSame(['manual', 'MTN-RF-77'], [PaymentReversal::find($reversal)->refund_source, PaymentReversal::find($reversal)->refund_reference]);
    }

    public function test_the_database_allows_one_pesapal_refund_per_payment(): void
    {
        $payment = $this->confirmedCard(10_000);
        $this->actingAs($this->supervisor)->openShift($this->supervisor);
        $a = $this->reverse($payment->id, 1_000)->json('id');
        $b = $this->reverse($payment->id, 1_000)->json('id');
        ProviderRefund::create(['payment_reversal_id' => $a, 'payment_id' => $payment->id, 'provider' => 'pesapal', 'amount' => 1_000, 'state' => 'requested', 'requested_by' => $this->supervisor->id]);
        $this->expectException(QueryException::class);
        ProviderRefund::create(['payment_reversal_id' => $b, 'payment_id' => $payment->id, 'provider' => 'pesapal', 'amount' => 1_000, 'state' => 'requested', 'requested_by' => $this->supervisor->id]);
    }

    // ── Management, permissions, day close ──

    public function test_management_view_and_actions_need_their_permissions_and_are_audited(): void
    {
        $id = $this->payMomo()->json('id');
        $this->mtn = [...$this->mtn, 'status' => 'SUCCESSFUL', 'amount' => '1'];
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $id)->sole(), 'test');
        $incident = ReconciliationIncident::sole();

        $this->actingAs($this->cashier)->getJson('/api/payments/electronic')->assertForbidden();
        $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution' => 'no_action', 'note' => 'x'])->assertForbidden();
        $this->postJson("/api/payments/{$id}/check")->assertOk(); // the cashier may check their payment

        $view = $this->actingAs($this->manager)->getJson('/api/payments/electronic')->assertOk()->json();
        $this->assertSame(['amount_mismatch', 'open'], [$view['incidents'][0]['kind'], $view['incidents'][0]['status']]);
        $this->assertSame($id, $view['pending'][0]['id']);
        $this->assertSame(['momo' => true, 'card' => true], $view['automatic']);

        $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution' => 'no_action'])->assertJsonValidationErrors('note');
        $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution' => 'provider_corrected', 'note' => 'MTN support confirmed 14 850'])->assertOk()->assertJsonPath('status', 'resolved');
        $this->postJson("/api/incidents/{$incident->id}/resolve", ['resolution' => 'no_action', 'note' => 'again'])->assertStatus(409);
        $this->assertTrue(AuditLog::where('action', 'payment.incident_resolved')->where('user_id', $this->manager->id)->exists());
        $this->assertTrue(AuditLog::where('action', 'payment.provider_requested')->where('user_id', $this->cashier->id)->exists());
    }

    public function test_provider_payments_reconcile_in_the_day_close(): void
    {
        $id = $this->payMomo()->json('id');
        $this->actingAs($this->supervisor)->getJson('/api/day-close')->assertJsonPath('report.pending_payments', 1);
        $this->mtn['status'] = 'SUCCESSFUL';
        app(ProviderVerifier::class)->verify(ProviderTransaction::where('payment_id', $id)->sole(), 'test');

        $report = $this->getJson('/api/day-close')->json('report');
        $this->assertSame([0, 14_850, 14_850, true], [$report['pending_payments'], $report['money']['by_method']['momo']['received'], $report['sales']['paid'], $report['reconciliation']['ok']]);
    }
}

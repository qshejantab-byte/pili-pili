<?php

namespace App\Services\Payments\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared plumbing: environment safety, timeouts, token caching and safe errors.
 *
 * - Production is used only when the provider is configured for it AND APP_ENV=production AND
 *   PAYMENTS_ALLOW_LIVE=true. A development machine can never send a live request by accident.
 * - Tokens are cached until shortly before they expire; a lock stops two workers fetching at once.
 * - Errors and logs carry the endpoint and status, never credentials, tokens or full bodies.
 */
abstract class HttpProvider implements PaymentProvider
{
    /** @return array<string, mixed> */
    protected function config(): array
    {
        return config("payments.{$this->key()}");
    }

    public function environment(): string
    {
        return $this->config()['environment'] === 'production' ? 'production' : 'sandbox';
    }

    public function currency(): string
    {
        return strtoupper((string) $this->config()['currency']);
    }

    public function ready(): bool
    {
        return (bool) $this->config()['enabled'] && $this->missingSettings() === [] && $this->liveAllowed();
    }

    /** @return list<string> names of required settings that are empty */
    abstract public function missingSettings(): array;

    protected function liveAllowed(): bool
    {
        return $this->environment() === 'sandbox' || (app()->environment('production') && config('payments.allow_live'));
    }

    protected function baseUrl(): string
    {
        if (! $this->liveAllowed()) {
            throw new ProviderUnavailable("{$this->key()}: production requests are blocked outside a live deployment.");
        }
        $url = $this->config()['base_url'][$this->environment()] ?? null;
        if (! $url) {
            throw new ProviderUnavailable("{$this->key()}: no base URL configured for {$this->environment()}.");
        }

        return rtrim($url, '/');
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout(config('payments.http_timeout'))
            ->connectTimeout(min(10, config('payments.http_timeout')));
    }

    /**
     * Runs a request; connection problems and 5xx answers become ProviderUnavailable (outcome unknown).
     *
     * @param  callable(): Response  $send
     */
    protected function send(string $what, callable $send): Response
    {
        try {
            $response = $send();
        } catch (ConnectionException) {
            $this->logIssue($what, 'timeout or connection failure');
            throw new ProviderUnavailable("{$this->key()}: {$what} did not answer (timeout or connection failure).");
        } catch (Throwable $e) {
            $this->logIssue($what, class_basename($e));
            throw new ProviderUnavailable("{$this->key()}: {$what} failed ({$this->safe(class_basename($e))}).");
        }
        if ($response->serverError()) {
            $this->logIssue($what, "HTTP {$response->status()}");
            throw new ProviderUnavailable("{$this->key()}: {$what} answered HTTP {$response->status()}.");
        }

        return $response;
    }

    /**
     * @param  callable(): array{0: string, 1: int}  $fetch  returns [token, seconds valid]
     */
    protected function cachedToken(callable $fetch): string
    {
        $key = "payments.token.{$this->key()}.{$this->environment()}";
        if ($token = Cache::get($key)) {
            return $token;
        }

        return Cache::lock("{$key}.lock", 20)->block(15, function () use ($key, $fetch) {
            if ($token = Cache::get($key)) {
                return $token;
            }
            [$token, $seconds] = $fetch();
            Cache::put($key, $token, max(30, $seconds - 60));

            return $token;
        });
    }

    protected function forgetToken(): void
    {
        Cache::forget("payments.token.{$this->key()}.{$this->environment()}");
    }

    protected function safe(?string $text, int $max = 200): string
    {
        return mb_substr(preg_replace('/[\r\n\t]+/', ' ', (string) $text), 0, $max);
    }

    private function logIssue(string $what, string $issue): void
    {
        Log::warning('Payment provider unavailable', ['provider' => $this->key(), 'environment' => $this->environment(), 'call' => $what, 'issue' => $issue]);
    }
}

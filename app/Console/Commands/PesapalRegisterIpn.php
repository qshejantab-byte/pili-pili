<?php

namespace App\Console\Commands;

use App\Services\Payments\Providers\PesapalProvider;
use App\Services\Payments\Providers\ProviderUnavailable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Registers the IPN URL with Pesapal once per environment and prints the ipn_id to put in PESAPAL_IPN_ID.
 * An IPN already registered for the same URL is reused: nothing is registered twice.
 */
#[Signature('payments:pesapal-register-ipn')]
#[Description('Register (or find) the Pesapal IPN URL and print its notification id')]
class PesapalRegisterIpn extends Command
{
    public function handle(PesapalProvider $pesapal): int
    {
        if (! $pesapal->canAuthenticate()) {
            $this->error('Set PESAPAL_CONSUMER_KEY and PESAPAL_CONSUMER_SECRET first (production also needs a live deployment and PAYMENTS_ALLOW_LIVE=true).');

            return self::FAILURE;
        }
        $url = $pesapal->ipnUrl();
        if (! str_starts_with($url, 'https://')) {
            $this->error("The IPN URL must be public HTTPS: {$url}. Set PESAPAL_PUBLIC_URL.");

            return self::FAILURE;
        }
        try {
            $existing = collect($pesapal->ipnList())->firstWhere('url', $url);
            $ipn = $existing ?? $pesapal->registerIpn($url);
        } catch (ProviderUnavailable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($existing ? 'Already registered' : 'Registered')." ({$pesapal->environment()}): {$url}");
        $this->line("PESAPAL_IPN_ID={$ipn['ipn_id']}");

        return self::SUCCESS;
    }
}

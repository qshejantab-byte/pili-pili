<?php

namespace App\Console\Commands;

use App\Services\Stock\StockLedger;
use Illuminate\Console\Command;

/** Phase 8: checks that every stock balance equals the sum of its movements (docs/STOCK.md → Troubleshooting). */
class StockCheck extends Command
{
    protected $signature = 'stock:check';

    protected $description = 'Check that every stock balance matches its movement ledger';

    public function handle(): int
    {
        $problems = StockLedger::mismatches();
        if ($problems === []) {
            $this->info('Stock ledger OK: every balance equals the sum of its movements.');

            return self::SUCCESS;
        }
        $this->error('These stock balances do not match their movements:');
        $this->table(['id', 'name', 'balance', 'sum of movements'], $problems);

        return self::FAILURE;
    }
}

<?php

namespace Database\Seeders;

use App\Models\Agent;
use App\Models\Category;
use App\Models\Department;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Printer;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\Role;
use App\Models\Setting;
use App\Models\TableAssignment;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DEMO DATA for trying printing locally: never run it on a real venue.
 *
 *   php artisan migrate:fresh
 *   php artisan db:seed --class=PrintingDemoSeeder
 *
 * Creates a venue, staff with known PINs, two print services (agent config files written to
 * storage/app/demo-agents/), one printer of every connection type, a department and items for each,
 * and orders in every print state (printed, waiting, retrying, failed, moved to the backup, reprinted,
 * draft items not sent yet). Orders go through OrderService, exactly like the app.
 *
 * The three network printers point at 127.0.0.1:9101-9103, so the printer simulator can stand in for them:
 *   php agent/bin/fake-printer --port=9101 --out=storage/fake-printers/kitchen
 */
class PrintingDemoSeeder extends Seeder
{
    /** username => [name, role, PIN] */
    private const STAFF = [
        'owner' => ['Demo Owner', null, '4826'],
        'manager' => ['Grace Manager', 'Manager', '5937'],
        'alice' => ['Alice Waiter', 'Waiter', '6148'],
        'bruno' => ['Bruno Waiter', 'Waiter', '7259'],
        'chris' => ['Chris Bartender', 'Bartender', '8361'],
        'diane' => ['Diane Cashier', 'Cashier', '9472'],
    ];

    public function run(OrderService $orders): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('PrintingDemoSeeder creates demo staff with known PINs: never run it in production.');
        }
        if (User::query()->exists()) {
            throw new RuntimeException('The database already has users. Run "php artisan migrate:fresh" first (this deletes everything).');
        }

        // ── Venue, roles, staff ──
        Setting::create(['venue_name' => 'Pili Demo Venue', 'default_locale' => 'en', 'ticket_locale' => 'en']);
        Permission::syncCatalog();
        foreach (PermissionCatalog::STARTER_ROLES as $name => $keys) {
            Role::firstOrCreate(['name' => $name])->permissions()->sync(Permission::idsFor($keys));
        }
        // The PDF's workflow has waiters reprint one item: give the demo waiters that permission.
        Role::where('name', 'Waiter')->first()->permissions()->syncWithoutDetaching(Permission::idsFor(['orders.reprint']));

        $users = [];
        foreach (self::STAFF as $username => [$name, $role, $pin]) {
            $user = new User(['name' => $name, 'username' => $username, 'locale' => 'en']);
            $user->pin_hash = Hash::make($pin);
            $user->is_owner = $role === null;
            $user->role_id = $role ? Role::where('name', $role)->value('id') : null;
            $user->save();
            $users[$username] = $user;
        }
        $owner = $users['owner'];

        // ── Print services (agents) ──
        $agentDir = storage_path('app/demo-agents');
        @mkdir($agentDir, 0700, true);
        $agents = [];
        foreach (['Bar PC', 'Kitchen PC'] as $name) {
            $agent = Agent::create(['name' => $name, 'created_by' => $owner->id]);
            $token = $agent->createToken('agent', [Agent::TOKEN_ABILITY])->plainTextToken;
            file_put_contents($agentDir.'/'.Str::slug($name).'.json', json_encode([
                'server_url' => rtrim((string) config('app.url'), '/'),
                'token' => $token,
                'data_dir' => $agentDir.'/'.Str::slug($name).'-data',
                'poll_seconds' => 1.5,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $agents[$name] = $agent;
        }
        $agents['Bar PC']->forceFill(['last_seen_at' => now(), 'version' => '1.7.0', 'hostname' => 'BAR-PC'])->save();

        // ── One printer of every kind ──
        $spare = Printer::create(['name' => 'Spare (network)', 'transport' => 'network', 'ip' => '127.0.0.1', 'port' => 9103, 'paper_mm' => 80]);
        $p = [
            'kitchen' => Printer::create(['name' => 'Kitchen (network)', 'transport' => 'network', 'ip' => '127.0.0.1', 'port' => 9101, 'paper_mm' => 80, 'fallback_printer_id' => $spare->id]),
            'bar' => Printer::create(['name' => 'Bar (network)', 'transport' => 'network', 'ip' => '127.0.0.1', 'port' => 9102, 'paper_mm' => 58, 'fallback_printer_id' => $spare->id]),
            'pastry' => Printer::create(['name' => 'Pastry (USB, Windows)', 'transport' => 'usb_spooler', 'address' => 'XP-80C', 'agent_id' => $agents['Kitchen PC']->id, 'paper_mm' => 80, 'fallback_printer_id' => $spare->id]),
            'cashier' => Printer::create(['name' => 'Till (USB, COM3)', 'transport' => 'usb_serial', 'address' => 'COM3', 'baud_rate' => 115200, 'agent_id' => $agents['Bar PC']->id, 'paper_mm' => 80, 'is_cashier' => true]),
            'terrace' => Printer::create(['name' => 'Terrace bar (Bluetooth, COM5)', 'transport' => 'bluetooth_serial', 'address' => 'COM5', 'agent_id' => $agents['Bar PC']->id, 'paper_mm' => 58, 'fallback_printer_id' => $spare->id]),
            'phone' => Printer::create(['name' => 'Room service (phone, Bluetooth)', 'transport' => 'web_bluetooth', 'paper_mm' => 58, 'fallback_printer_id' => $spare->id]),
            'tablet' => Printer::create(['name' => 'Coffee corner (tablet, USB)', 'transport' => 'web_usb', 'paper_mm' => 58]),
        ];

        // Health as the print services and devices last reported it.
        $status = fn (Printer $printer, string $state, ?string $detail) => PrinterStatus::create([
            'printer_id' => $printer->id, 'state' => $state, 'detail' => $detail, 'checked_at' => now(),
            'last_online_at' => $state === 'online' ? now() : now()->subMinutes(12), 'agent_id' => $printer->agent_id,
        ]);
        $status($p['kitchen'], 'online', 'paper ok');
        $status($p['bar'], 'online', 'reachable; paper status not reported');
        $status($spare, 'online', 'paper ok');
        $status($p['pastry'], 'online', 'last ticket printed');
        $status($p['cashier'], 'unknown', 'checked when a ticket prints');
        $status($p['terrace'], 'offline', 'last ticket failed: cannot open COM5: printer off, out of range, not paired, or the port is used by another program');
        $status($p['tablet'], 'online', null);
        // The phone printer has no report: it counts as down, so its new tickets go to the spare printer.

        // ── Departments, menu ──
        $dept = [];
        foreach (['Kitchen' => 'kitchen', 'Pastry' => 'pastry', 'Bar' => 'bar', 'Terrace bar' => 'terrace', 'Room service' => 'phone', 'Coffee' => 'tablet'] as $name => $key) {
            $dept[$key] = Department::create(['name' => $name, 'printer_id' => $p[$key]->id]);
        }
        $food = Menu::create(['name' => 'Food']);
        $drinks = Menu::create(['name' => 'Drinks']);
        $cats = [
            'Mains' => Category::create(['menu_id' => $food->id, 'name' => 'Mains']),
            'Desserts' => Category::create(['menu_id' => $food->id, 'name' => 'Desserts']),
            'Room service' => Category::create(['menu_id' => $food->id, 'name' => 'Room service']),
            'Beer' => Category::create(['menu_id' => $drinks->id, 'name' => 'Beer']),
            'Cocktails' => Category::create(['menu_id' => $drinks->id, 'name' => 'Cocktails']),
            'Coffee' => Category::create(['menu_id' => $drinks->id, 'name' => 'Coffee']),
        ];
        $item = [];
        foreach ([
            ['Brochette', 'Mains', 'kitchen', 3500], ['Steak frites', 'Mains', 'kitchen', 15000], ['Isombe', 'Mains', 'kitchen', 2500], ['Soup of the day', 'Mains', 'kitchen', 4000],
            ['Chocolate cake', 'Desserts', 'pastry', 3000], ['Croissant', 'Desserts', 'pastry', 1500],
            ['Club sandwich', 'Room service', 'phone', 6000],
            ['Primus', 'Beer', 'bar', 1500], ['Mutzig', 'Beer', 'bar', 1800],
            ['Mojito', 'Cocktails', 'terrace', 5000], ['Passion sour', 'Cocktails', 'terrace', 5500],
            ['Latte', 'Coffee', 'tablet', 2500], ['Espresso', 'Coffee', 'tablet', 1500],
        ] as [$name, $cat, $d, $price]) {
            $item[$name] = Item::create(['category_id' => $cats[$cat]->id, 'department_id' => $dept[$d]->id, 'name' => $name, 'base_price' => $price]);
        }

        // ── Tables, assignments ──
        $tables = [];
        foreach (range(1, 8) as $n) {
            $tables[$n] = DiningTable::create(['name' => "T{$n}", 'area' => $n <= 4 ? 'Inside' : 'Terrace', 'seats' => 4]);
        }
        foreach ([1, 2, 3, 4] as $n) {
            $this->assign($users['alice'], $tables[$n], $users['manager']);
        }
        foreach ([5, 6, 7, 8] as $n) {
            $this->assign($users['bruno'], $tables[$n], $users['manager']);
        }

        // ── Orders in every print state ──
        $add = function (User $waiter, Order $order, string $name, int $qty = 1, ?string $note = null) use ($orders, $item) {
            $orders->addLine($waiter, $order, ['item_id' => $item[$name]->id, 'qty' => $qty, 'note' => $note, 'client_uuid' => (string) Str::uuid()]);
        };
        $open = fn (User $waiter, int $table) => $orders->open($waiter, $tables[$table], (string) Str::uuid())[0];
        $jobsOf = fn (Order $order) => PrintJob::where('order_id', $order->id)->orderBy('id')->get();
        $alice = $users['alice'];
        $bruno = $users['bruno'];

        // T1: the PDF scenario. Steak + Fries-style kitchen items, a cake, a beer: all printed. Then a late soup (batch 2,
        // still waiting) and an item reprinted alone. One draft item not sent yet.
        $t1 = $open($alice, 1);
        $add($alice, $t1, 'Steak frites', 1, 'medium rare');
        $add($alice, $t1, 'Brochette', 2);
        $add($alice, $t1, 'Chocolate cake');
        $add($alice, $t1, 'Primus', 2);
        $orders->send($alice, $t1, (string) Str::uuid());
        $jobsOf($t1)->each(fn (PrintJob $j) => $this->printed($j));
        $add($alice, $t1, 'Soup of the day');
        $orders->send($alice, $t1, (string) Str::uuid(), note: 'serve with the mains');
        $brochette = OrderItem::where('order_id', $t1->id)->where('item_name', 'Brochette')->first();
        $orders->reprintLine($alice, $t1, $brochette, (string) Str::uuid());
        $add($alice, $t1, 'Isombe');

        // T2: a mixed order where the Bar printer keeps failing (retrying) and the kitchen ticket printed.
        $t2 = $open($alice, 2);
        $add($alice, $t2, 'Isombe');
        $add($alice, $t2, 'Mutzig', 3);
        $orders->send($alice, $t2, (string) Str::uuid());
        foreach ($jobsOf($t2) as $job) {
            $job->printer_id === $p['bar']->id
                ? $job->forceFill(['status' => 'queued', 'attempts' => 2, 'last_error' => 'connect: timed out', 'available_at' => now()->addSeconds(15)])->save()
                : $this->printed($job);
        }

        // T3: three draft items only, ready to test "Send now" on one item and "Send" for the rest.
        $t3 = $open($alice, 3);
        $add($alice, $t3, 'Steak frites');
        $add($alice, $t3, 'Croissant', 2);
        $add($alice, $t3, 'Primus');

        // T5: terrace cocktails on the Bluetooth printer (off): the ticket failed for good and was moved to the spare printer.
        $t5 = $open($bruno, 5);
        $add($bruno, $t5, 'Mojito', 2);
        $add($bruno, $t5, 'Passion sour');
        // The terrace printer is reported offline, so Send already routes to the spare: make the dead-then-moved case by hand.
        $p['terrace']->status()->update(['checked_at' => now()->subMinutes(10)]);
        $orders->send($bruno, $t5, (string) Str::uuid());
        $p['terrace']->status()->update(['checked_at' => now()]);
        $original = $jobsOf($t5)->first();
        $moved = PrintJob::create([
            'printer_id' => $spare->id, 'kind' => 'order', 'order_id' => $t5->id, 'send_batch_id' => $original->send_batch_id,
            'copy_no' => 0, 'payload' => $original->payload, 'status' => 'printed', 'printed_at' => now(), 'attempts' => 1,
            'origin_job_id' => $original->id, 'created_by' => $bruno->id,
        ]);
        $original->forceFill([
            'status' => 'dead', 'attempts' => 5, 'dead_at' => now()->subMinute(), 'rerouted_to_job_id' => $moved->id,
            'last_error' => 'cannot open COM5: printer off, out of range, not paired, or the port is used by another program',
        ])->save();

        // T6: coffee on the tablet USB printer (waiting for the tablet) and a room-service order for the phone
        // printer, which went to the spare printer because no phone reported it.
        $t6 = $open($bruno, 6);
        $add($bruno, $t6, 'Latte', 2);
        $add($bruno, $t6, 'Espresso');
        $add($bruno, $t6, 'Club sandwich');
        $orders->send($bruno, $t6, (string) Str::uuid());

        // T7: a kitchen ticket that failed for good with no backup left to take it (shows in "Tickets that need attention").
        $t7 = $open($bruno, 7);
        $add($bruno, $t7, 'Croissant', 3);
        $orders->send($bruno, $t7, (string) Str::uuid());
        $jobsOf($t7)->first()->forceFill(['status' => 'dead', 'attempts' => 5, 'dead_at' => now(), 'last_error' => 'the printer did not take the ticket within 20 s (off or unplugged?); ticket removed from the Windows queue'])->save();

        // A test page waiting for the Till printer.
        PrintJob::create([
            'printer_id' => $p['cashier']->id, 'kind' => 'test', 'status' => 'queued', 'created_by' => $owner->id,
            'payload' => ['type' => 'test', 'printer' => $p['cashier']->name, 'ip' => null, 'port' => null, 'location' => $p['cashier']->location(),
                'paper_mm' => 80, 'chars_per_line' => 48, 'codepage' => 'cp858', 'locale' => 'en', 'venue' => 'Pili Demo Venue',
                'requested_by' => $owner->name, 'requested_at' => now()->toIso8601String()],
        ]);

        $this->report($agentDir);
    }

    private function assign(User $user, DiningTable $table, User $by): void
    {
        TableAssignment::create(['dining_table_id' => $table->id, 'user_id' => $user->id, 'assigned_by' => $by->id, 'started_at' => now()]);
    }

    private function printed(PrintJob $job): void
    {
        $job->forceFill(['status' => 'printed', 'attempts' => 1, 'printed_at' => now()])->save();
    }

    private function report(string $agentDir): void
    {
        $out = $this->command;
        if ($out === null) {
            return;
        }
        $out->info('Printing demo data created.');
        $out->table(['Username', 'Name', 'Role', 'PIN'], collect(self::STAFF)->map(fn ($s, $u) => [$u, $s[0], $s[1] ?? 'Owner', $s[2]])->values()->all());
        $out->line('Print service configs (with their tokens): '.$agentDir);
        $out->line('Network printers: 127.0.0.1:9101 kitchen, :9102 bar, :9103 spare. Simulate them with:');
        $out->line('  php agent/bin/fake-printer --port=9101 --out=storage/fake-printers/kitchen');
        $out->line('Then run a print service: php agent/bin/pili-agent once --config='.$agentDir.DIRECTORY_SEPARATOR.'bar-pc.json');
    }
}

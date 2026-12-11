<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\PrinterStatus;
use App\Models\PrintJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PiliAgent\EscPos\TextPreview;
use PiliAgent\EscPos\TicketComposer;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/**
 * Item-level printing ("Reliable Multi-Printer Order Printing" §2): send one item now, reprint one item alone,
 * and each item's own print status on the waiter screen.
 */
class ItemPrintingTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    private User $waiterUser;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
        $this->waiterUser = $this->waiter(['orders.reprint'], $this->t1);
        $this->orderId = $this->openOrder($this->waiterUser, $this->t1);
    }

    private function lineId(string $name): int
    {
        return OrderItem::where('order_id', $this->orderId)->where('item_name', $name)->latest('id')->value('id');
    }

    private function reprint(int $lineId, ?string $requestId = null)
    {
        return $this->postJson("/api/orders/{$this->orderId}/items/{$lineId}/reprint", ['request_id' => $requestId ?? (string) Str::uuid()]);
    }

    public function test_send_this_item_sends_only_the_chosen_draft_items(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->addLine($this->orderId, $this->primus);
        $this->addLine($this->orderId, $this->cake);

        $this->postJson("/api/orders/{$this->orderId}/send", ['client_uuid' => (string) Str::uuid(), 'line_ids' => [$this->lineId('Primus')]])
            ->assertCreated()->assertJsonPath('order.draft_count', 2);

        $this->assertSame('sent', OrderItem::find($this->lineId('Primus'))->status);
        $this->assertSame('draft', OrderItem::find($this->lineId('Brochette'))->status);
        $jobs = PrintJob::all();
        $this->assertCount(1, $jobs);
        $this->assertSame($this->barPrinter->id, $jobs[0]->printer_id);
        $this->assertSame(['Primus'], array_column($jobs[0]->payload['sections'][0]['lines'], 'name'));

        // The rest goes with the next ordinary Send, as batch 2.
        $this->send($this->orderId)->assertCreated()->assertJsonPath('order.draft_count', 0);
        $this->assertSame(2, PrintJob::latest('id')->first()->payload['batch']['sequence']);
    }

    public function test_send_this_item_refuses_an_item_already_sent_or_from_another_order(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId)->assertCreated();

        $this->postJson("/api/orders/{$this->orderId}/send", ['client_uuid' => (string) Str::uuid(), 'line_ids' => [$this->lineId('Brochette')]])
            ->assertStatus(409)->assertJsonPath('code', 'nothing_to_send');

        $other = $this->openOrder($this->waiter([], $this->t2), $this->t2);
        $this->addLine($other, $this->primus);
        $foreign = OrderItem::where('order_id', $other)->value('id');
        $this->actingAs($this->waiterUser)->postJson("/api/orders/{$this->orderId}/send", ['client_uuid' => (string) Str::uuid(), 'line_ids' => [$foreign]])
            ->assertStatus(409)->assertJsonPath('code', 'nothing_to_send');
        $this->assertSame('draft', OrderItem::find($foreign)->status);
    }

    public function test_reprint_one_item_prints_only_that_item_headed_reprint(): void
    {
        $this->addLine($this->orderId, $this->brochette, 2);
        $this->addLine($this->orderId, $this->isombe);
        $this->addLine($this->orderId, $this->primus);
        $this->send($this->orderId)->assertCreated();

        $response = $this->reprint($this->lineId('Isombe'))->assertCreated();
        $job = PrintJob::findOrFail($response->json('print_job_id'));

        $this->assertSame($this->kitchenPrinter->id, $job->printer_id);
        $this->assertSame($this->lineId('Isombe'), $job->order_item_id);
        $this->assertTrue($job->payload['reprint']);
        $this->assertSame([['qty' => 1, 'name' => 'Isombe', 'note' => null]], $job->payload['sections'][0]['lines']);
        $this->assertSame(1, $job->copy_no);

        $text = implode("\n", (new TextPreview)->render((new TicketComposer)->compose($job->payload)));
        $this->assertStringContainsString('***REPRINT***', str_replace(' ', '', $text), 'double-width heading');
        $this->assertStringContainsString('1 x Isombe', $text);
        $this->assertStringNotContainsString('Brochette', $text);

        $this->assertSame(1, AuditLog::where('action', 'order.item_reprinted')->count());
    }

    public function test_a_double_tap_on_reprint_creates_one_ticket(): void
    {
        $this->addLine($this->orderId, $this->primus);
        $this->send($this->orderId)->assertCreated();
        $request = (string) Str::uuid();

        $first = $this->reprint($this->lineId('Primus'), $request)->assertCreated()->json('print_job_id');
        $second = $this->reprint($this->lineId('Primus'), $request)->assertCreated()->json('print_job_id');

        $this->assertSame($first, $second);
        $this->assertSame(2, PrintJob::count());
    }

    public function test_reprint_needs_the_permission_and_a_sent_item(): void
    {
        $this->addLine($this->orderId, $this->primus);
        $this->reprint($this->lineId('Primus'))->assertStatus(409)->assertJsonPath('code', 'item_not_sent');

        $this->send($this->orderId)->assertCreated();
        $plain = $this->waiter();
        $this->actingAs($plain)->postJson("/api/orders/{$this->orderId}/items/{$this->lineId('Primus')}/reprint", ['request_id' => (string) Str::uuid()])
            ->assertForbidden();
    }

    public function test_reprint_goes_to_the_backup_when_the_printer_is_down(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId)->assertCreated();
        PrinterStatus::create(['printer_id' => $this->kitchenPrinter->id, 'state' => 'offline', 'checked_at' => now()]);

        $job = PrintJob::findOrFail($this->reprint($this->lineId('Brochette'))->assertCreated()->json('print_job_id'));

        $this->assertSame($this->sparePrinter->id, $job->printer_id);
    }

    public function test_each_sent_item_shows_its_own_ticket_status(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->addLine($this->orderId, $this->primus);
        $this->addLine($this->orderId, $this->cake);
        $order = $this->send($this->orderId)->assertCreated()->json('order');

        $lines = collect($order['lines'])->keyBy('item_name');
        $this->assertSame('Kitchen printer', $lines['Brochette']['print']['printer']);
        $this->assertSame('queued', $lines['Brochette']['print']['status']);
        $this->assertSame('Bar printer', $lines['Primus']['print']['printer']);

        $bar = PrintJob::where('printer_id', $this->barPrinter->id)->first();
        $bar->forceFill(['status' => 'printed', 'printed_at' => now()])->save();
        $kitchen = PrintJob::where('printer_id', $this->kitchenPrinter->id)->first();
        $kitchen->forceFill(['status' => 'queued', 'attempts' => 2, 'last_error' => 'connect: timed out'])->save();

        $lines = collect($this->getJson("/api/orders/{$this->orderId}")->assertOk()->json('lines'))->keyBy('item_name');
        $this->assertSame('printed', $lines['Primus']['print']['status']);
        $this->assertSame(2, $lines['Brochette']['print']['attempts']);
        $this->assertSame('connect: timed out', $lines['Brochette']['print']['error']);
        $this->assertFalse($lines['Brochette']['print']['reprint']);

        // After a reprint of one item, that item follows its new ticket; the others keep theirs.
        $this->reprint($this->lineId('Cake'))->assertCreated();
        $lines = collect($this->getJson("/api/orders/{$this->orderId}")->json('lines'))->keyBy('item_name');
        $this->assertTrue($lines['Cake']['print']['reprint']);
        $this->assertSame(0, $lines['Cake']['print']['attempts']);
        $this->assertFalse($lines['Brochette']['print']['reprint']);
    }

    public function test_an_item_follows_its_ticket_to_the_backup_printer(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId)->assertCreated();
        $original = PrintJob::firstOrFail();
        $copy = PrintJob::create([
            'printer_id' => $this->sparePrinter->id, 'kind' => 'order', 'order_id' => $this->orderId, 'send_batch_id' => $original->send_batch_id,
            'copy_no' => 0, 'payload' => $original->payload, 'status' => 'printed', 'origin_job_id' => $original->id, 'created_by' => $this->waiterUser->id,
        ]);
        $original->forceFill(['status' => 'dead', 'rerouted_to_job_id' => $copy->id])->save();

        $line = collect($this->getJson("/api/orders/{$this->orderId}")->json('lines'))->firstWhere('item_name', 'Brochette');
        $this->assertSame('Spare', $line['print']['printer']);
        $this->assertSame('printed', $line['print']['status']);
    }
}

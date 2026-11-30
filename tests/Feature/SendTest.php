<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\SendBatch;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\ServiceFixtures;
use Tests\TestCase;

/** Phase 2 "done when": an order sent from a phone creates the correct jobs per department and printer. */
class SendTest extends TestCase
{
    use RefreshDatabase;
    use ServiceFixtures;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedService();
        $this->setting()->update(['ticket_locale' => 'fr']);
        $waiter = $this->waiter(['orders.reprint'], $this->t1);
        $waiter->update(['name' => 'Alice']);
        $this->orderId = $this->openOrder($waiter, $this->t1);
    }

    private function setting(): Setting
    {
        return Setting::current();
    }

    public function test_send_creates_one_job_per_printer_with_department_sections(): void
    {
        $this->addLine($this->orderId, $this->brochette, 2, ['note' => 'no chilli']);
        $this->addLine($this->orderId, $this->cake);
        $this->addLine($this->orderId, $this->primus, 3);

        $response = $this->send($this->orderId)->assertCreated()->assertJsonPath('replayed', false);
        $response->assertJsonPath('order.draft_count', 0)->assertJsonPath('order.total', 13500);

        $this->assertSame(3, OrderItem::where('status', 'sent')->where('send_batch_id', $response->json('batch_id'))->count());
        $jobs = PrintJob::orderBy('id')->get();
        $this->assertCount(2, $jobs, 'Kitchen and Pastry share the kitchen printer');

        $kitchen = $jobs->firstWhere('printer_id', $this->kitchenPrinter->id)->payload;
        $this->assertSame(['Kitchen', 'Pastry'], array_column($kitchen['sections'], 'department'));
        $this->assertSame([['qty' => 2, 'name' => 'Brochette', 'note' => 'no chilli']], $kitchen['sections'][0]['lines']);
        $this->assertSame('T1', $kitchen['table']['name']);
        $this->assertSame('Alice', $kitchen['waiter']);
        $this->assertSame(1, $kitchen['order']['number']);
        $this->assertSame('fr', $kitchen['locale']);
        $this->assertSame(48, $kitchen['chars_per_line']);
        $this->assertSame(0, $kitchen['copy']);
        $this->assertArrayNotHasKey('unit_price', $kitchen['sections'][0]['lines'][0], 'tickets carry no prices');

        $bar = $jobs->firstWhere('printer_id', $this->barPrinter->id)->payload;
        $this->assertSame(32, $bar['chars_per_line']);
        $this->assertSame([['qty' => 3, 'name' => 'Primus', 'note' => null]], $bar['sections'][0]['lines']);
        $this->assertTrue($jobs->every(fn (PrintJob $j) => $j->status === 'queued' && $j->kind === 'order' && $j->copy_no === 0));

        $log = AuditLog::where('action', 'order.sent')->first();
        $this->assertCount(3, $log->after['lines']);
        $this->assertCount(2, $log->context['print_jobs']);
    }

    public function test_a_second_send_only_sends_new_items(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId)->assertCreated();
        $this->addLine($this->orderId, $this->primus);

        $this->send($this->orderId)->assertCreated();
        $second = PrintJob::latest('id')->first();
        $this->assertSame($this->barPrinter->id, $second->printer_id);
        $this->assertSame(2, $second->payload['batch']['sequence']);
        $this->assertSame(2, PrintJob::count());

        $this->send($this->orderId)->assertStatus(409)->assertJsonPath('code', 'nothing_to_send');
    }

    public function test_pressing_send_twice_sends_once(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $uuid = (string) Str::uuid();

        $first = $this->send($this->orderId, $uuid)->assertCreated()->json('batch_id');
        $this->send($this->orderId, $uuid)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('batch_id', $first);

        $this->assertSame(1, SendBatch::count());
        $this->assertSame(1, PrintJob::count());
        $this->assertSame(1, AuditLog::where('action', 'order.sent')->count());
    }

    public function test_send_uses_the_backup_printer_when_the_main_one_is_off(): void
    {
        $this->kitchenPrinter->update(['active' => false]);
        $this->addLine($this->orderId, $this->brochette);

        $this->send($this->orderId)->assertCreated();
        $job = PrintJob::sole();
        $this->assertSame($this->sparePrinter->id, $job->printer_id);
        $this->assertSame('Spare', $job->payload['printer']);
        $this->assertTrue(AuditLog::where('action', 'order.sent')->first()->context['print_jobs'][0]['rerouted']);
    }

    public function test_nothing_is_sent_when_a_department_has_no_working_printer(): void
    {
        $this->bar->update(['printer_id' => null]);
        $this->addLine($this->orderId, $this->brochette);
        $this->addLine($this->orderId, $this->primus);

        $this->send($this->orderId)->assertUnprocessable()->assertJsonValidationErrors('send')
            ->assertJsonPath('errors.send.0', fn (string $m) => str_contains($m, 'Bar'));

        // All or nothing: the kitchen item was not sent either.
        $this->assertSame(2, OrderItem::where('status', 'draft')->count());
        $this->assertSame(0, PrintJob::count());
        $this->assertSame(0, SendBatch::count());

        $this->kitchenPrinter->update(['active' => false]);
        $this->sparePrinter->update(['active' => false]);
        $this->bar->update(['printer_id' => $this->barPrinter->id]);
        $this->send($this->orderId)->assertUnprocessable();
        $this->assertSame(0, PrintJob::count());
    }

    public function test_sent_lines_and_print_jobs_are_immutable(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId);
        $line = OrderItem::sole();
        $job = PrintJob::sole();

        try {
            $line->update(['unit_price' => 1]);
            $this->fail('A sent line was changed.');
        } catch (LogicException) {
        }
        try {
            $job->update(['payload' => ['type' => 'tampered']]);
            $this->fail('A print job payload was changed.');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        $line->delete();
    }

    public function test_reprint_creates_numbered_copies_of_the_same_ticket(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->addLine($this->orderId, $this->primus);
        $batchId = $this->send($this->orderId)->json('batch_id');
        $original = PrintJob::where('printer_id', $this->kitchenPrinter->id)->sole();

        $this->postJson("/api/orders/{$this->orderId}/batches/{$batchId}/reprint")->assertCreated()->assertJsonCount(2, 'print_job_ids');
        $this->postJson("/api/orders/{$this->orderId}/batches/{$batchId}/reprint")->assertCreated();

        $copies = PrintJob::where('printer_id', $this->kitchenPrinter->id)->where('copy_no', '>', 0)->orderBy('copy_no')->get();
        $this->assertSame([1, 2], $copies->pluck('copy_no')->all());
        $this->assertSame(2, $copies->last()->payload['copy']);
        $this->assertSame($original->payload['sections'], $copies->last()->payload['sections']);
        $this->assertSame(2, AuditLog::where('action', 'order.reprinted')->count());

        $otherOrder = $this->openOrder($this->owner(), $this->t2);
        $this->postJson("/api/orders/{$otherOrder}/batches/{$batchId}/reprint")->assertNotFound();
    }

    public function test_reprint_needs_its_permission(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $batchId = $this->send($this->orderId)->json('batch_id');

        $captain = $this->waiter(['tables.view_all']);
        $this->actingAs($captain)->getJson("/api/orders/{$this->orderId}")->assertOk();
        $this->postJson("/api/orders/{$this->orderId}/batches/{$batchId}/reprint")->assertForbidden();
        $this->assertSame(1, PrintJob::count());
    }

    public function test_send_is_refused_on_a_closed_order(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->postJson("/api/orders/{$this->orderId}/cancel")->assertOk();

        $this->send($this->orderId)->assertStatus(409)->assertJsonPath('code', 'order_not_open');
        $this->assertSame(0, PrintJob::count());
    }

    public function test_print_queue_is_visible_to_printer_managers(): void
    {
        $this->addLine($this->orderId, $this->brochette);
        $this->send($this->orderId);

        $this->actingAs($this->userWith(['printers.view_health'], 'Tech'))
            ->getJson('/api/print-jobs?status=queued')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.printer.name', 'Kitchen printer');
    }
}

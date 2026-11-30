<?php

namespace Tests\Agent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PiliAgent\EscPos\EscPosEncoder;
use PiliAgent\EscPos\Layout;
use PiliAgent\EscPos\TextPreview;
use PiliAgent\EscPos\TicketComposer;
use PiliAgent\EscPos\UnsupportedJob;

class EscPosTest extends TestCase
{
    /** @return array<string, array{int}> */
    public static function widths(): array
    {
        return ['58 mm' => [32], '80 mm' => [48], '112 mm' => [64]];
    }

    #[DataProvider('widths')]
    public function test_no_line_is_wider_than_the_paper(int $chars): void
    {
        foreach ([Payloads::order($chars, 2), Payloads::test($chars)] as $payload) {
            $layout = (new TicketComposer)->compose($payload, ['attempt' => 3, 'rerouted_from' => 'Kitchen printer']);
            foreach ($layout->items() as $item) {
                if ($item['type'] === 'text') {
                    $this->assertLessThanOrEqual($layout->charsFor($item['size']), mb_strlen($item['text']), $item['text']);
                }
            }
        }
    }

    public function test_each_department_section_is_its_own_slip_with_the_full_header(): void
    {
        $lines = (new TextPreview)->render((new TicketComposer)->compose(Payloads::order()));
        $text = implode("\n", $lines);

        $this->assertSame(2, count(array_filter($lines, fn ($l) => str_starts_with($l, '✂'))), 'one cut per department');
        [$kitchen, $pastry] = explode(rtrim(str_repeat('✂ ', 24)), $text);
        foreach ([$kitchen, $pastry] as $slip) {
            $this->assertStringContainsString('#12', $slip);
            $this->assertStringContainsString('Waiter: Alice', $slip);
            $this->assertStringContainsString('send 2', $slip);
        }
        $this->assertStringContainsString('K I T C H E N', $kitchen);
        $this->assertStringContainsString('2 x Brochette de chèvre', $kitchen);
        $this->assertStringContainsString('> sans piment', $kitchen);
        $this->assertStringNotContainsString('Gâteau', $kitchen);
        $this->assertStringContainsString('P A S T R Y', $pastry);
        $this->assertStringContainsString('1 x Gâteau chocolat', $pastry);
        $this->assertStringContainsString('Items: 3', $kitchen);
        $this->assertStringNotContainsString('RWF', $text, 'no prices on kitchen tickets');
    }

    public function test_copies_retries_and_reroutes_are_marked_in_the_ticket_language(): void
    {
        $preview = fn (array $p, array $d = []) => implode("\n", (new TextPreview)->render((new TicketComposer)->compose($p, $d)));

        $this->assertStringNotContainsString('COPY', $preview(Payloads::order()));
        $this->assertStringContainsString('C O P Y   2', $preview(Payloads::order(48, 2)));
        $this->assertStringContainsString('C O P I E   2', $preview(Payloads::order(48, 2, 'fr')));
        $this->assertStringContainsString('RETRY - CHECK FOR A DUPLICATE', $preview(Payloads::order(), ['attempt' => 2]));
        $this->assertStringContainsString('Serveur: Alice', $preview(Payloads::order(48, 0, 'fr')));
        $this->assertStringContainsString('PRINTED HERE INSTEAD OF Kitchen printer', $preview(Payloads::order(), ['rerouted_from' => 'Kitchen printer']));
    }

    public function test_long_item_names_wrap_with_a_hanging_indent(): void
    {
        $this->assertSame(['1 x Tilapia grillé', '    entier avec'], array_slice(Layout::wrap('1 x Tilapia grillé entier avec frites', 18, 4), 0, 2));
        $this->assertSame(['abcdefgh', 'ijklmnop', 'qr'], Layout::wrap('abcdefghijklmnopqr', 8));
        $this->assertSame([''], Layout::wrap('   ', 10));
    }

    #[DataProvider('widths')]
    public function test_the_test_page_ruler_is_exactly_one_line(int $chars): void
    {
        $lines = (new TextPreview)->render((new TicketComposer)->compose(Payloads::test($chars)));
        $ruler = current(array_filter($lines, fn ($l) => str_starts_with($l, '1234567890')));
        $this->assertSame($chars, strlen($ruler));
    }

    public function test_encoding_uses_esc_pos_commands_and_the_printer_character_table(): void
    {
        $layout = (new TicketComposer)->compose(Payloads::order());
        $bytes = (new EscPosEncoder)->encode($layout, 'cp858');

        $this->assertStringStartsWith("\x1B@\x1Bt\x13", $bytes, 'initialise, then character table 19 (PC858)');
        $this->assertSame(2, substr_count($bytes, "\x1DVB\x03"), 'one partial cut per slip');
        $this->assertStringContainsString("ch\x8Avre", $bytes, 'è in PC858');
        $this->assertStringContainsString("G\x83teau", $bytes, 'â in PC858');
        $this->assertStringContainsString("\x1D!\x11", $bytes, 'double size for headings');
        $this->assertFalse(mb_check_encoding($bytes, 'UTF-8') && str_contains($bytes, 'è'), 'no raw UTF-8 sent to the printer');

        $win = (new EscPosEncoder)->encode($layout, 'wpc1252');
        $this->assertStringStartsWith("\x1B@\x1Bt\x10", $win);
        $this->assertStringContainsString("ch\xE8vre", $win);
    }

    public function test_characters_missing_from_the_table_are_transliterated(): void
    {
        $this->assertSame('EUR 5', EscPosEncoder::toCharset('€ 5', 'CP437'));
        $this->assertSame("\xD5 5", EscPosEncoder::toCharset('€ 5', 'CP858'));
        $this->assertSame('Ohm ?', str_replace('O', 'O', EscPosEncoder::toCharset('Ohm 中', 'CP858')));
    }

    public function test_unknown_ticket_types_are_refused_rather_than_printed_wrongly(): void
    {
        $this->expectException(UnsupportedJob::class);
        (new TicketComposer)->compose(['type' => 'bill']);
    }
}

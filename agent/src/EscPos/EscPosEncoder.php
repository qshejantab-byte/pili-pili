<?php

namespace PiliAgent\EscPos;

/**
 * Encodes a Layout as ESC/POS bytes (Epson-compatible command set, supported by most network
 * thermal printers). Text is converted from UTF-8 to the printer's character table; characters the
 * table lacks are transliterated (ü → u) rather than printed as garbage.
 */
final class EscPosEncoder
{
    private const ESC = "\x1B";

    private const GS = "\x1D";

    /** Our name => [ESC t table number, iconv charset]. */
    public const CODEPAGES = [
        'cp858' => [19, 'CP858'],
        'cp850' => [2, 'CP850'],
        'cp437' => [0, 'CP437'],
        'wpc1252' => [16, 'Windows-1252'],
    ];

    private const SIZES = [Layout::NORMAL => 0x00, Layout::TALL => 0x01, Layout::DOUBLE => 0x11];

    private const ALIGN = ['left' => 0, 'center' => 1, 'right' => 2];

    public function encode(Layout $layout, string $codepage = 'cp858'): string
    {
        [$table, $charset] = self::CODEPAGES[$codepage] ?? self::CODEPAGES['cp858'];

        $out = self::ESC.'@'                 // initialise
            .self::ESC.'t'.chr($table)       // character table
            .self::ESC.'2';                  // default line spacing

        foreach ($layout->items() as $item) {
            switch ($item['type']) {
                case 'text':
                    $out .= self::ESC.'a'.chr(self::ALIGN[$item['align']] ?? 0)
                        .self::GS.'!'.chr(self::SIZES[$item['size']] ?? 0)
                        .self::ESC.'E'.chr($item['bold'] ? 1 : 0)
                        .self::GS.'B'.chr($item['invert'] ? 1 : 0)
                        .self::toCharset($item['text'], $charset)."\n";
                    break;
                case 'image':
                    $out .= self::ESC.'a'.chr(1).self::GS.'v0'.chr(0)
                        .pack('v', $item['width_bytes']).pack('v', $item['height']).$item['data']."\n";
                    break;
                case 'rule':
                    $out .= self::ESC.'a'.chr(0).self::GS.'!'.chr(0).self::ESC.'E'.chr(0).self::GS.'B'.chr(0)
                        .str_repeat($item['char'], $layout->width)."\n";
                    break;
                case 'feed':
                    $out .= self::ESC.'d'.chr(min(255, $item['lines']));
                    break;
                case 'cut':
                    $out .= self::GS.'V'.chr(66).chr(3); // feed 3 dots and partial cut
                    break;
            }
        }

        // Back to defaults so the next job starts clean even if this one is cut short.
        return $out.self::GS.'!'.chr(0).self::ESC.'E'.chr(0).self::GS.'B'.chr(0).self::ESC.'a'.chr(0);
    }

    public static function toCharset(string $utf8, string $charset): string
    {
        $out = '';
        foreach (mb_str_split($utf8) as $char) {
            $converted = @iconv('UTF-8', $charset, $char);
            if ($converted === false || $converted === '') {
                $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $char);
                $converted = $converted === false || $converted === '' ? '?' : preg_replace('/[^\x20-\x7E]|["\'`^~]/', '', $converted);
                $converted = $converted === '' ? '?' : $converted;
            }
            $out .= $converted;
        }

        return $out;
    }
}

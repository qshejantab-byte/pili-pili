<?php

namespace PiliAgent\EscPos;

/**
 * A printer-independent description of a ticket: lines of text with simple styles.
 * Text is wrapped here, to the printer's characters per line, so encoders never overflow the paper.
 */
final class Layout
{
    public const NORMAL = 'normal';

    public const TALL = 'tall';     // double height, normal width

    public const DOUBLE = 'double'; // double height and width (half the characters per line)

    /** @var list<array{type: string, text?: string, size?: string, bold?: bool, align?: string, invert?: bool, char?: string, lines?: int}> */
    private array $items = [];

    public function __construct(public readonly int $width)
    {
        if ($width < 16) {
            throw new \InvalidArgumentException('Paper width too small.');
        }
    }

    public function charsFor(string $size): int
    {
        return $size === self::DOUBLE ? intdiv($this->width, 2) : $this->width;
    }

    /** Adds text, wrapped to the width. Continuation lines are indented by $hang characters. */
    public function text(string $text, string $size = self::NORMAL, bool $bold = false, string $align = 'left', bool $invert = false, int $hang = 0): self
    {
        // Text that fits is kept exactly (column padding and indentation matter); longer text is word-wrapped.
        $fits = mb_strlen($text) <= $this->charsFor($size) && ! str_contains($text, "\n");
        foreach ($fits ? [rtrim($text)] : self::wrap($text, $this->charsFor($size), $hang) as $line) {
            $this->items[] = ['type' => 'text', 'text' => $line, 'size' => $size, 'bold' => $bold, 'align' => $align, 'invert' => $invert];
        }

        return $this;
    }

    /** Left and right text on one line (right side kept whole); falls back to two lines when too long. */
    public function columns(string $left, string $right, string $size = self::NORMAL, bool $bold = false): self
    {
        $chars = $this->charsFor($size);
        $gap = $chars - mb_strlen($left) - mb_strlen($right);
        if ($gap >= 1) {
            return $this->text($left.str_repeat(' ', $gap).$right, $size, $bold);
        }

        return $this->text($left, $size, $bold)->text($right, $size, $bold, 'right');
    }

    /** A centred 1-bit raster image (the venue logo), printed with ESC/POS GS v 0. */
    public function image(int $widthBytes, int $height, string $base64): self
    {
        $data = base64_decode($base64, true);
        if ($data === false || $widthBytes < 1 || $height < 1 || strlen($data) !== $widthBytes * $height) {
            return $this; // a broken logo must never stop a receipt
        }
        $this->items[] = ['type' => 'image', 'width_bytes' => $widthBytes, 'height' => $height, 'data' => $data];

        return $this;
    }

    public function rule(string $char = '-'): self
    {
        $this->items[] = ['type' => 'rule', 'char' => $char];

        return $this;
    }

    public function feed(int $lines = 1): self
    {
        $this->items[] = ['type' => 'feed', 'lines' => max(1, $lines)];

        return $this;
    }

    /** Ends one slip: feeds past the cutter and cuts. */
    public function cut(): self
    {
        $this->items[] = ['type' => 'cut'];

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * Word-wraps UTF-8 text. Words longer than a line are split.
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $chars, int $hang = 0): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return [''];
        }

        $hang = min($hang, intdiv($chars, 2));
        $lines = [];
        $current = '';
        foreach (explode(' ', $text) as $word) {
            $limit = $lines === [] ? $chars : $chars - $hang;
            while (mb_strlen($word) > $limit) {
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                    $limit = $chars - $hang;
                }
                $lines[] = mb_substr($word, 0, $limit);
                $word = mb_substr($word, $limit);
                $limit = $chars - $hang;
            }
            $candidate = $current === '' ? $word : "{$current} {$word}";
            if (mb_strlen($candidate) <= $limit) {
                $current = $candidate;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        $pad = str_repeat(' ', $hang);

        return array_map(fn (string $l, int $i) => $i === 0 ? $l : $pad.$l, $lines, array_keys($lines));
    }
}

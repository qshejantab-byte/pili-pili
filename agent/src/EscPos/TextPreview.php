<?php

namespace PiliAgent\EscPos;

/** Plain-text rendering of a Layout: what the paper will show (used for previews and the printer simulator). */
final class TextPreview
{
    /** @return list<string> */
    public function render(Layout $layout): array
    {
        $lines = [];
        foreach ($layout->items() as $item) {
            switch ($item['type']) {
                case 'text':
                    $chars = $layout->charsFor($item['size']);
                    $text = $item['text'];
                    $pad = max(0, $chars - mb_strlen($text));
                    $text = match ($item['align']) {
                        'center' => str_repeat(' ', intdiv($pad, 2)).$text,
                        'right' => str_repeat(' ', $pad).$text,
                        default => $text,
                    };
                    // Double width: one character takes two columns on paper.
                    $lines[] = $item['size'] === Layout::DOUBLE ? implode(' ', mb_str_split($text) ?: ['']) : $text;
                    break;
                case 'image':
                    $lines[] = str_repeat(' ', max(0, intdiv($layout->width - 6, 2))).'[logo]';
                    break;
                case 'rule':
                    $lines[] = str_repeat($item['char'], $layout->width);
                    break;
                case 'feed':
                    array_push($lines, ...array_fill(0, $item['lines'], ''));
                    break;
                case 'cut':
                    $lines[] = str_repeat('✂ ', intdiv($layout->width, 2));
                    break;
            }
        }

        return array_map(fn (string $l) => rtrim($l), $lines);
    }
}

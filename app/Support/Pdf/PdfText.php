<?php

declare(strict_types=1);

namespace App\Support\Pdf;

/**
 * Changes the words on a PDF page.
 *
 * A PDF holds no paragraphs, only instructions like "draw these letters here".
 * The instructions that drew the old words are rewritten to draw the new ones,
 * so the old words are really gone, and size, colour and background stay.
 */
final class PdfText
{
    /** How far a replacement may be squeezed to fit the room it has. */
    private const MIN_SCALE = 70.0;

    /** @var array<string, PdfFont> */
    private array $fonts = [];

    /** @var list<array<string, mixed>> the instructions that draw text */
    private array $shows = [];

    /** @var list<array{show: int, item: int, code: string, text: string, x: float, y: float, end: float, line: float, size: float}> */
    private array $letters = [];

    private string $content;

    public function __construct(private readonly PdfFile $file, private readonly int $page)
    {
        $this->content = $file->pageContent($page);
        $this->read();
    }

    /**
     * Replace every occurrence and return how many there were.
     *
     * @throws PdfException when the new text cannot be drawn there
     */
    public function replace(string $find, string $replacement): int
    {
        $matches = $this->find($find);

        if ($matches === []) {
            return 0;
        }

        $changes = [];

        foreach ($matches as [$from, $to]) {
            $this->plan($changes, $from, $to, $replacement);
        }

        krsort($changes);

        foreach ($changes as $index => $change) {
            $show = $this->shows[$index];
            $this->content = substr($this->content, 0, $show['start'])
                .$this->rewrite($show, $change)
                .substr($this->content, $show['end']);
        }

        $this->file->setPageContent($this->page, $this->content);
        $this->read();

        return count($matches);
    }

    /**
     * Draw text on top of a page, at a spot of the page as it is seen.
     *
     * @param  string  $position  vertical and horizontal, like "bawah-tengah"
     */
    public static function stamp(PdfFile $file, int $page, string $text, string $position, float $size): void
    {
        [$left, $bottom, $right, $top] = $file->pageBox($page);
        $turn = (int) $file->number($file->page($page)['/Rotate'] ?? null) % 360;
        [$width, $height] = $turn % 180 === 0 ? [$right - $left, $top - $bottom] : [$top - $bottom, $right - $left];

        [$vertical, $horizontal] = array_pad(explode('-', $position, 2), 2, 'tengah');
        $margin = 28.0;
        $leading = $size * 1.3;
        $lines = array_map(PdfFont::standardBytes(...), explode("\n", str_replace("\r", '', $text)));

        $y = match ($vertical) {
            'atas' => $height - $margin - $size,
            'tengah' => ($height + $leading * (count($lines) - 1)) / 2,
            default => $margin + $leading * (count($lines) - 1),
        };

        $out = '';

        foreach ($lines as $i => $line) {
            $length = PdfFont::standardWidth('Helvetica', $line) * $size / 1000;
            $x = match ($horizontal) {
                'kiri' => $margin,
                'kanan' => $width - $margin - $length,
                default => ($width - $length) / 2,
            };
            $out .= sprintf('1 0 0 1 %.2F %.2F Tm <%s> Tj ', $x, $y - $i * $leading, bin2hex($line));
        }

        // From the page as seen to the page as stored.
        $matrix = match (($turn + 360) % 360) {
            90 => [0, 1, -1, 0, $right, $bottom],
            180 => [-1, 0, 0, -1, $right, $top],
            270 => [0, -1, 1, 0, $left, $top],
            default => [1, 0, 0, 1, $left, $bottom],
        };

        $font = $file->addPageFont($page, self::standardFont($file, 'Helvetica'));

        // The page may leave its drawing state changed, so it gets its own.
        $file->setPageContent($page, "q\n".$file->pageContent($page)."\nQ\nq ".vsprintf('%d %d %d %d %.2F %.2F cm', $matrix)
            .sprintf(' 0 g BT %s %.2F Tf 0 Tr 100 Tz 0 Tc 0 Tw ', $font, $size).$out."ET Q\n");
    }

    private static function standardFont(PdfFile $file, string $name): int
    {
        return $file->add(['d', [
            '/Type' => '/Font', '/Subtype' => '/Type1', '/BaseFont' => '/'.$name, '/Encoding' => '/WinAnsiEncoding',
        ]]);
    }

    // ── Finding ─────────────────────────────────────────────────────────────

    /**
     * Spaces are ignored: many PDFs draw words apart instead of storing one.
     *
     * @return list<array{int, int}> first and last letter of each occurrence
     */
    private function find(string $find): array
    {
        $needle = self::squeeze($find);

        if ($needle === '') {
            return [];
        }

        $text = '';
        $owner = [];
        $previous = null;

        foreach ($this->letters as $index => $letter) {
            if ($previous !== null && ! $this->sameLine($previous, $letter)) {
                $text .= "\n";
                $owner[] = null;
            }

            $squeezed = self::squeeze($letter['text']);
            $text .= $squeezed;
            array_push($owner, ...array_fill(0, strlen($squeezed), $index));
            $previous = $letter;
        }

        $matches = [];

        for ($at = 0; ($at = strpos($text, $needle, $at)) !== false; $at += strlen($needle)) {
            $matches[] = [$owner[$at], $owner[$at + strlen($needle) - 1]];
        }

        return $matches;
    }

    private static function squeeze(string $text): string
    {
        $text = strtr($text, ["\u{2019}" => "'", "\u{2018}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2011}" => '-', "\u{AD}" => '-']);

        return (string) preg_replace('/[\s\x{A0}\x{200B}]+/u', '', $text);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function sameLine(array $a, array $b): bool
    {
        return abs($a['line'] - $b['line']) < 0.3 * max($a['size'], $b['size'])
            && $this->shows[$a['show']]['angle'] === $this->shows[$b['show']]['angle']
            && $b['x'] > $a['x'] - $a['size'] * 0.5;
    }

    // ── Changing ────────────────────────────────────────────────────────────

    /** @param  array<int, array{insert: array<int, string>, remove: array<int, bool>}>  $changes */
    private function plan(array &$changes, int $from, int $to, string $replacement): void
    {
        $first = $this->letters[$from];
        $last = $this->letters[$to];
        $show = $this->shows[$first['show']];

        if (in_array($show['mode'], [3, 7], true)) {
            throw new PdfException('Teks itu hanya lapisan tersembunyi di atas gambar hasil scan, jadi tidak bisa diganti di halamannya.');
        }

        for ($i = $from; $i <= $to; $i++) {
            // True: what follows keeps its place. False: it moves along.
            $changes[$this->letters[$i]['show']]['remove'][$this->letters[$i]['item']] = $this->letters[$i]['show'] !== $first['show'];
        }

        if ($replacement === '') {
            return;
        }

        $font = $show['font'];
        $bytes = $font->encode($replacement);
        $name = null;

        if ($bytes !== null) {
            $width = array_sum(array_column($font->decode($bytes), 2));
            $letters = $font->decode($bytes);
            $spaces = count(array_filter($letters, fn (array $letter): bool => $letter[0] === ' '));
            $count = count($letters);
        } else {
            $name = PdfFont::standardName($font->name, $font->flags);
            $bytes = PdfFont::standardBytes($replacement);
            $width = PdfFont::standardWidth($name, $bytes);
            $spaces = substr_count($bytes, ' ');
            $count = strlen($bytes);
        }

        // From text units to the page, the way the old letters were measured.
        $width = ($width / 1000 * $show['fontSize'] + $count * $show['charSpace'] + $spaces * $show['wordSpace'])
            * $show['stretch'] / 100 * $show['unit'];

        [$end, $limit] = $this->room($to, $first['show']);
        $room = max(0.0, $limit - $end) + $last['end'] - $first['x'];
        $squeeze = $width > $room ? $room / $width * 100 : 100.0;

        if ($squeeze < self::MIN_SCALE) {
            throw new PdfException("Teks pengganti \"{$replacement}\" terlalu panjang untuk tempatnya di halaman. Pakai yang lebih pendek.");
        }

        $draw = '<'.bin2hex($bytes).'> Tj ';

        if ($name !== null) {
            $alias = $this->file->addPageFont($this->page, self::standardFont($this->file, $name));
            $size = PdfLexer::write($show['sizeToken']);
            $draw = "{$alias} {$size} Tf {$draw}{$show['fontName']} {$size} Tf ";
        }

        if ($squeeze < 100) {
            $draw = sprintf('%.2F Tz %s%.2F Tz ', $show['stretch'] * $squeeze / 100, $draw, $show['stretch']);
        }

        $changes[$first['show']]['insert'][$first['item']] = $draw;
    }

    /**
     * Where the text that moves along with the last replaced letter ends now,
     * and how far it may reach.
     *
     * @return array{float, float}
     */
    private function room(int $to, int $firstShow): array
    {
        $last = $this->letters[$to];
        $end = $last['end'];
        $limit = null;

        for ($i = $to + 1; isset($this->letters[$i]); $i++) {
            $letter = $this->letters[$i];

            if (! $this->sameLine($last, $letter)) {
                continue;
            }

            if ($letter['show'] === $firstShow && $last['show'] === $firstShow) {
                $end = max($end, $letter['end']);
            } elseif (trim($letter['text'], " \u{A0}") !== '') {
                $limit = min($limit ?? INF, $letter['x']);
            }
        }

        // Text drawn earlier can stand to the right as well, in a table for one.
        for ($i = 0; $i < $to; $i++) {
            $letter = $this->letters[$i];

            if ($letter['x'] >= $end && abs($letter['line'] - $last['line']) < 0.3 * $last['size']
                && $this->shows[$letter['show']]['angle'] === $this->shows[$last['show']]['angle'] && trim($letter['text']) !== '') {
                $limit = min($limit ?? INF, $letter['x']);
            }
        }

        if ($limit === null) {
            $limit = $this->shows[$last['show']]['angle'] === 0.0 ? $this->file->pageBox($this->page)[2] - 14 : INF;
        } else {
            $limit -= $last['size'] * 0.22;
        }

        return [$end, $limit];
    }

    /**
     * @param  array<string, mixed>  $show
     * @param  array{insert?: array<int, string>, remove: array<int, bool>}  $change
     */
    private function rewrite(array $show, array $change): string
    {
        // The bracket of the old text may have been all that ended the word before it.
        $out = ' '.$show['before'];
        $pending = '';

        $flush = function () use (&$out, &$pending): void {
            if ($pending !== '') {
                $out .= '['.$pending.'] TJ ';
                $pending = '';
            }
        };

        foreach ($show['items'] as $index => $item) {
            if (isset($change['insert'][$index])) {
                $flush();
                $out .= $change['insert'][$index];
            }

            if (! array_key_exists($index, $change['remove'])) {
                $pending .= is_array($item) ? '<'.bin2hex($item[0]).'>' : ' '.$item.' ';
            } elseif ($change['remove'][$index] && is_array($item)) {
                $pending .= sprintf(' %.3F ', -$item[1]);
            }
        }

        $flush();

        return $out;
    }

    // ── Reading the page ────────────────────────────────────────────────────

    private function read(): void
    {
        $this->shows = $this->letters = [];

        $fontNames = $this->file->dict($this->file->dict($this->file->page($this->page)['/Resources'] ?? null)['/Font'] ?? null);
        $lexer = new PdfLexer($this->content);
        $state = [
            'ctm' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], 'font' => null, 'fontName' => '', 'fontSize' => 0.0, 'sizeToken' => '0',
            'charSpace' => 0.0, 'wordSpace' => 0.0, 'stretch' => 100.0, 'leading' => 0.0, 'rise' => 0.0, 'mode' => 0,
        ];
        $stack = [];
        $text = $line = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $operands = [];
        $start = null;

        while (true) {
            $lexer->at += strspn($this->content, "\0\t\n\f\r ", $lexer->at);
            $begin = $lexer->at;
            $value = $lexer->value();

            if ($value === null) {
                break;
            }

            $start ??= $begin;

            if (is_array($value) || preg_match('/^[\/(<+\-.0-9]/', $value) === 1 || in_array($value, ['true', 'false', 'null'], true)) {
                $operands[] = $value;

                continue;
            }

            $numbers = array_map(fn ($operand): float => is_string($operand) ? (float) $operand : 0.0, $operands);
            $number = fn (int $index): float => $numbers[$index] ?? 0.0;

            switch ($value) {
                case 'q': $stack[] = $state;
                    break;
                case 'Q': $state = array_pop($stack) ?? $state;
                    break;
                case 'cm':
                    if (count($numbers) === 6) {
                        $state['ctm'] = self::multiply($numbers, $state['ctm']);
                    }
                    break;
                case 'BT': $text = $line = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
                    break;
                case 'Tf':
                    $state['fontName'] = is_string($operands[0] ?? null) ? $operands[0] : '';
                    $state['fontSize'] = $number(1);
                    $state['sizeToken'] = $operands[1] ?? '0';
                    $state['font'] = isset($fontNames[$state['fontName']])
                        ? $this->fonts[$state['fontName']] ??= new PdfFont($this->file, $fontNames[$state['fontName']])
                        : null;
                    break;
                case 'Tc': $state['charSpace'] = $number(0);
                    break;
                case 'Tw': $state['wordSpace'] = $number(0);
                    break;
                case 'Tz': $state['stretch'] = $number(0);
                    break;
                case 'TL': $state['leading'] = $number(0);
                    break;
                case 'Ts': $state['rise'] = $number(0);
                    break;
                case 'Tr': $state['mode'] = (int) $number(0);
                    break;
                case 'TD': $state['leading'] = -$number(1);
                    // no break
                case 'Td': $text = $line = self::multiply([1.0, 0.0, 0.0, 1.0, $number(0), $number(1)], $line);
                    break;
                case 'Tm':
                    if (count($numbers) === 6) {
                        $text = $line = $numbers;
                    }
                    break;
                case 'T*': $text = $line = self::multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$state['leading']], $line);
                    break;
                case 'BI':
                    // An inline picture: raw bytes up to EI.
                    $lexer->at = preg_match('/\sEI(?=\s|$)/', $this->content, $m, PREG_OFFSET_CAPTURE, $lexer->at) === 1
                        ? $m[0][1] + 3 : strlen($this->content);
                    break;
                case 'Tj': case 'TJ': case "'": case '"':
                    $before = '';

                    if ($value === '"') {
                        [$state['wordSpace'], $state['charSpace']] = [$number(0), $number(1)];
                        $before = sprintf('%F Tw %F Tc ', $number(0), $number(1));
                    }

                    if ($value === "'" || $value === '"') {
                        $text = $line = self::multiply([1.0, 0.0, 0.0, 1.0, 0.0, -$state['leading']], $line);
                        $before .= 'T* ';
                    }

                    $shown = end($operands);

                    if ($shown !== false && $state['font'] !== null) {
                        $text = $this->show($state, $text, $shown, $before, $start, $lexer->at);
                    }
                    break;
            }

            $operands = [];
            $start = null;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<float>  $text
     * @return list<float> the text matrix afterwards
     */
    private function show(array $state, array $text, string|array $shown, string $before, int $start, int $end): array
    {
        $font = $state['font'];
        $index = count($this->shows);
        $items = [];

        foreach (is_array($shown) ? $shown[1] : [$shown] as $part) {
            if (! is_string($part)) {
                continue;
            }

            if ($part[0] !== '(' && $part[0] !== '<') {
                $items[] = $part;
                $text = self::multiply([1.0, 0.0, 0.0, 1.0, -(float) $part / 1000 * $state['fontSize'] * $state['stretch'] / 100, 0.0], $text);

                continue;
            }

            foreach ($font->decode(PdfLexer::bytes($part)) as [$code, $letter, $width]) {
                $space = $state['charSpace'] + ($code === ' ' ? $state['wordSpace'] : 0.0);
                $advance = ($width / 1000 * $state['fontSize'] + $space) * $state['stretch'] / 100;
                $matrix = self::multiply($text, $state['ctm']);
                $unit = hypot($matrix[0], $matrix[1]) ?: 1.0;
                [$dx, $dy] = [$matrix[0] / $unit, $matrix[1] / $unit];
                [$px, $py] = [$matrix[4] + $state['rise'] * $matrix[2], $matrix[5] + $state['rise'] * $matrix[3]];
                $x = $px * $dx + $py * $dy;

                $this->letters[] = [
                    'show' => $index, 'item' => count($items), 'code' => $code, 'text' => $letter,
                    // Along the writing direction and across it, so sloped text works alike.
                    'x' => $x, 'end' => $x + $advance * $unit, 'line' => -$px * $dy + $py * $dx,
                    'size' => abs($state['fontSize']) * hypot($matrix[2], $matrix[3]),
                ];
                $font->saw($code, $letter);

                // The width as a TJ number, for keeping what follows in place.
                $items[] = [$code, $state['fontSize'] != 0 ? $width + $space / $state['fontSize'] * 1000 : 0.0];
                $text = self::multiply([1.0, 0.0, 0.0, 1.0, $advance, 0.0], $text);
            }
        }

        $matrix = self::multiply($text, $state['ctm']);
        $this->shows[] = $state + [
            'items' => $items, 'before' => $before, 'start' => $start, 'end' => $end,
            'unit' => hypot($matrix[0], $matrix[1]) ?: 1.0,
            'angle' => round(rad2deg(atan2($matrix[1], $matrix[0]))) + 0.0,
        ];

        return $text;
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     * @return list<float>
     */
    private static function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }
}

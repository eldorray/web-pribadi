<?php

declare(strict_types=1);

namespace App\Support\Pdf;

use Smalot\PdfParser\Encoding\MacRomanEncoding;
use Smalot\PdfParser\Encoding\PostScriptGlyphs;
use Smalot\PdfParser\Encoding\StandardEncoding;

/** One font of a page: which letters its codes stand for, and how wide they are. */
final class PdfFont
{
    /** @var array<string, string> text per code */
    private array $text = [];

    /** @var array<string, float> width per code, in thousandths of the font size */
    private array $widths = [];

    /** @var array<string, string> code per letter this font can certainly draw */
    private array $codes = [];

    private int $codeLength = 1;

    private float $defaultWidth = 0.0;

    public readonly string $name;

    public readonly int $flags;

    public function __construct(PdfFile $file, string|array|null $reference)
    {
        $font = $file->dict($reference);
        $name = $file->resolve($font['/BaseFont'] ?? null);
        $this->name = is_string($name) ? $name : '';

        $composite = ($font['/Subtype'] ?? null) === '/Type0';
        $source = $composite ? $file->dict($file->items($font['/DescendantFonts'] ?? null)[0] ?? null) : $font;
        $descriptor = $file->dict($source['/FontDescriptor'] ?? null);
        $this->flags = (int) $file->number($descriptor['/Flags'] ?? null);

        $map = isset($font['/ToUnicode']) ? $this->readMap($file->stream($font['/ToUnicode'])) : [];

        if ($composite) {
            $this->codeLength = 2;
            $this->text = $map;
            $this->readCompositeWidths($file, $source);
            $this->codes = array_flip(array_reverse($map, true));

            return;
        }

        $this->text = $map + $this->readEncoding($file, $font['/Encoding'] ?? null);

        $first = (int) $file->number($font['/FirstChar'] ?? null);

        foreach ($file->items($font['/Widths'] ?? null) as $i => $width) {
            if ($first + $i < 256) {
                $this->widths[chr($first + $i)] = $file->number($width);
            }
        }

        $this->defaultWidth = $file->number($descriptor['/MissingWidth'] ?? null);

        if ($this->widths === []) {
            foreach (self::standardWidths(self::standardName($this->name, $this->flags)) as $code => $width) {
                $this->widths[$code] = (float) $width;
            }
        }

        // A subset holds only the letters its document uses, and does not
        // always say which. Its own map does; so do letters already on the page.
        $subset = preg_match('/^\/[A-Z]{6}\+/', $this->name) === 1;

        foreach (array_reverse($subset ? $map : $this->text, true) as $code => $text) {
            if (($this->widths[$code] ?? 0) > 0) {
                $this->codes[$text] = (string) $code;
            }
        }
    }

    /**
     * @return list<array{string, string, float}> code, text and width of each letter
     */
    public function decode(string $bytes): array
    {
        return $bytes === '' ? [] : array_map(
            fn (string $code): array => [$code, $this->text[$code] ?? '', $this->widths[$code] ?? $this->defaultWidth],
            str_split($bytes, $this->codeLength),
        );
    }

    /** Remember a letter that was seen drawn, so it can be used again. */
    public function saw(string $code, string $text): void
    {
        if ($text !== '') {
            $this->codes[$text] ??= $code;
        }
    }

    /** The codes for a text, or null when this font may lack one of its letters. */
    public function encode(string $text): ?string
    {
        $out = '';

        foreach (mb_str_split($text) as $letter) {
            $code = $this->codes[$letter] ?? ($letter === ' ' ? ($this->codes["\u{A0}"] ?? null) : null);

            if ($code === null) {
                return null;
            }

            $out .= $code;
        }

        return $out;
    }

    // ── Standard fonts, for letters the document's own font does not have ───

    /** The standard font that looks most like this one. */
    public static function standardName(string $name, int $flags = 0): string
    {
        $bold = preg_match('/bold|black|heavy|semibold|demi/i', $name) === 1;
        $italic = preg_match('/italic|oblique/i', $name) === 1 || ($flags & 64) !== 0;

        if (preg_match('/courier|mono|consol|typewriter/i', $name) === 1 || ($flags & 1) !== 0) {
            return 'Courier'.($bold || $italic ? '-' : '').($bold ? 'Bold' : '').($italic ? 'Oblique' : '');
        }

        $sans = preg_match('/sans|arial|helvet|calibri|carlito|verdana|tahoma|roboto|inter|segoe/i', $name) === 1;

        if (! $sans && (preg_match('/times|serif|roman|georgia|garamond|cambria|caladea|bookman|palatino|cmr/i', $name) === 1 || ($flags & 2) !== 0)) {
            return 'Times-'.($bold ? 'Bold' : '').($italic ? 'Italic' : '').($bold || $italic ? '' : 'Roman');
        }

        return 'Helvetica'.($bold || $italic ? '-' : '').($bold ? 'Bold' : '').($italic ? 'Oblique' : '');
    }

    /** Text as a standard font stores it. */
    public static function standardBytes(string $text): string
    {
        $bytes = @iconv('UTF-8', 'CP1252', $text);

        if ($bytes === false) {
            throw new PdfException('Teks pengganti memuat huruf yang tidak tersedia di font PDF, misalnya huruf Arab atau emoji.');
        }

        return $bytes;
    }

    public static function standardWidth(string $name, string $bytes): float
    {
        $widths = self::standardWidths($name);

        return (float) array_sum(array_map(fn (string $code): int => $widths[$code] ?? 600, $bytes === '' ? [] : str_split($bytes)));
    }

    /** @return array<int|string, int> */
    private static function standardWidths(string $name): array
    {
        static $loaded = [];

        if (! isset($loaded[$name])) {
            $file = match (true) {
                str_starts_with($name, 'Courier') => 'ccourier',
                str_starts_with($name, 'Times') => 'ctimes',
                default => 'chelvetica',
            }.(str_contains($name, 'Bold') ? 'b' : '').(preg_match('/Italic|Oblique/', $name) === 1 ? 'i' : '');

            $cw = [];
            require base_path("vendor/mpdf/mpdf/data/font/{$file}.php");
            $loaded[$name] = $cw;
        }

        return $loaded[$name];
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /** @return array<string, string> */
    private function readMap(string $cmap): array
    {
        $map = [];
        $text = fn (string $hex): string => (string) mb_convert_encoding(PdfLexer::bytes($hex), 'UTF-8', 'UTF-16BE');

        preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks);

        foreach ($blocks[1] as $block) {
            preg_match_all('/<([^>]*)>\s*(<[^>]*>)/', $block, $pairs, PREG_SET_ORDER);

            foreach ($pairs as $pair) {
                $map[PdfLexer::bytes('<'.$pair[1].'>')] = $text($pair[2]);
            }
        }

        preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks);

        foreach ($blocks[1] as $block) {
            preg_match_all('/<([^>]*)>\s*<([^>]*)>\s*(<[^>]*>|\[[^\]]*\])/', $block, $ranges, PREG_SET_ORDER);

            foreach ($ranges as $range) {
                $length = max(1, intdiv(strlen($range[1]) + 1, 2));
                $from = (int) hexdec($range[1]);
                $to = min((int) hexdec($range[2]), $from + 65535);
                preg_match_all('/<[^>]*>/', $range[3], $targets);

                for ($code = $from; $code <= $to; $code++) {
                    $bytes = substr(pack('N', $code), -$length);

                    if ($range[3][0] === '[') {
                        if (isset($targets[0][$code - $from])) {
                            $map[$bytes] = $text($targets[0][$code - $from]);
                        }

                        continue;
                    }

                    // Only the last unit counts up.
                    $target = PdfLexer::bytes($range[3]);
                    $last = (ord($target[-2] ?? "\0") << 8 | ord($target[-1] ?? "\0")) + $code - $from;
                    $map[$bytes] = (string) mb_convert_encoding(substr($target, 0, -2).pack('n', $last & 65535), 'UTF-8', 'UTF-16BE');
                }
            }
        }

        // Array keys that look like numbers become integers; the callers cast.
        return $map;
    }

    /** @return array<string, string> */
    private function readEncoding(PdfFile $file, string|array|null $encoding): array
    {
        $encoding = $file->resolve($encoding);
        $entries = is_array($encoding) ? $encoding[1] : [];
        $base = is_array($encoding) ? $file->resolve($entries['/BaseEncoding'] ?? null) : $encoding;
        $map = [];

        $letter = fn (string $glyph): string => match (true) {
            preg_match('/^uni([0-9A-F]{4})/', $glyph, $m) === 1 => mb_chr((int) hexdec($m[1])) ?: '',
            default => ($point = PostScriptGlyphs::getCodePoint($glyph)) !== null ? (mb_chr((int) $point) ?: '') : '',
        };

        if ($base === '/MacRomanEncoding' || $base === null) {
            $table = $base === null ? new StandardEncoding : new MacRomanEncoding;

            foreach ($table->getTranslations() as $code => $glyph) {
                $map[chr((int) $code)] = $letter((string) $glyph);
            }

            // Fonts without a table mostly follow Windows for what is missing.
            $map = array_filter($map, fn (string $text): bool => $text !== '');
        }

        for ($code = 32; $code < 256; $code++) {
            $map[chr($code)] ??= (string) @iconv('CP1252', 'UTF-8//IGNORE', chr($code));
        }

        $code = 0;

        foreach ($file->items($entries['/Differences'] ?? null) as $item) {
            if (is_string($item) && str_starts_with($item, '/')) {
                $map[chr($code++ & 255)] = $letter(substr($item, 1));
            } else {
                $code = (int) $file->number($item);
            }
        }

        return $map;
    }

    /** @param  array<string, string|array>  $font */
    private function readCompositeWidths(PdfFile $file, array $font): void
    {
        $this->defaultWidth = $file->number($font['/DW'] ?? null, 1000);
        $items = $file->items($font['/W'] ?? null);

        for ($i = 0; $i < count($items); $i++) {
            $from = (int) $file->number($items[$i]);
            $next = $file->resolve($items[++$i] ?? null);

            if (is_array($next)) {
                foreach ($next[1] as $offset => $width) {
                    $this->widths[pack('n', $from + $offset)] = $file->number($width);
                }
            } else {
                $width = $file->number($items[++$i] ?? null);

                for ($code = $from; $code <= min((int) $next, $from + 65535); $code++) {
                    $this->widths[pack('n', $code)] = $width;
                }
            }
        }
    }
}

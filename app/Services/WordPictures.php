<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use ZipArchive;

/**
 * The pictures inside a Word file, and its text with a mark where each stood.
 *
 * Shared hosting cannot draw a Word page, so the pictures go to the model one
 * by one; "[gambar 3]" in the text is what ties one to its question.
 */
final class WordPictures
{
    /** Longest edge, the same as a page of a PDF drawn by the browser. */
    private const EDGE = 1600;

    /** English metric units in a centimetre, which Word measures drawings in. */
    private const EMU = 360000;

    /**
     * @param  list<string>  $pictures  names inside the archive, in the order of their numbers
     * @param  int  $unreadable  charts and old formats that nothing here can draw
     */
    private function __construct(
        private readonly string $path,
        public readonly string $text,
        public readonly array $pictures,
        public readonly int $unreadable,
    ) {}

    /** Null when the file cannot be read, or holds nothing to look at. */
    public static function read(string $path): ?self
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path) !== true) {
            return null;
        }

        try {
            $size = (int) ($zip->statName('word/document.xml')['size'] ?? 0);

            if ($size === 0 || ! AttachmentExtractor::fits($size * 4)) {
                return null;
            }

            $xml = self::withoutFallbacks((string) $zip->getFromName('word/document.xml'));
            $targets = self::targets((string) $zip->getFromName('word/_rels/document.xml.rels'));
            $found = self::mark($xml, $targets, $zip);
        } catch (Throwable) {
            return null;
        } finally {
            $zip->close();
        }

        return $found['pictures'] === [] && $found['unreadable'] === 0
            ? null
            : new self($path, $found['text'], $found['pictures'], $found['unreadable']);
    }

    /** One picture as a JPEG no larger than a model looks at, or null when it cannot be drawn. */
    public function jpeg(string $name): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($this->path) !== true) {
            return null;
        }

        $size = (int) ($zip->statName($name)['size'] ?? 0);
        $bytes = AttachmentExtractor::fits($size * 2) ? (string) $zip->getFromName($name) : '';
        $zip->close();

        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);

        // Unpacked, every pixel takes four to five bytes, and more while it is scaled.
        if ($info === false || $info[0] < 1 || $info[1] < 1 || ! AttachmentExtractor::fits($info[0] * $info[1] * 5)) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);

        if ($source === false) {
            return null;
        }

        $scale = min(1, self::EDGE / max($info[0], $info[1]));
        $width = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);

        // JPEG has no transparency; without this a transparent drawing turns black.
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);

        ob_start();
        imagejpeg($canvas, null, 82);

        return ob_get_clean() ?: null;
    }

    /**
     * Word writes newer drawings twice, once more for old programs. The second
     * copy would double the picture and the text in it.
     */
    private static function withoutFallbacks(string $xml): string
    {
        preg_match_all('~<(/?)mc:Fallback\b[^>]*?(/?)>~', $xml, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $kept = '';
        $from = 0;
        $depth = 0;

        foreach ($tags as $tag) {
            if ($tag[2][0] === '/') {
                continue;
            }

            if ($tag[1][0] === '') {
                if ($depth++ === 0) {
                    $kept .= substr($xml, $from, $tag[0][1] - $from);
                }
            } elseif ($depth > 0 && --$depth === 0) {
                $from = $tag[0][1] + strlen($tag[0][0]);
            }
        }

        return $depth === 0 ? $kept.substr($xml, $from) : $xml;
    }

    /** @return array<string, string> file inside the archive by relationship id */
    private static function targets(string $relationships): array
    {
        preg_match_all('~<Relationship\b[^>]*>~', $relationships, $tags);

        $targets = [];

        foreach ($tags[0] as $tag) {
            // A linked picture lives at an address or on the author's computer.
            if (str_contains($tag, 'TargetMode="External"')
                || preg_match('~\bId="([^"]+)"~', $tag, $id) !== 1
                || preg_match('~\bTarget="([^"]+)"~', $tag, $target) !== 1) {
                continue;
            }

            $name = html_entity_decode($target[1], ENT_QUOTES | ENT_XML1);
            $targets[$id[1]] = str_starts_with($name, '/') ? ltrim($name, '/') : 'word/'.$name;
        }

        return $targets;
    }

    /**
     * @param  array<string, string>  $targets
     * @return array{text: string, pictures: list<string>, unreadable: int}
     */
    private static function mark(string $xml, array $targets, ZipArchive $zip): array
    {
        // Positions of floating pictures are numbers between tags, not text.
        $xml = (string) preg_replace('~<(wp:posOffset|wp14:pct\w+|wp:align)\b[^>]*>[^<]*</\1>~', '', $xml);
        preg_match_all('~<a:blip\b[^>]*?r:embed="([^"]+)"|<v:imagedata\b[^>]*?r:id="([^"]+)"|<c:chart\b|<dgm:relIds\b~', $xml, $marks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $numbers = [];
        $unreadable = 0;
        $text = '';
        $from = 0;
        $opens = true;

        foreach ($marks as $mark) {
            $at = $mark[0][1];
            $id = ($mark[2][0] ?? '') !== '' ? $mark[2][0] : ($mark[1][0] ?? '');
            $before = substr($xml, $from, $at - $from);
            $text .= $before;
            $from = $at;
            $opens = $opens && trim(strip_tags($before)) === '';

            $name = $targets[$id] ?? null;

            if ($id !== '' && ($name === null || $zip->locateName($name) === false)) {
                continue;
            }

            if ($name === null || preg_match('~\.(png|jpe?g|gif|bmp|webp)$~i', $name) !== 1) {
                $unreadable++;
                $text .= ' [gambar yang tidak terbaca] ';

                continue;
            }

            if (self::isDecoration($xml, $at, $opens)) {
                continue;
            }

            $numbers[$name] ??= count($numbers) + 1;
            $text .= " [gambar {$numbers[$name]}] ";
        }

        $text .= substr($xml, $from);
        $text = str_replace(['</w:p>', '<w:br/>', '<w:br />', '</w:tr>'], "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_XML1, 'UTF-8');

        return [
            'text' => mb_substr(trim((string) preg_replace("/\n{3,}/", "\n\n", $text)), 0, AttachmentExtractor::MAX_CHARS),
            'pictures' => array_keys($numbers),
            'unreadable' => $unreadable,
        ];
    }

    /** An icon, or the logo a letter opens with. */
    private static function isDecoration(string $xml, int $at, bool $opens): bool
    {
        $start = strrpos(substr($xml, 0, $at), '<wp:extent ');

        // Too far back to belong to this picture, or an older drawing without a size.
        if ($start === false || $at - $start > 6000
            || preg_match('~cx="(\d+)" cy="(\d+)"~', substr($xml, $start, 80), $size) !== 1) {
            return false;
        }

        $width = (int) $size[1] / self::EMU;
        $height = (int) $size[2] / self::EMU;

        return $width * $height < 1.5 || ($opens && max($width, $height) < 4);
    }
}

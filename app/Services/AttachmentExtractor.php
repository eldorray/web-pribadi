<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\ChatTools\Sheets;
use App\Services\ChatTools\Toolbox;
use App\Support\UploadLimits;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;
use ZipArchive;

/**
 * Pull plain text out of an attachment so it can be pasted into the prompt.
 *
 * Images have no text and return null; so does anything unreadable — a corrupt
 * PDF, a renamed .zip, a scanned PDF with no text layer. Callers turn null into
 * a readable message instead of an exception.
 */
final class AttachmentExtractor
{
    /** Hard cap so one huge document cannot blow the prompt budget. */
    public const MAX_CHARS = 200000;

    /** A page with less text than this is mostly a picture. */
    private const TEXT_PER_PAGE = 40;

    /** Memory a request needs besides the file it is reading. */
    private const HEADROOM = 24 * 1048576;

    public static function extract(string $absolutePath, string $mime = ''): ?string
    {
        // Running out of memory is fatal, not an exception the catch below sees.
        if (! is_file($absolutePath) || ! self::fits((int) filesize($absolutePath))) {
            return null;
        }

        try {
            $text = match (true) {
                $mime === 'application/pdf' => self::fromPdf($absolutePath),
                in_array($mime, [
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/msword',
                ], true) => self::fromDocx($absolutePath),
                $mime === Toolbox::XLSX || strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'csv' => Sheets::text($absolutePath, self::MAX_CHARS),
                str_starts_with($mime, 'text/') => self::fromText($absolutePath),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }

        if ($text === null) {
            return null;
        }

        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');

        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, self::MAX_CHARS);
    }

    /**
     * Whether a PDF has to be looked at rather than read: a scan has no text,
     * or only a stamp or page number on each page. A PDF the parser cannot open
     * counts too, since the browser that draws the pages often can.
     */
    public static function isScannedPdf(string $path): bool
    {
        if (! is_file($path) || ! self::fits((int) filesize($path))) {
            return false;
        }

        try {
            $document = self::parser()->parseFile($path);
            $pages = max(1, count($document->getPages()));
            $text = (string) preg_replace('/\s+/', '', $document->getText());
        } catch (Throwable) {
            return true;
        }

        return mb_strlen($text) < self::TEXT_PER_PAGE * $pages;
    }

    /** The same question for a file whose text was taken out before. */
    public static function isScan(?string $text, int $pages): bool
    {
        return mb_strlen((string) preg_replace('/\s+/', '', (string) $text)) < self::TEXT_PER_PAGE * $pages;
    }

    /**
     * Whether a file of this size can be read within PHP's memory limit. The
     * parser holds the file once and its text objects besides; measured, a
     * scanned 60 MB PDF peaks just under 70 MB.
     */
    public static function fits(int $bytes): bool
    {
        $limit = UploadLimits::parse((string) ini_get('memory_limit'));

        return $limit <= 0 || $bytes * 1.5 + self::HEADROOM <= $limit - memory_get_usage();
    }

    private static function fromPdf(string $path): ?string
    {
        return self::parser()->parseFile($path)->getText();
    }

    private static function parser(): Parser
    {
        // Only the text is wanted. Keeping the page images as well doubles the
        // memory a scanned PDF needs.
        $config = new Config;
        $config->setRetainImageContent(false);

        return new Parser([], $config);
    }

    private static function fromText(string $path): ?string
    {
        $text = (string) file_get_contents($path);

        // Notepad and older Excel save in the Windows alphabet.
        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }

    private static function fromDocx(string $path): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return null;
        }

        // The archive can be small and the text inside it very large.
        $unpacked = (int) ($zip->statName('word/document.xml')['size'] ?? 0);
        $xml = self::fits($unpacked * 2) ? $zip->getFromName('word/document.xml') : false;
        $zip->close();

        if (! is_string($xml) || $xml === '') {
            return null;
        }

        // Paragraph and line breaks become newlines before the tags go away.
        $text = str_replace(['</w:p>', '<w:br/>', '<w:br />', '</w:tr>'], "\n", $xml);
        $text = strip_tags($text);

        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}

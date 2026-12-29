<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Html;

/**
 * Turns HTML or Markdown written by a model into a Word or PDF file.
 *
 * The HTML is rebuilt from a short list of tags first. Both libraries would
 * otherwise fetch whatever address or local file a picture tag names, and mPDF
 * has tags of its own.
 */
final class DocumentMaker
{
    private const TAGS = [
        'p', 'div', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'b', 'strong', 'i', 'em', 'u', 's', 'sup', 'sub', 'span',
        'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'blockquote', 'a', 'img',
    ];

    private const STYLES = [
        'text-align', 'color', 'background-color', 'font-weight', 'font-style', 'text-decoration', 'font-size', 'width', 'line-height',
        'margin-top', 'margin-bottom', 'margin-left', 'text-indent', 'border', 'border-top', 'border-bottom', 'page-break-before', 'page-break-after', 'vertical-align',
    ];

    /** Word wants numbers, and models like names. */
    private const COLORS = [
        'black' => '000000', 'white' => 'ffffff', 'red' => 'c00000', 'green' => '00803c', 'blue' => '1f4fbf', 'navy' => '1f3864', 'gray' => '808080',
        'grey' => '808080', 'orange' => 'e07b00', 'yellow' => 'ffe600', 'purple' => '7030a0', 'maroon' => '800000', 'lightgray' => 'd9d9d9', 'lightblue' => 'dbe8f8',
    ];

    /** @param  callable(string): ?string  $picture  local path of an attached picture, by name */
    public static function pdf(string $content, callable $picture, bool $landscape = false, bool $serif = true, bool $pageNumbers = false): string
    {
        $images = [];
        $html = self::clean($content, function (string $name) use ($picture, &$images): ?string {
            $path = $picture($name);

            if ($path === null) {
                return null;
            }

            $images['g'.count($images)] = (string) file_get_contents($path);

            return 'var:g'.(count($images) - 1);
        });

        $pdf = new Mpdf([
            'tempDir' => self::temporaryFolder(),
            'format' => $landscape ? 'A4-L' : 'A4',
            'default_font' => $serif ? 'freeserif' : 'freesans',
            'default_font_size' => $serif ? 12 : 11,
            'margin_left' => 25, 'margin_right' => 25, 'margin_top' => 22, 'margin_bottom' => 22,
            // Arabic and other scripts pick a font that has them.
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);
        $pdf->imageVars = $images;

        if ($pageNumbers) {
            $pdf->SetHTMLFooter('<div style="text-align: right; font-size: 10pt">{PAGENO}</div>');
        }

        $pdf->WriteHTML('<style>
            body { line-height: 1.4 }
            h1 { font-size: 17pt; margin: 0 0 10pt } h2 { font-size: 14pt; margin: 12pt 0 6pt } h3, h4, h5, h6 { font-size: 12pt; margin: 10pt 0 4pt }
            p { margin: 0 0 7pt } ul, ol { margin: 0 0 7pt } blockquote { margin: 0 0 7pt 20pt; font-style: italic }
            table { border-collapse: collapse; width: 100%; margin: 4pt 0 9pt }
            td, th { border: 0.5pt solid #444; padding: 3pt 5pt; vertical-align: top } th { background-color: #eee; text-align: center }
            table.polos td, table.polos th { border: none; background-color: transparent; padding: 1pt 5pt 1pt 0; text-align: left }
            hr { color: #000; height: 1pt; margin: 4pt 0 9pt }
            </style>'.$html);

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /** @param  callable(string): ?string  $picture */
    public static function word(string $content, callable $picture, bool $landscape = false, bool $serif = true, bool $pageNumbers = false): string
    {
        Settings::setOutputEscapingEnabled(true);

        $word = new PhpWord;
        $word->setDefaultFontName($serif ? 'Times New Roman' : 'Arial');
        $word->setDefaultFontSize($serif ? 12 : 11);
        $word->setDefaultParagraphStyle(['spaceAfter' => 120, 'lineHeight' => 1.15]);

        foreach ([1 => 17, 2 => 14, 3 => 12, 4 => 12, 5 => 12, 6 => 12] as $level => $size) {
            $word->addTitleStyle($level, ['size' => $size, 'bold' => true], ['spaceBefore' => $level === 1 ? 0 : 200, 'spaceAfter' => 100, 'keepNext' => true]);
        }

        $section = $word->addSection([
            'paperSize' => 'A4', 'orientation' => $landscape ? 'landscape' : 'portrait',
            'marginLeft' => 1418, 'marginRight' => 1418, 'marginTop' => 1247, 'marginBottom' => 1247,
        ]);

        if ($pageNumbers) {
            $section->addFooter()->addPreserveText('{PAGE}', null, ['alignment' => 'right']);
        }

        Html::addHtml($section, self::forWord(self::clean($content, $picture)), false, true);

        $path = self::temporaryFolder().'/'.Str::uuid().'.docx';

        try {
            $word->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    public static function temporaryFolder(): string
    {
        $folder = storage_path('framework/cache/dokumen');
        File::ensureDirectoryExists($folder);

        return $folder;
    }

    /**
     * Well-formed HTML with nothing but known tags and styles.
     *
     * @param  callable(string): ?string  $picture
     */
    private static function clean(string $content, callable $picture): string
    {
        if (preg_match('/<(p|h[1-6]|div|table|ul|ol|br|b|strong|span|img)\b/i', $content) !== 1) {
            $content = Str::markdown($content, ['html_input' => 'escape']);
        }

        $source = new DOMDocument;
        @$source->loadHTML('<?xml encoding="UTF-8"><body>'.$content.'</body>', LIBXML_NONET | LIBXML_NOERROR);

        $target = new DOMDocument('1.0', 'UTF-8');
        $root = $target->appendChild($target->createElement('div'));
        $body = $source->getElementsByTagName('body')->item(0);

        if ($body === null || (trim($body->textContent) === '' && $body->getElementsByTagName('img')->length === 0)) {
            throw new ToolException('Isi dokumen kosong.');
        }

        self::copy($body, $root, $picture, 0);

        $html = '';

        foreach ($root->childNodes as $node) {
            $html .= $target->saveXML($node, LIBXML_NOEMPTYTAG);
        }

        return str_replace(['></br>', '></hr>', '></img>'], '/>', $html);
    }

    /** @param  callable(string): ?string  $picture */
    private static function copy(DOMNode $from, DOMNode $to, callable $picture, int $depth): void
    {
        if ($depth > 60) {
            return;
        }

        foreach ($from->childNodes as $node) {
            if ($node instanceof DOMText) {
                // Control characters would make the file unreadable.
                $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $node->data);

                // Line breaks between blocks are layout of the source, not content.
                if (trim($text) !== '' || ! in_array($from->nodeName, ['body', 'div', 'table', 'thead', 'tbody', 'tr', 'ul', 'ol'], true)) {
                    $to->appendChild($to->ownerDocument->createTextNode((string) preg_replace('/\s+/u', ' ', $text)));
                }

                continue;
            }

            if (! $node instanceof DOMElement || in_array($node->tagName, ['script', 'style', 'head', 'title', 'iframe', 'object', 'svg'], true)) {
                continue;
            }

            if (! in_array($node->tagName, self::TAGS, true)) {
                self::copy($node, $to, $picture, $depth + 1);

                continue;
            }

            $element = $to->ownerDocument->createElement($node->tagName);

            if ($node->tagName === 'img') {
                $path = $picture($node->getAttribute('src'));

                if ($path === null) {
                    throw new ToolException('Gambar "'.$node->getAttribute('src').'" tidak ada. Isi src dengan nama berkas gambar di percakapan ini.');
                }

                $element->setAttribute('src', $path);
                $element->setAttribute('width', (string) max(16, min(640, (int) $node->getAttribute('width') ?: 200)));
            }

            if ($node->tagName === 'a' && preg_match('/^(https?:|mailto:)/i', $node->getAttribute('href')) === 1) {
                $element->setAttribute('href', $node->getAttribute('href'));
            }

            foreach (['colspan', 'rowspan', 'start'] as $name) {
                if (ctype_digit($node->getAttribute($name))) {
                    $element->setAttribute($name, (string) min(100, (int) $node->getAttribute($name)));
                }
            }

            if ($node->tagName === 'table' && ($node->getAttribute('border') === '0' || str_contains($node->getAttribute('class'), 'polos'))) {
                $element->setAttribute('class', 'polos');
            }

            $style = self::style($node->getAttribute('style').($node->hasAttribute('align') ? ';text-align:'.$node->getAttribute('align') : ''));

            if ($style !== '') {
                $element->setAttribute('style', $style);
            }

            $to->appendChild($element);
            self::copy($node, $element, $picture, $depth + 1);
        }
    }

    private static function style(string $style): string
    {
        $kept = [];

        foreach (explode(';', $style) as $rule) {
            [$name, $value] = array_map('trim', array_pad(explode(':', $rule, 2), 2, ''));
            $name = strtolower($name);

            // Six digits everywhere, in place of a name or the short form.
            $value = (string) preg_replace_callback('/#([0-9a-f])([0-9a-f])([0-9a-f])(?![0-9a-f])|\b('.implode('|', array_keys(self::COLORS)).')\b/i', fn (array $m): string => isset($m[4])
                ? '#'.self::COLORS[strtolower($m[4])]
                : "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}", $value);

            if (in_array($name, self::STYLES, true) && preg_match('/^[#\w\s.,%-]{1,60}$/', $value) === 1) {
                $kept[] = "{$name}: {$value}";
            }
        }

        return implode('; ', $kept);
    }

    /** PhpWord knows no style sheet, so tables get their lines here. */
    private static function forWord(string $html): string
    {
        $document = new DOMDocument;
        $document->loadXML('<div>'.$html.'</div>', LIBXML_NONET);

        // It also reads "1px solid #000" in another order, and knows a page break only after a paragraph.
        foreach ((new DOMXPath($document))->query('//*[@style]') as $element) {
            $style = (string) preg_replace('/(border[a-z-]*: *)([\d.]+[a-z]*) +([a-z]+) +(#[0-9a-f]{6})/i', '$1$2 $4 $3', $element->getAttribute('style'));

            if (preg_match('/page-break-before: *always/', $style) === 1) {
                $break = $document->createElement('p');
                $break->setAttribute('style', 'page-break-after: always');
                $element->parentNode->insertBefore($break, $element);
            }

            $element->setAttribute('style', $style);
        }

        foreach ($document->getElementsByTagName('table') as $table) {
            $plain = $table->getAttribute('class') === 'polos';
            $table->setAttribute('style', trim($table->getAttribute('style').'; width: 100%; '.($plain ? '' : 'border: 1px #444444 solid'), '; '));

            foreach (['td', 'th'] as $tag) {
                foreach ($table->getElementsByTagName($tag) as $cell) {
                    $style = $plain ? '' : 'border: 1px #444444 solid; ';
                    $cell->setAttribute('style', $style.($tag === 'th' && ! $plain ? 'text-align: center; font-weight: bold; background-color: #eeeeee; ' : '').$cell->getAttribute('style'));
                }
            }
        }

        return (string) $document->saveXML($document->documentElement);
    }
}

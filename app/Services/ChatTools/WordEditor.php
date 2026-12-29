<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use App\Services\AttachmentExtractor;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Edits the text of a Word file in place.
 *
 * Only the XML of the touched paragraphs changes, so the letterhead, styles,
 * tables and pictures stay exactly as they were.
 */
final class WordEditor
{
    private const NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private ?DOMXPath $xpath = null;

    /**
     * @param  list<array<string, mixed>>  $edits
     * @return list<string> what happened to each edit
     */
    public function edit(string $path, array $edits): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new ToolException('Berkas Word itu tidak bisa dibuka.');
        }

        $parts = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if (preg_match('/^word\/(document|header\d*|footer\d*|footnotes)\.xml$/', $stat['name']) !== 1) {
                continue;
            }

            $document = new DOMDocument;
            $xml = AttachmentExtractor::fits($stat['size'] * 6) ? (string) $zip->getFromIndex($i) : '';

            if ($xml === '' || str_contains($xml, '<!DOCTYPE') || ! @$document->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
                throw new ToolException('Berkas Word itu rusak atau terlalu besar untuk diubah.');
            }

            $parts[$stat['name']] = $document;
        }

        $results = [];
        $changed = false;

        foreach ($edits as $number => $edit) {
            $action = (string) ($edit['action'] ?? 'replace');
            $find = (string) ($edit['find'] ?? '');
            $count = 0;

            if (trim($find) === '') {
                throw new ToolException('Perubahan nomor '.($number + 1).' tidak menyebutkan teks yang dicari (find).');
            }

            foreach ($parts as $name => $document) {
                // Paragraphs are added and removed in the body only.
                if ($action !== 'replace' && ($name !== 'word/document.xml' || $count > 0)) {
                    continue;
                }

                $this->xpath = new DOMXPath($document);
                $this->xpath->registerNamespace('w', self::NS);

                $count += match ($action) {
                    'replace' => $this->replace($find, (string) ($edit['text'] ?? '')),
                    'insert_after' => $this->insertAfter($find, (string) ($edit['text'] ?? '')),
                    'insert_row_after' => $this->insertRowAfter($find, array_map(strval(...), array_filter((array) ($edit['cells'] ?? []), is_scalar(...)))),
                    'delete_paragraph' => $this->delete($find),
                    default => throw new ToolException("Jenis perubahan \"{$action}\" tidak dikenal."),
                };
            }

            $changed = $changed || $count > 0;
            $results[] = '"'.mb_strimwidth($find, 0, 60, '…').'": '.($count > 0 ? "berhasil ({$count} tempat)" : 'TIDAK DITEMUKAN');
        }

        if (! $changed) {
            $zip->close();

            throw new ToolException('Tidak ada yang berubah. '.implode('; ', $results).'. Salin teksnya persis seperti di dokumen, dari satu paragraf saja.');
        }

        foreach ($parts as $name => $document) {
            $zip->addFromString($name, (string) $document->saveXML());
        }

        if (! $zip->close()) {
            throw new ToolException('Berkas Word itu tidak bisa disimpan.');
        }

        return $results;
    }

    private function replace(string $find, string $replacement): int
    {
        $count = 0;

        foreach ($this->paragraphs() as $paragraph) {
            $pieces = $this->pieces($paragraph);
            $text = implode('', array_column($pieces, 1));
            $matches = $this->positions($text, $find);

            // From the end, so earlier positions stay right.
            foreach (array_reverse($matches) as [$start, $end]) {
                $this->splice($pieces, $start, $end, $replacement);
                $pieces = $this->pieces($paragraph);
                $count++;
            }
        }

        return $count;
    }

    private function insertAfter(string $find, string $text): int
    {
        $paragraph = $this->first($find);

        if ($paragraph === null) {
            return 0;
        }

        $after = $paragraph;

        foreach (explode("\n", str_replace("\r", '', $text)) as $line) {
            $new = $this->emptied($paragraph);
            $this->write($new, $line);
            $after->parentNode->insertBefore($new, $after->nextSibling);
            $after = $new;
        }

        return 1;
    }

    /** @param  list<string>  $cells */
    private function insertRowAfter(string $find, array $cells): int
    {
        $paragraph = $this->first($find);
        $row = $paragraph === null ? null : $this->xpath->query('ancestor::w:tr[1]', $paragraph)->item(0);

        if (! $row instanceof DOMElement) {
            return 0;
        }

        $new = $row->cloneNode(true);
        $row->parentNode->insertBefore($new, $row->nextSibling);

        foreach ($this->xpath->query('w:tc', $new) as $index => $cell) {
            $paragraphs = iterator_to_array($this->xpath->query('w:p', $cell));

            foreach ($paragraphs as $i => $old) {
                if ($i === 0) {
                    $empty = $this->emptied($old);
                    $this->write($empty, $cells[$index] ?? '');
                    $cell->replaceChild($empty, $old);
                } else {
                    $cell->removeChild($old);
                }
            }
        }

        return 1;
    }

    private function delete(string $find): int
    {
        $paragraph = $this->first($find);

        if ($paragraph === null) {
            return 0;
        }

        $siblings = $this->xpath->query('../w:p', $paragraph)->length;

        // A cell without any paragraph is a damaged file to Word.
        if ($paragraph->parentNode->localName === 'tc' && $siblings === 1) {
            $paragraph->parentNode->replaceChild($this->emptied($paragraph), $paragraph);
        } else {
            $paragraph->parentNode->removeChild($paragraph);
        }

        return 1;
    }

    // ── Paragraphs ──────────────────────────────────────────────────────────

    /** @return list<DOMElement> */
    private function paragraphs(): array
    {
        return iterator_to_array($this->xpath->query('//w:p'), false);
    }

    private function first(string $find): ?DOMElement
    {
        foreach ($this->paragraphs() as $paragraph) {
            if ($this->positions(implode('', array_column($this->pieces($paragraph), 1)), $find) !== []) {
                return $paragraph;
            }
        }

        return null;
    }

    /**
     * The parts of a paragraph that show as text, without a text box in it.
     *
     * @return list<array{DOMElement, string}>
     */
    private function pieces(DOMElement $paragraph): array
    {
        $pieces = [];

        foreach ($this->xpath->query('.//w:t|.//w:tab[parent::w:r]|.//w:br|.//w:noBreakHyphen', $paragraph) as $node) {
            if ($this->xpath->query('ancestor::w:p[1]', $node)->item(0)?->isSameNode($paragraph)) {
                $pieces[] = [$node, match ($node->localName) {
                    't' => $node->textContent, 'tab' => "\t", 'br' => "\n", default => '-',
                }];
            }
        }

        return $pieces;
    }

    /**
     * Where a text stands, forgiving about spaces and curly quotes.
     *
     * @return list<array{int, int}> byte offsets
     */
    private function positions(string $text, string $find): array
    {
        $parts = preg_split('/[\s\x{A0}]+/u', trim($find)) ?: [];
        $pattern = implode('[\s\x{A0}]+', array_map(fn (string $part): string => strtr(preg_quote($part, '/'), [
            "'" => "['\u{2018}\u{2019}]", '"' => "[\"\u{201C}\u{201D}]", '\-' => "[-\u{2011}\u{2013}]",
            "\u{2019}" => "['\u{2018}\u{2019}]", "\u{201C}" => "[\"\u{201C}\u{201D}]", "\u{201D}" => "[\"\u{201C}\u{201D}]", "\u{2013}" => "[-\u{2011}\u{2013}]",
        ]), $parts));

        preg_match_all("/{$pattern}/u", $text, $matches, PREG_OFFSET_CAPTURE);

        return array_map(fn (array $match): array => [$match[1], $match[1] + strlen($match[0])], $matches[0] ?? []);
    }

    /** @param  list<array{DOMElement, string}>  $pieces */
    private function splice(array $pieces, int $start, int $end, string $replacement): void
    {
        $at = 0;
        $placed = false;

        foreach ($pieces as [$node, $text]) {
            $from = max($start, $at) - $at;
            $to = min($end, $at + strlen($text)) - $at;
            $at += strlen($text);

            if ($from >= $to) {
                continue;
            }

            if ($node->localName !== 't') {
                // The replacement goes to the first real text, a lone tab included.
                if (! $placed) {
                    $node = $this->turnIntoText($node);
                    $this->put($node, $replacement);
                    $placed = true;
                } else {
                    $node->parentNode->removeChild($node);
                }

                continue;
            }

            $this->put($node, substr($text, 0, $from).($placed ? '' : $replacement).substr($text, $to));
            $placed = true;
        }
    }

    private function turnIntoText(DOMElement $node): DOMElement
    {
        $text = $node->ownerDocument->createElementNS(self::NS, 'w:t');
        $node->parentNode->replaceChild($text, $node);

        return $text;
    }

    /** Set a w:t, with line breaks as the elements Word uses for them. */
    private function put(DOMElement $node, string $text): void
    {
        $lines = explode("\n", str_replace("\r", '', (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text)));
        $node->textContent = array_shift($lines);
        $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');

        foreach ($lines as $line) {
            $break = $node->ownerDocument->createElementNS(self::NS, 'w:br');
            $next = $node->ownerDocument->createElementNS(self::NS, 'w:t');
            $next->textContent = $line;
            $next->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $node->parentNode->insertBefore($break, $node->nextSibling);
            $break->parentNode->insertBefore($next, $break->nextSibling);
            $node = $next;
        }
    }

    /** A paragraph with the same style and no content but one empty run. */
    private function emptied(DOMElement $paragraph): DOMElement
    {
        $new = $paragraph->ownerDocument->createElementNS(self::NS, 'w:p');
        $style = $this->xpath->query('w:pPr', $paragraph)->item(0);

        if ($style !== null) {
            $style = $new->appendChild($style->cloneNode(true));

            // A section break belongs to the paragraph it was in.
            foreach (iterator_to_array($this->xpath->query('w:sectPr', $style)) as $break) {
                $style->removeChild($break);
            }
        }

        $run = $new->appendChild($paragraph->ownerDocument->createElementNS(self::NS, 'w:r'));
        $look = $this->xpath->query('.//w:r[w:t]/w:rPr', $paragraph)->item(0);

        if ($look !== null) {
            $run->appendChild($look->cloneNode(true));
        }

        return $new;
    }

    private function write(DOMElement $paragraph, string $text): void
    {
        $run = $paragraph->lastChild;
        $this->put($run->appendChild($paragraph->ownerDocument->createElementNS(self::NS, 'w:t')), $text);
    }
}

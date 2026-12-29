<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use App\Support\Pdf\PdfException;
use App\Support\Pdf\PdfFile;
use App\Support\Pdf\PdfText;

/** Runs the changes a model asks for on one PDF. */
final class PdfEditor
{
    /**
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $appendix  PDF files to put behind it
     * @return array{string, list<string>} the file and what happened
     */
    public static function edit(string $data, array $changes, array $appendix = []): array
    {
        try {
            return self::run($data, $changes, $appendix);
        } catch (PdfException $e) {
            throw new ToolException($e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $appendix
     * @return array{string, list<string>}
     */
    private static function run(string $data, array $changes, array $appendix): array
    {
        $file = PdfFile::parse($data);
        $pages = $file->pageIds();
        $notes = [];
        $changed = false;

        $replacements = array_filter((array) ($changes['replace'] ?? []), 'is_array');

        $counts = $problems = array_fill_keys(array_keys($replacements), null);

        // Page by page, because the letters of a whole book do not fit in memory.
        foreach ($replacements === [] ? [] : $pages as $page) {
            $text = new PdfText($file, $page);

            foreach ($replacements as $key => $replacement) {
                try {
                    $counts[$key] += $text->replace(trim((string) ($replacement['find'] ?? '')), (string) ($replacement['text'] ?? ''));
                } catch (PdfException $e) {
                    $problems[$key] = $e->getMessage();
                }
            }
        }

        foreach ($replacements as $key => $replacement) {
            $changed = $changed || $counts[$key] > 0;
            $notes[] = '"'.mb_strimwidth(trim((string) ($replacement['find'] ?? '')), 0, 60, '…').'": '.implode(' ', array_filter([
                $counts[$key] > 0 ? "diganti di {$counts[$key]} tempat." : ($problems[$key] === null ? 'TIDAK DITEMUKAN.' : 'TIDAK diganti.'),
                $problems[$key],
            ]));
        }

        foreach (array_filter((array) ($changes['rotate'] ?? []), 'is_array') as $rotation) {
            $degrees = (int) ($rotation['degrees'] ?? 0);

            if ($degrees % 90 !== 0) {
                throw new ToolException('Halaman hanya bisa diputar 90, 180, atau 270 derajat.');
            }

            foreach (self::numbers((string) ($rotation['pages'] ?? ''), count($pages)) as $number) {
                $file->rotatePage($pages[$number - 1], $degrees);
                $changed = true;
            }
        }

        $keep = trim((string) ($changes['pages'] ?? ''));

        if ($keep !== '' || $appendix !== []) {
            $ids = array_map(fn (int $number): int => $pages[$number - 1], self::numbers($keep, count($pages)));

            foreach ($appendix as $other) {
                array_push($ids, ...$file->import(PdfFile::parse($other)));
            }

            $file->setPages($ids);
            $pages = $file->pageIds();
            $changed = true;
        }

        foreach (array_filter((array) ($changes['add_text'] ?? []), 'is_array') as $addition) {
            $text = trim((string) ($addition['text'] ?? ''));
            $size = max(6.0, min(72.0, (float) ($addition['size'] ?? 11) ?: 11.0));

            foreach ($text === '' ? [] : self::numbers((string) ($addition['pages'] ?? ''), count($pages)) as $number) {
                PdfText::stamp($file, $pages[$number - 1], $text, (string) ($addition['position'] ?? 'bawah-tengah'), $size);
                $changed = true;
            }
        }

        if (($changes['page_numbers'] ?? false) === true) {
            foreach ($pages as $index => $page) {
                PdfText::stamp($file, $page, ($index + 1).' / '.count($pages), 'bawah-kanan', 9);
            }

            $changed = true;
        }

        if (! $changed) {
            throw new ToolException('Tidak ada yang berubah. '.implode(' ', $notes)
                .' Salin teksnya persis seperti di halaman. Kalau teksnya bagian dari gambar atau tetap tidak bisa, buat ulang dokumennya dengan create_document dan katakan itu kepada pengguna.');
        }

        $notes[] = 'Jumlah halaman sekarang: '.count($pages).'.';

        return [$file->write(), $notes];
    }

    /**
     * "1-3,5" as page numbers; nothing means all.
     *
     * @return non-empty-list<int>
     */
    private static function numbers(string $list, int $count): array
    {
        $list = str_replace(' ', '', $list);

        if ($list === '') {
            return range(1, $count);
        }

        $numbers = [];

        foreach (explode(',', $list) as $part) {
            if (preg_match('/^(\d{1,6})(?:(-)(\d{1,6})?)?$/', $part, $m) !== 1) {
                throw new ToolException("Daftar halaman \"{$list}\" tidak dikenali. Contoh yang benar: 1-3,5.");
            }

            $from = (int) $m[1];
            $to = isset($m[2]) ? (int) ($m[3] ?? $count) : $from;

            if ($from < 1 || $to < 1 || max($from, $to) > $count) {
                throw new ToolException("Halaman {$part} tidak ada. Dokumen ini punya {$count} halaman.");
            }

            array_push($numbers, ...range($from, $to));
        }

        if (count($numbers) > 5000) {
            throw new ToolException('Terlalu banyak halaman.');
        }

        return $numbers;
    }
}

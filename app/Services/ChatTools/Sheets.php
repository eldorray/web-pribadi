<?php

declare(strict_types=1);

namespace App\Services\ChatTools;

use App\Services\AttachmentExtractor;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;
use ZipArchive;

/** Reads, makes and edits Excel workbooks and CSV files. */
final class Sheets
{
    private const MAX_CELLS = 100000;

    /** Functions that would send cell contents to an address, or run something. */
    private const UNSAFE = '/\b(WEBSERVICE|HYPERLINK|IMPORT(XML|DATA|HTML|FEED|RANGE)|IMAGE|RTD|CALL|EXEC|REGISTER)\s*\(|\|/i';

    // ── Reading ─────────────────────────────────────────────────────────────

    /** The workbook as text, with the addresses a model needs to point at a cell. */
    public static function text(string $path, int $limit): string
    {
        $book = self::open($path);
        $out = '';

        foreach ($book->getAllSheets() as $sheet) {
            // Once: each of these looks through every cell.
            $last = $sheet->getHighestDataColumn();
            $columns = Coordinate::columnIndexFromString($last);
            $out .= "[Lembar: {$sheet->getTitle()}]\nBaris | ".implode(' | ', array_map(Coordinate::stringFromColumnIndex(...), range(1, $columns)))."\n";

            foreach ($sheet->getRowIterator(1, $sheet->getHighestDataRow()) as $row) {
                $values = [];

                foreach ($row->getCellIterator('A', $last) as $cell) {
                    $values[] = $cell === null ? '' : self::shown($cell);
                }

                if (implode('', $values) !== '') {
                    $out .= $row->getRowIndex().' | '.implode(' | ', $values)."\n";
                }

                if (strlen($out) > $limit * 2) {
                    break 2;
                }
            }

            $out .= "\n";
        }

        $book->disconnectWorksheets();

        return trim($out);
    }

    private static function shown(Cell $cell): string
    {
        $value = $cell->getValue();

        if (is_string($value) && str_starts_with($value, '=') && $cell->getDataType() === DataType::TYPE_FORMULA) {
            // What Excel last computed: working it out again could take minutes.
            $result = $cell->getOldCalculatedValue();

            return $result === null || $result === '' ? $value : self::formatted($cell, $result)." ({$value})";
        }

        return self::formatted($cell, $value);
    }

    private static function formatted(Cell $cell, mixed $value): string
    {
        if (is_float($value) || is_int($value)) {
            $text = Date::isDateTime($cell, $value)
                ? NumberFormat::toFormattedString($value, $cell->getStyle()->getNumberFormat()->getFormatCode() ?? 'yyyy-mm-dd')
                : (string) (is_float($value) ? round($value, 10) : $value);
        } else {
            $text = is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : (string) $value;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    // ── Making ──────────────────────────────────────────────────────────────

    /**
     * @param  list<mixed>  $sheets  each with a name and rows of cell texts
     * @return array{string, list<string>} the file and what to tell the model
     */
    public static function make(array $sheets, bool $csv = false): array
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        $cells = 0;

        foreach (array_values(array_filter($sheets, 'is_array')) as $number => $input) {
            $sheet = new Worksheet($book, self::title($book, (string) ($input['name'] ?? ''), $number + 1));
            $book->addSheet($sheet);
            $rows = array_values(array_filter((array) ($input['rows'] ?? []), 'is_array'));

            foreach ($rows as $r => $row) {
                foreach (array_values($row) as $c => $value) {
                    if (++$cells > self::MAX_CELLS) {
                        throw new ToolException('Tabel terlalu besar.');
                    }

                    self::put($sheet->getCell([$c + 1, $r + 1]), $value);
                }
            }

            $width = max([0, ...array_map('count', $rows)]);

            if ($width > 0) {
                $last = Coordinate::stringFromColumnIndex($width);
                $sheet->getStyle("A1:{$last}1")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E8EDF3']],
                ]);
                $sheet->getStyle("A1:{$last}".count($rows))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
                $sheet->freezePane('A2');
                self::fit($sheet, $width);
            }

            self::format($sheet, (array) ($input['formats'] ?? []));
        }

        if ($cells === 0) {
            throw new ToolException('Tabel kosong. Isi rows dengan daftar baris, tiap baris berupa daftar teks.');
        }

        $book->setActiveSheetIndex(0);

        return self::write($book, $csv);
    }

    // ── Editing ─────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $changes
     * @return array{string, list<string>}
     */
    public static function edit(string $path, array $changes, bool $csv): array
    {
        $book = self::open($path, true);
        $done = 0;

        foreach (array_filter((array) ($changes['cells'] ?? []), 'is_array') as $change) {
            $sheet = self::sheet($book, $change['sheet'] ?? null);
            $address = strtoupper(str_replace('$', '', trim((string) ($change['cell'] ?? ''))));

            if (preg_match('/^[A-Z]{1,3}[1-9]\d{0,6}$/', $address) !== 1) {
                throw new ToolException("Alamat sel \"{$address}\" tidak dikenali. Contoh yang benar: B5.");
            }

            self::put($sheet->getCell($address), $change['value'] ?? '');
            $done++;
        }

        foreach (array_filter((array) ($changes['append_rows'] ?? []), 'is_array') as $change) {
            $sheet = self::sheet($book, $change['sheet'] ?? null);
            $above = $sheet->getHighestDataRow();

            foreach (array_values((array) ($change['values'] ?? [])) as $c => $value) {
                $sheet->duplicateStyle($sheet->getStyle([$c + 1, $above]), Coordinate::stringFromColumnIndex($c + 1).($above + 1));
                self::put($sheet->getCell([$c + 1, $above + 1]), $value);
            }

            $done++;
        }

        // From the bottom, so the numbers the model saw stay right.
        $rows = array_filter((array) ($changes['delete_rows'] ?? []), 'is_array');
        usort($rows, fn (array $a, array $b): int => (int) ($b['row'] ?? 0) <=> (int) ($a['row'] ?? 0));

        foreach ($rows as $change) {
            if ((int) ($change['row'] ?? 0) > 0) {
                self::sheet($book, $change['sheet'] ?? null)->removeRow((int) $change['row']);
                $done++;
            }
        }

        foreach (array_filter((array) ($changes['formats'] ?? []), 'is_array') as $format) {
            self::format(self::sheet($book, $format['sheet'] ?? null), [$format]);
            $done++;
        }

        if ($done === 0) {
            throw new ToolException('Tidak ada perubahan yang disebutkan.');
        }

        return self::write($book, $csv);
    }

    // ── Internals ───────────────────────────────────────────────────────────

    private static function open(string $path, bool $whole = false): Spreadsheet
    {
        $zip = new ZipArchive;
        $size = (int) filesize($path);

        if ($zip->open($path) === true) {
            $size = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $size += preg_match('/\.xml$/', (string) $stat['name']) === 1 ? $stat['size'] : 0;
            }

            $zip->close();
            $type = 'Xlsx';
        } else {
            $type = 'Csv';
        }

        // Every cell becomes an object, many times the size it has in the file.
        if (! AttachmentExtractor::fits($size * ($whole ? 16 : 12))) {
            throw new ToolException('Tabel itu terlalu besar untuk server ini.');
        }

        try {
            $reader = IOFactory::createReader($type);

            if ($whole) {
                $reader->setIncludeCharts(true);
            }

            return $reader->load($path);
        } catch (Throwable) {
            throw new ToolException('Berkas tabel itu tidak bisa dibuka.');
        }
    }

    private static function sheet(Spreadsheet $book, mixed $name): Worksheet
    {
        if (! is_string($name) || trim($name) === '') {
            return $book->getActiveSheet();
        }

        return $book->getSheetByName(trim($name))
            ?? throw new ToolException("Lembar \"{$name}\" tidak ada. Yang ada: ".implode(', ', $book->getSheetNames()).'.');
    }

    private static function title(Spreadsheet $book, string $name, int $number): string
    {
        $name = trim(mb_substr((string) preg_replace('/[\[\]*?:\/\\\\\']/', ' ', $name), 0, 28));
        $name = $name !== '' ? $name : "Lembar {$number}";

        return $book->getSheetByName($name) === null ? $name : "{$name} {$number}";
    }

    /** Text that is a number becomes one; an identity or phone number does not. */
    private static function put(Cell $cell, mixed $value): void
    {
        if (! is_scalar($value)) {
            $cell->setValueExplicit('', DataType::TYPE_STRING);

            return;
        }

        $text = is_bool($value) ? ($value ? 'TRUE' : 'FALSE') : trim((string) $value);

        if (str_starts_with($text, '=') && strlen($text) > 1 && preg_match(self::UNSAFE, $text) !== 1) {
            $cell->setValueExplicit($text, DataType::TYPE_FORMULA);
        } elseif (preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $text) === 1) {
            $cell->setValueExplicit($text + 0, DataType::TYPE_NUMERIC);
        } elseif (preg_match('/^-?\d{1,4}(\.\d+)?%$/', $text) === 1) {
            $cell->setValueExplicit((float) $text / 100, DataType::TYPE_NUMERIC);
            $cell->getStyle()->getNumberFormat()->setFormatCode(str_contains($text, '.') ? '0.00%' : '0%');
        } else {
            $cell->setValueExplicit(mb_substr($text, 0, 32000), DataType::TYPE_STRING);
        }
    }

    /** @param  array<mixed>  $formats */
    private static function format(Worksheet $sheet, array $formats): void
    {
        foreach (array_filter($formats, 'is_array') as $format) {
            $range = strtoupper(trim((string) ($format['range'] ?? '')));
            $code = trim((string) ($format['format'] ?? ''));

            if ($code !== '' && preg_match('/^[A-Z]{1,3}\d{1,7}(:[A-Z]{1,3}\d{1,7})?$/', $range) === 1) {
                $sheet->getStyle($range)->getNumberFormat()->setFormatCode($code);
            }
        }
    }

    /** Column widths by the text in them. Excel's own measuring needs fonts the server lacks. */
    private static function fit(Worksheet $sheet, int $columns): void
    {
        for ($c = 1; $c <= $columns; $c++) {
            $longest = 6;

            for ($row = 1, $rows = min(500, $sheet->getHighestDataRow()); $row <= $rows; $row++) {
                $value = (string) $sheet->getCell([$c, $row])->getValue();
                $longest = max($longest, str_starts_with($value, '=') ? 10 : mb_strlen(Str::before($value, "\n")));
            }

            $letter = Coordinate::stringFromColumnIndex($c);
            $sheet->getColumnDimension($letter)->setWidth(min(60, $longest * 1.1 + 2));

            if ($longest > 55) {
                $sheet->getStyle("{$letter}1:{$letter}".$sheet->getHighestDataRow())->getAlignment()->setWrapText(true);
            }
        }
    }

    /** @return array{string, list<string>} */
    private static function write(Spreadsheet $book, bool $csv): array
    {
        $notes = [];

        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->getCoordinates() as $address) {
                $cell = $sheet->getCell($address);

                if ($cell->getDataType() !== DataType::TYPE_FORMULA || count($notes) >= 10) {
                    continue;
                }

                try {
                    $result = $cell->getCalculatedValue();
                } catch (Throwable) {
                    $result = '#ERROR';
                }

                if (is_string($result) && str_starts_with($result, '#')) {
                    $notes[] = "Rumus di {$sheet->getTitle()}!{$address} ({$cell->getValue()}) menghasilkan {$result}.";
                }
            }
        }

        $path = DocumentMaker::temporaryFolder().'/'.Str::uuid().($csv ? '.csv' : '.xlsx');

        try {
            $writer = IOFactory::createWriter($book, $csv ? 'Csv' : 'Xlsx');

            if (! $csv) {
                $writer->setIncludeCharts(true);
            }

            try {
                $writer->save($path);
            } catch (Throwable) {
                // A formula this library cannot work out; Excel does it on opening.
                $writer->setPreCalculateFormulas(false);
                $writer->save($path);
            }

            return [(string) file_get_contents($path), $notes];
        } finally {
            @unlink($path);
            $book->disconnectWorksheets();
        }
    }
}

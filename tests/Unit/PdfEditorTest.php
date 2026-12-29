<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AttachmentExtractor;
use App\Services\ChatTools\DocumentMaker;
use App\Services\ChatTools\PdfEditor;
use App\Services\ChatTools\ToolException;
use App\Support\Pdf\PdfFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PdfEditorTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/fixtures/{$name}.pdf"));
    }

    /** What a reader sees, spaces aside: PDFs place words rather than store spaces. */
    private function text(string $pdf): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, $pdf);

        try {
            return (string) preg_replace('/\s+/u', '', (string) AttachmentExtractor::extract($path, 'application/pdf'));
        } finally {
            unlink($path);
        }
    }

    /** @param  list<string>  $pages */
    private function pdf(array $pages): string
    {
        return DocumentMaker::pdf(
            implode('', array_map(fn (string $page, int $i): string => '<p'.($i > 0 ? ' style="page-break-before: always"' : '').">{$page}</p>", $pages, array_keys($pages))),
            fn () => null,
        );
    }

    /** @param  list<string>  $lines  drawing instructions */
    private function raw(array $lines, string $page = ''): string
    {
        $content = implode("\n", $lines);

        // No table at all: reading it also covers damaged files.
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            ."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 300 300] >>\nendobj\n"
            ."3 0 obj\n<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> {$page} >>\nendobj\n"
            .'4 0 obj'."\n<< /Length ".strlen($content)." >>\nstream\n{$content}\nendstream\nendobj\n"
            ."5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>\nendobj\n";
    }

    private function content(string $pdf, int $page = 0): string
    {
        $file = PdfFile::parse($pdf);

        return $file->pageContent($file->pageIds()[$page]);
    }

    /** @return array<string, array{string}> */
    public static function producers(): array
    {
        return ['a browser' => ['peramban'], 'LibreOffice, packed objects' => ['libreoffice']];
    }

    #[Test]
    #[DataProvider('producers')]
    public function text_is_replaced_in_files_from_real_programs(string $name): void
    {
        [$pdf, $notes] = PdfEditor::edit($this->fixture($name), ['replace' => [
            ['find' => '12 Januari 2027', 'text' => '25 Februari 2028'],
            ['find' => 'Rp 150.000', 'text' => 'Rp 175.500'],
        ]]);

        $text = $this->text($pdf);

        $this->assertStringContainsString('diganti di 1 tempat', $notes[0]);
        $this->assertStringContainsString('25Februari2028', $text);
        $this->assertStringContainsString('Rp175.500', $text);
        $this->assertStringNotContainsString('12Januari2027', $text);
        $this->assertStringNotContainsString('150.000', $text);
        // The rest of the line is still there.
        $this->assertStringContainsString('diaulautama', $text);
    }

    #[Test]
    public function a_replacement_can_use_letters_the_embedded_font_does_not_have(): void
    {
        [$pdf] = PdfEditor::edit($this->fixture('libreoffice'), ['replace' => [['find' => 'Biaya pendaftaran', 'text' => 'Ongkos xylofon Zq']]]);

        $this->assertStringContainsString('OngkosxylofonZq', $this->text($pdf));
    }

    #[Test]
    public function text_split_over_several_instructions_is_found_and_its_neighbours_stay_put(): void
    {
        $pdf = $this->raw(['BT /F1 10 Tf 20 200 Td [(Har) -20 (ga: )] TJ (100) Tj ( rupiah) Tj ET']);

        [$edited] = PdfEditor::edit($pdf, ['replace' => [['find' => 'Harga: 100', 'text' => 'Biaya 90']]]);

        $this->assertStringContainsString('Biaya90rupiah', $this->text($edited));
        // The old words are gone from the file, not covered up.
        $this->assertStringNotContainsString('Har', $this->content($edited));
    }

    #[Test]
    public function a_replacement_that_cannot_fit_is_refused_with_the_reason(): void
    {
        $pdf = $this->raw(['BT /F1 10 Tf 20 200 Td (Budi) Tj 40 0 Td (80) Tj ET']);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('terlalu panjang');

        PdfEditor::edit($pdf, ['replace' => [['find' => 'Budi', 'text' => 'Muhammad Abdurrahman Wahid']]]);
    }

    #[Test]
    public function text_that_is_not_there_is_reported(): void
    {
        [, $notes] = PdfEditor::edit($this->fixture('peramban'), ['replace' => [
            ['find' => 'Budi', 'text' => 'Sari'],
            ['find' => 'tidak ada di sini', 'text' => 'x'],
        ]]);

        $this->assertStringContainsString('TIDAK DITEMUKAN', $notes[1]);

        $this->expectException(ToolException::class);
        PdfEditor::edit($this->fixture('peramban'), ['replace' => [['find' => 'tidak ada di sini', 'text' => 'x']]]);
    }

    #[Test]
    public function the_hidden_text_of_a_scan_is_not_pretended_to_be_the_page(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('hasil scan');

        PdfEditor::edit($this->raw(['BT 3 Tr /F1 10 Tf 20 200 Td (Tahun 2026) Tj ET']), ['replace' => [['find' => '2026', 'text' => '2027']]]);
    }

    #[Test]
    public function pages_can_be_picked_reordered_and_repeated(): void
    {
        $pdf = $this->pdf(['Satu', 'Dua', 'Tiga', 'Empat']);

        [$edited, $notes] = PdfEditor::edit($pdf, ['pages' => '3-,1,1']);

        $this->assertSame('TigaEmpatSatuSatu', $this->text($edited));
        $this->assertSame(['Jumlah halaman sekarang: 4.'], $notes);
    }

    #[Test]
    public function a_removed_page_leaves_the_file_as_well(): void
    {
        $pdf = $this->pdf(['Boleh dibaca', str_repeat('Rahasia negara. ', 400)]);

        [$edited] = PdfEditor::edit($pdf, ['pages' => '1']);

        $this->assertCount(1, PdfFile::parse($edited)->pageIds());
        $this->assertSame(1, preg_match_all('/\/Type \/Page\b/', $edited));
    }

    #[Test]
    public function files_are_joined_and_numbered(): void
    {
        [$edited] = PdfEditor::edit($this->pdf(['Satu', 'Dua']), ['page_numbers' => true], [$this->fixture('peramban')]);

        $text = $this->text($edited);

        $this->assertCount(3, PdfFile::parse($edited)->pageIds());
        $this->assertStringContainsString('Pengumuman', $text);
        $this->assertStringContainsString('3/3', $text);
    }

    #[Test]
    public function a_page_is_turned_and_added_text_follows_the_way_it_is_read(): void
    {
        [$edited] = PdfEditor::edit($this->raw(['BT /F1 10 Tf 20 200 Td (Isi) Tj ET']), [
            'rotate' => [['degrees' => 90]],
            'add_text' => [['text' => "LUNAS\nBandung", 'position' => 'atas-kanan']],
        ]);

        $file = PdfFile::parse($edited);

        $this->assertSame('90', $file->page($file->pageIds()[0])['/Rotate']);
        $this->assertStringContainsString('0 1 -1 0 300.00 0.00 cm', $this->content($edited));
        $this->assertStringContainsString('LUNAS', $this->text($edited));
    }

    #[Test]
    public function a_page_that_does_not_exist_is_an_error(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('punya 2 halaman');

        PdfEditor::edit($this->pdf(['Satu', 'Dua']), ['pages' => '1,5']);
    }

    #[Test]
    public function an_empty_page_is_no_obstacle(): void
    {
        $file = PdfFile::parse($this->raw(['BT ET']));
        $file->setPageContent(3, '');

        [$edited] = PdfEditor::edit($file->write(), ['add_text' => [['text' => 'Isi', 'position' => 'tengah']]]);

        $this->assertStringContainsString('Isi', $this->text($edited));
    }

    #[Test]
    public function a_protected_file_is_refused_in_words(): void
    {
        $pdf = str_replace('%%EOF', '', $this->raw(['BT ET']))."trailer\n<< /Root 1 0 R /Encrypt << /Filter /Standard >> >>\n";

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('terkunci');

        PdfEditor::edit($pdf, ['page_numbers' => true]);
    }

    #[Test]
    public function something_that_is_no_pdf_is_refused_in_words(): void
    {
        $this->expectException(ToolException::class);

        PdfEditor::edit('bukan pdf', ['page_numbers' => true]);
    }
}

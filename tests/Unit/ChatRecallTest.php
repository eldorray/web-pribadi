<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ChatRecall;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChatRecallTest extends TestCase
{
    #[Test]
    public function a_marker_on_its_own_line_is_taken_out_of_the_answer(): void
    {
        $result = ChatRecall::extract("Baik, saya catat.\n\n[INGAT: Mengajar English Pronunciation]\n");

        $this->assertSame('Baik, saya catat.', $result['content']);
        $this->assertSame(['Mengajar English Pronunciation'], $result['facts']);
    }

    #[Test]
    public function several_markers_and_any_letter_case_are_understood(): void
    {
        $result = ChatRecall::extract("Siap.\n[ingat: Suka jawaban singkat]\n  [Ingat:Dosen di Banten]  ");

        $this->assertSame('Siap.', $result['content']);
        $this->assertSame(['Suka jawaban singkat', 'Dosen di Banten'], $result['facts']);
    }

    #[Test]
    public function a_marker_inside_a_sentence_is_ordinary_text(): void
    {
        $text = 'Format [INGAT: contoh] dipakai untuk menyimpan memori.';

        $this->assertSame(['content' => $text, 'facts' => []], ChatRecall::extract($text));
    }

    #[Test]
    public function an_empty_or_overlong_fact_is_dropped_or_cut(): void
    {
        $result = ChatRecall::extract("Ok.\n[INGAT:   ]\n[INGAT: ".str_repeat('a', 400).']');

        $this->assertCount(1, $result['facts']);
        $this->assertSame(ChatRecall::MAX_MEMORY_CHARS, mb_strlen($result['facts'][0]));
    }

    #[Test]
    public function a_marker_split_across_chunks_never_reaches_the_stream(): void
    {
        $held = '';
        $shown = '';

        foreach (['Baik, saya catat. [', 'ING', 'AT: Mengajar fonetik]'] as $chunk) {
            $shown .= ChatRecall::streamable($held, $chunk);
        }

        $this->assertSame('Baik, saya catat. ', $shown);
    }

    #[Test]
    public function a_bracket_that_is_not_a_marker_is_released(): void
    {
        $held = '';
        $shown = '';

        foreach (['lihat [', '1] dan [I', 'SI] ya'] as $chunk) {
            $shown .= ChatRecall::streamable($held, $chunk);
        }

        $this->assertSame('lihat [1] dan [ISI] ya', $shown.$held);
        $this->assertStringStartsWith('lihat [1] dan ', $shown);
    }
}

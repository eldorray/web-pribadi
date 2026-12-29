<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Chat\Page;
use App\Models\AiModel;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatUser;
use App\Models\SiteSetting;
use App\Services\AiClient;
use App\Services\ChatHistory;
use App\Services\ChatTools\Toolbox;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/** Pictures inside PDF and Word files: sent once, and again when asked for. */
class ChatPicturesTest extends TestCase
{
    use RefreshDatabase;

    private ChatUser $user;

    /** @var list<array<string, mixed>> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        SiteSetting::set('ai_base_url', 'https://ai.test/v1', 'text', 'ai');
        SiteSetting::set('ai_streaming', '0', 'text', 'ai');
        AiClient::setApiKey('sk-TEST');

        $this->user = ChatUser::create(['name' => 'Ayu', 'pin' => Hash::make('123456')]);
        app()->instance('chatUser', $this->user);

        AiModel::create(['model_id' => 'sees', 'label' => 'Sees', 'is_enabled' => true, 'is_default' => true, 'supports_vision' => true]);
        AiModel::create(['model_id' => 'blind', 'label' => 'Blind', 'is_enabled' => true, 'supports_vision' => false]);
    }

    private function page(?ChatConversation $conversation = null): Testable
    {
        return Livewire::test(Page::class, $conversation === null ? [] : ['conversation' => $conversation]);
    }

    private function says(string $text = 'ok'): PromiseInterface
    {
        return Http::response('data: '.json_encode(['choices' => [['delta' => ['content' => $text]]]])."\n\ndata: [DONE]\n\n");
    }

    private function asksFor(string $file, string $pages): PromiseInterface
    {
        return Http::response('data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [[
            'index' => 0, 'id' => 'c1', 'type' => 'function',
            'function' => ['name' => 'view_pages', 'arguments' => json_encode(['file' => $file, 'pages' => $pages])],
        ]]]]]])."\n\ndata: [DONE]\n\n");
    }

    /** @param  list<PromiseInterface>|callable(array<string, mixed>): PromiseInterface  $rounds */
    private function provider(array|callable $rounds = []): void
    {
        Http::fake(['ai.test/*' => function (Request $request) use (&$rounds) {
            $this->requests[] = $body = json_decode($request->body(), true);

            return is_callable($rounds) ? $rounds($body) : (array_shift($rounds) ?? $this->says());
        }]);
    }

    /** @return list<string> the label before each picture of a request */
    private function pictures(int $request): array
    {
        $labels = [];

        foreach ($this->requests[$request]['messages'] as $message) {
            foreach (is_array($message['content']) ? $message['content'] : [] as $i => $part) {
                if ($part['type'] === 'image_url') {
                    $before = $message['content'][$i - 1] ?? [];
                    $labels[] = ($before['type'] ?? '') === 'text' && str_starts_with($before['text'], '[') ? trim($before['text'], '[]') : 'foto';
                }
            }
        }

        return $labels;
    }

    private function prompt(int $request): string
    {
        return (string) json_encode($this->requests[$request]['messages'], JSON_UNESCAPED_UNICODE);
    }

    private function pdf(string $text = 'Pengumuman ini memuat cukup banyak teks untuk dianggap bukan hasil scan sama sekali.'): string
    {
        $stream = "BT /F1 12 Tf 10 90 Td ({$text}) Tj ET";

        $out = "%PDF-1.4\n";
        $xref = "xref\n0 6\n0000000000 65535 f \n";

        foreach ([
            '<</Type/Catalog/Pages 2 0 R>>',
            '<</Type/Pages/Kids[3 0 R]/Count 1>>',
            '<</Type/Page/Parent 2 0 R/MediaBox[0 0 999 99]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>',
            '<</Length '.strlen($stream).">>\nstream\n{$stream}\nendstream",
            '<</Type/Font/Subtype/Type1/BaseFont/Helvetica/Encoding/WinAnsiEncoding>>',
        ] as $index => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($out));
            $out .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        return $out.$xref."trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n".strlen($out)."\n%%EOF";
    }

    /**
     * Attach a PDF and the pages chat.js would send with it.
     *
     * @param  list<int>  $sent
     * @param  list<int>  $pictured
     */
    private function attach(Testable $page, array $sent, int $total, array $pictured, string $name = 'Modul.pdf', ?string $text = null): Testable
    {
        $page->set('uploads', [UploadedFile::fake()->createWithContent($name, $this->pdf($text ?? str_repeat('Kalimat biasa di dalam modul. ', 2 * $total)))]);
        $key = substr($page->get('uploads')[0]->getFilename(), 0, 30);

        return $page->set('pages', array_map(
            fn (int $n) => UploadedFile::fake()->image("{$key}-{$n}-of-{$total}".(in_array($n, $pictured, true) ? '-p' : '').'.jpg', 20, 20),
            $sent,
        ));
    }

    /** @param  array<string, array{int, int}|string>  $pictures  size in pixels, or raw bytes, by file name */
    private function docx(string $body, array $pictures): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $relations = '';

        foreach ($pictures as $name => $picture) {
            if (is_array($picture)) {
                $canvas = imagecreatetruecolor(...$picture);
                ob_start();
                imagepng($canvas);
                $picture = (string) ob_get_clean();
            }

            $zip->addFromString("word/media/{$name}", $picture);
            $relations .= '<Relationship Id="'.pathinfo($name, PATHINFO_FILENAME).'" Type="image" Target="media/'.$name.'"/>';
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/_rels/document.xml.rels', "<Relationships>{$relations}</Relationships>");
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>');
        $zip->close();

        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function drawing(string $id, float $width = 8, float $height = 5): string
    {
        return '<w:p><w:r><w:drawing><wp:anchor><wp:posOffset>12345</wp:posOffset><wp:extent cx="'.(int) ($width * 360000).'" cy="'.(int) ($height * 360000).'"/>'
            .'<a:blip r:embed="'.$id.'"/></wp:anchor></w:drawing></w:r></w:p>';
    }

    private function paragraph(string $text): string
    {
        return "<w:p><w:r><w:t>{$text}</w:t></w:r></w:p>";
    }

    // ── PDF ─────────────────────────────────────────────────────────────────

    #[Test]
    public function pages_with_pictures_go_along_once(): void
    {
        $this->provider();

        $page = $this->attach($this->page(), [1, 2, 3], 3, [2])->set('prompt', 'Jelaskan gambarnya')->call('send')
            ->assertHasNoErrors()
            ->assertSee('Gambarnya ikut dibaca');

        $this->assertSame(['Modul.pdf, halaman 1', 'Modul.pdf, halaman 2', 'Modul.pdf, halaman 3'], $this->pictures(0));
        $this->assertStringContainsString('Kalimat biasa di dalam modul', $this->prompt(0));
        $this->assertStringContainsString('Halaman yang memuat gambar atau grafik: 2.', $this->prompt(0));

        $page->set('prompt', 'Terus?')->call('send');

        $this->assertSame([], $this->pictures(1));
        $this->assertStringContainsString('Kalimat biasa di dalam modul', $this->prompt(1));
        $this->assertStringContainsString('Gambar halaman 1 sampai 3 tidak disertakan di sini. Kalau perlu melihatnya, pakai view_pages.', $this->prompt(1));
    }

    #[Test]
    public function writing_the_answer_again_or_after_a_failure_takes_the_pictures_along(): void
    {
        $this->provider([Http::response(['error' => ['message' => 'quota']], 429)]);

        $page = $this->attach($this->page(), [1], 1, [1])->set('prompt', 'Jelaskan')->call('send');
        // Not the retry button, but simply asking again.
        $page->set('prompt', 'Coba lagi')->call('send');
        $page->call('regenerate', ChatMessage::where('role', 'assistant')->where('is_error', false)->value('id'));
        $page->set('prompt', 'Lanjut')->call('send');

        $this->assertSame([1, 1, 1, 0], array_map(fn (int $i): int => count($this->pictures($i)), [0, 1, 2, 3]));
    }

    #[Test]
    public function photos_and_scans_still_go_along_every_time(): void
    {
        $this->provider();

        $page = $this->attach($this->page(), [1, 2], 2, [], 'scan.pdf', ' ')->set('prompt', 'Baca')->call('send');
        $page->set('prompt', 'Terus?')->call('send');

        $this->assertSame(['scan.pdf, halaman 1', 'scan.pdf, halaman 2'], $this->pictures(1));
    }

    #[Test]
    public function the_model_can_ask_to_see_a_page_again(): void
    {
        $this->provider([$this->says(), $this->asksFor('modul.pdf', '3, 7-8'), $this->says('Itu diagram.')]);

        $page = $this->attach($this->page(), [1, 2, 3], 3, [2])->set('prompt', 'Ringkas')->call('send');
        $page->set('prompt', 'Apa gambar di halaman 3?')->call('send');

        $this->assertContains('view_pages', array_map(fn (array $tool): string => $tool['function']['name'], $this->requests[1]['tools']));
        $this->assertSame(['Modul.pdf, halaman 3'], $this->pictures(2));

        [$result, $shown] = array_slice($this->requests[2]['messages'], -2);
        $this->assertSame('tool', $result['role']);
        $this->assertStringContainsString('Yang lain tidak ada', $result['content']);
        $this->assertSame('user', $shown['role']);
        $this->assertSame('Itu diagram.', ChatMessage::latest('id')->value('content'));
    }

    #[Test]
    public function a_provider_that_refuses_a_picture_asked_for_still_answers(): void
    {
        $this->provider([$this->says(), $this->asksFor('Modul.pdf', '1'), Http::response(['error' => ['message' => 'unexpected user message']], 400), $this->says('Lampirkan lagi ya.')]);

        $page = $this->attach($this->page(), [1], 1, [1])->set('prompt', 'Ringkas')->call('send');
        $page->set('prompt', 'Gambar apa?')->call('send');

        $this->assertSame([], $this->pictures(3));
        $this->assertStringContainsString('tidak bisa ditampilkan', $this->prompt(3));
        $this->assertSame('Lampirkan lagi ya.', ChatMessage::latest('id')->value('content'));
    }

    #[Test]
    public function fewer_pages_are_sent_when_the_provider_refuses_many(): void
    {
        // Refuses without saying why, and with tools and without.
        $this->provider(function (array $body): PromiseInterface {
            $count = substr_count((string) json_encode($body), '"image_url":{');

            return $count > 20 ? Http::response(['error' => ['message' => 'bad request']], 400) : $this->says('Terbaca');
        });

        $this->attach($this->page(), range(1, 30), 30, [25, 28])->set('prompt', 'Ringkas')->call('send')
            ->assertSee('Terbaca')
            ->assertSee('20 dari 30 halaman dibaca beserta gambarnya')
            ->assertSee('Gambarnya tidak terkirim: halaman 19 sampai 24, 26, 27, 29, 30');

        $sent = $this->pictures(array_key_last($this->requests));
        $this->assertCount(20, $sent);
        // The pages with something on them are kept.
        $this->assertContains('Modul.pdf, halaman 25', $sent);
        $this->assertContains('Modul.pdf, halaman 28', $sent);
        // And the tools are not blamed for it.
        $this->assertArrayHasKey('tools', end($this->requests));
    }

    #[Test]
    public function a_wrong_key_is_not_mistaken_for_too_many_pictures(): void
    {
        $this->provider(fn () => Http::response(['error' => ['message' => 'invalid token']], 401));

        $this->attach($this->page(), range(1, 30), 30, [1])->set('prompt', 'Ringkas')->call('send');

        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function a_model_that_cannot_see_answers_from_the_text_and_says_so(): void
    {
        $this->provider();

        $page = $this->attach($this->page()->set('modelId', 'blind'), [1, 2], 2, [1])->set('prompt', 'Ringkas')->call('send')
            ->assertHasNoErrors()
            ->assertSee('Gambarnya tidak terbaca oleh model ini');

        $this->assertSame([], $this->pictures(0));
        $this->assertStringContainsString('tidak terlihat oleh model ini', $this->prompt(0));

        // Nobody has looked yet, so a model that can see gets them after all.
        $page->set('modelId', 'sees')->set('prompt', 'Sekarang?')->call('send')->assertDontSee('Gambarnya tidak terbaca oleh model ini');
        $this->assertCount(2, $this->pictures(1));
    }

    #[Test]
    public function more_than_fifty_pages_are_refused(): void
    {
        $this->provider();

        $this->attach($this->page(), range(1, 51), 60, [1])->set('prompt', 'x')->call('send')->assertHasErrors('pages');
    }

    // ── Word ────────────────────────────────────────────────────────────────

    #[Test]
    public function pictures_in_a_word_file_are_numbered_where_they_stand(): void
    {
        $this->provider();

        $body = $this->drawing('logo', 2.5, 2.5)
            .$this->paragraph('Soal pertama')
            // Written twice by Word, once for old programs.
            .'<mc:AlternateContent><mc:Choice Requires="wps">'.$this->drawing('apel').'</mc:Choice><mc:Fallback>'.$this->paragraph('GANDA').'<v:imagedata r:id="apel"/></mc:Fallback></mc:AlternateContent>'
            .$this->paragraph('Soal kedua')
            .$this->drawing('ikon', 0.6, 0.6)
            .$this->drawing('peta')
            .$this->paragraph('Soal ketiga')
            .$this->drawing('lama')
            .'<w:p><w:r><w:drawing><c:chart r:id="grafik"/></w:drawing></w:r></w:p>'
            .$this->drawing('rusak');

        $file = $this->docx($body, ['logo.png' => [50, 50], 'apel.png' => [3000, 1500], 'ikon.png' => [16, 16], 'peta.png' => [40, 30], 'lama.wmf' => 'WMF', 'rusak.png' => 'bukan gambar']);

        $this->page()->set('uploads', [UploadedFile::fake()->createWithContent('Soal.docx', $file)])->set('prompt', 'Jawab soalnya')->call('send')
            ->assertHasNoErrors()
            ->assertSee('2 dari 3 gambar ikut dibaca')
            ->assertSee('3 grafik atau gambar tidak terbaca');

        $this->assertSame(['Soal.docx, gambar 1', 'Soal.docx, gambar 2'], $this->pictures(0));

        $attachment = ChatMessage::where('role', 'user')->first()->attachments[0];
        $this->assertSame(
            'Soal pertama [gambar 1] Soal kedua [gambar 2] Soal ketiga [gambar yang tidak terbaca] [gambar yang tidak terbaca] [gambar 3]',
            trim((string) preg_replace('/\s+/', ' ', $attachment['text'])),
        );

        [$width, $height, $type] = getimagesize(Storage::disk('local')->path($attachment['pages'][0]));
        $this->assertSame([1600, 800, IMAGETYPE_JPEG], [$width, $height, $type]);

        $id = ChatConversation::first()->id;
        $this->page(ChatConversation::first())->call('deleteConversation', $id);
        $this->assertSame([], Storage::disk('local')->allFiles('chat'));
    }

    #[Test]
    public function an_old_word_file_shows_its_pictures_with_the_next_question(): void
    {
        $path = "chat/{$this->user->id}/lama.docx";
        Storage::disk('local')->put($path, $this->docx($this->paragraph('Soal').$this->drawing('apel'), ['apel.png' => [30, 30]]));
        $conversation = $this->oldConversation(['path' => $path, 'name' => 'Lama.docx', 'mime' => Toolbox::DOCX, 'text' => 'Soal']);
        $this->provider();

        $page = $this->page($conversation)->set('prompt', 'Gambar apa?')->call('send');
        $page->set('prompt', 'Terus?')->call('send');

        $this->assertSame(['Lama.docx, gambar 1'], $this->pictures(0));
        $this->assertSame([], $this->pictures(1));
        $this->assertCount(2, Storage::disk('local')->allFiles('chat'));
    }

    // ── Old conversations ───────────────────────────────────────────────────

    /** @param  array<string, mixed>  $attachment */
    private function oldConversation(array $attachment): ChatConversation
    {
        $conversation = $this->user->conversations()->create(['title' => 'Lama']);
        $conversation->messages()->create(['role' => 'user', 'content' => 'Ini', 'attachments' => [$attachment]]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Baik.', 'model' => 'sees']);

        return $conversation;
    }

    private function oldPdf(?string $text = null): ChatConversation
    {
        $path = "chat/{$this->user->id}/lama.pdf";
        Storage::disk('local')->put($path, $this->pdf());

        return $this->oldConversation(['path' => $path, 'name' => 'Lama.pdf', 'mime' => 'application/pdf', 'text' => $text ?? str_repeat('Teks modul lama. ', 30)]);
    }

    private function signedIn(): static
    {
        $cookie = $this->post('/chat/pin', ['pin' => '123456'])->getCookie('chat_session', false)->getValue();

        return $this->withCredentials()->withUnencryptedCookie('chat_session', $cookie);
    }

    /** @param  list<int>  $numbers */
    private function pagesStep(string $url, string $run, array $numbers): TestResponse
    {
        return $this->post($url, ['step' => 'pages', 'run' => $run, 'numbers' => $numbers,
            'pages' => array_map(fn (int $n) => UploadedFile::fake()->image("{$n}.jpg", 10, 10), $numbers)], ['Accept' => 'application/json']);
    }

    #[Test]
    public function an_old_pdf_is_prepared_and_goes_along_with_the_next_question(): void
    {
        $conversation = $this->oldPdf();
        $message = $conversation->messages()->first();
        $url = route('chat.file.pages', ['message' => $message->id, 'index' => 0]);
        $this->provider();

        $page = $this->page($conversation)->assertSeeHtml('data-chat-old-files');
        $this->signedIn();

        // A tab that was closed halfway leaves nothing behind.
        $this->postJson($url, ['step' => 'start', 'run' => 'a'])->assertOk();
        $this->pagesStep($url, 'a', [1])->assertOk();
        $this->postJson($url, ['step' => 'start', 'run' => 'b'])->assertOk();
        $this->pagesStep($url, 'a', [2])->assertStatus(409);
        $this->pagesStep($url, 'b', [1, 4])->assertOk();
        $this->pagesStep($url, 'b', [7])->assertOk();
        $this->assertCount(4, Storage::disk('local')->allFiles('chat'));

        // An answer that is being written has not seen them.
        Cache::put(Page::busyKey($conversation), true, 60);
        $this->postJson($url, ['step' => 'done', 'run' => 'b', 'total' => 9, 'pictured' => [4]])->assertStatus(423);
        Cache::forget(Page::busyKey($conversation));
        $this->postJson($url, ['step' => 'done', 'run' => 'b', 'total' => 9, 'pictured' => [4]])->assertOk();

        $page->set('prompt', 'Gambar apa?')->call('send')->assertDontSeeHtml('data-chat-old-files')->assertSee('3 dari 9 halaman dibaca beserta gambarnya')->assertSee('Gambarnya tidak terkirim: halaman 2, 3, 5, 6, 8, 9');
        $page->set('prompt', 'Terus?')->call('send');

        $this->assertSame(['Lama.pdf, halaman 1', 'Lama.pdf, halaman 4', 'Lama.pdf, halaman 7'], $this->pictures(0));
        $this->assertSame([], $this->pictures(1));
        $this->postJson($url, ['step' => 'start', 'run' => 'c'])->assertNotFound();
    }

    #[Test]
    public function an_old_pdf_without_pictures_is_looked_at_only_once(): void
    {
        $conversation = $this->oldPdf();
        $url = route('chat.file.pages', ['message' => $conversation->messages()->first()->id, 'index' => 0]);
        $this->signedIn();

        $this->postJson($url, ['step' => 'start', 'run' => 'a'])->assertOk();
        $this->postJson($url, ['step' => 'done', 'run' => 'a', 'total' => 2])->assertOk();

        $this->page($conversation)->assertDontSeeHtml('data-chat-old-files');
    }

    #[Test]
    public function an_old_pdf_that_keeps_failing_is_left_alone(): void
    {
        $conversation = $this->oldPdf();
        $url = route('chat.file.pages', ['message' => $conversation->messages()->first()->id, 'index' => 0]);
        $this->signedIn();

        foreach (['a', 'b'] as $run) {
            $this->page($conversation)->assertSeeHtml('data-chat-old-files');
            $this->postJson($url, ['step' => 'start', 'run' => $run])->assertOk();
        }

        $this->page($conversation)->assertDontSeeHtml('data-chat-old-files');
    }

    #[Test]
    public function another_persons_pdf_cannot_be_given_pages(): void
    {
        $conversation = $this->oldPdf();
        $conversation->update(['chat_user_id' => ChatUser::create(['name' => 'Budi', 'pin' => Hash::make('654321')])->id]);

        $this->signedIn()->postJson(route('chat.file.pages', ['message' => $conversation->messages()->first()->id, 'index' => 0]), ['step' => 'start', 'run' => 'a'])
            ->assertNotFound();
    }

    #[Test]
    public function page_numbers_are_written_as_ranges(): void
    {
        $this->assertSame('1 sampai 4, 6, 7, 9', ChatHistory::ranges([9, 1, 2, 3, 4, 7, 6]));
    }
}

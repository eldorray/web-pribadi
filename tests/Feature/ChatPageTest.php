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
use App\Services\AttachmentExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChatPageTest extends TestCase
{
    use RefreshDatabase;

    private ChatUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        SiteSetting::set('ai_base_url', 'https://ai.test/v1', 'text', 'ai');
        SiteSetting::set('ai_streaming', '0', 'text', 'ai');
        AiClient::setApiKey('sk-TEST');

        $this->user = ChatUser::create(['name' => 'Ayu', 'pin' => Hash::make('123456')]);

        AiModel::create([
            'model_id' => 'chat-basic',
            'label' => 'Chat Basic',
            'is_enabled' => true,
            'is_default' => true,
            'supports_vision' => true,
        ]);

        AiModel::create([
            'model_id' => 'chat-effort',
            'label' => 'Chat Effort',
            'is_enabled' => true,
            'supports_effort' => true,
        ]);

        AiModel::create([
            'model_id' => 'img-model',
            'label' => 'Gambar',
            'is_enabled' => true,
            'is_default' => true,
            'is_image' => true,
        ]);
    }

    /** Bind the PIN user the way the ChatPin middleware does. */
    private function chatPage(?int $conversationId = null): Testable
    {
        app()->instance('chatUser', $this->user);

        return Livewire::test(Page::class, $conversationId === null ? [] : ['conversation' => ChatConversation::findOrFail($conversationId)]);
    }

    private function loggedInGet(string $uri)
    {
        $response = $this->post('/chat/pin', ['pin' => '123456']);

        return $this->withUnencryptedCookie('chat_session', $response->getCookie('chat_session', false)->getValue())
            ->get($uri);
    }

    private function sse(string $content): string
    {
        return 'data: '.json_encode(['choices' => [['delta' => ['content' => $content]]]])."\n\n"
            ."data: [DONE]\n\n";
    }

    private function fakeChat(string $content = 'Halo juga'): void
    {
        Http::fake([
            'ai.test/v1/chat/completions' => Http::response($this->sse($content)),
        ]);
    }

    #[Test]
    public function page_is_reachable_and_noindex(): void
    {
        $this->loggedInGet('/chat')
            ->assertOk()
            ->assertSee('noindex', false)
            ->assertSee('data-chat-pending', false)
            ->assertDontSee('sk-TEST');
    }

    #[Test]
    public function send_saves_user_and_assistant_messages(): void
    {
        $this->fakeChat('Halo juga');

        $this->chatPage()
            ->set('prompt', 'Halo')
            ->call('send')
            ->assertHasNoErrors();

        $conversation = ChatConversation::first();

        $this->assertNotNull($conversation);
        $this->assertSame('Halo', $conversation->title);
        $this->assertSame(2, $conversation->messages()->count());
        $this->assertSame('user', $conversation->messages[0]->role);
        $this->assertSame('Halo', $conversation->messages[0]->content);
        $this->assertSame('assistant', $conversation->messages[1]->role);
        $this->assertSame('Halo juga', $conversation->messages[1]->content);
        $this->assertSame('chat-basic', $conversation->messages[1]->model);
    }

    #[Test]
    public function effort_only_for_supporting_model(): void
    {
        $this->fakeChat();

        $this->chatPage()
            ->set('prompt', 'Halo')
            ->set('modelId', 'chat-basic')
            ->set('effort', 'high')
            ->call('send');

        $bodies = [];
        Http::assertSent(function (Request $request) use (&$bodies) {
            $bodies[] = $request->data();

            return true;
        });

        $this->assertArrayNotHasKey('reasoning_effort', $bodies[0]);

        $this->fakeChat();

        $this->chatPage()
            ->set('prompt', 'Halo lagi')
            ->set('modelId', 'chat-effort')
            ->set('effort', 'high')
            ->call('send');

        Http::assertSent(fn (Request $request) => ($request->data()['reasoning_effort'] ?? null) === 'high');
    }

    #[Test]
    public function rejects_invalid_attachment_type_and_count(): void
    {
        $this->chatPage()
            ->set('prompt', 'Lihat ini')
            ->set('uploads', [UploadedFile::fake()->create('jahat.exe', 10)])
            ->call('send')
            ->assertHasErrors('uploads.0');

        $this->chatPage()
            ->set('prompt', 'Terlalu banyak')
            ->set('uploads', collect(range(1, 6))
                ->map(fn (int $i) => UploadedFile::fake()->create("file{$i}.pdf", 10))
                ->all())
            ->call('send')
            ->assertHasErrors('uploads');

        $this->assertSame(0, ChatMessage::count());
    }

    #[Test]
    public function image_rejected_for_non_vision_model(): void
    {
        AiModel::where('model_id', 'chat-basic')->update(['supports_vision' => false]);

        $this->chatPage()
            ->set('prompt', 'Lihat gambar ini')
            ->set('modelId', 'chat-basic')
            ->set('uploads', [UploadedFile::fake()->image('foto.png')])
            ->call('send')
            ->assertHasErrors('uploads');

        $this->assertSame(0, ChatMessage::count());
        $this->assertSame(0, count(Storage::disk('local')->allFiles()));
    }

    #[Test]
    public function docx_text_included_in_request(): void
    {
        $this->fakeChat();

        $this->chatPage()
            ->set('prompt', 'Ringkas dokumen ini')
            ->set('uploads', [
                UploadedFile::fake()->createWithContent(
                    'catatan.docx',
                    file_get_contents(__DIR__.'/../fixtures/sample.docx'),
                ),
            ])
            ->call('send')
            ->assertHasNoErrors();

        Http::assertSent(function (Request $request) {
            $messages = $request->data()['messages'] ?? [];
            $last = end($messages);

            return is_string($last['content'] ?? null)
                && str_contains($last['content'], 'Halo dunia')
                && str_contains($last['content'], 'catatan.docx');
        });
    }

    /** A conversation whose first message carried a picture, answered once. */
    private function talkedAboutAPicture(): ChatConversation
    {
        $path = 'chat/'.$this->user->id.'/lama.png';
        Storage::disk('local')->put($path, 'PNGDATA');

        $conversation = $this->user->conversations()->create(['title' => 'Lama']);
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'Gambar lama',
            'attachments' => [['path' => $path, 'name' => 'lama.png', 'mime' => 'image/png', 'text' => null]],
        ]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Itu kucing.']);

        return $conversation;
    }

    #[Test]
    public function an_older_picture_is_still_seen_in_a_follow_up_question(): void
    {
        $conversation = $this->talkedAboutAPicture();
        $this->fakeChat();

        $this->chatPage($conversation->id)->set('prompt', 'Warnanya apa?')->call('send');

        $first = $this->turns($this->chatBodies()[0]['messages'])[0]['content'];

        $this->assertSame('Gambar lama', $first[0]['text']);
        $this->assertSame('data:image/png;base64,'.base64_encode('PNGDATA'), $first[1]['image_url']['url']);
    }

    #[Test]
    public function an_older_picture_becomes_a_note_for_a_model_that_cannot_see(): void
    {
        $conversation = $this->talkedAboutAPicture();
        $this->fakeChat();

        $this->chatPage($conversation->id)->set('modelId', 'chat-effort')->set('prompt', 'Warnanya apa?')->call('send');

        $first = $this->turns($this->chatBodies()[0]['messages'])[0]['content'];

        $this->assertStringContainsString('[gambar: lama.png, tidak terlihat oleh model ini]', $first);
    }

    #[Test]
    public function only_the_newest_pictures_go_along_when_there_are_many(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Banyak']);

        foreach (range(1, 30) as $i) {
            Storage::disk('local')->put("chat/{$i}.jpg", "FOTO{$i}");
            $conversation->messages()->create([
                'role' => 'user',
                'content' => "foto {$i}",
                'attachments' => [['path' => "chat/{$i}.jpg", 'name' => "{$i}.jpg", 'mime' => 'image/jpeg', 'text' => null]],
            ]);
        }

        $this->fakeChat();
        $this->chatPage($conversation->id)->set('prompt', 'Bandingkan')->call('send');

        $turns = $this->turns($this->chatBodies()[0]['messages']);

        $this->assertCount(25, array_filter($turns, fn (array $turn): bool => is_array($turn['content'])));
        $this->assertStringContainsString('[gambar: 5.jpg]', $turns[4]['content']);
        $this->assertIsArray($turns[5]['content']);
    }

    #[Test]
    public function a_document_stays_when_the_talk_around_it_is_dropped(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Buku']);
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'ringkas',
            'attachments' => [['path' => 'x', 'name' => 'buku.pdf', 'mime' => 'application/pdf', 'text' => 'ISI-BUKU '.str_repeat('a', 150000)]],
        ]);

        foreach (range(1, 6) as $i) {
            $conversation->messages()->create(['role' => 'assistant', 'content' => str_repeat('b', 45000)]);
            $conversation->messages()->create(['role' => 'user', 'content' => str_repeat('c', 5000)]);
        }

        $this->fakeChat();
        $this->chatPage($conversation->id)->set('prompt', 'bab 2 tentang apa?')->call('send');

        $sent = $this->chatBodies()[0]['messages'];
        $turns = $this->turns($sent);

        $this->assertSame('user', $turns[0]['role']);
        $this->assertStringNotContainsString('ringkas', $turns[0]['content']);
        $this->assertStringContainsString('ISI-BUKU', $turns[0]['content']);
        $this->assertSame(1, substr_count(json_encode($sent), 'ISI-BUKU'));
        $this->assertStringContainsString('pesan paling awal tidak disertakan', $sent[0]['content']);
    }

    #[Test]
    public function several_long_documents_share_the_room_and_say_they_were_cut(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Tiga buku']);
        $file = fn (string $name, int $length): array => ['path' => 'x', 'name' => $name, 'mime' => 'application/pdf', 'text' => "ISI-{$name} ".str_repeat('a', $length)];
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'bandingkan',
            'attachments' => [$file('pendek.pdf', 1000), $file('satu.pdf', 190000), $file('dua.pdf', 190000)],
        ]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'oke']);

        $this->fakeChat();
        $this->chatPage($conversation->id)->set('prompt', 'mana yang lebih baik?')->call('send');

        $first = $this->turns($this->chatBodies()[0]['messages'])[0]['content'];

        foreach (['pendek.pdf', 'satu.pdf', 'dua.pdf'] as $name) {
            $this->assertStringContainsString("ISI-{$name}", $first);
        }

        $this->assertSame(2, substr_count($first, '% bagian awal dokumen ini yang disertakan'));
        $this->assertLessThan(301000, strlen($first));
    }

    #[Test]
    public function the_model_is_told_the_local_date_and_what_it_cannot_do(): void
    {
        // Already Friday in Jakarta while UTC is still on Thursday.
        $this->travelTo('2026-12-31 18:30:00');
        $this->fakeChat();

        $this->chatPage()->set('prompt', 'Hari apa ini?')->call('send');

        $system = $this->chatBodies()[0]['messages'][0]['content'];

        $this->assertStringContainsString('Hari ini Jumat, 1 Januari 2027.', $system);
        $this->assertStringContainsString('Kamu tidak bisa mencari di internet, tapi bisa membuka tautan', $system);
    }

    #[Test]
    public function a_model_without_tools_is_told_it_has_none(): void
    {
        AiModel::where('model_id', 'chat-basic')->update(['supports_tools' => false]);
        $this->fakeChat();

        $this->chatPage()->set('prompt', 'Halo')->call('send');

        $body = $this->chatBodies()[0];

        $this->assertArrayNotHasKey('tools', $body);
        $this->assertStringContainsString('tidak bisa membuka internet', $body['messages'][0]['content']);
    }

    // ── Scanned PDFs ────────────────────────────────────────────────────────

    /** A one-page PDF with this text on it; none makes it look like a scan. */
    private function pdf(string $name, string $text = ''): UploadedFile
    {
        $stream = $text === '' ? '' : "BT /F1 12 Tf 10 90 Td ({$text}) Tj ET";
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

        return UploadedFile::fake()->createWithContent($name, $out.$xref."trailer\n<</Size 6/Root 1 0 R>>\nstartxref\n".strlen($out)."\n%%EOF");
    }

    /** Uploads a scan, then its pages under the names chat.js gives them. */
    private function pageWithScan(int $pages, int $total): Testable
    {
        $page = $this->chatPage()->set('uploads', [$this->pdf('scan.pdf')]);
        $key = substr($page->get('uploads')[0]->getFilename(), 0, 30);

        // Out of order: page 10 must not end up before page 2.
        return $page->set('pages', collect(range(1, $pages))->reverse()
            ->map(fn (int $n) => UploadedFile::fake()->image("{$key}-{$n}-of-{$total}.jpg", 10 + $n, 10))
            ->values()->all());
    }

    #[Test]
    public function only_a_pdf_without_text_needs_its_pages_drawn(): void
    {
        $page = $this->chatPage()->set('uploads', [
            $this->pdf('scan.pdf'),
            $this->pdf('teks.pdf', str_repeat('Kalimat biasa. ', 10)),
        ]);
        [$scan, $text] = $page->get('uploads');

        $page->call('needsPages', $scan->getFilename())->assertReturned(true);
        $this->assertStringContainsString('Kalimat biasa.', (string) AttachmentExtractor::extract($text->getRealPath(), 'application/pdf'));
        $page->call('needsPages', $text->getFilename())->assertReturned(false);
        $page->call('needsPages', '../../.env')->assertReturned(false);
    }

    #[Test]
    public function pages_of_a_scan_reach_the_model_as_pictures_in_order(): void
    {
        $this->fakeChat();

        $this->pageWithScan(12, 35)
            ->assertSee('12 hal. bergambar')
            ->set('prompt', 'Ringkas')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('pages', [])
            ->assertSee('12 dari 35 halaman dibaca');

        $content = $this->turns($this->chatBodies()[0]['messages'])[0]['content'];
        $this->assertStringContainsString('Halaman 1 sampai 12 dari 35 dilampirkan sebagai gambar', $content[0]['text']);

        $widths = array_map(
            fn (array $part): int => getimagesizefromstring(base64_decode(explode(',', $part['image_url']['url'])[1]))[0],
            array_values(array_filter($content, fn (array $part): bool => $part['type'] === 'image_url')),
        );
        $this->assertSame('[scan.pdf, halaman 2]', $content[3]['text']);
        $this->assertSame(range(11, 22), $widths);
    }

    #[Test]
    public function a_scan_is_refused_in_words_by_a_model_that_cannot_see(): void
    {
        $this->pageWithScan(1, 1)
            ->set('modelId', 'chat-effort')
            ->set('prompt', 'Ringkas')
            ->call('send')
            ->assertHasErrors('uploads')
            ->assertSee('scan.pdf adalah hasil scan')
            ->assertCount('uploads', 1);

        $this->assertSame(0, ChatMessage::count());
    }

    #[Test]
    public function removing_a_scan_or_its_conversation_takes_the_pages_along(): void
    {
        $this->pageWithScan(3, 3)->call('dropUpload', 0)->assertSet('uploads', [])->assertSet('pages', []);

        $this->fakeChat();
        $this->pageWithScan(3, 3)->set('prompt', 'Ringkas')->call('send');
        $this->assertCount(4, Storage::disk('local')->allFiles('chat'));

        $id = ChatConversation::first()->getKey();
        $this->chatPage($id)->call('deleteConversation', $id);
        $this->assertSame([], Storage::disk('local')->allFiles('chat'));
    }

    #[Test]
    public function pages_that_arrive_after_their_pdf_was_removed_are_forgotten(): void
    {
        $this->fakeChat();

        $this->pageWithScan(2, 2)
            ->set('uploads', [])
            ->set('prompt', 'Halo')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('pages', []);

        $this->assertSame([], Storage::disk('local')->allFiles('chat'));
        $this->assertSame('Halo', $this->turns($this->chatBodies()[0]['messages'])[0]['content']);
    }

    // ── Editing and answering again ─────────────────────────────────────────

    /** @return array{ChatConversation, list<ChatMessage>} two questions with their answers */
    private function twoRounds(): array
    {
        $conversation = $this->user->conversations()->create(['title' => 'Ibu kota Austria?']);

        return [$conversation, array_map(
            fn (array $m) => $conversation->messages()->create(['role' => $m[0], 'content' => $m[1]]),
            [['user', 'Ibu kota Austria?'], ['assistant', 'Wina.'], ['user', 'Penduduknya?'], ['assistant', 'Dua juta.']],
        )];
    }

    #[Test]
    public function editing_a_message_drops_what_followed_and_answers_the_new_words(): void
    {
        [$conversation, $m] = $this->twoRounds();
        $memory = $this->user->memories()->create(['content' => 'Suka Wina', 'chat_message_id' => $m[1]->id]);
        $later = $this->user->memories()->create(['content' => 'Fakta lain', 'chat_message_id' => $m[3]->id]);
        $this->fakeChat('Canberra.');

        $this->chatPage($conversation->id)
            ->call('editMessage', $m[0]->id, '  Ibu kota Australia? ')
            ->assertHasNoErrors()
            ->assertSee('Canberra.')
            ->assertDontSee('Penduduknya?');

        $this->assertSame(['Ibu kota Australia?', 'Canberra.'], $conversation->messages()->pluck('content')->all());
        $this->assertSame('Ibu kota Australia?', $conversation->fresh()->title);
        $this->assertCount(1, $this->turns($this->chatBodies()[0]['messages']));
        $this->assertModelMissing($memory);
        $this->assertModelExists($later);
    }

    #[Test]
    public function a_message_cannot_be_edited_into_nothing_or_by_someone_else(): void
    {
        [$conversation, $m] = $this->twoRounds();

        $this->chatPage($conversation->id)->call('editMessage', $m[2]->id, '  ')->assertHasErrors('prompt');
        $this->chatPage($conversation->id)->call('editMessage', $m[2]->id, str_repeat('a', 20001))->assertHasErrors('prompt');
        $this->chatPage($conversation->id)->call('editMessage', $m[3]->id, 'Ganti jawaban')->assertNotFound();

        $this->user = ChatUser::create(['name' => 'Rina', 'pin' => Hash::make('654321')]);
        $this->chatPage()->call('editMessage', $m[0]->id, 'Bajak')->assertNotFound();

        $this->assertSame(4, $conversation->messages()->count());
    }

    #[Test]
    public function a_new_answer_replaces_the_old_one_without_having_seen_it(): void
    {
        [$conversation, $m] = $this->twoRounds();
        $memory = $this->user->memories()->create(['content' => 'Fakta', 'chat_message_id' => $m[3]->id]);
        $this->fakeChat('Sekitar 2 juta jiwa.');

        $this->chatPage($conversation->id)
            ->assertSee('Ulangi jawaban')
            ->call('regenerate', $m[3]->id)
            ->assertHasNoErrors()
            ->assertDontSee('Dua juta.');

        $this->assertCount(3, $this->turns($this->chatBodies()[0]['messages']));
        $this->assertStringNotContainsString('Dua juta', json_encode($this->chatBodies()[0]));

        $answers = $conversation->messages()->where('role', 'assistant')->get();
        $this->assertSame(['Wina.', 'Sekitar 2 juta jiwa.'], $answers->pluck('content')->all());
        $this->assertSame($answers->last()->id, $memory->fresh()->chat_message_id);
    }

    #[Test]
    public function the_old_answer_stays_when_a_new_one_fails(): void
    {
        [$conversation, $m] = $this->twoRounds();
        Http::fake(['*' => Http::response(['error' => ['message' => 'kuota habis']], 429)]);

        $this->chatPage($conversation->id)
            ->call('regenerate', $m[3]->id)
            ->assertHasErrors('prompt')
            ->assertSee('jawaban lama tetap dipakai')
            ->assertSee('Dua juta.');

        $this->assertSame(4, $conversation->messages()->count());
    }

    #[Test]
    public function the_old_answer_stays_when_the_new_one_is_cut_off(): void
    {
        [$conversation, $m] = $this->twoRounds();
        Http::fake(['*' => function () {
            Cache::put($this->user->stopCacheKey(), true, 60);

            return Http::response('data: '.json_encode(['choices' => [['delta' => ['content' => 'Dua ju']]]])."\n\n"
                .'data: '.json_encode(['choices' => [['delta' => ['content' => 'ta']]]])."\n\n");
        }]);

        $this->chatPage($conversation->id)
            ->call('regenerate', $m[3]->id)
            ->assertSee('Jawaban baru tidak selesai')
            ->assertSee('Dua juta.');

        $this->assertSame(4, $conversation->messages()->count());
    }

    #[Test]
    public function only_the_last_answer_can_be_written_again(): void
    {
        [$conversation, $m] = $this->twoRounds();
        Http::fake();

        $this->chatPage($conversation->id)->call('regenerate', $m[1]->id);

        Http::assertNothingSent();
        $this->assertSame(4, $conversation->messages()->count());
    }

    #[Test]
    public function a_page_that_lost_a_new_answer_waits_for_it(): void
    {
        [$conversation, $m] = $this->twoRounds();
        Cache::put('chat-busy:'.$conversation->id, $m[3]->id, 60);

        $this->chatPage($conversation->id)->assertSee('Jawaban masih disiapkan');

        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Baru.']);
        $this->chatPage($conversation->id)->assertDontSee('Jawaban masih disiapkan');
    }

    #[Test]
    public function image_mode_exposes_explicit_size_choices(): void
    {
        $this->chatPage()
            ->call('setMode', 'image')
            ->assertSet('imageMode', true)
            ->assertSet('imageSize', 'auto')
            ->assertSee('Ukuran kanvas')
            ->assertSee('Persegi')
            ->assertSee('Potret')
            ->assertSee('Lanskap')
            ->assertSee('Story')
            ->call('setImageSize', '4:5')
            ->assertSet('imageSize', '4:5')
            ->call('setMode', 'image')
            ->assertSet('imageSize', '4:5')
            ->call('setImageSize', 'garbage')
            ->assertSet('imageSize', '4:5');
    }

    #[Test]
    public function starter_prompt_switches_mode_and_fills_composer(): void
    {
        $this->chatPage()
            ->call('useStarter', 'Buat flyer PPDB', 'image')
            ->assertSet('imageMode', true)
            ->assertSet('prompt', 'Buat flyer PPDB')
            ->assertDispatched('chat-focus-composer');
    }

    #[Test]
    public function image_mode_saves_generated_file(): void
    {
        Http::fake([
            'ai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Kucing biru lucu, latar polos, 1:1']]],
            ]),
            'ai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode('GENERATED-IMAGE')]],
            ]),
        ]);

        $this->chatPage()
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('prompt', 'kucing biru')
            ->call('send')
            ->assertHasNoErrors();

        $message = ChatMessage::where('role', 'assistant')->first();

        $this->assertNotNull($message);
        $this->assertNotNull($message->image_path);
        Storage::disk('local')->assertExists($message->image_path);
        $this->assertSame('GENERATED-IMAGE', Storage::disk('local')->get($message->image_path));
    }

    #[Test]
    public function image_mode_plans_the_prompt_and_forwards_the_ratio(): void
    {
        // Handing "buatkan flyer ppdb 16:9" straight to the image model made it
        // return a kitten, so a chat model rewrites it first and the ratio is
        // passed through as aspect_ratio instead of a fixed size.
        $planned = 'Flyer PPDB sekolah, judul besar "PPDB 2027", hijau dan emas, 16:9';

        Http::fake([
            'ai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => $planned]]],
            ]),
            'ai.test/v1/images/generations' => Http::response([
                'data' => [['b64_json' => base64_encode('GENERATED-IMAGE')]],
            ]),
        ]);

        $this->chatPage()
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('imageSize', '16:9')
            ->set('prompt', 'buatkan flyer ppdb')
            ->call('send')
            ->assertHasNoErrors();

        $message = ChatMessage::where('role', 'assistant')->first();

        $this->assertSame($planned, $message->content);
        $this->assertSame('16:9', $message->image_requested_ratio);
        $this->assertSame('16:9', $message->image_used_ratio);
        $this->assertFalse($message->image_fell_back);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/generations')
            && $request['prompt'] === $planned
            && $request['aspect_ratio'] === '16:9'
            && ! isset($request['size']));
    }

    #[Test]
    public function image_mode_falls_back_when_the_provider_rejects_the_ratio(): void
    {
        Http::fake([
            'ai.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Poster PPDB hijau emas']]],
            ]),
            'ai.test/v1/images/generations' => Http::sequence()
                ->push(['error' => ['code' => 'unsupported_image_controls', 'message' => 'unsupported_image_controls']], 400)
                ->push(['data' => [['b64_json' => base64_encode('SQUARE-IMAGE')]]]),
        ]);

        $this->chatPage()
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('imageSize', '16:9')
            ->set('prompt', 'poster ppdb')
            ->call('send')
            ->assertHasNoErrors();

        $message = ChatMessage::where('role', 'assistant')->first();

        $this->assertSame('SQUARE-IMAGE', Storage::disk('local')->get($message->image_path));
        $this->assertSame('16:9', $message->image_requested_ratio);
        $this->assertNull($message->image_used_ratio);
        $this->assertTrue($message->image_fell_back);
        Http::assertSentCount(3); // planner, rejected 16:9 attempt, provider-default retry
    }

    #[Test]
    public function conversation_deleted_while_generating_does_not_crash(): void
    {
        // A generation can take a minute; if the conversation is deleted in the
        // meantime the insert used to break the foreign key and return a 500.
        Http::fake([
            'ai.test/v1/chat/completions' => fn () => Http::response([
                'choices' => [['message' => ['content' => 'Poster PPDB hijau']]],
            ]),
            'ai.test/v1/images/generations' => function () {
                ChatConversation::query()->delete();

                return Http::response(['data' => [['b64_json' => base64_encode('IMG')]]]);
            },
        ]);

        $this->chatPage()
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('prompt', 'poster ppdb')
            ->call('send')
            ->assertHasNoErrors();

        $this->assertSame(0, ChatMessage::where('role', 'assistant')->count());
    }

    #[Test]
    public function provider_error_saved_as_error_message(): void
    {
        Http::fake(['ai.test/v1/chat/completions' => Http::response('<html>boom</html>', 500)]);

        $this->chatPage()
            ->set('prompt', 'Halo')
            ->call('send');

        $error = ChatMessage::where('is_error', true)->first();

        $this->assertNotNull($error);
        $this->assertStringContainsString('500', $error->content);
        $this->assertStringNotContainsString('sk-TEST', $error->content);
    }

    #[Test]
    public function empty_answer_shows_placeholder(): void
    {
        Http::fake(['ai.test/v1/chat/completions' => Http::response("data: [DONE]\n\n")]);

        $this->chatPage()
            ->set('prompt', 'Halo')
            ->call('send');

        $assistant = ChatMessage::where('role', 'assistant')->first();

        $this->assertSame('(Tidak ada jawaban)', $assistant->content);
    }

    #[Test]
    public function retry_replaces_error_message(): void
    {
        Http::fakeSequence('ai.test/v1/chat/completions')
            ->push('<html>boom</html>', 500)
            ->push($this->sse('Pulih'), 200);

        $this->chatPage()->set('prompt', 'Halo')->call('send');

        $error = ChatMessage::where('is_error', true)->firstOrFail();

        $this->chatPage()->call('retry', $error->id);

        $this->assertSame(0, ChatMessage::where('is_error', true)->count());
        $this->assertSame('Pulih', ChatMessage::where('role', 'assistant')->first()->content);
    }

    #[Test]
    public function delete_conversation_removes_files(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Hapus']);
        Storage::disk('local')->put('chat/'.$this->user->id.'/x.png', 'X');

        $message = $conversation->messages()->create([
            'role' => 'user',
            'content' => 'Hapus aku',
            'attachments' => [[
                'path' => 'chat/'.$this->user->id.'/x.png',
                'name' => 'x.png',
                'mime' => 'image/png',
                'text' => null,
            ]],
        ]);

        $this->chatPage()->call('deleteConversation', $conversation->id);

        $this->assertSame(0, ChatConversation::count());
        $this->assertSame(0, ChatMessage::count());
        Storage::disk('local')->assertMissing('chat/'.$this->user->id.'/x.png');
        $this->assertNotNull($message->id);
    }

    #[Test]
    public function user_cannot_open_other_users_conversation(): void
    {
        $other = ChatUser::create(['name' => 'Budi', 'pin' => Hash::make('654321')]);
        $conversation = $other->conversations()->create(['title' => 'Rahasia']);

        $this->loggedInGet('/chat/'.$conversation->id)->assertNotFound();
    }

    #[Test]
    public function user_cannot_download_other_users_file(): void
    {
        $other = ChatUser::create(['name' => 'Budi', 'pin' => Hash::make('654321')]);
        $conversation = $other->conversations()->create(['title' => 'Rahasia']);
        Storage::disk('local')->put('chat/'.$other->id.'/rahasia.png', 'X');

        $message = $conversation->messages()->create([
            'role' => 'user',
            'content' => 'Rahasia',
            'attachments' => [[
                'path' => 'chat/'.$other->id.'/rahasia.png',
                'name' => 'rahasia.png',
                'mime' => 'image/png',
                'text' => null,
            ]],
        ]);

        $this->loggedInGet('/chat/file/'.$message->id.'/0')->assertNotFound();
    }

    #[Test]
    public function own_file_is_served(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Punya sendiri']);
        Storage::disk('local')->put('chat/'.$this->user->id.'/milik.png', 'PNGDATA');

        $message = $conversation->messages()->create([
            'role' => 'user',
            'content' => 'Lihat',
            'attachments' => [[
                'path' => 'chat/'.$this->user->id.'/milik.png',
                'name' => 'milik.png',
                'mime' => 'image/png',
                'text' => null,
            ]],
        ]);

        $response = $this->loggedInGet('/chat/file/'.$message->id.'/0');

        $response->assertOk();
        $this->assertSame('PNGDATA', $response->streamedContent());
    }

    /** The conversation turns of one request, without the system message in front of them. */
    private function turns(array $messages): array
    {
        return array_values(array_filter($messages, fn (array $message): bool => $message['role'] !== 'system'));
    }

    /** All JSON bodies the fake provider received at /chat/completions. */
    private function chatBodies(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/chat/completions'))
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    #[Test]
    public function image_mode_uses_the_newest_request_not_the_first(): void
    {
        Http::fake([
            'ai.test/v1/chat/completions' => function (Request $request) {
                return ($request->data()['stream'] ?? false)
                    ? Http::response($this->sse('Halo'))
                    : Http::response(['choices' => [['message' => ['content' => 'prompt terencana']]]]);
            },
            'ai.test/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode('PNG')]]]),
        ]);

        $this->chatPage()
            ->set('prompt', 'hello bisa bantu saya')
            ->call('send')
            ->call('setMode', 'image')
            ->set('prompt', 'gambar kucing oranye')
            ->call('send');

        $bodies = $this->chatBodies();
        $planner = end($bodies);

        $this->assertSame('gambar kucing oranye', $planner['messages'][1]['content']);
    }

    #[Test]
    public function streamed_chunks_are_escaped_before_reaching_the_browser(): void
    {
        SiteSetting::set('ai_streaming', '1', 'text', 'ai');
        $this->fakeChat('Awal <img src=x onerror=alert(1)> a<b');

        $streamed = '';
        ob_start(function (string $buffer) use (&$streamed): string {
            $streamed .= $buffer;

            return '';
        });

        try {
            $this->chatPage()->set('prompt', 'Halo')->call('send');
        } finally {
            ob_end_clean();
        }

        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; a&lt;b', $streamed);
        $this->assertStringNotContainsString('<img src=x', $streamed);
    }

    #[Test]
    public function image_mode_connection_failure_becomes_an_error_message(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $this->chatPage()
            ->call('setMode', 'image')
            ->set('prompt', 'gambar kucing')
            ->call('send');

        $error = ChatMessage::where('is_error', true)->first();

        $this->assertNotNull($error);
        $this->assertStringContainsString('Tidak bisa menghubungi', $error->content);
    }

    #[Test]
    public function planner_connection_failure_falls_back_to_the_users_words(): void
    {
        Http::fake([
            'ai.test/v1/chat/completions' => fn () => throw new ConnectionException('timed out'),
            'ai.test/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode('PNG')]]]),
        ]);

        $this->chatPage()
            ->call('setMode', 'image')
            ->set('prompt', 'gambar kucing')
            ->call('send');

        $generated = ChatMessage::whereNotNull('image_path')->first();

        $this->assertNotNull($generated);
        $this->assertSame('gambar kucing', $generated->content);
    }

    #[Test]
    public function documents_can_be_attached_on_a_model_without_vision(): void
    {
        $html = $this->chatPage()->set('modelId', 'chat-effort')->html();

        preg_match('/<input[^>]*type="file"[^>]*>/s', $html, $input);

        $this->assertNotEmpty($input);
        $this->assertStringNotContainsString('disabled', $input[0]);
        $this->assertStringContainsString('accept=".pdf,.docx,.xlsx,.csv,.txt"', $input[0]);
    }

    #[Test]
    public function vision_models_also_accept_images(): void
    {
        $html = $this->chatPage()->set('modelId', 'chat-basic')->html();

        preg_match('/<input[^>]*type="file"[^>]*>/s', $html, $input);

        $this->assertStringContainsString('accept=".jpg,.jpeg,.png,.webp,.pdf,.docx,.xlsx,.csv,.txt"', $input[0]);
    }

    #[Test]
    public function a_large_photo_does_not_push_earlier_turns_out_of_the_prompt(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Foto']);
        Storage::disk('local')->put('chat/foto.jpg', str_repeat('x', 200 * 1024));

        $conversation->messages()->create(['role' => 'user', 'content' => 'nama saya Budi']);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'halo Budi']);
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'lihat foto ini',
            'attachments' => [['path' => 'chat/foto.jpg', 'name' => 'foto.jpg', 'mime' => 'image/jpeg', 'text' => null]],
        ]);
        $error = $conversation->messages()->create(['role' => 'assistant', 'content' => 'gagal', 'is_error' => true]);

        $this->fakeChat();

        $this->chatPage()->set('conversationId', $conversation->id)->call('retry', $error->id);

        $this->assertCount(3, $this->turns($this->chatBodies()[0]['messages']));
    }

    #[Test]
    public function a_long_document_survives_a_follow_up_question(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Buku']);
        $conversation->messages()->create([
            'role' => 'user',
            'content' => 'ringkas',
            'attachments' => [['path' => 'x', 'name' => 'buku.pdf', 'mime' => 'application/pdf', 'text' => str_repeat('a', 120000)]],
        ]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'ringkasan']);

        $this->fakeChat();

        $this->chatPage()
            ->set('conversationId', $conversation->id)
            ->set('prompt', 'bab 2 tentang apa?')
            ->call('send');

        $messages = $this->turns($this->chatBodies()[0]['messages']);

        $this->assertCount(3, $messages);
        $this->assertStringContainsString('buku.pdf', $messages[0]['content']);
    }

    #[Test]
    public function trimmed_history_never_opens_with_an_assistant_turn(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Panjang']);
        $conversation->messages()->create(['role' => 'user', 'content' => str_repeat('a', 500000)]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'oke']);

        $this->fakeChat();

        $this->chatPage()
            ->set('conversationId', $conversation->id)
            ->set('prompt', 'lanjut')
            ->call('send');

        $messages = $this->turns($this->chatBodies()[0]['messages']);

        $this->assertCount(1, $messages);
        $this->assertSame('lanjut', $messages[0]['content']);
    }

    #[Test]
    public function stop_route_requires_the_pin(): void
    {
        $this->post('/chat/stop')->assertRedirect(route('chat.pin'));
    }

    #[Test]
    public function stop_route_flags_the_signed_in_user(): void
    {
        $login = $this->post('/chat/pin', ['pin' => '123456']);

        $this->withUnencryptedCookie('chat_session', $login->getCookie('chat_session', false)->getValue())
            ->post('/chat/stop')
            ->assertNoContent();

        $this->assertTrue(Cache::has($this->user->stopCacheKey()));
    }

    #[Test]
    public function stop_keeps_the_partial_answer_in_the_same_conversation(): void
    {
        $key = $this->user->stopCacheKey();

        Http::fake([
            'ai.test/v1/chat/completions' => function () use ($key) {
                Cache::put($key, true, 60);

                return Http::response(
                    'data: '.json_encode(['choices' => [['delta' => ['content' => 'Sebagian']]]])."\n\n"
                    .'data: '.json_encode(['choices' => [['delta' => ['content' => ' lagi']]]])."\n\n"
                );
            },
        ]);

        $page = $this->chatPage()->set('prompt', 'Halo')->call('send');

        $answer = ChatMessage::where('role', 'assistant')->firstOrFail();

        $this->assertSame('Sebagian', $answer->content);
        $this->assertTrue($answer->is_truncated);
        $page->assertSet('conversationId', $answer->chat_conversation_id);
        $this->assertFalse(Cache::has($key));
    }

    #[Test]
    public function a_leftover_stop_flag_does_not_cut_the_next_answer(): void
    {
        Cache::put($this->user->stopCacheKey(), true, 60);
        $this->fakeChat('Utuh');

        $this->chatPage()->set('prompt', 'Halo')->call('send');

        $answer = ChatMessage::where('role', 'assistant')->firstOrFail();

        $this->assertSame('Utuh', $answer->content);
        $this->assertFalse($answer->is_truncated);
    }

    #[Test]
    public function image_mode_has_no_stop_button_because_it_cannot_be_interrupted(): void
    {
        $this->assertStringContainsString('data-chat-stop', $this->chatPage()->html());
        $this->assertStringNotContainsString('data-chat-stop', $this->chatPage()->call('setMode', 'image')->html());
    }

    #[Test]
    public function attachment_type_is_read_from_the_stored_file(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        $this->fakeChat();

        // Named .jpg but holding PNG bytes: only reading the stored file can say image/png.
        $this->chatPage()
            ->set('prompt', 'Ini apa?')
            ->set('uploads', [UploadedFile::fake()->createWithContent('foto.jpg', $png)])
            ->call('send')
            ->assertHasNoErrors();

        $message = ChatMessage::where('role', 'user')->firstOrFail();

        $this->assertSame('image/png', $message->attachments[0]['mime']);
    }

    #[Test]
    public function thinking_indicator_keeps_its_flex_layout_while_loading(): void
    {
        $html = $this->chatPage()->html();

        // Without .flex, Livewire forces display:inline-block and the indicator
        // falls out of the centred message column.
        $this->assertStringContainsString('wire:loading.flex.delay.short', $html);
        $this->assertStringContainsString('Sedang berpikir…', $html);
    }

    #[Test]
    public function image_mode_says_it_is_making_an_image(): void
    {
        $html = $this->chatPage()->call('setMode', 'image')->html();

        $this->assertStringContainsString('Sedang membuat gambar…', $html);
        $this->assertStringNotContainsString('Sedang berpikir…', $html);
    }

    #[Test]
    public function sidebar_can_be_collapsed_and_reopened(): void
    {
        $html = $this->chatPage()->html();

        $this->assertStringContainsString('aria-label="Sembunyikan sidebar"', $html);
        $this->assertStringContainsString('aria-label="Tampilkan sidebar"', $html);
    }

    #[Test]
    public function html_classes_are_restored_when_livewire_swaps_the_page(): void
    {
        // wire:navigate resets the classes on <html>, dark mode included.
        $this->loggedInGet('/chat')
            ->assertOk()
            ->assertSee("addEventListener('livewire:navigating'", false)
            ->assertSee('onSwap', false);
    }

    /** Answers the planner per system prompt, and the first generation with FIRST-IMAGE. */
    private function fakeImageEditing(string $plan, array $edits = []): void
    {
        Http::fake([
            'ai.test/v1/chat/completions' => function (Request $request) use ($plan) {
                $isEdit = str_contains((string) ($request->data()['messages'][0]['content'] ?? ''), 'previous image');

                return Http::response(['choices' => [['message' => ['content' => $isEdit ? $plan : 'Flyer PPDB hijau, judul "PPDB 2027"']]]]);
            },
            'ai.test/v1/images/generations' => Http::sequence()
                ->push(['data' => [['b64_json' => base64_encode('FIRST-IMAGE')]]])
                ->push(['data' => [['b64_json' => base64_encode('REDRAWN-IMAGE')]]]),
            'ai.test/v1/images/edits' => $edits === []
                ? Http::response(['data' => [['b64_json' => base64_encode('EDITED-IMAGE')]]])
                : Http::sequence($edits),
        ]);
    }

    private function generateThenAsk(string $change, string $size = 'auto'): void
    {
        $this->chatPage()
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('imageSize', '4:5')
            ->set('prompt', 'buatkan flyer ppdb')
            ->call('send')
            ->set('imageSize', $size)
            ->set('prompt', $change)
            ->call('send')
            ->assertHasNoErrors();
    }

    private function lastImageMessage(): ChatMessage
    {
        return ChatMessage::where('role', 'assistant')->whereNotNull('image_path')->reorder('id', 'desc')->firstOrFail();
    }

    #[Test]
    public function asking_for_a_change_sends_the_previous_image_to_the_provider(): void
    {
        // Each request used to be a new picture: "jadikan biru" reached the
        // generator with no image and no context, so it came back unrelated.
        $plan = json_encode(['action' => 'edit', 'prompt' => 'Ganti latar menjadi biru, sisanya tetap sama.']);
        $this->fakeImageEditing($plan);

        $this->generateThenAsk('jadikan latarnya biru');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/edits')
            && $request->isMultipart()
            && $request->hasFile('image', 'FIRST-IMAGE')
            && collect($request->data())->firstWhere('name', 'prompt')['contents'] === 'Ganti latar menjadi biru, sisanya tetap sama.');

        $message = $this->lastImageMessage();

        $this->assertSame('edited', $message->image_edit);
        $this->assertSame('EDITED-IMAGE', Storage::disk('local')->get($message->image_path));
    }

    #[Test]
    public function the_planner_is_told_what_the_previous_image_shows(): void
    {
        $this->fakeImageEditing(json_encode(['action' => 'edit', 'prompt' => 'Ubah.']));

        $this->generateThenAsk('jadikan latarnya biru');

        $bodies = $this->chatBodies();
        $planner = end($bodies);

        $this->assertStringContainsString('Flyer PPDB hijau, judul "PPDB 2027"', $planner['messages'][1]['content']);
        $this->assertStringContainsString('jadikan latarnya biru', $planner['messages'][1]['content']);
    }

    #[Test]
    public function an_edit_keeps_the_canvas_unless_another_size_is_chosen(): void
    {
        $this->fakeImageEditing(json_encode(['action' => 'edit', 'prompt' => 'Ubah.']));

        $this->generateThenAsk('jadikan latarnya biru');

        $this->assertSame('4:5', $this->lastImageMessage()->image_requested_ratio);

        $this->chatPage(ChatMessage::where('role', 'user')->value('chat_conversation_id'))
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('imageSize', '16:9')
            ->set('prompt', 'ubah lagi')
            ->call('send');

        $this->assertSame('16:9', $this->lastImageMessage()->image_requested_ratio);
    }

    #[Test]
    public function a_different_subject_in_the_same_chat_is_a_new_image(): void
    {
        $this->fakeImageEditing(json_encode(['action' => 'new', 'prompt' => 'Poster lomba sains']));

        $this->generateThenAsk('sekarang buat poster lomba sains');

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/edits'));

        $message = $this->lastImageMessage();

        $this->assertNull($message->image_edit);
        $this->assertSame('Poster lomba sains', $message->content);
    }

    #[Test]
    public function a_provider_without_an_edit_endpoint_redraws_and_says_so(): void
    {
        $this->fakeImageEditing(
            json_encode(['action' => 'edit', 'prompt' => 'Flyer PPDB, latar biru']),
            [Http::response(['error' => ['message' => 'not found']], 404)],
        );

        $this->generateThenAsk('jadikan latarnya biru');

        $message = $this->lastImageMessage();

        $this->assertSame('redrawn', $message->image_edit);
        $this->assertSame('REDRAWN-IMAGE', Storage::disk('local')->get($message->image_path));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/generations')
            && $request['prompt'] === 'Flyer PPDB, latar biru');

        $this->chatPage($message->chat_conversation_id)->assertSee('bisa berbeda');
    }

    #[Test]
    public function a_provider_wanting_json_edits_gets_the_image_as_a_data_url(): void
    {
        $this->fakeImageEditing(json_encode(['action' => 'edit', 'prompt' => 'Ubah.']), [
            Http::response(['error' => ['message' => 'expected json']], 415),
            Http::response(['data' => [['b64_json' => base64_encode('EDITED-IMAGE')]]]),
        ]);

        $this->generateThenAsk('jadikan latarnya biru');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/edits')
            && ! $request->isMultipart()
            && $request['image']['url'] === 'data:image/png;base64,'.base64_encode('FIRST-IMAGE'));

        $this->assertSame('edited', $this->lastImageMessage()->image_edit);
    }

    #[Test]
    public function a_wrong_api_key_is_reported_instead_of_silently_redrawing(): void
    {
        $this->fakeImageEditing(json_encode(['action' => 'edit', 'prompt' => 'Ubah.']), [Http::response(['error' => ['message' => 'bad key']], 401)]);

        $this->generateThenAsk('jadikan latarnya biru');

        Http::assertSentCount(4);
        $this->assertTrue(ChatMessage::where('role', 'assistant')->reorder('id', 'desc')->first()->is_error);
    }

    #[Test]
    public function an_unreadable_plan_still_edits_with_the_users_own_words(): void
    {
        $this->fakeImageEditing('Maaf, ini bukan JSON.');

        $this->generateThenAsk('jadikan latarnya biru');

        $message = $this->lastImageMessage();

        $this->assertSame('edited', $message->image_edit);
        $this->assertStringContainsString('Flyer PPDB hijau', $message->content);
        $this->assertStringContainsString('jadikan latarnya biru', $message->content);
    }

    #[Test]
    public function a_previous_image_missing_from_disk_means_a_fresh_image(): void
    {
        $this->fakeImageEditing(json_encode(['action' => 'edit', 'prompt' => 'Ubah.']));

        $page = $this->chatPage()
            ->set('imageMode', true)
            ->set('modelId', 'img-model')
            ->set('prompt', 'buatkan flyer ppdb')
            ->call('send');

        Storage::disk('local')->delete($this->lastImageMessage()->image_path);

        $page->set('prompt', 'jadikan latarnya biru')->call('send')->assertHasNoErrors();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/images/edits'));
        $this->assertNull($this->lastImageMessage()->image_edit);
    }

    #[Test]
    public function chat_image_mode_sends_the_previous_image_as_a_message_part(): void
    {
        SiteSetting::set('ai_image_mode', 'chat', 'text', 'ai');

        $image = ['choices' => [['message' => ['content' => '', 'images' => [['image_url' => ['url' => 'data:image/png;base64,'.base64_encode('PICTURE')]]]]]]];

        Http::fake(['ai.test/v1/chat/completions' => function (Request $request) use ($image) {
            $first = json_encode($request->data()['messages'][0]['content'] ?? '');

            return match (true) {
                isset($request->data()['modalities']) => Http::response($image),
                str_contains($first, 'previous image') => Http::response(['choices' => [['message' => ['content' => json_encode(['action' => 'edit', 'prompt' => 'Ubah.'])]]]]),
                default => Http::response(['choices' => [['message' => ['content' => 'Flyer']]]]),
            };
        }]);

        $this->generateThenAsk('jadikan latarnya biru');

        $bodies = array_values(array_filter($this->chatBodies(), fn (array $body): bool => isset($body['modalities'])));
        $parts = end($bodies)['messages'][0]['content'];

        $this->assertSame('Ubah.', $parts[0]['text']);
        $this->assertStringStartsWith('data:image/', $parts[1]['image_url']['url']);
        $this->assertSame('edited', $this->lastImageMessage()->image_edit);
    }

    #[Test]
    public function an_attachment_whose_temporary_file_is_gone_is_an_error_not_a_crash(): void
    {
        // What a page is left with after a send whose response never arrived:
        // the server stored the file, the page still lists it.
        $page = $this->chatPage()
            ->set('prompt', 'Ringkas ini')
            ->set('uploads', [UploadedFile::fake()->create('laporan.pdf', 10, 'application/pdf')]);

        // The whole directory: under test Livewire re-creates a missing file by touching it.
        FileUploadConfiguration::storage()->deleteDirectory(FileUploadConfiguration::directory());

        $page->call('send')
            ->assertHasErrors('uploads')
            ->assertSet('uploads', [])
            ->assertSet('prompt', 'Ringkas ini')
            ->assertSee('Lampirkan lagi');

        $this->assertSame(0, ChatMessage::count());
    }

    #[Test]
    public function an_unexpected_failure_while_answering_becomes_a_retryable_message(): void
    {
        Http::fake(fn () => throw new \LogicException('bug di luar dugaan'));
        Exceptions::fake();

        $this->chatPage()
            ->set('prompt', 'Halo')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('Terjadi kesalahan di server')
            ->assertDontSee('bug di luar dugaan');

        $messages = ChatConversation::first()->messages;

        $this->assertSame(['user', 'assistant'], $messages->pluck('role')->all());
        $this->assertTrue($messages[1]->is_error);
        Exceptions::assertReported(\LogicException::class);
    }

    #[Test]
    public function a_failed_summary_of_older_chats_does_not_cost_the_message_its_answer(): void
    {
        $older = $this->user->conversations()->create(['title' => 'Lama']);
        $older->messages()->create(['role' => 'user', 'content' => 'Dulu']);
        $older->messages()->create(['role' => 'assistant', 'content' => 'Jawaban dulu']);

        Exceptions::fake();
        Http::fake(function (Request $request) {
            if (($request->data()['stream'] ?? false) === false && str_contains((string) json_encode($request->data()), 'meringkas')) {
                throw new \LogicException('ringkasan rusak');
            }

            return Http::response(['choices' => [['message' => ['content' => 'Halo juga']]]]);
        });

        $this->chatPage()->set('prompt', 'Halo')->call('send')->assertSee('Halo juga');

        Exceptions::assertReported(\LogicException::class);
    }

    #[Test]
    public function a_lost_first_message_is_found_again_instead_of_sent_twice(): void
    {
        $this->fakeChat('Halo juga');
        $this->chatPage()->set('prompt', 'Halo')->call('send');

        // A second page that sent the same message and never saw the response.
        $this->chatPage()
            ->set('prompt', 'Halo')
            ->call('recover', 0)
            ->assertSet('conversationId', ChatConversation::first()->getKey())
            ->assertSet('prompt', '')
            ->assertDispatched('chat-recovered')
            ->assertSee('Halo juga');

        $this->assertSame(1, ChatConversation::count());
    }

    #[Test]
    public function recovery_leaves_a_message_the_server_never_received_in_the_composer(): void
    {
        $this->fakeChat('Halo juga');
        $this->chatPage()->set('prompt', 'Halo')->call('send');
        $conversation = ChatConversation::first();

        // New chat: the newest conversation opened with other words.
        $this->chatPage()
            ->set('prompt', 'Pesan lain')
            ->call('recover', 0)
            ->assertSet('conversationId', null)
            ->assertSet('prompt', 'Pesan lain')
            ->assertNotDispatched('chat-recovered');

        // Existing chat: the page already showed its one message before sending.
        $this->chatPage($conversation->getKey())
            ->set('prompt', 'Halo')
            ->call('recover', 1)
            ->assertSet('prompt', 'Halo')
            ->assertNotDispatched('chat-recovered');
    }

    #[Test]
    public function a_lost_follow_up_message_is_found_by_counting_the_users_messages(): void
    {
        $this->fakeChat('Halo juga');
        $this->chatPage()->set('prompt', 'Halo')->call('send');
        $conversation = ChatConversation::first();
        $conversation->messages()->create(['role' => 'user', 'content' => 'Lanjut']);

        $this->chatPage($conversation->getKey())
            ->set('prompt', 'Lanjut')
            ->call('recover', 1)
            ->assertSet('prompt', '')
            ->assertDispatched('chat-recovered');
    }

    #[Test]
    public function an_answer_still_being_written_elsewhere_is_waited_for(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Lama']);
        $conversation->messages()->create(['role' => 'user', 'content' => 'Halo']);

        $this->chatPage($conversation->getKey())->assertDontSee('Jawaban masih disiapkan');

        Cache::put('chat-busy:'.$conversation->getKey(), true, 60);

        $this->chatPage($conversation->getKey())
            ->assertSee('Jawaban masih disiapkan')
            ->assertSeeHtml('wire:poll.3s')
            // A lost retry adds no message, yet the page should stop offering a resend.
            ->call('recover', 1)
            ->assertDispatched('chat-recovered');

        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Halo juga']);

        $this->chatPage($conversation->getKey())->assertDontSee('Jawaban masih disiapkan');
    }

    #[Test]
    public function the_busy_flag_is_cleared_once_the_answer_is_stored(): void
    {
        $this->fakeChat('Halo juga');
        $this->chatPage()->set('prompt', 'Halo')->call('send');

        $this->assertFalse(Cache::has('chat-busy:'.ChatConversation::first()->getKey()));
    }

    #[Test]
    public function an_attachment_can_be_removed_again(): void
    {
        $this->chatPage()
            ->set('uploads', [
                UploadedFile::fake()->create('satu.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('dua.pdf', 10, 'application/pdf'),
            ])
            ->call('dropUpload', 0)
            ->assertCount('uploads', 1)
            ->assertSee('dua.pdf')
            ->assertDontSee('satu.pdf')
            ->assertSeeHtml('wire:click="dropUpload(0)"');
    }

    #[Test]
    public function no_component_method_shadows_a_name_livewire_keeps_for_itself(): void
    {
        // Livewire's JavaScript answers these names itself, so wire:click="removeUpload(0)"
        // never reached the method of that name: it called _removeUpload and failed with a 500.
        $script = file_get_contents(base_path('vendor/livewire/livewire/dist/livewire.esm.js'));
        $this->assertSame(1, preg_match('/var aliases = \{(.*?)\};/s', $script, $block));
        preg_match_all('/"(\w+)":/', $block[1], $names);
        $this->assertContains('removeUpload', $names[1]);

        foreach (glob(app_path('Livewire/{*,*/*,*/*/*}.php'), GLOB_BRACE) as $file) {
            preg_match_all('/public function (\w+)\(/', file_get_contents($file), $methods);

            $this->assertSame([], array_values(array_intersect($methods[1], $names[1])), "Reserved method name in {$file}.");
        }
    }

    #[Test]
    public function a_large_document_is_accepted(): void
    {
        $this->fakeChat('Sudah dibaca');

        $this->chatPage()
            ->set('prompt', 'Ringkas')
            ->set('uploads', [UploadedFile::fake()->create('besar.pdf', 40 * 1024, 'application/pdf')])
            ->call('send')
            ->assertHasNoErrors();

        $this->assertSame('besar.pdf', ChatMessage::first()->attachments[0]['name']);
    }

    #[Test]
    public function a_file_too_large_for_the_servers_memory_is_refused_in_words(): void
    {
        $before = ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage() + 64 * 1048576));

        try {
            $this->chatPage()
                ->set('prompt', 'Ringkas')
                ->set('uploads', [UploadedFile::fake()->create('raksasa.pdf', 200 * 1024, 'application/pdf')])
                ->call('send')
                ->assertHasErrors('uploads')
                ->assertSee('raksasa.pdf (200 MB) terlalu besar untuk diolah server ini');
        } finally {
            ini_set('memory_limit', $before);
        }

        $this->assertSame(0, ChatMessage::count());
    }

    #[Test]
    public function a_failed_upload_says_what_the_server_allows(): void
    {
        $this->chatPage()
            ->call('_uploadErrored', 'uploads', null, true)
            ->assertHasErrors('uploads')
            ->assertSee('Lampiran gagal diunggah')
            ->assertSee('upload_max_filesize')
            ->assertDispatched('upload:errored');
    }

    #[Test]
    public function livewire_does_not_cap_upload_size_and_keeps_uploads_private(): void
    {
        $this->assertSame(['required', 'file'], FileUploadConfiguration::rules());
        $this->assertSame('local', config('livewire.temporary_file_upload.disk'));
    }
}

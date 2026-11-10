<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ChatPin;
use App\Livewire\Chat\Memory;
use App\Livewire\Chat\Page;
use App\Models\AiModel;
use App\Models\ChatConversation;
use App\Models\ChatMemory;
use App\Models\ChatMessage;
use App\Models\ChatUser;
use App\Models\SiteSetting;
use App\Services\AiClient;
use App\Services\ChatRecall;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChatMemoryTest extends TestCase
{
    use RefreshDatabase;

    private ChatUser $user;

    private ChatUser $other;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        SiteSetting::set('ai_base_url', 'https://ai.test/v1', 'text', 'ai');
        SiteSetting::set('ai_streaming', '0', 'text', 'ai');
        AiClient::setApiKey('sk-TEST');

        $this->user = ChatUser::create(['name' => 'Ayu', 'pin' => Hash::make('123456')]);
        $this->other = ChatUser::create(['name' => 'Rina', 'pin' => Hash::make('654321')]);

        AiModel::create(['model_id' => 'chat-basic', 'label' => 'Chat', 'is_enabled' => true, 'is_default' => true]);
        AiModel::create(['model_id' => 'chat-cheap', 'label' => 'Murah', 'is_enabled' => true]);
        AiModel::create(['model_id' => 'chat-off', 'label' => 'Mati', 'is_enabled' => false]);
    }

    private function page(?ChatConversation $conversation = null): Testable
    {
        app()->instance('chatUser', $this->user);

        return Livewire::test(Page::class, $conversation === null ? [] : ['conversation' => $conversation]);
    }

    private function memoryPage(): Testable
    {
        app()->instance('chatUser', $this->user);

        return Livewire::test(Memory::class);
    }

    private function sse(string $content): string
    {
        return 'data: '.json_encode(['choices' => [['delta' => ['content' => $content]]]])."\n\n"."data: [DONE]\n\n";
    }

    /** Streamed calls are chat answers; every other call is a summary request. */
    private function fakeProvider(string $answer = 'Halo juga', string|int $summary = 'Ringkasan tiruan.'): void
    {
        Http::fake(['ai.test/v1/chat/completions' => fn (Request $request) => match (true) {
            (bool) ($request->data()['stream'] ?? false) => Http::response($this->sse($answer)),
            is_int($summary) => Http::response(['error' => ['message' => 'Sibuk']], $summary),
            default => Http::response(['choices' => [['message' => ['content' => $summary]]]]),
        }]);
    }

    /** @return list<array<string, mixed>> */
    private function bodies(bool $streamed): array
    {
        return Http::recorded(fn (Request $request): bool => (bool) ($request->data()['stream'] ?? false) === $streamed)
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    private function systemPrompt(): string
    {
        $bodies = $this->bodies(streamed: true);
        $first = end($bodies)['messages'][0];

        $this->assertSame('system', $first['role']);

        return $first['content'];
    }

    /** A conversation that has an answer in it, so there is something to summarize. */
    private function talked(array $attributes = [], ?ChatUser $owner = null, string $said = 'Buatkan soal fonetik'): ChatConversation
    {
        $conversation = ($owner ?? $this->user)->conversations()->create($attributes + ['title' => 'Soal UTS']);
        $conversation->messages()->create(['role' => 'user', 'content' => $said]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Ini 20 soal pilihan ganda.']);

        return $conversation;
    }

    // ── What the model is told ──────────────────────────────────────────────

    #[Test]
    public function instructions_and_memories_reach_the_model_before_the_conversation(): void
    {
        $this->user->update(['instructions' => 'Jawab singkat dalam bahasa Indonesia.']);
        $this->user->memories()->create(['content' => 'Mengajar English Pronunciation']);
        $this->other->memories()->create(['content' => 'MILIK-RINA']);
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send')->assertHasNoErrors();

        $prompt = $this->systemPrompt();

        $this->assertStringContainsString('Jawab singkat dalam bahasa Indonesia.', $prompt);
        $this->assertStringContainsString('Mengajar English Pronunciation', $prompt);
        $this->assertStringNotContainsString('MILIK-RINA', $prompt);

        $messages = $this->bodies(streamed: true)[0]['messages'];

        $this->assertSame(['system', 'user'], array_column($messages, 'role'));
        $this->assertSame('Halo', $messages[1]['content']);
    }

    #[Test]
    public function the_system_message_survives_history_trimming(): void
    {
        $conversation = $this->user->conversations()->create(['title' => 'Panjang']);
        $conversation->messages()->create(['role' => 'user', 'content' => str_repeat('a', 500000)]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'oke']);
        $this->fakeProvider();

        $this->page($conversation)->set('prompt', 'lanjut')->call('send');

        $this->assertSame(['system', 'user'], array_column($this->bodies(streamed: true)[0]['messages'], 'role'));
    }

    #[Test]
    public function summaries_of_the_ten_latest_other_conversations_are_included_newest_first(): void
    {
        foreach (range(1, 12) as $i) {
            $conversation = $this->user->conversations()->create(['title' => "Chat {$i}", 'summary' => "RINGKAS-{$i}."]);
            $conversation->timestamps = false;
            $conversation->forceFill(['updated_at' => now()->subMinutes(100 - $i)])->save();
        }

        $this->user->conversations()->create(['title' => 'Rahasia', 'summary' => 'DIKECUALIKAN', 'summary_excluded' => true]);
        $this->other->conversations()->create(['title' => 'Rina', 'summary' => 'MILIK-RINA']);
        $current = $this->talked(['summary' => 'SENDIRI']);
        $this->fakeProvider();

        $this->page($current)->set('prompt', 'lanjut')->call('send');

        $prompt = $this->systemPrompt();

        $this->assertStringContainsString('RINGKAS-12.', $prompt);
        $this->assertStringContainsString('RINGKAS-3.', $prompt);
        $this->assertStringNotContainsString('RINGKAS-2.', $prompt);
        $this->assertLessThan(strpos($prompt, 'RINGKAS-11.'), strpos($prompt, 'RINGKAS-12.'));

        foreach (['DIKECUALIKAN', 'MILIK-RINA', 'SENDIRI'] as $absent) {
            $this->assertStringNotContainsString($absent, $prompt);
        }
    }

    #[Test]
    public function image_requests_carry_no_memory(): void
    {
        AiModel::create(['model_id' => 'img', 'label' => 'Gambar', 'is_enabled' => true, 'is_image' => true]);
        $this->user->memories()->create(['content' => 'FAKTA-PRIBADI']);

        Http::fake([
            'ai.test/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'Kucing biru']]]]),
            'ai.test/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode('PNG')]]]),
        ]);

        $this->page()->set('imageMode', true)->set('modelId', 'img')->set('prompt', 'kucing biru')->call('send');

        Http::assertNotSent(fn (Request $request): bool => str_contains((string) json_encode($request->data()), 'FAKTA-PRIBADI'));
    }

    // ── Remembering when asked ──────────────────────────────────────────────

    #[Test]
    public function asking_to_remember_saves_a_memory_and_hides_the_marker(): void
    {
        $this->fakeProvider("Baik, saya catat.\n[INGAT: Mengajar English Pronunciation]");

        $page = $this->page()->set('prompt', 'ingat bahwa saya mengajar English Pronunciation')->call('send');

        $answer = ChatMessage::where('role', 'assistant')->firstOrFail();
        $memory = $this->user->memories()->firstOrFail();

        $this->assertSame('Baik, saya catat.', $answer->content);
        $this->assertSame('Mengajar English Pronunciation', $memory->content);
        $this->assertSame($answer->id, $memory->chat_message_id);
        $page->assertSee('Disimpan ke memori')->assertSee('Mengajar English Pronunciation')->assertDontSee('[INGAT');
    }

    #[Test]
    public function the_model_is_told_how_to_remember(): void
    {
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertStringContainsString('[INGAT:', $this->systemPrompt());
    }

    #[Test]
    public function the_same_fact_is_not_saved_twice(): void
    {
        $this->fakeProvider("Siap.\n[INGAT: Suka jawaban singkat]");

        $this->page()->set('prompt', 'ingat ya')->call('send')->set('prompt', 'ingat lagi')->call('send');

        $this->assertSame(1, $this->user->memories()->count());
    }

    #[Test]
    public function a_full_memory_says_so_instead_of_pretending(): void
    {
        foreach (range(1, ChatRecall::MAX_MEMORIES) as $i) {
            $this->user->memories()->create(['content' => "Fakta {$i}"]);
        }

        $this->fakeProvider("Siap.\n[INGAT: Fakta baru]");

        $this->page()->set('prompt', 'ingat ya')->call('send');

        $this->assertSame(ChatRecall::MAX_MEMORIES, $this->user->memories()->count());
        $this->assertStringContainsString('Memori penuh', ChatMessage::where('role', 'assistant')->firstOrFail()->content);
    }

    #[Test]
    public function an_answer_that_is_only_a_marker_still_says_something(): void
    {
        $this->fakeProvider('[INGAT: Suka jawaban singkat]');

        $this->page()->set('prompt', 'ingat ya')->call('send');

        $this->assertSame('Baik, saya ingat.', ChatMessage::where('role', 'assistant')->firstOrFail()->content);
    }

    #[Test]
    public function a_marker_is_held_back_from_the_live_stream(): void
    {
        SiteSetting::set('ai_streaming', '1', 'text', 'ai');
        $this->fakeProvider("Baik, saya catat.\n[INGAT: Mengajar fonetik]");

        $streamed = '';
        ob_start(function (string $buffer) use (&$streamed): string {
            $streamed .= $buffer;

            return '';
        });

        try {
            $this->page()->set('prompt', 'ingat ya')->call('send');
        } finally {
            ob_end_clean();
        }

        $this->assertStringContainsString('Baik, saya catat.', $streamed);
        $this->assertStringNotContainsString('INGAT', $streamed);
    }

    #[Test]
    public function a_saved_memory_can_be_undone_from_the_answer(): void
    {
        $mine = $this->user->memories()->create(['content' => 'Salah simpan']);
        $foreign = $this->other->memories()->create(['content' => 'Punya Rina']);

        $this->page()->call('forgetMemory', $mine->id);

        $this->assertNull($mine->fresh());
        $this->assertThrows(fn () => $this->page()->call('forgetMemory', $foreign->id), ModelNotFoundException::class);
    }

    #[Test]
    public function a_memory_outlives_the_conversation_it_came_from(): void
    {
        $conversation = $this->talked();
        $memory = $this->user->memories()->create(['content' => 'Tetap ada', 'chat_message_id' => $conversation->messages()->first()->id]);

        $this->page()->call('deleteConversation', $conversation->id);

        $this->assertNull($memory->fresh()->chat_message_id);
    }

    // ── Summaries across conversations ──────────────────────────────────────

    #[Test]
    public function a_new_chat_first_summarizes_what_was_done_elsewhere(): void
    {
        $earlier = $this->talked();
        $this->fakeProvider();

        $this->page()->set('prompt', 'lanjutkan soal UTS kemarin')->call('send')->assertHasNoErrors();

        $requests = $this->bodies(streamed: false);

        $this->assertCount(1, $requests);
        $this->assertStringContainsString('Buatkan soal fonetik', $requests[0]['messages'][1]['content']);
        $this->assertMatchesRegularExpression('/DATA-[A-Za-z0-9]{16}/', $requests[0]['messages'][1]['content']);

        $earlier->refresh();

        $this->assertSame('Ringkasan tiruan.', $earlier->summary);
        $this->assertSame($earlier->messages()->max('id'), $earlier->summarized_message_id);
        $this->assertStringContainsString('Ringkasan tiruan.', $this->systemPrompt());
        $this->assertStringContainsString('Soal UTS', $this->systemPrompt());
    }

    #[Test]
    public function an_up_to_date_summary_is_not_paid_for_again(): void
    {
        $earlier = $this->talked(['summary' => 'Sudah ada.']);
        $earlier->update(['summarized_message_id' => $earlier->messages()->max('id')]);
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertSame([], $this->bodies(streamed: false));
        $this->assertStringContainsString('Sudah ada.', $this->systemPrompt());
    }

    #[Test]
    public function a_conversation_that_went_on_is_summarized_again(): void
    {
        $earlier = $this->talked(['summary' => 'Versi lama.']);
        $earlier->update(['summarized_message_id' => $earlier->messages()->max('id')]);
        $earlier->messages()->create(['role' => 'user', 'content' => 'tambah 5 soal']);
        $earlier->messages()->create(['role' => 'assistant', 'content' => 'Ini 5 soal tambahan.']);
        $this->fakeProvider(summary: 'Versi baru.');

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertSame('Versi baru.', $earlier->fresh()->summary);
    }

    #[Test]
    public function only_the_first_message_of_a_chat_triggers_summaries(): void
    {
        $this->talked();
        $current = $this->talked();
        $this->fakeProvider();

        $this->page($current)->set('prompt', 'lanjut')->call('send');

        $this->assertSame([], $this->bodies(streamed: false));
    }

    #[Test]
    public function at_most_two_conversations_are_summarized_per_message_newest_first(): void
    {
        $old = $this->talked();
        $old->timestamps = false;
        $old->forceFill(['updated_at' => now()->subDay()])->save();
        $this->talked();
        $this->talked();
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertCount(2, $this->bodies(streamed: false));
        $this->assertNull($old->fresh()->summary);
    }

    #[Test]
    public function excluded_conversations_and_other_users_are_never_summarized(): void
    {
        $excluded = $this->talked(['summary_excluded' => true]);
        $foreign = $this->talked([], $this->other);
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertSame([], $this->bodies(streamed: false));
        $this->assertNull($excluded->fresh()->summary);
        $this->assertNull($foreign->fresh()->summary);
    }

    #[Test]
    public function a_user_who_turned_summaries_off_gets_none(): void
    {
        $this->user->update(['summaries_enabled' => false]);
        $this->talked(['summary' => 'TIDAK-DIPAKAI']);
        $this->talked();
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertSame([], $this->bodies(streamed: false));
        $this->assertStringNotContainsString('TIDAK-DIPAKAI', $this->systemPrompt());
    }

    #[Test]
    public function a_failed_summary_is_skipped_and_the_chat_still_answers(): void
    {
        $first = $this->talked();
        $this->talked();
        $this->fakeProvider(summary: 500);

        $this->page()->set('prompt', 'Halo')->call('send')->assertHasNoErrors();

        // One failure is enough to stop: the provider is down, and more tries only add delay.
        $this->assertCount(1, $this->bodies(streamed: false));
        $this->assertNull($first->fresh()->summary);
        $this->assertSame('Halo juga', ChatMessage::where('role', 'assistant')->reorder('id', 'desc')->first()->content);
    }

    #[Test]
    public function summaries_use_the_model_chosen_in_admin_when_it_is_usable(): void
    {
        $this->talked();
        $this->fakeProvider();
        SiteSetting::set('ai_summary_model', 'chat-cheap', 'text', 'ai');

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertSame('chat-cheap', $this->bodies(streamed: false)[0]['model']);
    }

    #[Test]
    public function an_unusable_summary_model_falls_back_to_the_default_chat_model(): void
    {
        $this->talked();
        $this->fakeProvider();
        SiteSetting::set('ai_summary_model', 'chat-off', 'text', 'ai');

        $this->page()->set('prompt', 'Halo')->call('send');

        $this->assertSame('chat-basic', $this->bodies(streamed: false)[0]['model']);
    }

    #[Test]
    public function a_long_document_is_named_but_not_sent_whole_to_the_summarizer(): void
    {
        $earlier = $this->talked();
        $earlier->messages()->first()->update([
            'attachments' => [['path' => 'x', 'name' => 'buku.pdf', 'mime' => 'application/pdf', 'text' => str_repeat('a', 120000)]],
        ]);
        $this->fakeProvider();

        $this->page()->set('prompt', 'Halo')->call('send');

        $sent = $this->bodies(streamed: false)[0]['messages'][1]['content'];

        $this->assertStringContainsString('buku.pdf', $sent);
        $this->assertLessThan(30000, strlen($sent));
    }

    // ── Carrying one conversation into a new one ────────────────────────────

    #[Test]
    public function continuing_in_a_new_chat_carries_a_detailed_summary(): void
    {
        $source = $this->talked();
        $this->fakeProvider(summary: 'Ringkasan terperinci dari soal UTS.');

        $page = $this->page($source)->call('continueInNewChat')->assertHasNoErrors();

        $new = $this->user->conversations()->whereKeyNot($source->id)->firstOrFail();

        $page->assertRedirect(route('chat', ['conversation' => $new->id]));
        $this->assertSame('Ringkasan terperinci dari soal UTS.', $new->context);
        $this->assertSame('Lanjutan: Soal UTS', $new->title);
        $this->assertStringContainsString('terperinci', $this->bodies(streamed: false)[0]['messages'][0]['content']);

        $this->page($new)->assertSee('Melanjutkan dari percakapan sebelumnya')->set('prompt', 'tambah 5 soal')->call('send');

        $this->assertStringContainsString('Ringkasan terperinci dari soal UTS.', $this->systemPrompt());
    }

    #[Test]
    public function a_failed_continuation_reports_it_and_creates_nothing(): void
    {
        $source = $this->talked();
        $this->fakeProvider(summary: 500);

        $this->page($source)->call('continueInNewChat')->assertHasErrors('prompt')->assertNoRedirect();

        $this->assertSame(1, $this->user->conversations()->count());
    }

    #[Test]
    public function the_continue_button_only_shows_once_there_is_something_to_carry(): void
    {
        $this->page()->assertDontSee('Lanjutkan di chat baru');
        $this->page($this->talked())->assertSee('Lanjutkan di chat baru');
    }

    // ── The memory page ─────────────────────────────────────────────────────

    #[Test]
    public function the_memory_page_needs_the_pin(): void
    {
        $this->get('/chat/memori')->assertRedirect(route('chat.pin'));

        $this->withCookie(ChatPin::COOKIE, ChatPin::cookieValue($this->user))
            ->get('/chat/memori')
            ->assertOk()
            ->assertSee('Instruksi pribadi');
    }

    #[Test]
    public function the_chat_sidebar_links_to_the_memory_page(): void
    {
        $this->page()->assertSeeHtml('href="'.route('chat.memory').'"');
    }

    #[Test]
    public function instructions_are_saved_per_user(): void
    {
        $this->memoryPage()->set('instructions', '  Panggil saya Bu Ayu.  ')->call('saveInstructions')->assertHasNoErrors();

        $this->assertSame('Panggil saya Bu Ayu.', $this->user->fresh()->instructions);
        $this->assertNull($this->other->fresh()->instructions);

        $this->memoryPage()->assertSet('instructions', 'Panggil saya Bu Ayu.')
            ->set('instructions', str_repeat('a', 4001))
            ->call('saveInstructions')
            ->assertHasErrors('instructions');
    }

    #[Test]
    public function memories_can_be_added_changed_and_removed(): void
    {
        $page = $this->memoryPage()->set('newMemory', ' Mengajar di semester ganjil ')->call('addMemory')->assertHasNoErrors()->assertSet('newMemory', '');

        $memory = $this->user->memories()->firstOrFail();

        $this->assertSame('Mengajar di semester ganjil', $memory->content);

        $page->call('updateMemory', $memory->id, 'Mengajar di semester genap');
        $this->assertSame('Mengajar di semester genap', $memory->fresh()->content);

        $page->call('updateMemory', $memory->id, '   ');
        $this->assertSame('Mengajar di semester genap', $memory->fresh()->content);

        $page->call('deleteMemory', $memory->id);
        $this->assertNull($memory->fresh());
    }

    #[Test]
    public function the_memory_list_has_a_limit_and_rejects_empty_or_repeated_entries(): void
    {
        $this->memoryPage()->set('newMemory', '   ')->call('addMemory')->assertHasErrors('newMemory');

        $this->user->memories()->create(['content' => 'Sudah ada']);
        $this->memoryPage()->set('newMemory', 'Sudah ada')->call('addMemory')->assertHasErrors('newMemory');

        foreach (range(2, ChatRecall::MAX_MEMORIES) as $i) {
            $this->user->memories()->create(['content' => "Fakta {$i}"]);
        }

        $this->memoryPage()->set('newMemory', 'Kelebihan')->call('addMemory')->assertHasErrors('newMemory');
        $this->assertSame(ChatRecall::MAX_MEMORIES, $this->user->memories()->count());
    }

    #[Test]
    public function another_users_memory_is_404(): void
    {
        $foreign = $this->other->memories()->create(['content' => 'Punya Rina']);

        $this->assertThrows(fn () => $this->memoryPage()->call('deleteMemory', $foreign->id), ModelNotFoundException::class);
        $this->assertThrows(fn () => $this->memoryPage()->call('updateMemory', $foreign->id, 'x'), ModelNotFoundException::class);
        $this->memoryPage()->assertDontSee('Punya Rina');
    }

    #[Test]
    public function a_summary_can_be_removed_for_good_and_brought_back(): void
    {
        $conversation = $this->talked(['summary' => 'Berisi hal sensitif.']);
        $conversation->update(['summarized_message_id' => $conversation->messages()->max('id')]);

        $page = $this->memoryPage()->assertSee('Berisi hal sensitif.')->call('forgetSummary', $conversation->id);

        $conversation->refresh();

        $this->assertNull($conversation->summary);
        $this->assertTrue($conversation->summary_excluded);
        $page->assertDontSee('Berisi hal sensitif.')->assertSee('Tidak diingat');

        $page->call('rememberConversation', $conversation->id);

        $conversation->refresh();

        $this->assertFalse($conversation->summary_excluded);
        $this->assertNull($conversation->summarized_message_id);
    }

    #[Test]
    public function another_users_summary_is_404(): void
    {
        $foreign = $this->talked(['summary' => 'Punya Rina'], $this->other);

        $this->assertThrows(fn () => $this->memoryPage()->call('forgetSummary', $foreign->id), ModelNotFoundException::class);
        $this->memoryPage()->assertDontSee('Punya Rina');
    }

    #[Test]
    public function summaries_can_be_switched_off(): void
    {
        $this->memoryPage()->assertSet('summariesEnabled', true)->set('summariesEnabled', false);

        $this->assertFalse($this->user->fresh()->summaries_enabled);
        $this->assertTrue($this->other->fresh()->summaries_enabled);
    }

    #[Test]
    public function deleting_a_chat_user_removes_their_memories(): void
    {
        $this->user->memories()->create(['content' => 'Ikut terhapus']);

        $this->user->delete();

        $this->assertSame(0, ChatMemory::count());
    }
}

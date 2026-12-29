<?php

declare(strict_types=1);

namespace App\Livewire\Chat;

use App\Http\Controllers\ChatPagesController;
use App\Models\AiModel;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatUser;
use App\Services\AiClient;
use App\Services\AiException;
use App\Services\AttachmentExtractor;
use App\Services\ChatAgent;
use App\Services\ChatFiles;
use App\Services\ChatHistory;
use App\Services\ChatRecall;
use App\Services\ChatTools\Toolbox;
use App\Services\WordPictures;
use App\Support\UploadLimits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * The whole /chat page: conversation list, message thread, composer.
 *
 * Every lookup goes through the signed-in ChatUser's own conversations, so a
 * foreign conversation id is a 404 rather than someone else's history.
 */
class Page extends Component
{
    use WithFileUploads;

    /**
     * How long a conversation counts as being answered without a new sign of
     * life. Short, so an answer whose process died stops being waited for.
     */
    private const BUSY_SECONDS = 60;

    /** How far back recover() looks for a new chat whose response was lost. */
    private const RECOVER_MINUTES = 10;

    private const MAX_PROMPT = 20000;

    /** Pages of PDFs sent along as pictures, per message. chat.js stops there too. */
    private const MAX_PAGES = ChatHistory::PAGES;

    private const NO_ANSWER = '(Tidak ada jawaban)';

    /** @var array<string, array{label: string, hint: string}> */
    private const IMAGE_SIZES = [
        'auto' => ['label' => 'Otomatis', 'hint' => 'Ikuti prompt'],
        '1:1' => ['label' => 'Persegi', 'hint' => '1024 × 1024'],
        '4:5' => ['label' => 'Potret', 'hint' => '1024 × 1280'],
        '16:9' => ['label' => 'Lanskap', 'hint' => '1280 × 720'],
        '9:16' => ['label' => 'Story', 'hint' => '720 × 1280'],
    ];

    public ?int $conversationId = null;

    public string $prompt = '';

    public ?string $modelId = null;

    public ?string $effort = null;

    public bool $imageMode = false;

    public string $imageSize = 'auto';

    /** @var array<int, TemporaryUploadedFile> */
    public array $uploads = [];

    /**
     * Pages of PDFs that hold pictures, drawn by the browser: most hosting cannot.
     * Each is named after the upload it belongs to, see uploadKey().
     *
     * @var array<int, TemporaryUploadedFile>
     */
    public array $pages = [];

    private ?AiClient $client = null;

    /** The answer being written again. It stays until there is a better one. */
    private ?int $replacing = null;

    public function mount(?ChatConversation $conversation = null): void
    {
        if ($conversation !== null) {
            abort_unless($conversation->chat_user_id === $this->chatUser()->getKey(), 404);

            $this->conversationId = $conversation->getKey();
        }

        $default = AiModel::defaultChat();
        $this->modelId = $default?->model_id;
        $this->effort = $default?->supports_effort ? 'medium' : null;
    }

    // ── Composer ────────────────────────────────────────────────────────────

    public function send(): void
    {
        Cache::forget($this->chatUser()->stopCacheKey());

        if ($this->dropMissingUploads()) {
            $this->addError('uploads', 'Lampiran sebelumnya sudah tidak tersedia. Lampirkan lagi, lalu kirim.');

            return;
        }

        $this->validate([
            'prompt' => ['nullable', 'string', 'max:'.self::MAX_PROMPT],
            'pages' => ['array', 'max:'.self::MAX_PAGES],
            'pages.*' => ['file', 'mimes:jpg,jpeg'],
            'uploads' => ['array', 'max:5'],
            // No size rule: what a file may weigh is the server's business, and
            // tooLargeToHandle() below says so when this server cannot cope.
            'uploads.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf,docx,xlsx,csv,txt'],
            'imageSize' => ['required', 'in:'.implode(',', array_keys(self::IMAGE_SIZES))],
        ], [
            'prompt.max' => 'Pesan terlalu panjang.',
            'uploads.max' => 'Maksimal 5 lampiran per pesan.',
            'pages.max' => 'Halaman bergambar terlalu banyak. Maksimal '.self::MAX_PAGES.' halaman per pesan.',
            'pages.*' => 'Gambar halaman tidak bisa dipakai. Lampirkan lagi PDF-nya.',
            'uploads.*.mimes' => 'Lampiran harus gambar, PDF, Word (.docx), Excel (.xlsx), CSV, atau teks.',
        ]);

        $prompt = trim($this->prompt);

        if ($prompt === '' && $this->uploads === []) {
            $this->addError('prompt', 'Tulis pesan atau lampirkan berkas.');

            return;
        }

        $model = $this->imageMode ? $this->resolveImageModel() : $this->resolveChatModel();

        if ($model === null) {
            $this->addError('prompt', $this->imageMode
                ? 'Belum ada model gambar aktif. Aktifkan di admin → Chat AI.'
                : 'Belum ada model chat aktif. Aktifkan di admin → Chat AI.');

            return;
        }

        // Before storing: store() moves the temporary files, and the rejected
        // uploads have to stay usable if the user switches to a vision model.
        if (! $this->imageMode && ! $model->supports_vision && $this->uploadsIncludeImage()) {
            $this->addError('uploads', 'Model ini tidak bisa membaca gambar. Pilih model lain.');

            return;
        }

        if (! $this->imageMode && ! $model->supports_vision && ($scan = $this->scanWithoutText()) !== null) {
            $this->addError('uploads', $scan.' adalah hasil scan, jadi hanya bisa dibaca model yang mendukung gambar. Pilih model lain.');

            return;
        }

        $tooLarge = $this->tooLargeToHandle($model);

        if ($tooLarge !== null) {
            $this->addError('uploads', $tooLarge);

            return;
        }

        // Reading a long PDF counts against the time limit, as the answer does.
        @set_time_limit(180);

        try {
            $attachments = $this->storeUploads();
        } catch (Throwable $e) {
            report($e);
            $this->addError('uploads', 'Lampiran tidak bisa disimpan di server. Coba lagi.');

            return;
        }

        $conversation = $this->conversation();
        $isNew = $conversation->wasRecentlyCreated;
        // Not $isNew: a chat opened by "Lanjutkan di chat baru" exists before its first message.
        $opening = ! $conversation->messages()->exists();

        $conversation->messages()->create([
            'role' => 'user',
            'content' => $prompt,
            'attachments' => $attachments ?: null,
        ]);

        if ($isNew) {
            $conversation->update([
                'title' => Str::limit($prompt !== '' ? $prompt : ($attachments[0]['name'] ?? 'Percakapan baru'), 50, ''),
            ]);
        }

        $conversation->touch();

        $this->prompt = '';
        $this->clearUploads();
        $this->resetErrorBag();

        if ($isNew) {
            $this->dispatch('chat-conversation', id: $conversation->getKey());
        }

        if ($opening && ! $this->imageMode) {
            $this->beat($conversation);

            try {
                (new ChatRecall($this->client($conversation)))->refreshSummaries($this->chatUser(), $conversation);
            } catch (Throwable $e) {
                // Summaries are a courtesy; the message itself still gets its answer.
                report($e);
            }
        }

        $this->respond($conversation, $model);
    }

    public function retry(int $messageId): void
    {
        $message = $this->ownedMessage($messageId);
        abort_unless($message->is_error, 404);

        Cache::forget($this->chatUser()->stopCacheKey());

        $conversation = $message->conversation;
        $message->delete();

        $model = $this->imageMode ? $this->resolveImageModel() : $this->resolveChatModel();

        if ($model === null) {
            return;
        }

        $this->respond($conversation, $model);
    }

    /**
     * Change one of the user's messages and answer it again. Everything that
     * followed was a reply to the old wording, so it goes; the page asks first
     * when that is more than the one answer.
     */
    public function editMessage(int $messageId, string $text): void
    {
        $message = $this->ownedMessage($messageId);
        abort_unless($message->role === 'user', 404);

        $text = trim($text);

        if ($text === '' && ! $message->attachments) {
            $this->addError('prompt', 'Pesan tidak boleh kosong.');

            return;
        }

        if (mb_strlen($text) > self::MAX_PROMPT) {
            $this->addError('prompt', 'Pesan terlalu panjang.');

            return;
        }

        $conversation = $message->conversation;
        $later = $conversation->messages()->where('id', '>', $message->getKey())->get();
        $reply = $later->first();

        // Answer the way it was answered before, whichever mode the page is in now.
        if ($reply !== null && ! $reply->is_error) {
            $this->setMode($reply->image_path ? 'image' : 'chat');
        }

        $model = $this->selectedModel();

        if ($model === null) {
            $this->addError('prompt', 'Belum ada model aktif. Aktifkan di admin → Chat AI.');

            return;
        }

        $this->resetErrorBag();
        Cache::forget($this->chatUser()->stopCacheKey());

        DB::transaction(function () use ($conversation, $message, $later, $reply, $text): void {
            // The title was taken from the first message, unless it was renamed.
            $first = $conversation->messages()->where('role', 'user')->first();

            if ($text !== '' && $message->is($first) && $conversation->title === Str::limit((string) $message->content, 50, '')) {
                $conversation->update(['title' => Str::limit($text, 50, '')]);
            }

            // What the old wording asked to remember may be exactly what it got wrong.
            $reply?->memories()->delete();
            $conversation->messages()->whereKey($later->modelKeys())->delete();
            $message->update(['content' => $text]);
            $conversation->touch();
        });

        $later->each(fn (ChatMessage $gone) => ChatFiles::deleteForMessage($gone));

        $this->respond($conversation, $model);
    }

    /** Answer the last message once more, keeping the old answer if that fails. */
    public function regenerate(int $messageId): void
    {
        $old = $this->ownedMessage($messageId);
        $conversation = $old->conversation;
        $last = $conversation->messages()->reorder('id', 'desc')->first();

        // Another tab may have moved the conversation on; this one then just catches up.
        if (! $old->is($last) || $old->role !== 'assistant' || $old->is_error || $old->image_path) {
            return;
        }

        $this->setMode('chat');
        $model = $this->resolveChatModel();

        if ($model === null) {
            $this->addError('prompt', 'Belum ada model chat aktif. Aktifkan di admin → Chat AI.');

            return;
        }

        $this->resetErrorBag();
        Cache::forget($this->chatUser()->stopCacheKey());

        $this->replacing = $old->getKey();
        $this->respond($conversation, $model);
        $this->replacing = null;

        $new = $conversation->messages()->where('id', '>', $old->getKey())->reorder('id', 'desc')->first();

        if ($new === null) {
            return;
        }

        if ($new->is_error || $new->content === self::NO_ANSWER) {
            $this->addError('prompt', 'Jawaban baru gagal dibuat, jadi jawaban lama tetap dipakai.'.($new->is_error ? ' '.$new->content : ''));
            ChatFiles::deleteForMessage($new);
            $new->delete();

            return;
        }

        // Stopped halfway, or cut off by the provider: the whole one is worth more.
        if ($new->is_truncated && ! $old->is_truncated) {
            $this->addError('prompt', 'Jawaban baru tidak selesai, jadi jawaban lama tetap dipakai.');
            $new->memories()->delete();
            ChatFiles::deleteForMessage($new);
            $new->delete();

            return;
        }

        // Asked to remember something, the new answer usually says so again.
        $new->memories()->exists()
            ? $old->memories()->delete()
            : $old->memories()->update(['chat_message_id' => $new->getKey()]);
        ChatFiles::deleteForMessage($old);
        $old->delete();
    }

    /**
     * The page calls this when a send got no usable response: the connection
     * dropped, or a server in front of PHP gave up waiting. PHP often carried
     * on regardless, so the message may be saved and its answer under way.
     * Without this the page would offer the same message for sending again.
     *
     * $shownUserMessages is how many of the user's messages the page showed
     * before it sent, which tells a new message from an older identical one.
     */
    public function recover(int $shownUserMessages = 0): void
    {
        if ($this->conversationId !== null) {
            $conversation = $this->chatUser()->conversations()->find($this->conversationId);
            $delivered = $conversation !== null
                && $conversation->messages()->where('role', 'user')->count() > max(0, $shownUserMessages);
        } else {
            $conversation = $this->chatUser()->conversations()
                ->where('created_at', '>=', now()->subMinutes(self::RECOVER_MINUTES))
                ->latest('id')
                ->first();
            $delivered = $conversation !== null && $this->openedWithThisMessage($conversation);
        }

        if (! $delivered) {
            // A retry adds no message, but its answer may still be under way.
            if ($conversation !== null && $this->conversationId !== null && Cache::has(self::busyKey($conversation))) {
                $this->dispatch('chat-recovered');
            }

            return;
        }

        $this->conversationId = $conversation->getKey();
        $this->prompt = '';
        $this->clearUploads();
        $this->resetErrorBag();

        $this->dispatch('chat-conversation', id: $conversation->getKey());
        $this->dispatch('chat-recovered');
    }

    /**
     * Not `removeUpload`: Livewire's JavaScript keeps that name for itself and
     * turns a click into its own `_removeUpload(property, filename)`, which
     * fails on the server with "Property [$0] not found".
     */
    public function dropUpload(int $index): void
    {
        if (! isset($this->uploads[$index])) {
            return;
        }

        $scanned = $this->pagesOf($this->uploads[$index]);

        unset($this->uploads[$index]);
        $this->uploads = array_values($this->uploads);
        $this->pages = array_values(array_filter($this->pages, fn ($page): bool => ! in_array($page, $scanned, true)));
        $this->resetErrorBag('uploads');
    }

    /** chat.js asks this after uploading a PDF: every page of a scan is drawn, of others only if they hold pictures. */
    public function needsPages(string $filename): bool
    {
        $this->skipRender();
        @set_time_limit(180);

        foreach ($this->uploads as $upload) {
            if ($upload->getFilename() === $filename) {
                return $upload->getMimeType() === 'application/pdf' && AttachmentExtractor::isScannedPdf($upload->getRealPath());
            }
        }

        return false;
    }

    /**
     * Livewire reports a failed upload request here. Its own version answers in
     * English and cannot say why; nearly always the file is over the limit PHP
     * is configured with, so that number is worth showing.
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        // Lets the browser side of the upload finish instead of waiting forever.
        $this->dispatch('upload:errored', name: $name)->self();

        $limit = UploadLimits::server();

        $this->addError('uploads', $limit > 0
            ? 'Lampiran gagal diunggah. Server ini menerima paling besar '.self::megabytes($limit).' per berkas; '
                .'batas itu diatur di PHP hosting (upload_max_filesize dan post_max_size). Kalau berkasnya lebih kecil, periksa koneksi lalu coba lagi.'
            : 'Lampiran gagal diunggah. Periksa koneksi, lalu coba lagi.');
    }

    public function setMode(string $mode): void
    {
        if (! in_array($mode, ['chat', 'image'], true)) {
            return;
        }

        $nextImageMode = $mode === 'image';

        if ($this->imageMode === $nextImageMode) {
            return;
        }

        $this->imageMode = $nextImageMode;
        $this->clearUploads();
        $this->resetErrorBag();

        if ($this->imageMode) {
            $this->modelId = AiModel::defaultImage()?->model_id;
            $this->effort = null;

            return;
        }

        $model = AiModel::defaultChat();
        $this->modelId = $model?->model_id;
        $this->effort = $model?->supports_effort ? 'medium' : null;
    }

    public function setImageSize(string $size): void
    {
        if (array_key_exists($size, self::IMAGE_SIZES)) {
            $this->imageSize = $size;
        }
    }

    public function useStarter(string $prompt, string $mode = 'chat'): void
    {
        $this->setMode($mode);
        $this->prompt = Str::limit(trim($prompt), 20000, '');
        $this->dispatch('chat-focus-composer');
    }

    public function updatedModelId(): void
    {
        $model = $this->selectedModel();
        $this->effort = $model?->supports_effort ? ($this->effort ?? 'medium') : null;
    }

    // ── Conversations ───────────────────────────────────────────────────────

    public function newChat(): void
    {
        $this->conversationId = null;
        $this->prompt = '';
        $this->clearUploads();
        $this->resetErrorBag();
        $this->redirect(route('chat'), navigate: true);
    }

    public function openConversation(int $id): void
    {
        $conversation = $this->ownedConversation($id);

        $this->redirect(route('chat', ['conversation' => $conversation->getKey()]), navigate: true);
    }

    public function rename(int $id, string $title): void
    {
        $title = trim($title);

        if ($title === '') {
            return;
        }

        $this->ownedConversation($id)->update(['title' => Str::limit($title, 50, '')]);
    }

    /**
     * Start a new chat that knows this one in detail. Long chats get slow and
     * costly, and the short summary every chat receives is too thin to resume from.
     */
    public function continueInNewChat(): void
    {
        if ($this->conversationId === null) {
            return;
        }

        $source = $this->ownedConversation($this->conversationId);

        if (! $source->messages()->exists()) {
            return;
        }

        @set_time_limit(180);

        try {
            $context = (new ChatRecall($this->client($source)))->summarize($source, detailed: true);
        } catch (AiException $e) {
            $this->addError('prompt', $e->getMessage());

            return;
        } finally {
            Cache::forget(self::busyKey($source));
        }

        if ($context === null) {
            $this->addError('prompt', 'Ringkasan tidak bisa dibuat. Coba lagi, atau periksa model chat di admin.');

            return;
        }

        $next = $this->chatUser()->conversations()->create([
            'title' => Str::limit('Lanjutan: '.$source->title, 50, ''),
            'context' => $context,
        ]);

        $this->redirect(route('chat', ['conversation' => $next->getKey()]), navigate: true);
    }

    public function forgetMemory(int $id): void
    {
        $this->chatUser()->memories()->findOrFail($id)->delete();
    }

    public function deleteConversation(int $id): void
    {
        $conversation = $this->ownedConversation($id);

        ChatFiles::deleteForConversation($conversation);
        $conversation->delete();

        if ($this->conversationId === $id) {
            $this->conversationId = null;
            $this->redirect(route('chat'), navigate: true);
        }
    }

    // ── Rendering ───────────────────────────────────────────────────────────

    public function render()
    {
        $chatUser = $this->chatUser();
        $conversation = $this->conversationId !== null
            ? $chatUser->conversations()->with('messages.memories')->find($this->conversationId)
            : null;

        $selected = $this->selectedModel();

        return view('livewire.chat.page', [
            'chatUser' => $chatUser,
            'conversation' => $conversation,
            // An answer still being written by a request this page lost touch with.
            'generating' => $conversation !== null
                && $this->isAwaited($conversation),
            'conversations' => $chatUser->conversations()->orderByDesc('updated_at')->take(50)->get(),
            'models' => $this->imageMode
                ? AiModel::image()->orderByDesc('is_default')->orderBy('label')->get()
                : AiModel::chat()->orderByDesc('is_default')->orderBy('label')->get(),
            'supportsEffort' => (bool) $selected?->supports_effort,
            'supportsVision' => (bool) $selected?->supports_vision,
            'efforts' => ['low' => 'Ringkas', 'medium' => 'Seimbang', 'high' => 'Mendalam'],
            // 0 when PHP sets no ceiling; the page checks files against it before uploading.
            'uploadLimit' => UploadLimits::server(),
            'maxPages' => self::MAX_PAGES,
            'drawnPages' => array_map(fn (TemporaryUploadedFile $upload): int => count($this->pagesOf($upload)), $this->uploads),
            'oldFiles' => $conversation !== null ? $this->oldPdfs($conversation) : [],
            'imageSizes' => self::IMAGE_SIZES,
        ])->layout('layouts.chat', ['title' => $conversation?->title ?? 'Chat']);
    }

    /**
     * PDFs attached before their pictures were looked at, newest first. The page
     * draws them in the background, and they go along with the next question.
     *
     * @return list<array{file: string, pages: string, scanned: bool}> addresses
     */
    private function oldPdfs(ChatConversation $conversation): array
    {
        $files = [];

        foreach ($conversation->messages->reverse() as $message) {
            foreach ($message->role === 'user' ? (array) $message->attachments : [] as $index => $attachment) {
                if (is_array($attachment) && ChatPagesController::isWaiting($attachment)) {
                    $route = ['message' => $message->getKey(), 'index' => $index];
                    $files[] = [
                        'file' => route('chat.file', $route),
                        'pages' => route('chat.file.pages', $route),
                        // Its text was read back then: none at all means pictures of pages.
                        'scanned' => trim((string) ($attachment['text'] ?? '')) === '',
                    ];
                }
            }
        }

        return $files;
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Answer the newest state of a conversation. Whatever goes wrong ends up
     * in the thread as a message with a retry button: the user's message is
     * already saved, so an error page here would leave it without any reply.
     */
    private function respond(ChatConversation $conversation, AiModel $model): void
    {
        // cPanel has no queue worker and generation can be slow.
        @set_time_limit(180);
        ignore_user_abort(true);

        $this->beat($conversation);

        try {
            $this->answer($conversation, $model);
        } catch (Throwable $e) {
            report($e);
            $this->storeError($conversation, 'Terjadi kesalahan di server saat menyiapkan jawaban. Coba lagi.');
        } finally {
            Cache::forget(self::busyKey($conversation));
            Cache::forget($this->chatUser()->stopCacheKey());
        }
    }

    /**
     * Call the provider and store the answer (or the readable failure) as the
     * next assistant message.
     */
    private function answer(ChatConversation $conversation, AiModel $model): void
    {
        $client = $this->client($conversation);
        $chatUser = $this->chatUser();

        if ($this->imageMode) {
            $request = (string) $conversation->messages()->where('role', 'user')->reorder('id', 'desc')->value('content');

            $ratio = $this->imageSize === 'auto'
                ? AiClient::requestedAspectRatio($request)
                : $this->imageSize;

            // The user writes an instruction ("buatkan flyer ppdb"), not an image
            // description. Handing that straight to the image model is what makes
            // it drift, so a chat model rewrites it first when one is available.
            // The selected canvas is part of planning, not merely a render hint.
            $planner = AiModel::defaultChat();
            $previous = $this->lastGeneratedImage($conversation);
            $editing = false;

            if ($previous !== null) {
                $plan = $planner !== null ? $client->planImageEdit($request, (string) $previous->content, $planner->model_id, $ratio) : null;
                $editing = $plan['edit'] ?? true;
                $prompt = $plan['prompt'] ?? trim((string) $previous->content)."\n\nPerubahan: {$request}";
                $ratio ??= $editing ? $previous->image_used_ratio : null;
            } else {
                $prompt = ($planner !== null ? $client->planImagePrompt($request, $planner->model_id, $ratio) : null) ?? $request;
            }

            try {
                $result = $editing
                    ? $client->editImageResult($model->model_id, $prompt, (string) Storage::disk('local')->get($previous->image_path), $ratio)
                    : $client->generateImageResult($model->model_id, $prompt, $ratio);
            } catch (AiException $e) {
                $this->storeError($conversation, $e->getMessage());

                return;
            }

            // Generation can take a minute; the conversation may have been
            // deleted meanwhile, and inserting into it would break the FK.
            if (! $this->conversationStillExists($conversation)) {
                return;
            }

            $path = "chat/{$chatUser->getKey()}/gen-".Str::uuid().'.png';
            Storage::disk('local')->put($path, $result['bytes']);

            $conversation->messages()->create([
                'role' => 'assistant',
                // Kept so the prompt behind the picture stays inspectable.
                'content' => $prompt,
                'model' => $model->model_id,
                'image_path' => $path,
                'image_requested_ratio' => $result['requested_ratio'],
                'image_used_ratio' => $result['used_ratio'],
                'image_fell_back' => $result['fell_back'],
                'image_edit' => $editing ? (($result['edited'] ?? false) ? 'edited' : 'redrawn') : null,
            ]);
            $conversation->touch();

            return;
        }

        $streaming = AiClient::streamingEnabled();

        $held = '';
        $status = false;

        $onDelta = function (string $chunk) use ($streaming, &$held, &$status): void {
            if (! $streaming) {
                return;
            }

            $shown = ChatRecall::streamable($held, $chunk);

            if ($shown !== '') {
                if ($status && trim($shown) !== '') {
                    $status = false;
                    $this->stream('', replace: true, el: '#chat-status');
                }

                // Livewire inserts this as HTML. Model output is untrusted, and
                // the saved message is sanitised only once it is complete.
                $this->stream(e($shown), el: '#chat-stream');
            }
        };

        $onStatus = function (string $doing) use ($streaming, &$status): void {
            if ($streaming) {
                $status = true;
                // The mark keeps the line visible under text that has already arrived.
                $this->stream('<span data-working>'.e($doing).'</span>', replace: true, el: '#chat-status');
            }
        };

        if ($model->supports_vision) {
            $this->prepareOldWordFiles($conversation);
        }

        $tools = new Toolbox($conversation, $this->replacing, fn () => $this->beat($conversation), (bool) $model->supports_vision);
        $report = null;

        try {
            $result = (new ChatAgent($client, $tools, $onDelta, $onStatus, $this->stopSignal()))->answer(
                function (?Toolbox $tools, int $pictures) use ($chatUser, $conversation, $model, &$report): array {
                    return ChatHistory::build($chatUser, $conversation, $model, $this->replacing, $tools, $pictures, $report);
                },
                $model,
                $model->supports_effort ? $this->effort : null,
            );

            if (! $this->conversationStillExists($conversation)) {
                $tools->discard();

                return;
            }

            ['content' => $content, 'facts' => $facts] = ChatRecall::extract($result['content']);
            $files = $tools->created();
            $sources = $tools->sources($content);

            $answer = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => match (true) {
                    trim($content) !== '' => $content,
                    $files !== [] => count($files) === 1 ? 'Berkasnya sudah jadi.' : 'Berkas-berkasnya sudah jadi.',
                    $facts !== [] => 'Baik, saya ingat.',
                    default => self::NO_ANSWER,
                },
                'model' => $model->model_id,
                'effort' => $model->supports_effort ? $this->effort : null,
                'is_truncated' => $result['truncated'],
            ] + ($files !== [] ? ['attachments' => $files] : []) + ($sources !== [] ? ['sources' => $sources] : []));
        } catch (AiException $e) {
            $tools->discard();
            $this->storeError($conversation, $e->getMessage());

            return;
        } catch (Throwable $e) {
            // Nothing will ever point to these files.
            $tools->discard();

            throw $e;
        }

        $this->noteWhatWasSeen($conversation, (array) $report);
        (new ChatRecall)->remember($chatUser, $answer, $facts);

        $conversation->touch();
    }

    /**
     * Keep with each document which of its pictures did not reach the model, so
     * the thread can say so.
     *
     * @param  list<array{message: int, index: int, unsent: list<int>, blind: bool}>  $report
     */
    private function noteWhatWasSeen(ChatConversation $conversation, array $report): void
    {
        foreach ($report as $seen) {
            $conversation->messages()->find($seen['message'])?->changeAttachment($seen['index'], function (array $attachment) use ($seen): ?array {
                $notes = array_filter(['unsent' => $seen['unsent'], 'blind' => $seen['blind']]);
                $new = array_diff_key($attachment, ['unsent' => 1, 'blind' => 1]) + $notes;

                return $new == $attachment ? null : $new;
            });
        }
    }

    /**
     * Word files attached before their pictures were looked at. Unlike a PDF
     * they need no browser, so this waits until the next question.
     */
    private function prepareOldWordFiles(ChatConversation $conversation): void
    {
        $newest = (int) $conversation->messages()->where('role', 'user')->max('id');
        $disk = Storage::disk('local');

        foreach ($conversation->messages()->where('role', 'user')->get() as $message) {
            foreach ((array) $message->attachments as $index => $attachment) {
                if (! is_array($attachment) || ($attachment['mime'] ?? '') !== Toolbox::DOCX || isset($attachment['surveyed'])
                    || ! $disk->exists((string) ($attachment['path'] ?? ''))) {
                    continue;
                }

                $this->beat($conversation);
                $pictures = $this->wordPictures($attachment['path']);
                $message->changeAttachment($index, fn (array $attachment): array => $pictures + ['since' => $newest, 'surveyed' => true] + $attachment);
            }
        }
    }

    /**
     * The pictures in a Word file, stored next to it, and its text with their places marked.
     *
     * @return array<string, mixed> what to add to the attachment
     */
    private function wordPictures(string $path): array
    {
        $disk = Storage::disk('local');
        $word = WordPictures::read($disk->path($path));

        if ($word === null) {
            return [];
        }

        $pages = [];
        $unreadable = $word->unreadable;

        foreach (array_slice($word->pictures, 0, self::MAX_PAGES) as $index => $name) {
            $picture = $word->jpeg($name);

            if ($picture === null) {
                $unreadable++;

                continue;
            }

            $pages[$index + 1] = "chat/{$this->chatUser()->getKey()}/".Str::uuid().'.jpg';
            $disk->put($pages[$index + 1], $picture);
        }

        return ($word->text !== '' ? ['text' => $word->text] : [])
            + ($unreadable > 0 ? ['unreadable' => $unreadable] : [])
            + ($pages !== [] ? [
                'pages' => array_values($pages),
                'page_numbers' => array_keys($pages),
                'page_count' => count($word->pictures),
                'once' => true,
            ] : []);
    }

    /**
     * One client per request, wired to beat() while it waits on the provider.
     */
    private function client(ChatConversation $conversation): AiClient
    {
        return $this->client ??= (new AiClient)->onIdle(fn () => $this->beat($conversation));
    }

    /**
     * A sign of life, for two listeners. The cache flag tells a page that lost
     * this request that its answer is still coming. The empty chunk keeps the
     * response moving: a web server or CDN in front of PHP answers 5xx for a
     * request that stays silent too long, though PHP itself is doing fine.
     */
    private function beat(ChatConversation $conversation): void
    {
        Cache::put(self::busyKey($conversation), $this->replacing ?? true, self::BUSY_SECONDS);

        if (AiClient::streamingEnabled()) {
            $this->stream('', el: '#chat-stream');
        }
    }

    public static function busyKey(ChatConversation $conversation): string
    {
        return 'chat-busy:'.$conversation->getKey();
    }

    /** Whether an answer is being written that this page does not show yet. */
    private function isAwaited(ChatConversation $conversation): bool
    {
        $busy = Cache::get(self::busyKey($conversation));
        $last = $conversation->messages->last();

        // While an answer is written again the old one is still the last message.
        return $busy !== null && ($last?->role === 'user' || ($busy !== true && (int) $busy === $last?->getKey()));
    }

    private function clearUploads(): void
    {
        $this->uploads = [];
        $this->pages = [];
    }

    /**
     * What chat.js puts in front of a page's name. The start of the temporary
     * name is random; the rest can be the original name, which may be long.
     */
    private static function uploadKey(TemporaryUploadedFile $upload): string
    {
        return substr($upload->getFilename(), 0, 30);
    }

    /** @return list<TemporaryUploadedFile> in page order */
    private function pagesOf(TemporaryUploadedFile $upload): array
    {
        $key = self::uploadKey($upload).'-';

        $pages = array_filter($this->pages, fn ($page): bool => $page instanceof TemporaryUploadedFile
            && str_starts_with($page->getClientOriginalName(), $key));

        usort($pages, fn ($a, $b): int => strnatcmp($a->getClientOriginalName(), $b->getClientOriginalName()));

        return $pages;
    }

    /** The name of an attached PDF that is nothing but pictures, or null. */
    private function scanWithoutText(): ?string
    {
        foreach ($this->uploads as $upload) {
            if ($this->pagesOf($upload) !== [] && AttachmentExtractor::extract($upload->getRealPath(), 'application/pdf') === null) {
                return $upload->getClientOriginalName();
            }
        }

        return null;
    }

    /**
     * Forget attachments whose temporary file is gone, and say whether any were.
     * It goes when a send stores it, so a page that never heard back from that
     * send still lists a file the server can no longer read.
     */
    private function dropMissingUploads(): bool
    {
        $exists = fn ($upload): bool => $upload instanceof TemporaryUploadedFile && $upload->exists();
        $present = array_values(array_filter($this->uploads, $exists));

        $dropped = count($present) !== count($this->uploads);
        $this->uploads = $present;

        // Pages can outlive their PDF: it may be removed while they are still arriving.
        $keys = array_map(fn (TemporaryUploadedFile $upload): string => self::uploadKey($upload).'-', $present);
        $this->pages = array_values(array_filter($this->pages, fn ($page): bool => $exists($page)
            && Str::startsWith($page->getClientOriginalName(), $keys)));

        return $dropped;
    }

    /** Whether a conversation starts with the message still sitting in the composer. */
    private function openedWithThisMessage(ChatConversation $conversation): bool
    {
        $first = $conversation->messages()->where('role', 'user')->first();

        if ($first === null || trim((string) $first->content) !== trim($this->prompt)) {
            return false;
        }

        $sent = array_column((array) $first->attachments, 'name');
        $waiting = array_map(fn (TemporaryUploadedFile $upload): string => $upload->getClientOriginalName(), $this->uploads);

        return $sent === $waiting;
    }

    /** The picture a follow-up request would change, if its file still exists. */
    private function lastGeneratedImage(ChatConversation $conversation): ?ChatMessage
    {
        $message = $conversation->messages()->whereNotNull('image_path')->reorder('id', 'desc')->first();

        return $message !== null && Storage::disk('local')->exists($message->image_path) ? $message : null;
    }

    /**
     * True once the stop button was pressed. The cache is consulted at most
     * four times a second because this runs per stream line.
     *
     * A closed connection is deliberately not a stop: it is as often a phone
     * losing signal or a gateway timing out as a closed tab, and the page asks
     * for the answer again through recover() once it is back.
     *
     * @return callable(): bool
     */
    private function stopSignal(): callable
    {
        $key = $this->chatUser()->stopCacheKey();
        $nextCheck = 0.0;

        return function () use ($key, &$nextCheck): bool {
            $now = microtime(true);

            if ($now < $nextCheck) {
                return false;
            }

            $nextCheck = $now + 0.25;

            return Cache::has($key);
        };
    }

    private function storeError(ChatConversation $conversation, string $message): void
    {
        if (! $this->conversationStillExists($conversation)) {
            return;
        }

        $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $message,
            'is_error' => true,
        ]);
    }

    /**
     * A provider call can outlive the conversation it belongs to; inserting a
     * message into a row that is gone breaks the foreign key.
     */
    private function conversationStillExists(ChatConversation $conversation): bool
    {
        return ChatConversation::whereKey($conversation->getKey())->exists();
    }

    /**
     * @return list<array<string, mixed>> path, name, mime and text; the rest is described in ChatHistory
     */
    private function storeUploads(): array
    {
        if ($this->uploads === []) {
            return [];
        }

        $chatUser = $this->chatUser();
        $disk = Storage::disk('local');
        $stored = [];

        foreach ($this->uploads as $upload) {
            // First: they are found by the temporary name, which store() ends.
            $pages = $this->pagesOf($upload);
            $path = $upload->store("chat/{$chatUser->getKey()}", 'local');
            // Not $upload->getMimeType(): store() moved the temporary file away,
            // so outside tests it would come back empty.
            $mime = $disk->mimeType($path) ?: 'application/octet-stream';

            $text = AttachmentExtractor::extract($disk->path($path), $mime);

            $attachment = [
                'path' => $path,
                'name' => $upload->getClientOriginalName(),
                'mime' => $mime,
                'text' => $text,
            ];

            if ($text !== null && mb_strlen($text) >= AttachmentExtractor::MAX_CHARS) {
                $attachment['truncated'] = true;
            }

            if ($mime === 'application/pdf' && $pages !== []) {
                // "<key>-<page>-of-<total>.jpg", because not every page of a long file
                // is sent, with "-p" before the dot when there is a picture on it.
                $names = array_map(function (TemporaryUploadedFile $page): array {
                    preg_match('/-(\d{1,5})-of-(\d{1,5})(-p)?\.jpg$/', $page->getClientOriginalName(), $parts);

                    return [(int) ($parts[1] ?? 0), (int) ($parts[2] ?? 0), isset($parts[3])];
                }, $pages);

                $attachment['page_numbers'] = array_column($names, 0);
                $attachment['page_count'] = max(count($pages), ...array_column($names, 1));
                $attachment['pages'] = array_map(
                    fn (TemporaryUploadedFile $page): string => $page->store("chat/{$chatUser->getKey()}", 'local'),
                    $pages,
                );

                if (! AttachmentExtractor::isScan($text, $attachment['page_count'])) {
                    $attachment['once'] = true;
                    $attachment['pictured'] = array_column(array_filter($names, fn (array $name): bool => $name[2]), 0);
                }
            }

            if ($mime === Toolbox::DOCX) {
                $attachment = $this->wordPictures($path) + $attachment;
            }

            // Its pictures were looked for, so opening the conversation later need not.
            if ($mime === 'application/pdf' || $mime === Toolbox::DOCX) {
                $attachment['surveyed'] = true;
            }

            $stored[] = $attachment;
        }

        return $stored;
    }

    /**
     * A sentence for the user when an attachment is more than this server can
     * work with, or null. There is no fixed limit; the only real one is memory.
     * A document is read whole to get its text, and a picture is sent to the
     * provider inside the request, so each has to fit next to everything else.
     * Running out of memory cannot be caught and would end in an error page.
     */
    private function tooLargeToHandle(AiModel $model): ?string
    {
        foreach ($this->uploads as $upload) {
            $size = $upload->getSize();
            $image = str_starts_with($upload->getMimeType(), 'image/');

            // A picture travels base64-encoded inside a JSON body: about four copies.
            if ($image ? AttachmentExtractor::fits($size * 4) : AttachmentExtractor::fits($size)) {
                continue;
            }

            return $upload->getClientOriginalName().' ('.self::megabytes($size).') terlalu besar untuk diolah server ini. '
                .($image ? 'Kecilkan gambarnya dulu.' : 'Pisahkan atau kecilkan berkasnya, atau naikkan memory_limit PHP di hosting.');
        }

        return null;
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, ',', '.'), '0'), ',').' MB';
    }

    private function uploadsIncludeImage(): bool
    {
        foreach ($this->uploads as $upload) {
            if (str_starts_with($upload->getMimeType(), 'image/')) {
                return true;
            }
        }

        return false;
    }

    private function conversation(): ChatConversation
    {
        if ($this->conversationId !== null) {
            return $this->ownedConversation($this->conversationId);
        }

        $conversation = $this->chatUser()->conversations()->create([
            'title' => 'Percakapan baru',
        ]);

        $this->conversationId = $conversation->getKey();

        return $conversation;
    }

    private function ownedConversation(int $id): ChatConversation
    {
        return $this->chatUser()->conversations()->findOrFail($id);
    }

    private function ownedMessage(int $id): ChatMessage
    {
        $conversationIds = $this->chatUser()->conversations()->pluck('id');

        return ChatMessage::whereIn('chat_conversation_id', $conversationIds)->findOrFail($id);
    }

    private function resolveChatModel(): ?AiModel
    {
        $model = AiModel::chat()->where('model_id', (string) $this->modelId)->first();

        return $model ?? AiModel::defaultChat();
    }

    private function resolveImageModel(): ?AiModel
    {
        $model = AiModel::image()->where('model_id', (string) $this->modelId)->first();

        return $model ?? AiModel::defaultImage();
    }

    private function selectedModel(): ?AiModel
    {
        return $this->imageMode ? $this->resolveImageModel() : $this->resolveChatModel();
    }

    private function chatUser(): ChatUser
    {
        return app('chatUser');
    }
}

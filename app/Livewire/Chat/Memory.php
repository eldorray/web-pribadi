<?php

declare(strict_types=1);

namespace App\Livewire\Chat;

use App\Models\ChatUser;
use App\Services\ChatRecall;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Everything a chat carries over from earlier: the user's instructions, the
 * facts they asked to keep, and the summaries of their other conversations.
 * All of it is sent to the provider, so all of it can be read and removed here.
 */
class Memory extends Component
{
    public string $instructions = '';

    public string $newMemory = '';

    public bool $summariesEnabled = true;

    public string $notice = '';

    public function mount(): void
    {
        $this->instructions = (string) $this->chatUser()->instructions;
        $this->summariesEnabled = $this->chatUser()->summaries_enabled;
    }

    public function saveInstructions(): void
    {
        $this->validate(['instructions' => ['nullable', 'string', 'max:4000']], [
            'instructions.max' => 'Instruksi paling panjang 4000 karakter.',
        ]);

        $this->instructions = trim($this->instructions);
        $this->chatUser()->update(['instructions' => $this->instructions === '' ? null : $this->instructions]);
        $this->notice = 'Instruksi tersimpan. Berlaku mulai pesan berikutnya.';
    }

    public function updatedSummariesEnabled(bool $enabled): void
    {
        $this->chatUser()->update(['summaries_enabled' => $enabled]);
    }

    public function addMemory(): void
    {
        $this->newMemory = trim($this->newMemory);

        $this->validate(['newMemory' => ['required', 'string', 'max:'.ChatRecall::MAX_MEMORY_CHARS]], [
            'newMemory.required' => 'Tulis hal yang perlu diingat.',
            'newMemory.max' => 'Satu butir paling panjang '.ChatRecall::MAX_MEMORY_CHARS.' karakter.',
        ]);

        $memories = $this->chatUser()->memories();

        if ((clone $memories)->where('content', $this->newMemory)->exists()) {
            $this->addError('newMemory', 'Butir ini sudah ada.');

            return;
        }

        if ((clone $memories)->count() >= ChatRecall::MAX_MEMORIES) {
            $this->addError('newMemory', 'Memori penuh. Hapus beberapa butir dulu.');

            return;
        }

        $memories->create(['content' => $this->newMemory]);
        $this->newMemory = '';
    }

    public function updateMemory(int $id, string $content): void
    {
        $memory = $this->chatUser()->memories()->findOrFail($id);
        $content = trim($content);

        if ($content !== '') {
            $memory->update(['content' => Str::limit($content, ChatRecall::MAX_MEMORY_CHARS, '')]);
        }
    }

    public function deleteMemory(int $id): void
    {
        $this->chatUser()->memories()->findOrFail($id)->delete();
    }

    /** Removed for good: a summary that came back by itself would defeat removing it. */
    public function forgetSummary(int $conversationId): void
    {
        $this->quietly($conversationId, ['summary' => null, 'summary_excluded' => true]);
    }

    public function rememberConversation(int $conversationId): void
    {
        $this->quietly($conversationId, ['summary_excluded' => false, 'summarized_message_id' => null]);
    }

    public function render()
    {
        $chatUser = $this->chatUser();
        $conversations = $chatUser->conversations()->orderByDesc('updated_at');

        return view('livewire.chat.memory', [
            'chatUser' => $chatUser,
            'memories' => $chatUser->memories()->latest('id')->get(),
            'limit' => ChatRecall::MAX_MEMORIES,
            'summarized' => (clone $conversations)->where('summary_excluded', false)->whereNotNull('summary')->take(50)->get(),
            'excluded' => (clone $conversations)->where('summary_excluded', true)->take(50)->get(),
        ])->layout('layouts.chat', ['title' => 'Memori']);
    }

    /**
     * Without touching updated_at, which orders the sidebar and the recall.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function quietly(int $conversationId, array $attributes): void
    {
        $conversation = $this->chatUser()->conversations()->findOrFail($conversationId);
        $conversation->timestamps = false;
        $conversation->update($attributes);
    }

    private function chatUser(): ChatUser
    {
        return app('chatUser');
    }
}

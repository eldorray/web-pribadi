<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ChatHistory;
use App\Services\ChatTools\Toolbox;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChatMessage extends Model
{
    protected $fillable = [
        'chat_conversation_id',
        'role',
        'content',
        'model',
        'effort',
        'image_path',
        'image_requested_ratio',
        'image_used_ratio',
        'image_fell_back',
        'image_edit',
        'attachments',
        'sources',
        'is_error',
        'is_truncated',
    ];

    protected function casts(): array
    {
        return [
            'attachments' => 'array',
            'sources' => 'array',
            'image_fell_back' => 'boolean',
            'is_error' => 'boolean',
            'is_truncated' => 'boolean',
        ];
    }

    /**
     * Change one attachment. Pages of an old PDF can arrive while an answer is
     * being written, so each writer works on what is stored now.
     *
     * @param  callable(array<string, mixed>): (array<string, mixed>|null)  $change  null leaves it as it is
     */
    public function changeAttachment(int $index, callable $change): bool
    {
        return DB::transaction(function () use ($index, $change): bool {
            $fresh = self::whereKey($this->getKey())->lockForUpdate()->first();
            $attachments = (array) $fresh?->attachments;
            $new = is_array($attachments[$index] ?? null) ? $change($attachments[$index]) : null;

            if ($new === null) {
                return false;
            }

            $attachments[$index] = $new;

            return $fresh->update(['attachments' => $attachments]);
        });
    }

    /**
     * What the user should know about how much of a document was read.
     *
     * @param  array<string, mixed>  $attachment
     * @return list<string>
     */
    public function attachmentNotes(array $attachment): array
    {
        $word = ($attachment['mime'] ?? '') === Toolbox::DOCX;
        $pages = ChatHistory::pictures($attachment);
        $total = max(count($pages), (int) ($attachment['page_count'] ?? 0));
        // Those the provider got too many of, and those that were never drawn.
        $unsent = $pages === [] ? [] : array_values(array_unique([
            ...array_map(intval(...), (array) ($attachment['unsent'] ?? [])),
            ...array_diff(range(1, $total), array_keys($pages)),
        ]));
        $blind = ($attachment['blind'] ?? false) === true;
        $notes = [];

        if ($pages !== [] && ($attachment['once'] ?? false) !== true) {
            $notes[] = 'Hasil scan · '.count($pages)." dari {$total} halaman dibaca";
        } elseif ($pages !== [] && ! $blind) {
            $notes[] = $unsent === []
                ? 'Gambarnya ikut dibaca'
                : ($total - count($unsent))." dari {$total} ".($word ? 'gambar ikut dibaca' : 'halaman dibaca beserta gambarnya');
        }

        if ($pages !== [] && $blind) {
            $notes[] = 'Gambarnya tidak terbaca oleh model ini · pilih model yang bisa membaca gambar';
        } elseif ($unsent !== [] && count($unsent) < $total) {
            $notes[] = ($word ? 'Tidak terkirim: gambar ' : 'Gambarnya tidak terkirim: halaman ').ChatHistory::ranges($unsent);
        }

        if (($attachment['unreadable'] ?? 0) > 0) {
            $notes[] = "{$attachment['unreadable']} grafik atau gambar tidak terbaca · simpan Word-nya sebagai PDF, lalu lampirkan";
        }

        if (($attachment['truncated'] ?? false) === true) {
            $notes[] = 'Dokumen sangat panjang · hanya bagian awal yang dibaca';
        }

        return $notes === [] && ($attachment['text'] ?? null) === null ? ['Isinya tidak bisa dibaca AI'] : $notes;
    }

    /** @return BelongsTo<ChatConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    /** @return HasMany<ChatMemory, $this> */
    public function memories(): HasMany
    {
        return $this->hasMany(ChatMemory::class);
    }

    /**
     * Markdown → HTML for assistant replies. Raw HTML in the model output is
     * stripped and unsafe links are dropped, so a provider cannot inject markup
     * into the page. Pictures go as well: loading one from an address in the
     * answer would tell that server whatever the address spells out, and an
     * answer can be talked into writing one by a web page it read.
     */
    public function html(): string
    {
        $html = Str::markdown((string) $this->content, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return (string) preg_replace_callback(
            '/<img\b[^>]*>/i',
            fn (array $tag): string => preg_match('/\balt="([^"]*)"/i', $tag[0], $alt) === 1 ? $alt[1] : '',
            $html,
        );
    }
}

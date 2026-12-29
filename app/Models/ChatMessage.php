<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

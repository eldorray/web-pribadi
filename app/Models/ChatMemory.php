<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One fact a chat user asked the assistant to keep across conversations. */
class ChatMemory extends Model
{
    protected $fillable = ['chat_user_id', 'chat_message_id', 'content'];
}

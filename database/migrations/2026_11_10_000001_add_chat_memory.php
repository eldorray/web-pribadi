<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_users', function (Blueprint $table): void {
            $table->text('instructions')->nullable();
            $table->boolean('summaries_enabled')->default(true);
        });

        Schema::table('chat_conversations', function (Blueprint $table): void {
            $table->text('summary')->nullable();
            // The newest answer the summary covers; a later answer makes it stale.
            $table->unsignedBigInteger('summarized_message_id')->nullable();
            $table->boolean('summary_excluded')->default(false);
            // A detailed summary carried in by "Lanjutkan di chat baru".
            $table->text('context')->nullable();
        });

        Schema::create('chat_memories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('chat_user_id')->constrained('chat_users')->cascadeOnDelete();
            // The answer that saved it, so that answer can offer an undo.
            $table->foreignId('chat_message_id')->nullable()->constrained('chat_messages')->nullOnDelete();
            $table->string('content', 300);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_memories');

        Schema::table('chat_conversations', function (Blueprint $table): void {
            $table->dropColumn(['summary', 'summarized_message_id', 'summary_excluded', 'context']);
        });

        Schema::table('chat_users', function (Blueprint $table): void {
            $table->dropColumn(['instructions', 'summaries_enabled']);
        });
    }
};

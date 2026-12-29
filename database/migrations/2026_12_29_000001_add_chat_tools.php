<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_models', function (Blueprint $table): void {
            $table->boolean('supports_tools')->default(true)->after('supports_vision');
        });

        Schema::table('chat_messages', function (Blueprint $table): void {
            // Web pages an answer rests on: [{title, url}].
            $table->json('sources')->nullable()->after('attachments');
        });
    }

    public function down(): void
    {
        Schema::table('ai_models', function (Blueprint $table): void {
            $table->dropColumn('supports_tools');
        });

        Schema::table('chat_messages', function (Blueprint $table): void {
            $table->dropColumn('sources');
        });
    }
};

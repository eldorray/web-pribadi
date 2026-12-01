<?php

namespace App\Providers;

use App\Http\Middleware\ChatPin;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire component updates POST to /livewire/update, which sits
        // outside the /chat route group. Without this, ChatPin never runs on
        // those requests: app('chatUser') is unbound (every chat action 500s)
        // and the PIN check would be skipped entirely.
        Livewire::addPersistentMiddleware([ChatPin::class]);

        config([
            // Livewire refuses uploads over 12 MB by itself. Each form decides
            // what it accepts; the hard ceiling is PHP's own upload limit.
            'livewire.temporary_file_upload.rules' => ['required', 'file'],
            // The signed upload address is checked once the whole file has
            // arrived, so a large file on a slow line needs more than 5 minutes.
            'livewire.temporary_file_upload.max_upload_time' => 60,
            // Chat attachments and student work are private. On the default
            // disk they would wait under public/storage until someone sends.
            'livewire.temporary_file_upload.disk' => 'local',
        ]);
    }
}

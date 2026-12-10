@props(['settings' => [], 'socialLinks' => null, 'title' => null, 'metaDescription' => null])
@php
    $displayName = trim(explode(',', $settings['hero_title_2'] ?? $settings['site_name'] ?? 'Fahmie Al Khudhorie')[0]);
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
    <meta name="theme-color" content="#fafafa" />
    <meta name="color-scheme" content="light" />
    <title>{{ $title ?? ($settings['site_name'] ?? config('app.name')) }}</title>
    <meta name="description" content="{{ $metaDescription ?? ($settings['site_tagline'] ?? 'Desain bermakna. Teknologi berguna.') }}" />
    @if (!empty($settings['site_favicon']))
        <link rel="icon" href="{{ $settings['site_favicon'] }}" />
        <link rel="apple-touch-icon" href="{{ $settings['site_favicon'] }}" />
    @else
        <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Crect width='100' height='100' rx='24' fill='%2318181b'/%3E%3Ctext x='50' y='69' text-anchor='middle' font-family='sans-serif' font-size='60' fill='%23fff'%3EF%3C/text%3E%3C/svg%3E" />
    @endif
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- Cross-page fade between public pages; navigation marker animates via FLIP WAAPI. --}}
    <style>@media (prefers-reduced-motion: no-preference) { @view-transition { navigation: auto; } }</style>
    <script>
        try {
            const dark = localStorage.getItem('color-scheme') === 'dark';
            document.documentElement.classList.toggle('dark', dark);
            document.querySelector('meta[name="color-scheme"]').content = dark ? 'dark' : 'light';
            document.querySelector('meta[name="theme-color"]').content = dark ? '#0b0b0c' : '#fafafa';
            if (localStorage.getItem('ui-motion-paused') === 'true') {
                document.documentElement.dataset.motionPaused = 'true';
            }
        } catch (_) {}
    </script>
</head>
<body class="portfolio">
    <a class="pf-skip" href="#main-content">Lewati ke konten</a>
    <div class="pf-shell">
        <header class="pf-header">
            <div class="pf-header__inner">
                <a href="{{ route('home') }}" class="pf-brand" aria-label="{{ $displayName }} — Beranda">
                    <svg class="pf-brand__svg" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                        <rect x="2" y="2" width="7" height="7" rx="2" stroke="currentColor" stroke-width="1.6" />
                        <rect x="11" y="2" width="7" height="7" rx="2" fill="currentColor" />
                        <rect x="2" y="11" width="7" height="7" rx="2" stroke="currentColor" stroke-width="1.6" />
                        <rect x="11" y="11" width="7" height="7" rx="2" stroke="currentColor" stroke-width="1.6" />
                    </svg>
                    <span>{{ $displayName }}</span>
                </a>
                <nav class="pf-nav" aria-label="Navigasi utama" data-flip-tabs="pf-nav">
                    @foreach (['home' => 'Beranda', 'projects' => 'Karya', 'about' => 'Tentang', 'contact' => 'Kontak'] as $routeName => $label)
                        <a href="{{ route($routeName) }}" @class(['is-active' => request()->routeIs($routeName)]) @if(request()->routeIs($routeName)) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <div class="pf-header__right">
                    @if(request()->routeIs('home'))
                        <span class="pf-availability"><span aria-hidden="true"></span>Terbuka untuk kolaborasi</span>
                    @endif
                    <a href="{{ route('contact') }}" class="pf-contact-link">Mari bicara <x-icon name="arrow_outward" :size="14" /></a>
                    <button type="button" id="theme-toggle" class="um-ink" role="switch" data-ink-switch data-ink-travel="26" aria-checked="false" aria-pressed="false" aria-label="Gunakan tampilan gelap" title="Ganti mode terang / gelap">
                        <span class="um-ink__fill" aria-hidden="true"></span>
                        <span class="um-ink__knob" aria-hidden="true">
                            <x-icon name="dark_mode" :size="13" class="pf-theme__moon" />
                            <x-icon name="light_mode" :size="13" class="pf-theme__sun" />
                        </span>
                        <span class="pf-theme__label sr-only">Tampilan gelap</span>
                    </button>
                    <details class="pf-mobile-menu">
                        <summary aria-label="Buka navigasi"><x-icon name="menu" :size="19" class="pf-mobile-menu__open" /><x-icon name="close" :size="19" class="pf-mobile-menu__close" /></summary>
                        <nav aria-label="Navigasi seluler">
                            <a href="{{ route('home') }}" @if(request()->routeIs('home')) aria-current="page" @endif>Beranda</a>
                            <a href="{{ route('projects') }}" @if(request()->routeIs('projects')) aria-current="page" @endif>Karya</a>
                            <a href="{{ route('about') }}" @if(request()->routeIs('about')) aria-current="page" @endif>Tentang</a>
                            <a href="{{ route('contact') }}" @if(request()->routeIs('contact')) aria-current="page" @endif>Kontak</a>
                        </nav>
                    </details>
                </div>
            </div>
        </header>

        <main id="main-content" tabindex="-1">{{ $slot }}</main>

        <footer class="pf-footer">
            <div class="pf-footer__inner">
                <div class="pf-footer__main">
                    <p>© {{ date('Y') }} {{ $displayName }}</p>
                    <p class="pf-footer__note">Dibuat dengan niat baik.</p>
                    @if ($socialLinks && $socialLinks->isNotEmpty())
                        <div class="pf-socials">
                            @foreach ($socialLinks as $link)
                                <a href="{{ $link->url }}" target="_blank" rel="noopener noreferrer">{{ $link->platform }} <x-icon name="arrow_outward" :size="13" /></a>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="pf-footer__utility">
                    <x-visitor-counter />
                    <div class="pf-footer__actions">
                        <button type="button" class="pf-motion-btn" data-motion-toggle aria-pressed="false" aria-label="Jeda animasi">
                            <span class="pf-motion-btn__dot" aria-hidden="true"></span>
                            <span data-motion-label>Jeda gerak</span>
                        </button>
                        <a href="{{ route('chat') }}" class="pf-chat-link" aria-label="Chat AI" title="Chat AI">
                            <x-icon name="smart_toy" :size="16" />
                        </a>
                    </div>
                </div>
            </div>
        </footer>
    </div>
    <script>
        (() => {
            const menu = document.querySelector('.pf-mobile-menu');
            if (!menu) return;
            document.addEventListener('click', event => {
                if (!menu.contains(event.target)) menu.open = false;
            });
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape' && menu.open) {
                    menu.open = false;
                    menu.querySelector('summary').focus();
                }
            });
        })();
    </script>
    {{-- Livewire assets are injected only when the contact component is present. --}}
</body>
</html>

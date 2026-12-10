<x-layouts.frontend :settings="$settings" :socialLinks="$socialLinks" :title="($settings['site_name'] ?? 'Fahmie Al Khudhorie') . ' — Desain & Teknologi'">
    @php
        $displayName = trim(explode(',', $settings['hero_title_2'] ?? $settings['site_name'] ?? 'Fahmie Al Khudhorie')[0]);
        // Second line of the headline: phrases separated by "|", typed one after another.
        $phrases = collect(explode('|', ($settings['hero_phrases'] ?? '') ?: 'Teknologi berguna.'))
            ->map(fn (string $phrase) => trim($phrase))->filter()->values();
    @endphp
    <section class="pf-hero">
        <div class="pf-hero__main">
            <div class="pf-identity">
                <div class="pf-avatar">
                    @if (!empty($settings['about_portrait']))
                        <img src="{{ $settings['about_portrait'] }}" alt="Potret {{ $displayName }}" width="38" height="38" fetchpriority="high" decoding="async" />
                    @else
                        <span>{{ mb_substr($displayName, 0, 1) }}</span>
                    @endif
                </div>
                <div><p class="pf-identity__name">{{ $displayName }}</p><p class="pf-identity__role">Design Engineer · Pendidikan & Teknologi</p></div>
            </div>
            {{-- Screen readers get the stable sentence; the typed span is decoration (see app.js). --}}
            <h1 aria-label="Desain bermakna. {{ $phrases->first() }}">Desain bermakna.<br /><span class="pf-typed" aria-hidden="true" data-typed="{{ $phrases->toJson() }}"><span data-typed-text>{{ $phrases->first() }}</span><span class="pf-caret"></span></span></h1>
            <div class="pf-hero__bottom">
                <p>{{ ($settings['hero_subtitle'] ?? '') ?: 'Saya membangun produk digital untuk menyederhanakan pendidikan dan pekerjaan sehari-hari.' }}</p>
                <div class="pf-hero__actions">
                    <a class="pf-button pf-button--down" href="#karya">Jelajahi karya <x-icon name="arrow_downward" :size="17" /></a>
                    <a class="pf-text-link" href="{{ route('contact') }}">Mari bicara <x-icon name="arrow_outward" :size="15" /></a>
                </div>
            </div>
        </div>
        <div class="pf-hero__stage" aria-hidden="true">
            <div class="pf-magnet" data-magnet-grid data-magnet-count="36"></div>
            <div class="pf-magnet__meta">
                <span>Interactive surface</span>
                <span>01 / {{ date('Y') }}</span>
            </div>
        </div>
    </section>

    <section class="pf-works" id="karya" aria-labelledby="featured-title">
        <div class="pf-section-heading"><h2 id="featured-title">Karya pilihan</h2><a class="pf-text-link" href="{{ route('projects') }}">Lihat semua karya <x-icon name="arrow_outward" :size="14" /></a></div>
        @if ($featuredProjects->isNotEmpty())
            <div class="pf-project-grid">
                @foreach ($featuredProjects as $project)
                    <x-project-card :project="$project" :index="$loop->iteration" />
                @endforeach
            </div>
        @else
            <div class="pf-panel pf-empty" data-spotlight><x-icon name="folder_open" :size="32" /><h3>Karya baru sedang disiapkan.</h3><p>Sementara itu, mari berkenalan dan bicarakan ide Anda.</p><a href="{{ route('about') }}" class="pf-text-link">Tentang saya <x-icon name="arrow_outward" :size="15" /></a></div>
        @endif
    </section>

    @if (!empty($settings['github_username']) || $tools->isNotEmpty())
        <div @class(['pf-activity', 'pf-activity--single' => empty($settings['github_username']) || $tools->isEmpty()])>
            <x-github-heatmap :username="$settings['github_username'] ?? null" />
            @if ($tools->isNotEmpty())
                <section class="pf-panel pf-tools" data-spotlight aria-labelledby="tools-title">
                    <h2 id="tools-title">Tools I Use</h2>
                    <p>Untuk merancang, membangun, dan bereksperimen.</p>
                    <div class="pf-tool-grid">
                        @foreach ($tools as $tool)
                            <div class="pf-tool" data-tool="{{ Str::slug($tool->name) }}">
                                <div class="pf-tool__icon">
                                    @if ($tool->icon_url)
                                        <img src="{{ $tool->icon_url }}" alt="" width="22" height="22" loading="lazy" decoding="async" />
                                    @elseif ($tool->icon_svg)
                                        {!! $tool->icon_svg !!}
                                    @else
                                        <x-icon name="code" :size="22" />
                                    @endif
                                </div>
                                <span>{{ $tool->name }}</span>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    @endif

    <section class="pf-panel pf-about-preview" data-spotlight>
        <div><p class="pf-eyebrow">Sedikit tentang saya</p><h2>Berangkat dari pendidikan.<br />Berkarya lewat teknologi.</h2></div>
        <div><p>{{ Str::limit(($settings['about_text_1'] ?? '') ?: (($settings['about_page_intro'] ?? '') ?: 'Saya merancang dan membangun produk digital untuk membuat proses pendidikan dan administrasi lebih sederhana, efisien, dan bermanfaat.'), 260) }}</p><div class="pf-about-preview__bottom"><ul class="pf-tags"><li>Web Design</li><li>Front-end</li><li>AI-assisted Development</li></ul><a href="{{ route('about') }}" class="pf-text-link">Kenali lebih dekat <x-icon name="arrow_outward" :size="14" /></a></div></div>
    </section>

    <x-contact-banner />
</x-layouts.frontend>

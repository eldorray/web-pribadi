<x-layouts.frontend :settings="$settings" :socialLinks="$socialLinks" :title="'Kontak — ' . ($settings['site_name'] ?? 'Portfolio')">
    <section class="pf-page-intro">
        <a href="{{ route('home') }}" class="pf-back"><x-icon name="arrow_back" :size="15" /> Kembali ke beranda</a>
        <div class="pf-page-intro__row"><h1>Mulai dari<br class="pf-mobile-break" /> sebuah obrolan.</h1><p>Punya ide, tantangan, atau sekadar ingin menyapa? Saya senang mendengarnya.</p></div>
    </section>

    <div class="pf-contact-grid">
        <section class="pf-panel pf-form-panel" data-spotlight aria-labelledby="contact-form-title">
            <p class="pf-eyebrow">Mari berkolaborasi</p>
            <h2 id="contact-form-title">Ceritakan ide Anda.</h2>
            <p class="pf-form-panel__intro">Tidak harus sudah sempurna. Kita bisa memikirkannya bersama.</p>
            @livewire('contact-form')
        </section>
        <aside class="pf-contact-aside">
            <section class="pf-panel pf-contact-info" data-spotlight>
                <span class="pf-contact-info__icon"><x-icon name="mail" :size="20" /></span>
                <p class="pf-eyebrow">Lebih nyaman lewat email?</p>
                @if (!empty($settings['contact_email']))
                    <a class="pf-email" href="mailto:{{ $settings['contact_email'] }}">{{ $settings['contact_email'] }} <x-icon name="arrow_outward" :size="16" /></a>
                    <div>
                        <button type="button" class="pf-copy-btn" data-copy-text="{{ $settings['contact_email'] }}" aria-label="Salin alamat email">
                            <svg class="pf-copy-btn__icon-idle" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                            <svg class="pf-copy-btn__icon-check" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 13l4 4L19 7"/></svg>
                            <span class="pf-copy-btn__swap">
                                <span class="pf-copy-btn__idle">Salin email</span>
                                <span class="pf-copy-btn__done">Email disalin</span>
                            </span>
                        </button>
                    </div>
                @else
                    <p>Kirim pesan melalui formulir di samping.</p>
                @endif
                @if (!empty($settings['contact_availability']))
                    <p class="pf-contact-availability"><span aria-hidden="true"></span>{{ $settings['contact_availability'] }}</p>
                @endif
            </section>

            @if (!empty($settings['contact_address_1']) || ($socialLinks && $socialLinks->isNotEmpty()))
                <section class="pf-panel pf-contact-info" data-spotlight>
                    @if (!empty($settings['contact_address_1']))
                        <p class="pf-eyebrow">Berbasis di</p>
                        <address>{{ $settings['contact_address_1'] }}<br />{{ $settings['contact_address_2'] ?? '' }}<br />{{ $settings['contact_address_3'] ?? '' }}</address>
                    @endif
                    @if ($socialLinks && $socialLinks->isNotEmpty())
                        <div class="pf-contact-socials"><p class="pf-eyebrow">Temukan saya juga di</p><div class="pf-socials">
                            @foreach ($socialLinks as $link)
                                <a href="{{ $link->url }}" target="_blank" rel="noopener noreferrer">{{ $link->platform }} <x-icon name="arrow_outward" :size="14" /></a>
                            @endforeach
                        </div></div>
                    @endif
                </section>
            @endif

            <section class="pf-contact-note">
                <x-icon name="chat" :size="22" /><div><h3>Hal baik dimulai dari percakapan.</h3><p>Ceritakan kebutuhan dan tujuan Anda. Kita cari langkah yang paling masuk akal untuk mewujudkannya.</p></div>
            </section>
        </aside>
    </div>
</x-layouts.frontend>

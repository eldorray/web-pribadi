@use('Illuminate\Support\Number')
@php
    $isUser = $message->role === 'user';
    // How many messages come after this one.
    $following ??= 0;
@endphp

<div class="chat-msg {{ $isUser ? 'chat-msg--user' : 'chat-msg--ai' }}" wire:key="message-{{ $message->id }}">
    @if ($isUser)
        <div class="chat-own" x-data="{ editing: false, draft: '' }" :class="{ 'is-editing': editing }">
        <button type="button" class="chat-own__edit" x-show="!editing" aria-label="Edit pesan" title="Edit pesan"
            @click="draft = $refs.text?.textContent ?? ''; editing = true; $nextTick(() => $refs.draft.focus())">
            <x-icon name="edit" :size="15" />
        </button>

        <form class="chat-edit" x-show="editing" x-cloak
            @submit.prevent="
                if (draft.trim() === '' && {{ $message->attachments ? 'false' : 'true' }}) return;
                if ({{ $following > 1 ? 'true' : 'false' }} && !confirm('Semua pesan setelah ini akan dihapus dan dijawab ulang. Lanjutkan?')) return;
                editing = false;
                if ($refs.text) $refs.text.textContent = draft.trim();
                $dispatch('chat-replace');
                $wire.editMessage({{ $message->id }}, draft);
            ">
            <textarea x-ref="draft" x-model="draft" class="chat-edit__input" rows="3" maxlength="20000"
                aria-label="Ubah pesan" @keydown.escape="editing = false"></textarea>
            <div class="chat-edit__actions">
                <button type="button" class="chat-edit__cancel" @click="editing = false">Batal</button>
                <button type="submit" class="chat-edit__save">Kirim ulang</button>
            </div>
        </form>

        <div class="chat-bubble">
            @if ($message->content !== '')
                <p class="chat-bubble__text" x-ref="text" x-show="!editing">{{ $message->content }}</p>
            @endif

            @foreach ((array) $message->attachments as $index => $attachment)
                @php
                    $mime = (string) ($attachment['mime'] ?? '');
                    $name = (string) ($attachment['name'] ?? 'berkas');
                @endphp

                @if (str_starts_with($mime, 'image/'))
                    <a href="{{ route('chat.file', ['message' => $message->id, 'index' => $index]) }}" target="_blank"
                        rel="noopener" class="chat-bubble__image">
                        <img src="{{ route('chat.file', ['message' => $message->id, 'index' => $index]) }}"
                            alt="{{ $name }}" loading="lazy" />
                    </a>
                @else
                    <a href="{{ route('chat.file', ['message' => $message->id, 'index' => $index]) }}" target="_blank"
                        rel="noopener" class="chat-file">
                        <x-icon name="attach_file" :size="14" />
                        {{ $name }}
                    </a>
                    @if (($attachment['pages'] ?? []) !== [])
                        <small class="chat-bubble__note">
                            Hasil scan · {{ count($attachment['pages']) }} dari {{ $attachment['page_count'] ?? count($attachment['pages']) }} halaman dibaca
                        </small>
                    @elseif (($attachment['truncated'] ?? false) === true)
                        <small class="chat-bubble__note">Dokumen sangat panjang · hanya bagian awal yang dibaca</small>
                    @elseif (($attachment['text'] ?? null) === null)
                        <small class="chat-bubble__note">Isinya tidak bisa dibaca AI</small>
                    @endif
                @endif
            @endforeach
        </div>
        </div>
    @else
        <div class="chat-answer">
            @if ($message->is_error)
                <div class="chat-error">
                    <p class="chat-error__text">{{ $message->content }}</p>
                    <button type="button" wire:click="retry({{ $message->id }})" class="chat-error__retry">
                        <x-icon name="refresh" :size="14" /> Coba lagi
                    </button>
                </div>
            @elseif ($message->image_path)
                <figure class="chat-generated">
                    <div class="chat-generated__canvas">
                        <img src="{{ route('chat.file', ['message' => $message->id, 'index' => 'image']) }}"
                            alt="Gambar hasil buatan" loading="lazy" />
                    </div>
                    <figcaption class="chat-generated__meta">
                        <div>
                            @if ($message->image_used_ratio)
                                <span class="chat-generated__ratio">{{ $message->image_used_ratio }}</span>
                            @endif
                            <span>{{ $message->image_edit === 'edited' ? 'Diedit dengan' : 'Dibuat dengan' }} {{ $message->model }}</span>
                        </div>
                        <a href="{{ route('chat.file', ['message' => $message->id, 'index' => 'image', 'download' => 1]) }}"
                            class="chat-generated__download">
                            <x-icon name="download" :size="15" /> Unduh gambar
                        </a>
                    </figcaption>
                </figure>

                @if ($message->image_edit === 'redrawn')
                    <p class="chat-generated__notice">
                        Model ini tidak bisa mengedit gambar langsung, jadi gambar dibuat ulang dari deskripsi dan hasilnya
                        bisa berbeda. Pilih model gambar lain kalau perlu mengedit bagian tertentu saja.
                    </p>
                @endif

                @if ($message->image_fell_back)
                    <p class="chat-generated__notice">
                        Ukuran {{ $message->image_requested_ratio }} tidak didukung penyedia. Gambar dibuat dalam
                        {{ $message->image_used_ratio ?: 'ukuran bawaan' }}.
                    </p>
                @endif

                @if (trim((string) $message->content) !== '')
                    <details class="chat-generated__prompt">
                        <summary>Prompt yang dipakai</summary>
                        <p>{{ $message->content }}</p>
                    </details>
                @endif
            @else
                <div class="chat-markdown">
                    {!! $message->html() !!}
                </div>

                @foreach ((array) $message->attachments as $index => $file)
                    @php
                        $fileUrl = ['message' => $message->id, 'index' => $index];
                        $fileType = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
                    @endphp
                    <div class="chat-made" wire:key="file-{{ $message->id }}-{{ $index }}">
                        <span class="chat-made__type chat-made__type--{{ $fileType }}" aria-hidden="true">{{ $fileType }}</span>
                        <span class="chat-made__text">
                            <strong>{{ $file['name'] ?? 'berkas' }}</strong>
                            <small>{{ ['pdf' => 'PDF', 'docx' => 'Word', 'xlsx' => 'Excel', 'csv' => 'CSV'][$fileType] ?? 'Berkas' }} · {{ Number::fileSize((int) ($file['size'] ?? 0)) }}</small>
                        </span>
                        @if ($fileType === 'pdf')
                            <a href="{{ route('chat.file', $fileUrl) }}" target="_blank" rel="noopener" class="chat-made__open"
                                aria-label="Buka {{ $file['name'] ?? 'berkas' }}">Buka</a>
                        @endif
                        <a href="{{ route('chat.file', $fileUrl + ['download' => 1]) }}" class="chat-made__download"
                            aria-label="Unduh {{ $file['name'] ?? 'berkas' }}">
                            <x-icon name="download" :size="15" /> Unduh
                        </a>
                    </div>
                @endforeach

                @if ((array) $message->sources !== [])
                    <details class="chat-sources">
                        <summary>{{ count($message->sources) }} sumber web</summary>
                        <ol>
                            @foreach ($message->sources as $source)
                                <li>
                                    <a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer nofollow">{{ $source['title'] }}</a>
                                    <small>{{ parse_url($source['url'], PHP_URL_HOST) }}</small>
                                </li>
                            @endforeach
                        </ol>
                    </details>
                @endif

                @foreach ($message->memories as $memory)
                    <p class="chat-save-rubric" wire:key="memory-{{ $memory->id }}">
                        <x-icon name="psychology" :size="14" />
                        Disimpan ke memori: {{ $memory->content }}
                        <button type="button" class="chat-grading__link" wire:click="forgetMemory({{ $memory->id }})">Batal</button>
                    </p>
                @endforeach

                <a href="{{ route('chat.grading', ['dari_pesan' => $message->id]) }}" wire:navigate class="chat-save-rubric">
                    <x-icon name="grading" :size="14" /> Simpan sebagai rubrik
                </a>

                @if ($following === 0)
                    <button type="button" class="chat-save-rubric"
                        @click="$dispatch('chat-replace', { itself: true }); $wire.regenerate({{ $message->id }})">
                        <x-icon name="refresh" :size="14" /> Ulangi jawaban
                    </button>
                @endif

                @if ($message->is_truncated)
                    <p class="chat-truncated">Jawaban terpotong.</p>
                @endif
            @endif
        </div>
    @endif
</div>

<div class="chat-grading">
    <header class="chat-grading__header">
        <a href="{{ route('chat') }}" wire:navigate class="chat-icon-btn" aria-label="Kembali ke chat" title="Kembali ke chat">
            <x-icon name="arrow_back" :size="20" />
        </a>
        <div>
            <h1 class="chat-grading__title">Memori</h1>
            <p class="chat-grading__meta">Yang AI ketahui tentang {{ $chatUser->name }} di setiap chat baru.</p>
        </div>
    </header>

    <p class="chat-grading__notice">
        Semua isi halaman ini ikut dikirim ke penyedia AI di setiap pesan chat. Jangan simpan nama, NIM, atau nilai mahasiswa di sini.
        Penilaian tidak memakai memori.
    </p>

    <div class="chat-grading__columns">
        <section class="chat-grading__panel" data-spotlight aria-labelledby="instructions-heading">
            <h2 id="instructions-heading" class="chat-grading__heading">Instruksi pribadi</h2>

            <form wire:submit="saveInstructions" class="chat-grading__form">
                <label class="chat-grading__field">
                    <span>Siapa kamu dan bagaimana AI sebaiknya menjawab</span>
                    <textarea wire:model="instructions" rows="7" maxlength="4000"
                        placeholder="Contoh: Saya dosen Pendidikan Bahasa Inggris. Jawab dalam bahasa Indonesia yang ringkas, dan beri contoh dalam bahasa Inggris."></textarea>
                    @error('instructions') <small class="chat-grading__error">{{ $message }}</small> @enderror
                </label>
                <button type="submit" class="chat-grading__primary" wire:loading.attr="disabled" wire:target="saveInstructions">Simpan instruksi</button>
                @if ($notice !== '')
                    <p class="chat-grading__status" role="status">{{ $notice }}</p>
                @endif
            </form>

            <h2 id="memories-heading" class="chat-grading__heading">Yang diingat ({{ $memories->count() }}/{{ $limit }})</h2>
            <p class="chat-grading__meta">
                Bertambah saat kamu menulis di chat, misalnya "ingat bahwa saya mengajar kelas 1E". Kamu juga bisa menambah, mengubah, dan menghapusnya di sini.
            </p>

            <form wire:submit="addMemory" class="chat-grading__form">
                <label class="chat-grading__field">
                    <span>Tambah butir</span>
                    <input type="text" wire:model="newMemory" maxlength="300" placeholder="Contoh: UTS semester ini berbentuk proyek video" />
                    @error('newMemory') <small class="chat-grading__error">{{ $message }}</small> @enderror
                </label>
                <button type="submit" class="chat-grading__secondary">Tambah</button>
            </form>

            <ul class="chat-grading__list" aria-labelledby="memories-heading">
                @forelse ($memories as $memory)
                    <li wire:key="memory-{{ $memory->id }}">
                        <label class="chat-grading__field chat-grading__list-main">
                            <span class="sr-only">Butir memori</span>
                            <input type="text" value="{{ $memory->content }}" maxlength="300"
                                wire:change="updateMemory({{ $memory->id }}, $event.target.value)" />
                        </label>
                        <button type="button" class="chat-icon-btn is-danger" wire:click="deleteMemory({{ $memory->id }})"
                            aria-label="Hapus memori {{ $memory->content }}" title="Hapus memori">
                            <x-icon name="delete" :size="16" />
                        </button>
                    </li>
                @empty
                    <li class="chat-grading__empty">Belum ada yang diingat.</li>
                @endforelse
            </ul>
        </section>

        <section class="chat-grading__panel" data-spotlight aria-labelledby="summaries-heading">
            <h2 id="summaries-heading" class="chat-grading__heading">Ringkasan percakapan</h2>

            <label class="chat-grading__check">
                <input type="checkbox" wire:model.live="summariesEnabled" />
                <span>Ringkas percakapan saya, supaya chat baru tahu garis besar yang dikerjakan di 10 chat terakhir. Ringkasan dibuat AI saat chat baru dimulai.</span>
            </label>

            <ul class="chat-grading__list">
                @forelse ($summarized as $conversation)
                    <li wire:key="summary-{{ $conversation->id }}">
                        <div class="chat-grading__list-main">
                            <strong>{{ $conversation->title }}</strong>
                            <small>{{ $conversation->summary }}</small>
                        </div>
                        <button type="button" class="chat-icon-btn is-danger" wire:click="forgetSummary({{ $conversation->id }})"
                            wire:confirm="Hapus ringkasan ini? Percakapan ini tidak akan diringkas lagi."
                            aria-label="Hapus ringkasan {{ $conversation->title }}" title="Hapus ringkasan">
                            <x-icon name="delete" :size="16" />
                        </button>
                    </li>
                @empty
                    <li class="chat-grading__empty">Belum ada ringkasan. Ringkasan muncul setelah kamu memulai chat baru.</li>
                @endforelse
            </ul>

            @if ($excluded->isNotEmpty())
                <h3 class="chat-grading__subheading">Tidak diingat</h3>
                <ul class="chat-grading__list">
                    @foreach ($excluded as $conversation)
                        <li wire:key="excluded-{{ $conversation->id }}">
                            <div class="chat-grading__list-main"><strong>{{ $conversation->title }}</strong></div>
                            <button type="button" class="chat-grading__link" wire:click="rememberConversation({{ $conversation->id }})">Ingat lagi</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</div>

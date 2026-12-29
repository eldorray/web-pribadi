import { launchPlaneIcon } from './ui-moments';

/**
 * Chat UI behaviour: composer, code copy buttons, auto-scroll, stop button.
 *
 * Everything here is delegated or re-initialised on `livewire:navigated` so it
 * keeps working after a wire:navigate page swap.
 */

const CHAT_COMPONENT = 'chat.page';

/** Waits before each try to ask the server what became of a lost request. */
const RECOVER_DELAYS = [1500, 4000, 8000];

/** Longest edge of a picture sent to the AI; providers scale larger ones down anyway. */
const IMAGE_EDGE = 2048;
/** A picture already this small, in a format the server takes, goes up untouched. */
const IMAGE_KEEP_BYTES = 1.5 * 1024 * 1024;
const MAX_ATTACHMENTS = 5;
/** Pages of a PDF sent per request, so one stays well under PHP's default 8 MB. */
const PAGES_PER_UPLOAD = 4;
/** Calls that write an answer, and so keep the composer busy until they end. */
const ANSWERING = ['send', 'retry', 'editMessage', 'regenerate'];
/** An upload that reports no progress for this long is given up on. */
const UPLOAD_STALL_MS = 60000;

let uploadsRunning = 0;
let chatInFlight = false;
let pendingSubmission = null;
let activeSubmission = null;
let recovering = false;
let recovered = false;
// True between the first bytes of an answer and its end: a failure in that
// window is a stream cut short, which never reaches the request's fail hook.
let answerOpen = false;

function chatRequestDetails(options) {
    try {
        const body = typeof options?.body === 'string'
            ? JSON.parse(options.body)
            : (options?.body ?? {});
        const components = body.components ?? [];
        const chatComponents = components.filter((component) => {
            try {
                const snapshot = typeof component.snapshot === 'string'
                    ? JSON.parse(component.snapshot)
                    : component.snapshot;

                return snapshot?.memo?.name === CHAT_COMPONENT;
            } catch (_) {
                return false;
            }
        });

        return {
            isChat: chatComponents.length > 0,
            methods: chatComponents.flatMap((component) =>
                (component.calls ?? []).map((call) => call.method)
            ),
        };
    } catch (_) {
        return { isChat: false, methods: [] };
    }
}

function isGeneratingRequest(details) {
    return details.methods.some((method) => ANSWERING.includes(method));
}

function setChatBusy(busy) {
    document.querySelectorAll('[data-chat-form]').forEach((form) => {
        form.classList.toggle('is-busy', busy);
        form.setAttribute('aria-busy', busy ? 'true' : 'false');
    });

    // Image mode has no stop button, so its send button stays put, disabled.
    const canStop = document.querySelector('[data-chat-stop]') !== null;

    document.querySelectorAll('[data-chat-send]').forEach((button) => {
        button.hidden = busy && canStop;
        button.disabled = busy;
    });

    document.querySelectorAll('[data-chat-stop]').forEach((button) => {
        button.hidden = !busy;
        if (!busy) button.disabled = false;
    });
}

function restoreSubmission(submission) {
    if (!submission) return;

    const textarea = document.querySelector('[data-chat-input]');
    if (!(textarea instanceof HTMLTextAreaElement)) return;
    if (textarea.value.trim() !== '') return;

    textarea.value = submission.text;
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
    autoGrow(textarea);
    textarea.focus();
}

function submissionHasError(effects) {
    try {
        const snapshot = JSON.parse(effects?.snapshot ?? '{}');
        const errors = snapshot?.memo?.errors ?? {};

        return Object.keys(errors).some((key) =>
            key === 'prompt' || key === 'uploads' || key.startsWith('uploads.')
        );
    } catch (_) {
        return false;
    }
}

function registerChatRequestHooks() {
    if (!window.Livewire) return;

    window.Livewire.hook('request', ({ options, respond, fail }) => {
        const details = chatRequestDetails(options);
        if (!details.isChat) return;

        if (isGeneratingRequest(details)) {
            chatInFlight = true;
            setChatBusy(true);
        }

        if (details.methods.includes('send') && pendingSubmission) {
            activeSubmission = pendingSubmission;
            pendingSubmission = null;
        }

        if (isGeneratingRequest(details)) {
            answerOpen = false;
            respond(({ status } = {}) => {
                answerOpen = status === 200;
            });

            fail(({ status, preventDefault } = {}) => {
                // Read before finishSubmission() forgets the submission.
                const shown = shownUserMessages();

                answerOpen = false;
                finishSubmission(false);
                showReplaced();
                showComposerUploads();
                chatInFlight = false;
                setChatBusy(false);

                // No status is a dropped connection; 5xx is usually a server in
                // front of PHP giving up on a long answer. Either way PHP may
                // have finished the work, so ask instead of showing an error page.
                if (!status || status >= 500) {
                    preventDefault?.();
                    recoverLostRequest(shown, chatComponentId(), details.methods.includes('send'));
                }
            });
        }

        if (details.methods.includes('recover')) {
            fail(({ preventDefault } = {}) => preventDefault?.());
        }
    });

    window.Livewire.hook('commit', ({ component, commit, respond, succeed, fail }) => {
        if (component?.name !== CHAT_COMPONENT) return;

        const methods = (commit?.calls ?? []).map((call) => call.method);
        if (!methods.some((method) => ANSWERING.includes(method))) return;

        succeed(({ effects }) => {
            answerOpen = false;
            showNotice('');
            finishSubmission(!submissionHasError(effects));
            // After the morph: accepted chips are gone by then, rejected ones must return.
            requestAnimationFrame(() => {
                showComposerUploads();
                showReplaced();
            });
        });
        fail(() => {
            const shown = shownUserMessages();

            finishSubmission(false);
            showReplaced();
            showComposerUploads();

            if (answerOpen) {
                answerOpen = false;
                recoverLostRequest(shown, component.id, methods.includes('send'));
            }
        });

        respond(() => {
            chatInFlight = false;
            setChatBusy(false);
        });
    });
}

function showNotice(text) {
    document.querySelectorAll('[data-chat-notice]').forEach((notice) => {
        notice.textContent = text;
        notice.hidden = text === '';
    });
}

function megabytes(bytes) {
    return `${(bytes / 1048576).toFixed(1).replace('.', ',').replace(/,0$/, '')} MB`;
}

/**
 * A phone photo is several megabytes and far larger than any model looks at.
 * Scaling it down here is what makes attaching one quick on a mobile line; it
 * also turns formats the server refuses (HEIC, AVIF, BMP) into JPEG wherever
 * the browser can read them. Anything that cannot be decoded goes up as it is.
 */
async function shrinkImage(file) {
    if (!file.type.startsWith('image/')) return file;

    let bitmap;

    try {
        bitmap = await createImageBitmap(file);
    } catch (_) {
        return file;
    }

    const scale = Math.min(1, IMAGE_EDGE / Math.max(bitmap.width, bitmap.height));
    const accepted = ['image/jpeg', 'image/png', 'image/webp'].includes(file.type);

    if (scale === 1 && accepted && file.size <= IMAGE_KEEP_BYTES) {
        bitmap.close();

        return file;
    }

    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));

    const context = canvas.getContext('2d');
    // JPEG has no transparency; without this a transparent PNG turns black.
    context.fillStyle = '#fff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close();

    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));

    if (!blob || (accepted && blob.size >= file.size)) return file;

    return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', {
        type: 'image/jpeg',
        lastModified: file.lastModified,
    });
}

/**
 * Resolves with state 'ok' once the server has the files, 'failed' when the
 * server refused them (and said why under the composer), 'stalled' when nothing
 * came back. `names` are the server's temporary names.
 */
function upload(wire, property, files, onProgress) {
    return new Promise((resolve) => {
        let stall;

        const done = (state, names = []) => {
            clearTimeout(stall);
            resolve({ state, names });
        };
        // Livewire reports neither a dropped connection nor a hung request.
        const watch = () => {
            clearTimeout(stall);
            stall = setTimeout(() => {
                wire.cancelUpload(property);
                done('stalled');
            }, UPLOAD_STALL_MS);
        };

        watch();
        wire.uploadMultiple(
            property,
            files,
            (names) => done('ok', names),
            () => done('failed'),
            (event) => {
                watch();
                onProgress(event.detail?.progress ?? 0);
            },
            () => done('stalled'),
            true,
        );
    });
}

/**
 * The text of a PDF says nothing about its photos, charts and diagrams, and a
 * scan holds no text at all. Draw such pages and upload them next to the file.
 * Returns what the user should know, or ''.
 */
async function attachPages(wire, file, temporaryName, label, maxPages) {
    showNotice(`Memeriksa ${label}…`);

    let scanned;

    try {
        scanned = await wire.needsPages(temporaryName);
    } catch (_) {
        return `${file.name} terlampir, tetapi gambarnya belum diperiksa. Kalau AI tidak bisa membacanya, hapus lalu lampirkan lagi.`;
    }

    const taken = Array.from(document.querySelectorAll('[data-chat-pages]'))
        .reduce((sum, chip) => sum + (Number(chip.dataset.chatPages) || 0), 0);
    const room = maxPages - taken;

    if (room <= 0) {
        return `Jatah ${maxPages} halaman bergambar per pesan sudah terpakai, jadi gambar di ${file.name} tidak ikut dibaca. Kirim di pesan terpisah.`;
    }

    // The server recognises the pages of a file by this name, see Page::uploadKey().
    const key = temporaryName.slice(0, 30);
    let waiting = [];
    let arrived = 0;

    const flush = async () => {
        if (waiting.length === 0) return;

        const { state } = await upload(wire, 'pages', waiting, () => {});
        if (state !== 'ok') throw new Error(`Uploading pages ${state}.`);

        arrived += waiting.length;
        waiting = [];
    };

    try {
        const { drawPages } = await import('./pdf-pages.js');

        const { total, sent } = await drawPages(file, {
            limit: room,
            taken,
            scanned,
            onSurvey: (page, pages) => showNotice(`Mencari gambar di ${label}… ${page}/${pages}`),
            onPage: async (blob, page, pages, pictured, count) => {
                showNotice(`Menyiapkan gambar halaman ${label}… ${arrived + waiting.length + 1}/${count}`);
                waiting.push(new File([blob], `${key}-${page}-of-${pages}${pictured ? '-p' : ''}.jpg`, { type: 'image/jpeg' }));
                if (waiting.length >= PAGES_PER_UPLOAD) await flush();
            },
        });

        await flush();

        if (sent.length === 0 || sent.length === total) return '';

        return scanned
            ? `${file.name} hasil scan dengan ${total} halaman. Hanya ${sent.length} halaman pertama yang dibaca; kirim sisanya sebagai PDF terpisah.`
            : `${file.name} punya ${total} halaman. Teksnya dibaca semua, tetapi gambarnya hanya dari ${sent.length} halaman, yang bergambar didahulukan.`;
    } catch (error) {
        console.error(error);

        if (error?.name === 'PasswordException') {
            return `${file.name} dikunci kata sandi, jadi isinya tidak bisa dibaca. Lampirkan versi tanpa kata sandi.`;
        }

        if (!scanned) {
            return `Teks ${file.name} terbaca, tetapi gambarnya ${arrived > 0 ? `hanya dari ${arrived} halaman` : 'tidak'}. Coba lampirkan lagi kalau gambarnya penting.`;
        }

        return arrived > 0
            ? `Hanya ${arrived} halaman pertama ${file.name} yang bisa dibaca.`
            : `Halaman ${file.name} tidak bisa dibaca. Coba lampirkan lagi, atau foto halamannya.`;
    }
}

/** Addresses of old PDFs already taken up by this tab. */
const oldFilesSeen = new Set();
let oldFilesRunning = false;

/**
 * PDFs attached before their pictures were looked at: draw them while the
 * conversation is open, so they go along with the next question. In the
 * background, and quiet when it fails; the text can be read either way.
 */
async function prepareOldFiles() {
    const list = document.querySelector('[data-chat-old-files]');
    if (!list || oldFilesRunning) return;

    let files;

    try {
        files = JSON.parse(list.dataset.chatOldFiles).filter((item) => !oldFilesSeen.has(item.pages));
    } catch (_) {
        return;
    }

    if (files.length === 0) return;

    const status = document.querySelector('[data-chat-preparing]');
    let room = Number(list.dataset.maxPages) || 0;
    let taken = 0;

    oldFilesRunning = true;
    if (status) status.hidden = false;

    try {
        for (const item of files) {
            // The user went on to another conversation, or this one has had its share.
            if (!list.isConnected || room <= 0) break;

            oldFilesSeen.add(item.pages);

            try {
                const count = await prepareOldFile(item, room, taken);
                room -= count;
                taken += count;
            } catch (error) {
                console.warn('Old attachment not prepared.', error);
            }
        }
    } finally {
        oldFilesRunning = false;
        if (status) status.hidden = true;
    }

    // Opened meanwhile, that conversation has not been looked at.
    if (!list.isConnected) prepareOldFiles();
}

async function prepareOldFile(item, limit, taken) {
    const run = `${Date.now()}-${Math.random().toString(36).slice(2)}`;

    const post = async (step, fields = []) => {
        const body = new FormData();
        body.append('step', step);
        body.append('run', run);
        fields.forEach(([name, value]) => body.append(name, value));

        const response = await fetch(item.pages, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body,
        });

        if (!response.ok && response.status !== 423) throw new Error(`Step ${step}: HTTP ${response.status}.`);

        return response.status;
    };

    await post('start');

    const response = await fetch(item.file);
    if (!response.ok) throw new Error(`HTTP ${response.status}.`);

    const file = await response.blob();
    const { drawPages } = await import('./pdf-pages.js');
    let waiting = [];
    let result = { total: 0, sent: [], pictured: [] };

    const flush = async () => {
        if (waiting.length > 0) await post('pages', waiting.flat());
        waiting = [];
    };

    try {
        result = await drawPages(file, {
            limit,
            taken,
            scanned: item.scanned,
            onPage: async (blob, page) => {
                waiting.push([['numbers[]', page], ['pages[]', new File([blob], `${page}.jpg`, { type: 'image/jpeg' })]]);
                if (waiting.length >= PAGES_PER_UPLOAD) await flush();
            },
        });
    } catch (error) {
        // Broken or locked: there is nothing to try again. Anything else may be the connection.
        if (!['PasswordException', 'InvalidPDFException'].includes(error?.name)) throw error;
    }

    await flush();

    const pictured = result.pictured.filter((page) => result.sent.includes(page));
    const fields = [['total', result.total], ...pictured.map((page) => ['pictured[]', page])];

    // An answer in progress has not seen these pages; it must end first.
    for (let wait = 0; await post('done', fields) === 423 && wait < 100; wait++) {
        await new Promise((resolve) => setTimeout(resolve, 3000));
    }

    return result.sent.length;
}

async function attachFiles(input) {
    const wire = window.Livewire?.find?.(chatComponentId());
    const picked = Array.from(input.files ?? []);
    // Cleared so that choosing the same file again still fires a change.
    input.value = '';

    if (!wire || picked.length === 0) return;

    const room = MAX_ATTACHMENTS - document.querySelectorAll('.chat-chip').length;
    const files = picked.slice(0, Math.max(0, room));
    const limit = Number(input.dataset.uploadLimit) || 0;
    const problems = [];

    if (files.length < picked.length) problems.push(`Maksimal ${MAX_ATTACHMENTS} lampiran per pesan.`);

    uploadsRunning += 1;

    try {
        for (const [index, original] of files.entries()) {
            const label = files.length > 1 ? `${original.name} (${index + 1}/${files.length})` : original.name;

            showNotice(`Menyiapkan ${label}…`);

            const file = await shrinkImage(original);

            if (limit > 0 && file.size > limit) {
                problems.push(
                    `${original.name} (${megabytes(file.size)}) melebihi batas unggah server ini, ${megabytes(limit)}. `
                    + 'Naikkan upload_max_filesize dan post_max_size di pengaturan PHP hosting.'
                );

                continue;
            }

            const { state, names } = await upload(wire, 'uploads', [file], (percent) => showNotice(`Mengunggah ${label}… ${percent}%`));

            if (state === 'stalled') {
                problems.push(`${original.name} gagal diunggah: server tidak merespons. Periksa koneksi, lalu coba lagi.`);
            }

            if (state === 'ok' && /\.pdf$/i.test(file.name)) {
                const problem = await attachPages(wire, file, names[0], label, Number(input.dataset.maxPages) || 0);
                if (problem) problems.push(problem);
            }
        }
    } finally {
        uploadsRunning -= 1;
    }

    showNotice(problems.join(' '));
}

function chatComponentId() {
    return window.Livewire?.all?.().find((component) => component.name === CHAT_COMPONENT)?.id;
}

/** The user's messages on screen before the send in progress, if there is one. */
function shownUserMessages() {
    return activeSubmission?.savedBefore ?? document.querySelectorAll('.chat-bubble').length;
}

/**
 * A send or retry got no usable response. The server may still have saved the
 * message and be writing the answer, so ask it before offering a second send:
 * that would store the message twice.
 */
async function recoverLostRequest(shown, componentId, sending = true) {
    if (recovering) return;

    recovering = true;
    recovered = false;
    showNotice('Koneksi ke server terputus. Memeriksa apakah pesan sudah sampai…');

    for (const delay of RECOVER_DELAYS) {
        await new Promise((resolve) => setTimeout(resolve, delay));

        const wire = window.Livewire?.find?.(componentId);

        // The user moved to another page meanwhile; that page has its own state.
        if (!wire) {
            recovering = false;
            showNotice('');

            return;
        }

        try {
            await wire.recover(shown);
        } catch (_) {
            continue;
        }

        recovering = false;
        // Only a send can be told apart from one that never arrived. For the
        // others the thread above, just refreshed, shows how far it got.
        const lost = sending
            ? 'Permintaan terakhir tidak sampai ke server. Coba kirim lagi.'
            : 'Koneksi sempat terputus. Kalau jawaban barunya belum ada di atas, coba ulangi.';
        showNotice(recovered ? '' : lost);

        return;
    }

    recovering = false;
    showNotice('Server belum merespons. Periksa koneksi internet, lalu coba kirim lagi.');
}

/**
 * Stop = ask the server to end the answer. The Livewire request is left to
 * finish, because aborting it would strand the page on its pre-send snapshot.
 */
async function stopStream(button) {
    button.disabled = true;

    try {
        const response = await fetch(button.dataset.stopUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
        });

        if (!response.ok) button.disabled = false;
    } catch (_) {
        button.disabled = false;
    }
}

function autoGrow(textarea) {
    textarea.style.height = 'auto';
    textarea.style.height = Math.min(textarea.scrollHeight, 200) + 'px';
}

function removeSubmission(submission) {
    submission?.bubble?.remove();
    document.querySelector('[data-chat-scroll]')?.classList.remove('has-pending-message');
}

function showComposerUploads() {
    document.querySelectorAll('.has-sent-uploads').forEach((form) => form.classList.remove('has-sent-uploads'));
}

/** Messages hidden because an edit or a new answer is about to replace them. */
function showReplaced() {
    document.querySelectorAll('.chat-msg.is-replaced').forEach((message) => message.classList.remove('is-replaced'));
}

/**
 * The server only clears its uploads once the whole answer has been written, so
 * the sent files move up here, or they would sit in the composer until then.
 */
function appendPendingFiles(bubble, names) {
    const list = document.createElement('span');
    const icon = document.querySelector('.chat-attachment svg');

    list.className = 'chat-pending-message__files';

    names.forEach((name) => {
        const file = document.createElement('span');

        file.className = 'chat-file';
        if (icon) file.append(icon.cloneNode(true));
        file.append(name);
        list.append(file);
    });

    bubble.append(list);
}

function finishSubmission(succeeded) {
    const submission = activeSubmission;
    if (!submission) return;

    if (!succeeded || document.querySelector('.chat-composer__error')) {
        restoreSubmission(submission);
    }

    removeSubmission(submission);
    if (pendingSubmission === submission) pendingSubmission = null;
    activeSubmission = null;
}

function stageSubmission(textarea, animate = true) {
    const text = textarea.value.trim();
    const slot = document.querySelector('[data-chat-pending]');
    const scroller = document.querySelector('[data-chat-scroll]');
    const form = textarea.closest('[data-chat-form]');
    const files = Array.from(form?.querySelectorAll('.chat-chip__name') ?? [], (name) => name.textContent.trim());

    if ((text === '' && files.length === 0) || !slot || !scroller) return;

    pendingSubmission?.bubble?.remove();

    const source = textarea.getBoundingClientRect();
    const bubble = document.createElement('div');
    bubble.className = 'chat-pending-message';
    bubble.setAttribute('role', 'status');
    bubble.setAttribute('aria-label', 'Pesan dikirim');
    bubble.textContent = text;
    bubble.classList.toggle('has-text', text !== '');
    if (files.length > 0) {
        appendPendingFiles(bubble, files);
        form.classList.add('has-sent-uploads');
    }
    slot.appendChild(bubble);
    scroller.classList.add('has-pending-message');
    scrollThreadToBottom(true);

    if (animate) {
        const target = bubble.getBoundingClientRect();
        const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const animation = bubble.animate(
            reduceMotion
                ? [
                    { opacity: 0.35 },
                    { opacity: 1 },
                ]
                : [
                    {
                        opacity: 0.2,
                        transform: `translate3d(${source.right - target.right}px, ${source.top - target.top}px, 0) scale(0.96)`,
                    },
                    {
                        opacity: 1,
                        transform: 'translate3d(0, 0, 0) scale(1)',
                    },
                ],
            {
                duration: reduceMotion ? 140 : 260,
                easing: 'cubic-bezier(0.23, 1, 0.32, 1)',
                fill: 'both',
            }
        );

        animation.finished.finally(() => {
            bubble.getAnimations().forEach((item) => item.cancel());
        });
    }

    pendingSubmission = { text, bubble, savedBefore: document.querySelectorAll('.chat-bubble').length };
    activeSubmission = pendingSubmission;
    // Keep Livewire's deferred model intact for this request; only clear the
    // visible control. The server response will sync the actual model to ''.
    textarea.value = '';
    autoGrow(textarea);
}

function setupComposer(root = document) {
    root.querySelectorAll('[data-chat-form]').forEach((form) => {
        if (form.dataset.chatSubmitReady === '1') return;
        form.dataset.chatSubmitReady = '1';

        form.addEventListener('submit', (event) => {
            const textarea = form.querySelector('[data-chat-input]');
            if (!(textarea instanceof HTMLTextAreaElement)) return;

            // Sent now, the message would leave without the file still going up.
            if (uploadsRunning > 0) {
                event.preventDefault();
                event.stopImmediatePropagation();

                return;
            }

            const sendIcon = form.querySelector('[data-chat-send] svg');
            if (textarea.value.trim() !== '') launchPlaneIcon(sendIcon);

            const pointerInitiated = event.submitter instanceof HTMLElement;

            // Livewire reads deferred input changes in a microtask immediately
            // after submit. Stage the visual copy after that payload is queued.
            queueMicrotask(() => stageSubmission(textarea, pointerInitiated));
        }, { capture: true });
    });

    root.querySelectorAll('[data-chat-input]').forEach((textarea) => {
        if (textarea.dataset.chatReady === '1') return;
        textarea.dataset.chatReady = '1';

        autoGrow(textarea);
        textarea.addEventListener('input', () => autoGrow(textarea));

        textarea.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return;

            event.preventDefault();
            textarea.closest('form')?.requestSubmit();
        });
    });

    root.querySelectorAll('[data-chat-stop]').forEach((button) => {
        if (button.dataset.chatReady === '1') return;
        button.dataset.chatReady = '1';

        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            stopStream(button);
        });
    });

    setChatBusy(chatInFlight);
}

function setupCopyButtons(root = document) {
    root.querySelectorAll('.chat-markdown pre > code').forEach((code) => {
        if (code.dataset.chatReady === '1') return;
        code.dataset.chatReady = '1';

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'chat-copy';
        button.innerHTML =
            '<svg class="chat-copy__check" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 13l4 4L19 7"/></svg>' +
            '<span class="chat-copy__swap"><span class="chat-copy__idle">Salin</span><span class="chat-copy__done">Tersalin</span></span>';

        let timer = 0;

        button.addEventListener('click', async () => {
            const doneLabel = button.querySelector('.chat-copy__done');
            try {
                await navigator.clipboard.writeText(code.textContent ?? '');
                if (doneLabel) doneLabel.textContent = 'Tersalin';
            } catch (_) {
                if (doneLabel) doneLabel.textContent = 'Gagal';
            }

            button.classList.add('is-copied');
            clearTimeout(timer);
            timer = setTimeout(() => {
                button.classList.remove('is-copied');
            }, 1600);
        });

        code.parentElement?.appendChild(button);
    });
}

function scrollThreadToBottom(force = false) {
    const scroller = document.querySelector('[data-chat-scroll]');
    if (!scroller) return;

    const nearBottom = scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 160;
    if (force || nearBottom) scroller.scrollTop = scroller.scrollHeight;
}

function reconcilePendingSubmission() {
    const submission = activeSubmission ?? pendingSubmission;
    if (!submission) return;

    // A count, because the text may repeat an older message, or be empty.
    if (document.querySelectorAll('.chat-bubble').length > submission.savedBefore) finishSubmission(true);
}

function setupThreadObserver() {
    const thread = document.querySelector('[data-chat-scroll]');
    if (!thread || thread.dataset.chatObserved === '1') return;
    thread.dataset.chatObserved = '1';

    const observer = new MutationObserver(() => {
        scrollThreadToBottom();
        reconcilePendingSubmission();
        // A finished answer arrives by morph, not by page load.
        setupCopyButtons(thread);
    });
    observer.observe(thread, { childList: true, subtree: true, characterData: true });

    scrollThreadToBottom(true);
}

/** Keep the URL in step with the conversation that was just created. */
function registerConversationListener() {
    if (window.__chatConversationListener) return;
    window.__chatConversationListener = true;

    window.addEventListener('chat-conversation', (event) => {
        const id = event.detail?.id;
        if (!id) return;

        const url = new URL(window.location.href);
        url.pathname = `/chat/${id}`;
        window.history.replaceState({}, '', url.toString());
    });

    // Delegated: switching between chat and image mode replaces the input.
    document.addEventListener('change', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.matches('[data-chat-file]')) {
            attachFiles(event.target);
        }
    });

    // The server found the lost message: nothing is left to send again.
    window.addEventListener('chat-recovered', () => {
        recovered = true;

        const textarea = document.querySelector('[data-chat-input]');
        if (!(textarea instanceof HTMLTextAreaElement)) return;

        textarea.value = '';
        autoGrow(textarea);
    });

    // Sent by a message whose text is edited, or whose answer is written again.
    // What it replaces goes from view at once, so the new answer streams in its place.
    document.addEventListener('chat-replace', (event) => {
        const message = event.target instanceof Element ? event.target.closest('.chat-msg') : null;
        if (!message) return;

        for (let next = event.detail?.itself ? message : message.nextElementSibling; next; next = next.nextElementSibling) {
            next.classList.add('is-replaced');
        }

        scrollThreadToBottom(true);
    });

    window.addEventListener('chat-focus-composer', () => {
        requestAnimationFrame(() => {
            const textarea = document.querySelector('[data-chat-input]');
            if (!(textarea instanceof HTMLTextAreaElement)) return;
            autoGrow(textarea);
            textarea.focus();
            textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        });
    });
}

function initChat() {
    setupComposer();
    setupCopyButtons();
    setupThreadObserver();
    registerConversationListener();
    prepareOldFiles();
}

document.addEventListener('livewire:init', registerChatRequestHooks);
document.addEventListener('DOMContentLoaded', initChat);
document.addEventListener('livewire:navigated', initChat);

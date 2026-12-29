/**
 * Draws the pages of a PDF as pictures, so a model that can see can look at
 * them. Loaded on demand by chat.js: PDF.js is large and few visits need it.
 */
import { getDocument, GlobalWorkerOptions, OPS } from 'pdfjs-dist/legacy/build/pdf.min.mjs';
// ?worker, not a URL to the .mjs: some hosting serves that extension as plain
// text, and a browser refuses to run such a worker.
import PdfWorker from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker';
import { hasPicture } from './pdf-pictures.js';

/** Longest edge of a page. Enough for small print and handwriting. */
const PAGE_EDGE = 1600;
/** With many pages each is smaller, or together they are more than a provider takes. */
const MANY_PAGES = 20;
const SMALL_PAGE_EDGE = 1200;
const PAGE_QUALITY = 0.75;

/** Pages of a very long file that are looked through for pictures. */
const SURVEY_PAGES = 400;

// Decoders for scanner formats (JPEG 2000, JBIG2), put here by vite.config.js.
// In a variable, or Vite would try to resolve the folder as an asset.
const DECODERS = `../pdfjs-${__PDFJS_VERSION__}/`;

/**
 * Calls onPage(blob, page, total, pictured) for the pages worth sending, one at
 * a time so a phone never holds more than one. A scan sends all its pages; a
 * PDF with text only when it also holds a picture or a drawing. When they are
 * more than `limit`, the ones with pictures go first.
 *
 * Returns { total, sent, pictured }: the pages in the file, and which went out.
 */
export async function drawPages(file, { limit, taken = 0, scanned = false, onSurvey = () => {}, onPage }) {
    GlobalWorkerOptions.workerPort ??= new PdfWorker();

    const task = getDocument({
        data: new Uint8Array(await file.arrayBuffer()),
        wasmUrl: new URL(DECODERS, import.meta.url).href,
    });
    const canvas = document.createElement('canvas');

    try {
        const pdf = await task.promise;
        const total = pdf.numPages;
        const pictured = scanned ? [] : await survey(pdf, limit, onSurvey);

        if (!scanned && pictured.length === 0) return { total, sent: [], pictured };

        const all = Array.from({ length: total }, (_, index) => index + 1);
        const rest = all.filter((number) => !pictured.includes(number));
        const sent = [...pictured, ...rest].slice(0, limit).sort((a, b) => a - b);
        const edge = taken + sent.length > MANY_PAGES ? SMALL_PAGE_EDGE : PAGE_EDGE;

        for (const number of sent) {
            const page = await pdf.getPage(number);
            const size = page.getViewport({ scale: 1 });
            const viewport = page.getViewport({ scale: edge / Math.max(size.width, size.height) });

            canvas.width = Math.max(1, Math.round(viewport.width));
            canvas.height = Math.max(1, Math.round(viewport.height));
            await page.render({ canvas, viewport }).promise;
            page.cleanup();

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', PAGE_QUALITY));
            if (!blob) throw new Error('The browser could not encode the page.');

            await onPage(blob, number, total, pictured.includes(number), sent.length);
        }

        return { total, sent, pictured };
    } finally {
        // Safari keeps the memory of a canvas until its size is zero.
        canvas.width = 0;
        canvas.height = 0;
        await task.destroy();
    }
}

/** The numbers of the pages with something to look at, `limit` at most. */
async function survey(pdf, limit, onSurvey) {
    const found = [];
    const last = Math.min(pdf.numPages, SURVEY_PAGES);

    for (let number = 1; number <= last && found.length < limit; number++) {
        onSurvey(number, last);

        const page = await pdf.getPage(number);

        try {
            if (hasPicture(OPS, await page.getOperatorList(), page.view, number === 1)) found.push(number);
        } catch (_) {
            // What cannot be read as instructions may still be drawn.
            found.push(number);
        }

        page.cleanup();
    }

    return found;
}

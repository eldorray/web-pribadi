/**
 * Draws the pages of a scanned PDF as pictures, so a model that can see can
 * read them. Loaded on demand by chat.js: PDF.js is large and few files need it.
 */
import { getDocument, GlobalWorkerOptions } from 'pdfjs-dist/legacy/build/pdf.min.mjs';
// ?worker, not a URL to the .mjs: some hosting serves that extension as plain
// text, and a browser refuses to run such a worker.
import PdfWorker from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker';

/** Longest edge of a page. Enough for small print and handwriting. */
const PAGE_EDGE = 1600;
const PAGE_QUALITY = 0.75;

// Decoders for scanner formats (JPEG 2000, JBIG2), put here by vite.config.js.
// In a variable, or Vite would try to resolve the folder as an asset.
const DECODERS = `../pdfjs-${__PDFJS_VERSION__}/`;

/**
 * Calls onPage(blob, page, total) for each page up to `limit`, one at a time so
 * a phone never holds more than one page. Returns the number of pages in the file.
 */
export async function drawPages(file, limit, onPage) {
    GlobalWorkerOptions.workerPort ??= new PdfWorker();

    const task = getDocument({
        data: new Uint8Array(await file.arrayBuffer()),
        wasmUrl: new URL(DECODERS, import.meta.url).href,
    });
    const canvas = document.createElement('canvas');

    try {
        const pdf = await task.promise;

        for (let number = 1; number <= Math.min(limit, pdf.numPages); number++) {
            const page = await pdf.getPage(number);
            const size = page.getViewport({ scale: 1 });
            const viewport = page.getViewport({ scale: PAGE_EDGE / Math.max(size.width, size.height) });

            canvas.width = Math.max(1, Math.round(viewport.width));
            canvas.height = Math.max(1, Math.round(viewport.height));
            await page.render({ canvas, viewport }).promise;
            page.cleanup();

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', PAGE_QUALITY));
            if (!blob) throw new Error('The browser could not encode the page.');

            await onPage(blob, number, pdf.numPages);
        }

        return pdf.numPages;
    } finally {
        // Safari keeps the memory of a canvas until its size is zero.
        canvas.width = 0;
        canvas.height = 0;
        await task.destroy();
    }
}

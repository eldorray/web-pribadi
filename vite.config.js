import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

const pdfjs = dirname(createRequire(import.meta.url).resolve('pdfjs-dist/package.json'));
const pdfjsVersion = JSON.parse(readFileSync(join(pdfjs, 'package.json'), 'utf8')).version;

/**
 * PDF.js fetches its image decoders by fixed names, so they cannot be hashed
 * like other assets. The version is in the folder name instead, because
 * public/.htaccess lets browsers keep everything under /build for a year.
 */
function pdfjsDecoders() {
    return {
        name: 'pdfjs-decoders',
        apply: 'build',
        generateBundle() {
            if (this.environment && this.environment.name !== 'client') return;

            ['jbig2.wasm', 'openjpeg.wasm', 'qcms_bg.wasm', 'LICENSE_JBIG2', 'LICENSE_OPENJPEG', 'LICENSE_QCMS'].forEach((name) => {
                this.emitFile({
                    type: 'asset',
                    fileName: `pdfjs-${pdfjsVersion}/${name}`,
                    source: readFileSync(join(pdfjs, 'wasm', name)),
                });
            });
        },
    };
}

export default defineConfig({
    define: {
        __PDFJS_VERSION__: JSON.stringify(pdfjsVersion),
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
        pdfjsDecoders(),
    ],
    worker: {
        format: 'es',
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});

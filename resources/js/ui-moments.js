/**
 * UI Moments motion engine — shared across Portfolio, Chat AI, and Penilaian.
 *
 * Implements tactile physical micro-interactions inspired by ui-moments:
 *  - Pointer-tracking 1px edge + surface spotlight (rAF)
 *  - Elastic FLIP tab/nav underline marker (WAAPI 360ms stretch & rebound)
 *  - Ink Switch theme toggle (clip-path ink flood + knob squash-and-stretch)
 *  - Magnet Grid ambient hero dot field (rAF Euclidean pull)
 *  - Copy button vertical swap + SVG checkmark stroke draw
 *  - Paper plane launch on form/chat send (WAAPI)
 *  - Odometer digit roll on stats entering the viewport
 *  - Global Pause motion + prefers-reduced-motion respect
 */

const REDUCED_QUERY = '(prefers-reduced-motion: reduce)';

export function isMotionDisabled() {
    return (
        document.documentElement.dataset.motionPaused === 'true' ||
        window.matchMedia(REDUCED_QUERY).matches
    );
}

/* ── 1. Global Pause Motion Control ──────────────────────────────────────── */

function applyMotionPausedState(paused) {
    document.documentElement.dataset.motionPaused = paused ? 'true' : 'false';

    document.querySelectorAll('[data-motion-toggle]').forEach((btn) => {
        btn.setAttribute('aria-pressed', String(paused));
        btn.setAttribute('aria-label', paused ? 'Lanjutkan animasi' : 'Jeda animasi');
        const label = btn.querySelector('[data-motion-label]');
        if (label) label.textContent = paused ? 'Lanjutkan gerak' : 'Jeda gerak';
    });
}

function setupMotionToggle() {
    let paused = false;
    try {
        paused = localStorage.getItem('ui-motion-paused') === 'true';
    } catch (_) {}

    applyMotionPausedState(paused);

    document.querySelectorAll('[data-motion-toggle]').forEach((btn) => {
        if (btn.dataset.motionBound === '1') return;
        btn.dataset.motionBound = '1';

        btn.addEventListener('click', () => {
            const next = document.documentElement.dataset.motionPaused !== 'true';
            try {
                localStorage.setItem('ui-motion-paused', String(next));
            } catch (_) {}
            applyMotionPausedState(next);
        });
    });
}

/* ── 2. Ink Switch Theme Toggle (Clip-Path Ink Flood + Squash-Stretch) ───── */

function syncThemeControls(dark) {
    document.documentElement.classList.toggle('dark', dark);

    const schemeMeta = document.querySelector('meta[name="color-scheme"]');
    if (schemeMeta) schemeMeta.content = dark ? 'dark' : 'light';

    document.querySelectorAll('meta[name="theme-color"]').forEach((meta) => {
        if (!meta.media) meta.content = dark ? '#0b0b0c' : '#fafafa';
    });

    document.querySelectorAll('[data-ink-switch]').forEach((btn) => {
        btn.setAttribute('aria-checked', String(dark));
        btn.setAttribute('aria-pressed', String(dark));
        btn.setAttribute('aria-label', dark ? 'Gunakan tampilan terang' : 'Gunakan tampilan gelap');
        const label = btn.querySelector('.pf-theme__label');
        if (label) label.textContent = dark ? 'Tampilan terang' : 'Tampilan gelap';
    });
}

function animateInkSwitch(btn, dark) {
    if (isMotionDisabled()) return;

    const knob = btn.querySelector('.um-ink__knob');
    const fill = btn.querySelector('.um-ink__fill');
    const travel = Number(btn.dataset.inkTravel || 26);

    if (knob) {
        knob.animate(
            [
                { transform: `translateX(${dark ? 0 : travel}px) scale(1, 1)` },
                { transform: `translateX(${travel * 0.5}px) scale(1.28, .84)`, offset: 0.34 },
                { transform: `translateX(${dark ? travel + 1 : -1}px) scale(.94, 1.06)`, offset: 0.72 },
                { transform: `translateX(${dark ? travel : 0}px) scale(1, 1)` },
            ],
            { duration: 520, easing: 'cubic-bezier(.3, .7, .4, 1)' }
        );
    }

    if (fill) {
        fill.animate(
            dark
                ? [
                      { clipPath: 'circle(0px at 15px 50%)' },
                      { clipPath: 'circle(14px at 15px 50%)', offset: 0.18 },
                      { clipPath: 'circle(72px at 15px 50%)' },
                  ]
                : [
                      { clipPath: 'circle(72px at 15px 50%)' },
                      { clipPath: 'circle(0px at 15px 50%)' },
                  ],
            {
                duration: dark ? 640 : 440,
                easing: dark ? 'cubic-bezier(.2, .75, .25, 1)' : 'cubic-bezier(.5, 0, .3, 1)',
            }
        );
    }
}

function setupInkSwitches() {
    const dark = document.documentElement.classList.contains('dark');
    syncThemeControls(dark);

    document.querySelectorAll('[data-ink-switch]').forEach((btn) => {
        if (btn.dataset.inkBound === '1') return;
        btn.dataset.inkBound = '1';

        btn.addEventListener('click', () => {
            const nextDark = !document.documentElement.classList.contains('dark');
            try {
                localStorage.setItem('color-scheme', nextDark ? 'dark' : 'light');
            } catch (_) {}
            syncThemeControls(nextDark);
            animateInkSwitch(btn, nextDark);
        });
    });
}

/* ── 3. Pointer-Tracking Card Spotlight + 1px Border Edge Glow ───────────── */

function setupSpotlights(root = document) {
    if (!window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;

    root.querySelectorAll('[data-spotlight]').forEach((card) => {
        if (card.dataset.spotlightBound === '1') return;
        card.dataset.spotlightBound = '1';

        let raf = 0;
        let lastX = 0;
        let lastY = 0;

        card.addEventListener('pointermove', (event) => {
            if (isMotionDisabled()) {
                card.classList.remove('is-lit');
                return;
            }
            lastX = event.clientX;
            lastY = event.clientY;
            if (raf) return;

            raf = requestAnimationFrame(() => {
                raf = 0;
                const rect = card.getBoundingClientRect();
                card.style.setProperty('--light-x', `${lastX - rect.left}px`);
                card.style.setProperty('--light-y', `${lastY - rect.top}px`);
                card.classList.add('is-lit');
            });
        });

        card.addEventListener('pointerleave', () => {
            if (raf) {
                cancelAnimationFrame(raf);
                raf = 0;
            }
            card.classList.remove('is-lit');
        });
    });
}

/* ── 4. Elastic FLIP Category & Navigation Marker (WAAPI 360ms) ──────────── */

function findActiveTab(container) {
    return (
        container.querySelector('.is-active') ||
        container.querySelector('[aria-current="page"]') ||
        container.querySelector('[aria-current="true"]') ||
        container.querySelector('[aria-pressed="true"]')
    );
}

function positionMarker(container, animateFrom = null) {
    const active = findActiveTab(container);
    let marker = container.querySelector(':scope > .um-marker');

    if (!active) {
        if (marker) marker.style.opacity = '0';
        return;
    }

    if (!marker) {
        marker = document.createElement('span');
        marker.className = 'um-marker';
        marker.setAttribute('aria-hidden', 'true');
        container.appendChild(marker);
    }

    const containerRect = container.getBoundingClientRect();
    const activeRect = active.getBoundingClientRect();
    if (activeRect.width === 0) return;

    const left = activeRect.left - containerRect.left + container.scrollLeft;
    const width = activeRect.width;

    marker.style.opacity = '1';
    marker.style.left = `${left}px`;
    marker.style.width = `${width}px`;

    if (animateFrom && !isMotionDisabled() && Math.abs(animateFrom.left - left) > 1) {
        const dx = animateFrom.left - left;
        const scaleRatio = animateFrom.width / width;
        marker.style.transformOrigin = dx < 0 ? 'right center' : 'left center';

        marker.getAnimations().forEach((a) => a.cancel());
        marker.animate(
            [
                { transform: `translateX(${dx}px) scaleX(${scaleRatio})` },
                { transform: 'translateX(0px) scaleX(1.24)', offset: 0.61 },
                { transform: 'translateX(0px) scaleX(0.94)', offset: 0.83 },
                { transform: 'none' },
            ],
            {
                duration: 360,
                easing: 'cubic-bezier(.21, .65, .31, 1)',
            }
        );
    }

    return { left, width };
}

function setupFlipMarkers(root = document) {
    root.querySelectorAll('[data-flip-tabs]').forEach((container) => {
        const key = container.dataset.flipTabs || 'tabs';
        const storageKey = `um-flip:${key}`;

        // Cross-page FLIP: animate from the tab rect saved just before navigation.
        let previous = null;
        try {
            const saved = sessionStorage.getItem(storageKey);
            if (saved) {
                const parsed = JSON.parse(saved);
                if (Date.now() - parsed.ts < 3000) previous = parsed;
                sessionStorage.removeItem(storageKey);
            }
        } catch (_) {}

        requestAnimationFrame(() => {
            const current = positionMarker(container, previous);
            if (current) container._umRect = current;
        });

        if (container.dataset.flipBound === '1') return;
        container.dataset.flipBound = '1';

        container.addEventListener('click', (event) => {
            const target = event.target.closest('a, button');
            if (!target || !container.contains(target)) return;

            const active = findActiveTab(container);
            const containerRect = container.getBoundingClientRect();
            const sourceRect = (active ?? target).getBoundingClientRect();
            const snapshot = {
                left: sourceRect.left - containerRect.left + container.scrollLeft,
                width: sourceRect.width,
                ts: Date.now(),
            };

            if (target.tagName === 'A') {
                try {
                    sessionStorage.setItem(storageKey, JSON.stringify(snapshot));
                } catch (_) {}
            } else {
                // Livewire / client-side tab button: animate after DOM updates.
                container._umRect = snapshot;
                requestAnimationFrame(() => {
                    const next = positionMarker(container, snapshot);
                    if (next) container._umRect = next;
                });
            }
        });

        // Watch class/aria updates from Livewire morphs (e.g. chat-mode-switch).
        const observer = new MutationObserver(() => {
            const next = positionMarker(container, container._umRect ?? null);
            if (next) container._umRect = next;
        });
        observer.observe(container, {
            subtree: true,
            attributes: true,
            attributeFilter: ['class', 'aria-pressed', 'aria-current'],
        });
    });

    if (!window.__umFlipResizeBound) {
        window.__umFlipResizeBound = true;
        window.addEventListener('resize', () => {
            document.querySelectorAll('[data-flip-tabs]').forEach((container) => {
                const current = positionMarker(container, null);
                if (current) container._umRect = current;
            });
        });
    }
}

/* ── 5. Magnet Grid (Hero subtle ambient dot field) ──────────────────────── */

function setupMagnetGrids(root = document) {
    root.querySelectorAll('[data-magnet-grid]').forEach((grid) => {
        if (grid.dataset.magnetBound === '1') return;
        grid.dataset.magnetBound = '1';

        const count = Number(grid.dataset.magnetCount || 36);
        const dots = [];
        grid.innerHTML = '';

        for (let i = 0; i < count; i++) {
            const dot = document.createElement('span');
            dot.className = 'pf-magnet__dot';
            grid.appendChild(dot);
            dots.push(dot);
        }

        if (!window.matchMedia('(hover: hover) and (pointer: fine)').matches) return;

        let raf = 0;
        let pointerX = 0;
        let pointerY = 0;

        const update = () => {
            raf = 0;
            if (isMotionDisabled()) return;

            for (const dot of dots) {
                const rect = dot.getBoundingClientRect();
                const dx = pointerX - (rect.left + rect.width / 2);
                const dy = pointerY - (rect.top + rect.height / 2);
                const dist = Math.hypot(dx, dy);
                const pull = Math.max(0, 1 - dist / 88);

                if (pull > 0) {
                    const inv = 1 / (dist || 1);
                    dot.style.setProperty('--mx', `${(dx * inv * pull * 10).toFixed(2)}px`);
                    dot.style.setProperty('--my', `${(dy * inv * pull * 10).toFixed(2)}px`);
                    dot.style.setProperty('--ms', (1 + pull * 1.45).toFixed(3));
                    dot.style.opacity = (0.24 + pull * 0.76).toFixed(2);
                } else {
                    dot.style.setProperty('--mx', '0px');
                    dot.style.setProperty('--my', '0px');
                    dot.style.setProperty('--ms', '1');
                    dot.style.opacity = '0.24';
                }
            }
        };

        grid.addEventListener('pointermove', (event) => {
            if (isMotionDisabled()) return;
            pointerX = event.clientX;
            pointerY = event.clientY;
            if (!raf) raf = requestAnimationFrame(update);
        });

        grid.addEventListener('pointerleave', () => {
            if (raf) {
                cancelAnimationFrame(raf);
                raf = 0;
            }
            for (const dot of dots) {
                dot.style.setProperty('--mx', '0px');
                dot.style.setProperty('--my', '0px');
                dot.style.setProperty('--ms', '1');
                dot.style.opacity = '0.24';
            }
        });
    });
}

/* ── 6. Copy Button (Vertical Swap + Checkmark Stroke Draw) ──────────────── */

function setupCopyControls(root = document) {
    root.querySelectorAll('[data-copy-text]').forEach((btn) => {
        if (btn.dataset.copyBound === '1') return;
        btn.dataset.copyBound = '1';

        let resetTimer = 0;

        btn.addEventListener('click', async () => {
            const value = btn.dataset.copyText || '';
            try {
                await navigator.clipboard.writeText(value);
            } catch (_) {
                // Fallback for non-HTTPS local preview
                const helper = document.createElement('textarea');
                helper.value = value;
                helper.style.position = 'fixed';
                helper.style.opacity = '0';
                document.body.appendChild(helper);
                helper.select();
                try {
                    document.execCommand('copy');
                } catch (__) {}
                helper.remove();
            }

            btn.classList.add('is-copied');
            clearTimeout(resetTimer);
            resetTimer = window.setTimeout(() => {
                btn.classList.remove('is-copied');
            }, 1600);
        });
    });
}

/* ── 7. Paper Plane Launch (WAAPI) ───────────────────────────────────────── */

export function launchPlaneIcon(element) {
    if (!element || isMotionDisabled()) return;

    element.getAnimations().forEach((a) => a.cancel());
    element.animate(
        [
            { transform: 'translate(0, 0) rotate(0deg) scale(1)', opacity: 1 },
            { transform: 'translate(-4px, 3px) rotate(10deg) scale(.95)', opacity: 1, offset: 0.22 },
            { transform: 'translate(38px, -26px) rotate(-14deg) scale(.5)', opacity: 0, offset: 0.65 },
            { transform: 'translate(-26px, 12px) rotate(0deg) scale(.7)', opacity: 0, offset: 0.66 },
            { transform: 'translate(0, 0) rotate(0deg) scale(1)', opacity: 1 },
        ],
        { duration: 760, easing: 'cubic-bezier(.25, .8, .3, 1.1)' }
    );
}

function setupPlaneButtons(root = document) {
    root.querySelectorAll('[data-plane-btn]').forEach((btn) => {
        if (btn.dataset.planeBound === '1') return;
        btn.dataset.planeBound = '1';

        btn.addEventListener('click', () => {
            const icon = btn.querySelector('svg');
            launchPlaneIcon(icon);
        });
    });
}

/* ── 8. Odometer Stat Roll (Scroll-into-view digit reel) ─────────────────── */

function setupOdometers(root = document) {
    if (isMotionDisabled() || !('IntersectionObserver' in window)) return;

    const elements = Array.from(root.querySelectorAll('[data-odometer]')).filter(
        (el) => el.dataset.odometerBound !== '1'
    );
    if (elements.length === 0) return;

    const observer = new IntersectionObserver(
        (entries) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) return;
                observer.unobserve(entry.target);

                const el = entry.target;
                const raw = el.textContent.trim();
                if (!/\d/.test(raw) || isMotionDisabled()) return;

                el.setAttribute('aria-label', raw);
                const fragment = document.createDocumentFragment();
                const reels = [];

                for (const ch of raw) {
                    if (/\d/.test(ch)) {
                        const col = document.createElement('span');
                        col.className = 'um-odo__col';
                        col.setAttribute('aria-hidden', 'true');

                        const reel = document.createElement('span');
                        reel.className = 'um-odo__reel';
                        for (let d = 0; d <= 9; d++) {
                            const span = document.createElement('span');
                            span.textContent = String(d);
                            reel.appendChild(span);
                        }
                        col.appendChild(reel);
                        fragment.appendChild(col);
                        reels.push({ reel, target: Number(ch) });
                    } else {
                        const span = document.createElement('span');
                        span.setAttribute('aria-hidden', 'true');
                        span.textContent = ch;
                        fragment.appendChild(span);
                    }
                }

                el.textContent = '';
                el.appendChild(fragment);

                reels.forEach(({ reel, target }, idx) => {
                    reel.animate(
                        [{ transform: 'translateY(0em)' }, { transform: `translateY(-${target}em)` }],
                        {
                            duration: 560 + idx * 90,
                            easing: 'cubic-bezier(.25, 1.35, .45, 1)',
                            fill: 'forwards',
                        }
                    );
                });
            });
        },
        { threshold: 0.35 }
    );

    elements.forEach((el) => {
        el.dataset.odometerBound = '1';
        observer.observe(el);
    });
}

/* ── Boot ────────────────────────────────────────────────────────────────── */

export function initUiMoments(root = document) {
    setupMotionToggle();
    setupInkSwitches();
    setupSpotlights(root);
    setupFlipMarkers(root);
    setupMagnetGrids(root);
    setupCopyControls(root);
    setupPlaneButtons(root);
    setupOdometers(root);
}

document.addEventListener('DOMContentLoaded', () => initUiMoments(document));
document.addEventListener('livewire:navigated', () => initUiMoments(document));

import './chat';
import './grading';
import './ui-moments';

/**
 * Trigger blur-reveal on elements that scroll into view.
 * (top of page items get auto-revealed by their inline delay class.)
 */
function setupScrollReveal() {
    const els = document.querySelectorAll('[data-reveal]');
    if (els.length === 0) return;

    if (!('IntersectionObserver' in window)) {
        els.forEach((el) => el.classList.add('animate-reveal'));
        return;
    }

    const io = new IntersectionObserver(
        (entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('animate-reveal');
                    io.unobserve(entry.target);
                }
            });
        },
        { threshold: 0.1, rootMargin: '0px 0px -40px 0px' }
    );

    els.forEach((el) => io.observe(el));
}

document.addEventListener('DOMContentLoaded', setupScrollReveal);
document.addEventListener('livewire:navigated', setupScrollReveal);

// Home headline: type through the phrases in data-typed, one after another.
// Skipped for a single phrase and for visitors who prefer reduced motion.
function setupTyped() {
    const el = document.querySelector('[data-typed]');
    if (!el || el.dataset.typedReady) return;

    const phrases = JSON.parse(el.dataset.typed);
    if (phrases.length < 2 || matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    el.dataset.typedReady = '1';
    const text = el.querySelector('[data-typed-text]');
    let index = 0;
    let length = phrases[0].length;
    let deleting = true;

    const tick = () => {
        if (!el.isConnected) return;
        if (document.documentElement.dataset.motionPaused === 'true') {
            setTimeout(tick, 600);
            return;
        }

        let delay = deleting ? 35 : 70;
        if (deleting && length === 0) {
            deleting = false;
            index = (index + 1) % phrases.length;
            delay = 350;
        } else {
            length += deleting ? -1 : 1;
            if (!deleting && length === phrases[index].length) {
                deleting = true;
                delay = 2200;
            }
        }

        text.textContent = phrases[index].slice(0, length);
        setTimeout(tick, delay);
    };

    setTimeout(tick, 2200);
}

document.addEventListener('DOMContentLoaded', setupTyped);
document.addEventListener('livewire:navigated', setupTyped);

// Keep unavailable project previews quiet instead of showing a broken image.
function setupProjectImages() {
    document.querySelectorAll('[data-project-image]').forEach((image) => {
        const showPlaceholder = () => { image.hidden = true; };
        image.addEventListener('error', showPlaceholder, { once: true });
        if (image.complete && image.naturalWidth === 0) showPlaceholder();
    });
}

document.addEventListener('DOMContentLoaded', setupProjectImages);
document.addEventListener('livewire:navigated', setupProjectImages);

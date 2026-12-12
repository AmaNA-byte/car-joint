// Interface motion for the shop, using Motion (motion.dev, the engine behind Framer Motion).
//  - Hero text settles in on load
//  - Sections and cards fade up as they scroll into view (cards in a row follow each other)
//  - Buttons and tiles give a small spring when pressed
//  - The top bar turns into frosted glass with a shadow once the page scrolls
// Skipped for visitors who ask their device for reduced motion. Content can never stay
// hidden: every reveal is forced to its end state shortly after it should have finished.
(function () {
    var nav = document.querySelector('.topnav');
    function onScroll() { if (nav) nav.classList.toggle('is-scrolled', window.scrollY > 8); }
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });

    var M = window.Motion;
    var root = document.documentElement;
    if (!M || !root.classList.contains('js-motion') || !('IntersectionObserver' in window)) {
        root.classList.remove('js-motion');
        return;
    }
    window.CJ_MOTION = true;

    var ease = [0.22, 1, 0.36, 1];   // soft "ease out", close to Apple's motion curves

    // Show an element in its final state (also used as the safety net)
    function settle(el) { el.style.opacity = '1'; el.style.transform = ''; el.setAttribute('data-shown', ''); }

    // Animate, then make sure the end state sticks even if a frame was missed
    function reveal(el, frames, opts, totalMs) {
        if (el.hasAttribute('data-shown')) return;
        el.setAttribute('data-shown', '');
        try { M.animate(el, frames, opts); } catch (e) { /* fall through to settle */ }
        setTimeout(function () { settle(el); }, totalMs);
    }

    // 1. Hero
    Array.prototype.forEach.call(document.querySelectorAll('.hero-apple .hero-inner > *'), function (el, i) {
        reveal(el, { opacity: [0, 1], y: [28, 0] }, { delay: 0.1 + i * 0.09, duration: 0.9, ease: ease }, 1400 + i * 90);
    });

    // 2. Blocks and grid cards: start when they scroll into view
    var blocks = '.home-section > .section-head, .finder-promo, .page-title, .page-subtitle, .content-inner > .card, '
               + '.buy-box, .gallery, .key-facts, .shop-results > .section-head, .filter-panel, .empty-state';
    var grids = '.product-grid, .type-tiles, .model-rail, .why-grid, .steps';

    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (!en.isIntersecting) return;
            var el = en.target;
            io.unobserve(el);
            if (el.hasAttribute('data-reveal-item')) {
                var i = parseInt(el.getAttribute('data-i'), 10) || 0;
                reveal(el, { opacity: [0, 1], y: [32, 0], scale: [0.97, 1] },
                       { delay: i * 0.07, type: 'spring', stiffness: 260, damping: 30, mass: 0.9 }, 1300 + i * 70);
            } else {
                reveal(el, { opacity: [0, 1], y: [24, 0] }, { duration: 0.7, ease: ease }, 1000);
            }
        });
    }, { rootMargin: '0px 0px -6% 0px' });

    document.querySelectorAll(blocks).forEach(function (el) { el.setAttribute('data-reveal', ''); io.observe(el); });
    document.querySelectorAll(grids).forEach(function (g) {
        Array.prototype.forEach.call(g.children, function (card, i) {
            card.setAttribute('data-reveal-item', '');
            card.setAttribute('data-i', i % 4);
            io.observe(card);
        });
    });

    // 3. A small spring "press" on buttons and tiles
    document.addEventListener('pointerdown', function (e) {
        var t = e.target.closest('.btn, .hero-chip, .why-card, .type-tile');
        if (!t || t.disabled) return;
        M.animate(t, { scale: 0.97 }, { type: 'spring', stiffness: 600, damping: 30 });
        var up = function () {
            M.animate(t, { scale: 1 }, { type: 'spring', stiffness: 500, damping: 18 });
            window.removeEventListener('pointerup', up);
            window.removeEventListener('pointercancel', up);
        };
        window.addEventListener('pointerup', up);
        window.addEventListener('pointercancel', up);
    });
})();

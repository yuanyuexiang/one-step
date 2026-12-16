// Inline before the nav is parsed so the first layout already has the mobile header.
(() => {
    const toggle = document.querySelector('.nav-toggle');
    if (!toggle) return;
    const header = toggle.closest('header');
    function setOpen(open) {
        header.toggleAttribute('data-nav-open', open);
        toggle.setAttribute('aria-expanded', String(open));
    }
    toggle.addEventListener('click', () => setOpen(!header.hasAttribute('data-nav-open')));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && header.hasAttribute('data-nav-open')) {
            setOpen(false);
            toggle.focus();
        }
    });
    window.matchMedia('(max-width: 600px)').addEventListener('change', () => setOpen(false));
    document.documentElement.classList.add('nav-ready');
})();

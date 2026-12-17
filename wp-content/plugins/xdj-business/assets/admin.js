(() => {
    function setupReport() {
        const buttons = document.querySelectorAll('.xdj-views-switch button');
        buttons.forEach(button => button.addEventListener('click', () => {
            for (const option of buttons) {
                option.setAttribute('aria-pressed', String(option === button));
                document.getElementById(option.getAttribute('aria-controls')).hidden = option !== button;
            }
        }));
        const help = document.querySelector('.xdj-report-help');
        if (!help) return;
        document.addEventListener('click', event => {
            if (!help.contains(event.target)) help.open = false;
        });
        document.addEventListener('keydown', event => {
            if (help.open && event.key === 'Escape') {
                help.open = false;
                help.querySelector('summary').focus();
            }
        });
    }

    jQuery(() => {
        setupReport();
        // Fall back to the built-in account icon when the remote avatar is unavailable.
        const account = document.getElementById('wp-admin-bar-my-account');
        const avatar = account?.querySelector(':scope > a img.avatar');
        if (avatar) {
            const fallback = () => {
                account.classList.remove('with-avatar');
                account.querySelectorAll('img.avatar').forEach(image => image.remove());
            };
            if (avatar.complete && !avatar.naturalWidth) fallback();
            else avatar.addEventListener('error', fallback, {once: true});
        }
    });
})();

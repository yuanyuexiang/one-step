/* Enhance only the menu items that WordPress rendered for the signed-in user. */
(() => {
    function icon(name) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        const use = document.createElementNS(svg.namespaceURI, 'use');
        svg.classList.add('xdj-icon');
        svg.setAttribute('aria-hidden', 'true');
        use.setAttribute('href', '#xdj-icon-' + name);
        svg.append(use);
        return svg;
    }

    function groupMenu(menu) {
        const labels = {operations: '日常运营', catalog: '产品与服务', content: '内容管理', system: '系统维护'};
        const items = Array.from(menu.querySelectorAll(':scope > li.menu-top'));
        for (const item of items) {
            const glyph = Array.from(item.classList).find(name => name.startsWith('xdj-glyph-'));
            const image = item.querySelector('.wp-menu-image');
            if (glyph && image) {
                image.replaceChildren(icon(glyph.slice('xdj-glyph-'.length)));
                image.classList.add('xdj-menu-icon');
            }
        }
        for (const [key, label] of Object.entries(labels)) {
            const group = items.filter(item => item.classList.contains('xdj-nav-' + key));
            if (!group.length) continue;
            const heading = document.createElement('li');
            heading.className = 'xdj-nav-heading';
            group[0].before(heading);
            if (key !== 'system') {
                heading.textContent = label;
                continue;
            }
            const button = document.createElement('button');
            button.type = 'button';
            button.title = label;
            button.setAttribute('aria-label', label);
            button.setAttribute('aria-controls', group.map(item => item.id).join(' '));
            const title = document.createElement('span');
            title.textContent = label;
            button.append(icon('sliders'), title);
            heading.append(button);
            const expand = open => {
                button.setAttribute('aria-expanded', String(open));
                group.forEach(item => { item.hidden = !open; });
            };
            expand(group.some(item => item.matches('.current, .wp-has-current-submenu')));
            button.addEventListener('click', () => {
                const open = button.getAttribute('aria-expanded') !== 'true';
                expand(open);
                if (open) group[group.length - 1].scrollIntoView({block: 'nearest'});
            });
        }
    }

    function setupNavigation(menu) {
        groupMenu(menu);
        const collapse = document.querySelector('#collapse-button .collapse-button-icon');
        if (collapse) collapse.append(icon('fold'));
        const links = Array.from(menu.querySelectorAll(':scope > li.wp-has-submenu > a.menu-top'));
        const body = document.body;
        const mobile = window.matchMedia('(max-width: 782px)');
        const tablet = window.matchMedia('(max-width: 960px)');
        let active = links.find(link => link.classList.contains('wp-has-current-submenu'));

        // Preserve native fly-outs when WordPress folds the menu to icons.
        function syncMenu() {
            const compact = !mobile.matches && (body.classList.contains('folded') ||
                (tablet.matches && body.classList.contains('auto-fold')));
            body.classList.toggle('xdj-compact', compact);
            for (const link of links) {
                if (compact) {
                    link.removeAttribute('aria-expanded');
                    link.removeAttribute('role');
                } else {
                    link.removeAttribute('aria-haspopup');
                    link.setAttribute('role', 'button');
                    link.setAttribute('aria-expanded', String(active === link));
                }
            }
        }

        links.forEach((link, index) => {
            const sub = link.nextElementSibling;
            if (!sub.id) sub.id = 'xdj-submenu-' + index;
            link.setAttribute('aria-controls', sub.id);
            // Catch the parent action before core's delegated mobile menu handler.
            link.addEventListener('click', event => {
                if (body.classList.contains('xdj-compact') || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                event.stopPropagation();
                active = active === link ? null : link;
                syncMenu();
                if (active) {
                    link.scrollIntoView({block: 'nearest'});
                    if (sub.offsetHeight + link.offsetHeight < menu.clientHeight - 60) {
                        sub.scrollIntoView({block: 'nearest'});
                    }
                }
            }, true);
            link.addEventListener('keydown', event => {
                if (event.key === ' ' && link.getAttribute('role') === 'button') {
                    event.preventDefault();
                    link.click();
                }
            });
        });
        syncMenu();
        body.classList.add('xdj-nav-ready');
        mobile.addEventListener('change', syncMenu);
        tablet.addEventListener('change', syncMenu);
        const current = menu.querySelector('li.menu-top.current, li.menu-top.wp-has-current-submenu');
        if (current && !body.classList.contains('xdj-compact')) {
            (current.querySelector('li.current') || current).scrollIntoView({block: 'nearest'});
        }
        return syncMenu;
    }

    // A streamed response may expose part of the menu before WordPress finishes it.
    let syncMenu;
    function initialize() {
        document.documentElement.classList.remove('xdj-nav-pending');
        const menu = document.getElementById('adminmenu');
        if (menu && !syncMenu) syncMenu = setupNavigation(menu);
    }
    document.documentElement.classList.add('xdj-nav-pending');
    document.addEventListener('xdj-admin-menu', initialize, {once: true});
    document.addEventListener('DOMContentLoaded', () => {
        // Fall back if the inline signal was blocked. Core binds its menu events in the footer.
        if (!syncMenu) initialize();
        if (!syncMenu || !window.jQuery) return;
        jQuery(() => {
            jQuery(document).on('wp-collapse-menu wp-menu-state-set', syncMenu);
            syncMenu();
        });
    }, {once: true});
})();

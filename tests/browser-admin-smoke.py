"""Check the WordPress sidebar and report with a local test administrator and Playwright."""
import os
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright

base = os.environ.get('SITE_TEST_URL', 'http://localhost:8080').rstrip('/')
if urlsplit(base).hostname not in ('localhost', '127.0.0.1'):
    raise RuntimeError('Local WordPress only')
report = base + '/wp-admin/admin.php?page=xdj-metrics'


def check_width(page):
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), page.viewport_size


def read_count(value):
    return int(''.join(c for c in value if c.isdigit()))


def check_menu_navigation(page, target, width):
    page.click(target + ' > a')
    page.wait_for_load_state('load')
    expect(page.locator(target + '.current, ' + target + '.wp-has-current-submenu')).to_be_visible()
    frames = page.evaluate('window.menuFrames')
    assert frames and all(frame == [width, width, 4, True, 0] for frame in frames), (target, frames)


def check_product_list(page):
    assert page.goto(base + '/wp-admin/edit.php?post_type=product').status == 200
    for width in (1470, 1024, 783, 390, 320):
        page.set_viewport_size({'width': width, 'height': 844})
        check_width(page)
        if width > 782:
            headers = page.locator('.wp-list-table thead th[id^="language_"]:visible')
            sizes = headers.evaluate_all('''cells => cells.map(cell => [
                cell.id, cell.offsetHeight, cell.clientWidth, cell.scrollWidth
            ])''')
            assert sizes and all(h <= 50 and w >= scroll for _, h, w, scroll in sizes), (width, sizes)
            assert page.locator('.wp-list-table thead .xdj-lang[data-code$="中"]:visible').count() >= 1
        else:
            row = page.locator('#the-list tr').first
            row.locator('.toggle-row').click()
            expect(row.locator('td[class*="column-language_"]:visible').first).to_be_visible()
            check_width(page)
            row.locator('.toggle-row').click()


with sync_playwright() as playwright:
    browser = playwright.chromium.launch()
    page = browser.new_page(viewport={'width': 1470, 'height': 840})
    page.set_default_timeout(7000)
    page.route('**/*', lambda route: route.continue_()
               if urlsplit(route.request.url).netloc == urlsplit(base).netloc else route.abort())
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.goto(base + '/wp-login.php')
    page.fill('#user_login', os.environ['XDJ_TEST_ADMIN'])
    page.fill('#user_pass', os.environ['XDJ_TEST_PASSWORD'])
    page.click('#wp-submit')
    page.wait_for_url(base + '/wp-admin/**')

    for days in (1, 30, 90, 7):
        assert page.goto(report + '&days=' + str(days)).status == 200
        page.wait_for_selector('.xdj-nav-ready')
        check_width(page)
        assert str(days) in page.inner_text('.xdj-period [aria-current]')
        stats = [read_count(v) for v in page.locator('.xdj-summary strong').all_text_contents()]
        details = [read_count(v) for v in page.locator('.xdj-interactions strong').all_text_contents()]
        assert len(stats) == 4 and len(details) == 5 and sum(details[:3]) == stats[1]
        if stats[0]:
            values = page.locator('.xdj-bars strong').all_text_contents()
            assert len(values) == (days if days <= 7 else 6)
            assert sum(map(read_count, values)) == stats[0]
            page.click('button[aria-controls="xdj-view-table"]')
            assert page.is_visible('#xdj-view-table') and not page.is_visible('#xdj-bars')
            assert page.locator('#xdj-view-table tbody td:last-child').all_text_contents() == values
            page.click('button[aria-controls="xdj-bars"]')
            assert page.is_visible('#xdj-bars')
        else:
            assert page.is_visible('.xdj-trend .xdj-empty')
    page.click('.xdj-report-help summary')
    assert page.is_visible('.xdj-report-help p')
    page.keyboard.press('Escape')
    assert not page.is_visible('.xdj-report-help p')

    assert page.locator('#adminmenu .xdj-nav-heading').all_text_contents() == [
        '日常运营', '产品与服务', '内容管理', '系统维护']
    assert page.locator('#adminmenu a[href*="page=xdj-inquiries"]').count() == 1
    assert page.is_visible('#toplevel_page_xdj-metrics.current > a')
    fold = page.locator('#collapse-button')
    was_folded = page.locator('body.xdj-compact').count() > 0
    if was_folded:
        fold.click()
    try:
        # Check visible frames during parsing and sample before deferred jQuery ready handlers.
        page.add_init_script("""(() => {
            const frames = window.menuFrames = [];
            function sample() {
                const menu = document.getElementById('adminmenu');
                const content = document.getElementById('wpcontent');
                if (!menu || getComputedStyle(menu).visibility !== 'visible') return;
                const icon = menu.querySelector('#menu-dashboard .xdj-icon');
                frames.push([menu.offsetWidth, content?.getBoundingClientRect().left,
                    menu.querySelectorAll('.xdj-nav-heading').length, !!icon?.getBBox().width,
                    menu.querySelector('#menu-settings')?.offsetHeight]);
            }
            document.addEventListener('DOMContentLoaded', sample, {once: true});
            requestAnimationFrame(function tick() {
                sample();
                if (document.readyState !== 'complete') requestAnimationFrame(tick);
            });
        })();""")
        check_menu_navigation(page, '#toplevel_page_xdj-inquiries', 220)
        check_menu_navigation(page, '#menu-dashboard', 220)
        check_menu_navigation(page, '#toplevel_page_xdj-metrics', 220)
        page.press('#menu-posts-product > a', 'Space')
        assert page.is_visible('#menu-posts-product .wp-submenu')
        page.click('#menu-pages > a')
        assert page.is_visible('#menu-pages .wp-submenu')
        assert not page.is_visible('#menu-posts-product .wp-submenu')
        assert not page.is_visible('#menu-settings')
        page.click('.xdj-nav-heading button')
        assert page.is_visible('#menu-settings')
        page.click('.xdj-nav-heading button')
        fold.click()
        assert page.locator('#adminmenu').bounding_box()['width'] == 66
        check_menu_navigation(page, '#toplevel_page_xdj-inquiries', 66)
        page.hover('#menu-posts-product > a')
        expect(page.locator('#menu-posts-product .wp-submenu')).to_be_in_viewport()
    finally:
        if bool(page.locator('body.xdj-compact').count()) != was_folded:
            fold.click()

    for width in (768, 390, 320):
        page.set_viewport_size({'width': width, 'height': 844})
        page.click('#wp-admin-bar-menu-toggle a')
        page.wait_for_selector('#adminmenuwrap')
        check_width(page)
        icon = page.locator('#menu-posts-product .wp-menu-image').bounding_box()
        name = page.locator('#menu-posts-product .wp-menu-name').bounding_box()
        assert icon['x'] + icon['width'] <= name['x']
        page.click('#menu-posts-product > a')
        assert page.is_visible('#menu-posts-product .wp-submenu')
        page.click('#menu-posts-product > a')
        page.keyboard.press('Escape')
        page.wait_for_selector('#adminmenuwrap', state='hidden')
        check_width(page)
    check_product_list(page)
    assert not errors, errors
    browser.close()
print('Local WordPress menu, metrics, product list and mobile checks passed.')

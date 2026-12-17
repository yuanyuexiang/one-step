"""Check public WordPress login layouts locally without credentials or email requests."""
import os
from urllib.parse import urlencode, urlsplit

from playwright.sync_api import sync_playwright


base = os.environ.get('SITE_TEST_URL', 'http://localhost:8080').rstrip('/')
if urlsplit(base).hostname not in ('localhost', '127.0.0.1'):
    raise RuntimeError('Local WordPress only')
login = base + '/wp-login.php'
redirect = base + '/wp-admin/admin.php?page=xdj-metrics'


def width_check(page):
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), page.viewport_size


def check_layout(page, width):
    page.set_viewport_size({'width': width, 'height': 768})
    width_check(page)
    logo = page.locator('.xdj-login-logo img').bounding_box()
    form = page.locator('#login').bounding_box()
    brand = page.locator('.xdj-login-brand').bounding_box()
    if width > 800:
        assert abs(brand['width'] - width * .45) < 1
        assert form['x'] > brand['width'] and form['width'] <= 380
    else:
        assert form['y'] >= brand['height'] and not page.is_visible('.xdj-login-art')
    if page.is_visible('#language-switcher'):
        switcher = page.locator('#language-switcher').bounding_box()
        assert (logo['x'] + logo['width'] <= switcher['x'] or
                logo['y'] + logo['height'] <= switcher['y']), width
    field = page.locator('#user_login').bounding_box()
    button = page.locator('#wp-submit').bounding_box()
    assert field['height'] >= 46 and abs(button['width'] - field['width']) < 1


with sync_playwright() as playwright:
    browser = playwright.chromium.launch()
    errors = []
    for scripts in (True, False):
        page = browser.new_page(java_script_enabled=scripts)
        page.set_default_timeout(5000)
        page.route('**/*', lambda r: r.continue_()
                   if urlsplit(r.request.url).netloc == urlsplit(base).netloc else r.abort())
        page.on('pageerror', lambda error: errors.append(str(error)))
        assert page.goto(login + '?' + urlencode({'redirect_to': redirect})).status == 200
        assert page.locator('.xdj-login-logo img').evaluate('img => img.naturalWidth > 0')
        assert page.get_attribute('#loginform', 'method') == 'post'
        assert page.get_attribute('#user_pass', 'autocomplete') == 'current-password'
        if scripts:
            page.click('.wp-hide-pw')
            assert page.get_attribute('#user_pass', 'type') == 'text'
            page.click('.wp-hide-pw')
            assert page.get_attribute('#user_pass', 'type') == 'password'
            assert page.is_visible('.forgetmenot .wp-login-lost-password')
        for width in (1440, 1024, 801, 768, 390, 320):
            check_layout(page, width)
        if page.is_visible('#language-switcher-locales'):
            for locale in ('en_US', 'zh_CN'):
                select = page.locator('#language-switcher-locales')
                if not select.locator(f'option[value="{locale}"]').count() or select.input_value() == locale:
                    continue
                with page.expect_navigation():
                    select.select_option(locale)
                    if not scripts:
                        page.click('#language-switcher input[type="submit"]')
                assert select.input_value() == locale
                assert page.get_attribute('#loginform input[name="redirect_to"]', 'value') == redirect
                check_layout(page, 320)
        page.click('.wp-login-lost-password')
        page.wait_for_selector('#lostpasswordform')
        check_layout(page, 390)
        page.goto(login + '?action=lostpassword&error=invalidkey')
        assert page.is_visible('#login_error')
        check_layout(page, 320)
        page.goto(login + '?interim-login=1')
        assert page.is_visible('#loginform') and not page.is_visible('.xdj-login-brand')
        assert not page.is_visible('.wp-login-lost-password')
        width_check(page)
        page.close()
    browser.close()
    assert not errors, errors
print('Local sign-in, password help, errors, locale, interim and no-script layouts passed.')

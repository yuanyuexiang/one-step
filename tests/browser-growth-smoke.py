"""Run against an isolated localhost. Writes two invalid-domain test enquiries."""
import os
import re
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

base = os.environ.get('SITE_TEST_URL', 'http://localhost:8080').rstrip('/')
if urlsplit(base).hostname != 'localhost':
    raise RuntimeError('Local browser tests only')
langs = ['zh-hans', 'zh-hant', 'en', 'fr', 'de', 'it', 'es']


def enter(form):
    form.locator('[name=name]').fill('Local browser test')
    form.locator('[name=email]').fill('browser@example.invalid')
    form.locator('[name=country]').select_option('GB')
    form.locator('[name=message]').fill('Local test, do not contact.')
    form.locator('[name=consent]').press('Space')
    assert form.locator('[name=consent]').is_checked()


def width(page):
    sizes = page.evaluate('() => [document.documentElement.scrollWidth, innerWidth]')
    assert sizes[0] <= sizes[1]+1, (page.url, sizes)


with sync_playwright() as playwright:
    browser = playwright.chromium.launch()
    page = browser.new_page(viewport={'width': 390, 'height': 844})
    page.set_default_timeout(7000)
    errors = []
    events = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('response', lambda response: events.append(response.status)
            if '/xdj/v1/metrics' in response.url else None)
    page.add_init_script("""window.shift = 0;
        new PerformanceObserver(list => {
            for (const entry of list.getEntries()) if (!entry.hadRecentInput) window.shift += entry.value;
        }).observe({type: 'layout-shift', buffered: true});""")
    titles = set()
    for lang in langs:
        page.goto(f'{base}/{lang}/')
        page.wait_for_timeout(150)
        titles.add(page.title())
        width(page)
        assert page.evaluate('window.shift') < .1, lang
        assert page.locator('#primary-navigation').is_hidden()
        page.locator('.nav-toggle').click()
        assert page.locator('#primary-navigation').is_visible()
        page.keyboard.press('Escape')
        assert page.locator('#primary-navigation').is_hidden()
        assert page.locator('.language-options a').count() == 7
        page.locator('.language-switcher summary').click()
        assert page.locator('.language-options').is_visible()
        page.keyboard.press('Escape')
        for selector, service in [('print','print'),('ordering','ordering'),('management','equipment'),('kitchen','equipment')]:
            url = page.locator(f'#{selector} a.service-card').last.get_attribute('href')
            assert f'/{lang}/products/' in url, url
            product = browser.new_page(viewport={'width': 360, 'height': 740})
            product.goto(url)
            width(product)
            assert product.locator('main select[name=service]').input_value() == service
            product.locator('.product-faq summary').first.click()
            assert product.locator('.product-faq details[open]').count() == 1
            product.close()
        page.locator('[data-market=FR]').click()
        assert page.locator('main select[name=country]').input_value() == 'FR'
        assert page.locator('.market-picks a').count() == 3
        width(page)
        print(lang, 'navigation, product categories, FAQ and market passed', flush=True)
    assert len(titles) == 7
    page.goto(base+'/en/')
    visitor = page.locator('[data-daily-visitor]')
    assert not visitor.is_checked()
    with page.expect_response(lambda response: '/xdj/v1/metrics' in response.url
                              and response.request.post_data_json.get('event') == 'visitor') as logged:
        visitor.check()
    assert logged.value.status == 204
    page.reload()
    assert visitor.is_checked()
    visitor.uncheck()
    assert page.evaluate('localStorage.getItem("xdj-daily-count")') is None
    page.locator('[data-open-assistant]').click()
    page.locator('#assistant-question').fill('menu')
    page.locator('#assistant-form button').click()
    page.locator('.assistant-results input').nth(1).check()
    assert page.locator('.selection-guide p').count() == 2
    page.locator('[data-draft]').click()
    form = page.locator('.draft-review form')
    assert 'menu' in form.locator('textarea').input_value()
    assert not form.locator('[name=consent]').is_checked()
    enter(form)
    with page.expect_response('**/xdj/v1/inquiry') as result:
        form.locator('button[type=submit]').click()
    assert result.value.status == 201
    page.locator('.draft-review .form-result').filter(has_text=re.compile('OS-')).wait_for()
    assert events and set(events) == {204}, events
    assert not errors, errors
    page.locator('#assistant-question').fill('POS login')
    page.locator('#assistant-form button').click()
    page.locator('.assistant-results a[href*="pos-login"]').wait_for()
    assert '/en/' in page.locator('.assistant-results a').first.get_attribute('href')
    page.keyboard.press('Escape')
    nojs = browser.new_page(java_script_enabled=False, viewport={'width': 390, 'height': 844})
    nojs.set_default_timeout(6000)
    nojs.goto(base+'/en/')
    assert nojs.locator('#primary-navigation').is_visible()
    nojs.goto(nojs.locator('[data-market=GB]').get_attribute('href'))
    form = nojs.locator('main .inquiry-form')
    enter(form)
    with nojs.expect_response('**/wp-admin/admin-post.php') as result:
        form.locator('button[type=submit]').press('Enter')
    assert result.value.request.method == 'POST' and result.value.status == 200
    assert not urlsplit(nojs.url).query and 'OS-' in nojs.locator('body').inner_text()
    for lang in ['zh-hans','en','de']:
        page.set_viewport_size({'width': 1440, 'height': 900})
        page.goto(f'{base}/{lang}/')
        width(page)
        assert page.locator('#primary-navigation').is_visible()
        page.set_viewport_size({'width': 320, 'height': 720})
        width(page)
    print('Desktop and mobile, assistant, opt-in, events and POST with and without JavaScript passed.')
    browser.close()

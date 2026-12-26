"""Read-only visual/interaction regression for the public landing (Python Playwright).
Run against a local or staging PHP instance:
  LANDING_TEST_URL=http://127.0.0.1:8000/landing.php python tests/browser/landing-anti-slop.py
Optional CHROMIUM_EXECUTABLE selects a local Chromium executable. No login, SMS, or writes.
"""
import os, json
from playwright.sync_api import sync_playwright

URL = os.environ.get('LANDING_TEST_URL', 'http://127.0.0.1:8000/landing.php')
CHECKS = []

def check(value, label):
    assert value, label
    CHECKS.append(label)

with sync_playwright() as pw:
    options = dict(args=['--no-sandbox', '--disable-dev-shm-usage'])
    if os.environ.get('CHROMIUM_EXECUTABLE'):
        options['executable_path'] = os.environ['CHROMIUM_EXECUTABLE']
    browser = pw.chromium.launch(**options)
    errors = []
    for w in [320, 390, 768, 1024, 1366]:
        page = browser.new_page(viewport={'width': w, 'height': 850})
        page.on('pageerror', lambda e: errors.append(str(e)))
        status = page.goto(URL, wait_until='networkidle').status
        page.evaluate('document.fonts.ready')
        check(status == 200, f'{w}: HTTP 200')
        check(page.evaluate('document.documentElement.scrollWidth <= innerWidth'), f'{w}: no horizontal overflow')
        check(page.locator('h1').count() == 1, f'{w}: single H1')
        check(page.locator('img.hx-scene-img').evaluate('e => e.complete && e.naturalWidth===1487'), f'{w}: original hero asset')
        check(page.locator('.dx-customer-grid > li').count() == 14, f'{w}: 14 existing partners, no repeats')
        check(page.locator('.dx-ui-out p').count() == 3, f'{w}: all sample messages')
        check(page.locator('.dx-ui-report .dx-ui-row:not(.dx-ui-row-label)').count() == 3, f'{w}: report rows')
        check(page.locator('.dx-show-sms .dx-demo-note').inner_text().find('ساختگی') >= 0, f'{w}: sample disclosure')
        check(page.locator('.dx-ai-demo .dx-demo-note').inner_text().find('نمونه') >= 0, f'{w}: AI disclosure')
        check(page.evaluate("Array.from(document.querySelectorAll('.lp-reveal,.dx-ui-out p,.dx-ui-row,.lp-ai-msg')).every(e=>getComputedStyle(e).opacity==='1')"), f'{w}: readable before scroll')
        check(page.evaluate("Array.from(document.querySelectorAll('.hx-label,.hx-mobile-products a')).every(a=>document.querySelector(a.hash)!==null)"), f'{w}: ecosystem anchors valid')
        if w == 390:
            nav = page.locator('#lpNavToggle'); nav.click()
            check(nav.get_attribute('aria-expanded') == 'true', 'mobile menu opens')
            product = page.locator('#lpNavLinks .lp-nav-drop-btn').first; product.click()
            check(product.get_attribute('aria-expanded') == 'true', 'mobile product submenu opens')
            page.locator('#lpNavProducts a').nth(1).click()
            check(page.url.endswith('#product-cloud'), 'mobile cloud anchor navigation')
            check(nav.get_attribute('aria-expanded') == 'false', 'mobile menu closes after selection')
        if w == 1366:
            toggle=page.locator('[data-hx-toggle]'); toggle.click()
            check(toggle.get_attribute('aria-pressed') == 'true', 'hero manual pause')
            check(page.locator('.hx-wire-flow').first.evaluate('e=>getComputedStyle(e).animationPlayState') == 'paused','hero signal paused')
            toggle.click(); check(toggle.get_attribute('aria-pressed') == 'false', 'hero manual resume')
            faq = page.locator('#faq details').first; faq.locator('summary').click(); check(faq.get_attribute('open') is not None, 'FAQ opens'); faq.locator('summary').click();check(faq.get_attribute('open') is None, 'FAQ closes')
            for id in ['product-it','product-voip']:
                car=page.locator(f'#{id} [data-pc-car]');car.scroll_into_view_if_needed(); dot=car.locator('[data-pc-dot]').nth(1);dot.click()
                check(dot.get_attribute('aria-current')=='true',f'{id}: carousel dot')
                dot.press('ArrowLeft'); check(car.locator('[data-pc-dot]').nth(2).get_attribute('aria-current')=='true',f'{id}: keyboard carousel')
                car.locator('[data-pc-toggle]').click();check(car.locator('[data-pc-toggle]').get_attribute('aria-pressed')=='true',f'{id}: carousel pause')
                check(car.locator('[data-pc-slide].is-active img').first.evaluate('e=>e.complete && e.naturalWidth>0'),f'{id}: photo loaded')
            cloud=page.locator('.cloud-motion-toggle');cloud.click();check(cloud.get_attribute('aria-pressed')=='true','cloud pause')
            check(page.locator('.hx-hero').evaluate("e=>e.classList.contains('is-paused')"),'hero pauses offscreen')
            check(page.locator('.hx-actions a').nth(0).get_attribute('href')=='/contact.php','hero consultation link')
            check(page.locator('.hx-actions a').nth(1).get_attribute('href') in ['/login.php','/index.php'],'hero panel link')
            check(page.locator('.dx-show-sms .dx-actions a').nth(1).get_attribute('href')=='/guide.php','guide link')
            metrics=page.evaluate("""() => {let n=performance.getEntriesByType('navigation')[0];return {bytes:performance.getEntriesByType('resource').reduce((n,r)=>n+r.transferSize,0),domContentLoadedMs:Math.round(n.domContentLoadedEventEnd),resources:performance.getEntriesByType('resource').length}}""")
            print('Local fixture metrics:',json.dumps(metrics))
        page.close()
    page=browser.new_page(viewport={'width':390,'height':844},java_script_enabled=False)
    page.goto(URL,wait_until='load')
    check(page.locator('.dx-show-sms .dx-ui-out p').first.evaluate('e=>getComputedStyle(e).opacity')=='1','no-JS: SMS output visible')
    check(page.locator('.dx-ai-demo .lp-ai-msg.is-out').evaluate('e=>getComputedStyle(e).opacity')=='1','no-JS: AI answer visible')
    check(page.evaluate("Array.from(document.querySelectorAll('.lp-reveal')).every(e=>getComputedStyle(e).opacity==='1')"),'no-JS: reveals visible')
    page.close()
    page=browser.new_page(viewport={'width':390,'height':844},reduced_motion='reduce')
    page.goto(URL,wait_until='load')
    check(page.locator('.hx-wire-flow').first.evaluate('e=>getComputedStyle(e).animationName')=='none','reduced motion: hero signals static')
    check(page.locator('[data-hx-toggle]').is_disabled(),'reduced motion: pause toggle disabled')
    check(page.locator('.dx-ai-demo .lp-ai-msg.is-out').evaluate('e=>getComputedStyle(e).animationName')=='none','reduced motion: AI static')
    check(not errors, f'no JavaScript exceptions: {errors}')
    browser.close()
print(f'PASS: {len(CHECKS)} assertions')

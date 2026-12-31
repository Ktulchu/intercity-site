from pathlib import Path
from playwright.sync_api import sync_playwright
import json

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'docs' / 'screenshots' / 'home-tabs'
OUT.mkdir(parents=True, exist_ok=True)
BASE = 'http://127.0.0.1:8083'
checks = []
def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS:', label, flush=True)

with sync_playwright() as p:
    browser = p.chromium.launch()
    context = browser.new_context(viewport={'width':1440,'height':1000}, device_scale_factor=1)
    page = context.new_page()
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    response = page.goto(BASE, wait_until='networkidle')
    check(response.status == 200, 'Home HTTP 200')
    for selector, width in [('.brand-logo', 150), ('.footer-logo', 130)]:
        img = page.locator(selector)
        img.evaluate('(img) => img.decode()')
        check(img.evaluate("(img) => img.currentSrc.endsWith('/userdata/images/IC_logo_png.png') && Math.abs(img.width/img.height-img.naturalWidth/img.naturalHeight)<0.02") and abs(img.bounding_box()['width']-width)<1, 'Full original desktop logo and proportions '+selector)
    nav = page.locator('#site-nav')
    check(nav.locator('a[href="/individual-transfer"], a[href="/login"], a[href="/signup"]').count() == 0, 'Removed public menu links absent')
    check(page.locator('.footer a[href="/login"]').count() == 1 and page.locator('.footer a[href="/signup"]').count() == 1, 'Footer login and registration retained')
    animation = page.locator('.brand-heading').evaluate('(el) => {const s=getComputedStyle(el);return [s.animationName,s.animationDuration,s.animationIterationCount]}')
    check(animation == ['rainbow', '5s', 'infinite'], 'Original heading color animation retained')
    for width in [1440,1280,1024,992,768]:
        page.set_viewport_size({'width':width,'height':1000})
        boxes = [x.bounding_box() for x in nav.locator(':scope > ul > li > a').all()]
        brand = page.locator('.public-navbar .navbar-brand').bounding_box()
        check(len(boxes) > 0 and all(abs(x['y']-brand['y']) < 2 for x in boxes), f'Navigation in one row {width}px')
        check(page.evaluate('document.documentElement.scrollWidth <= innerWidth'), f'Navigation no overflow {width}px')
    page.set_viewport_size({'width':1440,'height':1000})
    check(page.evaluate('Vue.version') == '2.7.16', 'Existing Vue 2.7.16, one script')
    check(page.locator('script[src*="vue"]').count() == 1, 'Only one Vue runtime')
    check(page.locator('#private-panel').is_visible() and not page.locator('#business-panel').is_visible(), 'Private tab active by default')
    qr = page.locator('.home-qr img')
    qr.evaluate('(img) => img.decode()')
    check(qr.evaluate('(img) => img.naturalWidth') == 900, 'Generated QR loaded at 900px')
    url = page.locator('.home-qr').get_attribute('href')
    check(url == 'https://max.ru/id442500019095_bot', 'CRM MAX bot URL')
    check(page.locator('.home-max-copy a').get_attribute('href') == url, 'Direct link matches QR link')
    check('data=https%3A%2F%2Fmax.ru%2Fid442500019095_bot' in qr.get_attribute('src'), 'QR payload matches bot')
    page.screenshot(path=str(OUT / 'desktop-private.png'), full_page=True)
    page.locator('#business-tab').click()
    check(page.locator('#business-panel').is_visible() and not page.locator('#private-panel').is_visible(), 'Business tab switches without navigation')
    check(page.url.rstrip('/') == BASE and page.locator('#business-tab').get_attribute('aria-selected') == 'true', 'Tab state and ARIA')
    page.locator('#home-username').fill('qa-partner')
    page.locator('#private-tab').click()
    page.locator('#private-tab').press('ArrowRight')
    check(page.locator('#home-username').input_value() == 'qa-partner', 'Fields retained and keyboard navigation works')
    page.locator('#home-username').fill('')
    page.screenshot(path=str(OUT / 'desktop-business.png'), full_page=True)
    footer = page.locator('.home-footer')
    check(footer.locator('a[href^="tel:"]').count() == 4, 'All four dispatch phones')
    check('ИНН 442500019095' in footer.inner_text() and 'ИП Будеева О.В.' in footer.inner_text(), 'Original sole proprietor details')
    boxes = [x.bounding_box() for x in footer.locator('.row > div').all()]
    check(len(boxes) == 3 and len(set(round(x['y']) for x in boxes)) == 1, 'Desktop footer has three aligned columns')
    for link in footer.locator('a[href^="/"]').all() + page.locator('.home-business a').all():
        href = link.get_attribute('href')
        check(context.request.get(BASE+href).status == 200, 'Link '+href)
    page.wait_for_function("document.documentElement.dataset.pwaState === 'ready'")
    check(True, 'PWA service worker ready')
    page.evaluate("""() => { const event = new Event('beforeinstallprompt'); event.prompt = async () => { window.installClicked = true; }; event.userChoice = Promise.resolve({outcome:'accepted'}); window.dispatchEvent(event); }""")
    check(page.locator('#pwa-install').is_visible(), 'PWA install event exposes button')
    page.locator('#pwa-install').click()
    check(page.evaluate('window.installClicked') and not page.locator('#pwa-install').is_visible(), 'PWA button invokes prompt')
    for width,height in [(390,844),(320,780),(768,1024)]:
        page.set_viewport_size({'width':width,'height':height})
        if width < 768:
            toggle = page.locator('.navbar-toggle')
            toggle.click()
            page.wait_for_function("document.getElementById('site-nav').classList.contains('in')")
            check(nav.is_visible() and nav.locator('a[href="/individual-transfer"], a[href="/login"], a[href="/signup"]').count() == 0, f'Mobile expanded menu without removed links {width}px')
            check(page.evaluate('document.documentElement.scrollWidth <= innerWidth'), f'Expanded mobile menu no overflow {width}px')
            if width == 390:
                page.screenshot(path=str(OUT / 'mobile-menu.png'), full_page=True)
            toggle.click()
            page.wait_for_function("!document.getElementById('site-nav').classList.contains('in') && !document.getElementById('site-nav').classList.contains('collapsing')")
        for tab in ['private','business']:
            page.locator('#'+tab+'-tab').click()
            check(page.evaluate('document.documentElement.scrollWidth <= innerWidth'), f'No overflow {width}px {tab}')
            check(page.locator('#'+tab+'-panel').is_visible(), f'Tab visible {width}px {tab}')
            if width == 390:
                page.screenshot(path=str(OUT / ('mobile-'+tab+'.png')), full_page=True)
        check(all(x.is_visible() for x in footer.locator('a[href^="tel:"]').all()), f'All phones visible {width}px')
    # Use only the isolated QA account, never the CRM database.
    page.locator('#home-username').fill('qa-partner')
    page.locator('#home-password').fill('incorrect-home-test')
    page.locator('.home-login-actions button').click()
    page.wait_for_url('**/login')
    check(page.locator('.alert-danger').is_visible(), 'Invalid credentials handled by existing login page')
    page.goto(BASE)
    page.locator('#business-tab').click()
    page.locator('#home-username').fill('qa-partner')
    page.locator('#home-password').fill('LocalTestOnly!234')
    page.locator('.home-login-actions button').click()
    page.wait_for_selector('.account-dashboard')
    check(page.locator('.account-welcome h1').inner_text() == 'Личный кабинет', 'Home form authenticates existing QA partner')
    check(page.locator('#home-access').count() == 0, 'Authenticated dashboard unchanged')
    # Repeat successful sign-in with a fresh session on an actual mobile width.
    mobile = browser.new_context(viewport={'width':390,'height':844}, is_mobile=True, has_touch=True)
    mobile_page = mobile.new_page()
    mobile_page.goto(BASE)
    mobile_page.locator('#business-tab').click()
    mobile_page.locator('#home-username').fill('qa-partner')
    mobile_page.locator('#home-password').fill('LocalTestOnly!234')
    mobile_page.locator('.home-login-actions button').click()
    mobile_page.wait_for_selector('.account-dashboard')
    check(True, 'Successful mobile sign-in')
    guest = browser.new_context()
    for path in ['/individual-transfer', '/login', '/signup', '/pravila', '/blog']:
        response = guest.request.get(BASE+path)
        body = response.text()
        check(response.status == 200 and 'home.css' not in body and 'home.js' not in body and 'home-footer' in body, 'Shared footer without home assets '+path)
        check('ИП Будеева О.В.' in body and 'ИНН 442500019095' in body, 'Public footer details '+path)
    guest_page = guest.new_page()
    for width in [1440, 390, 320]:
        guest_page.set_viewport_size({'width':width,'height':844})
        for path in ['/pravila', '/blog', '/login']:
            guest_page.goto(BASE+path)
            details = guest_page.locator('.home-footer-brand p')
            check(details.is_visible() and 'ИНН 442500019095' in details.inner_text(), f'Public footer visible {width}px {path}')
            check(guest_page.evaluate('document.documentElement.scrollWidth <= innerWidth'), f'Public footer no overflow {width}px {path}')
    check(not errors, 'No JavaScript errors')
    nojs = browser.new_context(java_script_enabled=False)
    fallback = nojs.new_page()
    fallback.goto(BASE)
    check(fallback.locator('#private-panel').is_visible() and fallback.locator('noscript a[href="/login"]').is_visible(), 'No JavaScript fallback with login link')
    browser.close()
(OUT / 'checks.json').write_text(json.dumps(checks, ensure_ascii=False, indent=2), encoding='utf-8')
print(f'{len(checks)} checks passed')

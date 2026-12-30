from pathlib import Path
from playwright.sync_api import sync_playwright
import json

OUT = Path(__file__).resolve().parents[1] / 'docs/screenshots/home-mobile'
OUT.mkdir(parents=True, exist_ok=True)
checks = []
def check(value, label):
    assert value, label
    checks.append(label)
    print('PASS:', label, flush=True)

with sync_playwright() as p:
    browser = p.chromium.launch()
    for width in [320,390]:
        context = browser.new_context(viewport={'width':width,'height':844}, is_mobile=True, has_touch=True)
        page = context.new_page()
        page.goto('http://127.0.0.1:8083/', wait_until='networkidle')
        for selector in ['.brand-logo','.footer-logo']:
            img = page.locator(selector)
            img.evaluate('(img)=>img.decode()')
            check(img.evaluate("img => img.currentSrc.endsWith('/userdata/images/IC_logo_png.png') && Math.abs(img.width/img.height-img.naturalWidth/img.naturalHeight)<0.02"), f'Full original logo without distortion {selector} {width}px')
        header = page.locator('.header').bounding_box()
        logo = page.locator('.brand-logo').bounding_box()
        phones = page.locator('.header-phones').bounding_box()
        check(header['height'] <= max(logo['height'],phones['height'])+17, f'Compact header without unused space {width}px')
        for tab in ['private','business']:
            page.locator('#'+tab+'-tab').click()
            for opened in [False,True]:
                toggle = page.locator('.navbar-toggle')
                if page.locator('#site-nav').evaluate("el => el.classList.contains('in')") != opened:
                    toggle.click()
                page.wait_for_function("opened => {const nav=document.getElementById('site-nav'); return !nav.classList.contains('collapsing') && nav.classList.contains('in') === opened}", arg=opened)
                check(page.locator('#site-nav').is_visible() == opened, 'Correct menu state '+f'{width}-{tab}-{opened}')
                name = f'{width}-{tab}-'+('open' if opened else 'closed')
                geometry = page.evaluate('''() => {
                    const wrap=document.querySelector('.wrap'), main=document.querySelector('main'), footer=document.querySelector('.footer');
                    const w=wrap.getBoundingClientRect(),m=main.getBoundingClientRect(),f=footer.getBoundingClientRect(),s=getComputedStyle(wrap);
                    return {contains:w.bottom>=m.bottom,adjacent:Math.abs(w.bottom-f.top)<1,background:s.backgroundImage.includes('24d9573_1.jpg')&&s.backgroundAttachment==='scroll'&&s.backgroundSize==='cover',overflow:document.documentElement.scrollWidth>innerWidth};
                }''')
                check(geometry['contains'] and geometry['adjacent'] and geometry['background'] and not geometry['overflow'], 'Continuous background through content to footer '+name)
                check(page.locator('#'+tab+'-panel').is_visible(), 'Correct tab '+name)
                if width == 390:
                    page.evaluate('window.scrollTo(0,0)')
                    page.screenshot(path=str(OUT/(tab+'-'+('open' if opened else 'closed')+'.png')),full_page=True)
                    page.locator('.footer').scroll_into_view_if_needed()
                    page.screenshot(path=str(OUT/(tab+'-'+('open' if opened else 'closed')+'-bottom.png')))
    browser.close()
(OUT/'checks.json').write_text(json.dumps(checks,ensure_ascii=False,indent=2),encoding='utf-8')
print(f'{len(checks)} checks passed')

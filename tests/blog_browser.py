"""Read-only checks against existing local public CMS data, with JS disabled."""
import json
import html
import re
import os
from pathlib import Path
from urllib.parse import quote, unquote
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'docs/screenshots/blog'
OUT.mkdir(parents=True, exist_ok=True)
source = json.loads((ROOT / 'var/blog-source.json').read_text(encoding='utf-8-sig'))
BASE = 'http://127.0.0.1:8082'
SEO_BASE = os.environ.get('DEFAULT_URI', 'http://localhost:8082').rstrip('/')
SAVE_SCREENSHOTS = os.environ.get('BLOG_SCREENSHOTS', '1') != '0'
results = []

def check(ok, label):
    assert ok, label
    results.append(label)
    print('PASS:', label, flush=True)

with sync_playwright() as p:
    browser = p.chromium.launch()
    context = browser.new_context(java_script_enabled=False, viewport={'width':1440,'height':1000})
    page = context.new_page()
    for row in source:
        path = quote(row['url'], safe='/')
        r = page.goto(BASE + path, wait_until='networkidle')
        check(r.status == 200, 'HTTP 200 '+path)
        check(page.title() == (row['title'] or row['name']).strip(), 'Title '+str(row['id']))
        check(page.locator('h1').count() == 1 and page.locator('h1').text_content() == row['h1'], 'H1 '+str(row['id']))
        check(page.locator('meta[name=description]').get_attribute('content') == row['meta_description'], 'Description '+str(row['id']))
        check(page.locator('link[rel=canonical]').get_attribute('href') == SEO_BASE+path, 'Canonical '+str(row['id']))
        if row['url'] != '/blog':
            expected = re.sub(r'\s+', ' ', html.unescape(re.sub('<[^>]+>', '', row['description']))).strip()
            actual = re.sub(r'\s+', ' ', page.locator('.blog-text').inner_text()).strip()
            check(actual == expected, 'Full original article '+str(row['id']))
        for image in page.locator('img').all():
            image.scroll_into_view_if_needed()
            check(image.evaluate('(i)=>i.complete && i.naturalWidth>0'), 'Image '+image.get_attribute('src'))
        if row['url'] != '/blog':
            lower = re.sub(r'%[0-9A-F]{2}', lambda m:m[0].lower(), path)
            check(context.request.get(BASE+lower).status == 200, 'lowercase URL encoding '+str(row['id']))
            check(context.request.head(BASE+path).status == 200, 'HEAD '+str(row['id']))
    for path in ['/blog/missing-publication', '/blog/%2525missing', '/blog/TRANSFER-KOSTROMA']:
        check(context.request.get(BASE+path).status == 404, 'HTTP 404 '+path)
    redirect = context.request.get(BASE+'/blog?page=2', max_redirects=0)
    check(redirect.status == 301 and redirect.headers['location']=='/blog', 'pagination duplicate root relative 301')
    xml = context.request.get(BASE+'/sitemap.xml')
    check(xml.status == 200, 'sitemap HTTP 200')
    for row in source:
        check(xml.text().count('<loc>'+SEO_BASE+quote(row['url'],safe='/')+'</loc>')==1, 'sitemap unique '+str(row['id']))
    robots = context.request.get(BASE+'/robots.txt')
    check(robots.status==200 and 'Sitemap: '+SEO_BASE+'/sitemap.xml' in robots.text(), 'robots configured sitemap')
    alternate = context.request.get(BASE+'/BLOG',max_redirects=0)
    check(alternate.status==301 and alternate.headers['location']=='/blog','case variant cannot use generic CMS template')
    legacy = context.request.get(BASE+'/category/view?id='+str(source[0]['id']),max_redirects=0)
    check(legacy.status==301 and legacy.headers['location']==quote(source[0]['url'],safe='/'),'legacy category root relative 301')
    followed = context.request.get(BASE+'/BLOG')
    check(followed.status==200 and followed.url==BASE+'/blog','301 stays on localhost and reaches the blog')
    article = quote(source[0]['url'],safe='/')
    for width in [320,390,768,1024,1440]:
        page.set_viewport_size({'width':width,'height':1000})
        page.goto(BASE+'/blog',wait_until='networkidle')
        cards = page.locator('.blog-card')
        check(cards.count()==7, 'all cards '+str(width))
        boxes = [card.bounding_box() for card in cards.all()]
        columns = 1 if width<768 else 2 if width<992 else 3
        check(sum(abs(b['y']-boxes[0]['y'])<2 for b in boxes)==columns, 'columns '+str(width))
        check(page.evaluate('document.documentElement.scrollWidth<=innerWidth'), 'no overflow list '+str(width))
        check(page.locator('script[src*=vue]').count()==0, 'no Vue '+str(width))
        check(page.locator('#site-nav a[href="/blog"]').count()==1, 'one blog menu link '+str(width))
        check('24d9573_1.jpg' in page.locator('.wrap').evaluate('(e)=>getComputedStyle(e).backgroundImage'), 'original airport background '+str(width))
        check(page.locator('.brand-logo').get_attribute('src')=='/userdata/images/IC_logo_png.png', 'original logo '+str(width))
        check(page.locator('.brand-heading').evaluate('(e)=>getComputedStyle(e).animationName')=='rainbow','heading animation retained '+str(width))
        for i in range(0,len(boxes),columns):
            rowboxes=boxes[i:i+columns]
            check(max(b['height'] for b in rowboxes)-min(b['height'] for b in rowboxes)<2, 'equal card heights '+str(width)+' row '+str(i))
            buttons=[cards.nth(j).locator('.blog-more').bounding_box() for j in range(i,min(i+columns,len(boxes)))]
            check(max(b['y']+b['height'] for b in buttons)-min(b['y']+b['height'] for b in buttons)<2, 'button alignment '+str(width)+' row '+str(i))
        if SAVE_SCREENSHOTS:
            page.screenshot(path=str(OUT/f'list-{width}.png'),full_page=True)
        page.goto(BASE+article,wait_until='networkidle')
        check(page.evaluate('document.documentElement.scrollWidth<=innerWidth'), 'no overflow article '+str(width))
        if SAVE_SCREENSHOTS:
            page.screenshot(path=str(OUT/f'article-{width}.png'),full_page=True)
    enabled = browser.new_context(viewport={'width':390,'height':844})
    mobile = enabled.new_page()
    mobile.goto(BASE+'/blog',wait_until='networkidle')
    mobile.locator('.navbar-toggle').click()
    mobile.locator('#site-nav').wait_for(state='visible')
    check(mobile.locator('#site-nav a[href="/blog"]').is_visible(),'mobile menu Blog visible after toggle')
    browser.close()
(ROOT/'docs/blog-checks.json').write_text(json.dumps({'javascript':False,'configured_base_url':SEO_BASE,'checks':results},ensure_ascii=False,indent=2)+'\n',encoding='utf-8')

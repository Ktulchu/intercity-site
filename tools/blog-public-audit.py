"""Read-only inventory of production blog links + SEO metadata; no content copy."""
import csv
import json
from concurrent.futures import ThreadPoolExecutor
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import quote, unquote, urlsplit
from urllib.request import Request, urlopen
from urllib.error import HTTPError

ROOT=Path(__file__).resolve().parents[1]
ORIGIN='https://intercity44.ru'

class Page(HTMLParser):
    def __init__(self):
        super().__init__(); self.links=[]; self.title=''; self.h1=''; self.description=''; self.canonical=''; self.tag=''
    def handle_starttag(self,tag,attrs):
        a=dict(attrs)
        if tag in ['title','h1']: self.tag=tag
        if tag=='a': self.links.append(a.get('href',''))
        if tag=='meta' and a.get('name')=='description': self.description=a.get('content','')
        if tag=='link' and a.get('rel')=='canonical': self.canonical=a.get('href','')
    def handle_endtag(self,tag):
        if tag==self.tag: self.tag=''
    def handle_data(self,data):
        if self.tag=='title': self.title+=data
        if self.tag=='h1': self.h1+=data

def fetch(path):
    url=ORIGIN+quote(unquote(path),safe='/:')
    try:
        with urlopen(Request(url,headers={'User-Agent':'InterCity SEO migration audit'}),timeout=20) as r:
            text=r.read().decode('utf-8'); page=Page(); page.feed(text)
            return {'path':path,'status':r.status,'final_url':r.url,'title':page.title,'h1':page.h1,'description':page.description,'canonical':page.canonical},page
    except Exception as e:
        return {'path':path,'status':getattr(e,'code',None),'error':str(e)},Page()

index,page=fetch('/blog')
paths=sorted(set(urlsplit(h).path for h in page.links if urlsplit(h).path.startswith('/blog/')))
source=json.loads((ROOT/'var/blog-source.json').read_text(encoding='utf-8-sig'))
paths=sorted(set(paths+[r['url'] for r in source if r['url']!='/blog']))
with ThreadPoolExecutor(max_workers=4) as pool:
    records=[index]+[r[0] for r in pool.map(fetch,paths+['/robots.txt','/sitemap.xml'])]
for record in records:
    row=next((r for r in source if r['url']==unquote(record['path'])),None)
    if row and record['status']==200:
        record['local_source_seo_matches']=all(record[k].strip()==row[k].strip() for k in ['title','h1']) and record['description']==row['meta_description']
(ROOT/'docs/blog-production-audit.json').write_text(json.dumps(records,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
with (ROOT/'docs/blog-url-map.csv').open('w',encoding='utf-8',newline='') as f:
    writer=csv.writer(f); writer.writerow(['old_url','new_url','local_status','redirect_required'])
    for row in source:
        path=quote(row['url'],safe='/'); writer.writerow([ORIGIN+path,ORIGIN+path,200,'no'])
for r in records: print(r['path'],r['status'],r.get('local_source_seo_matches',''))

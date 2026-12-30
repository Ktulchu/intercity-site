"""Opt-in LOCAL CRM exercise. Uses native HTTP forms; never changes schema/source.

Credentials, cookies, HTML and change journal stay in ignored var/local-crm-integration.
Run only after explicit authorization to create local test data.
"""
import argparse
import datetime as dt
import html.parser
import http.cookiejar
import getpass
import json
from pathlib import Path
import re
import subprocess
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
STATE = ROOT / 'var/local-crm-integration'
MOSCOW = dt.timezone(dt.timedelta(hours=3))


class Forms(html.parser.HTMLParser):
    def __init__(self, source):
        super().__init__(convert_charrefs=True)
        self.forms, self.current, self.select, self.option, self.textarea = [], None, None, None, None
        self.feed(source)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.current = {'action': a.get('action',''), 'fields': {}}
            self.forms.append(self.current)
        if self.current is None:
            return
        if tag == 'input' and a.get('name') and 'disabled' not in a:
            if a.get('type') in ['radio','checkbox'] and 'checked' not in a:
                return
            if a.get('type') not in ['submit','button']:
                if a['name'].endswith('[]'):
                    self.current['fields'].setdefault(a['name'],[]).append(a.get('value',''))
                else:
                    self.current['fields'][a['name']] = a.get('value','')
        if tag == 'select' and a.get('name') and 'disabled' not in a:
            self.select = {'name': a['name'], 'values': [], 'selected': []}
        if tag == 'option' and self.select is not None:
            self.option = a
            self.select['values'].append(a.get('value',''))
            if 'selected' in a:
                self.select['selected'].append(a.get('value',''))
        if tag == 'textarea' and a.get('name') and 'disabled' not in a:
            self.textarea = a['name']
            self.current['fields'][self.textarea] = ''

    def handle_data(self, data):
        if self.current and self.textarea:
            self.current['fields'][self.textarea] += data

    def handle_endtag(self, tag):
        if tag == 'select' and self.select is not None:
            s = self.select
            self.current['fields'][s['name']] = (s['selected'] or s['values'] or [''])[0]
            self.select = None
        if tag == 'textarea':
            self.textarea = None
        if tag == 'form':
            self.current = None


class Client:
    def __init__(self, port, name):
        self.base, self.name = f'http://localhost:{port}', name
        self.cookies = http.cookiejar.LWPCookieJar(str(STATE / (name+'.cookies')))
        if Path(self.cookies.filename).exists():
            self.cookies.load(ignore_discard=True, ignore_expires=True)
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(self.cookies))

    def request(self, path, data=None):
        if not path.startswith('/') or path.startswith('//'):
            raise RuntimeError('Local relative URLs only.')
        req = urllib.request.Request(self.base+path, data=urllib.parse.urlencode(data,doseq=True).encode() if data is not None else None)
        try:
            response = self.opener.open(req, timeout=120)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read().decode('utf-8',errors='replace')
        self.cookies.save(ignore_discard=True, ignore_expires=True)
        (STATE / (self.name+'-last.html')).write_text(body,encoding='utf-8')
        return response.status, body, response.geturl()


def form(body, action=None):
    forms = Forms(body).forms
    found = [f for f in forms if action is None or f['action']==action]
    if len(found)!=1:
        raise RuntimeError(f'Expected one target form, found {len(found)}.')
    return found[0]['fields']


def inspect(mode, identifier=None):
    command=['docker','compose','-f','compose.yaml','-f','compose.crm.yaml','exec','-T','site_php','php','tools/local-crm-inspect.php',mode]
    if identifier is not None:
        command.append(str(identifier))
    result=subprocess.run(command,cwd=ROOT,capture_output=True,check=True)
    return json.loads(result.stdout.decode('utf-8-sig'))


def save(journal):
    target=STATE/'changes.json'
    temporary=target.with_suffix('.tmp')
    temporary.write_text(json.dumps(journal,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    temporary.replace(target)


def login(crm):
    status,body,url=crm.request('/price-list')
    if status==200 and '/login' not in url and 'Прайс' in body:
        print('PASS: existing native local CRM operator session',flush=True)
        return
    credential_file=STATE/'credentials.json'
    credentials=json.loads(credential_file.read_text(encoding='utf-8-sig')) if credential_file.exists() else {'username':input('Local CRM operator username: '),'password':getpass.getpass('Local CRM operator password: ')}
    status,body,_=crm.request('/login')
    fields=form(body,'/login')
    crm.request('/login',fields | {'_username':credentials['username'],'_password':credentials['password']})
    status,body,url=crm.request('/price-list')
    if status!=200 or '/login' in url or 'Прайс' not in body:
        raise RuntimeError('Native operator login failed; no data changed.')
    print('PASS: native local CRM operator authentication',flush=True)


def prepare(crm, journal):
    before=inspect('prices')
    if journal.get('prices'):
        print('Existing preparation journal found; no duplicate tariffs created.',flush=True)
        return
    journal['baseline']=before
    journal['prices']=[]
    save(journal)
    candidates=[p for p in before['prices'] if int(p['city'])==996 and int(p['price2'])>0 and int(p['price3'])>0 and int(p['price4'])>0]
    source=max(candidates,key=lambda p:int(p['id']))
    start=dt.datetime.now(MOSCOW).date()
    end=start+dt.timedelta(days=14)
    for tier in [1,2]:
        _,body,_=crm.request('/price-list/create')
        fields=form(body,'/price-list/create')
        fields.update({'price1':str(source['price1']),'price2':str(source['price2']),'price3':str(source['price3']),'price4':str(source['price4']),'city':'996','price_type':str(tier),'dstart':start.isoformat(),'dend':end.isoformat(),'status':'1'})
        previous_ids={int(p['id']) for p in inspect('prices')['prices']}
        journal['pending_price_input']=fields
        save(journal)
        status,body,url=crm.request('/price-list/create',fields)
        if status!=200 or '/price-list/create' in url:
            raise RuntimeError('Native tariff creation did not redirect successfully.')
        new=[p for p in inspect('prices')['prices'] if int(p['id']) not in previous_ids]
        if len(new)!=1 or int(new[0]['price_type'])!=tier:
            raise RuntimeError('Ambiguous tariff result; inspect pending journal, do not repeat.')
        journal['prices'].append({'source_id':int(source['id']),'row':new[0],'input':fields})
        journal.pop('pending_price_input',None)
        save(journal)
        print('PASS: native CRM created local test tariff',new[0]['id'],'tier',tier,flush=True)
    if before['finance']!=inspect('prices')['finance']:
        raise RuntimeError('Unexpected financial record change.')


def exercise(crm, site, journal):
    if journal.get('booking'):
        process_existing(crm,site,journal)
        return
    marker='PUBLIC_SITE_LOCAL_QA_'+dt.datetime.now(MOSCOW).strftime('%Y%m%d%H%M%S')
    flight=(dt.datetime.now(MOSCOW)+dt.timedelta(days=5)).replace(hour=12,minute=0,second=0,microsecond=0)
    _,body,_=site.request('/guest/create?type=3')
    fields=form(body)
    data={'city1':'996','city2':'1','price_type':'3','pasenger':'5','flight_datetime':flight.strftime('%Y-%m-%dT%H:%M'),'air':'TEST321','adres1':'ТЕСТОВЫЙ АДРЕС КОСТРОМА','adres2':'ТЕСТОВЫЙ АДРЕС МОСКВА','person':'ТЕСТ ПУБЛИЧНОГО САЙТА','phone':'+70000000000','email':'local-integration@example.invalid','policy':'1','note':marker}
    fields.update({'booking['+k+']':v for k,v in data.items()})
    for i in range(5):
        fields.update({f'booking[passengers][{i}][name]':f'ТЕСТ ПАССАЖИР {i+1}',f'booking[passengers][{i}][passport]':'TEST ONLY - NOT A DOCUMENT' if i==0 else '',f'booking[passengers][{i}][phone]':'',f'booking[passengers][{i}][birthday]':'2000-01-01'})
    status,body,_=site.request('/guest/create?type=3',fields)
    if status!=200 or 'Подтверждение заявки' not in body:
        raise RuntimeError('Real shared-DB price preview failed.')
    confirmation=form(body)
    journal['pending_booking_marker']=marker
    save(journal)
    status,body,url=site.request('/guest/create?type=3',confirmation)
    if status!=200 or '/guest?order=' not in url:
        raise RuntimeError('Guest submit did not complete; inspect marker before retry.')
    booking_id=int(re.search(r'Заявка №(\d+)',body)[1])
    saved=inspect('booking',booking_id)
    if int(saved['status'])!=1 or int(saved['price_type'])!=3 or saved['passenger_count']!=5 or not saved['test_document_readable']:
        raise RuntimeError('Unexpected shared-DB booking contract.')
    journal['booking']={'id':booking_id,'order_url':url,'before_operator':saved}
    journal.pop('pending_booking_marker',None)
    save(journal)
    print('PASS: website created real local individual booking',booking_id,flush=True)
    process_existing(crm,site,journal)


def process_existing(crm,site,journal):
    booking_id=journal['booking']['id']
    saved=inspect('booking',booking_id)
    marker=journal['booking']['before_operator']['note']
    if int(saved['status']) not in [1,5]:
        raise RuntimeError('Unexpected test booking status; operator review required.')
    if int(saved['status'])==1:
        _,cancel_body,_=site.request('/guest/del?id='+str(booking_id))
        journal['cancel_form_before_acceptance']=form(cancel_body)
        save(journal)
    status,body,_=crm.request(f'/orders/{booking_id}/edit')
    fields=form(body,f'/orders/{booking_id}/edit')
    if status!=200 or not fields.get('note','').startswith(marker):
        raise RuntimeError('Native CRM detail does not match the test request.')
    print('PASS: unaccepted request is visible in native CRM detail',booking_id,flush=True)
    if int(saved['status'])==1:
        fields['status']='5'
        fields['note']=marker+' — принято оператором CRM'
        status,body,url=crm.request(f'/orders/{booking_id}/edit',fields)
        if status!=200 or '/edit' in url:
            raise RuntimeError('Native CRM acceptance failed.')
    accepted=inspect('booking',booking_id)
    if int(accepted['status'])!=5 or accepted['passenger_count']!=5 or not accepted['test_document_readable']:
        raise RuntimeError('CRM acceptance did not preserve the request/passengers.')
    status,body,_=crm.request('/orders?id='+str(booking_id))
    if status!=200 or marker not in body:
        raise RuntimeError('Accepted request is not visible in native CRM active list.')
    parsed=urllib.parse.urlsplit(journal['booking']['order_url'])
    status,body,_=site.request(parsed.path+'?'+parsed.query)
    if status!=200 or 'Принята' not in body or '/guest/del?id='+str(booking_id) in body:
        raise RuntimeError('Website did not reflect CRM acceptance and editing lock.')
    if journal.get('cancel_form_before_acceptance'):
        status,body,_=site.request('/guest/del?id='+str(booking_id),journal['cancel_form_before_acceptance'])
        if status!=409 or int(inspect('booking',booking_id)['status'])!=5:
            raise RuntimeError('Accepted request was not protected against cancellation.')
    elif not journal.get('completed_at'):
        raise RuntimeError('Missing pre-acceptance cancellation token for the integration test.')
    journal['booking']['after_operator']=accepted
    journal.pop('cancel_form_before_acceptance',None)
    journal['finance_unchanged']=journal['baseline']['finance']==inspect('prices')['finance']
    if not journal['finance_unchanged']:
        raise RuntimeError('Unexpected financial record change.')
    journal['completed_at']=dt.datetime.now(MOSCOW).isoformat()
    save(journal)
    print('PASS: operator viewed/accepted request in native CRM; active list and website reflect status',flush=True)
    print('PASS: cancellation blocked, encrypted passengers preserved, financial records unchanged',flush=True)


def rollback(crm,journal):
    # Retain all rows and passenger history. Never delete or overwrite old data.
    if journal.get('booking'):
        identifier=journal['booking']['id']
        current=inspect('booking',identifier)
        if int(current['driver_id'])!=0 or int(current['payment'])!=0:
            raise RuntimeError('Test request has been assigned/paid; operator review required.')
        if int(current['status'])!=0:
            _,body,_=crm.request(f'/orders/{identifier}/edit')
            fields=form(body,f'/orders/{identifier}/edit')
            if not fields.get('note','').startswith('PUBLIC_SITE_LOCAL_QA_'):
                raise RuntimeError('Test booking marker changed; refuse rollback.')
            fields['status']='0'
            status,_,url=crm.request(f'/orders/{identifier}/edit',fields)
            if status!=200 or '/edit' in url or int(inspect('booking',identifier)['status'])!=0:
                raise RuntimeError('Native soft cancellation failed.')
            print('Rolled back test booking by native soft cancellation:',identifier,flush=True)
    current_prices={int(p['id']):p for p in inspect('prices')['prices']}
    for entry in journal.get('prices',[]):
        expected=entry['row'];identifier=int(expected['id']);current=current_prices.get(identifier)
        if not current:
            raise RuntimeError('Test tariff missing; do not touch other rows.')
        if int(current['status'])==0:
            continue
        if current!=expected:
            raise RuntimeError('Test tariff changed since preparation; operator review required.')
        _,body,_=crm.request(f'/price-list/{identifier}/edit')
        fields=form(body,f'/price-list/{identifier}/edit')
        fields['status']='0'
        status,_,url=crm.request(f'/price-list/{identifier}/edit',fields)
        if status!=200 or '/edit' in url:
            raise RuntimeError('Native tariff deactivation failed.')
        print('Rolled back only the new test tariff by deactivation:',identifier,flush=True)
    journal['rolled_back_at']=dt.datetime.now(MOSCOW).isoformat()
    save(journal)


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--prepare',action='store_true')
    parser.add_argument('--exercise',action='store_true')
    parser.add_argument('--rollback',action='store_true')
    parser.add_argument('--authorized-local-test-data',action='store_true',required=True)
    args=parser.parse_args()
    STATE.mkdir(parents=True,exist_ok=True)
    # Validate the explicitly named local host/schema/version before any HTTP mutation.
    inspect('prices')
    journal=json.loads((STATE/'changes.json').read_text(encoding='utf-8')) if (STATE/'changes.json').exists() else {}
    crm=Client(8080,'crm')
    login(crm)
    if args.prepare:
        prepare(crm,journal)
    if args.exercise:
        exercise(crm,Client(8082,'site'),journal)
    if args.rollback:
        rollback(crm,journal)


if __name__=='__main__':
    main()

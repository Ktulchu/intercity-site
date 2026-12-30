"""Actual site + actual CRM HTTP workflow. Requires the isolated CRM overlay.

Run only after tests/fixture.php and clearing the site test cache. The operator
uses the native CRM form; no production/shared CRM address is accepted.
"""
import datetime
import html
from html.parser import HTMLParser
import http.cookiejar
import json
import re
import urllib.error
import urllib.parse
import urllib.request

SITE = 'http://127.0.0.1:8083'
CRM = 'http://127.0.0.1:8084'
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1
    print('PASS:', message, flush=True)


class StopRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, request, response, code, message, headers, new_url):
        return None


class Client:
    def __init__(self, base):
        if base not in [SITE, CRM]:
            raise RuntimeError('Isolated local endpoints only')
        self.base = base
        handlers = [urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())]
        if base == CRM:
            handlers.append(StopRedirect())
        self.opener = urllib.request.build_opener(*handlers)

    def request(self, path, data=None):
        if not path.startswith('/') or path.startswith('//'):
            raise RuntimeError('Relative paths only')
        request = urllib.request.Request(self.base + path, data=urllib.parse.urlencode(data, doseq=True).encode() if data is not None else None)
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode('utf-8'), response.geturl()


class Form(HTMLParser):
    """Successful controls from a named native form, including repeated names."""
    def __init__(self, body, marker):
        super().__init__(convert_charrefs=True)
        self.data = {}
        self.active = False
        self.marker = marker
        self.select = None
        self.textarea = None
        self.feed(body)

    def add(self, name, value):
        if name.endswith('[]'):
            self.data.setdefault(name, []).append(value)
        else:
            self.data[name] = value

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'form':
            self.active = (self.marker == 'default' and not attrs.get('action')) or (self.marker != 'default' and (self.marker in attrs.get('action', '') or attrs.get('id') == self.marker))
        if not self.active:
            return
        name = attrs.get('name')
        if tag == 'input' and name and 'disabled' not in attrs:
            if attrs.get('type') not in ['radio', 'checkbox'] or 'checked' in attrs:
                self.add(name, attrs.get('value', ''))
        elif tag == 'select':
            self.select = name if 'disabled' not in attrs else None
        elif tag == 'option' and self.select and 'selected' in attrs:
            self.add(self.select, attrs.get('value', ''))
        elif tag == 'textarea' and name:
            self.textarea = name
            self.data[name] = ''

    def handle_endtag(self, tag):
        if tag == 'form':
            self.active = False
        elif tag == 'select':
            self.select = None
        elif tag == 'textarea':
            self.textarea = None

    def handle_data(self, data):
        if self.textarea:
            self.data[self.textarea] += data


def token(body, name='_token'):
    match = re.search(r'name="' + re.escape(name) + r'"\s+value="([^"]*)"', body)
    if not match:
        raise AssertionError('missing CSRF token')
    return html.unescape(match[1])


def login(client, username):
    status, body, _ = client.request('/login')
    check(status == 200, 'login form ' + username)
    client.request('/login', {'_csrf_token': token(body, '_csrf_token'), '_username': username, '_password': 'LocalTestOnly!234'})


site, crm = Client(SITE), Client(CRM)
login(site, 'qa-partner')
login(crm, 'qa-admin')
flight = (datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=3))) + datetime.timedelta(days=7)).replace(hour=2, minute=0, second=0, microsecond=0)
flight_text = flight.strftime('%Y-%m-%dT%H:%M')
for count in [1, 3, 4, 8, 9, 99]:
    query = {'city1':996, 'city2':1, 'passenger':count, 'date':flight_text, 'type':3}
    site_status, site_body, _ = site.request('/guest/setprice?' + urllib.parse.urlencode(query))
    query = {'city1':996, 'city2':1, 'passengers':count, 'flight_datetime':flight_text, 'price_type':3, 'transfer_format':'individual'}
    crm_status, crm_body, _ = crm.request('/orders/price?' + urllib.parse.urlencode(query))
    expected, actual = json.loads(crm_body), json.loads(site_body)
    check(site_status == crm_status == 200 and (actual['price1'], actual['price2']) == (expected['price1'], expected['price2']), 'actual AJAX parity for passengers ' + str(count))

_, body, _ = site.request('/transfer/individual')
check('id="booking-vehicle-label"' in body and not re.search(r'<select[^>]+(?:id="booking-price_type"|name="booking\[price_type\]")', body), 'vehicle is displayed automatically without a selector')
payload = {'_token':token(body), '_submission':Form(body, 'individual-booking').data['_submission'], 'booking[city1]':'996', 'booking[city2]':'1', 'booking[price_type]':'3', 'booking[pasenger]':'3', 'booking[flight_datetime]':flight_text, 'booking[out]':'forged', 'booking[arrival]':'forged', 'booking[air]':'QA-CRM', 'booking[adres1]':'ISOLATED QA FROM', 'booking[adres2]':'ISOLATED QA TO', 'booking[person]':'ISOLATED QA', 'booking[phone]':'+70000000000', 'booking[email]':'qa-partner@example.invalid', 'booking[policy]':'1', 'booking[services][1]':'2', 'booking[note]':'ISOLATED CRM PARITY TEST'}
for index in range(3):
    payload[f'booking[passengers][{index}][name]'] = 'SYNTHETIC PASSENGER ' + str(index + 1)
    payload[f'booking[passengers][{index}][passport]'] = 'SYNTHETIC DOCUMENT'
status, preview, _ = site.request('/transfer/individual', payload)
check(status == 200 and 'Стоимость: 11000 ₽' in preview and 'К получению: 11000 ₽' in preview and 'Автомобиль: Легковой автомобиль' in preview, 'site preview uses CRM total and derived class')
confirm = Form(preview, 'default').data
status, saved, _ = site.request('/transfer/individual', confirm)
match = re.search(r'Заявка №(\d+) сохранена', saved)
check(status == 200 and match is not None, 'website creates order')
booking_id = int(match[1])
edit_path = f'/transfer/update?id={booking_id}'
status, edit_body, _ = site.request(edit_path)
edit_fields = Form(edit_body, 'individual-booking').data
edited_flight = (flight + datetime.timedelta(days=1)).strftime('%Y-%m-%dT%H:%M')
edit_payload = payload | {'_token':token(edit_body), '_submission':edit_fields['_submission'], '_version':edit_fields['_version'], 'booking[flight_datetime]':edited_flight}
status, edit_preview, _ = site.request(edit_path, edit_payload)
check(status == 200 and 'Стоимость: 11000 ₽' in edit_preview and 'К получению: 11000 ₽' in edit_preview, 'website edit preview uses same CRM calculation')
check(site.request(edit_path, Form(edit_preview, 'default').data)[0] == 200, 'website edit confirmed before acceptance')
path = f'/orders/{booking_id}/edit'
status, body, _ = crm.request(path)
check(status == 200, 'operator opens website order in actual CRM')
form = Form(body, path).data
check((form['price_type'], form['price1'], form['price2'], form['status']) == ('2','11000','11000','1'), 'CRM sees same price and pending status')
check(form['flight_datetime'] == edited_flight, 'CRM sees updated flight date from website edit')
check(form['service[Детское кресло]'] == '2', 'additional service transferred without surcharge')
check(form['passenger_passport[]'][0] == 'SYNTHETIC DOCUMENT', 'CRM reads website passenger document')
form['status'] = '5'
# Read the native edit form again to verify persisted values after redirect.
post_status, _, _ = crm.request(path, form)
check(post_status == 302, 'native operator acceptance redirects after successful save')
status, body, _ = crm.request(path)
accepted = Form(body, path).data
check(status == 200 and (accepted['status'], accepted['price1'], accepted['price2']) == ('5','11000','11000'), 'native CRM form accepts request without changing price')
check(site.request(f'/transfer/update?id={booking_id}')[0] == 403, 'website blocks editing after operator acceptance')
accepted['pasenger'] = '4'
accepted['passenger_name[]'].append('SYNTHETIC PASSENGER 4')
accepted['passenger_passport[]'].append('SYNTHETIC DOCUMENT')
check(crm.request(path, accepted)[0] == 302, 'native operator recalculation saves successfully')
status, body, _ = crm.request(path)
changed = Form(body, path).data
check(status == 200 and (changed['price_type'], changed['price1'], changed['price2']) == ('4','16000','16000'), 'native CRM recalculates at 3 to 4 threshold')
status, ticket, _ = site.request(f'/transfer/ticket-html?id={booking_id}')
check(status == 200 and '16000' in ticket, 'website reflects subsequent CRM recalculation')
check(changed['service[Детское кресло]'] == '2', 'CRM recalculation retains service without surcharge')
print(f'Completed {checks} actual site/CRM HTTP checks. Synthetic site_qa order: {booking_id}.', flush=True)

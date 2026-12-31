"""HTTP regression against the isolated tests/compose.yaml stack only."""
import datetime
import html
import http.cookiejar
import json
import os
import re
import time
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get('HTTP_TEST_BASE', 'http://127.0.0.1:8083')
MAIL = os.environ.get('HTTP_TEST_MAIL', 'http://127.0.0.1:8027')
assert BASE in ['http://127.0.0.1:8083', 'http://127.0.0.1:8085', 'http://127.0.0.1:18085']
assert MAIL in ['http://127.0.0.1:8027', 'http://127.0.0.1:8028']
checks = 0


def check(condition, name):
    global checks
    if not condition:
        raise AssertionError(name)
    checks += 1
    print('PASS:', name, flush=True)


class Client:
    def __init__(self):
        self.cookies = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(self.cookies))

    def request(self, path, data=None):
        request = urllib.request.Request(BASE + path, data=urllib.parse.urlencode(data).encode() if data is not None else None)
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read()
        return response.status, body.decode('utf-8', errors='replace'), response.geturl(), response.headers


def hidden(body, name):
    for tag in re.findall(r'<input\b[^>]*>', body):
        if re.search(r'\bname="' + re.escape(name) + '"', tag):
            value = re.search(r'\bvalue="([^"]*)"', tag)
            return html.unescape(value[1]) if value else ''
    raise AssertionError('missing form input ' + name)


def login(client, username='qa-partner', password='LocalTestOnly!234'):
    status, body, _, _ = client.request('/login')
    check(status == 200, 'login form')
    result = client.request('/login', {'_csrf_token': hidden(body, '_csrf_token'), '_username': username, '_password': password})
    # The account redesign sends a fresh login to the home page. Verify the
    # authenticated account explicitly rather than depending on that redirect.
    return client.request('/account') if urllib.parse.urlsplit(result[2]).path == '/' else result


def mail_messages():
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    with opener.open(MAIL + '/api/v1/messages', timeout=10) as response:
        return json.load(response)['messages']


def mail_text(subject_fragment, recipient):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    for _ in range(10):
        for message in mail_messages():
            if subject_fragment in message['Subject'] and any(to['Address'] == recipient for to in message['To']):
                with opener.open(MAIL + '/api/v1/message/' + message['ID'], timeout=10) as response:
                    return json.load(response)['Text']
        time.sleep(0.2)
    raise AssertionError('Expected email not delivered: ' + subject_fragment)


guest = Client()
for path in ['/', '/home', '/contact', '/kontakty', '/pravila', '/ceny', '/sitemap', '/sitemap.xml', '/site/confidecial', '/signup', '/individual-transfer', '/guest/print']:
    status, body, _, headers = guest.request(path)
    check(status == 200, 'public route ' + path)
    if path == '/':
        check('/css/site.css' in body and '/images/InterCity.png' in body and 'guest-layout' in body, 'legacy layout and branding')
    if path == '/sitemap.xml':
        check('application/xml' in headers['Content-Type'] and '/raspisanie' not in body and '/oplata' not in body, 'sitemap scope')
for path in ['/transfer/groupe', '/guest/pay?id=1', '/steps/pay?id=1', '/sberbank/default/create', '/guest/findreis', '/auxx/get-flight', '/raspisanie', '/oplata', '/admin', '/api/saldo']:
    status, body, _, _ = guest.request(path)
    check(status in [403, 404], 'excluded route ' + path)
status, _, _, _ = guest.request('/guest/create?type=1')
check(status == 200, 'legacy guest type leads to access page without a form')

partner = Client()
status, body, url, headers = login(partner)
check(status == 200 and '/account' in url and 'TEST ONLY 10' in body, 'existing CRM account login')
check('no-store' in headers.get('Cache-Control', ''), 'account private no-store')
row101 = next((row for row in re.findall(r'<tr>.*?</tr>', body, re.S) if re.search(r'<strong class="account-order-id">№ 101</strong>', row)), None)
check(row101 is not None and 'href=' not in row101 and 'Только чтение' in row101, 'historical group row has no actions')
check('qa-other' not in body, 'no other-account details in list')
for path in ['/transfer/update?id=103', '/transfer/ticket?id=103']:
    check(partner.request(path)[0] == 404, 'IDOR blocked ' + path)
check(partner.request('/transfer/update?id=102')[0] == 403, 'accepted edit blocked over HTTP')
check(partner.request('/transfer/ticket?id=101')[0] == 404, 'no historical group ticket page')
for username in ['qa-admin', 'qa-inactive', 'guest-system']:
    other = Client()
    status, body, url, _ = login(other, username)
    check('/login' in url and 'Неверный' in body, 'disallowed identity ' + username)
customer = Client()
check('/account' in login(customer, 'qa-customer')[2], 'legacy customer account supported')

flight = (datetime.datetime.now() + datetime.timedelta(days=6)).replace(hour=12, minute=0, second=0, microsecond=0).strftime('%Y-%m-%dT%H:%M')
payload = {'booking[city1]':'996','booking[city2]':'1','booking[price_type]':'2','booking[pasenger]':'1','booking[flight_datetime]':flight,'booking[air]':'QA321','booking[adres1]':'Тестовая улица 1','booking[adres2]':'Тестовая остановка','booking[person]':'HTTP TEST PASSENGER','booking[phone]':'+70000000000','booking[email]':'http-guest@example.invalid','booking[policy]':'1','booking[passengers][0][name]':'HTTP TEST PASSENGER','booking[passengers][0][passport]':'TEST DOCUMENT','booking[passengers][0][phone]':'','booking[passengers][0][birthday]':'2000-01-01','booking[services][1]':'1'}
for from_city, to_city, anchor, out, arrival in [
    (996, 1, '2027-01-01T02:00', '2026-12-31T17:00', '2026-12-31T23:00'),
    (1, 996, '2027-01-31T23:30', '2027-02-01T00:30', '2027-02-01T06:30'),
]:
    status, result, _, headers = partner.request('/guest/setcartime?' + urllib.parse.urlencode({'city1':from_city,'city2':to_city,'dateair':anchor}))
    check(status == 200 and json.loads(result) == {'out':out,'from':arrival,'arrival':arrival}, 'time API direction and date rollover ' + str(from_city))
    check('no-store' in headers.get('Cache-Control', ''), 'time API is never cached')
for case in json.load(open(os.path.join(os.path.dirname(__file__), 'fixtures', 'individual_transfer_times.json'), encoding='utf-8')):
    status, result, _, _ = partner.request('/guest/setcartime?' + urllib.parse.urlencode({'city1':case['city1'],'city2':case['city2'],'dateair':case['flight']}))
    check(status == 200 and json.loads(result)['out'] == case['out'] and json.loads(result)['arrival'] == case['arrival'], 'four-city time HTTP fixture ' + str(case))
for query in [{'city1':1,'city2':1,'dateair':flight}, {'city1':991,'city2':1,'dateair':flight}, {'city1':996,'city2':1,'dateair':'invalid'}]:
    check(partner.request('/guest/setcartime?' + urllib.parse.urlencode(query))[0] == 422, 'time API rejects invalid/manual input ' + str(query))
for client, retail_car in [(partner,11000),(customer,11000),(guest,11000)]:
    for vehicle, passengers, price in [(2,1,retail_car),(3,3,retail_car),(2,4,16000),(3,5,16000),(4,8,16000),(2,99,16000)]:
        for from_city,to_city in [(996,1),(1,996)]:
            query = {'city1':from_city,'city2':to_city,'date':flight,'type':vehicle,'passenger':passengers}
            status, result, _, headers = client.request('/guest/setprice?' + urllib.parse.urlencode(query))
            check(status == 200 and json.loads(result)['price'] == price and json.loads(result)['price2'] == price and json.loads(result)['price_type'] == (2 if passengers <= 3 else 4) and 'no-store' in headers.get('Cache-Control',''), 'quote API role/vehicle/capacity/direction ' + str(query))
for query in [{'city1':999999,'city2':1,'type':2,'passenger':1,'date':flight}, {'city1':996,'city2':996,'type':2,'passenger':5,'date':flight}]:
    check(partner.request('/guest/setprice?' + urllib.parse.urlencode(query))[0] == 422, 'quote API rejects invalid city/route')
_, body, _, _ = partner.request('/transfer/individual')
check(re.search(r'id="booking-transfer-times"\s+hidden style="display:none"', body) is not None, 'automatic time row hidden in server HTML before JavaScript')
check('/js/public.js?v=transfer-time-20261231' in body, 'versioned script bypasses previous service worker cache')
check('id="booking-date-modal"' in body and 'aria-labelledby="booking-date-title"' in body and 'Некорректная дата поездки' in body and 'data-dismiss="modal">Понятно</button>' in body, 'booking date notification reuses the local Bootstrap dialog')
check(re.search(r'<input type="hidden" id="booking-vehicle-label"', body) is not None, 'vehicle binding remains hidden')
check('booking-vehicle-help' not in body and 'id="booking-vehicle-name"' in body and 'id="booking-passenger-summary"' in body and 'Стоимость уточняется' in body, 'combined quote card replaces disabled vehicle field')
check(re.search(r'data-passenger="98"\s+hidden', body) is not None, 'inactive passenger rows hidden before JavaScript')
check(re.search(r'<input\s+disabled[^>]*id="passenger-98-name"', body) is not None, 'inactive passenger fields disabled before native validation')
for city1, city2, air, departure in [(996, 1, '2027-01-01T02:00', '2026-12-31T17:00'), (1, 996, '2027-01-31T23:30', '2027-02-01T00:30')]:
    status, body, _, _ = partner.request('/guest/setprice?' + urllib.parse.urlencode({'city1':city1,'city2':city2,'date':air,'out':'2000-01-01T00:00'}))
    check(status == 200 and json.loads(body)['departure'] == departure, 'quote API computes departure across midnight and ignores forged automatic time')
# Availability has its own machine code; manual routes require departure input.
for extra, code in [({}, 'invalid_parameters'), ({'out':'2027-01-03T22:00'}, 'tariff_not_found')]:
    status, body, _, _ = partner.request('/guest/setprice?' + urllib.parse.urlencode({'city1':991,'city2':1,'date':'2027-01-04T02:00',**extra}))
    check(status == 422 and json.loads(body)['code'] == code, 'explicit tariff absence versus invalid parameters')
status, body, _, _ = partner.request('/transfer/individual')
check('id="booking-tariff-modal"' in body and 'href="tel:+79109560033"' in body and 'На выбранную дату нет рейсов' in body and 'id="booking-submit"' in body, 'tariff dialog, dispatch telephone and submit control')
check('no-cache' in guest.request('/js/public.js?v=transfer-time-20261231')[3].get('Cache-Control',''), 'browser revalidates booking JavaScript')
services_tag = re.search(r'<details\b[^>]*id="account-services-details"[^>]*>', body)[0]
check(' open' not in services_tag and 'class="account-accordion"' in services_tag, 'services accordion is collapsed by default and shares passenger styles')
_, empty_edit, _, _ = partner.request('/transfer/update?id=104')
check(' open' not in re.search(r'<details\b[^>]*id="account-services-details"[^>]*>', empty_edit)[0], 'editing without services keeps accordion collapsed')
status, preview, _, _ = partner.request('/transfer/individual', payload | {'_token':hidden(body,'_token'),'_submission':hidden(body,'_submission'),'booking[out]':'','booking[arrival]':''})
check(status == 200 and 'Стоимость: 11000 ₽' in preview and 'Проверьте заявку' in preview, 'submit before async time/price completes reaches server review')
status, partner_saved, _, _ = partner.request('/transfer/individual', {'_token':hidden(preview,'_token'),'_submission':hidden(preview,'_submission'),'_preview':hidden(preview,'_preview')})
partner_booking_id = int(re.search(r'Заявка №(\d+) сохранена', partner_saved)[1])
status, services_edit, _, _ = partner.request('/transfer/update?id=' + str(partner_booking_id))
check(status == 200 and ' open' in re.search(r'<details\b[^>]*id="account-services-details"[^>]*>', services_edit)[0] and hidden(services_edit, 'booking[services][1]') == '1', 'editing with saved services opens accordion and retains quantity')
status, invalid_services, _, _ = partner.request('/transfer/update?id=' + str(partner_booking_id), payload | {'_token':hidden(services_edit,'_token'),'_submission':hidden(services_edit,'_submission'),'_version':hidden(services_edit,'_version'),'booking[services][1]':''})
check(status == 422 and ' open' in re.search(r'<details\b[^>]*id="account-services-details"[^>]*>', invalid_services)[0] and 'Проверьте количество услуг.' in invalid_services, 'server validation opens services accordion even for an empty quantity')
_, body, _, _ = partner.request('/transfer/individual?city=991')
check(re.search(r'id="booking-transfer-times"\s*>', body) is not None, 'manual route visible in server HTML')
for path in ['/guest/create?type=2','/steps/create','/steps/step1','/steps/step2','/steps/step3','/transfer/create','/transfer/individual']:
    status, page, url, headers = guest.request(path)
    check(status == 200 and '/individual-transfer' in url and 'id="individual-booking"' not in page and 'no-store' in headers.get('Cache-Control',''), 'old guest GET cannot open booking form ' + path)
    for post in [payload, {'_token':'stale-csrf','_submission':'stale-nonce','_preview':'stale-confirmation'}, {'_method':'GET'}]:
        status, denied, _, _ = guest.request(path, post)
        check(status == 403 and json.loads(denied)['code'] == 'authentication_required', 'anonymous preview/confirm/method override rejected ' + path)
for path in ['/', '/individual-transfer', '/guest']:
    status, page, _, _ = guest.request(path)
    check(status == 200 and not re.search(r'href="/(?:guest/create|steps/(?:create|step[123])|transfer/(?:create|individual))(?:[/?"]|$)',page), 'no public guest booking links ' + path)
_, page, _, _ = guest.request('/individual-transfer')
check('href="https://max.ru/id442500019095_bot"' in page and 'api.qrserver.com/v1/create-qr-code/' in page and 'https%3A%2F%2Fmax.ru%2Fid442500019095_bot' in page and 'Для юридических лиц и ИП' in page and 'href="/login"' in page and 'href="/signup"' in page, 'existing MAX link and QR plus company login/registration')
check(partner.request('/transfer/individual', payload | {'_token':'invalid','_submission':'invalid'})[0] == 400, 'authorized booking retains CSRF validation')
check('http://localhost:8080/orders/'+str(partner_booking_id)+'/edit' in mail_text('Заявка с публичного сайта №'+str(partner_booking_id),'office@example.invalid'), 'operator email opens native CRM detail')
status, body, _, headers = partner.request('/transfer/ticket?id=' + str(partner_booking_id))
check(status == 200 and 'application/pdf' in headers.get('Content-Type','') and body.startswith('%PDF'), 'authorized PDF generation')
# Legacy multi-step URLs remain usable only after authentication.
steps = partner
_, body, _, _ = steps.request('/steps/step1')
route_fields = {key:value for key,value in payload.items() if key in ['booking[city1]','booking[city2]','booking[price_type]','booking[adres1]','booking[adres2]']}
status, body, url, _ = steps.request('/steps/step1', route_fields | {'_token':hidden(body,'_token'),'_submission':hidden(body,'_submission')})
check(status == 200 and '/steps/step2' in url, 'authorized legacy step 1 persists route')
trip_fields = {key:value for key,value in payload.items() if key not in route_fields and key != 'booking[policy]'}
status, body, url, _ = steps.request('/steps/step2', trip_fields | {'_token':hidden(body,'_token'),'_submission':hidden(body,'_submission')})
check(status == 200 and '/steps/step3' in url, 'authorized legacy step 2 validates trip')
status, review, _, _ = steps.request('/steps/step3', {'_token':hidden(body,'_token'),'_submission':hidden(body,'_submission'),'booking[policy]':'1'})
check(status == 200 and '11000' in review, 'authorized legacy step 3 previews server price')
status, body, url, _ = steps.request('/steps/step3', {'_token':hidden(review,'_token'),'_submission':hidden(review,'_submission'),'_preview':hidden(review,'_preview')})
check(status == 200 and '/user/orders' in url, 'authorized legacy stepped booking completes')

# Even a genuine, unexpired confirmation cannot be used after logout.
expired = Client()
login(expired)
_, page, _, _ = expired.request('/transfer/individual')
_, review, _, _ = expired.request('/transfer/individual', payload | {'_token':hidden(page,'_token'),'_submission':hidden(page,'_submission')})
stale_confirm = {'_token':hidden(review,'_token'),'_submission':hidden(review,'_submission'),'_preview':hidden(review,'_preview')}
expired.request('/logout', {'_csrf_token':hidden(review,'_csrf_token')})
status, denied, _, _ = expired.request('/transfer/individual', stale_confirm)
check(status == 403 and json.loads(denied)['code'] == 'authentication_required', 'genuine confirmation is rejected after logout')
for client in [guest, partner]:
    for path in ['/steps/setprice','/guest/setprice']:
        status, result, _, _ = client.request(path + '?' + urllib.parse.urlencode({'city1':996,'city2':1,'date':flight,'passenger':1}))
        check(status == 200 and json.loads(result)['price'] == 11000, 'shared AJAX quote preserved ' + path)
    for path in ['/guest/setcartime','/steps/setcartime','/api/setcar']:
        status, result, _, _ = client.request(path + '?' + urllib.parse.urlencode({'city1':996,'city2':1,'dateair':flight}))
        check(status == 200 and 'out' in json.loads(result), 'shared AJAX time preserved ' + path)

_, body, _, _ = partner.request('/profile')
profile = {'profile['+field+']':hidden(body,'profile['+field+']') for field in ['name','phone','email','company_name','inn','ogrn','boss','boss_name']}
profile['profile[name]']='HTTP UPDATED PARTNER'
status, body, _, _ = partner.request('/profile',profile | {'_token':hidden(body,'_token'),'profile[role]':'20','profile[price_type]':'2'})
check(status == 200 and 'HTTP UPDATED PARTNER' in body, 'own profile changes persist')
_, body, _, _ = partner.request('/user/payment')
check('Сверка' in body, 'own financial statement rendered')
_, body, _, _ = Client().request('/contact')
contact = Client()
_, body, _, _ = contact.request('/contact')
status, body, _, _ = contact.request('/contact', {'_token':hidden(body,'_token'),'contact[name]':'HTTP TEST','contact[email]':'contact@example.invalid','contact[subject]':'HTTP CONTACT TEST','contact[body]':'TEST ONLY'})
check(status == 200 and 'обращение принято' in body, 'contact form accepted')

check('TEST ONLY' in mail_text('HTTP CONTACT TEST','office@example.invalid'), 'contact form delivered through SMTP')

email = 'registration-' + str(time.time_ns()) + '@example.invalid'
new = Client()
_, body, _, _ = new.request('/signup')
signup = {'_token':hidden(body,'_token'),'signup[name]':'HTTP TEST ORGANIZATION','signup[inn]':'0000000000','signup[ogrn]':'0000000000000','signup[phone]':'+70000000000','signup[email]':email,'signup[password]':'LocalTestOnly!234','signup[password_repeat]':'LocalTestOnly!234','signup[policy]':'1'}
status, body, url, _ = new.request('/signup', signup)
check(status == 200 and '/resend-verification-email' in url, 'partner registration and company persisted')
text = mail_text('Подтверждение email', email)
link = re.search(r'http://localhost:' + urllib.parse.urlsplit(BASE).netloc.split(':')[-1] + r'(/user/verify-email\?token=\S+)', text)[1]
check(new.request(link)[0] == 200, 'verification link works')
check('/login' in login(Client(), email)[2], 'verification alone does not activate partner')

resetter = Client()
_, body, _, _ = resetter.request('/user/password-reset')
resetter.request('/user/password-reset', {'_token':hidden(body,'_token'),'email':'qa-other@example.invalid'})
text = mail_text('Восстановление пароля', 'qa-other@example.invalid')
link = re.search(r'http://localhost:' + urllib.parse.urlsplit(BASE).netloc.split(':')[-1] + r'(/user/reset-password\?token=\S+)', text)[1]
_, body, _, _ = resetter.request(link)
post = {'_token':hidden(body,'_token'),'password':'UpdatedLocalTest!234','password_repeat':'UpdatedLocalTest!234'}
check('/login' in resetter.request(link,post)[2], 'legacy-compatible password reset')
check(resetter.request(link,post)[0] == 422, 'password reset token consumed once')
check('/account' in login(Client(),'qa-other','UpdatedLocalTest!234')[2], 'new password authenticates')

for path in ['/manifest.webmanifest','/sw.js','/icons/icon-192.png','/icons/icon-512.png','/offline.html']:
    check(guest.request(path)[0] == 200, 'PWA asset ' + path)
_, sw, _, _ = guest.request('/sw.js')
check("event.request.method!=='GET'" in sw and "url.search||!ASSETS.includes(url.pathname)" in sw and 'cache.put' not in sw, 'service worker caches only fixed static assets')
check(guest.request('/.env')[0] in [403,404], 'environment file unavailable')
check(guest.request('/javascript/Ko.php')[0] == 404, 'legacy PHP asset unavailable')
print('Completed', checks, 'real HTTP assertions.', flush=True)

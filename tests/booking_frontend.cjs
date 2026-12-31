// Deterministic races: intentionally let aborted requests finish decoding.
// No DOM packages or real network required. Run: node tests/booking_frontend.cjs
const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');

function setup(from='996',to='1',nowText='2026-12-30T12:00:00Z') {
  const elements={}, events={}, pending=[], timers=new Map(), modalEvents={}, modals=[];let sequence=0, now=Date.parse(nowText);
  class ClockDate extends Date {
    constructor(...args){super(...(args.length?args:[now]));}
    static now(){return now;}
  }
  const element=(value='')=>({value,hidden:false,required:false,style:{},dataset:{},listeners:{},textContent:'',
    addEventListener(name,fn){this.listeners[name]=fn;},querySelectorAll(){return [];},
    focus(){this.focused=true;},setAttribute(name,value){this[name]=value;},removeAttribute(name){delete this[name];}});
  for(const [id,value] of Object.entries({city1:from,city2:to,flight_datetime:'2027-01-02T02:00',out:'old',arrival:'old',price_type:'2','vehicle-label':'','vehicle-name':'','passenger-summary':'',pasenger:'1'})) elements['booking-'+id]=element(value);
  for(const id of ['individual-booking','booking-transfer-times','time-message','quote-message','quote-error','booking-date-modal','booking-tariff-modal','booking-submit']) elements[id]=element();
  elements['individual-booking'].dataset.automaticCities=JSON.stringify([1,990,996,997,2530]);
  const jquery=dialog=>({on:(name,fn)=>{modalEvents[Object.keys(elements).find(k=>elements[k]===dialog)+name]=fn;},modal:options=>modals.push({dialog,options})});jquery.fn={modal(){}};
  const service=element('0');
  elements['individual-booking'].querySelectorAll=selector=>selector.startsWith('[name^=')?[service]:[];
  const document={getElementById:id=>elements[id]||null,querySelector:()=>null,
    addEventListener:(name,fn)=>{events[name]=fn;},body:{classList:{contains:()=>true}}};
  const context={document,navigator:{onLine:true,userAgent:''},window:{jQuery:jquery,addEventListener(){},matchMedia:()=>({matches:false})},Date:ClockDate,Intl,
    URLSearchParams,AbortController,setTimeout:fn=>{timers.set(++sequence,fn);return sequence;},clearTimeout:id=>timers.delete(id),
    fetch:(url,options)=>new Promise((resolve,reject)=>pending.push({url,options,resolve,reject}))};
  vm.runInNewContext(fs.readFileSync(process.env.BOOKING_JS||'public/js/public.js','utf8'),context);
  events.DOMContentLoaded();
  return {elements,pending,service,modals,advance(ms){now+=ms;},closeModal(id='booking-date-modal'){modalEvents[id+'hidden.bs.modal']();},
    submit(){let blocked=false;elements['individual-booking'].listeners.submit({preventDefault(){blocked=true;}});return blocked;},
    invalid(target){events.invalid({target});},flush(){for(const [id,fn] of timers){timers.delete(id);fn();}},
    change(id,value,event='input'){const e=elements['booking-'+id];e.value=value;e.listeners[event]({type:event});}};
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function reply(request,body,ok=true,status=ok?200:422){request.resolve({ok,status,json:async()=>body});await tick();}

async function startPrice(s, result={out:'2027-01-01T17:00',arrival:'2027-01-01T23:00'}) {
  const time=s.pending.at(-1);
  assert.ok(time.url.startsWith('/guest/setcartime'));
  await reply(time,result);
  const price=s.pending.at(-1);
  assert.ok(price.url.startsWith('/guest/setprice'));
  return price;
}

test('past Moscow flight cancels the pending quote and warns once per invalid date',async()=>{
 const s=setup();s.flush();const price=await startPrice(s);await reply(price,{price:11000});
 s.change('flight_datetime','2026-12-30T14:59','change');s.flush();
 assert.equal(s.elements['quote-message'].textContent,'Стоимость уточняется');assert.equal(s.elements['booking-out'].value,'');
 assert.equal(s.modals.length,1);assert.ok(s.pending.every(r=>r.options.signal.aborted));assert.equal(s.submit(),true);
 s.closeModal();assert.equal(s.elements['booking-flight_datetime'].focused,true);
 s.change('pasenger','3','change');s.flush();assert.equal(s.modals.length,1);
});

test('Moscow comparison is independent of the device zone, including crossing New Year',()=>{
  const previous=process.env.TZ;
  try {
    for(const zone of ['Pacific/Honolulu','Asia/Tokyo','UTC']) {
      process.env.TZ=zone;
      const past=setup('1','996','2026-12-31T21:30:00Z');
      past.change('flight_datetime','2026-12-31T23:59','change');past.flush();
      assert.equal(past.pending.length,0,zone);assert.equal(past.modals.length,1,zone);
      const future=setup('1','996','2026-12-31T21:30:00Z');
      future.change('flight_datetime','2027-01-01T00:31','change');future.flush();
      assert.equal(future.pending.length,1,zone);assert.equal(future.modals.length,0,zone);
    }
  } finally {if(previous===undefined) delete process.env.TZ;else process.env.TZ=previous;}
});

test('incomplete and impossible dates do not send calculation requests or show a past-date dialog',()=>{
  for(const date of ['','2027','2027-02-29T10:00','2027-01-01T24:00']) {
    const s=setup();s.change('flight_datetime',date,'change');s.flush();
    assert.equal(s.pending.length,0);assert.equal(s.modals.length,0);
    assert.equal(s.elements['quote-message'].textContent,'Стоимость уточняется');
  }
});

test('past calculated departure blocks price lookup and submission',async()=>{
 const s=setup();s.change('flight_datetime','2026-12-30T16:00','change');s.flush();
 await reply(s.pending[0],{out:'2026-12-30T07:00',arrival:'2026-12-30T13:00'});s.flush();
 assert.equal(s.pending.length,1);assert.ok(s.elements['time-message'].textContent.includes('отправления'));
 assert.equal(s.elements['booking-out'].value,'');assert.equal(s.modals.length,1);assert.equal(s.submit(),true);
});

test('a late quote cannot restore price after a past date; corrected dates re-arm the warning',async()=>{
 const s=setup();s.flush();const oldPrice=await startPrice(s);
 s.change('flight_datetime','2026-12-30T14:59','change');s.flush();await reply(oldPrice,{price:99999});
 assert.equal(s.elements['quote-message'].textContent,'Стоимость уточняется');s.closeModal();
 s.change('flight_datetime','2027-01-02T02:00','change');s.flush();const price=await startPrice(s);await reply(price,{price:11000});
 assert.equal(s.submit(),false);s.change('flight_datetime','2026-12-29T12:00','change');s.flush();assert.equal(s.modals.length,2);
});

test('manual departure is also validated before requests and focus returns to its date field',()=>{
  const s=setup('991','1');s.change('out','2026-12-30T14:59','blur');s.flush();
  assert.equal(s.pending.length,0);assert.equal(s.modals.length,1);assert.equal(s.submit(),true);
  s.closeModal();assert.equal(s.elements['booking-out'].focused,true);
});

test('clock passing the selected time during debounce or the time request invalidates the date',async()=>{
 const before=setup('1','996','2026-12-30T11:59:59Z');before.change('flight_datetime','2026-12-30T15:00','change');before.advance(2000);before.flush();
 assert.equal(before.pending.length,0);assert.equal(before.modals.length,1);
 const during=setup('1','996','2026-12-30T11:59:59Z');during.change('flight_datetime','2026-12-30T15:00','change');during.flush();during.advance(2000);
 await reply(during.pending[0],{out:'2026-12-30T16:00',arrival:'2026-12-30T22:00'});during.flush();
 assert.equal(during.pending.length,1);assert.equal(during.modals.length,1);
});

test('time errors stop price lookup; quote errors stay distinct from date errors',async()=>{
 const s=setup();s.flush();await reply(s.pending[0],{error:'API error'},false);assert.equal(s.pending.length,1);assert.equal(s.submit(),true);
 const other=setup();other.flush();const price=await startPrice(other);await reply(price,{error:'Нет тарифа'},false);
 assert.equal(other.modals.length,0);assert.ok(other.elements['quote-error'].textContent.includes('Не удалось рассчитать стоимость'));
 assert.equal(other.elements['booking-flight_datetime']['aria-invalid'],undefined);assert.equal(other.submit(),true);
});

test('native validation reveals the corresponding shared account accordion',()=>{
  const s=setup();
  for(const id of ['account-passenger-details','account-services-details']) {
    const panel={id,open:false};
    s.invalid({closest:selector=>{assert.equal(selector,'.account-accordion');return panel;}});
    assert.equal(panel.open,true);
  }
  s.invalid({closest:()=>null});
});

test('CRM class threshold and full passenger range override the hidden client vehicle',()=>{
  const s=setup();
  for(const [count,type,name] of [['1','2','Легковой автомобиль'],['3','2','Легковой автомобиль'],['4','4','Микроавтобус'],['99','4','Микроавтобус'],['3','2','Легковой автомобиль']]) {
    s.elements['booking-price_type'].value='3';s.change('pasenger',count);
    assert.equal(s.elements['booking-price_type'].value,type);
    assert.equal(s.elements['booking-vehicle-label'].value,name);
    assert.equal(s.elements['booking-vehicle-name'].textContent,name);
    assert.equal(s.elements['booking-passenger-summary'].textContent,'Пассажиров: '+count);
    assert.equal(s.elements['booking-pasenger'].max,'99');
  }
  s.change('pasenger','100');assert.equal(s.elements['booking-pasenger'].value,'99');
});

test('automatic directions hide controls but preserve enabled named inputs; manual routes stay visible',()=>{
  for(const [from,to,hidden] of [['996','1',true],['1','996',true],['2530','1',true],['990','1',true],['1','997',true],['991','1',false],['990','997',false],['1','1',false]]) {
    const s=setup(from,to);
    assert.equal(s.elements['booking-transfer-times'].hidden,hidden);
    assert.equal(s.elements['booking-out'].required,!hidden);
    assert.equal(s.elements['booking-out'].disabled,undefined);
  }
});
test('all supported cities calculate time before price and clear values on route/date changes',async()=>{
 for(const city of ['990','997','2530','996']) for(const [from,to] of [[city,'1'],['1',city]]) {
  const s=setup(from,to);s.flush();assert.equal(s.pending.length,1);assert.equal(s.submit(),true);
  const price=await startPrice(s);assert.equal(s.pending.length,2);await reply(price,{price:10000});assert.equal(s.submit(),false);
  const params=new URL(s.pending[0].url,'http://test').searchParams;assert.equal(params.get('city1'),from);assert.equal(params.get('city2'),to);
  s.change('flight_datetime','2027-01-03T03:00');assert.equal(s.elements['booking-out'].value,'');assert.equal(s.elements['booking-arrival'].value,'');assert.equal(s.submit(),true);
  assert.ok(s.pending.every(r=>r.options.signal.aborted));
 }
});

test('stale time cannot trigger price; stale quote cannot replace the newest quote',async()=>{
 const s=setup();s.flush();const old=s.pending[0];s.change('city1','990');s.flush();
 await reply(old,{out:'2027-01-01T17:00',arrival:'2027-01-01T23:00'});assert.equal(s.pending.length,2);
 const stalePrice=await startPrice(s);s.change('city1','997');s.flush();const freshPrice=await startPrice(s);
 await reply(freshPrice,{price:16000});await reply(stalePrice,{price:111});assert.ok(s.elements['quote-message'].textContent.includes('16000'));
 assert.equal(s.submit(),false);
});

test('switch to manual and empty flight ignore late automatic results',async()=>{
 const s=setup();s.flush();s.change('city1','991');await reply(s.pending[0],{out:'stale',arrival:'stale'});
 assert.equal(s.elements['booking-transfer-times'].hidden,false);assert.equal(s.elements['booking-out'].value,'');
 s.elements['booking-out'].value='2027-01-02T00:00';s.change('flight_datetime','');s.flush();
 assert.equal(s.elements['booking-out'].value,'2027-01-02T00:00');assert.equal(s.pending.length,1);
});

test('network or malformed time blocks price; passenger changes refresh the full chain',async()=>{
 for(const body of [{error:'failure'},{out:'invalid',arrival:'invalid'},{out:'2027-01-01T17:00',arrival:'2027-01-01T16:00'}]) {
  const s=setup();s.flush();await reply(s.pending[0],body);assert.equal(s.pending.length,1);assert.equal(s.submit(),true);assert.equal(s.elements['booking-out'].value,'');
 }
 const s=setup();s.flush();s.pending[0].reject(new Error('offline'));await tick();assert.equal(s.pending.length,1);assert.equal(s.submit(),true);
 s.change('pasenger','5');s.flush();const price=await startPrice(s);const params=new URL(price.url,'http://test').searchParams;
 assert.equal(params.has('type'),false);assert.equal(params.get('passenger'),'5');assert.equal(s.elements['booking-price_type'].value,'4');
});

test('service worker revalidates fixed assets, bypasses API/versioned URLs/POST and removes old caches',async()=>{
  const handlers={},deleted=[],fetches=[],cacheHits=[];
  const context={URL,Promise,self:{location:{origin:'http://test'},clients:{claim:async()=>{}},skipWaiting:async()=>{},addEventListener:(name,fn)=>handlers[name]=fn},
    caches:{keys:async()=>['intercity-static-v4','intercity-static-v5','intercity-static-v6','other'],delete:async key=>deleted.push(key),match:async req=>{cacheHits.push(req);return 'offline';}},
    fetch:async(req,options)=>{fetches.push(options);return 'fresh';}};
  vm.runInNewContext(fs.readFileSync('public/sw.js','utf8'),context);
  let promise;handlers.activate({waitUntil:p=>promise=p});await promise;
  assert.deepEqual(deleted,['intercity-static-v4','intercity-static-v5']);
  const event=(path,method='GET',mode='cors')=>({request:{url:'http://test'+path,method,mode},respondWith:p=>promise=p});
  for(const path of ['/guest/setprice?city1=996','/guest/setcartime?city1=1','/js/public.js?v=new']){promise=null;handlers.fetch(event(path));assert.equal(promise,null);}
  handlers.fetch(event('/js/public.js'));assert.equal(await promise,'fresh');assert.equal(fetches[0].cache,'no-cache');assert.equal(cacheHits.length,0);
  for(const path of ['/guest/create?type=2','/steps/step1','/steps/step2','/steps/step3','/transfer/individual']) {
    handlers.fetch(event(path,'GET','navigate'));assert.equal(await promise,'fresh');assert.equal(fetches.at(-1).cache,'no-store');
  }
  context.fetch=async()=>{throw new Error('offline');};handlers.fetch(event('/js/public.js'));assert.equal(await promise,'offline');
  cacheHits.length=0;handlers.fetch(event('/guest/create','GET','navigate'));assert.equal(await promise,'offline');
  assert.deepEqual(cacheHits,['/offline.html']); // Never return a cached guest form.
  promise=null;handlers.fetch(event('/transfer/individual','POST'));assert.equal(promise,null);
});


test('confirmed missing tariff blocks submit and deduplicates all previously warned trip keys',async()=>{
 const s=setup();s.flush();let price=await startPrice(s);await reply(price,{price:11000});assert.equal(s.submit(),false);
 for(const [count,notices] of [['4',1],['4',1],['3',2],['4',2]]) {
  s.change('pasenger',count,'change');s.flush();price=await startPrice(s);await reply(price,{code:'tariff_not_found'},false);
  assert.equal(s.modals.length,notices);assert.equal(s.submit(),true);s.closeModal('booking-tariff-modal');
 }
 s.change('flight_datetime','2027-01-04T02:00','change');s.flush();price=await startPrice(s,{out:'2027-01-03T17:00',arrival:'2027-01-03T23:00'});await reply(price,{price:16000});assert.equal(s.submit(),false);
});

test('server and malformed quote responses never become missing-tariff notices',async()=>{
 for(const [body,ok,status] of [[{code:'tariff_not_found'},false,500],[{error:'validation'},false,422],[{price:null},true,200]]) {
  const s=setup();s.flush();const price=await startPrice(s);await reply(price,body,ok,status);assert.equal(s.modals.length,0);assert.equal(s.submit(),true);
 }
 const s=setup();s.flush();const price=await startPrice(s);price.reject(new Error('offline'));await tick();assert.equal(s.modals.length,0);assert.equal(s.submit(),true);
});

test('stale missing tariff cannot replace a newer quote; past server departure takes precedence',async()=>{
 const s=setup();s.flush();const old=await startPrice(s);s.change('pasenger','4');s.flush();const fresh=await startPrice(s);await reply(fresh,{price:16000});
 await reply(old,{code:'tariff_not_found'},false);assert.equal(s.modals.length,0);assert.equal(s.submit(),false);
 const past=setup();past.change('flight_datetime','2026-12-30T16:00','change');past.flush();const quote=await startPrice(past,{out:'2026-12-30T15:30',arrival:'2026-12-30T21:30'});
 await reply(quote,{code:'tariff_not_found',departure:'2026-12-30T07:00'},false);past.flush();assert.equal(past.modals.length,1);assert.equal(past.modals[0].dialog,past.elements['booking-date-modal']);
});

test('manual tariff lookup waits for and transmits departure time',async()=>{
  const s=setup('991','1');s.flush();assert.equal(s.pending.length,0);
  s.change('out','2027-01-01T22:00','change');s.flush();assert.equal(s.pending.length,1);
  assert.equal(new URL(s.pending[0].url,'http://test').searchParams.get('out'),'2027-01-01T22:00');
  await reply(s.pending[0],{code:'tariff_not_found'},false);s.closeModal('booking-tariff-modal');
  assert.equal(s.elements['booking-out'].focused,true);assert.equal(s.submit(),true);
});

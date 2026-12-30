// Deterministic races: intentionally let aborted requests finish decoding.
// No DOM packages or real network required. Run: node tests/booking_frontend.cjs
const {test}=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');

function setup(from='996',to='1') {
  const elements={}, events={}, pending=[], timers=new Map();let sequence=0;
  const element=(value='')=>({value,hidden:false,required:false,style:{},dataset:{},listeners:{},textContent:'',
    addEventListener(name,fn){this.listeners[name]=fn;},querySelectorAll(){return [];}});
  for(const [id,value] of Object.entries({city1:from,city2:to,flight_datetime:'2027-01-02T02:00',out:'old',arrival:'old',price_type:'2','vehicle-label':'','vehicle-name':'','passenger-summary':'',pasenger:'1'})) elements['booking-'+id]=element(value);
  for(const id of ['individual-booking','booking-transfer-times','time-message','quote-message','quote-error']) elements[id]=element();
  const service=element('0');
  elements['individual-booking'].querySelectorAll=selector=>selector.startsWith('[name^=')?[service]:[];
  const document={getElementById:id=>elements[id]||null,querySelector:()=>null,
    addEventListener:(name,fn)=>{events[name]=fn;},body:{classList:{contains:()=>true}}};
  const context={document,navigator:{onLine:true,userAgent:''},window:{addEventListener(){},matchMedia:()=>({matches:false})},
    URLSearchParams,AbortController,setTimeout:fn=>{timers.set(++sequence,fn);return sequence;},clearTimeout:id=>timers.delete(id),
    fetch:(url,options)=>new Promise((resolve,reject)=>pending.push({url,options,resolve,reject}))};
  vm.runInNewContext(fs.readFileSync(process.env.BOOKING_JS||'public/js/public.js','utf8'),context);
  events.DOMContentLoaded();
  return {elements,pending,service,invalid(target){events.invalid({target});},flush(){for(const [id,fn] of timers){timers.delete(id);fn();}},change(id,value,event='input'){const e=elements['booking-'+id];e.value=value;e.listeners[event]();}};
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));
async function reply(request,body,ok=true){request.resolve({ok,json:async()=>body});await tick();}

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
  for(const [from,to,hidden] of [['996','1',true],['1','996',true],['2530','1',false],['1','1',false]]) {
    const s=setup(from,to);
    assert.equal(s.elements['booking-transfer-times'].hidden,hidden);
    assert.equal(s.elements['booking-out'].required,!hidden);
    assert.equal(s.elements['booking-out'].disabled,undefined);
  }
});
test('time and price start in parallel; changing input immediately clears stale values and aborts both requests',async()=>{
  const s=setup();s.flush();assert.equal(s.pending.length,2);
  await reply(s.pending[0],{out:'2027-01-01T17:00',arrival:'2027-01-01T23:00'});
  assert.equal(s.elements['time-message'].textContent,'');
  await reply(s.pending[1],{price:10000});
  s.change('flight_datetime','2027-01-03T03:00');
  assert.equal(s.elements['booking-out'].value,'');
  assert.ok(!s.elements['quote-message'].textContent.includes('10000'));
  assert.ok(s.pending.every(r=>r.options.signal.aborted));
});
test('responses decoded after a newer change cannot write during debounce or overwrite newer results',async()=>{
  const s=setup();s.flush();
  s.change('flight_datetime','2027-01-04T03:00');
  await reply(s.pending[0],{out:'stale',arrival:'stale'});
  await reply(s.pending[1],{price:111});
  assert.equal(s.elements['booking-out'].value,'');
  assert.ok(!s.elements['quote-message'].textContent.includes('111'));
  s.flush();await reply(s.pending[3],{price:13000});await reply(s.pending[2],{out:'2027-01-03T18:00',arrival:'2027-01-04T00:00'});
  assert.equal(s.elements['booking-out'].value,'2027-01-03T18:00');
  assert.ok(s.elements['quote-message'].textContent.includes('13000'));
  const late=setup();late.flush();late.change('flight_datetime','2027-01-04T03:00');late.flush();
  await reply(late.pending[2],{out:'2027-01-03T18:00',arrival:'2027-01-04T00:00'});
  await reply(late.pending[3],{price:16000});
  await reply(late.pending[0],{out:'stale',arrival:'stale'});
  await reply(late.pending[1],{price:111});
  assert.equal(late.elements['booking-out'].value,'2027-01-03T18:00');
  assert.ok(late.elements['quote-message'].textContent.includes('16000'));
});
test('switch to manual, empty date and stale error responses never restore automatic values',async()=>{
  const s=setup();s.flush();s.change('city1','2530');
  await reply(s.pending[0],{out:'stale',arrival:'stale'});
  assert.equal(s.elements['booking-transfer-times'].hidden,false);
  assert.equal(s.elements['booking-out'].value,'');
  s.elements['booking-out'].value='2027-01-02T00:00';
  s.change('flight_datetime','');
  await reply(s.pending[1],{error:'old error'},false);
  assert.equal(s.elements['booking-out'].value,'2027-01-02T00:00');
  assert.ok(!s.elements['quote-message'].textContent.includes('old error'));
  s.flush();assert.equal(s.pending.length,2);
});
test('API failure clears automatic values and allows server review; passenger changes determine vehicle and refresh quote',async()=>{
  const s=setup();s.flush();
  await reply(s.pending[0],{error:'failure'},false);await reply(s.pending[1],{error:'Нет тарифа'},false);
  assert.equal(s.elements['booking-out'].value,'');
  assert.ok(s.elements['time-message'].textContent.includes('сервером'));
  assert.equal(s.elements['quote-message'].textContent,'Стоимость уточняется');
  assert.ok(s.elements['quote-error'].textContent.includes('Нет тарифа'));
  assert.equal(s.elements['quote-error'].hidden,false);
  // There is no client-side submit lock; a POST always reaches server validation.
  assert.equal(s.elements['individual-booking'].listeners.submit,undefined);
  s.change('pasenger','5');s.service.listeners.input();s.flush();
  assert.equal(s.elements['quote-error'].hidden,true);
  const params=new URL(s.pending.at(-1).url,'http://test').searchParams;
  assert.equal(params.has('type'),false);assert.equal(params.get('passenger'),'5');assert.equal(s.elements['booking-price_type'].value,'4');
  const offline=setup();offline.flush();offline.pending.forEach(r=>r.reject(new Error('Network unavailable')));await tick();
  assert.equal(offline.elements['booking-out'].value,'');
  assert.ok(offline.elements['time-message'].textContent.includes('сервером'));
  assert.equal(offline.elements['quote-message'].textContent,'Стоимость уточняется');
  assert.ok(offline.elements['quote-error'].textContent.includes('перед подтверждением'));
});

test('service worker revalidates fixed assets, bypasses API/versioned URLs/POST and removes old caches',async()=>{
  const handlers={},deleted=[],fetches=[],cacheHits=[];
  const context={URL,Promise,self:{location:{origin:'http://test'},clients:{claim:async()=>{}},skipWaiting:async()=>{},addEventListener:(name,fn)=>handlers[name]=fn},
    caches:{keys:async()=>['intercity-static-v4','other'],delete:async key=>deleted.push(key),match:async req=>{cacheHits.push(req);return 'offline';}},
    fetch:async(req,options)=>{fetches.push(options);return 'fresh';}};
  vm.runInNewContext(fs.readFileSync('public/sw.js','utf8'),context);
  let promise;handlers.activate({waitUntil:p=>promise=p});await promise;
  assert.deepEqual(deleted,['intercity-static-v4']);
  const event=(path,method='GET',mode='cors')=>({request:{url:'http://test'+path,method,mode},respondWith:p=>promise=p});
  for(const path of ['/guest/setprice?city1=996','/guest/setcartime?city1=1','/js/public.js?v=new']){promise=null;handlers.fetch(event(path));assert.equal(promise,null);}
  handlers.fetch(event('/js/public.js'));assert.equal(await promise,'fresh');assert.equal(fetches[0].cache,'no-cache');assert.equal(cacheHits.length,0);
  context.fetch=async()=>{throw new Error('offline');};handlers.fetch(event('/js/public.js'));assert.equal(await promise,'offline');
  promise=null;handlers.fetch(event('/transfer/individual','POST'));assert.equal(promise,null);
});

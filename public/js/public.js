'use strict';
document.addEventListener('DOMContentLoaded', () => {
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').then(() => navigator.serviceWorker.ready).then(() => { document.documentElement.dataset.pwaState='ready'; }).catch(() => { document.documentElement.dataset.pwaState='unavailable'; });
  let installPrompt;
  const install = document.getElementById('pwa-install');
  window.addEventListener('beforeinstallprompt', event => { event.preventDefault(); installPrompt = event; if (install) install.hidden = false; });
  install?.addEventListener('click', async () => { if (!installPrompt) return; await installPrompt.prompt(); await installPrompt.userChoice; installPrompt = null; install.hidden = true; });
  window.addEventListener('appinstalled', () => { if (install) install.hidden = true; });
  const status = document.getElementById('pwa-status');
  const updateOnline = () => { if (status) status.textContent = navigator.onLine ? '' : 'Для просмотра личных данных подключитесь к интернету.'; };
  window.addEventListener('online', updateOnline); window.addEventListener('offline', updateOnline); updateOnline();
  if (/iPad|iPhone|iPod/.test(navigator.userAgent) && !window.matchMedia('(display-mode: standalone)').matches && status) status.textContent = 'Для установки: «Поделиться» → «На экран Домой».';

  document.getElementById('log-in')?.addEventListener('click', async event => {
    if (window.innerWidth < 768 || !window.jQuery?.fn?.modal) return;
    event.preventDefault();
    try {
      const response = await fetch('/login', {credentials:'same-origin'});
      if (!response.ok) throw new Error('login');
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      const form = doc.querySelector('form[action="/login"]');
      if (!form) { window.location.assign('/login'); return; }
      document.getElementById('login-modal')?.remove();
      const modal = document.createElement('div'); modal.id='login-modal'; modal.className='modal fade'; modal.tabIndex=-1;
      modal.innerHTML='<div class="modal-dialog"><div class="modal-content"><div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Закрыть">&times;</button><h2 class="modal-title h4">Вход</h2></div><div class="modal-body"></div></div></div>';
      modal.querySelector('.modal-body').append(form); document.body.append(modal); window.jQuery(modal).modal('show');
    } catch { window.location.assign('/login'); }
  });

  const form=document.getElementById('individual-booking'); if (!form) return;
  const get=id=>document.getElementById('booking-'+id);
  const count=get('pasenger'), vehicle=get('price_type');
  const passengers=()=>{
    const capacity=Number(vehicle?.selectedOptions?.[0]?.dataset.capacity || vehicle?.dataset.capacity || 8);
    if (count) { count.max=String(capacity); if (Number(count.value)>capacity) count.value=String(capacity); }
    form.querySelectorAll('[data-passenger]').forEach(row=>{ const active=Number(row.dataset.passenger)<Number(count?.value||1);row.hidden=!active;row.querySelectorAll('input').forEach(input=>input.disabled=!active); });
  };
  const automaticTime=()=>{const a=get('city1')?.value,b=get('city2')?.value;return ['1','996'].includes(a)&&['1','996'].includes(b)&&a!==b;};
  const syncTimeFields=()=>{
    const row=document.getElementById('booking-transfer-times');
    if(row && document.body.classList.contains('user-layout')) {
      const automatic=automaticTime();
      row.hidden=automatic;
      row.style.display=automatic?'none':'';
    }
  };
  let timer, quoteAbort, timeAbort;
  const recalculate=async()=>{
    if (!get('flight_datetime')?.value || !get('city1') || !get('city2')) return;
    const common={city1:get('city1').value,city2:get('city2').value};
    const date=get('flight_datetime').value;
    if ([common.city1,common.city2].every(c=>['1','996'].includes(c)) && common.city1!==common.city2) {
      timeAbort?.abort();timeAbort=new AbortController();
      try {const response=await fetch('/guest/setcartime?'+new URLSearchParams({...common,dateair:date}),{signal:timeAbort.signal,credentials:'same-origin'});const result=await response.json();if(response.ok){get('out').value=result.out;get('arrival').value=result.arrival;document.getElementById('time-message').textContent='Время рассчитано по авиарейсу (Москва).';}else document.getElementById('time-message').textContent=result.error;} catch(error){if(error.name!=='AbortError')document.getElementById('time-message').textContent='Не удалось рассчитать время. Повторите попытку.';}
    } else {document.getElementById('time-message').textContent='Для этого направления укажите время отправления и прибытия вручную.';}
    quoteAbort?.abort();quoteAbort=new AbortController();
    try {const response=await fetch('/guest/setprice?'+new URLSearchParams({...common,type:vehicle.value,passenger:count?.value||'1',date}),{signal:quoteAbort.signal,credentials:'same-origin'});const result=await response.json();document.getElementById('quote-message').textContent=response.ok?'Стоимость поездки: '+result.price+' ₽':result.error;}catch(error){if(error.name!=='AbortError')document.getElementById('quote-message').textContent='Стоимость будет проверена перед отправкой.';}
  };
  const schedule=()=>{syncTimeFields();passengers();clearTimeout(timer);timer=setTimeout(recalculate,250);};
  ['city1','city2','flight_datetime','price_type','pasenger'].forEach(id=>get(id)?.addEventListener('change',schedule));
  document.getElementById('swap-route')?.addEventListener('click',()=>{[get('city1').value,get('city2').value]=[get('city2').value,get('city1').value];[get('adres1').value,get('adres2').value]=[get('adres2').value,get('adres1').value];schedule();});
  syncTimeFields(); passengers(); if (get('flight_datetime')?.value) recalculate();
});

// Reveal collapsed passenger fields before native validation focuses them.
document.addEventListener('invalid', function (event) {
  const details = event.target.closest?.('#account-passenger-details');
  if (details) details.open = true;
}, true);

'use strict';
document.addEventListener('DOMContentLoaded', () => {
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js', {updateViaCache:'none'}).then(() => navigator.serviceWorker.ready).then(() => { document.documentElement.dataset.pwaState='ready'; }).catch(() => { document.documentElement.dataset.pwaState='unavailable'; });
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
    const number=Math.max(1,Math.min(99,Number(count?.value)||1));
    if (count) {count.max='99';if(Number(count.value)>99) count.value='99';}
    if (vehicle) vehicle.value=number<=3?'2':'4';
    const label=get('vehicle-label');
    if (label) label.value=number<=3?'Легковой автомобиль':'Микроавтобус';
    const name=get('vehicle-name'), summary=get('passenger-summary');
    if (name) name.textContent=label.value;
    if (summary) summary.textContent='Пассажиров: '+number;
    form.querySelectorAll('[data-passenger]').forEach(row=>{ const active=Number(row.dataset.passenger)<Number(count?.value||1);row.hidden=!active;row.querySelectorAll('input').forEach(input=>input.disabled=!active); });
  };
  const automaticCities=JSON.parse(form.dataset.automaticCities||'[1,996]').map(String);
  const automaticTime=()=>{const a=get('city1')?.value,b=get('city2')?.value;return (a==='1'||b==='1')&&automaticCities.includes(a)&&automaticCities.includes(b)&&a!==b;};
  const syncTimeFields=()=>{
    const row=document.getElementById('booking-transfer-times');
    if(row) {
      const automatic=automaticTime();
      row.hidden=automatic;
      row.style.display=automatic?'none':'';
      ['out','arrival'].forEach(id=>{get(id).required=!automatic;});
    }
    const label=document.querySelector('label[for="booking-flight_datetime"]');
    if(label) label.textContent=automaticTime()?(get('city1').value==='1'?'Дата и время прилёта (Москва)':'Дата и время вылета (Москва)'):'Дата и время авиарейса (Москва)';
  };
  let timer, quoteAbort, timeAbort, revision=0;
  const timeMessage=document.getElementById('time-message'), quoteMessage=document.getElementById('quote-message'), quoteError=document.getElementById('quote-error');
  const flightInput=get('flight_datetime'), dateModal=document.getElementById('booking-date-modal');
  const dateWarning='Выбранная дата уже прошла. Мы не сможем принять заявку на трансфер. Пожалуйста, укажите актуальную дату и время';
  let noticeTimer, dateNotified=false, modalOpen=false, returnFocus, calculatedDeparture;
  const tariffModal=get('tariff-modal'), submitButton=get('submit'), tariffNotified=new Set();
  const tariffWarning='Свяжитесь с нашей диспетчерской службой. Возможно, мы сможем вам помочь';
  const quoteKey=()=>[timeKey(),count?.value,automaticTime()?'':get('out')?.value].join('|');
  let quoteState={status:'idle',key:''};
  const setQuoteState=status=>{
    quoteState={status,key:quoteKey()};
    if(submitButton && flightInput) submitButton.disabled=status!=='available';
  };
  const showTariffWarning=()=>{
    const key=quoteKey();
    if(tariffNotified.has(key) || modalOpen) return;
    tariffNotified.add(key);returnFocus=automaticTime()?flightInput:get('out');
    if(tariffModal && window.jQuery?.fn?.modal) {
      modalOpen=true;window.jQuery(tariffModal).modal({backdrop:'static',show:true});
    } else {window.alert('На выбранную дату нет рейсов\n\n'+tariffWarning+'\n8 910-956-0033');returnFocus?.focus();}
  };
  // Compare calendar values on the same Moscow wall clock. UTC is used only
  // as a timezone-independent numeric representation, never as the input zone.
  const calendarTime=value=>{
    if(!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value||'')) return null;
    const date=new Date(value+':00Z');
    return Number.isFinite(date.getTime()) && date.toISOString().slice(0,16)===value?date.getTime():null;
  };
  const moscowClock=new Intl.DateTimeFormat('en-CA',{timeZone:'Europe/Moscow',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'});
  const moscowNow=()=>{
    const now=new Date(), parts={};
    moscowClock.formatToParts(now).forEach(part=>{parts[part.type]=part.value;});
    return Date.UTC(Number(parts.year),Number(parts.month)-1,Number(parts.day),Number(parts.hour),Number(parts.minute),Number(parts.second))+now.getUTCMilliseconds();
  };
  const timeKey=()=>[get('city1')?.value,get('city2')?.value,flightInput?.value].join(':');
  const dateIssue=()=>{
    const now=moscowNow(), flight=calendarTime(flightInput?.value);
    if(flight!==null && flight<now) return {field:flightInput,message:dateWarning};
    const departure=automaticTime()?(calculatedDeparture?.key===timeKey()?calculatedDeparture.value:''):get('out')?.value;
    const out=calendarTime(departure);
    if(out!==null && out<=now) return {field:automaticTime()?flightInput:get('out'),message:'Время отправления трансфера уже прошло. Укажите актуальную дату и время.'};
    return null;
  };
  const showDateWarning=field=>{
    if(dateNotified || modalOpen) return;
    dateNotified=true;returnFocus=field;
    if(dateModal && window.jQuery?.fn?.modal) {
      modalOpen=true;window.jQuery(dateModal).modal({backdrop:'static',show:true});
    } else {
      window.alert('Некорректная дата поездки\n\n'+dateWarning);field?.focus();
    }
  };
  [dateModal,tariffModal].filter(Boolean).forEach(dialog=>{if(window.jQuery?.fn?.modal) {
    const modal=window.jQuery(dialog);
    modal.on('hidden.bs.modal',()=>{modalOpen=false;returnFocus?.focus();});
    modal.on('shown.bs.modal',()=>dialog.querySelector('button')?.focus());
  }});
  const invalidateCalculations=()=>{
    ++revision;clearTimeout(timer);timeAbort?.abort();quoteAbort?.abort();
  };
  const clearDateState=()=>{
    flightInput?.removeAttribute('aria-invalid');get('out')?.removeAttribute('aria-invalid');
  };
  const rejectDate=(issue,notify=false,immediate=false)=>{
    invalidateCalculations();clearTimeout(noticeTimer);clearDateState();
    setQuoteState('invalid');
    issue.field?.setAttribute('aria-invalid','true');
    if(automaticTime()) {get('out').value='';get('arrival').value='';}
    timeMessage.textContent=issue.message;quoteMessage.textContent='Стоимость уточняется';
    quoteError.textContent='';quoteError.hidden=true;
    if(immediate) {
      if(dateNotified && !modalOpen) issue.field?.focus();
      else showDateWarning(issue.field);
    } else if(notify && !dateNotified) noticeTimer=setTimeout(()=>showDateWarning(issue.field),350);
  };
  const recalculate=async(current)=>{
    if (calendarTime(flightInput?.value)===null || !get('city1') || !get('city2') || current!==revision) return;
    const issue=dateIssue();if(issue) {rejectDate(issue,true);return;}
    const common={city1:get('city1').value,city2:get('city2').value};
    const date=get('flight_datetime').value;
    // Price follows a successful time response for the same route snapshot.
    // Revision checks also reject responses already decoding during an edit.
    const request=async(url,params,controller,success,failure)=>{
      try {
        const response=await fetch(url+'?'+new URLSearchParams(params),{signal:controller.signal,credentials:'same-origin',cache:'no-store'});
        const result=await response.json();
        if(current!==revision) return;
        if(url==='/guest/setprice' && automaticTime() && calendarTime(result.departure)!==null) calculatedDeparture={key:timeKey(),value:result.departure};
        const issue=dateIssue();if(issue) {rejectDate(issue,true);return;}
        if(!response.ok) {
          const error=new Error(result.error||'Не удалось выполнить расчёт.');
          error.tariffMissing=response.status===422 && result.code==='tariff_not_found';
          throw error;
        }
        success(result);
        return true;
      } catch(error) {
        if(current===revision && error.name!=='AbortError') {
          const issue=dateIssue();if(issue) rejectDate(issue,true);else failure(error);
        }
        return false;
      }
    };
    if(automaticTime()) {
      timeAbort=new AbortController();
      const timeReady=await request('/guest/setcartime',{...common,dateair:date},timeAbort,result=>{
        if(calendarTime(result.out)===null || calendarTime(result.arrival)===null || calendarTime(result.arrival)<=calendarTime(result.out)) throw new Error('Не удалось рассчитать время.');
        calculatedDeparture={key:timeKey(),value:result.out};
        const issue=dateIssue();if(issue) {rejectDate(issue,true);return;}
        get('out').value=result.out;get('arrival').value=result.arrival;
        timeMessage.textContent='';dateNotified=false;clearDateState();
      },()=>{setQuoteState('error');quoteMessage.textContent='Стоимость уточняется';timeMessage.textContent='Не удалось рассчитать время. Повторите расчёт.';});
      if(!timeReady || current!==revision) return;
    }
    if(!automaticTime() && calendarTime(get('out')?.value)===null) {quoteMessage.textContent='Стоимость уточняется';return;}
    quoteAbort=new AbortController();
    request('/guest/setprice',{...common,passenger:count?.value||'1',date,...(!automaticTime()?{out:get('out').value}:{})},quoteAbort,result=>{
      if(typeof result.price!=='number' || !Number.isFinite(result.price)) throw new Error('Не удалось рассчитать стоимость.');
      setQuoteState('available');
      quoteMessage.textContent=result.price+' ₽';
    },error=>{
      setQuoteState(error.tariffMissing?'missing':'error');
      quoteMessage.textContent='Стоимость уточняется';
      quoteError.textContent=error.tariffMissing?'На выбранную дату нет рейсов. '+tariffWarning:'Не удалось рассчитать стоимость. Попробуйте изменить параметры поездки и повторить расчёт.';
      quoteError.hidden=false;
      if(error.tariffMissing) showTariffWarning();
    });
  };
  let previousRoute=[get('city1')?.value,get('city2')?.value].join(':');
  const schedule=event=>{
    invalidateCalculations();clearTimeout(noticeTimer);clearDateState();
    syncTimeFields();passengers();
    if(!get('flight_datetime')) return;
    setQuoteState('pending');
    const route=[get('city1').value,get('city2').value].join(':');
    if(automaticTime() || route!==previousRoute) {get('out').value='';get('arrival').value='';}
    previousRoute=route;
    const issue=dateIssue();
    if(issue) {rejectDate(issue,event?.type==='change'||event?.type==='blur');return;}
    if(!automaticTime() && calendarTime(flightInput.value)!==null) dateNotified=false;
    timeMessage.textContent=automaticTime()?(get('flight_datetime').value?'Рассчитываем время…':'Укажите дату и время авиарейса.'):'Укажите время отправления и прибытия вручную.';
    quoteMessage.textContent=calendarTime(flightInput.value)!==null?'Рассчитываем…':'Стоимость уточняется';
    quoteError.textContent='';quoteError.hidden=true;
    const current=revision;timer=setTimeout(()=>recalculate(current),250);
  };
  ['city1','city2','flight_datetime','pasenger'].forEach(id=>['input','change'].forEach(event=>get(id)?.addEventListener(event,schedule)));
  flightInput?.addEventListener('blur',schedule);
  ['input','change','blur'].forEach(event=>get('out')?.addEventListener(event,schedule));
  form.addEventListener('submit',event=>{
    const issue=dateIssue();
    if(issue) {event.preventDefault();rejectDate(issue,true,true);}
    else if(flightInput && (quoteState.status!=='available' || quoteState.key!==quoteKey())) {
      event.preventDefault();
      if(quoteState.status==='missing') showTariffWarning();
    }
  });
  form.querySelectorAll('[name^="booking[services]"]').forEach(input=>input.addEventListener('input',schedule));
  document.getElementById('swap-route')?.addEventListener('click',()=>{[get('city1').value,get('city2').value]=[get('city2').value,get('city1').value];[get('adres1').value,get('adres2').value]=[get('adres2').value,get('adres1').value];schedule();});
  // The live form requires a current quote; POST independently verifies it again.
  schedule();
});

// Reveal either account accordion before native validation focuses its field.
document.addEventListener('invalid', function (event) {
  const details = event.target.closest?.('.account-accordion');
  if (details) details.open = true;
}, true);

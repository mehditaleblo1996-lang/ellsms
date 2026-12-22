(() => {
  'use strict';
  const root=document.querySelector('#am'); if(!root)return;
  const $=s=>root.querySelector(s), form=$('#am-filters'), note=$('#am-note');
  const endpoint='/admin/api-monitor', fa=new Intl.NumberFormat('fa-IR',{maximumFractionDigits:2}), num=v=>v==null?'—':fa.format(Number(v));
  let filters={range:'1h',route:'all',method:'all',status:'all',reveal:false}, paused=false, timer, controller, generation=0, busy=false;
  const privateFilter=()=>filters.reveal||['ip','ip_hash','organization_id','api_key_id','user_id','authenticated_user_id'].some(k=>filters[k]);
  const states={healthy:'اتصال فعال',catching_up:'در حال همگام‌سازی',draining:'تخلیه صف محلی',backpressure:'ظرفیت صف محدود شده',disconnected:'قطع اتصال لبه',collector_stale:'گردآورنده پاسخ نمی‌دهد',unconfigured_or_disconnected:'گردآورنده آماده نیست',disabled:'پایش غیرفعال',unconfigured:'پایش پیکربندی نشده',unavailable:'سرویس پاسخ نمی‌دهد'};
  function clear(){$('#am-second-status').textContent='پوشش تازه در دسترس نیست؛ مقدار نامعلوم است.';root.querySelectorAll('[data-kpi],[data-health]').forEach(x=>x.textContent='—'); ['live','history'].forEach(k=>chart($('#am-'+k),[])); ['second','by_ip_route','ips','routes','accounts','actors','events'].forEach(k=>rows(k,[]));}
  function health(c={},fallback='unavailable'){
    const s=c.state||fallback; $('#am-state').textContent=states[s]||'وضعیت نامشخص';
    $('#am-state').parentElement.dataset.level=s==='healthy'?'ok':s==='disconnected'||s==='collector_stale'?'error':'warn';
    $('#am-stamp').textContent=c.last_success?new Date(c.last_success*1000).toLocaleTimeString('fa-IR'):'—';
    root.querySelectorAll('[data-health]').forEach(el=>el.textContent=num(c[el.dataset.health]));
  }
  function chart(svg,data){
    svg.replaceChildren();let NS='http://www.w3.org/2000/svg';
    const make=(tag,attrs,text)=>{let e=document.createElementNS(NS,tag);Object.entries(attrs).forEach(([k,v])=>e.setAttribute(k,v));if(text)e.textContent=text;svg.append(e);return e;};
    const values=data.filter(v=>v.rps!==null);
    if(!values.length){make('text',{x:320,y:92,'text-anchor':'middle'},'دادهٔ قابل نمایش نیست');return;}
    const max=Math.max(1,...values.map(v=>v.rps)), step=data.length>1?Math.max(1,data[1].bucket-data[0].bucket):1;
    const x=i=>48+584*i/Math.max(1,data.length-1), y=v=>148-122*v/max;
    for(let i=0;i<5;i++){let v=max*i/4;make('line',{x1:48,x2:632,y1:y(v),y2:y(v)});make('text',{x:42,y:y(v)+4,'text-anchor':'end'},num(v));}
    for(const [key,color] of [['rps','#008f83'],['s429','#d9981a'],['s5','#bd465a']]){
      let d='',open=false;
      data.forEach((v,i)=>{if(v[key]==null){open=false;return;}const val=key==='rps'?v[key]:v[key]/step;d+=(open?'L':'M')+x(i).toFixed(2)+' '+y(val).toFixed(2)+' ';open=true;});
      make('path',{d,fill:'none',stroke:color,'stroke-width':key==='rps'?3:1.75,'stroke-linecap':'round','stroke-linejoin':'round'});
    }
    for(const i of [0,Math.floor((data.length-1)/2),data.length-1]){make('text',{x:x(i),y:175,'text-anchor':i===0?'start':i===data.length-1?'end':'middle'},new Date(data[i].bucket*1000).toLocaleTimeString('fa-IR',{hour:'2-digit',minute:'2-digit',...(step===1?{second:'2-digit'}:{})}));}
  }
  const specs={second:['timestamp','ip_label','route','method','n','s2','s429','s5','avg_ms'],by_ip_route:['ip_label','route','method','n','rps','s429','s5'],routes:['route','method','n','s429','s5'],ips:['ip_label','ip_hash','n','s429','s5'],accounts:['organization_id','api_key_id','user_id','n','s429','s5'],actors:['authenticated_user_id','auth_kind','organization_id','n','s429','s5'],events:['ts','route','status','total_ms','upstream_ms','ip_label','organization_id','api_key_id','authenticated_user_id','auth_kind']};
  function rows(key,items){
    const body=$('#am-'+key), cols=specs[key];body.replaceChildren();
    if(!items.length){let r=body.insertRow(),c=r.insertCell();c.colSpan=cols.length;c.textContent='ردیفی برای نمایش نیست';return;}
    for(const item of items){let r=body.insertRow();for(const k of cols){let c=r.insertCell();c.dir='ltr';let v=k==='rps'?item.n/60:item[k];if(k==='authenticated_user_id'&&String(v)==='0')v=null;let filter=({route:'route',ip_hash:'ip_hash',organization_id:'organization_id',api_key_id:'api_key_id',authenticated_user_id:'authenticated_user_id'})[k];if(k==='ip_label'&&item.ip_hash){filter='ip_hash';v=item.ip_label;}
      if(filter&&v&&v!=='/api/other'||filter==='route'&&v){let b=document.createElement('button');b.type='button';b.textContent=String(v);b.addEventListener('click',()=>{let target=form.elements[filter];if(!target)return;target.value=k==='ip_label'?item.ip_hash:String(v);if(filter!=='route'){$('.am-private').open=true;if(form.elements.range.value==='30d')form.elements.range.value='7d';}form.requestSubmit();});c.append(b);}
      else c.textContent=k==='auth_kind'?({legacy:'نام‌کاربری/رمز',mobile:'توکن موبایل',api_key:'کلید API',unknown:'نامشخص'}[v]||'—'):typeof v==='number'?num(v):v==null?'—':String(v);
    }}
  }
  function draw(data){
    if(data.state!=='ok'){clear();health(data.collector,data.state);note.textContent=data.state==='identity_schema_pending'?'فیلتر کاربر احرازشده نیاز به ارتقای پایگاه پایش دارد.':data.error==='invalid_filter'?'فیلتر نامعتبر است؛ بازه یا مقادیر را بررسی کنید.':'پایش هنوز داده معتبر ندارد؛ تنظیمات و اتصال بررسی شود.';return;}
    health(data.collector);
    let recent=data.live.filter(v=>v.complete&&v.rps!==null).at(-1), stats=data.totals||{};
    if(data.collector?.state!=='healthy'||!recent||data.snapshot_at-recent.bucket>6)recent=null;
    root.querySelectorAll('[data-kpi]').forEach(el=>{let k=el.dataset.kpi;let v=k==='rps'?recent?.rps:stats[k];if(k!=='rps'&&!data.window.coverage_complete&&!stats.n)v=null;el.textContent=num(v);});
    chart($('#am-live'),data.live);chart($('#am-history'),data.history);
    $('#am-period').textContent='بازه '+num(data.window.bucket_seconds)+' ثانیه';
    $('#am-coverage').textContent=(data.window.coverage_complete?'پوشش کاملِ بازه انتخابی':'پوشش ناقص؛ اعداد فقط رخدادهای دریافت‌شده‌اند، نبود داده به معنی صفر نیست.')+' · صدک‌های هیستوگرام: کران بالا (ms)';
    let top=data.top||{};Object.keys(specs).filter(k=>k!=='second').forEach(k=>rows(k,top[k]||[]));$('#am-detail').hidden=!privateFilter();
    const second=data.second||{}, fresh=data.collector?.state==='healthy'&&second.state==='ok'&&data.generated_at-second.bucket<=6;
    const stamp=fresh?new Date(second.bucket*1000).toLocaleTimeString('fa-IR'):'—';
    rows('second',fresh?second.rows.map(r=>({...r,timestamp:stamp})):[]);
    $('#am-second-status').textContent=fresh?stamp+' · '+(second.rows.length?'تعداد دقیق در یک ثانیه':'۰ درخواست تکمیل‌شده'):'پوشش تازه در دسترس نیست؛ مقدار نامعلوم است.';
    note.textContent=(privateFilter()?'فیلتر خصوصی · به‌روزرسانی دستی':paused?'نمایش زنده متوقف است':'به‌روزرسانی هر ۲ ثانیه')+(top.state!=='ok'?' · جدول‌های تکمیلی در دسترس نیستند':'')+(data.identity_schema===false?' · ثبت کاربر احرازشده نیاز به ارتقای پایگاه پایش دارد':'');
  }
  async function poll(force=false){
    if(document.hidden||((paused||privateFilter())&&!force))return;
    if(busy&&!force)return;
    const token=++generation;controller?.abort();controller=new AbortController();busy=true;clearTimeout(timer);
    try{const response=await fetch(endpoint,{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({_csrf:root.dataset.csrf,filters:JSON.stringify(filters)})});
      if(!response.ok)throw Error('response');const data=await response.json();if(token===generation)draw(data);
    }catch(err){if(err.name!=='AbortError'&&token===generation){clear();health({},'unavailable');note.textContent='ارتباط با سرویس پایش برقرار نشد.';}}
    finally{if(token===generation){busy=false;if(!paused&&!privateFilter()&&!document.hidden)timer=setTimeout(poll,2000);}}
  }
  function mode(second){$('#am-second-panel').hidden=!second;$('#am-minute-panel').hidden=second;$('#am-mode-second').classList.toggle('btn-primary',second);$('#am-mode-minute').classList.toggle('btn-primary',!second);$('#am-mode-second').setAttribute('aria-pressed',String(second));$('#am-mode-minute').setAttribute('aria-pressed',String(!second));}
  $('#am-mode-second').addEventListener('click',()=>mode(true));$('#am-mode-minute').addEventListener('click',()=>mode(false));
  form.addEventListener('submit',e=>{e.preventDefault();filters=Object.fromEntries(new FormData(form));filters.reveal=!!form.elements.reveal.checked;Object.keys(filters).filter(k=>filters[k]==='').forEach(k=>delete filters[k]);poll(true);});
  $('#am-pause').addEventListener('click',()=>{paused=!paused;$('#am-pause').textContent=paused?'ادامه زنده':'توقف زنده';if(paused){clearTimeout(timer);controller?.abort();note.textContent='نمایش زنده متوقف است';}else poll(true);});
  $('#am-export').addEventListener('click',()=>{const f=document.createElement('form');f.method='POST';f.action=endpoint;for(const [k,v] of Object.entries({_csrf:root.dataset.csrf,filters:JSON.stringify(filters),do:'csv'})){const e=document.createElement('input');e.type='hidden';e.name=k;e.value=v;f.append(e);}document.body.append(f);f.submit();f.remove();});
  document.addEventListener('visibilitychange',()=>{if(document.hidden){clearTimeout(timer);controller?.abort();}else if(!paused&&!privateFilter())poll(true);});
  clear();poll(true);
})();

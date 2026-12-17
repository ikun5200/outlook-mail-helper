<?php
require __DIR__ . '/config.php';
check_auth();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="theme-color" media="(prefers-color-scheme: light)" content="#FFFFFF">
<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#0F1218">
<meta name="color-scheme" content="light dark">
<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
<title>健康中心 - Outlook 邮箱助手</title>
<link rel="icon" href="static/image/favicon/favicon.svg">
<link rel="stylesheet" href="static/css/base.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
<link rel="stylesheet" href="static/css/page.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
<script>
(function(){
  try{
    var t=localStorage.getItem('omh-theme');
    if(t!=='light'&&t!=='dark') t=window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';
    document.documentElement.dataset.theme=t;
    var csrf=(document.querySelector('meta[name="csrf-token"]')||{}).content||'';
    var orig=window.fetch.bind(window);
    window.fetch=function(input,init){
      init=init||{}; var url=typeof input==='string'?input:(input&&input.url)||'';
      if(url.startsWith('api.php')) init.headers=Object.assign({},init.headers||{},{'X-CSRF-Token':csrf});
      return orig(input,init);
    };
  }catch(e){}
})();
</script>
</head>
<body class="subpage">
<header class="page-topbar">
  <div class="page-brand">
    <div class="brand">Outlook<span>助手</span></div>
    <span class="version-badge" style="border:1px solid var(--line);background:var(--surface-2);color:var(--muted);border-radius:6px;padding:2px 7px;font-size:11px;font-family:var(--mono)">v<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?></span>
    <span class="crumb">/ 健康中心</span>
  </div>
  <div class="page-actions">
    <a class="btn" href="dashboard.php">← 返回控制台</a>
    <button class="btn" onclick="toggleTheme()">切换主题</button>
  </div>
</header>
<main class="page-container">
  <div class="page-heading">
    <div>
      <h1>号池健康中心</h1>
      <p>账号存活趋势、令牌刷新质量、错误归因与阈值告警。所有采集来自手动检测、定时检测、令牌刷新与外部 API 调用。</p>
    </div>
    <div class="form-actions">
      <button class="btn btn-main" id="btnSnapshot" onclick="runSnapshot()">生成健康快照</button>
      <button class="btn" onclick="refreshAll()">刷新</button>
    </div>
  </div>

  <div id="lastResultBox" class="alert" style="display:none"></div>

  <section class="panel">
    <div class="panel-hd"><h2>当前健康概览</h2><span class="muted" id="generatedAt"></span></div>
    <div class="panel-bd">
      <div class="step-grid">
        <div class="metric-card"><div class="k">账号总数</div><div class="v" id="mTotal">—</div><div class="s" id="mTotalSub"></div></div>
        <div class="metric-card"><div class="k">存活率（Live）</div><div class="v" id="mLiveRatio">—</div><div class="s" id="mLiveSub"></div></div>
        <div class="metric-card"><div class="k">Dead / Unknown</div><div class="v" id="mDead">—</div><div class="s" id="mDeadSub"></div></div>
        <div class="metric-card"><div class="k">今日令牌刷新</div><div class="v" id="mRefresh">—</div><div class="s" id="mRefreshSub"></div></div>
        <div class="metric-card"><div class="k">令牌新鲜度</div><div class="v" id="mTokens">—</div><div class="s" id="mTokensSub"></div></div>
        <div class="metric-card"><div class="k">近 24h 检测失败</div><div class="v" id="mFail">—</div><div class="s">含手动 / 定时 / 外部 API 检测</div></div>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd">
      <h2>账号趋势</h2>
      <div class="seg-group" id="rangeGroup">
        <button data-days="7" onclick="setRange(7)">7 天</button>
        <button data-days="30" class="active" onclick="setRange(30)">30 天</button>
        <button data-days="90" onclick="setRange(90)">90 天</button>
      </div>
    </div>
    <div class="panel-bd">
      <div class="chart-legend">
        <span><i class="legend-dot" style="background:var(--ok)"></i>Live</span>
        <span><i class="legend-dot" style="background:var(--danger)"></i>Dead</span>
        <span><i class="legend-dot" style="background:var(--muted)"></i>Unknown</span>
      </div>
      <div class="chart-wrap" id="trendChart"><div class="empty-state">加载中…</div></div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd">
      <h2>错误归因</h2>
      <div class="form-actions">
        <select id="errDays" onchange="loadErrors()" style="margin:0;width:auto">
          <option value="1">近 1 天</option>
          <option value="7" selected>近 7 天</option>
          <option value="30">近 30 天</option>
        </select>
      </div>
    </div>
    <div class="panel-bd">
      <div class="step-grid" style="grid-template-columns:repeat(auto-fit,minmax(280px,1fr))">
        <div>
          <div class="muted" style="font-size:12px;margin-bottom:8px;font-weight:600">检测失败分类（按事件数）</div>
          <div id="errClasses"><div class="empty-state">加载中…</div></div>
        </div>
        <div>
          <div class="muted" style="font-size:12px;margin-bottom:8px;font-weight:600">当前 Dead 账号原因分布</div>
          <div id="deadReasons"><div class="empty-state">加载中…</div></div>
        </div>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>近期告警</h2><span class="muted">阈值在「设置 → 健康与告警」配置，TG 通知需开启告警通知</span></div>
    <div class="panel-bd">
      <div id="alertsBox"><div class="empty-state">加载中…</div></div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd">
      <h2>检测与刷新事件</h2>
      <div class="form-actions">
        <select id="evType" onchange="loadEvents()" style="margin:0;width:auto">
          <option value="">全部类型</option>
          <option value="check">检测 check</option>
          <option value="refresh">刷新 refresh</option>
        </select>
        <select id="evStatus" onchange="loadEvents()" style="margin:0;width:auto">
          <option value="">全部结果</option>
          <option value="live">live</option>
          <option value="dead">dead</option>
          <option value="unknown">unknown</option>
        </select>
        <select id="evDays" onchange="loadEvents()" style="margin:0;width:auto">
          <option value="1">近 1 天</option>
          <option value="7" selected>近 7 天</option>
          <option value="30">近 30 天</option>
          <option value="0">全部</option>
        </select>
      </div>
    </div>
    <div class="panel-bd flush">
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>时间</th><th>账号</th><th>类型</th><th>结果</th><th>错误分类</th><th>来源</th><th>详情</th></tr></thead>
          <tbody id="eventsBody"><tr><td colspan="7" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>
</main>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script>
let rangeDays=30;
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function toast(msg){const el=document.getElementById('toast');el.textContent=msg;el.style.display='block';setTimeout(()=>el.style.display='none',2600);}
function toggleTheme(){const cur=document.documentElement.dataset.theme==='dark'?'dark':'light';const next=cur==='dark'?'light':'dark';document.documentElement.dataset.theme=next;try{localStorage.setItem('omh-theme',next);}catch(e){}}
async function apiGet(action){const r=await fetch('api.php?action='+action,{headers:{'X-Requested-With':'XMLHttpRequest'}});return await r.json();}
async function apiPost(action,body){const r=await fetch('api.php?action='+action,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},body:JSON.stringify(body||{})});return await r.json();}

async function loadSummary(){
  const r=await apiGet('health_summary');
  if(!r.ok){toast(r.error||'读取健康概览失败');return;}
  const s=r.summary||{};
  const c=s.counts||{};
  document.getElementById('generatedAt').textContent='生成于 '+esc(s.generated_at||'');
  document.getElementById('mTotal').textContent=(c.total??0);
  document.getElementById('mTotalSub').textContent='Live '+c.live+' · Dead '+c.dead+' · Unknown '+c.unknown;
  document.getElementById('mLiveRatio').textContent=(s.live_ratio??0)+'%';
  document.getElementById('mLiveSub').innerHTML='<span class="pill ok">live '+c.live+'</span>';
  document.getElementById('mDead').textContent=(c.dead??0)+' / '+(c.unknown??0);
  document.getElementById('mDeadSub').textContent='Dead '+c.dead+' · Unknown '+c.unknown;
  const rt=s.refresh_today||{};
  document.getElementById('mRefresh').textContent='成功 '+(rt.ok??0)+' · 失败 '+(rt.fail??0);
  document.getElementById('mRefreshSub').innerHTML='失败率 '+(rt.fail_rate??0)+'%'+(rt.total>0?' · 共 '+rt.total+' 次':'');
  const tk=s.tokens||{};
  document.getElementById('mTokens').textContent='7 天未刷新 '+(tk.stale_7d??0);
  document.getElementById('mTokensSub').textContent='从未刷新 '+(tk.never_refreshed??0)+'（仅统计 live）';
  document.getElementById('mFail').textContent=(s.check_fail_24h??0);

  const box=document.getElementById('lastResultBox');
  if(s.last_result){box.style.display='block';box.textContent='最近一次快照：'+s.last_result;}else{box.style.display='none';}

  const alerts=s.recent_alerts||[];
  const ab=document.getElementById('alertsBox');
  if(!alerts.length){ab.innerHTML='<div class="empty-state">暂无健康告警记录</div>';}
  else{
    ab.innerHTML='<div class="alert-list">'+alerts.map(a=>{
      const typeLabel={live_drop:'Live 下降',dead_ratio:'Dead 占比',refresh_fail_rate:'刷新失败率'}[a.alert_type]||a.alert_type;
      let sent='<span class="pill">未发送</span>';
      if(a.sent_ok===true) sent='<span class="pill ok">TG 已发送</span>';
      else if(a.sent_ok===false) sent='<span class="pill bad">TG 发送失败</span>';
      return `<div class="alert-item"><div class="break">${esc(a.message)}</div><div class="meta"><span class="pill warn">${esc(typeLabel)}</span>${sent}<span class="mono">${esc(a.created_at)}</span></div></div>`;
    }).join('')+'</div>';
  }
}

async function loadTrends(){
  const r=await apiGet('health_trends&days='+rangeDays);
  const box=document.getElementById('trendChart');
  if(!r.ok){box.innerHTML='<div class="empty-state">读取趋势失败</div>';return;}
  const series=r.series||[];
  if(series.length<1){box.innerHTML='<div class="empty-state">暂无快照数据，点击「生成健康快照」创建第一条</div>';return;}
  const W=720,H=230,padL=40,padR=14,padT=14,padB=26;
  const maxV=Math.max(1,...series.map(x=>Math.max(x.total,x.live,x.dead,x.unknown)));
  const n=series.length;
  const xAt=i=>padL+(n<=1?(W-padL-padR)/2:(W-padL-padR)*i/(n-1));
  const yAt=v=>padT+(H-padT-padB)*(1-v/maxV);
  const colors={live:'var(--ok)',dead:'var(--danger)',unknown:'var(--muted)'};
  const line=(key,color)=>{
    const pts=series.map((s,i)=>`${xAt(i).toFixed(1)},${yAt(s[key]).toFixed(1)}`).join(' ');
    const dots=series.map((s,i)=>`<circle cx="${xAt(i).toFixed(1)}" cy="${yAt(s[key]).toFixed(1)}" r="${n>45?1.5:2.6}" fill="${color}"><title>${esc(s.date)} · ${key}: ${s[key]}</title></circle>`).join('');
    return `<polyline fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" points="${pts}"/>${dots}`;
  };
  let grid='';
  for(let g=0;g<=4;g++){
    const v=Math.round(maxV*g/4);
    const y=yAt(v);
    grid+=`<line x1="${padL}" y1="${y.toFixed(1)}" x2="${W-padR}" y2="${y.toFixed(1)}" stroke="var(--line)" stroke-width="1"/>`;
    grid+=`<text x="${padL-6}" y="${(y+4).toFixed(1)}" text-anchor="end" font-size="10" fill="var(--muted)">${v}</text>`;
  }
  const step=Math.max(1,Math.ceil(n/6));
  let xlabels='';
  for(let i=0;i<n;i+=step){
    xlabels+=`<text x="${xAt(i).toFixed(1)}" y="${H-8}" text-anchor="middle" font-size="10" fill="var(--muted)">${esc((series[i].date||'').slice(5))}</text>`;
  }
  if((n-1)%step!==0 && n>1){
    const i=n-1;
    xlabels+=`<text x="${xAt(i).toFixed(1)}" y="${H-8}" text-anchor="end" font-size="10" fill="var(--muted)">${esc((series[i].date||'').slice(5))}</text>`;
  }
  box.innerHTML=`<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="账号存活趋势图">${grid}${xlabels}${line('unknown',colors.unknown)}${line('dead',colors.dead)}${line('live',colors.live)}</svg>`;
}
function setRange(d){
  rangeDays=d;
  document.querySelectorAll('#rangeGroup button').forEach(b=>b.classList.toggle('active',+b.dataset.days===d));
  loadTrends();
}

function renderBars(el,items,isDanger){
  if(!items||!items.length){el.innerHTML='<div class="empty-state">暂无数据</div>';return;}
  const max=Math.max(1,...items.map(x=>x.count||0));
  el.innerHTML=items.map(x=>{
    const pct=Math.round((x.count||0)/max*100);
    return `<div class="bar-row"><div class="bar-label" title="${esc(x.label)}">${esc(x.label)}</div><div class="bar-track"><div class="bar-fill${isDanger?' danger':''}" style="width:${pct}%"></div></div><div class="bar-num">${x.count}</div></div>`;
  }).join('');
}
async function loadErrors(){
  const days=document.getElementById('errDays').value;
  const r=await apiGet('health_errors&days='+days);
  if(!r.ok){toast(r.error||'读取错误统计失败');return;}
  const s=r.summary||{};
  renderBars(document.getElementById('errClasses'),s.classes||[],false);
  renderBars(document.getElementById('deadReasons'),s.dead_reasons||[],true);
}

async function loadEvents(){
  const q=new URLSearchParams({
    event_type:document.getElementById('evType').value,
    status:document.getElementById('evStatus').value,
    days:document.getElementById('evDays').value,
    limit:'100'
  });
  const r=await apiGet('health_events&'+q.toString());
  const body=document.getElementById('eventsBody');
  if(!r.ok){body.innerHTML='<tr><td colspan="7" class="empty-state">读取失败</td></tr>';return;}
  const evs=r.events||[];
  if(!evs.length){body.innerHTML='<tr><td colspan="7" class="empty-state">暂无事件记录</td></tr>';return;}
  body.innerHTML=evs.map(e=>{
    const cls=e.status==='live'?'ok':(e.status==='dead'?'bad':'warn');
    return `<tr>
      <td class="mono">${esc(e.created_at)}</td>
      <td class="wrap">${esc(e.email||('#'+e.account_id))}</td>
      <td><span class="pill ${e.event_type==='refresh'?'accent':''}">${esc(e.event_type)}</span></td>
      <td><span class="pill ${cls}">${esc(e.status)}</span></td>
      <td>${e.error_class?esc(e.error_class_label||e.error_class):'<span class="muted">—</span>'}</td>
      <td class="mono">${esc(e.source||'')}</td>
      <td class="wrap">${esc(e.error_msg||'')}</td>
    </tr>`;
  }).join('');
}

async function runSnapshot(){
  const btn=document.getElementById('btnSnapshot');
  btn.disabled=true;btn.textContent='执行中…';
  try{
    const r=await apiPost('health_run_snapshot',{});
    if(!r.ok){toast(r.error||'快照执行失败');return;}
    toast('健康快照已生成'+(r.alerts&&r.alerts.length?' · 触发 '+r.alerts.length+' 条告警':''));
    await refreshAll();
  }catch(e){toast('快照执行失败');}
  finally{btn.disabled=false;btn.textContent='生成健康快照';}
}
async function refreshAll(){
  await loadSummary();
  await loadTrends();
  await loadErrors();
  await loadEvents();
}
refreshAll();
</script>
</body>
</html>

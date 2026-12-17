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
<title>邮件自动化 - Outlook 邮箱助手</title>
<link rel="icon" href="static/image/favicon/favicon.svg">
<link rel="stylesheet" href="static/css/base.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
<link rel="stylesheet" href="static/css/page.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
<script>
(function(){try{var t=localStorage.getItem('omh-theme');if(t!=='light'&&t!=='dark')t=window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';document.documentElement.dataset.theme=t;}catch(e){}})();
(function(){
  const csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  const orig = window.fetch.bind(window);
  window.fetch = function(input, init){
    init = init || {};
    const url = typeof input === 'string' ? input : (input && input.url) || '';
    if(url.startsWith('api.php')) init.headers = Object.assign({}, init.headers || {}, {'X-CSRF-Token': csrf});
    return orig(input, init);
  };
})();
</script>
</head>
<body class="subpage">
<header class="page-topbar">
  <div class="page-brand">
    <div class="brand">Outlook<span>助手</span></div>
    <span class="version-badge" style="border:1px solid var(--line);background:var(--surface-2);color:var(--muted);border-radius:6px;padding:2px 7px;font-size:11px;font-family:var(--mono)">v<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?></span>
    <span class="crumb">/ 邮件自动化</span>
  </div>
  <div class="page-actions">
    <a class="btn" href="dashboard.php">← 返回控制台</a>
    <button class="btn" onclick="toggleTheme()" id="btnTheme">切换主题</button>
  </div>
</header>
<main class="page-container">
  <div class="page-heading">
    <div>
      <h1>邮件自动化中心</h1>
      <p>定时扫描新邮件 → 规则匹配 → 事件 / Webhook / Telegram 推送，并提供取码会话接口。</p>
    </div>
    <div class="form-actions">
      <button class="btn btn-main" id="btnScanNow" onclick="runWatchNow()">立即扫描一次</button>
      <button class="btn" onclick="refreshAll()">刷新</button>
    </div>
  </div>

  <section class="panel">
    <div class="panel-hd"><h2>监听状态</h2><span class="muted">由 scheduler 容器按间隔执行</span></div>
    <div class="panel-bd">
      <div class="step-grid" id="watchStatus">加载中…</div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd">
      <h2>邮件规则</h2>
      <span class="muted">优先匹配 priority 更小的启用规则；未命中规则时按默认设置生成事件</span>
    </div>
    <div class="panel-bd">
      <form id="ruleForm" class="form-grid" onsubmit="saveRule(event)">
        <input type="hidden" id="rule_id" value="">
        <div class="col-3"><label for="rule_name">规则名称</label><input id="rule_name" placeholder="如：验证码通知"></div>
        <div class="col-2" style="grid-column:span 2"><label for="rule_field">匹配字段</label>
          <select id="rule_field"><option value="any">任意（主题+发件人+正文）</option><option value="subject">主题</option><option value="from">发件人</option><option value="body">正文</option></select>
        </div>
        <div class="col-4"><label for="rule_pattern">匹配内容（关键词或 re:/正则/i）</label><input id="rule_pattern" placeholder="验证码 或 re:/code\s*\d+/i" required></div>
        <div class="col-2" style="grid-column:span 2"><label for="rule_action">动作</label>
          <select id="rule_action"><option value="notify">通知（生成事件）</option><option value="ignore">忽略（不生成事件）</option></select>
        </div>
        <div class="col-12 form-actions" style="align-items:center">
          <label class="form-check"><input type="checkbox" id="rule_tg" checked> TG 通知</label>
          <label class="form-check"><input type="checkbox" id="rule_webhook" checked> 触发 Webhook</label>
          <label class="form-check">优先级 <input type="number" id="rule_priority" value="100" min="0" max="9999" style="width:80px;margin:0 0 0 4px"></label>
          <label class="form-check"><input type="checkbox" id="rule_enabled" checked> 启用</label>
          <button type="submit" class="btn btn-main" id="ruleSubmit">添加规则</button>
          <button type="button" class="btn" onclick="resetRuleForm()">重置</button>
        </div>
      </form>
      <div class="table-scroll" style="margin-top:12px">
        <table class="data-table">
          <thead><tr><th>ID</th><th>名称</th><th>字段</th><th>匹配内容</th><th>动作</th><th>TG</th><th>Webhook</th><th>优先级</th><th>状态</th><th>操作</th></tr></thead>
          <tbody id="rulesBody"><tr><td colspan="10" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>Webhook 端点</h2><span class="muted">POST JSON，带 X-OMH-Signature: sha256=HMAC(secret, body)</span></div>
    <div class="panel-bd">
      <form id="webhookForm" class="form-grid" onsubmit="saveWebhook(event)">
        <input type="hidden" id="webhook_id" value="">
        <div class="col-3"><label for="webhook_name">名称</label><input id="webhook_name" placeholder="如：注册脚本回调"></div>
        <div class="col-5"><label for="webhook_url">URL</label><input id="webhook_url" placeholder="https://example.com/hook" required></div>
        <div class="col-4"><label for="webhook_secret">Secret（留空自动生成）</label><input id="webhook_secret" placeholder="可留空"></div>
        <div class="col-12 form-actions">
          <label class="form-check"><input type="checkbox" id="webhook_enabled" checked> 启用</label>
          <button type="submit" class="btn btn-main" id="webhookSubmit">添加 Webhook</button>
          <button type="button" class="btn" onclick="resetWebhookForm()">重置</button>
        </div>
      </form>
      <div class="table-scroll" style="margin-top:12px">
        <table class="data-table">
          <thead><tr><th>ID</th><th>名称</th><th>URL</th><th>Secret</th><th>状态</th><th>最近发送</th><th>操作</th></tr></thead>
          <tbody id="webhooksBody"><tr><td colspan="7" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>事件流</h2><span class="muted">最新 50 条非忽略邮件事件</span></div>
    <div class="panel-bd flush">
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>ID</th><th>时间</th><th>账号</th><th>发件人</th><th>主题</th><th>验证码 / 链接</th><th>动作</th></tr></thead>
          <tbody id="eventsBody"><tr><td colspan="7" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>Webhook 投递记录</h2><span class="muted">失败记录可重试</span></div>
    <div class="panel-bd flush">
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>ID</th><th>端点</th><th>事件</th><th>状态</th><th>尝试</th><th>HTTP</th><th>错误</th><th>时间</th><th>操作</th></tr></thead>
          <tbody id="deliveriesBody"><tr><td colspan="9" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>
</main>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script>
let rulesCache = [], webhooksCache = [], deliveriesCache = [];
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function toast(msg){const el=document.getElementById('toast');el.textContent=msg;el.style.display='block';setTimeout(()=>el.style.display='none',2600);}
function toggleTheme(){
  const cur=document.documentElement.dataset.theme==='dark'?'dark':'light';
  const next=cur==='dark'?'light':'dark';
  document.documentElement.dataset.theme=next;
  try{localStorage.setItem('omh-theme',next);}catch(e){}
}
async function apiAction(action, body){
  const opts={method:'POST',headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'}};
  if(body!==undefined) opts.body=JSON.stringify(body);
  const r=await fetch('api.php?action='+action, opts);
  return await r.json();
}
async function apiGet(action){
  const r=await fetch('api.php?action='+action,{headers:{'X-Requested-With':'XMLHttpRequest'}});
  return await r.json();
}
async function loadStatus(){
  const box=document.getElementById('watchStatus');
  const r=await apiGet('scheduler_status');
  if(!r.ok){box.innerHTML='<div class="alert bad">读取失败</div>';return;}
  const m=(r.status&&r.status.mail_watch)||{};
  const enabled=m.enabled?'已启用':'已关闭';
  box.innerHTML=`
    <div class="metric-card"><div class="k">定时监听</div><div class="v">${enabled}</div><div class="s">间隔 ${m.interval_minutes||5} 分钟 · 每批 ${m.batch||10} 账号 · 每账号 ${m.limit||10} 封 · 文件夹 ${esc(m.folder||'all')}</div></div>
    <div class="metric-card"><div class="k">最近执行</div><div class="v">${esc(m.last_run_at||'从未')}</div><div class="s">${esc(m.last_result||'暂无结果')}</div></div>
    <div class="metric-card"><div class="k">默认动作</div><div class="v">Webhook ${m.default_webhook?'开启':'关闭'} · TG ${m.default_tg?'开启':'关闭'}</div><div class="s">在控制台「设置 → 邮件自动化」中修改开关</div></div>`;
}
async function runWatchNow(){
  const btn=document.getElementById('btnScanNow');
  if(!confirm('立即按当前设置扫描一次新邮件？')) return;
  btn.disabled=true; btn.textContent='扫描中…';
  try{
    const r=await apiAction('scheduler_run',{task:'mail_watch'});
    toast(r.ok?('扫描完成：'+(r.summary||'')):(r.error||'扫描失败'));
    await refreshAll();
  }catch(e){ toast('扫描异常'); }
  btn.disabled=false; btn.textContent='立即扫描一次';
}
function renderRules(){
  const body=document.getElementById('rulesBody');
  if(!rulesCache.length){body.innerHTML='<tr><td colspan="10" class="empty-state">暂无规则；未命中规则时按默认设置生成事件</td></tr>';return;}
  body.innerHTML=rulesCache.map(r=>`<tr>
    <td>${r.id}</td>
    <td class="wrap">${esc(r.name)}</td>
    <td>${esc(r.match_field)}</td>
    <td class="mono wrap">${esc(r.match_pattern)}</td>
    <td><span class="pill ${r.action==='ignore'?'warn':'accent'}">${r.action==='ignore'?'忽略':'通知'}</span></td>
    <td>${Number(r.notify_tg)?'✓':'-'}</td>
    <td>${Number(r.fire_webhook)?'✓':'-'}</td>
    <td>${r.priority}</td>
    <td><span class="pill ${Number(r.enabled)?'ok':'bad'}">${Number(r.enabled)?'启用':'停用'}</span></td>
    <td>
      <button class="btn btn-sm" onclick="editRule(${r.id})">编辑</button>
      <button class="btn btn-sm" onclick="toggleRule(${r.id})">${Number(r.enabled)?'停用':'启用'}</button>
      <button class="btn btn-sm btn-bad" onclick="deleteRule(${r.id})">删除</button>
    </td>
  </tr>`).join('');
}
async function loadRules(){
  const r=await apiGet('automation_rules_list');
  if(r.ok){rulesCache=r.rules||[];renderRules();}
}
function resetRuleForm(){
  document.getElementById('rule_id').value='';
  document.getElementById('rule_name').value='';
  document.getElementById('rule_pattern').value='';
  document.getElementById('rule_field').value='any';
  document.getElementById('rule_action').value='notify';
  document.getElementById('rule_tg').checked=true;
  document.getElementById('rule_webhook').checked=true;
  document.getElementById('rule_enabled').checked=true;
  document.getElementById('rule_priority').value=100;
  document.getElementById('ruleSubmit').textContent='添加规则';
}
function editRule(id){
  const r=rulesCache.find(x=>+x.id===+id); if(!r) return;
  document.getElementById('rule_id').value=r.id;
  document.getElementById('rule_name').value=r.name||'';
  document.getElementById('rule_field').value=r.match_field||'any';
  document.getElementById('rule_pattern').value=r.match_pattern||'';
  document.getElementById('rule_action').value=r.action||'notify';
  document.getElementById('rule_tg').checked=Number(r.notify_tg)===1;
  document.getElementById('rule_webhook').checked=Number(r.fire_webhook)===1;
  document.getElementById('rule_enabled').checked=Number(r.enabled)===1;
  document.getElementById('rule_priority').value=r.priority||100;
  document.getElementById('ruleSubmit').textContent='保存修改';
  window.scrollTo({top:0,behavior:'smooth'});
}
async function saveRule(e){
  e.preventDefault();
  const payload={
    id:document.getElementById('rule_id').value,
    name:document.getElementById('rule_name').value,
    match_field:document.getElementById('rule_field').value,
    match_pattern:document.getElementById('rule_pattern').value,
    action:document.getElementById('rule_action').value,
    notify_tg:document.getElementById('rule_tg').checked?1:0,
    fire_webhook:document.getElementById('rule_webhook').checked?1:0,
    enabled:document.getElementById('rule_enabled').checked?1:0,
    priority:document.getElementById('rule_priority').value,
  };
  const r=await apiAction('automation_rule_save',payload);
  if(!r.ok){toast(r.error||'保存失败');return;}
  toast('规则已保存'); resetRuleForm(); await loadRules();
}
async function toggleRule(id){
  const rule=rulesCache.find(x=>+x.id===+id); if(!rule) return;
  const payload={id:rule.id,name:rule.name,match_field:rule.match_field,match_pattern:rule.match_pattern,action:rule.action,notify_tg:rule.notify_tg,fire_webhook:rule.fire_webhook,priority:rule.priority,enabled:Number(rule.enabled)?0:1};
  const r=await apiAction('automation_rule_save',payload);
  if(!r.ok){toast(r.error||'操作失败');return;}
  toast(Number(rule.enabled)?'已停用':'已启用'); await loadRules();
}
async function deleteRule(id){
  if(!confirm('确定删除该规则？')) return;
  const r=await apiAction('automation_rule_delete',{id});
  if(!r.ok){toast(r.error||'删除失败');return;}
  toast('已删除'); await loadRules();
}
function renderWebhooks(){
  const body=document.getElementById('webhooksBody');
  if(!webhooksCache.length){body.innerHTML='<tr><td colspan="7" class="empty-state">暂无 Webhook 端点</td></tr>';return;}
  body.innerHTML=webhooksCache.map(w=>`<tr>
    <td>${w.id}</td>
    <td>${esc(w.name)}</td>
    <td class="wrap mono">${esc(w.url)}</td>
    <td class="mono">${esc(String(w.secret||'').slice(0,10))}… <button class="btn btn-sm" onclick="copySecret(${w.id})">复制</button></td>
    <td><span class="pill ${w.enabled?'ok':'bad'}">${w.enabled?'启用':'停用'}</span></td>
    <td>${esc(w.last_sent_at||'从未')}${w.last_error?' · '+esc(String(w.last_error).slice(0,40)):''}</td>
    <td>
      <button class="btn btn-sm" onclick="testWebhook(${w.id})">测试</button>
      <button class="btn btn-sm" onclick="toggleWebhook(${w.id})">${w.enabled?'停用':'启用'}</button>
      <button class="btn btn-sm btn-bad" onclick="deleteWebhook(${w.id})">删除</button>
    </td>
  </tr>`).join('');
}
async function loadWebhooks(){
  const r=await apiGet('automation_webhooks_list');
  if(r.ok){webhooksCache=r.webhooks||[];renderWebhooks();}
}
function copySecret(id){
  const w=webhooksCache.find(x=>+x.id===+id); if(!w) return;
  const t=String(w.secret||'');
  navigator.clipboard.writeText(t).then(()=>toast('Secret 已复制')).catch(()=>toast('复制失败'));
}
function resetWebhookForm(){
  document.getElementById('webhook_id').value='';
  document.getElementById('webhook_name').value='';
  document.getElementById('webhook_url').value='';
  document.getElementById('webhook_secret').value='';
  document.getElementById('webhook_enabled').checked=true;
  document.getElementById('webhookSubmit').textContent='添加 Webhook';
}
async function saveWebhook(e){
  e.preventDefault();
  const payload={
    id:document.getElementById('webhook_id').value,
    name:document.getElementById('webhook_name').value,
    url:document.getElementById('webhook_url').value,
    secret:document.getElementById('webhook_secret').value,
    enabled:document.getElementById('webhook_enabled').checked?1:0,
  };
  const r=await apiAction('automation_webhook_save',payload);
  if(!r.ok){toast(r.error||'保存失败');return;}
  toast('Webhook 已保存'); resetWebhookForm(); await loadWebhooks();
}
async function toggleWebhook(id){
  const w=webhooksCache.find(x=>+x.id===+id); if(!w) return;
  const payload={id:w.id,name:w.name,url:w.url,secret:'',enabled:w.enabled?0:1};
  const r=await apiAction('automation_webhook_save',payload);
  if(!r.ok){toast(r.error||'操作失败');return;}
  toast(w.enabled?'已停用':'已启用'); await loadWebhooks();
}
async function deleteWebhook(id){
  if(!confirm('确定删除该 Webhook？')) return;
  const r=await apiAction('automation_webhook_delete',{id});
  if(!r.ok){toast(r.error||'删除失败');return;}
  toast('已删除'); await loadWebhooks(); await loadDeliveries();
}
async function testWebhook(id){
  toast('测试发送中…');
  const r=await apiAction('automation_webhook_test',{id});
  toast(r.ok?('测试成功 HTTP '+(r.http_code||'')):(r.error||'测试失败'));
  await loadWebhooks();
}
async function loadEvents(){
  const body=document.getElementById('eventsBody');
  const r=await apiGet('automation_events_list&limit=50');
  if(!r.ok){body.innerHTML='<tr><td colspan="7" class="empty-state">读取失败</td></tr>';return;}
  const events=r.events||[];
  if(!events.length){body.innerHTML='<tr><td colspan="7" class="empty-state">暂无事件；启用监听或点击“立即扫描一次”</td></tr>';return;}
  body.innerHTML=events.map(e=>`<tr>
    <td>${e.id}</td><td class="mono">${esc(e.created_at)}</td>
    <td class="wrap">${esc(e.email)}</td>
    <td class="wrap">${esc(e.from)}</td>
    <td class="wrap">${esc(e.subject)}</td>
    <td class="wrap">${(e.codes||[]).map(c=>`<span class="code-chip">${esc(c)}</span>`).join('')}${(e.links||[]).slice(0,2).map(l=>`<span class="pill">${esc(String(l).slice(0,40))}</span>`).join(' ')}</td>
    <td><span class="pill ${e.action==='notify'?'accent':''}">${esc(e.action)}</span></td>
  </tr>`).join('');
}
async function loadDeliveries(){
  const body=document.getElementById('deliveriesBody');
  const r=await apiGet('automation_deliveries_list&limit=50');
  if(!r.ok){body.innerHTML='<tr><td colspan="9" class="empty-state">读取失败</td></tr>';return;}
  deliveriesCache=r.deliveries||[];
  if(!deliveriesCache.length){body.innerHTML='<tr><td colspan="9" class="empty-state">暂无投递记录</td></tr>';return;}
  const map={}; webhooksCache.forEach(w=>map[w.id]=w.name||('#'+w.id));
  body.innerHTML=deliveriesCache.map(d=>`<tr>
    <td>${d.id}</td><td>${esc(map[d.endpoint_id]||('#'+d.endpoint_id))}</td><td>${d.event_id||'-'}</td>
    <td><span class="pill ${d.status==='success'?'ok':(d.status==='failed'?'bad':'')}">${esc(d.status)}</span></td>
    <td>${d.attempts}</td><td>${d.http_code??'-'}</td>
    <td class="wrap">${esc(d.last_error||'')}</td><td class="mono">${esc(d.updated_at||d.created_at)}</td>
    <td>${d.status!=='success'?`<button class="btn btn-sm" onclick="retryDelivery(${d.id})">重试</button>`:''}</td>
  </tr>`).join('');
}
async function retryDelivery(id){
  const r=await apiAction('automation_retry_delivery',{id});
  toast(r.ok?'重试成功':(r.error||'重试失败'));
  await loadDeliveries(); await loadWebhooks();
}
async function refreshAll(){await Promise.all([loadStatus(),loadRules(),loadWebhooks()]);await Promise.all([loadEvents(),loadDeliveries()]);}
refreshAll();
</script>
</body>
</html>

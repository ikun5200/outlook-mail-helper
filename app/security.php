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
<title>安全中心 - Outlook 邮箱助手</title>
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
    <span class="crumb">/ 安全中心</span>
  </div>
  <div class="page-actions">
    <a class="btn" href="dashboard.php">← 返回控制台</a>
    <button class="btn" onclick="toggleTheme()">切换主题</button>
  </div>
</header>
<main class="page-container">
  <div class="page-heading">
    <div>
      <h1>安全治理中心</h1>
      <p>多 API Key（哈希存储 + 作用域 + 独立限流/IP 白名单/有效期）、审计日志、登录限流与 CSRF 保护。</p>
    </div>
    <div class="form-actions">
      <button class="btn" onclick="refreshAll()">刷新</button>
    </div>
  </div>

  <section class="panel">
    <div class="panel-hd"><h2>外部 API 总开关</h2><span class="muted">关闭后所有 /api/v1 请求返回 401</span></div>
    <div class="panel-bd">
      <div class="step-grid">
        <div class="metric-card"><div class="k">当前状态</div><div class="v" id="apiStatus">加载中…</div><div class="s" id="apiKeyCount"></div></div>
        <div class="metric-card"><div class="k">说明</div><div class="v" style="font-size:13px;font-weight:500">API Key 明文只在创建/轮换时显示一次，数据库只保存 SHA-256 哈希。</div><div class="s">请妥善保存生成的 Key 到调用方配置。</div></div>
      </div>
      <div class="form-actions" style="margin-top:12px">
        <button class="btn btn-ok" id="btnToggleApi" onclick="toggleApi()">切换总开关</button>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2 id="keyFormTitle">创建 API Key</h2><span class="muted">选择最小必要权限，避免给 admin</span></div>
    <div class="panel-bd">
      <div id="newKeyBox" class="alert ok" style="display:none"></div>
      <form id="keyForm" class="form-grid" onsubmit="saveKey(event)">
        <input type="hidden" id="key_id" value="">
        <div class="col-4"><label for="key_name">名称</label><input id="key_name" placeholder="如：注册脚本" required></div>
        <div class="col-4"><label for="key_ip">IP 白名单（留空使用全局）</label><input id="key_ip" placeholder="127.0.0.1,192.168.1.0/24"></div>
        <div class="col-2" style="grid-column:span 2"><label for="key_rate">限流(次/分，0=全局)</label><input type="number" id="key_rate" value="0" min="0" max="10000"></div>
        <div class="col-2" style="grid-column:span 2"><label for="key_expires">有效期至（留空永久）</label><input type="datetime-local" id="key_expires"></div>
        <div class="col-12">
          <label>权限作用域</label>
          <div id="scopeBox" class="form-actions" style="gap:6px 14px">加载中…</div>
        </div>
        <div class="col-12 form-actions">
          <label class="form-check"><input type="checkbox" id="key_enabled" checked> 启用</label>
          <button type="submit" class="btn btn-main" id="keySubmit">创建 API Key</button>
          <button type="button" class="btn" onclick="resetKeyForm()">重置</button>
        </div>
      </form>
      <div class="table-scroll" style="margin-top:12px">
        <table class="data-table">
          <thead><tr><th>ID</th><th>名称</th><th>前缀</th><th>作用域</th><th>IP 白名单</th><th>限流</th><th>状态</th><th>有效期至</th><th>最近使用</th><th>操作</th></tr></thead>
          <tbody id="keysBody"><tr><td colspan="10" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>审计日志</h2><span class="muted">记录登录、后台写操作、外部 API 写请求与导出</span></div>
    <div class="panel-bd">
      <div class="form-grid" style="margin-bottom:10px">
        <div class="col-3"><label for="auditActor">操作者类型</label>
          <select id="auditActor"><option value="">全部</option><option value="admin">管理员</option><option value="api_key">API Key</option><option value="system">系统</option></select>
        </div>
        <div class="col-4"><label for="auditAction">动作包含</label><input id="auditAction" placeholder="如 api 或 ui:save"></div>
        <div class="col-4"><label for="auditSearch">关键词</label><input id="auditSearch" placeholder="账号/摘要/IP"></div>
        <div class="col-1" style="grid-column:span 1"><button class="btn btn-main" onclick="loadAudit()">查询</button></div>
      </div>
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>ID</th><th>时间</th><th>操作者</th><th>动作</th><th>对象</th><th>摘要</th><th>IP</th></tr></thead>
          <tbody id="auditBody"><tr><td colspan="7" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>
</main>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script>
let keysCache=[], scopesMap={}, apiEnabled=false;
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function toast(msg){const el=document.getElementById('toast');el.textContent=msg;el.style.display='block';setTimeout(()=>el.style.display='none',2600);}
function toggleTheme(){const cur=document.documentElement.dataset.theme==='dark'?'dark':'light';const next=cur==='dark'?'light':'dark';document.documentElement.dataset.theme=next;try{localStorage.setItem('omh-theme',next);}catch(e){}}
async function apiGet(action){const r=await fetch('api.php?action='+action,{headers:{'X-Requested-With':'XMLHttpRequest'}});return await r.json();}
async function apiPost(action,body){const r=await fetch('api.php?action='+action,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},body:JSON.stringify(body||{})});return await r.json();}
function renderScopes(selected){
  const box=document.getElementById('scopeBox');
  const sel=new Set(selected||['read']);
  box.innerHTML=Object.keys(scopesMap).map(s=>`<label class="form-check"><input type="checkbox" class="scope-cb" value="${esc(s)}" ${sel.has(s)?'checked':''}> ${esc(scopesMap[s])}</label>`).join('');
}
function showNewKey(key){
  const box=document.getElementById('newKeyBox');
  box.style.display='block';
  box.innerHTML=`<div style="font-weight:600;margin-bottom:6px">新 API Key 已生成（只显示一次，请立即保存）：</div>
    <div class="mono break" id="newKeyText" style="font-size:13px;margin-bottom:8px">${esc(key.plain_key)}</div>
    <button class="btn btn-sm" onclick="copyKey()">复制 API Key</button>
    <button class="btn btn-sm" onclick="document.getElementById('newKeyBox').style.display='none'">收起</button>`;
}
function copyKey(){
  const t=(document.getElementById('newKeyText')||{}).textContent||'';
  navigator.clipboard.writeText(t).then(()=>toast('已复制 API Key')).catch(()=>toast('复制失败，请手动选择复制'));
}
async function loadKeys(){
  const r=await apiGet('security_api_keys_list');
  if(!r.ok){toast(r.error||'读取失败');return;}
  keysCache=r.keys||[]; scopesMap=r.scopes||{}; apiEnabled=!!r.api_enabled;
  document.getElementById('apiStatus').innerHTML=apiEnabled?'<span class="pill ok">已启用</span>':'<span class="pill bad">已关闭</span>';
  document.getElementById('apiKeyCount').textContent='共 '+keysCache.length+' 个 API Key'+(apiEnabled?'':' · 需打开总开关后调用方才能访问');
  document.getElementById('btnToggleApi').textContent=apiEnabled?'关闭外部 API':'启用外部 API';
  renderScopes(Array.from(new Set(Array.from(document.querySelectorAll('.scope-cb:checked')).map(x=>x.value))).length?Array.from(new Set(Array.from(document.querySelectorAll('.scope-cb:checked')).map(x=>x.value))):['read']);
  const body=document.getElementById('keysBody');
  if(!keysCache.length){body.innerHTML='<tr><td colspan="10" class="empty-state">还没有 API Key，在上方创建一个</td></tr>';return;}
  body.innerHTML=keysCache.map(k=>`<tr>
    <td>${k.id}</td><td class="wrap">${esc(k.name)}</td><td class="mono">${esc(k.key_prefix)}…</td>
    <td class="wrap">${(k.scopes||[]).map(s=>`<span class="pill ${s==='admin'?'warn':'accent'}">${esc(s)}</span>`).join(' ')}</td>
    <td class="wrap mono">${esc(k.ip_whitelist||'全局')}</td>
    <td>${k.rate_limit>0?k.rate_limit:'全局'}</td>
    <td><span class="pill ${k.enabled?'ok':'bad'}">${k.enabled?'启用':'停用'}</span></td>
    <td class="mono">${esc(k.expires_at||'永久')}</td>
    <td class="mono">${esc(k.last_used_at||'从未')}${k.last_used_ip?' · '+esc(k.last_used_ip):''}</td>
    <td>
      <button class="btn btn-sm" onclick="editKey(${k.id})">编辑</button>
      <button class="btn btn-sm" onclick="toggleKey(${k.id})">${k.enabled?'停用':'启用'}</button>
      <button class="btn btn-sm" onclick="rotateKey(${k.id})">轮换</button>
      <button class="btn btn-sm btn-bad" onclick="deleteKey(${k.id})">删除</button>
    </td>
  </tr>`).join('');
}
async function toggleApi(){
  const r=await apiPost('security_toggle_api',{});
  if(!r.ok){toast(r.error||'操作失败');return;}
  toast(r.api_enabled?'外部 API 已启用':'外部 API 已关闭');
  await loadKeys();
}
function resetKeyForm(){
  document.getElementById('key_id').value='';
  document.getElementById('key_name').value='';
  document.getElementById('key_ip').value='';
  document.getElementById('key_rate').value='0';
  document.getElementById('key_expires').value='';
  document.getElementById('key_enabled').checked=true;
  document.getElementById('keyFormTitle').textContent='创建 API Key';
  document.getElementById('keySubmit').textContent='创建 API Key';
  renderScopes(['read']);
}
function editKey(id){
  const k=keysCache.find(x=>+x.id===+id); if(!k) return;
  document.getElementById('key_id').value=k.id;
  document.getElementById('key_name').value=k.name||'';
  document.getElementById('key_ip').value=k.ip_whitelist||'';
  document.getElementById('key_rate').value=k.rate_limit||0;
  document.getElementById('key_expires').value=(k.expires_at||'').replace(' ','T').slice(0,16);
  document.getElementById('key_enabled').checked=!!k.enabled;
  renderScopes(k.scopes||['read']);
  document.getElementById('keyFormTitle').textContent='编辑 API Key #'+k.id;
  document.getElementById('keySubmit').textContent='保存修改';
  window.scrollTo({top:0,behavior:'smooth'});
}
async function saveKey(e){
  e.preventDefault();
  const id=document.getElementById('key_id').value;
  const scopes=Array.from(document.querySelectorAll('.scope-cb:checked')).map(x=>x.value);
  const payload={
    id,
    name:document.getElementById('key_name').value,
    ip_whitelist:document.getElementById('key_ip').value,
    rate_limit:document.getElementById('key_rate').value,
    expires_at:document.getElementById('key_expires').value,
    enabled:document.getElementById('key_enabled').checked?1:0,
    scopes
  };
  const action=id?'security_api_key_update':'security_api_key_create';
  const r=await apiPost(action,payload);
  if(!r.ok){toast(r.error||'保存失败');return;}
  toast(id?'已保存':'API Key 已创建');
  if(!id && r.key && r.key.plain_key) showNewKey(r.key);
  resetKeyForm();
  await loadKeys();
}
async function toggleKey(id){
  const k=keysCache.find(x=>+x.id===+id); if(!k) return;
  const r=await apiPost('security_api_key_update',{id,name:k.name,ip_whitelist:k.ip_whitelist,rate_limit:k.rate_limit,scopes:k.scopes,expires_at:k.expires_at||'',enabled:k.enabled?0:1});
  if(!r.ok){toast(r.error||'操作失败');return;}
  toast(k.enabled?'已停用':'已启用'); await loadKeys();
}
async function rotateKey(id){
  if(!confirm('轮换后旧 Key 立即失效，确定继续？')) return;
  const r=await apiPost('security_api_key_rotate',{id});
  if(!r.ok){toast(r.error||'轮换失败');return;}
  if(r.key&&r.key.plain_key) showNewKey(r.key);
  toast('已轮换，请保存新 Key'); await loadKeys();
}
async function deleteKey(id){
  if(!confirm('确定删除该 API Key？调用方将立即无法访问。')) return;
  const r=await apiPost('security_api_key_delete',{id});
  if(!r.ok){toast(r.error||'删除失败');return;}
  toast('已删除'); await loadKeys();
}
async function loadAudit(){
  const q=new URLSearchParams({
    actor_type:document.getElementById('auditActor').value,
    action_filter:document.getElementById('auditAction').value.trim(),
    search:document.getElementById('auditSearch').value.trim(),
    limit:'100'
  });
  const r=await apiGet('security_audit_logs&'+q.toString());
  const body=document.getElementById('auditBody');
  if(!r.ok){body.innerHTML='<tr><td colspan="7" class="empty-state">读取失败</td></tr>';return;}
  const logs=r.logs||[];
  if(!logs.length){body.innerHTML='<tr><td colspan="7" class="empty-state">暂无审计日志</td></tr>';return;}
  body.innerHTML=logs.map(l=>`<tr>
    <td>${l.id}</td><td class="mono">${esc(l.created_at)}</td>
    <td><span class="pill ${l.actor_type==='api_key'?'accent':'ok'}">${esc(l.actor_type)}</span> ${esc(l.actor_name||'')}</td>
    <td class="mono wrap">${esc(l.action)}</td>
    <td class="wrap">${esc(l.target_type||'')} ${esc(l.target_id||'')}</td>
    <td class="wrap">${esc(l.summary||'')}</td>
    <td class="mono">${esc(l.ip||'')}</td>
  </tr>`).join('');
}
async function refreshAll(){await loadKeys(); await loadAudit();}
refreshAll();
</script>
</body>
</html>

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
<title>备份迁移 - Outlook 邮箱助手</title>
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
    <span class="crumb">/ 备份迁移</span>
  </div>
  <div class="page-actions">
    <a class="btn" href="dashboard.php">← 返回控制台</a>
    <button class="btn" onclick="toggleTheme()">切换主题</button>
  </div>
</header>
<main class="page-container">
  <div class="page-heading">
    <div>
      <h1>备份与迁移中心</h1>
      <p>加密快照（AES-256-GCM）、恢复预检与事务恢复、恢复前自动快照、定时备份与 WebDAV 异地留存。</p>
    </div>
    <div class="form-actions">
      <button class="btn" onclick="refreshAll()">刷新</button>
    </div>
  </div>

  <div id="lastResultBox" class="alert" style="display:none"></div>

  <section class="panel">
    <div class="panel-hd"><h2>备份状态</h2><span class="muted">定时任务与口令在「设置 → 备份与迁移」配置</span></div>
    <div class="panel-bd">
      <div class="step-grid">
        <div class="metric-card"><div class="k">备份口令</div><div class="v" id="sPass">—</div><div class="s">至少 8 位；请妥善保管，忘记无法解密</div></div>
        <div class="metric-card"><div class="k">本地快照</div><div class="v" id="sCount">—</div><div class="s" id="sRetention"></div></div>
        <div class="metric-card"><div class="k">定时加密备份</div><div class="v" id="sSched">—</div><div class="s" id="sSchedSub"></div></div>
        <div class="metric-card"><div class="k">WebDAV 上传</div><div class="v" id="sDav">—</div><div class="s break" id="sDavSub"></div></div>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>创建加密快照</h2><span class="muted">包含账号、设置、自动化规则与 Webhook 配置</span></div>
    <div class="panel-bd">
      <div id="createResult" class="alert ok" style="display:none"></div>
      <form class="form-grid" onsubmit="createSnapshot(event)">
        <div class="col-4"><label for="bkName">快照名称（可选）</label><input id="bkName" placeholder="如：升级前备份"></div>
        <div class="col-4"><label for="bkPass">备份口令（留空使用设置中的口令）</label><input type="password" id="bkPass" autocomplete="new-password" placeholder="至少 8 位"></div>
        <div class="col-4 form-actions" style="align-items:center;padding-top:18px">
          <label class="form-check"><input type="checkbox" id="bkUpload"> 同时上传到 WebDAV</label>
          <button type="submit" class="btn btn-main" id="btnCreate">创建快照</button>
        </div>
      </form>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>本地快照</h2><span class="muted">文件保存在 data/backups/，下载后可用于迁移到其他部署</span></div>
    <div class="panel-bd flush">
      <div class="table-scroll">
        <table class="data-table">
          <thead><tr><th>ID</th><th>名称</th><th>创建时间</th><th>大小</th><th>内容</th><th>来源</th><th>文件</th><th>操作</th></tr></thead>
          <tbody id="snapBody"><tr><td colspan="8" class="empty-state">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </section>

  <section class="panel">
    <div class="panel-hd"><h2>恢复与迁移</h2><span class="muted">先预检再确认恢复；恢复前会自动生成一份当前状态的加密快照</span></div>
    <div class="panel-bd">
      <div class="form-grid">
        <div class="col-4"><label for="rsSnap">选择已有快照</label>
          <select id="rsSnap" onchange="onSourceChange()"><option value="">— 选择快照 —</option></select>
        </div>
        <div class="col-4"><label for="rsFile">或上传备份文件（.omhbak，≤5MB）</label>
          <input type="file" id="rsFile" accept=".omhbak,.json,application/json" onchange="onSourceChange()">
        </div>
        <div class="col-4"><label for="rsPass">备份口令（留空使用设置中的口令）</label>
          <input type="password" id="rsPass" autocomplete="new-password" placeholder="解密口令" oninput="onSourceChange()">
        </div>
        <div class="col-12 form-actions">
          <button type="button" class="btn btn-main" id="btnPreflight" onclick="runPreflight()">预检对比</button>
          <button type="button" class="btn btn-ok" id="btnRestore" onclick="runRestore()" disabled>确认恢复</button>
        </div>
      </div>
      <div id="preflightBox" style="margin-top:14px"></div>
    </div>
  </section>
</main>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script>
let snapshotsCache=[];
let pendingSource=null;
let lastPreflight=null;
function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function toast(msg){const el=document.getElementById('toast');el.textContent=msg;el.style.display='block';setTimeout(()=>el.style.display='none',2600);}
function toggleTheme(){const cur=document.documentElement.dataset.theme==='dark'?'dark':'light';const next=cur==='dark'?'light':'dark';document.documentElement.dataset.theme=next;try{localStorage.setItem('omh-theme',next);}catch(e){}}
async function apiGet(action){const r=await fetch('api.php?action='+action,{headers:{'X-Requested-With':'XMLHttpRequest'}});return await r.json();}
async function apiPost(action,body){const r=await fetch('api.php?action='+action,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},body:JSON.stringify(body||{})});return await r.json();}
function fmtSize(n){n=Number(n)||0;if(n<1024)return n+' B';if(n<1048576)return (n/1024).toFixed(1)+' KB';return (n/1048576).toFixed(2)+' MB';}
function manifestText(m){m=m||{};return '账号 '+(m.accounts??0)+' · 设置 '+(m.settings??0)+' · 规则 '+(m.rules??0)+' · Webhook '+(m.webhooks??0);}

function renderSummary(s){
  s=s||{};
  document.getElementById('sPass').innerHTML=s.passphrase_set?'<span class="pill ok">已配置</span>':'<span class="pill warn">未配置</span>';
  document.getElementById('sCount').textContent=(s.snapshot_count??0)+' 份';
  document.getElementById('sRetention').textContent='保留上限 '+s.retention_count+' 份，超出自动清理最旧快照';
  document.getElementById('sSched').innerHTML=s.scheduler_enabled?'<span class="pill ok">已开启</span>':'<span class="pill">已关闭</span>';
  document.getElementById('sSchedSub').textContent='间隔 '+s.scheduler_interval_minutes+' 分钟'+(s.last_run_at?' · 最近：'+s.last_run_at:' · 从未执行');
  document.getElementById('sDav').innerHTML=s.webdav_enabled?'<span class="pill ok">已开启</span>':'<span class="pill">已关闭</span>';
  document.getElementById('sDavSub').textContent=s.webdav_enabled?(s.webdav_url+(s.webdav_path?' / '+s.webdav_path:'')):'在设置中配置 WebDAV 地址后启用';
  const box=document.getElementById('lastResultBox');
  if(s.last_result){box.style.display='block';box.textContent='最近一次定时备份：'+s.last_result;}else{box.style.display='none';}
}

async function loadSnapshots(){
  const r=await apiGet('backup_list');
  if(!r.ok){toast(r.error||'读取快照失败');return;}
  snapshotsCache=r.snapshots||[];
  renderSummary(r.summary||{});
  const body=document.getElementById('snapBody');
  if(!snapshotsCache.length){body.innerHTML='<tr><td colspan="8" class="empty-state">还没有快照，在上方创建第一份加密备份</td></tr>';}
  else{
    body.innerHTML=snapshotsCache.map(s=>`<tr>
      <td>${s.id}</td>
      <td class="wrap">${esc(s.name)}</td>
      <td class="mono">${esc(s.created_at)}</td>
      <td>${fmtSize(s.size)}</td>
      <td class="wrap">${esc(manifestText(s.manifest))}</td>
      <td><span class="pill ${s.source==='pre-restore'?'warn':(s.source==='scheduler'?'accent':'')}">${esc(s.source)}</span></td>
      <td>${s.exists?'<span class="pill ok">存在</span>':'<span class="pill bad">缺失</span>'}</td>
      <td>
        <a class="btn btn-sm" href="api.php?action=backup_download&id=${s.id}">下载</a>
        <button class="btn btn-sm" onclick="pickRestore(${s.id})" ${s.exists?'':'disabled'}>用于恢复</button>
        <button class="btn btn-sm btn-bad" onclick="deleteSnapshot(${s.id})">删除</button>
      </td>
    </tr>`).join('');
  }
  const sel=document.getElementById('rsSnap');
  const cur=sel.value;
  sel.innerHTML='<option value="">— 选择快照 —</option>'+snapshotsCache.filter(s=>s.exists).map(s=>`<option value="${s.id}">#${s.id} · ${esc(s.name)} · ${esc(s.created_at)}</option>`).join('');
  if(cur && snapshotsCache.some(s=>String(s.id)===cur && s.exists)) sel.value=cur;
}

async function createSnapshot(e){
  e.preventDefault();
  const btn=document.getElementById('btnCreate');
  btn.disabled=true;btn.textContent='创建中…';
  try{
    const r=await apiPost('backup_create',{
      name:document.getElementById('bkName').value.trim(),
      passphrase:document.getElementById('bkPass').value,
      upload:document.getElementById('bkUpload').checked
    });
    if(!r.ok){toast(r.error||'创建失败');return;}
    const box=document.getElementById('createResult');
    box.style.display='block';box.textContent='快照已创建：'+(r.summary||'成功');
    document.getElementById('bkName').value='';
    document.getElementById('bkPass').value='';
    toast('加密快照已创建');
    await loadSnapshots();
  }catch(err){toast('创建异常');}
  finally{btn.disabled=false;btn.textContent='创建快照';}
}

async function deleteSnapshot(id){
  if(!confirm('确定删除快照 #'+id+'？本地备份文件也会被删除。')) return;
  const r=await apiPost('backup_delete',{id});
  if(!r.ok){toast(r.error||'删除失败');return;}
  toast('快照已删除');
  onSourceChange();
  await loadSnapshots();
}

function pickRestore(id){
  document.getElementById('rsSnap').value=String(id);
  document.getElementById('rsFile').value='';
  onSourceChange();
  document.getElementById('rsPass').focus();
  window.scrollTo({top:document.getElementById('preflightBox').getBoundingClientRect().top+window.scrollY-120,behavior:'smooth'});
}

function onSourceChange(){
  pendingSource=null; lastPreflight=null;
  document.getElementById('btnRestore').disabled=true;
  document.getElementById('preflightBox').innerHTML='';
}

function readFileAsBase64(file){
  return new Promise((resolve,reject)=>{
    const fr=new FileReader();
    fr.onload=()=>resolve(String(fr.result||''));
    fr.onerror=()=>reject(new Error('读取文件失败'));
    fr.readAsDataURL(file);
  });
}

async function buildSource(){
  const fileInput=document.getElementById('rsFile');
  const snapId=document.getElementById('rsSnap').value;
  if(fileInput.files && fileInput.files.length){
    if(fileInput.files[0].size > 5*1024*1024) throw new Error('文件超过 5MB，请使用 CLI 恢复');
    const b64=await readFileAsBase64(fileInput.files[0]);
    return {content_base64:b64, filename:fileInput.files[0].name};
  }
  if(snapId) return {id:Number(snapId)};
  throw new Error('请选择已有快照或上传备份文件');
}

async function runPreflight(){
  const btn=document.getElementById('btnPreflight');
  btn.disabled=true;btn.textContent='预检中…';
  try{
    const src=await buildSource();
    const pass=document.getElementById('rsPass').value;
    const r=await apiPost('backup_preflight',Object.assign({},src,{passphrase:pass}));
    if(!r.ok){toast(r.error||'预检失败');document.getElementById('preflightBox').innerHTML='<div class="alert bad">'+esc(r.error||'预检失败')+'</div>';return;}
    pendingSource=src; lastPreflight=r;
    renderPreflight(r);
    document.getElementById('btnRestore').disabled=false;
    toast('预检完成，请确认对比结果');
  }catch(err){toast(err.message||'预检异常');}
  finally{btn.disabled=false;btn.textContent='预检对比';}
}

function sampleList(title, items, render){
  if(!items||!items.length) return '';
  return `<div style="margin-top:8px"><div class="muted" style="font-size:12px;font-weight:600;margin-bottom:4px">${esc(title)}</div><div class="break" style="font-size:12px;line-height:1.7">${items.map(render).join('<br>')}</div></div>`;
}

function renderPreflight(r){
  const p=r.preflight||{};
  const m=r.meta||{};
  let html=`<div class="alert ok">来源：<b>${esc(r.source)}</b> · 备份版本 ${esc(r.meta.app_version||'')} · 备份时间 ${esc(m.created_at||'')} · 名称 ${esc(m.name||'')}<br>备份内容：${esc(manifestText(r.manifest))}</div>`;
  html+=`<div class="step-grid">
    <div class="metric-card"><div class="k">当前账号</div><div class="v">${p.current_total??0}</div></div>
    <div class="metric-card"><div class="k">新增（备份有、当前无）</div><div class="v" style="color:var(--ok)">+${p.added??0}</div></div>
    <div class="metric-card"><div class="k">更新（凭证/状态不同）</div><div class="v" style="color:var(--accent)">~${p.updated??0}</div></div>
    <div class="metric-card"><div class="k">相同（无需变更）</div><div class="v">${p.same??0}</div></div>
    <div class="metric-card"><div class="k">冲突/无效行</div><div class="v" style="color:var(--danger)">${p.conflict??0}</div></div>
    <div class="metric-card"><div class="k">当前有、备份无</div><div class="v" style="color:var(--warn)">${p.deleted??0}</div></div>
  </div>`;
  const s=p.samples||{};
  html+=sampleList('将新增的账号（前 50 条）', s.added, e=>`<span class="mono">${esc(e)}</span>`);
  html+=sampleList('将更新的账号（前 50 条）', s.updated, e=>`<span class="mono">${esc(e.email)}</span> <span class="muted">[${esc((e.fields||[]).join(', '))}]</span>`);
  html+=sampleList('冲突/无效行（将跳过）', s.conflict, e=>`<span class="mono">${esc(e.email||'(空)')}</span> <span class="muted">${esc(e.reason||'')}</span>`);
  html+=sampleList('当前有、备份无的账号（仅勾选“删除缺失账号”时删除）', s.deleted, e=>`<span class="mono">${esc(e)}</span>`);
  html+=`<div style="margin-top:14px;padding-top:12px;border-top:1px solid var(--line)">
    <div style="font-weight:600;font-size:13px;margin-bottom:6px">恢复选项</div>
    <div class="form-actions" style="gap:6px 16px">
      <label class="form-check"><input type="checkbox" id="optDeleteMissing"> 删除缺失账号（当前有、备份无的将删除，危险）</label>
      <label class="form-check"><input type="checkbox" id="optRestoreSettings"> 合并设置（设置项以备份为准）</label>
      <label class="form-check"><input type="checkbox" id="optRestoreAutomation"> 替换自动化规则与 Webhook</label>
    </div>
    <div class="muted" style="font-size:12px;margin-top:6px">点击“确认恢复”前会自动创建一份当前状态的加密快照；账号更新按邮箱匹配，恢复只影响账号字段，不会改变当前 API Key。</div>
  </div>`;
  document.getElementById('preflightBox').innerHTML=html;
}

async function runRestore(){
  if(!pendingSource){toast('请先执行预检');return;}
  if(!confirm('确认按预检结果恢复？\n恢复前会自动生成当前状态的加密快照。')) return;
  const btn=document.getElementById('btnRestore');
  btn.disabled=true; btn.textContent='恢复中…';
  try{
    const payload=Object.assign({},pendingSource,{
      passphrase:document.getElementById('rsPass').value,
      confirm:1,
      delete_missing:document.getElementById('optDeleteMissing')?.checked?1:0,
      restore_settings:document.getElementById('optRestoreSettings')?.checked?1:0,
      restore_automation:document.getElementById('optRestoreAutomation')?.checked?1:0
    });
    const r=await apiPost('backup_restore',payload);
    if(!r.ok){toast(r.error||'恢复失败');document.getElementById('preflightBox').innerHTML='<div class="alert bad">'+esc(r.error||'恢复失败')+'</div>';return;}
    const pre=r.pre_restore_snapshot||{};
    toast('恢复完成');
    document.getElementById('preflightBox').innerHTML=`<div class="alert ok"><b>恢复完成</b><br>${esc(r.summary||'')}<br>恢复前自动快照：${pre.id?('<a href="api.php?action=backup_download&id='+pre.id+'">#'+pre.id+' '+esc(pre.name||'')+'</a>'):'—'}</div>`;
    document.getElementById('btnRestore').disabled=true;
    pendingSource=null; lastPreflight=null;
    await loadSnapshots();
  }catch(err){toast('恢复异常');}
  finally{btn.textContent='确认恢复';}
}

async function refreshAll(){await loadSnapshots();}
refreshAll();
</script>
</body>
</html>

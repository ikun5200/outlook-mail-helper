<?php require __DIR__ . '/config.php'; check_auth(); ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="theme-color" media="(prefers-color-scheme: light)" content="#FFFFFF">
<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#0F1218">
<meta name="color-scheme" content="light dark">
<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
<title>Outlook 邮箱助手</title>
<link rel="icon" href="static/image/favicon/favicon.svg">
<link rel="stylesheet" href="static/css/base.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
<link rel="stylesheet" href="static/css/app.css?v=<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?>">
<script>
(function(){
  try{
    var t = localStorage.getItem('omh-theme');
    if(t !== 'light' && t !== 'dark'){
      t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }
    document.documentElement.dataset.theme = t;
    window.__omhTheme = t;
  }catch(e){}
})();
</script>
</head>
<body>
<nav class="topbar">
  <div class="topbar-left">
    <div class="brand">Outlook<span>助手</span></div>
    <span class="version-badge" title="当前程序版本">v<?= htmlspecialchars(APP_VERSION, ENT_QUOTES, 'UTF-8') ?></span>
    <input class="search" id="searchInput" type="search" placeholder="搜索邮箱 / 备注  ( / )" aria-label="搜索邮箱或备注" oninput="doSearch()">
  </div>
  <div class="nav-actions">
    <button class="btn btn-main" onclick="openAdd()">+ 添加</button>
    <button class="btn hide-md" onclick="openImport()">导入</button>
    <button class="btn btn-ok hide-md" id="btnCheckAll" onclick="checkAll()">批量验活</button>
    <button class="btn hide-md" id="btnRefreshTokens" onclick="refreshTokens()" title="仅 OAuth 刷新 refresh_token 并写回">刷新令牌</button>
    <div class="nav-more-wrap">
      <button class="btn" id="btnMore" onclick="toggleMoreMenu(event)" aria-expanded="false">更多</button>
      <div class="nav-more" id="moreMenu">
        <button class="btn" onclick="refreshTokens()">刷新令牌</button>
        <a class="btn" href="api.php?action=export_txt&type=live" id="btnExportLive" onclick="syncExportLinks()">导出 Live</a>
        <a class="btn" href="api.php?action=export_txt&type=dead" id="btnExportDead">导出 Dead</a>
        <a class="btn" href="api.php?action=export" id="btnExportJson">导出 JSON</a>
        <a class="btn" href="get_token.php">拿 Token</a>
        <a class="btn" href="automation.php">自动化</a>
        <a class="btn" href="security.php">安全中心</a>
        <a class="btn" href="health.php">健康中心</a>
        <a class="btn" href="backup.php">备份迁移</a>
        <hr>
        <a class="btn" href="<?= htmlspecialchars(APP_REPO_URL, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">GitHub 仓库</a>
        <button class="btn danger" onclick="doLogout()">退出登录</button>
      </div>
    </div>
    <button class="btn icon-only" id="btnTheme" onclick="toggleTheme()" title="切换深浅色主题" aria-label="切换主题">◐</button>
    <button class="btn" onclick="openSettings()">设置</button>
  </div>
</nav>

<div id="jobBar">
  <div class="jobbar-inner">
    <strong id="jobBarTitle">验活任务</strong>
    <span id="jobBarText" style="font-size:12px;opacity:.9"></span>
    <div class="progress" style="flex:1;min-width:100px;margin:0"><i id="jobBarProg"></i></div>
    <button class="btn" onclick="openCheckPanel()">查看</button>
    <button class="btn" onclick="abortCheck()">停止</button>
  </div>
</div>
<div class="wrap">
  <div class="stats" role="group" aria-label="账号统计">
    <button type="button" class="stat" data-stat="all" onclick="filterStatus('all')"><div class="n" id="stTotal">0</div><div class="l">全部账号</div></button>
    <button type="button" class="stat" data-stat="live" onclick="filterStatus('live')"><div class="n ok" id="stLive">0</div><div class="l">Live 存活</div></button>
    <button type="button" class="stat" data-stat="dead" onclick="filterStatus('dead')"><div class="n bad" id="stDead">0</div><div class="l">Dead 失效</div></button>
    <button type="button" class="stat" data-stat="unknown" onclick="filterStatus('unknown')"><div class="n warn" id="stUnk">0</div><div class="l">未检测</div></button>
  </div>

  <div class="toolbar" id="statusToolbar">
    <button class="btn filter-chip active" data-status="all" onclick="filterStatus('all')">全部<span class="n" id="cAll">0</span></button>
    <button class="btn filter-chip" data-status="live" onclick="filterStatus('live')">Live<span class="n" id="cLive">0</span></button>
    <button class="btn filter-chip" data-status="dead" onclick="filterStatus('dead')">Dead<span class="n" id="cDead">0</span></button>
    <button class="btn filter-chip" data-status="unknown" onclick="filterStatus('unknown')">未检测<span class="n" id="cUnk">0</span></button>
    <button class="btn" onclick="selectAllFiltered(true)">全选当前</button>
    <button class="btn" onclick="selectAllFiltered(false)">取消选择</button>
    <button class="btn" onclick="invertSelection()">反选</button>
    <button class="btn" onclick="clearFilters()">清除筛选</button>
    <span class="toolbar-spacer"></span>
    <span class="result-count" id="listCount">点击卡片查看邮件</span>
    <button class="btn" id="btnDensity" onclick="toggleDensity()" title="切换卡片视图 / 列表视图">列表视图</button>
  </div>
  <div class="toolbar secondary" id="groupToolbar">
    <button class="btn filter-chip active" data-group="all" onclick="filterGroup('all')">全部域名<span class="n" id="gAll">0</span></button>
    <button class="btn filter-chip" data-group="hotmail" onclick="filterGroup('hotmail')">Hotmail<span class="n" id="gHotmail">0</span></button>
    <button class="btn filter-chip" data-group="outlook" onclick="filterGroup('outlook')">Outlook<span class="n" id="gOutlook">0</span></button>
    <button class="btn filter-chip" data-group="other" onclick="filterGroup('other')">其他<span class="n" id="gOther">0</span></button>
    <span class="toolbar-spacer"></span>
    <button class="btn btn-bad" onclick="deleteDead()">清理 Dead</button>
    <button class="btn btn-bad" onclick="deleteByScope('live')">删除全部 Live</button>
    <button class="btn btn-bad" onclick="deleteByScope('all')">删除全部账号</button>
  </div>

  <div class="bulkbar" id="bulkBar">
    <strong id="bulkCount">已选 0</strong>
    <button class="btn btn-bad" onclick="deleteSelected()">删除选中</button>
    <button class="btn" onclick="remarkSelected('set')">设置备注</button>
    <button class="btn" onclick="remarkSelected('append')">追加备注</button>
    <button class="btn" onclick="remarkSelected('clear')">清空备注</button>
    <button class="btn" onclick="checkSelected()">验活选中</button>
    <button class="btn" onclick="refreshSelected()">刷新选中令牌</button>
    <button class="btn" onclick="selectAllFiltered(false)">取消选择</button>
  </div>

  <div id="grid" class="grid"></div>
  <div class="pager" id="pagerBar"></div>
</div>

<!-- form modal -->
<div class="modal" id="formModal">
  <div class="modal-box modal-sm" id="formModalBox">
    <div class="modal-hd"><strong id="modalTitle">标题</strong><button class="btn" onclick="closeModals()">关闭</button></div>
    <div class="modal-bd" id="modalForm"></div>
    <div class="modal-ft">
      <button class="btn" onclick="closeModals()">取消</button>
      <button class="btn btn-main" id="submitBtn">确认</button>
    </div>
  </div>
</div>

<!-- check progress -->
<div class="modal" id="checkModal">
  <div class="modal-box modal-sm">
    <div class="modal-hd">
      <strong id="checkTitle">批量验活</strong>
      <button class="btn" id="checkXBtn" onclick="hideCheckModal()" title="关闭面板（任务继续）">×</button>
    </div>
    <div class="modal-bd">
      <div id="checkSummary">准备中…</div>
      <div class="progress"><i id="checkBar"></i></div>
      <div class="log" id="checkLog"></div>
    </div>
    <div class="modal-ft">
      <button class="btn btn-bad" id="checkAbortBtn" onclick="abortCheck()">停止任务</button>
      <button class="btn" id="checkHideBtn" onclick="hideCheckModal()">后台运行</button>
      <button class="btn btn-main" id="checkCloseBtn" onclick="finishCheck()">关闭</button>
    </div>
  </div>
</div>

<!-- mail modal -->
<div class="modal" id="mailModal">
  <div class="modal-box">
    <div class="modal-hd">
      <div style="display:flex;align-items:flex-start;gap:8px;flex-wrap:wrap;min-width:0">
        <button class="btn mail-back" onclick="mailShowList()">← 返回</button>
        <div style="min-width:0;flex:1 1 auto">
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <strong id="mailTitle">邮件</strong>
            <button class="btn btn-sm" id="btnMailCopy" onclick="copyCurrentEmail()">复制邮箱</button>
            <button class="btn btn-sm" id="btnMailRemark" onclick="editCurrentRemark()">备注</button>
          </div>
          <div id="mailRemark" class="mail-remark" onclick="toggleMailRemark(this)" title="">无备注</div>
          <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
            <button class="btn btn-sm" onclick="loadMails('INBOX')">收件箱</button>
            <button class="btn btn-sm" onclick="loadMails('Junk')">垃圾箱</button>
            <button class="btn btn-sm btn-main" onclick="loadMails('all')">合并</button>
            <button class="btn btn-sm" onclick="checkOneCurrent()">重新验活</button>
          </div>
        </div>
      </div>
      <button class="btn" onclick="closeModals()">关闭</button>
    </div>
    <div class="mail-layout">
      <div class="mail-list" id="mailList"></div>
      <div class="mail-view" id="mailContent">
        <div class="mail-view-empty">选择左侧邮件</div>
      </div>
    </div>
  </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<nav class="mobile-nav" aria-label="移动端导航">
  <button type="button" onclick="mobileShowAccounts()">
    <svg viewBox="0 0 24 24"><path d="M3 7h18M3 12h18M3 17h18"/></svg>
    <span>账号</span>
  </button>
  <button type="button" onclick="checkAll()">
    <svg viewBox="0 0 24 24"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
    <span>验活</span>
  </button>
  <button type="button" onclick="openAdd()">
    <svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
    <span>添加</span>
  </button>
  <button type="button" onclick="openSettings()">
    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h.01a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v.01a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
    <span>设置</span>
  </button>
  <button type="button" onclick="toggleTheme()">
    <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
    <span>主题</span>
  </button>
</nav>

<script>
// CSRF 自动附加：所有发往 api.php 的同源请求都带上 X-CSRF-Token
const OMH_CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
(function(){
  const origFetch = window.fetch.bind(window);
  window.fetch = function(input, init){
    init = init || {};
    const url = typeof input === 'string' ? input : (input && input.url) || '';
    if(url.startsWith('api.php')){
      init.headers = Object.assign({}, init.headers || {}, {'X-CSRF-Token': OMH_CSRF});
    }
    return origFetch(input, init);
  };
})();
async function doLogout(){
  try{
    await fetch('api.php?action=logout',{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'}});
  }catch(e){}
  location.href = 'index.php';
}
let pageAccounts = [];       // 当前页轻量数据
let filter = 'all';
let groupFilter = 'all';     // all|hotmail|outlook|other
let listPage = 1;
let listPageSize = 100;
let listTotalPages = 1;
let filteredTotal = 0;
let statsCache = {total:0,live:0,dead:0,unknown:0,groups:{hotmail:0,outlook:0,other:0}};
let searchTimer = null;
let listLoading = false;
let currentMailId = null;
let currentMailEmail = '';
let currentMailRemark = '';
let mailCache = [];
let selectedIds = new Set();
let checkAbort = false;
let checkRunning = false;
let currentJobId = null;
let jobPollTimer = null;
let runtimeSettings = {};
let settingsSchema = {};
let settingsGroups = {};
let settingsTab = 'proxy';

// ---------- Theme / density / navigation helpers ----------
function applyTheme(t){
  const theme = t === 'dark' ? 'dark' : 'light';
  document.documentElement.dataset.theme = theme;
  try { localStorage.setItem('omh-theme', theme); } catch(e) {}
  window.__omhTheme = theme;
  const btn = document.getElementById('btnTheme');
  if(btn) btn.title = theme === 'dark' ? '切换到浅色主题' : '切换到深色主题';
  const meta = document.querySelector('meta[name="theme-color"]');
  if(meta) meta.setAttribute('content', theme === 'dark' ? '#0F1218' : '#FFFFFF');
}
function toggleTheme(){
  const cur = document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light';
  applyTheme(cur === 'dark' ? 'light' : 'dark');
}
function toggleMoreMenu(e){
  if(e) e.stopPropagation();
  const m = document.getElementById('moreMenu');
  const btn = document.getElementById('btnMore');
  if(!m) return;
  const open = !m.classList.contains('show');
  m.classList.toggle('show', open);
  if(btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
}
function closeMoreMenu(){
  const m = document.getElementById('moreMenu');
  const btn = document.getElementById('btnMore');
  if(m) m.classList.remove('show');
  if(btn) btn.setAttribute('aria-expanded', 'false');
}
function applyDensity(mode){
  const grid = document.getElementById('grid');
  if(!grid) return;
  const list = mode === 'list';
  grid.classList.toggle('list-mode', list);
  try { localStorage.setItem('omh-density', list ? 'list' : 'cards'); } catch(e) {}
  const btn = document.getElementById('btnDensity');
  if(btn) btn.textContent = list ? '卡片视图' : '列表视图';
}
function toggleDensity(){
  const grid = document.getElementById('grid');
  const list = grid ? grid.classList.contains('list-mode') : false;
  applyDensity(list ? 'cards' : 'list');
}
function clearFilters(){
  filter = 'all';
  groupFilter = 'all';
  const inp = document.getElementById('searchInput');
  if(inp) inp.value = '';
  listPage = 1;
  selectedIds.clear();
  syncFilterChips();
  syncExportLinks();
  renderStats();
  loadList();
}
function mobileShowAccounts(){
  closeModals();
  filterStatus('all');
  window.scrollTo({top:0, behavior:'smooth'});
}
function mailShowList(){
  const layout = document.querySelector('#mailModal .mail-layout');
  if(layout) layout.classList.remove('detail-open');
}
document.addEventListener('click', (e)=>{
  const wrap = document.querySelector('.nav-more-wrap');
  if(wrap && !wrap.contains(e.target)) closeMoreMenu();
});
document.addEventListener('keydown', (e)=>{
  if(e.key === 'Escape'){
    closeMoreMenu();
    const openModal = document.querySelector('.modal.show');
    if(openModal && openModal.id !== 'checkModal') closeModals();
    if(openModal && openModal.id === 'checkModal') hideCheckModal();
    return;
  }
  const tag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
  const typing = tag === 'input' || tag === 'textarea' || tag === 'select' || (document.activeElement && document.activeElement.isContentEditable);
  if(!typing && e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey){
    const inp = document.getElementById('searchInput');
    if(inp){ e.preventDefault(); inp.focus(); inp.select(); }
  } else if((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')){
    const inp = document.getElementById('searchInput');
    if(inp){ e.preventDefault(); inp.focus(); inp.select(); }
  }
});

function listQueryParams(extra={}){
  const kw = document.getElementById('searchInput').value.trim();
  return Object.assign({
    status: filter || 'all',
    group: groupFilter || 'all',
    q: kw
  }, extra);
}
function exportHref(action, type){
  const qs = new URLSearchParams({action});
  if(type) qs.set('type', type);
  if(groupFilter && groupFilter !== 'all') qs.set('group', groupFilter);
  return 'api.php?' + qs.toString();
}
function syncExportLinks(){
  const live = document.getElementById('btnExportLive');
  const dead = document.getElementById('btnExportDead');
  const json = document.getElementById('btnExportJson');
  if(live) live.setAttribute('onclick', "location.href='"+exportHref('export_txt','live')+"'");
  if(dead) dead.setAttribute('onclick', "location.href='"+exportHref('export_txt','dead')+"'");
  if(json) json.setAttribute('onclick', "location.href='"+exportHref('export')+"'");
}
function syncFilterChips(){
  document.querySelectorAll('#statusToolbar [data-status]').forEach(el=>{
    el.classList.toggle('active', el.dataset.status === (filter||'all'));
  });
  document.querySelectorAll('#groupToolbar [data-group]').forEach(el=>{
    el.classList.toggle('active', el.dataset.group === (groupFilter||'all'));
  });
}

function toast(msg){
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.style.display = 'block';
  setTimeout(()=>el.style.display='none', 2600);
}

function badge(status){
  if(status==='live') return '<span class="badge badge-live">LIVE</span>';
  if(status==='dead') return '<span class="badge badge-dead">DEAD</span>';
  return '<span class="badge badge-unknown">未检测</span>';
}
function groupBadge(g){
  const labels = {hotmail:'HOTMAIL', outlook:'OUTLOOK', other:'OTHER'};
  if(!g || g==='other') return '<span class="group-badge group-badge-other">OTHER</span>';
  const cls = g==='hotmail' ? 'group-badge-hotmail' : (g==='outlook' ? 'group-badge-outlook' : 'group-badge-other');
  return `<span class="group-badge ${cls}">${labels[g]||String(g).toUpperCase()}</span>`;
}

let listReqSeq = 0;
async function loadList(opts={}){
  const seq = ++listReqSeq;
  listLoading = true;
  const grid = document.getElementById('grid');
  if(grid) grid.classList.add('is-loading');
  try{
    if(opts.resetPage) listPage = 1;
    const qs = new URLSearchParams(listQueryParams({
      action: 'list',
      page: String(listPage),
      page_size: String(listPageSize)
    }));
    const res = await fetch('api.php?' + qs.toString(), {headers:{'X-Requested-With':'XMLHttpRequest'}});
    const raw = await res.text();
    if(seq !== listReqSeq) return;
    let data;
    try { data = JSON.parse(raw); }
    catch(e){ toast('列表加载失败 HTTP '+res.status); return; }
    if(!data.ok){ toast(data.error||'列表失败'); return; }
    pageAccounts = data.data || [];
    filteredTotal = data.filtered_total || 0;
    listTotalPages = data.total_pages || 1;
    listPage = data.page || listPage;
    if(data.stats) statsCache = data.stats;
    renderStats();
    renderGrid(pageAccounts);
    renderPager();
    syncFilterChips();
    syncExportLinks();
  } finally {
    if(seq === listReqSeq){
      listLoading = false;
      if(grid) grid.classList.remove('is-loading');
    }
  }
}

function renderStats(){
  const total = statsCache.total||0, live = statsCache.live||0, dead = statsCache.dead||0, unk = statsCache.unknown||0;
  document.getElementById('stTotal').textContent = total;
  document.getElementById('stLive').textContent = live;
  document.getElementById('stDead').textContent = dead;
  document.getElementById('stUnk').textContent = unk;
  const setText = (id, v) => { const el = document.getElementById(id); if(el) el.textContent = v; };
  setText('cAll', total); setText('cLive', live); setText('cDead', dead); setText('cUnk', unk);
  document.querySelectorAll('.stat[data-stat]').forEach(el=>{
    el.classList.toggle('active', el.dataset.stat === (filter || 'all'));
  });
  const g = statsCache.groups || {};
  const gh = g.hotmail||0, go = g.outlook||0, gt = g.other||0;
  setText('gAll', total); setText('gHotmail', gh); setText('gOutlook', go); setText('gOther', gt);
}

function doSearch(){
  // 防抖：输入停 250ms 再请求
  if(searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(()=>{ listPage = 1; loadList(); }, 250);
}
function filterStatus(s){
  filter = s;
  listPage = 1;
  selectedIds.clear();
  syncFilterChips();
  loadList();
}
function filterGroup(g){
  groupFilter = g || 'all';
  listPage = 1;
  selectedIds.clear(); // 避免跨分组脏选
  syncFilterChips();
  syncExportLinks();
  loadList();
}

function renderGrid(data){
  const grid = document.getElementById('grid');
  if(!data.length){
    const hasSearch = !!(document.getElementById('searchInput') && document.getElementById('searchInput').value.trim());
    grid.innerHTML = `<div class="empty"><svg viewBox="0 0 24 24"><path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h4l2 2h7A2.5 2.5 0 0 1 21 9.5v7A2.5 2.5 0 0 1 18.5 19h-13A2.5 2.5 0 0 1 3 16.5z"/></svg><div>${filteredTotal===0 && !hasSearch ? '还没有账号，点击「添加」或「批量导入」开始' : '当前筛选无结果'}</div></div>`;
    updateBulkBar();
    return;
  }
  let html = '';
  for(let i=0;i<data.length;i++){
    const a = data[i];
    const sid = +a.id;
    const checked = selectedIds.has(sid) ? 'checked' : '';
    const selCls = selectedIds.has(sid) ? ' selected' : '';
    const err = a.last_error ? (' · ' + esc(String(a.last_error).slice(0,30))) : '';
    const flags = [];
    if(a.has_token === false) flags.push('<span class="card-flag bad">缺 Token</span>');
    if((a.consecutive_fail||0) > 0) flags.push(`<span class="card-flag">失败 ${a.consecutive_fail}</span>`);
    html += `<div class="card${selCls}" data-id="${sid}" tabindex="0" role="button" aria-label="${esc(a.email||'')}">
      <div class="card-top">
        <div class="card-top-left">
          <input class="selbox" type="checkbox" ${checked} data-sel="${sid}" title="选择" aria-label="选择账号">
          ${badge(a.status||'unknown')}
          ${groupBadge(a.mail_group||'other')}
          ${flags.length?flags.join(''):''}
        </div>
        <div class="card-actions">
          <button class="icon-btn" data-act="check" data-id="${sid}" title="验活" aria-label="验活">✓</button>
          <button class="icon-btn" data-act="edit" data-id="${sid}" title="编辑" aria-label="编辑">✎</button>
          <button class="icon-btn text-btn" data-act="remark" data-id="${sid}" title="备注" aria-label="备注">备注</button>
          <button class="icon-btn text-btn" data-act="copy" data-id="${sid}" data-email="${esc(a.email||'')}" title="复制邮箱" aria-label="复制邮箱">复制</button>
          <button class="icon-btn" data-act="del" data-id="${sid}" data-email="${esc(a.email||'')}" title="删除" aria-label="删除">🗑</button>
        </div>
      </div>
      <h3>${esc(a.email)}</h3>
      <p class="card-remark${a.remark?' has-remark':''}" title="${esc(a.remark||'')}">${esc(a.remark||'无备注')}</p>
      <div class="meta">#${sid} · ${esc(a.last_check_at||'未检测')}${err}</div>
    </div>`;
  }
  grid.innerHTML = html;
  updateBulkBar();
}

// 事件委托：避免每张卡绑一堆 inline handler
document.getElementById('grid').onclick = (e)=>{
  const t = e.target;
  if(t.classList.contains('selbox')){
    e.stopPropagation();
    toggleSelect(+t.getAttribute('data-sel'), t.checked);
    // 只改 class，不全量重绘
    const card = t.closest('.card');
    if(card) card.classList.toggle('selected', t.checked);
    updateBulkBar();
    return;
  }
  const btn = t.closest('[data-act]');
  if(btn){
    e.stopPropagation();
    const id = +btn.getAttribute('data-id');
    const act = btn.getAttribute('data-act');
    if(act==='check') checkOne(id);
    else if(act==='edit') openEdit(id);
    else if(act==='remark') editAccountRemark(id);
    else if(act==='copy') copyText(btn.getAttribute('data-email')||'');
    else if(act==='del') delAcc(id, btn.getAttribute('data-email')||'');
    return;
  }
  const rem = t.closest('.card-remark');
  if(rem){
    e.stopPropagation();
    if(rem.classList.contains('has-remark')) rem.classList.toggle('expanded');
    return;
  }
  const card = t.closest('.card');
  if(card){
    const id = +card.getAttribute('data-id');
    const acc = pageAccounts.find(a=>+a.id===id);
    viewMail(id, acc ? acc.email : '');
  }
};
document.getElementById('grid').addEventListener('keydown', (e)=>{
  if(e.key !== 'Enter' && e.key !== ' ') return;
  const card = e.target.closest && e.target.closest('.card');
  if(!card || e.target.closest('button,input')) return;
  e.preventDefault();
  const id = +card.getAttribute('data-id');
  const acc = pageAccounts.find(a=>+a.id===id);
  viewMail(id, acc ? acc.email : '');
});

function renderPager(){
  const bar = document.getElementById('pagerBar');
  if(!bar) return;
  if(listTotalPages <= 1){
    bar.innerHTML = `<span style="color:var(--muted);font-size:12px">共 ${filteredTotal} 条</span>`;
    return;
  }
  const pages = [];
  const maxBtn = 7;
  let start = Math.max(1, listPage - 3);
  let end = Math.min(listTotalPages, start + maxBtn - 1);
  start = Math.max(1, end - maxBtn + 1);
  pages.push(`<button class="btn" ${listPage<=1?'disabled':''} onclick="goPage(${listPage-1})">上一页</button>`);
  for(let i=start;i<=end;i++){
    pages.push(`<button class="btn ${i===listPage?'active':''}" onclick="goPage(${i})">${i}</button>`);
  }
  pages.push(`<button class="btn" ${listPage>=listTotalPages?'disabled':''} onclick="goPage(${listPage+1})">下一页</button>`);
  pages.push(`<span style="color:var(--muted);font-size:12px">${listPage}/${listTotalPages} · 共 ${filteredTotal} 条 · 每页
    <select id="pageSizeSel" onchange="changePageSize(this.value)">
      <option value="50" ${listPageSize===50?'selected':''}>50</option>
      <option value="100" ${listPageSize===100?'selected':''}>100</option>
      <option value="200" ${listPageSize===200?'selected':''}>200</option>
    </select></span>`);
  bar.innerHTML = pages.join('');
}
function goPage(p){
  p = Math.max(1, Math.min(listTotalPages, +p||1));
  if(p===listPage) return;
  listPage = p;
  loadList();
  window.scrollTo({top:0,behavior:'smooth'});
}
function changePageSize(v){
  listPageSize = Math.max(20, Math.min(300, +v||100));
  listPage = 1;
  loadList();
}

function esc(s){
  return String(s??'').replace(/[&<>"']/g, c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
}

function closeModals(){
  document.querySelectorAll('.modal').forEach(m=>m.classList.remove('show'));
}

function showForm(title, html, onSubmit, opts={}){
  document.getElementById('modalTitle').textContent = title;
  document.getElementById('modalForm').innerHTML = html;
  const box = document.getElementById('formModalBox');
  if(box){
    box.classList.remove('modal-sm','modal-lg');
    box.classList.add(opts.large ? 'modal-lg' : 'modal-sm');
  }
  document.getElementById('formModal').classList.add('show');
  const btn = document.getElementById('submitBtn');
  btn.style.display = opts.hideSubmit ? 'none' : '';
  btn.onclick = async ()=>{
    btn.disabled = true; btn.textContent='提交中...';
    try {
      const msg = await onSubmit();
      if(!opts.keepOpen){
        closeModals();
        await loadList();
        // onSubmit 返回字符串则用它做 toast，避免把导入结果盖成「完成」
        toast((typeof msg === 'string' && msg) ? msg : (opts.successToast || '完成'));
      }
    }
    catch(e){ toast(e.message||'失败'); }
    finally { btn.disabled=false; btn.textContent='确认'; }
  };
}

function openAdd(){
  showForm('添加账号', `
    <label>凭证（一行）</label>
    <textarea id="raw_data" rows="4" placeholder="邮箱----密码----ClientID----RefreshToken"></textarea>
    <label>备注</label>
    <input id="remark" placeholder="可选">
  `, async ()=>{
    const fd = new FormData();
    fd.append('raw_data', document.getElementById('raw_data').value);
    fd.append('remark', document.getElementById('remark').value);
    const r = await (await fetch('api.php?action=add',{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    if(!r.ok) throw new Error(r.error||'添加失败');
    // 单条添加也回全部视图，避免当前 group/status 把新号滤掉
    filter = 'all';
    groupFilter = 'all';
    listPage = 1;
    selectedIds.clear();
    syncFilterChips();
    syncExportLinks();
    const g = r.mail_group ? (' · 分组 '+r.mail_group) : '';
    return '添加成功' + g + (r.updated ? '（已更新同邮箱）' : '');
  });
}

// 分块导入：浏览器本地读文件 → 按行切块 POST，绕过 80MB/post_max 总限制
const IMPORT_CHUNK_LINES = 4000; // ~2MB/块（单行≈0.5KB），单请求稳过 php post_max

function splitImportLines(text){
  // 保留空行位置以便错误行号一致，但去掉纯空白尾巴
  let lines = String(text||'').split(/\r\n|\r|\n/);
  while(lines.length && !String(lines[lines.length-1]).trim()) lines.pop();
  return lines;
}

function chunkLines(lines, size){
  const out = [];
  for(let i=0;i<lines.length;i+=size){
    out.push({
      lines: lines.slice(i, i+size),
      offset: i,
    });
  }
  return out;
}

async function postImportChunk(chunkText, meta){
  const fd = new FormData();
  fd.append('text', chunkText);
  fd.append('line_offset', String(meta.offset||0));
  fd.append('chunk_index', String(meta.index||0));
  fd.append('chunk_total', String(meta.total||0));
  const resp = await fetch('api.php?action=import_text',{
    method:'POST', body:fd, headers:{'X-Requested-With':'XMLHttpRequest'}
  });
  const raw = await resp.text();
  let r;
  try { r = JSON.parse(raw); }
  catch(e){
    throw new Error('服务器返回异常 HTTP '+resp.status+'：'+(raw.slice(0,120)||'空响应')+'。请确认已用本版本（分块导入）。');
  }
  if(!r.ok) throw new Error(r.error||('导入失败 chunk '+(meta.index+1)+'/'+meta.total));
  return r;
}

async function importTextChunked(text, onProgress){
  const lines = splitImportLines(text);
  if(!lines.length) throw new Error('没有可导入的内容');
  const chunks = chunkLines(lines, IMPORT_CHUNK_LINES);
  const sum = {added:0, updated:0, failed:0, errors:[], total_lines: lines.length, chunks: chunks.length};
  for(let i=0;i<chunks.length;i++){
    const c = chunks[i];
    if(onProgress) onProgress(i+1, chunks.length, c.offset, lines.length);
    // 块内再按字节保护：极长行时进一步切
    let buf = [], bufBytes = 0, localOff = c.offset;
    const flush = async ()=>{
      if(!buf.length) return;
      const r = await postImportChunk(buf.join('\n'), {
        offset: localOff, index: i, total: chunks.length
      });
      sum.added += r.added||0;
      sum.updated += r.updated||0;
      sum.failed += r.failed||0;
      if(Array.isArray(r.errors)){
        for(const e of r.errors){
          if(sum.errors.length < 30) sum.errors.push(e);
        }
      }
      localOff += buf.length;
      buf = []; bufBytes = 0;
    };
    for(const line of c.lines){
      const b = (line.length + 1);
      // 单请求软顶 8MB 文本，避免 FormData 膨胀
      if(buf.length && bufBytes + b > 8*1024*1024) await flush();
      buf.push(line);
      bufBytes += b;
    }
    await flush();
  }
  return sum;
}

function openImport(){
  showForm('批量导入', `
    <label>粘贴多行凭证（每行一个）</label>
    <textarea id="import_text" rows="12" placeholder="email----pass----client_id----refresh_token"></textarea>
    <div style="font-size:12px;color:#64748b;margin-bottom:8px">
      或选择 TXT/CSV/JSON 文件（浏览器本地读取 + <b>自动分块</b>，无 80MB 总上限）：
      <input type="file" id="importFile" accept=".json,.txt,.csv" style="margin-top:8px">
    </div>
    <div class="field-hint">大号池请用 <b>txt 一行一条</b>（推荐）。JSON 大数组仍会整包解析，不适合 10 万+。</div>
    <div id="importProgress" style="display:none;margin-top:10px;font-size:13px;color:#334155"></div>
  `, async ()=>{
    const file = document.getElementById('importFile').files[0];
    let text = document.getElementById('import_text').value || '';
    const prog = document.getElementById('importProgress');
    const setProg = (s)=>{ if(prog){ prog.style.display='block'; prog.textContent=s; } };

    if(file){
      // 浏览器内存软顶：>1.5GB 直接拒（防把小白电脑干翻）
      if(file.size > 1500*1024*1024){
        throw new Error('文件超过 1.5GB，请先在外部拆分后再导入');
      }
      setProg('正在读取文件 ' + (file.size/1024/1024).toFixed(1) + ' MB ...');
      text = await new Promise((resolve, reject)=>{
        const reader = new FileReader();
        reader.onload = ()=>resolve(String(reader.result||''));
        reader.onerror = ()=>reject(new Error('读取文件失败'));
        reader.readAsText(file);
      });
    }
    if(!String(text||'').trim()) throw new Error('没有可导入的内容');

    // JSON 数组：小文件兼容；大文件劝用 txt
    const trimmed = text.trim();
    if(trimmed.startsWith('[') && trimmed.endsWith(']')){
      if(trimmed.length > 20*1024*1024){
        throw new Error('JSON 数组超过 20MB。请导出为 txt（一行 email----pass----client_id----refresh_token）再导入。');
      }
      let arr;
      try { arr = JSON.parse(trimmed); }
      catch(e){ throw new Error('JSON 解析失败: '+(e.message||e)); }
      if(!Array.isArray(arr)) throw new Error('JSON 必须是账号数组');
      // 转成行文本再走分块
      text = arr.map(i=>{
        if(!i || typeof i !== 'object') return '';
        return [i.email||'', i.password||'', i.client_id||'', i.refresh_token||'', i.remark||''].join('----');
      }).filter(Boolean).join('\n');
    }

    const approx = splitImportLines(text).length;
    if(approx > 2000 && !confirm('将导入约 '+approx+' 行（自动分块，可超过 80MB）。继续？')) return;

    setProg('准备分块导入，共约 '+approx+' 行 ...');
    const sum = await importTextChunked(text, (ci, ct, off, total)=>{
      setProg('导入中 '+ci+'/'+ct+' 块 · 已处理约 '+off+'/'+total+' 行');
    });
    setProg('完成');
    // 导入后强制切回「全部域名 + 全部状态」，否则停在 Outlook/Live 筛选时会以为 hotmail 没导入成功
    filter = 'all';
    groupFilter = 'all';
    listPage = 1;
    selectedIds.clear();
    syncFilterChips();
    syncExportLinks();
    let msg = `导入完成：新增${sum.added||0} 更新${sum.updated||0} 失败${sum.failed||0}（${sum.chunks} 块 / ${sum.total_lines} 行）`;
    if(sum.errors && sum.errors.length){
      msg += '；样例错误: ' + sum.errors.slice(0,3).join('；');
    }
    return msg;
  });
}

async function openEdit(id){
  const resp = await fetch('api.php?action=get_account&id='+id,{headers:{'X-Requested-With':'XMLHttpRequest'}});
  const j = await resp.json();
  if(!j.ok){ toast(j.error||'读取账号失败'); return; }
  const d = j.data || {};
  showForm('编辑账号', `
    <label>邮箱</label><input id="e_mail" value="${esc(d.email)}">
    <label>密码</label><input id="e_pass" value="${esc(d.password||'')}">
    <label>Client ID</label><input id="e_cid" value="${esc(d.client_id||'')}">
    <label>Refresh Token</label><textarea id="e_token" rows="4">${esc(d.refresh_token||'')}</textarea>
    <label>备注</label><input id="e_rem" value="${esc(d.remark||'')}">
  `, async ()=>{
    const fd = new FormData();
    fd.set('id', id);
    fd.set('email', document.getElementById('e_mail').value);
    fd.set('password', document.getElementById('e_pass').value);
    fd.set('client_id', document.getElementById('e_cid').value);
    fd.set('refresh_token', document.getElementById('e_token').value);
    fd.set('remark', document.getElementById('e_rem').value);
    const r = await (await fetch('api.php?action=update_account',{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    if(!r.ok) throw new Error(r.error||'更新失败');
  });
}

async function loadRuntimeSettings(){
  try{
    const r = await (await fetch('api.php?action=get_settings',{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    runtimeSettings = r.data || {};
    settingsSchema = (runtimeSettings._meta && runtimeSettings._meta.schema) || {};
    settingsGroups = (runtimeSettings._meta && runtimeSettings._meta.groups) || {};
  }catch(e){ console.warn(e); }
}

function settingsFieldHtml(key, meta, val){
  const id = 'cfg_'+key;
  const label = meta.label || key;
  const hint = meta.hint ? `<div class="field-hint">${esc(meta.hint)}</div>` : '';
  const type = meta.type || 'string';
  if(type === 'bool'){
    const on = (val==='1' || val===true || val==='true');
    return `<div class="full"><label class="switch-row"><input type="checkbox" id="${id}" ${on?'checked':''} style="width:auto;margin:0"> ${esc(label)}</label>${hint}</div>`;
  }
  if(type === 'select'){
    const opts = meta.options || {};
    const options = Object.keys(opts).map(k=>`<option value="${esc(k)}" ${String(val)===String(k)?'selected':''}>${esc(opts[k])}</option>`).join('');
    return `<div><label>${esc(label)}</label><select id="${id}">${options}</select>${hint}</div>`;
  }
  if(type === 'text'){
    return `<div class="full"><label>${esc(label)}</label><textarea id="${id}" rows="3">${esc(val||'')}</textarea>${hint}</div>`;
  }
  if(type === 'password'){
    return `<div><label>${esc(label)}</label><input type="password" id="${id}" value="${esc(val||'')}" autocomplete="new-password">${hint}</div>`;
  }
  if(type === 'int'){
    const min = meta.min!=null?` min="${meta.min}"`:'';
    const max = meta.max!=null?` max="${meta.max}"`:'';
    return `<div><label>${esc(label)}</label><input type="number" id="${id}" value="${esc(val||meta.default||'0')}"${min}${max}>${hint}</div>`;
  }
  return `<div class="${(String(val||'').length>40)?'full':''}"><label>${esc(label)}</label><input id="${id}" value="${esc(val||'')}" >${hint}</div>`;
}

function harvestVisibleSettings(){
  // 只把当前 DOM 里存在的字段写回 runtimeSettings，避免切 tab 丢值
  Object.keys(settingsSchema).forEach(key=>{
    const el = document.getElementById('cfg_'+key);
    if(!el) return;
    const meta = settingsSchema[key] || {};
    if(meta.type === 'bool') runtimeSettings[key] = el.checked ? '1' : '0';
    else runtimeSettings[key] = el.value;
  });
  const u = document.getElementById('cfg_admin_user');
  const pw = document.getElementById('cfg_admin_pass');
  if(u) runtimeSettings.admin_user = u.value;
  if(pw) runtimeSettings._admin_pass_tmp = pw.value;
}

function collectSettingsFromForm(){
  harvestVisibleSettings();
  const payload = {};
  Object.keys(settingsSchema).forEach(key=>{
    if(runtimeSettings[key] !== undefined) payload[key] = runtimeSettings[key];
  });
  if(runtimeSettings.admin_user) payload.admin_user = runtimeSettings.admin_user;
  if(runtimeSettings._admin_pass_tmp) payload.admin_pass = runtimeSettings._admin_pass_tmp;
  return payload;
}

function renderSettingsTab(group){
  // 切页前先收割当前页
  harvestVisibleSettings();
  settingsTab = group;
  const tabs = document.getElementById('settingsTabs');
  if(tabs){
    tabs.querySelectorAll('.settings-tab').forEach(el=>{
      el.classList.toggle('active', el.dataset.g === group);
    });
  }
  const body = document.getElementById('settingsBody');
  if(!body) return;
  if(group === 'account'){
    body.innerHTML = `
      <div class="settings-grid">
        <div><label>管理员用户名</label><input id="cfg_admin_user" value="${esc(runtimeSettings.admin_user||'admin')}"></div>
        <div><label>新密码（不改留空）</label><input type="password" id="cfg_admin_pass" value="${esc(runtimeSettings._admin_pass_tmp||'')}" autocomplete="new-password"></div>
        <div class="full field-hint">账号安全与登录相关；业务参数在其它页签。</div>
      </div>`;
    return;
  }
  const keys = Object.keys(settingsSchema).filter(k => (settingsSchema[k].group||'basic') === group);
  if(!keys.length){
    body.innerHTML = '<div class="field-hint">该分组暂无配置项</div>';
    return;
  }
  body.innerHTML = `<div class="settings-grid">${keys.map(k=>settingsFieldHtml(k, settingsSchema[k], runtimeSettings[k])).join('')}</div>`;
  if(group === 'proxy'){
    body.innerHTML += `
      <div style="margin-top:12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <button type="button" class="btn" onclick="testProxy()">测试代理连通</button>
        <div id="proxyTestResult" style="font-size:12px;color:#64748b"></div>
      </div>`;
  } else if(group === 'scheduler'){
    body.innerHTML += `
      <div style="margin-top:14px;padding:12px 14px;border:1px solid var(--line);border-radius:12px;background:#f8fafc">
        <div style="font-weight:700;font-size:13px;margin-bottom:8px">定时任务状态</div>
        <div id="schedulerStatusBox" class="field-hint">加载中…</div>
      </div>`;
    loadSchedulerStatus();
  }
}

async function loadSchedulerStatus(){
  const box = document.getElementById('schedulerStatusBox');
  if(!box) return;
  try{
    const r = await (await fetch('api.php?action=scheduler_status',{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    if(!r.ok){ box.textContent = r.error||'读取失败'; return; }
    const s = r.status||{};
    const tr = s.token_refresh||{}, au = s.auto_check||{}, mw = s.mail_watch||{}, he = s.health||{}, bu = s.backup||{};
    box.innerHTML = `
      <div style="font-size:12px;line-height:1.8;color:#334155">
        <div><b>定时刷新令牌：</b>${tr.enabled?'已启用':'已关闭'} · 间隔 ${tr.interval_minutes} 分钟 · 每批 ${tr.batch} · 并发 ${tr.concurrency} · 最近执行：${esc(tr.last_run_at||'从未')}</div>
        <div style="color:#64748b;word-break:break-all">${esc(tr.last_result||'暂无结果')}</div>
        <div style="margin-top:6px"><b>自动检测状态：</b>${au.enabled?'已启用':'已关闭'} · 间隔 ${au.interval_minutes} 分钟 · 每批 ${au.batch} · 并发 ${au.concurrency} · 失败阈值 ${au.fail_threshold} 次 · 自动删除Dead：${au.auto_delete_dead?'开启':'关闭'} · TG 汇总：${au.tg_notify?'开启':'关闭'} · 最近执行：${esc(au.last_run_at||'从未')}</div>
        <div style="color:#64748b;word-break:break-all">${esc(au.last_result||'暂无结果')}</div>
        <div style="margin-top:6px"><b>邮件监听：</b>${mw.enabled?'已启用':'已关闭'} · 间隔 ${mw.interval_minutes} 分钟 · 每批 ${mw.batch} · 最近执行：${esc(mw.last_run_at||'从未')}</div>
        <div style="color:#64748b;word-break:break-all">${esc(mw.last_result||'暂无结果')}</div>
        <div style="margin-top:6px"><b>健康快照：</b>${he.enabled?'已启用':'已关闭'} · 间隔 ${he.interval_minutes} 分钟 · 告警：${he.alert_enabled?'开启':'关闭'} · 最近执行：${esc(he.last_run_at||'从未')}</div>
        <div style="color:#64748b;word-break:break-all">${esc(he.last_result||'暂无结果')}</div>
        <div style="margin-top:6px"><b>定时备份：</b>${bu.enabled?'已启用':'已关闭'} · 间隔 ${bu.interval_minutes} 分钟 · 保留 ${bu.retention_count} 份 · WebDAV：${bu.webdav_enabled?'开启':'关闭'} · 最近执行：${esc(bu.last_run_at||'从未')}</div>
        <div style="color:#64748b;word-break:break-all">${esc(bu.last_result||'暂无结果')}</div>
        <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap">
          <button type="button" class="btn" onclick="runSchedulerTask('token_refresh', this)">立即刷新一次令牌</button>
          <button type="button" class="btn" onclick="runSchedulerTask('auto_check', this)">立即检测一次状态</button>
        </div>
        <div class="field-hint" style="margin:6px 0 0">定时任务由 scheduler 容器执行，配置默认全部关闭；保存开关后按间隔自动运行。</div>
      </div>`;
  }catch(e){
    box.textContent = '读取调度状态失败';
  }
}

async function runSchedulerTask(task, btn){
  const label = task==='token_refresh' ? '立即执行一次令牌刷新？' : '立即执行一次账号状态检测？';
  if(!confirm(label + '\n将按当前批大小执行，可能需要一些时间。')) return;
  if(btn) btn.disabled = true;
  try{
    const r = await (await fetch('api.php?action=scheduler_run',{
      method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify({task})
    })).json();
    if(!r.ok){ toast(r.error||'执行失败'); }
    else { toast('执行完成'); }
    await loadSchedulerStatus();
    await loadList();
  }catch(e){
    toast('执行异常');
  }
  if(btn) btn.disabled = false;
}

async function openSettings(){
  await loadRuntimeSettings();
  const groupOrder = ['account','basic','proxy','check','network','oauth','mail','extract','api','scheduler','automation','health','backup','tg'];
  const labels = Object.assign({account:'账号安全'}, settingsGroups||{});
  const tabs = groupOrder.filter(g => g==='account' || Object.keys(settingsSchema).some(k => (settingsSchema[k].group||'basic')===g))
    .map(g=>`<button type="button" class="settings-tab ${g==='proxy'?'active':''}" data-g="${g}" onclick="renderSettingsTab('${g}')">${esc(labels[g]||g)}</button>`).join('');

  showForm('系统设置（全部可配）', `
    <div class="settings-tabs" id="settingsTabs">${tabs}</div>
    <div id="settingsBody"></div>
    <div class="field-hint" style="margin-top:10px">保存后立即生效。验活并发在「验活」页签；代理在「代理」页签。</div>
  `, async ()=>{
    const payload = collectSettingsFromForm();
    const res = await (await fetch('api.php?action=save_settings',{
      method:'POST',
      headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify(payload)
    })).json();
    if(!res.ok) throw new Error(res.error||'保存失败');
    runtimeSettings = res.values || payload;
    await loadRuntimeSettings();
  }, {large:true});
  renderSettingsTab(settingsTab || 'proxy');
}

async function testProxy(){
  const box = document.getElementById('proxyTestResult');
  if(box) box.textContent = '保存并测试中…';
  try{
    const payload = collectSettingsFromForm();
    await fetch('api.php?action=save_settings',{
      method:'POST',
      headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify(payload)
    });
    const r = await (await fetch('api.php?action=test_proxy',{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    if(!r.ok){
      if(box) box.innerHTML = '<span style="color:#dc2626">失败: '+esc(r.error||'unknown')+'</span>';
      toast('代理失败');
      return;
    }
    const ms = r.ms_ok ? '微软可达' : ('微软不通: '+(r.ms_error||''));
    if(box) box.innerHTML = '<span style="color:#16a34a">OK 出口IP: <b>'+esc(r.ip||'?')+'</b> · '+esc(ms)+'</span>';
    toast('代理可用 · IP '+ (r.ip||''));
    await loadRuntimeSettings();
  }catch(e){
    if(box) box.innerHTML = '<span style="color:#dc2626">测试异常</span>';
  }
}


function toggleSelect(id, on){
  id = +id;
  if(on) selectedIds.add(id); else selectedIds.delete(id);
  updateBulkBar();
}
async function selectAllFiltered(on){
  if(!on){
    // 只清当前页可见的
    pageAccounts.forEach(a=>selectedIds.delete(+a.id));
    renderGrid(pageAccounts);
    return;
  }
  // 拉当前筛选全部 id（轻量）
  const qs = new URLSearchParams(listQueryParams({action:'list_ids'}));
  const r = await (await fetch('api.php?'+qs.toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
  if(!r.ok){ toast(r.error||'全选失败'); return; }
  (r.ids||[]).forEach(id=>selectedIds.add(+id));
  toast('已选中 '+selectedIds.size+' 个');
  renderGrid(pageAccounts);
}
async function invertSelection(){
  const qs = new URLSearchParams(listQueryParams({action:'list_ids'}));
  const r = await (await fetch('api.php?'+qs.toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
  if(!r.ok){ toast(r.error||'反选失败'); return; }
  const all = new Set((r.ids||[]).map(Number));
  all.forEach(id=>{
    if(selectedIds.has(id)) selectedIds.delete(id); else selectedIds.add(id);
  });
  toast('已选中 '+selectedIds.size+' 个');
  renderGrid(pageAccounts);
}
function selectedIdList(){ return Array.from(selectedIds); }
function updateBulkBar(){
  const bar = document.getElementById('bulkBar');
  const n = selectedIds.size;
  if(bar){
    bar.classList.toggle('show', n>0);
    const c = document.getElementById('bulkCount');
    if(c) c.textContent = '已选 ' + n;
  }
  const countEl = document.getElementById('listCount');
  if(countEl){
    countEl.textContent = `本页 ${pageAccounts.length} · 筛选 ${filteredTotal} · 库 ${statsCache.total||0} · 已选 ${n}`;
  }
}
async function deleteSelected(){
  const ids = selectedIdList();
  if(!ids.length){ toast('未选择账号'); return; }
  if(!confirm('确定删除选中的 '+ids.length+' 个账号？不可恢复')) return;
  const r = await (await fetch('api.php?action=delete_batch',{
    method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
    body: JSON.stringify({scope:'selected', ids})
  })).json();
  if(!r.ok){ toast(r.error||'删除失败'); return; }
  ids.forEach(id=>selectedIds.delete(+id));
  toast('已删除 '+ (r.deleted||ids.length));
  await loadList();
}
async function deleteByScope(scope){
  const labels = {all:'全部账号', live:'全部 Live', dead:'全部 Dead', unknown:'全部未检测'};
  const gLabels = {all:'全部域名', hotmail:'Hotmail', outlook:'Outlook', other:'其他'};
  const label = (labels[scope] || scope) + ' · ' + (gLabels[groupFilter]||groupFilter);
  if(!confirm('确定删除【'+label+'】？此操作不可恢复！')) return;
  if(scope==='all' && groupFilter==='all' && !confirm('再次确认：删除数据库中的全部邮箱账号？')) return;
  const r = await (await fetch('api.php?action=delete_batch',{
    method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
    body: JSON.stringify({scope, group: groupFilter||'all'})
  })).json();
  if(!r.ok){ toast(r.error||'删除失败'); return; }
  selectedIds.clear();
  toast('已删除 '+ (r.deleted||0) + '（'+label+'）');
  await loadList();
}
async function remarkSelected(mode){
  const ids = selectedIdList();
  if(!ids.length){ toast('未选择账号'); return; }
  let remark = '';
  if(mode !== 'clear'){
    remark = prompt(mode==='append' ? '追加备注内容：' : '设置备注为：', '') || '';
    if(mode!=='clear' && remark===''){ toast('备注为空，已取消'); return; }
  } else {
    if(!confirm('清空选中 '+ids.length+' 个账号的备注？')) return;
  }
  const r = await (await fetch('api.php?action=remark_batch',{
    method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
    body: JSON.stringify({scope:'selected', ids, mode, remark})
  })).json();
  if(!r.ok){ toast(r.error||'备注失败'); return; }
  toast('备注已更新 '+ (r.updated||ids.length));
  await loadList();
}
async function checkSelected(){
  const ids = selectedIdList();
  if(!ids.length){ toast('未选择账号'); return; }
  if(!confirm('对选中的 '+ids.length+' 个账号启动后台验活？')) return;
  await loadRuntimeSettings();
  let concurrency = parseInt(runtimeSettings.check_concurrency || '20', 10) || 20;
  openCheckPanel();
  setCheckUiRunning(true, '提交选中账号验活…');
  document.getElementById('checkLog').textContent = `验活选中 ${ids.length} 个 · 并发=${concurrency}\n`;
  try{
    const r = await (await fetch('api.php?action=job_start_check',{
      method:'POST', headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify({ids, concurrency, scope:'ids'})
    })).json();
    if(!r.ok){
      if(r.job && r.job.id){ currentJobId=r.job.id; checkRunning=true; startJobPolling(r.job.id); toast(r.error||'已有任务'); return; }
      setCheckUiRunning(false, r.error||'启动失败'); toast(r.error||'启动失败'); return;
    }
    currentJobId = r.job_id || (r.job && r.job.id);
    checkRunning = true;
    startJobPolling(currentJobId);
    toast('选中账号验活已启动');
  }catch(e){ setCheckUiRunning(false,'启动异常'); toast(e.message||'异常'); }
}


async function delAcc(id, email){
  if(!confirm('确定删除 '+email+' ?')) return;
  const fd = new FormData(); fd.append('id', id);
  await fetch('api.php?action=delete',{method:'POST',body:fd,headers:{'X-Requested-With':'XMLHttpRequest'}});
  loadList();
}

async function deleteDead(){
  const n = statsCache.dead||0;
  if(!n){ toast('没有 Dead 账号'); return; }
  if(!confirm('清理 '+n+' 个 Dead 账号？')) return;
  await deleteByScope('dead');
}

async function checkOne(id){
  toast('验活中 #'+id);
  const r = await (await fetch('api.php?action=check_one&id='+id,{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
  if(!r.ok){ toast(r.error||'失败'); return; }
  toast((r.result.email||'') + ' => ' + r.result.status.toUpperCase());
  await loadList();
}

async function checkOneCurrent(){
  if(currentMailId) await checkOne(currentMailId);
}


async function startTokenJob(ids, label){
  if(!ids || !ids.length){ toast('没有可刷新的账号'); return; }
  if(checkRunning && currentJobId){
    openCheckPanel();
    toast('已有任务进行中');
    return;
  }
  await loadRuntimeSettings();
  let concurrency = parseInt(runtimeSettings.check_concurrency || '20', 10);
  if(!Number.isFinite(concurrency) || concurrency < 1) concurrency = 1;
  if(concurrency > 50) concurrency = 50;
  if(!confirm((label||'刷新令牌') + '：' + ids.length + ' 个账号\n仅 OAuth 刷新 refresh_token 并写回\n并发=' + concurrency + '\n不探测 IMAP')) return;

  openCheckPanel();
  setCheckUiRunning(true, '提交刷新令牌任务…');
  document.getElementById('checkLog').textContent = `mode=refresh · ${ids.length} 账号 · 并发=${concurrency}\n`;
  try{
    const r = await (await fetch('api.php?action=job_start_check',{
      method:'POST',
      headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify({ids, concurrency, scope:'ids', mode:'refresh', imap_probe:false, update_token:true})
    })).json();
    if(!r.ok){
      if(r.job && r.job.id){
        currentJobId = r.job.id; checkRunning = true; startJobPolling(r.job.id);
        toast(r.error||'已有任务'); return;
      }
      setCheckUiRunning(false, r.error||'启动失败'); toast(r.error||'启动失败'); return;
    }
    currentJobId = r.job_id || (r.job && r.job.id);
    checkRunning = true;
    document.getElementById('checkLog').textContent += `任务已启动 job=${currentJobId} · 刷新令牌后台运行\n`;
    startJobPolling(currentJobId);
    toast('刷新令牌任务已启动');
  }catch(e){
    setCheckUiRunning(false, '启动异常');
    toast(e.message||'启动异常');
  }
}

async function refreshTokens(){
  const idRes = await (await fetch('api.php?'+new URLSearchParams(listQueryParams({action:'list_ids'})).toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
  if(!idRes.ok || !(idRes.ids||[]).length){ toast('没有可刷新的账号'); return; }
  await startTokenJob((idRes.ids||[]).map(Number), '刷新当前筛选令牌');
}

async function refreshSelected(){
  const ids = selectedIdList();
  if(!ids.length){ toast('未选择账号'); return; }
  await startTokenJob(ids, '刷新选中令牌');
}

async function checkAll(){
  if(checkRunning && currentJobId){
    openCheckPanel();
    toast('任务进行中，已打开进度面板');
    return;
  }
  await loadRuntimeSettings();
  const idRes = await (await fetch('api.php?'+new URLSearchParams(listQueryParams({action:'list_ids'})).toString(),{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
  if(!idRes.ok || !(idRes.ids||[]).length){ toast('没有可检测账号'); return; }
  const ids = (idRes.ids||[]).map(Number);

  let concurrency = parseInt(runtimeSettings.check_concurrency || '20', 10);
  if(!Number.isFinite(concurrency) || concurrency < 1) concurrency = 1;
  if(concurrency > 50) concurrency = 50;

  if(!confirm('将对当前筛选 '+ids.length+' 个账号启动后台验活？\n并发='+concurrency)) return;
  openCheckPanel();
  setCheckUiRunning(true, `提交后台任务 · 分片并发=${concurrency}`);
  document.getElementById('checkLog').textContent = `准备启动后台 worker · 账号=${ids.length} · 并发=${concurrency}\n`;

  try{
    const r = await (await fetch('api.php?action=job_start_check',{
      method:'POST',
      headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify({ids, concurrency, scope:'ids'})
    })).json();
    if(!r.ok){
      if(r.job && r.job.id){
        currentJobId = r.job.id;
        checkRunning = true;
        document.getElementById('checkLog').textContent += `已有任务 ${r.job.id}，接入监控\n`;
        startJobPolling(r.job.id);
        toast(r.error || '已有任务运行中');
        return;
      }
      setCheckUiRunning(false, r.error||'启动失败');
      toast(r.error||'启动失败');
      return;
    }
    currentJobId = r.job_id || (r.job && r.job.id);
    checkRunning = true;
    document.getElementById('checkLog').textContent += `任务已启动 job=${currentJobId}\n后端独立进程运行，关闭本窗口不影响验活\n`;
    startJobPolling(currentJobId);
    toast('后台验活已启动');
  }catch(e){
    setCheckUiRunning(false, '启动异常');
    toast(e.message||'启动异常');
  }
}

function openCheckPanel(){
  document.getElementById('checkModal').classList.add('show');
}

function hideCheckModal(){
  document.getElementById('checkModal').classList.remove('show');
  toast(currentJobId ? '已转后台，任务继续跑' : '已关闭');
}

function setCheckUiRunning(running, summary){
  const closeBtn = document.getElementById('checkCloseBtn');
  const abortBtn = document.getElementById('checkAbortBtn');
  if(running){
    document.getElementById('checkTitle').textContent = '后台验活运行中';
    abortBtn.disabled = false;
    abortBtn.textContent = '停止任务';
    closeBtn.disabled = false;
    closeBtn.textContent = '关闭面板';
  } else {
    document.getElementById('checkTitle').textContent = '验活任务';
    abortBtn.disabled = true;
    closeBtn.disabled = false;
    closeBtn.textContent = '关闭';
  }
  if(summary) document.getElementById('checkSummary').textContent = summary;
}

function startJobPolling(jobId){
  stopJobPolling();
  currentJobId = jobId;
  checkRunning = true;
  const tick = async ()=>{
    try{
      const r = await (await fetch('api.php?action=job_status&job_id='+encodeURIComponent(jobId),{
        headers:{'X-Requested-With':'XMLHttpRequest'}
      })).json();
      if(!r.ok || !r.job){
        document.getElementById('checkSummary').textContent = '任务状态读取失败';
        return;
      }
      renderJobStatus(r.job);
      const st = r.job.status;
      if(st==='done' || st==='cancelled' || st==='error'){
        stopJobPolling();
        checkRunning = false;
        setCheckUiRunning(false, r.job.message || st);
        await loadList();
        if(st==='done') toast(`验活完成 Live ${r.job.live} / Dead ${r.job.dead}`);
        else if(st==='cancelled') toast('任务已停止');
        else toast('任务失败: '+(r.job.error||''));
      }
    }catch(e){}
  };
  tick();
  jobPollTimer = setInterval(tick, 800);
}

function stopJobPolling(){
  if(jobPollTimer){
    clearInterval(jobPollTimer);
    jobPollTimer = null;
  }
}

function renderJobStatus(job){
  const jb = document.getElementById('jobBar');
  if(jb){
    const active = ['queued','running','cancelling'].includes(job.status);
    jb.style.display = 'block';
    if(['done','cancelled','error'].includes(job.status)){
      setTimeout(()=>{ if(jb && !checkRunning) jb.style.display='none'; }, 8000);
    }
    const isRefresh = (job.mode==='refresh' || job.type==='refresh');
    document.getElementById('jobBarTitle').textContent =
      job.status==='running'?(isRefresh?'刷新令牌中':'验活中'):
      job.status==='cancelling'?'停止中':
      job.status==='done'?(isRefresh?'令牌刷新完成':'验活完成'):
      job.status==='cancelled'?'已停止': (isRefresh?'刷新令牌':'验活');
    document.getElementById('jobBarText').textContent =
      `${job.done||0}/${job.total||0} · Live ${job.live||0} · Dead ${job.dead||0}`
      + (isRefresh?` · 续期 ${job.refreshed||0}`:'')
      + ` · ${job.speed||0}/s`;
    document.getElementById('jobBarProg').style.width = Math.min(100, job.percent||0)+'%';
  }
  const bar = document.getElementById('checkBar');
  const log = document.getElementById('checkLog');
  const pct = job.percent || 0;
  bar.style.width = Math.min(100, pct) + '%';
  const speed = job.speed || 0;
  const elapsed = ((job.elapsed_ms||0)/1000).toFixed(1);
  document.getElementById('checkSummary').textContent =
    `进度 ${job.done||0}/${job.total||0} · Live ${job.live||0} · Dead ${job.dead||0} · 未知 ${job.unknown||0} · 并发 ${job.concurrency||0} · ${speed}/s · ${elapsed}s · ${job.status}`;
  document.getElementById('checkTitle').textContent =
    job.status==='running' ? '后台验活运行中' :
    job.status==='cancelling' ? '正在停止…' :
    job.status==='done' ? '验活完成' :
    job.status==='cancelled' ? '验活已停止' :
    job.status==='error' ? '验活失败' : '验活任务';

  const lines = (job.log || []).join('\n');
  const header = `job=${job.id} · 引擎=backend-worker+curl_multi · 关闭面板不影响任务\n`;
  log.textContent = header + lines;
  log.scrollTop = log.scrollHeight;
  setCheckUiRunning(['queued','running','cancelling'].includes(job.status), null);
}

async function abortCheck(){
  if(!currentJobId){
    hideCheckModal();
    return;
  }
  document.getElementById('checkSummary').textContent = '正在发送停止指令…';
  document.getElementById('checkAbortBtn').disabled = true;
  try{
    const r = await (await fetch('api.php?action=job_cancel',{
      method:'POST',
      headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
      body: JSON.stringify({job_id: currentJobId})
    })).json();
    if(r.job) renderJobStatus(r.job);
    toast('已请求停止');
  }catch(e){
    toast('停止请求失败');
    document.getElementById('checkAbortBtn').disabled = false;
  }
}

function finishCheck(){
  hideCheckModal();
  if(!checkRunning){
    stopJobPolling();
  }
  loadList();
}

async function resumeActiveJob(){
  try{
    const r = await (await fetch('api.php?action=job_status',{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    if(r.ok && r.active && r.job){
      currentJobId = r.job.id;
      checkRunning = true;
      startJobPolling(currentJobId);
    }
  }catch(e){}
}

async function viewMail(id, email){
  currentMailId = id;
  const acc = pageAccounts.find(a=>+a.id===+id);
  currentMailEmail = email || (acc ? acc.email : '');
  currentMailRemark = acc ? (acc.remark || '') : '';
  document.getElementById('mailTitle').textContent = currentMailEmail || '邮件';
  renderMailRemark();
  document.getElementById('mailModal').classList.add('show');
  const layout = document.querySelector('#mailModal .mail-layout');
  if(layout) layout.classList.remove('detail-open');
  const folder = runtimeSettings.mail_default_folder || 'all';
  await loadMails(folder);
}

async function loadMails(folder){
  if(!currentMailId) return;
  document.getElementById('mailList').innerHTML = '<div class="mail-empty-inline">同步中…</div>';
  document.getElementById('mailContent').innerHTML = '<div class="mail-view-empty">加载中…</div>';
  try{
    const limit = parseInt(runtimeSettings.mail_default_limit||'20',10) || 20;
    const r = await (await fetch(`api.php?action=get_mails&id=${currentMailId}&folder=${folder}&limit=${limit}`,{headers:{'X-Requested-With':'XMLHttpRequest'}})).json();
    if(!r.ok){
      document.getElementById('mailList').innerHTML = `<div style="padding:20px;color:#dc2626">${esc(r.error||'失败')}</div>`;
      return;
    }
    const messages = r.value || [];
    if(!messages.length){
      document.getElementById('mailList').innerHTML = '<div class="mail-empty-inline">暂无邮件</div>';
      return;
    }
    mailCache = messages;
    document.getElementById('mailList').innerHTML = messages.map((m,idx)=>{
      const codes = (m.codes||[]).slice(0,3).map(c=>`<span class="chip" onclick="event.stopPropagation();copyText(${JSON.stringify(String(c))})">${esc(c)}</span>`).join('');
      return `<div class="mail-item" onclick="showMsg(this,${idx})">
        <div class="s">${esc(m.subject||'(无主题)')}</div>
        <div class="f">${esc(m.from||'')} · ${esc(m.folder||'')} · ${esc(m.date||'')}</div>
        ${codes?`<div class="codes">${codes}</div>`:''}
      </div>`;
    }).join('');
  }catch(e){
    document.getElementById('mailList').innerHTML = '<div style="padding:20px;color:red">网络错误</div>';
  }
}

function stripMailScripts(html){
  return String(html||'')
    .replace(/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/gi,'')
    .replace(/\son\w+\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/gi,'')
    .replace(/javascript:/gi,'');
}

function mailHtmlHead(){
  return `<meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    html,body{margin:0;padding:0;}
    body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;font-size:14px;line-height:1.6;color:#1e293b;background:#fff;}
    img{max-width:100%!important;height:auto!important;}
    table{max-width:100%!important;}
    pre{white-space:pre-wrap;word-break:break-word;}
  </style>`;
}

function buildMailHtmlDoc(html){
  const headHtml = mailHtmlHead();
  const s = String(html||'').trim();
  if(/<head[^>]*>/i.test(s)) return s.replace(/<head[^>]*>/i, m => m + headHtml);
  if(/<html[^>]*>/i.test(s)) return s.replace(/<html[^>]*>/i, m => m + '<head>' + headHtml + '</head>');
  if(/<body[^>]*>/i.test(s)) return '<!DOCTYPE html><html><head>' + headHtml + '</head>' + s + '</html>';
  if(/<!doctype[^>]*>/i.test(s)) return s.replace(/<!doctype[^>]*>/i, m => m + '<html><head>' + headHtml + '</head><body>');
  return '<!DOCTYPE html><html><head>' + headHtml + '</head><body>' + s + '</body></html>';
}

function mailPlainDoc(innerHtml){
  const style = `<style>
    html,body{margin:0;padding:0;background:#fff;}
    body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;font-size:14px;line-height:1.7;color:#1e293b;padding:20px 24px;}
    pre{white-space:pre-wrap;font-family:inherit;font-size:14px;line-height:1.7;margin:0;word-break:break-word;}
    a{color:#2563eb;word-break:break-all;}
  </style>`;
  return '<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width, initial-scale=1">' + style + '</head><body>' + innerHtml + '</body></html>';
}

function showMsg(el, idx){
  document.querySelectorAll('.mail-item').forEach(i=>i.classList.remove('active'));
  if(el) el.classList.add('active');
  const layout = document.querySelector('#mailModal .mail-layout');
  if(layout) layout.classList.add('detail-open');
  const m = (typeof idx === 'number') ? (mailCache[idx] || {}) : {};
  const codes = (m.codes||[]).map(c=>`<span class="chip" onclick="copyText(${JSON.stringify(String(c))})">${esc(c)}</span>`).join(' ');
  const links = (m.links||[]).slice(0,5).map(u=>{
    const safe = String(u);
    return `<div class="mail-link-row"><a class="chip chip-green" href="${esc(safe)}" target="_blank" rel="noopener noreferrer">打开链接</a> <span class="chip" onclick="copyText(${JSON.stringify(safe)})">复制</span><div class="mail-link-url">${esc(safe)}</div></div>`;
  }).join('');
  const rawBody = String(m.body || '');
  const isHtml = /<[a-z][\s\S]*>/i.test(rawBody);
  const cleanBody = stripMailScripts(rawBody);
  const latestCode = (m.codes&&m.codes[0]) ? m.codes[0] : '';

  let displayBody;
  if(isHtml){
    displayBody = buildMailHtmlDoc(cleanBody);
  } else if(rawBody.trim()){
    displayBody = mailPlainDoc('<pre>' + esc(rawBody) + '</pre>');
  } else {
    displayBody = mailPlainDoc('<div style="display:flex;align-items:center;justify-content:center;height:80vh;color:#94a3b8;font-size:14px">此邮件无正文内容</div>');
  }

  const codesSection = codes ? `<div style="margin-top:8px"><span style="font-size:11px;color:var(--muted)">全部验证码</span><div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:4px">${codes}</div></div>` : '';
  const linksSection = links ? `<div class="mail-links"><span style="font-size:11px;color:var(--muted)">提取的链接</span>${links}</div>` : '';

  document.getElementById('mailContent').innerHTML = `
    <div class="mail-header">
      <div class="mail-subject">${esc(m.subject||'(无主题)')}</div>
      <div class="mail-meta-row">
        <div>${esc(m.from||'未知发件人')}</div>
        <div>${esc(m.date||'')}</div>
        <div>${esc(m.folder||'')}</div>
      </div>
      ${latestCode?`
        <div style="margin:8px 0 4px">
          <div class="mail-code-hero">
            <span class="val">${esc(latestCode)}</span>
            <button class="btn btn-main copy-btn" onclick="copyText(${JSON.stringify(String(latestCode))})">复制</button>
          </div>
        </div>`:''}
      ${codesSection}
      ${linksSection}
      ${isHtml?`<div class="mail-raw-toggle" onclick="toggleMailRaw()">切换纯文本 / HTML 视图</div>`:''}
    </div>
    <iframe id="mailIframe" class="mail-iframe" sandbox="allow-popups allow-popups-to-escape-sandbox"></iframe>`;
  document.getElementById('mailIframe').srcdoc = displayBody;
  window._mailRawBody = rawBody;
  window._mailIsHtml = isHtml;
  window._mailIsRaw = false;
}

function renderMailBodyView(){
  const iframe = document.getElementById('mailIframe');
  if(!iframe) return;
  const raw = String(window._mailRawBody || '');
  if(window._mailIsRaw){
    iframe.srcdoc = mailPlainDoc('<pre>' + esc(raw) + '</pre>');
  } else if(window._mailIsHtml){
    iframe.srcdoc = buildMailHtmlDoc(stripMailScripts(raw));
  } else if(raw.trim()){
    iframe.srcdoc = mailPlainDoc('<pre>' + esc(raw) + '</pre>');
  } else {
    iframe.srcdoc = mailPlainDoc('<div style="display:flex;align-items:center;justify-content:center;height:80vh;color:#94a3b8;font-size:14px">此邮件无正文内容</div>');
  }
}

function toggleMailRaw(){
  window._mailIsRaw = !window._mailIsRaw;
  renderMailBodyView();
}

function renderMailRemark(){
  const el = document.getElementById('mailRemark');
  if(!el) return;
  const text = String(currentMailRemark || '').trim();
  el.textContent = text || '无备注';
  el.classList.toggle('has-remark', !!text);
  el.classList.remove('expanded');
  el.title = text || '';
}

function toggleMailRemark(el){
  if(!el || !el.classList.contains('has-remark')) return;
  el.classList.toggle('expanded');
}

function copyCurrentEmail(){
  if(!currentMailEmail){ toast('没有可复制的邮箱'); return; }
  copyText(currentMailEmail);
}

async function saveAccountRemark(id, remark){
  const text = String(remark == null ? '' : remark).trim();
  const r = await (await fetch('api.php?action=remark_batch',{
    method:'POST',
    headers:{'X-Requested-With':'XMLHttpRequest','Content-Type':'application/json'},
    body:JSON.stringify({ids:[+id], mode: text === '' ? 'clear' : 'set', remark:text})
  })).json();
  if(!r.ok) throw new Error(r.error || '备注保存失败');
  return text;
}

async function editAccountRemark(id){
  const acc = pageAccounts.find(a=>+a.id===+id);
  let cur = acc ? (acc.remark || '') : '';
  if(+currentMailId === +id && currentMailRemark) cur = currentMailRemark;
  const next = prompt('设置备注（留空则清空备注）：', cur);
  if(next === null) return;
  try{
    const saved = await saveAccountRemark(id, next);
    if(acc) acc.remark = saved;
    if(+currentMailId === +id){ currentMailRemark = saved; renderMailRemark(); }
    toast(saved ? '备注已保存' : '备注已清空');
    await loadList();
  }catch(e){ toast(e.message || '备注保存失败'); }
}

function editCurrentRemark(){
  if(!currentMailId) return;
  editAccountRemark(currentMailId);
}

function copyText(t){
  const text = String(t == null ? '' : t);
  const fallback = ()=>{
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly','');
    ta.style.position = 'fixed';
    ta.style.top = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    ta.setSelectionRange(0, ta.value.length);
    let ok = false;
    try { ok = document.execCommand('copy'); } catch(e) {}
    ta.remove();
    toast(ok ? ('已复制: ' + text) : '复制失败，请手动复制');
  };
  if(navigator.clipboard && window.isSecureContext){
    navigator.clipboard.writeText(text).then(()=>toast('已复制: ' + text)).catch(fallback);
  } else {
    fallback();
  }
}

try { applyDensity(localStorage.getItem('omh-density') || 'cards'); } catch(e) { applyDensity('cards'); }
applyTheme(document.documentElement.dataset.theme || 'light');
loadRuntimeSettings().then(()=>loadList()).then(()=>resumeActiveJob());
</script>
</body>
</html>

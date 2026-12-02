<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ProviderBridge · 套餐资源映射</title>
<style>
  :root {
    --bg: #f5f6f8;
    --card: #ffffff;
    --border: #e3e6ea;
    --text: #1f2329;
    --muted: #6b7280;
    --primary: #2563eb;
    --primary-h: #1d4ed8;
    --danger: #dc2626;
    --ok: #16a34a;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif;
    background: var(--bg);
    color: var(--text);
    line-height: 1.6;
  }
  .wrap { max-width: 880px; margin: 0 auto; padding: 24px 16px 64px; }
  header { display: flex; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
  header h1 { font-size: 20px; margin: 0; }
  header p { width: 100%; margin: 0; color: var(--muted); font-size: 14px; }
  .badge {
    font-size: 12px; padding: 2px 10px; border-radius: 999px;
    background: #fef3c7; color: #92400e;
  }
  .badge.ok { background: #dcfce7; color: #166534; }
  .card {
    background: var(--card); border: 1px solid var(--border);
    border-radius: 10px; padding: 18px 20px; margin-bottom: 16px;
  }
  .card h2 { font-size: 15px; margin: 0 0 12px; }
  label { display: block; font-size: 14px; margin-bottom: 8px; }
  label span { color: var(--muted); font-size: 13px; }
  input[type="text"], input[type="number"], input[type="email"], input[type="password"], select {
    width: 100%; padding: 8px 10px; font-size: 14px;
    border: 1px solid var(--border); border-radius: 8px; background: #fff; color: var(--text);
  }
  input:focus, select:focus { outline: 2px solid var(--primary); outline-offset: -1px; }
  .muted { color: var(--muted); font-size: 13px; }
  .grid { display: flex; flex-wrap: wrap; gap: 10px 18px; }
  .grid .item { display: flex; align-items: center; gap: 6px; font-size: 14px; min-width: 160px; }
  .chips { display: flex; flex-wrap: wrap; gap: 10px 18px; }
  .row { display: flex; align-items: center; gap: 24px; flex-wrap: wrap; }
  .row label { margin: 0; flex: 1; min-width: 200px; }
  .check { display: flex; align-items: center; gap: 8px; font-size: 14px; flex: 0 0 auto; }
  .check input { width: auto; }
  button {
    cursor: pointer; font-size: 14px; border: 1px solid transparent;
    border-radius: 8px; padding: 8px 16px; background: var(--primary); color: #fff;
  }
  button:hover { background: var(--primary-h); }
  button.ghost { background: transparent; color: var(--primary); border-color: var(--border); }
  button.ghost:hover { background: #eef2ff; }
  button[disabled] { opacity: 0.6; cursor: not-allowed; }
  .toolbar { display: flex; align-items: center; gap: 16px; margin-bottom: 16px; }
  .status { font-size: 13px; }
  .status.err { color: var(--danger); }
  .hidden { display: none !important; }
  .tip { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; border-radius: 8px; padding: 10px 14px; font-size: 13px; margin-bottom: 16px; }
  .result { display: none; padding: 10px 14px; border-radius: 8px; font-size: 14px; margin-bottom: 12px; }
  .result.ok { display: block; background: #dcfce7; color: #166534; }
  .result.err { display: block; background: #fee2e2; color: #991b1b; }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <h1>套餐资源映射</h1>
    <span id="authState" class="badge">未登录</span>
    <button id="logout" class="ghost hidden" type="button">退出</button>
    <p>为 Xboard 套餐配置自建节点组、Vox 地区 / 协议 / 设备上限。自建节点组会写入套餐的权限组，下单时生效。</p>
  </header>

  <div class="tip">
    与 Xboard 管理端共享登录态：若你已在管理端登录，打开本页会自动识别；否则请用管理员账号登录一次。
  </div>

  <div id="loginPanel" class="card">
    <h2>管理员登录</h2>
    <form id="loginForm">
      <label>邮箱<input type="email" id="email" required autocomplete="username"></label>
      <label>密码<input type="password" id="password" required autocomplete="current-password"></label>
      <button type="submit">登录</button>
    </form>
  </div>

  <div id="mainPanel" class="hidden">
    <div class="toolbar">
      <button id="syncBtn" class="ghost" type="button">同步 Vox 地区</button>
      <span id="status" class="status muted"></span>
    </div>

    <form id="mapForm" novalidate>
      <div class="card">
        <label>Xboard 套餐
          <select id="plan" required><option value="">请选择套餐…</option></select>
        </label>
        <p class="muted" id="planGroup"></p>
        <label>自建节点组 <span>（写入套餐权限组，决定自有节点，下单时生效）</span>
          <select id="nodeGroup"><option value="">不设置（清除）</option></select>
        </label>
      </div>

      <div class="card">
        <h2>Vox 地区</h2>
        <label class="check" style="margin-bottom:8px"><input type="checkbox" id="selectAllLoc"> 全选</label>
        <p class="muted" id="locHint"></p>
        <div id="locations" class="grid"></div>
      </div>

      <div class="card">
        <h2>协议</h2>
        <div id="protocols" class="chips"></div>
      </div>

      <div class="card row">
        <label>设备上限（1-5）<input type="number" id="maxDevices" min="1" max="5" value="5"></label>
        <label class="check"><input type="checkbox" id="enabled" checked> 启用该映射</label>
      </div>

      <div id="result" class="result"></div>
      <button type="submit">保存</button>
    </form>
  </div>
</div>

<script>
const API_BASE = {!! json_encode($apiBase) !!};
const LOGIN_URL = {!! json_encode($loginUrl) !!};
const TOKEN_KEY = 'XBOARD_ACCESS_TOKEN';
const PROTOCOLS = [['vless', 'VLESS'], ['wireguard', 'WireGuard'], ['amneziawg', 'AmneziaWG']];

let token = readToken();
let data = null;

function $(id) { return document.getElementById(id); }

function normalizeToken(value) {
  if (typeof value !== 'string') return null;
  const raw = value.trim().replace(/^(?:Bearer\s+)+/i, '').trim();
  return raw && !/^Bearer$/i.test(raw) ? 'Bearer ' + raw : null;
}

function readToken() {
  try {
    const raw = localStorage.getItem(TOKEN_KEY);
    if (!raw) return null;
    const o = JSON.parse(raw);
    if (o.expire != null && o.expire <= Date.now()) {
      localStorage.removeItem(TOKEN_KEY);
      return null;
    }
    return normalizeToken(o.value || o.token);
  } catch (e) { return null; }
}
function writeToken(t) {
  localStorage.setItem(TOKEN_KEY, JSON.stringify({ value: normalizeToken(t), time: Date.now(), expire: null }));
}

async function api(path, opts) {
  opts = opts || {};
  const res = await fetch(API_BASE + path, {
    method: opts.method || 'GET',
    headers: Object.assign({ 'Content-Type': 'application/json' }, token ? { 'Authorization': token } : {}),
    body: opts.body ? JSON.stringify(opts.body) : undefined
  });
  if (res.status === 401 || res.status === 403) {
    token = null;
    localStorage.removeItem(TOKEN_KEY);
    showLogin();
    throw new Error(res.status === 403 ? '登录已失效或当前账号没有管理员权限' : '登录已失效');
  }
  const body = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(body.message || ('HTTP ' + res.status));
  return body;
}

function setStatus(msg, isErr, isOk) {
  const el = $('status');
  el.textContent = msg;
  el.className = 'status ' + (isErr ? 'err' : 'muted');

  const r = $('result');
  if (r) {
    r.textContent = msg;
    r.className = 'result ' + (isErr ? 'err' : (isOk ? 'ok' : ''));
  }
}

function showLogin() {
  $('loginPanel').classList.remove('hidden');
  $('mainPanel').classList.add('hidden');
  $('authState').textContent = '未登录';
  $('authState').classList.remove('ok');
  $('logout').classList.add('hidden');
}
function showMain() {
  $('loginPanel').classList.add('hidden');
  $('mainPanel').classList.remove('hidden');
  $('authState').textContent = '已登录';
  $('authState').classList.add('ok');
  $('logout').classList.remove('hidden');
}

async function load() {
  setStatus('加载中…');
  try {
    const body = await api('/mapping/bootstrap');
    data = body.data || body;
    renderPlans();
    renderGroups();
    renderLocations();
    renderProtocols();
    prefill();
    setStatus('已加载');
  } catch (e) { setStatus('加载失败：' + e.message, true); }
}

function renderPlans() {
  const sel = $('plan');
  sel.innerHTML = '<option value="">请选择套餐…</option>';
  (data.plans || []).forEach(p => {
    const o = document.createElement('option');
    o.value = p.id;
    o.textContent = '#' + p.id + ' · ' + p.name;
    sel.appendChild(o);
  });
  sel.onchange = prefill;
}

function groupName(gid) {
  const g = (data.groups || []).find(x => Number(x.id) === Number(gid));
  return g ? (g.name + '（组 ' + g.id + '）') : (gid ? '组 ' + gid : '未设置');
}

function renderGroups() {
  const sel = $('nodeGroup');
  sel.innerHTML = '<option value="">不设置（清除）</option>';
  (data.groups || []).forEach(g => {
    const o = document.createElement('option');
    o.value = g.id;
    o.textContent = g.name + '（组 ' + g.id + '）';
    sel.appendChild(o);
  });
}

function renderLocations() {
  const box = $('locations');
  box.innerHTML = '';
  const list = data.locations || [];
  $('locHint').textContent = list.length
    ? '共 ' + list.length + ' 个地区，勾选后会自动标记为可售。'
    : '尚未同步地区，请点击右上角“同步 Vox 地区”。';
  list.forEach(l => {
    const item = document.createElement('label');
    item.className = 'item';
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.value = l.location_id;
    const txt = document.createElement('span');
    txt.textContent = l.label + (l.country ? '（' + l.country + '）' : '');
    item.appendChild(cb);
    item.appendChild(txt);
    box.appendChild(item);
  });
}

function renderProtocols() {
  const box = $('protocols');
  box.innerHTML = '';
  PROTOCOLS.forEach(([code, name]) => {
    const item = document.createElement('label');
    item.className = 'item';
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.value = code;
    const txt = document.createElement('span');
    txt.textContent = name;
    item.appendChild(cb);
    item.appendChild(txt);
    box.appendChild(item);
  });
}

function prefill() {
  const pid = Number($('plan').value);
  const plan = (data.plans || []).find(p => Number(p.id) === pid);
  $('planGroup').textContent = plan ? ('该套餐自建节点组：' + groupName(plan.group_id)) : '';

  const m = data.mappings ? data.mappings[pid] : null;
  $('nodeGroup').value = plan ? String(plan.group_id ?? '') : '';
  $('maxDevices').value = (m && m.max_devices) || 5;
  $('enabled').checked = m ? !!m.enabled : true;

  // 无映射时默认全选地区；有映射时按已保存的选择回填
  const locIds = (data.locations || []).map(l => l.location_id);
  const sel = m ? new Set(m.locations) : new Set(locIds);
  document.querySelectorAll('#locations input[type=checkbox]').forEach(cb => { cb.checked = sel.has(cb.value); });
  updateSelectAll();

  const proto = new Set(m ? m.protocols : ['vless']);
  document.querySelectorAll('#protocols input[type=checkbox]').forEach(cb => { cb.checked = proto.has(cb.value); });
}

function updateSelectAll() {
  const boxes = [...document.querySelectorAll('#locations input[type=checkbox]')];
  const checked = boxes.filter(c => c.checked).length;
  const sa = $('selectAllLoc');
  if (sa) {
    sa.checked = boxes.length > 0 && checked === boxes.length;
    sa.indeterminate = checked > 0 && checked < boxes.length;
  }
}

async function doSave(e) {
  e.preventDefault();
  const planId = Number($('plan').value);
  if (!planId) { setStatus('请先选择套餐', true); return; }
  const locations = [...document.querySelectorAll('#locations input[type=checkbox]:checked')].map(c => c.value);
  const protocols = [...document.querySelectorAll('#protocols input[type=checkbox]:checked')].map(c => c.value);
  if (!locations.length) { setStatus('请至少选择一个 Vox 地区', true); return; }
  if (!protocols.length) { setStatus('请至少选择一个协议', true); return; }

  const payload = {
    plan_id: planId,
    group_id: Number($('nodeGroup').value) || null,
    locations: locations,
    protocols: protocols,
    max_devices: Number($('maxDevices').value) || 5,
    enabled: $('enabled').checked
  };

  setStatus('保存中…');
  try {
    await api('/mapping/save', { method: 'POST', body: payload });
    const plan = (data.plans || []).find(p => Number(p.id) === planId);
    if (plan) { plan.group_id = payload.group_id; $('planGroup').textContent = '该套餐自建节点组：' + groupName(payload.group_id); }
    // 同步本地映射缓存，切走再切回也能看到刚保存的结果
    if (!data.mappings) data.mappings = {};
    data.mappings[planId] = { locations: locations, protocols: protocols, max_devices: payload.max_devices, enabled: payload.enabled };
    setStatus('已保存（地区 ' + locations.length + ' 个 · 协议 ' + protocols.length + ' 个）', false, true);
  } catch (e) { console.error(e); setStatus('保存失败：' + (e && e.message ? e.message : e), true); }
}

async function doSync() {
  setStatus('正在同步 Vox 地区…');
  try {
    await api('/mapping/sync-locations', { method: 'POST' });
    setStatus('同步完成，正在刷新…');
    await load();
  } catch (e) { setStatus('同步失败：' + e.message, true); }
}

async function doLogin(e) {
  e.preventDefault();
  setStatus('登录中…');
  try {
    const res = await fetch(LOGIN_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email: $('email').value.trim(), password: $('password').value })
    });
    const body = await res.json();
    const t = normalizeToken((body && body.data && (body.data.auth_data || body.data.token)) || body.auth_data || body.token);
    if (!t) throw new Error((body && body.message) || '登录失败');
    token = t;
    writeToken(t);
    showMain();
    await load();
  } catch (e) { setStatus('登录失败：' + e.message, true); }
}

$('loginForm').addEventListener('submit', doLogin);
$('mapForm').addEventListener('submit', doSave);
$('syncBtn').addEventListener('click', doSync);
$('logout').addEventListener('click', () => { token = null; localStorage.removeItem(TOKEN_KEY); showLogin(); });
$('selectAllLoc').addEventListener('change', e => {
  document.querySelectorAll('#locations input[type=checkbox]').forEach(cb => { cb.checked = e.target.checked; });
});
$('locations').addEventListener('change', updateSelectAll);

window.addEventListener('error', e => { setStatus('页面脚本错误：' + (e.message || '未知错误'), true); });

if (token) { showMain(); load(); } else { showLogin(); }
</script>
</body>
</html>

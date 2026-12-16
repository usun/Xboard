<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ProviderBridge · 运营监控</title>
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
    --warn: #d97706;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "PingFang SC", "Microsoft YaHei", sans-serif;
    background: var(--bg);
    color: var(--text);
    line-height: 1.6;
  }
  .wrap { max-width: 1180px; margin: 0 auto; padding: 24px 16px 64px; }
  header { display: flex; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
  header h1 { font-size: 20px; margin: 0; }
  header p { width: 100%; margin: 0; color: var(--muted); font-size: 14px; }
  .badge {
    font-size: 12px; padding: 2px 10px; border-radius: 999px;
    background: #fef3c7; color: #92400e; white-space: nowrap;
  }
  .badge.ok { background: #dcfce7; color: #166534; }
  .badge.err { background: #fee2e2; color: #991b1b; }
  .badge.muted { background: #f3f4f6; color: #6b7280; }
  .card {
    background: var(--card); border: 1px solid var(--border);
    border-radius: 10px; padding: 18px 20px; margin-bottom: 16px;
  }
  .card h2 { font-size: 15px; margin: 0 0 12px; display: flex; align-items: center; gap: 8px; }
  .muted { color: var(--muted); font-size: 13px; }
  label { display: block; font-size: 14px; margin-bottom: 8px; }
  input[type="email"], input[type="password"] {
    width: 100%; padding: 8px 10px; font-size: 14px;
    border: 1px solid var(--border); border-radius: 8px; background: #fff; color: var(--text);
  }
  input:focus { outline: 2px solid var(--primary); outline-offset: -1px; }
  button {
    cursor: pointer; font-size: 14px; border: 1px solid transparent;
    border-radius: 8px; padding: 8px 16px; background: var(--primary); color: #fff;
  }
  button:hover { background: var(--primary-h); }
  button.ghost { background: transparent; color: var(--primary); border-color: var(--border); }
  button.ghost:hover { background: #eef2ff; }
  button[disabled] { opacity: 0.6; cursor: not-allowed; }
  .toolbar { display: flex; align-items: center; gap: 16px; margin-bottom: 16px; flex-wrap: wrap; }
  .status { font-size: 13px; }
  .status.err { color: var(--danger); }
  .hidden { display: none !important; }
  .tip { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; border-radius: 8px; padding: 10px 14px; font-size: 13px; margin-bottom: 16px; }
  .result { display: none; padding: 10px 14px; border-radius: 8px; font-size: 14px; margin-bottom: 12px; }
  .result.ok { display: block; background: #dcfce7; color: #166534; }
  .result.err { display: block; background: #fee2e2; color: #991b1b; }

  /* 余额概览 */
  .metrics { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 10px 18px; }
  .metric { border: 1px solid var(--border); border-radius: 8px; padding: 10px 12px; }
  .metric .k { font-size: 12px; color: var(--muted); }
  .metric .v { font-size: 18px; font-weight: 600; margin-top: 2px; }
  .metric .v small { font-size: 13px; font-weight: 400; color: var(--muted); }
  .metric.warn { border-color: #fde68a; background: #fffbeb; }
  .metric.bad { border-color: #fecaca; background: #fef2f2; }

  /* 账户模式与计费信息 */
  .monitor-grid { display:grid; grid-template-columns:minmax(0,1.1fr) minmax(0,1fr); gap:20px; }
  .monitor-grid .card { margin-bottom:0; }
  .section-caption { color:var(--muted); font-size:13px; margin:-4px 0 20px; }
  .mode-banner { display:flex; align-items:center; gap:14px; margin-bottom:20px; padding-bottom:20px; border-bottom:1px solid var(--border); }
  .mode-icon { display:grid; place-items:center; width:48px; height:48px; border-radius:12px; background:#e8f4f0; color:#146650; font-size:22px; }
  .mode-title { font-size:22px; font-weight:650; letter-spacing:-.5px; }
  .mode-copy { color:var(--muted); font-size:13px; margin-top:3px; }
  .detail-list { display:grid; gap:0; margin:0; }
  .detail-row { display:flex; justify-content:space-between; gap:20px; padding:12px 0; border-bottom:1px solid #eef0f3; }
  .detail-row:last-child { border-bottom:0; }
  .detail-row dt { color:var(--muted); font-size:13px; overflow-wrap:anywhere; }
  .detail-row dd { margin:0; text-align:right; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; min-width:0; }
  .trial-heading { font-size:14px; margin:24px 0 6px; }
  .trial-key { display:block; font-size:11px; color:#8a939f; }
  .card { border-radius:14px; padding:24px; }
  .card h2 { font-size:16px; margin-bottom:18px; }
  #billing { grid-template-columns:repeat(4,minmax(0,1fr)); gap:0; }
  #billing .metric { border:0; border-left:1px solid var(--border); border-radius:0; padding:16px 20px; }
  #billing .metric:first-child { border-left:0; }
  #billing .metric .v { font-size:25px; letter-spacing:-.6px; font-variant-numeric:tabular-nums; overflow-wrap:anywhere; }
  @media(max-width:760px) {
    .monitor-grid { grid-template-columns:minmax(0,1fr); }
    .card { padding:18px; }
    #billing { grid-template-columns:repeat(2,minmax(0,1fr)); }
    #billing .metric { padding:14px 12px; }
    #billing .metric:nth-child(odd) { border-left:0; }
    #billing .metric .v { font-size:21px; }
  }
  /* 通用状态 */
  .table-wrap { overflow-x: auto; }
  table { border-collapse: collapse; width: 100%; font-size: 13px; }
  th, td { text-align: left; padding: 7px 10px; border-bottom: 1px solid var(--border); white-space: nowrap; }
  th { color: var(--muted); font-weight: 500; background: #fafbfc; position: sticky; top: 0; }
  td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
  tbody tr:hover { background: #f9fafb; }
  .empty { color: var(--muted); text-align: center; padding: 24px 0; }
  .tag { display: inline-block; font-size: 12px; padding: 1px 8px; border-radius: 6px; background: #f3f4f6; color: #374151; }
  .tag.ok { background: #dcfce7; color: #166534; }
  .tag.warn { background: #fef3c7; color: #92400e; }
  .tag.err { background: #fee2e2; color: #991b1b; }
  .tag.info { background: #e0e7ff; color: #3730a3; }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <h1>运营监控</h1>
    <span id="authState" class="badge">未登录</span>
    <button id="logout" class="ghost hidden" type="button">退出</button>
    <p>查看上游余额与成本、计费状态及账户信息。</p>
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
      <button id="refreshBtn" type="button">刷新</button>
      <button id="reconcileBtn" class="ghost" type="button">立即对账</button>
      <button id="retryWebhooksBtn" class="ghost" type="button">重试失败 Webhook</button>
      <span id="status" class="status muted"></span>
      <span id="updatedAt" class="muted"></span>
    </div>

    <div id="result" class="result"></div>

    <div class="card">
      <h2>上游余额与成本</h2>
      <div id="billing" class="metrics">
        <div class="empty">加载中…</div>
      </div>
    </div>

    <div class="monitor-grid">
      <section class="card" aria-labelledby="modeHeading">
        <h2 id="modeHeading">账户模式与额度</h2>
        <p class="section-caption">显示当前上游账户的模式、开通状态及演示额度。</p>
        <div id="accountMode"><div class="empty">加载中…</div></div>
      </section>
      <section class="card" aria-labelledby="billingHeading">
        <h2 id="billingHeading">计费与接口信息</h2>
        <p class="section-caption">计费规则、余额保障及最近记录的 API 版本。</p>
        <div id="billingDetails"><div class="empty">加载中…</div></div>
      </section>
    </div>

  </div>
</div>

<script>
const API_BASE = {!! json_encode($apiBase) !!};
const LOGIN_URL = {!! json_encode($loginUrl) !!};
const TOKEN_KEY = 'XBOARD_ACCESS_TOKEN';

let token = readToken();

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
  $('status').textContent = msg;
  $('status').className = 'status ' + (isErr ? 'err' : 'muted');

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
  $('authState').className = 'badge';
  $('logout').classList.add('hidden');
}
function showMain() {
  $('loginPanel').classList.add('hidden');
  $('mainPanel').classList.remove('hidden');
  $('authState').textContent = '已登录';
  $('authState').className = 'badge ok';
  $('logout').classList.remove('hidden');
}

/* ---------- 格式化工具 ---------- */

function fmtBytes(b) {
  if (b === null || b === undefined) return '—';
  const n = Number(b);
  if (!isFinite(n)) return '—';
  if (n < 0) return '-' + fmtBytes(-n);
  const gb = n / 1024 / 1024 / 1024;
  if (gb >= 1) return gb.toFixed(2) + ' GB';
  const mb = n / 1024 / 1024;
  if (mb >= 1) return mb.toFixed(2) + ' MB';
  return (n / 1024).toFixed(1) + ' KB';
}

function fmtMoney(cents, currency) {
  if (cents === null || cents === undefined) return '—';
  const n = Number(cents);
  return esc(currency || 'USD') + ' ' + (n / 100).toFixed(2);
}

function esc(s) {
  return String(s === null || s === undefined ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/* ---------- 余额 ---------- */

const LEVELS = {
  ok: ['正常', 'ok'],
  low: ['余额偏低', 'warn'],
  exhausted: ['已耗尽', 'err']
};

function renderBilling(b) {
  b = b || {};
  const [lvLabel, lvClass] = LEVELS[b.level] || ['未知', 'muted'];

  const metrics = [];
  metrics.push({ k: '可用余额', v: fmtMoney(b.available_cents, b.currency) });
  metrics.push({ k: '账户余额', v: fmtMoney(b.balance_cents, b.currency) });
  metrics.push({ k: '日成本', v: fmtMoney(b.daily_cost_cents, b.currency) });
  metrics.push({ k: '剩余天数', v: b.days_left === null || b.days_left === undefined ? '—' : (b.days_left + ' 天') });

  const box = $('billing');
  box.innerHTML = '';
  metrics.forEach(m => {
    const d = document.createElement('div');
    d.className = 'metric' + (m.cls ? ' ' + m.cls : '');
    d.innerHTML = '<div class="k">' + esc(m.k) + '</div><div class="v">' + m.v + '</div>';
    box.appendChild(d);
  });
  const rows = entries => '<dl class="detail-list">' + entries.map(([key, value]) => '<div class="detail-row"><dt>' + esc(key) + '</dt><dd>' + value + '</dd></div>').join('') + '</dl>';
  const mode = b.demo === true ? '演示模式' : b.demo === false ? '正式模式' : '模式待确认';
  const copy = b.demo === true ? '使用演示余额，额度与用量以上游返回为准。' : b.demo === false ? '使用正式账户余额及上游计费规则。' : '上游未返回模式标识，请刷新或确认账户状态。';
  $('accountMode').innerHTML = '<div class="mode-banner"><span class="mode-icon" aria-hidden="true">' + (b.demo === true ? '◷' : '◈') + '</span><div><div class="mode-title">' + mode + '</div><div class="mode-copy">' + copy + '</div></div></div>'
    + rows([['开通状态', b.can_activate == null ? '未知' : '<span class="tag ' + (b.can_activate ? 'ok' : 'warn') + '">' + (b.can_activate ? '允许开通' : '开通受限') + '</span>'], ['活跃账户', esc(b.active_accounts ?? '—')], ['余额状态', '<span class="tag ' + lvClass + '">' + lvLabel + '</span>'], ['因余额暂停', b.suspended_for_balance == null ? '未知' : b.suspended_for_balance ? '是' : '否']])
    + (b.demo === true || Object.keys(b.trial || {}).length ? '<h3 class="trial-heading">演示额度与用量</h3>' + renderTrial(b.trial || {}) : '');
  $('billingDetails').innerHTML = rows([
    ['计费模式', esc(({credit:'预付余额', free:'免费'})[b.billing_mode] || b.billing_mode || '—')],
    ['计费周期', esc(b.billing_interval === 'continuous' ? '连续计费' : b.billing_interval || '—')],
    ['已扣费至（UTC）', esc(b.charged_through || '—')], ['透支额度', fmtMoney(b.overdraft_cents, b.currency)],
    ['最近充值', fmtMoney(b.last_topup_cents, b.currency)], ['API 版本', esc(b.api_version || '尚未记录')],
    ['版本记录时间', esc(b.api_version_checked_at || '—')]
  ]);
}

function renderTrial(trial) {
  const labels = {devices_per_user:'每用户设备数', used_bytes:'已用流量', limit_bytes:'流量额度', traffic:'流量', accounts:'账户', max_accounts:'账户上限', accounts_created:'累计创建账户数', active_accounts:'活跃账户数'};
  const entries = [];
  function walk(value, parts) {
    Object.entries(value).forEach(([key, item]) => {
      const next = [...parts, key];
      if (item && typeof item === 'object') { walk(item, next); return; }
      const label = next.map(part => labels[part] || part).join(' / ');
      const formatted = item == null ? '未返回' : typeof item === 'boolean' ? (item ? '是' : '否') : key.endsWith('_bytes') ? fmtBytes(item) : esc(item);
      entries.push('<div class="detail-row"><dt>' + esc(label) + '<span class="trial-key">' + esc(next.join('.')) + '</span></dt><dd>' + formatted + '</dd></div>');
    });
  }
  walk(trial, []);
  return entries.length ? '<dl class="detail-list">' + entries.join('') + '</dl>' : '<p class="muted">上游暂未返回演示额度与用量。</p>';
}

/* ---------- 加载 ---------- */

async function load() {
  setStatus('加载中…');
  try {
    const billingRes = await api('/billing');
    renderBilling(billingRes.data || billingRes);
    $('updatedAt').textContent = '更新于 ' + new Date().toLocaleTimeString();
    setStatus('已加载');
  } catch (e) {
    renderBillingError(e);
    setStatus('加载失败：' + e.message, true);
  }
}

function renderBillingError(e) {
  $('billing').innerHTML = '<div class="empty">余额加载失败：' + esc(e.message) + '</div>';
  $('accountMode').innerHTML = '<p class="muted">账户模式暂不可用，请刷新重试。</p>';
  $('billingDetails').innerHTML = '<p class="muted">计费信息暂不可用，请刷新重试。</p>';
  $('updatedAt').textContent = '';
}

/* ---------- 事件 ---------- */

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
$('refreshBtn').addEventListener('click', load);
$('logout').addEventListener('click', () => { token = null; localStorage.removeItem(TOKEN_KEY); showLogin(); });

async function runOperation(path, label) {
  setStatus(label + '中…');
  try {
    const res = await api(path, { method: 'POST' });
    const message = (res && res.data && res.data.message) || (label + '已完成');
    setStatus(message, false, true);
  } catch (e) {
    setStatus(label + '失败：' + e.message, true);
  }
}

$('reconcileBtn').addEventListener('click', () => runOperation('/reconcile-entitlements', '权益对账'));
$('retryWebhooksBtn').addEventListener('click', () => runOperation('/webhooks/retry', 'Webhook 重试'));

window.addEventListener('error', e => { setStatus('页面脚本错误：' + (e.message || '未知错误'), true); });

if (token) { showMain(); load(); } else { showLogin(); }
</script>
</body>
</html>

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

  /* 表格 */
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
    <p>上游余额与成本、共享流量账本（每个用户最近一条快照）、Vox Webhook 事件日志。数据来自 Vox Partner API 与本地账本，不包含任何密钥。</p>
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

    <div class="card">
      <h2>共享流量账本 <span class="muted">（每个用户最近一条快照）</span></h2>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>用户</th>
              <th>external_id</th>
              <th class="num">配额</th>
              <th class="num">自有</th>
              <th class="num">Vox</th>
              <th class="num">Vox 月</th>
              <th class="num">剩余</th>
              <th class="num">上游限额</th>
              <th>动作</th>
              <th>账期</th>
              <th>采样时间</th>
            </tr>
          </thead>
          <tbody id="trafficBody"><tr><td colspan="11" class="empty">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <h2>Webhook 事件日志</h2>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th class="num">#</th>
              <th>事件 ID</th>
              <th>事件类型</th>
              <th>状态</th>
              <th class="num">尝试</th>
              <th>错误码</th>
              <th>接收时间</th>
              <th>处理时间</th>
            </tr>
          </thead>
          <tbody id="webhooksBody"><tr><td colspan="8" class="empty">加载中…</td></tr></tbody>
        </table>
      </div>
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
  return (currency || 'USD') + ' ' + (n / 100).toFixed(2);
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
  metrics.push({ k: '余额状态', v: '<span class="tag ' + lvClass + '">' + lvLabel + '</span>', cls: b.level !== 'ok' ? (b.level === 'exhausted' ? 'bad' : 'warn') : '' });
  metrics.push({ k: '可用余额', v: fmtMoney(b.available_cents, b.currency) });
  metrics.push({ k: '账户余额', v: fmtMoney(b.balance_cents, b.currency) });
  metrics.push({ k: '日成本', v: fmtMoney(b.daily_cost_cents, b.currency) });
  metrics.push({ k: '剩余天数', v: b.days_left === null || b.days_left === undefined ? '—' : (b.days_left + ' 天') });
  metrics.push({ k: '活跃账户', v: b.active_accounts ?? '—' });
  metrics.push({ k: '计费模式', v: b.billing_mode || '—' });
  metrics.push({ k: '演示模式', v: b.demo ? '是' : '否' });
  if (b.suspended_for_balance) {
    metrics.push({ k: '余额暂停', v: '是', cls: 'bad' });
  }

  const box = $('billing');
  box.innerHTML = '';
  metrics.forEach(m => {
    const d = document.createElement('div');
    d.className = 'metric' + (m.cls ? ' ' + m.cls : '');
    d.innerHTML = '<div class="k">' + esc(m.k) + '</div><div class="v">' + m.v + '</div>';
    box.appendChild(d);
  });
}

/* ---------- 流量账本 ---------- */

const ACTIONS = {
  noop: ['无操作', 'muted'],
  limit_updated: ['已更新限额', 'info'],
  suspended_exhausted: ['已暂停·耗尽', 'err'],
  exhausted: ['已耗尽', 'err']
};

function renderTraffic(items) {
  const tbody = $('trafficBody');
  tbody.innerHTML = '';
  if (!items || !items.length) {
    tbody.innerHTML = '<tr><td colspan="11" class="empty">暂无共享流量快照</td></tr>';
    return;
  }
  items.forEach(r => {
    const tr = document.createElement('tr');
    const [aLabel, aClass] = ACTIONS[r.action] || [r.action || '—', 'muted'];
    const cycle = (r.cycle_started_at || '—') + ' ~ ' + (r.cycle_ends_at || '—');
    tr.innerHTML =
      '<td>#' + esc(r.xboard_user_id) + '</td>' +
      '<td>' + esc(r.external_id) + '</td>' +
      '<td class="num">' + fmtBytes(r.quota_bytes) + '</td>' +
      '<td class="num">' + fmtBytes(r.self_used_bytes) + '</td>' +
      '<td class="num">' + fmtBytes(r.vox_used_bytes) + '</td>' +
      '<td class="num">' + fmtBytes(r.vox_month_used_bytes) + '</td>' +
      '<td class="num">' + fmtBytes(r.remaining_bytes) + '</td>' +
      '<td class="num">' + (r.vox_traffic_limit_gb === null || r.vox_traffic_limit_gb === undefined ? '—' : (Number(r.vox_traffic_limit_gb).toFixed(1) + ' GB')) + '</td>' +
      '<td><span class="tag ' + aClass + '">' + esc(aLabel) + '</span></td>' +
      '<td>' + esc(cycle) + '</td>' +
      '<td>' + esc(r.sampled_at) + '</td>';
    tbody.appendChild(tr);
  });
}

/* ---------- Webhook ---------- */

const HOOK_STATUS = {
  pending: ['待处理', 'muted'],
  processing: ['处理中', 'info'],
  processed: ['已处理', 'ok'],
  ignored: ['已忽略', 'warn'],
  failed: ['失败', 'err']
};

function renderWebhooks(items) {
  const tbody = $('webhooksBody');
  tbody.innerHTML = '';
  if (!items || !items.length) {
    tbody.innerHTML = '<tr><td colspan="8" class="empty">暂无 Webhook 事件</td></tr>';
    return;
  }
  items.forEach(r => {
    const tr = document.createElement('tr');
    const [sLabel, sClass] = HOOK_STATUS[r.status] || [r.status || '—', 'muted'];
    tr.innerHTML =
      '<td class="num">' + esc(r.id) + '</td>' +
      '<td>' + esc(r.event_id) + '</td>' +
      '<td>' + esc(r.event_type) + '</td>' +
      '<td><span class="tag ' + sClass + '">' + esc(sLabel) + '</span></td>' +
      '<td class="num">' + esc(r.attempts) + '</td>' +
      '<td>' + esc(r.error_code) + '</td>' +
      '<td>' + esc(r.received_at) + '</td>' +
      '<td>' + esc(r.processed_at) + '</td>';
    tbody.appendChild(tr);
  });
}

/* ---------- 加载 ---------- */

async function load() {
  setStatus('加载中…');
  try {
    const [billingRes, trafficRes, webhooksRes] = await Promise.all([
      api('/billing').catch(e => ({ __err: e })),
      api('/traffic?limit=100').catch(e => ({ __err: e })),
      api('/webhooks?limit=100').catch(e => ({ __err: e }))
    ]);

    const billing = billingRes.__err ? null : (billingRes.data || billingRes);
    const traffic = trafficRes.__err ? null : (trafficRes.data || trafficRes);
    const webhooks = webhooksRes.__err ? null : (webhooksRes.data || webhooksRes);

    const errs = [billingRes, trafficRes, webhooksRes]
      .filter(r => r && r.__err)
      .map(r => r.__err.message);

    if (billingRes.__err) renderBillingError(billingRes.__err);
    else renderBilling(billing);

    if (trafficRes.__err) renderSectionError('trafficBody', 11, trafficRes.__err);
    else renderTraffic(traffic && traffic.items);

    if (webhooksRes.__err) renderSectionError('webhooksBody', 8, webhooksRes.__err);
    else renderWebhooks(webhooks && webhooks.items);

    if (errs.length) {
      setStatus('部分数据加载失败：' + errs.join('；'), true);
    } else {
      const now = new Date();
      $('updatedAt').textContent = '更新于 ' + now.toLocaleTimeString();
      setStatus('已加载');
    }
  } catch (e) {
    setStatus('加载失败：' + e.message, true);
  }
}

function renderBillingError(e) {
  $('billing').innerHTML = '<div class="empty">余额加载失败：' + esc(e.message) + '</div>';
}

function renderSectionError(tbodyId, cols, e) {
  $(tbodyId).innerHTML = '<tr><td colspan="' + cols + '" class="empty">加载失败：' + esc(e.message) + '</td></tr>';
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

window.addEventListener('error', e => { setStatus('页面脚本错误：' + (e.message || '未知错误'), true); });

if (token) { showMain(); load(); } else { showLogin(); }
</script>
</body>
</html>

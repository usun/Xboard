<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>流量监控 · ProviderBridge</title>
<style>
  :root { color-scheme: light; --bg:#f5f6f8; --card:#fff; --text:#202938; --muted:#697586; --border:#e2e7ee; --blue:#2563eb; --danger:#b42318; }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--text); font:14px/1.65 "PingFang SC","Microsoft YaHei",sans-serif; }
  .wrap { max-width:1440px; margin:auto; padding:30px 24px 64px; }
  header,.toolbar,.pagination,.dialog-head,.section-head { display:flex; align-items:center; justify-content:space-between; gap:16px; flex-wrap:wrap; }
  header { margin-bottom:24px; }
  h1 { font-size:25px; letter-spacing:-.5px; margin:0; }
  h2 { font-size:17px; margin:0; }
  p { margin:5px 0 0; }
  .muted { color:var(--muted); font-size:13px; }
  .header-actions { display:flex; align-items:center; gap:12px; }
  a { color:var(--blue); text-decoration:none; }
  a:hover { text-decoration:underline; }
  button,input,select { font:inherit; border-radius:7px; border:1px solid var(--border); padding:8px 12px; }
  button { cursor:pointer; color:var(--text); background:#fff; white-space:nowrap; }
  button:hover { background:#f1f5f9; }
  button.primary { background:var(--blue); color:#fff; border-color:var(--blue); }
  button:disabled { opacity:.5; cursor:not-allowed; }
  :focus-visible { outline:2px solid var(--blue); outline-offset:3px; }
  input { width:300px; max-width:100%; background:#fff; color:var(--text); }
  label { display:flex; align-items:center; gap:10px; }
  .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:20px; margin-bottom:18px; }
  .toolbar { justify-content:flex-start; }
  .toolbar .muted { margin-left:auto; }
  .table-wrap { overflow:auto; }
  table { border-collapse:collapse; width:100%; font-size:13px; }
  th,td { padding:12px 14px; text-align:left; border-bottom:1px solid var(--border); white-space:nowrap; }
  th { color:var(--muted); font-weight:500; background:#f8fafc; }
  tbody tr:hover { background:#fafcff; }
  td.num,th.num { text-align:right; font-variant-numeric:tabular-nums; }
  .email { font-weight:600; }
  .email small { display:block; font-weight:400; }
  .action-col { position:sticky; right:0; background:var(--card); border-left:1px solid var(--border); }
  .detail-button { color:var(--blue); padding:4px 12px; }
  .empty { text-align:center; color:var(--muted); padding:42px 12px; }
  .pagination { margin-top:18px; }
  .pagination-controls { display:flex; align-items:center; gap:10px; }
  .badge { border-radius:20px; padding:3px 10px; background:#e8f5ee; color:#187244; font-size:12px; }
  .status { padding:10px 14px; background:#eff6ff; color:#1d4ed8; border-radius:7px; margin-bottom:16px; }
  .status.error { background:#fef3f2; color:var(--danger); }
  [hidden] { display:none !important; }
  #loginPanel { max-width:480px; margin:60px auto; }
  #loginForm { display:grid; gap:16px; margin-top:20px; }
  #loginForm label { display:grid; gap:5px; }
  #loginForm input { width:100%; }
  dialog { border:1px solid var(--border); border-radius:16px; padding:0; width:min(1120px,calc(100% - 40px)); max-height:90vh; color:var(--text); background:var(--bg); }
  dialog::backdrop { background:rgba(15,23,42,.48); }
  .dialog-head { padding:20px 24px; background:#fff; border-bottom:1px solid var(--border); position:sticky; top:0; z-index:1; }
  .dialog-head p { overflow-wrap:anywhere; }
  .dialog-body { padding:24px; }
  .section-head { margin-bottom:16px; }
  .metrics { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:14px; margin:18px 0; }
  .metric { border-left:2px solid #dbe7fd; padding-left:14px; }
  .metric strong { display:block; font-size:24px; font-variant-numeric:tabular-nums; margin-top:4px; }
  #chart { width:100%; height:auto; display:block; }
  #chart text { fill:var(--muted); font-size:12px; }
  .chart-help { text-align:right; margin-top:8px; }
  @media(max-width:700px) {
    .wrap { padding:20px 12px; } .card { padding:14px; }
    .toolbar label { width:100%; } .toolbar input { flex:1; min-width:0; }
    .toolbar .muted { width:100%; margin-left:0; }
    dialog { width:calc(100% - 16px); max-height:95vh; }
    .dialog-head,.dialog-body { padding:16px; }
    .metrics { grid-template-columns:repeat(2,minmax(0,1fr)); row-gap:20px; }
    .metric strong { font-size:21px; } .pagination-controls { flex-wrap:wrap; }
    .records th,.records td { padding:10px 5px; font-size:12px; }
  }
</style>
</head>
<body>
<main class="wrap">
  <header>
    <div><h1>流量监控</h1><p class="muted">按邮箱或 external_id 查找用户，核对来源账本并查看每日流量。</p></div>
    <div class="header-actions"><span id="authState" class="badge">未登录</span><a href="{{ $adminUrl }}">返回管理端</a><button id="logout" type="button" hidden>退出</button></div>
  </header>
  <section id="loginPanel" class="card" hidden>
    <h2>管理员登录</h2><p class="muted">自动复用管理端登录态，也可在此使用管理员账号登录。</p>
    <form id="loginForm"><label>邮箱<input id="loginEmail" type="email" required autocomplete="username"></label><label>密码<input id="loginPassword" type="password" required autocomplete="current-password"></label><button class="primary" type="submit">登录</button></form>
    <p id="loginError" role="alert"></p>
  </section>
  <section id="mainPanel" hidden>
    <form id="filterForm" class="card toolbar">
      <label>邮箱 / external_id<input id="searchFilter" type="search" placeholder="输入邮箱或 external_id，支持部分匹配" maxlength="255" autocomplete="off"></label>
      <button type="submit" class="primary">查询</button><button id="reset" type="button">重置</button><button id="refresh" type="button">刷新</button>
      <span class="muted">每个用户、每个来源保留最近一条采样快照</span>
    </form>
    <div id="listError" class="status error" role="alert" hidden></div>
    <div class="card">
      <div class="table-wrap" aria-label="用户流量监控列表">
        <table><thead><tr><th>邮箱</th><th>external_id</th><th class="num">配额</th><th class="num">自有用量</th><th class="num">Vox 用量</th><th class="num">Vox 月用量</th><th class="num">剩余流量</th><th class="num">上游限额</th><th>最近处理</th><th>采样时间</th><th class="action-col">操作</th></tr></thead><tbody id="listBody"></tbody></table>
      </div>
      <div class="pagination"><span id="count" class="muted" aria-live="polite"></span><div class="pagination-controls"><label>每页<select id="pageSize"><option>20</option><option>50</option><option>100</option></select></label><button id="prev" type="button">上一页</button><span id="pageNumber"></span><button id="next" type="button">下一页</button></div></div>
    </div>
  </section>
</main>
<dialog id="detailDialog" aria-labelledby="detailTitle">
  <div class="dialog-head"><div><h2 id="detailTitle">流量明细</h2><p id="detailEmail" class="muted"></p></div><button id="closeDetail" type="button" aria-label="关闭明细">关闭</button></div>
  <div class="dialog-body">
    <div class="section-head"><label>查询范围<select id="days"><option value="7">最近 7 天</option><option value="30" selected>最近 30 天</option><option value="90">最近 90 天</option></select></label><button id="refreshDetail" type="button">刷新明细</button></div>
    <div id="detailStatus" class="status" role="status" hidden></div>
    <div id="detailContent" hidden>
      <section class="card"><h2>套餐流量</h2><div id="summary" class="metrics"></div><p id="summaryNote" class="muted"></p><p id="updated" class="muted"></p><p class="muted">记录按账单日期汇总；无记录的日期显示为缺失。查询期间已记录流量与当前套餐账期用量的统计范围不同。</p></section>
      <section class="card"><h2>流量趋势图</h2><p id="chartEmpty" class="empty" hidden>所选期间暂无已记录流量。</p><svg id="chart" viewBox="0 0 960 300" role="img" aria-label="按账单日期展示每日计费流量，下方表格提供详细数值"></svg><p class="muted chart-help">已记录计费流量 · 缺失日期保留断点</p></section>
      <section class="card"><h2>每日流量记录</h2><div class="table-wrap"><table class="records"><thead><tr><th>账单日期</th><th class="num">计费上传</th><th class="num">计费下载</th><th class="num">计费合计</th></tr></thead><tbody id="recordsBody"></tbody></table></div></section>
    </div>
  </div>
</dialog>
<script>
const API_BASE = {!! json_encode($apiBase) !!};
const LOGIN_URL = {!! json_encode($loginUrl) !!};
const TOKEN_KEY = 'XBOARD_ACCESS_TOKEN';
const $ = id => document.getElementById(id);
let token = readToken();
let current = 1, total = 0, selectedUser = null, listVersion = 0, detailVersion = 0, chartPoints = [];
const actions = { noop:'无操作', limit_updated:'已更新限额', suspended_exhausted:'已暂停·耗尽', exhausted:'已耗尽' };
function normalizeToken(value) {
  if (typeof value !== 'string') return null;
  const raw = value.trim().replace(/^(?:Bearer\s+)+/i, '').trim();
  return raw && !/^Bearer$/i.test(raw) ? 'Bearer ' + raw : null;
}
function readToken() {
  try {
    const item = JSON.parse(localStorage.getItem(TOKEN_KEY));
    if (!item || (item.expire != null && item.expire <= Date.now())) return null;
    return normalizeToken(item.value || item.token);
  } catch { return null; }
}
function setAuth() {
  $('authState').textContent = token ? '已登录' : '未登录';
  $('loginPanel').hidden = !!token; $('mainPanel').hidden = !token; $('logout').hidden = !token;
}
function logout() {
  token = null; localStorage.removeItem(TOKEN_KEY); listVersion++; detailVersion++;
  $('listBody').replaceChildren(); $('detailContent').hidden = true; $('detailDialog').close(); setAuth();
}
async function api(path) {
  const response = await fetch(API_BASE + path, { headers: { Accept:'application/json', Authorization:token || '' }, cache:'no-store' });
  if (response.status === 401 || response.status === 403) { logout(); throw new Error('登录已失效或当前账号没有管理员权限'); }
  const body = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(body.message || '查询失败，请稍后重试');
  return body;
}
function esc(value) { return String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function fmtBytes(value) {
  if (value == null || !Number.isFinite(Number(value))) return '—';
  let size = Number(value), unit = 0;
  const units = ['B','KB','MB','GB','TB'];
  while (Math.abs(size) >= 1024 && unit < units.length - 1) { size /= 1024; unit++; }
  return Number(size.toFixed(2)) + ' ' + units[unit];
}
function pagination(loading = false) {
  const pages = Math.max(1, Math.ceil(total / Number($('pageSize').value)));
  $('count').textContent = '共 ' + total + ' 条记录'; $('pageNumber').textContent = current + ' / ' + pages;
  $('prev').disabled = loading || current <= 1; $('next').disabled = loading || current >= pages;
}
async function loadList() {
  const version = ++listVersion;
  $('listError').hidden = true; $('listBody').innerHTML = '<tr><td colspan="11" class="empty">正在加载流量账本…</td></tr>'; pagination(true);
  const query = new URLSearchParams({ current, pageSize:$('pageSize').value, search:$('searchFilter').value.trim() });
  try {
    const result = await api('/traffic/list?' + query);
    if (version !== listVersion) return;
    if (!Array.isArray(result.data) || !Number.isFinite(result.total)) throw new Error('流量列表响应格式不正确');
    total = result.total;
    // 并发采样或删除导致页码越界时回到最后一页。
    const last = Math.max(1, Math.ceil(total / Number($('pageSize').value)));
    if (current > last) { current = last; return loadList(); }
    $('listBody').replaceChildren();
    if (!result.data.length) $('listBody').innerHTML = '<tr><td colspan="11" class="empty">暂无匹配的流量快照</td></tr>';
    result.data.forEach(row => {
      const tr = document.createElement('tr');
      tr.innerHTML = '<td class="email">' + esc(row.email || '用户已删除') + '<small class="muted">用户 #' + esc(row.xboard_user_id) + '</small></td>'
        + '<td>' + esc(row.external_id || '—') + '</td>'
        + ['quota','self_used','vox_used','vox_month_used','remaining','vox_limit'].map(key => '<td class="num">' + esc(row[key] || '—') + '</td>').join('')
        + '<td>' + esc(actions[row.action] || row.action || '—') + '</td><td>' + esc(row.sampled_at || '—') + '</td>';
      const cell = document.createElement('td'); cell.className = 'action-col';
      const button = document.createElement('button'); button.type = 'button'; button.className = 'detail-button'; button.textContent = '明细'; button.disabled = !row.email;
      button.addEventListener('click', () => openDetail(row)); cell.appendChild(button); tr.appendChild(cell); $('listBody').appendChild(tr);
    });
  } catch (error) {
    if (version !== listVersion) return;
    total = 0; $('listBody').innerHTML = '<tr><td colspan="11" class="empty">未能加载流量账本，请点击刷新重试。</td></tr>';
    $('listError').textContent = error.message; $('listError').hidden = false;
  } finally { if (version === listVersion) pagination(); }
}
function openDetail(row) {
  selectedUser = row.xboard_user_id; $('detailEmail').textContent = row.email; $('days').value = '30';
  $('detailDialog').showModal(); loadDetail();
}
function renderChart(points) {
  chartPoints = points;
  const present = points.filter(point => point.total_bytes != null);
  $('chartEmpty').hidden = present.length > 0; $('chart').toggleAttribute('hidden', !present.length);
  if (!present.length) { $('chart').replaceChildren(); return; }
  const max = Math.max(1, ...present.map(point => point.total_bytes)) * 1.15;
  // 按实际弹窗宽度重排坐标，避免移动端把文字随整张图缩小。
  const width = Math.max(280, Math.min(960, $('detailDialog').clientWidth - (innerWidth <= 700 ? 64 : 88)));
  $('chart').setAttribute('viewBox', '0 0 ' + width + ' 300');
  const x = index => 70 + (points.length <= 1 ? (width - 90) / 2 : index / (points.length - 1) * (width - 90));
  const y = value => 244 - value / max * 210;
  let svg = '<title>每日计费流量趋势</title>';
  for (let index = 0; index <= 4; index++) {
    const value = max * index / 4, yy = y(value);
    svg += '<line x1="70" y1="' + yy + '" x2="' + (width - 20) + '" y2="' + yy + '" stroke="#e2e7ee"/><text x="60" y="' + (yy + 4) + '" text-anchor="end">' + esc(fmtBytes(value)) + '</text>';
  }
  let path = '', connected = false;
  points.forEach((point, index) => {
    if (point.total_bytes == null) { connected = false; return; }
    path += (connected ? ' L ' : ' M ') + x(index) + ' ' + y(point.total_bytes); connected = true;
  });
  svg += '<path d="' + path + '" fill="none" stroke="#2563eb" stroke-width="2.5"/>';
  points.forEach((point, index) => {
    if (point.total_bytes == null) return;
    svg += '<circle cx="' + x(index) + '" cy="' + y(point.total_bytes) + '" r="3.5" fill="#fff" stroke="#2563eb" stroke-width="2"><title>' + esc(point.date + '：' + fmtBytes(point.total_bytes)) + '</title></circle>';
  });
  const labels = [...new Set(width > 500 ? [0, Math.floor((points.length - 1) / 2), points.length - 1] : [0, points.length - 1])];
  labels.forEach(index => { if (points[index]) svg += '<text x="' + x(index) + '" y="277" text-anchor="' + (index === 0 ? 'start' : index === points.length - 1 ? 'end' : 'middle') + '">' + esc(points[index].date) + '</text>'; });
  $('chart').innerHTML = svg;
}
function renderDetail(report) {
  const summary = report.summary;
  const remaining = summary.unlimited ? '不限流量' : !summary.available ? '待同步' : fmtBytes(summary.remaining_bytes);
  const metrics = [['套餐额度', summary.unlimited ? '不限流量' : fmtBytes(summary.quota_bytes)], ['当前账期已用', summary.available ? fmtBytes(summary.total_used_bytes) : '待同步'], ['剩余流量', remaining], ['查询期间已记录', report.period_total.record_count ? fmtBytes(report.period_total.total_bytes) : '暂无记录']];
  $('summary').innerHTML = metrics.map(([key,value]) => '<div class="metric"><span class="muted">' + key + '</span><strong>' + esc(value) + '</strong></div>').join('');
  const notes = [];
  if (!summary.available) notes.push('当前账期待同步');
  if (summary.accuracy === 'estimated') notes.push('部分用量暂按估算值统计，后续可能调整');
  if (summary.status === 'delayed') notes.push('流量统计更新延迟，当前显示最近有效数据');
  $('summaryNote').textContent = notes.join('；');
  $('updated').textContent = summary.updated_at ? '统计更新时间：' + new Date(summary.updated_at).toLocaleString('zh-CN') : '';
  renderChart(report.trend);
  $('recordsBody').innerHTML = report.records.length ? report.records.map(row => '<tr><td>' + esc(row.date) + '</td>' + ['u','d','total_bytes'].map(key => '<td class="num">' + fmtBytes(row[key]) + '</td>').join('') + '</tr>').join('') : '<tr><td colspan="4" class="empty">所选期间暂无已记录流量。</td></tr>';
}
async function loadDetail() {
  const version = ++detailVersion;
  $('detailContent').hidden = true; $('detailStatus').hidden = false; $('detailStatus').className = 'status'; $('detailStatus').textContent = '正在加载流量明细…';
  try {
    const result = await api('/traffic/users/' + selectedUser + '?days=' + $('days').value);
    if (version !== detailVersion) return;
    const report = result.data?.traffic;
    if (!report?.summary || !report.period_total || !Array.isArray(report.records) || !Array.isArray(report.trend)) throw new Error('流量明细响应格式不正确');
    $('detailEmail').textContent = result.data.user.email; renderDetail(report); $('detailContent').hidden = false; $('detailStatus').hidden = true;
  } catch (error) {
    if (version !== detailVersion) return;
    $('detailStatus').className = 'status error'; $('detailStatus').textContent = error.message + '；可点击“刷新明细”重试。';
  }
}
$('filterForm').addEventListener('submit', event => { event.preventDefault(); current = 1; loadList(); });
$('reset').addEventListener('click', () => { $('searchFilter').value = ''; current = 1; loadList(); });
$('refresh').addEventListener('click', loadList);
$('pageSize').addEventListener('change', () => { current = 1; loadList(); });
$('prev').addEventListener('click', () => { current--; loadList(); });
$('next').addEventListener('click', () => { current++; loadList(); });
$('days').addEventListener('change', loadDetail); $('refreshDetail').addEventListener('click', loadDetail);
$('closeDetail').addEventListener('click', () => $('detailDialog').close());
$('detailDialog').addEventListener('close', () => { detailVersion++; $('detailContent').hidden = true; });
window.addEventListener('resize', () => { if ($('detailDialog').open && !$('detailContent').hidden) renderChart(chartPoints); });
$('logout').addEventListener('click', logout);
$('loginForm').addEventListener('submit', async event => {
  event.preventDefault(); const button = event.submitter; button.disabled = true; $('loginError').textContent = '';
  try {
    const response = await fetch(LOGIN_URL, { method:'POST', headers:{'Content-Type':'application/json', Accept:'application/json'}, body:JSON.stringify({email:$('loginEmail').value.trim(), password:$('loginPassword').value}) });
    const result = await response.json();
    if (!response.ok) throw new Error(result.message || '登录失败');
    token = normalizeToken(result.data?.auth_data || result.data?.token || result.auth_data || result.token);
    if (!token) throw new Error('登录响应缺少凭据');
    localStorage.setItem(TOKEN_KEY, JSON.stringify({value:token, time:Date.now(), expire:null})); $('loginPassword').value = ''; setAuth(); loadList();
  } catch (error) { $('loginError').textContent = error.message; } finally { button.disabled = false; }
});
setAuth(); if (token) loadList();
</script>
</body>
</html>

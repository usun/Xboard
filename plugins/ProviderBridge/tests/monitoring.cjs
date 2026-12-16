// 使用实际模板中的渲染函数检查新增监控字段和转义，不启动浏览器或请求业务接口。
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const template = fs.readFileSync(path.join(__dirname, '../resources/views/monitoring.blade.php'), 'utf8');
const start = template.indexOf('function fmtBytes(');
const end = template.indexOf('/* ---------- 加载 ---------- */', start);
assert.ok(start >= 0 && end > start, '未找到监控渲染函数');
const children = [];
const box = { innerHTML: '', appendChild: element => children.push(element) };
const sections = { billing:box, accountMode:{innerHTML:''}, billingDetails:{innerHTML:''} };
const context = vm.createContext({
  $: id => sections[id],
  document: { createElement: () => ({}) },
});
vm.runInContext(template.slice(start, end), context);
context.fixture = {
  level: 'ok', api_version: '1.8.0', api_version_checked_at: '2026-11-29T00:00:00Z',
  billing_interval: 'continuous', charged_through: '2026-11-29T00:00:00Z',
  can_activate: false, demo: true, trial: { devices_per_user: 2, used_bytes: 100 },
};
vm.runInContext('renderBilling(fixture)', context);
let html = children.map(item => item.innerHTML).join('\n') + sections.accountMode.innerHTML + sections.billingDetails.innerHTML;
for (const text of ['1.8.0', '连续计费', '已扣费至', '受限', '演示额度与用量', 'devices_per_user']) {
  assert.ok(html.includes(text), '缺少监控字段：' + text);
}
children.length = 0;
context.fixture = {
  api_version: '<img src=x onerror=alert(1)>', currency: '<svg onload=alert(1)>',
  charged_through: '<script>恶意内容</script>', billing_mode: '<iframe>',
  trial: { '<img src=x>': 2 },
};
vm.runInContext('renderBilling(fixture)', context);
html = children.map(item => item.innerHTML).join('\n') + sections.accountMode.innerHTML + sections.billingDetails.innerHTML;
assert.ok(!/<(?:img|svg|script|iframe)\b/i.test(html), '上游字段未正确转义');
assert.ok(html.includes('&lt;img'), '转义后的内容应保留显示');
for (const [demo, expected] of [[true,'演示模式'], [false,'正式模式'], [null,'模式待确认']]) {
  context.fixture = {demo, trial:{traffic:{used_bytes:0, limit_bytes:1073741824}}, can_activate:false};
  vm.runInContext('renderBilling(fixture)', context);
  assert.ok(sections.accountMode.innerHTML.includes(expected), '账户模式应明确显示');
  assert.ok(sections.accountMode.innerHTML.includes('1.00 GB'), '演示字节额度应格式化');
  assert.ok(!sections.accountMode.innerHTML.includes('<pre'), '额度不再展示为 JSON');
}
console.log('通过：监控字段展示与上游内容转义验证');

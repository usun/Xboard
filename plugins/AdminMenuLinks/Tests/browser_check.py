"""通过真实后台和模拟 API 检查菜单；不使用真实账号，不执行业务写入。"""

import json
import os
import subprocess
from pathlib import Path
from urllib.parse import urlparse

from playwright.sync_api import sync_playwright, expect


ROOT = Path(__file__).resolve().parents[3]
BASE = os.environ.get('XBOARD_TEST_URL', 'http://localhost:7001').rstrip('/')
channel = os.environ.get('PLAYWRIGHT_CHANNEL', 'msedge')
php = '''require "/www/vendor/autoload.php";
$app = require "/www/bootstrap/app.php";
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
echo trim((string) admin_setting("secure_path", admin_setting("frontend_admin_path", hash("crc32b", config("app.key")))), "/");'''
admin_path = subprocess.check_output(
    ['docker', 'compose', 'exec', '-T', 'xboard', 'php', '-r', php],
    cwd=ROOT, encoding='utf-8'
).strip()
ADMIN = BASE + '/' + admin_path
provider = json.loads((ROOT / 'plugins/ProviderBridge/config.json').read_text(encoding='utf-8'))
provider.update(is_installed=True, is_enabled=True)
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError('检查失败：' + message)
    checks += 1


def mock_api(route):
    pathname = urlparse(route.request.url).path
    if pathname.endswith('/plugin/getPlugins'):
        data = [provider]
    elif pathname.endswith('/user/info'):
        data = {'email': 'menu-test@example.test', 'is_admin': True, 'avatar_url': None}
    elif pathname.endswith('/mapping/bootstrap'):
        data = {'plans': [{'id': 1, 'name': '验证套餐', 'group_id': None}], 'groups': [], 'locations': [], 'mappings': {}}
    elif pathname.endswith('/admin/billing'):
        data = {'level': 'ok', 'available_cents': 10000, 'currency': 'USD'}
    elif pathname.endswith(('/admin/traffic', '/admin/webhooks')):
        data = {'items': []}
    elif pathname.endswith('/list'):
        route.fulfill(json={'data': [], 'total': 0})
        return
    else:
        data = {}
    route.fulfill(json={'data': data})


with sync_playwright() as p:
    browser = p.chromium.launch(headless=True, **({'channel': channel} if channel else {}))
    try:
        context = browser.new_context(viewport={'width': 1440, 'height': 1000})
        context.add_init_script('''localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({
            value: 'Bearer menu-test-token', time: Date.now(), expire: null
        })); localStorage.setItem('i18nextLng', 'zh-CN');''')
        context.route('**/api/**', mock_api)
        page = context.new_page()
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.goto(ADMIN + '#/plugins/provider_bridge/webhooks')
        page.wait_for_load_state('networkidle')
        check(page.locator('#plugin-admin-menu-links').count() == 1, '实际管理端已注入适配层')
        mapping = page.get_by_role('link', name='套餐映射（一站式）', exact=False)
        monitoring = page.get_by_role('link', name='运营监控', exact=False)
        expect(mapping).to_be_visible()
        expect(mapping).to_have_attribute('href', BASE + '/admin/plugin/provider-bridge/mapping')
        expect(mapping).to_have_attribute('target', '_blank')
        check('noopener' in mapping.get_attribute('rel').split(), '新标签页禁止访问来源窗口')
        with page.expect_popup() as opened:
            mapping.click()
        popup = opened.value
        popup.wait_for_load_state('networkidle')
        check(urlparse(popup.url).path == '/admin/plugin/provider-bridge/mapping', '侧边栏打开真实套餐映射页')
        expect(popup.locator('#authState')).to_have_text('已登录')
        expect(popup.locator('#plan')).to_contain_text('验证套餐')
        popup.locator('#plan').select_option('1')
        expect(popup.locator('#nodeGroup')).to_have_attribute('readonly', '')
        expect(popup.locator('#nodeGroup')).to_have_value('未设置')
        check(popup.evaluate('window.opener === null'), '新页面没有来源窗口引用')
        popup.close()
        with page.expect_popup() as opened:
            monitoring.click()
        popup = opened.value
        popup.wait_for_load_state('networkidle')
        check(urlparse(popup.url).path == '/admin/plugin/provider-bridge/monitoring', '侧边栏打开真实运营监控页')
        expect(popup.locator('#authState')).to_have_text('已登录')
        expect(popup.get_by_role('heading', name='上游余额与成本')).to_be_visible()
        check(popup.locator('#trafficBody, #webhooksBody').count() == 0, '运营监控已移除流量账本与 Webhook 模块')
        for width in [1440, 390]:
            popup.set_viewport_size({'width': width, 'height': 1000})
            for demo, title in [(True, '演示模式'), (False, '正式模式'), (None, '模式待确认')]:
                popup.evaluate('''data => renderBilling(data)''', {
                    'demo': demo, 'level': 'ok', 'available_cents': 1490, 'balance_cents': 1490,
                    'daily_cost_cents': 50, 'days_left': 29, 'active_accounts': 2,
                    'billing_mode': 'credit', 'billing_interval': 'continuous', 'can_activate': True,
                    'trial': {'devices_per_user': 2, 'traffic': {'used_bytes': 0, 'limit_bytes': 100000000000}} if demo else {},
                })
                expect(popup.locator('#accountMode')).to_contain_text(title)
                check(popup.evaluate('document.documentElement.scrollWidth <= innerWidth'), '账户模式模块在 ' + str(width) + 'px 无横向溢出')
                output = Path(os.environ.get('TEMP', '.')) / 'opencode' / 'monitoring'
                output.mkdir(parents=True, exist_ok=True)
                popup.screenshot(path=str(output / (str(width) + '-' + str(demo) + '.png')), full_page=True)
        popup.evaluate("renderBillingError(new Error('模拟查询失败'))")
        expect(popup.locator('#accountMode')).to_contain_text('暂不可用')
        expect(popup.locator('#billingDetails')).to_contain_text('暂不可用')
        popup.close()

        traffic = page.get_by_role('link', name='流量监控', exact=False)
        with page.expect_popup() as opened:
            traffic.click()
        popup = opened.value
        popup.wait_for_load_state('networkidle')
        check(urlparse(popup.url).path == '/admin/plugin/provider-bridge/traffic', '流量监控菜单打开邮箱查询和明细页面')
        expect(popup.get_by_label('邮箱 / external_id')).to_be_visible()
        popup.close()

        # 已删除的重复入口不再出现，保留的表格继续使用管理端 SPA 内部路由。
        check(page.locator('nav a').filter(has_text='套餐资源映射').count() == 0, '套餐资源映射表格菜单已删除')
        check(page.locator('nav a').filter(has_text='上游余额').count() == 0, '上游余额表格菜单已删除')
        table = page.locator('nav a').filter(has_text='Webhook 日志').first
        check('/plugins/provider_bridge/webhooks' in table.get_attribute('href'), '保留表格链接未被改写')
        table.click()
        page.wait_for_load_state('networkidle')
        check('/plugins/provider_bridge/webhooks' in page.url, '保留表格内部路由正常')
        check(not errors, '管理端没有脚本运行错误：' + '; '.join(errors))

        legacy = context.new_page()
        legacy.goto(ADMIN + '#/plugins/provider_bridge/traffic')
        legacy.wait_for_url(BASE + '/admin/plugin/provider-bridge/traffic')
        expect(legacy.get_by_label('邮箱 / external_id')).to_be_visible()
        check(True, '直接访问旧流量表格地址自动进入支持明细的新页面')
        legacy.close()
        page.evaluate("location.hash = '/plugins/provider_bridge/traffic'")
        page.wait_for_url(BASE + '/admin/plugin/provider-bridge/traffic')
        expect(page.get_by_label('邮箱 / external_id')).to_be_visible()
        check(True, '管理端内部切换旧流量路由也进入新页面')

        # 独立测试路由适配、异步菜单和原生浏览器点击。
        fixture = context.new_page()
        context.route('**/__menu_links_fixture', lambda route: route.fulfill(content_type='text/html', body='<!doctype html><html><body></body></html>'))
        fixture.goto(BASE + '/__menu_links_fixture')
        fixture.evaluate('''() => {
            const config = document.createElement('script');
            config.id = 'plugin-admin-menu-links'; config.type = 'application/json';
            config.textContent = JSON.stringify([
                { route: '/plugins/example/custom', url: '/custom-page', target: '_blank' },
                { route: '/plugins/example/current', url: '/current-page', target: '_self' },
                { route: '/plugins/example/invalid', url: 'javascript:alert(1)' }
            ]);
            document.body.appendChild(config);
            document.body.insertAdjacentHTML('beforeend', '<a id="ordinary" href="#/plugins/example/table">普通表格</a>');
            window.spaClicks = 0;
            document.body.addEventListener('click', event => { window.spaClicks++; event.preventDefault(); });
        }''')
        fixture.add_script_tag(url=BASE + '/plugin/admin-menu-links/menu-links.js')
        fixture.evaluate('''() => {
            document.body.insertAdjacentHTML('beforeend', '<a id="async" href="#/plugins/example/custom"><span>异步菜单</span></a><a id="current" href="/plugins/example/current">当前标签页</a><a id="invalid" href="#/plugins/example/invalid">无效配置</a>');
        }''')
        expect(fixture.locator('#async')).to_have_attribute('href', BASE + '/custom-page')
        check(fixture.locator('#ordinary').get_attribute('href') == '#/plugins/example/table', '普通菜单保持原地址')
        check(fixture.locator('#invalid').get_attribute('href') == '#/plugins/example/invalid', '危险协议保持原有回退页面')
        check(fixture.locator('#current').get_attribute('target') == '_self', '支持当前标签页')
        fixture.locator('#ordinary').click()
        check(fixture.evaluate('window.spaClicks') == 1, '普通菜单点击继续交给 SPA')
        with fixture.expect_popup() as opened:
            fixture.locator('#async span').click()
        opened.value.close()
        check(fixture.evaluate('window.spaClicks') == 1, '独立菜单点击不触发 SPA 路由')
        with fixture.expect_popup() as opened:
            fixture.locator('#async').focus()
            fixture.locator('#async').press('Enter')
        opened.value.close()
        check(fixture.evaluate('window.spaClicks') == 1, '键盘回车使用原生链接打开方式')
        with context.expect_page() as opened:
            fixture.locator('#async').click(button='middle')
        opened.value.close()
        check(fixture.evaluate('window.spaClicks') == 1, '鼠标中键打开新标签页')
        fixture.evaluate('document.querySelector("#async").setAttribute("href", "#/plugins/example/table")')
        expect(fixture.locator('#async')).to_have_attribute('href', '#/plugins/example/table')
        expect(fixture.locator('#async')).not_to_have_attribute('target', '_blank')
        check(fixture.locator('#async').get_attribute('rel') is None, '复用节点时撤销适配层添加的 rel')
        fixture.locator('#async').click()
        check(fixture.evaluate('window.spaClicks') == 2, 'React 复用链接节点时不会误拦截普通菜单')
        fixture.locator('#current').click()
        fixture.wait_for_url(BASE + '/current-page')
        check(urlparse(fixture.url).path == '/current-page', '当前标签页使用浏览器原生跳转')
        context.close()
    finally:
        browser.close()

print('全部通过，共 ' + str(checks) + ' 项浏览器检查；API 使用模拟数据，未执行业务写入。')

"""使用真实管理页面和隔离响应检查邮箱查询与明细，不写入业务数据。"""
import copy
import os
from pathlib import Path
from urllib.parse import parse_qs, urlparse
from playwright.sync_api import sync_playwright, expect

BASE = os.environ.get('XBOARD_TEST_URL', 'http://127.0.0.1:7001')
OUTPUT = Path(os.environ.get('TEMP', '.')) / 'opencode' / 'admin-traffic-browser'
OUTPUT.mkdir(parents=True, exist_ok=True)
ROW = {'id': 10, 'xboard_user_id': 1, 'email': 'alice@example.test', 'external_id': 'account-alice-001', 'quota': '10.00 GB',
       'self_used': '0.3 GB', 'vox_used': '0.7 GB', 'vox_month_used': '0.9 GB',
       'remaining': '9 GB', 'vox_limit': '8.5 GB', 'action': 'noop', 'sampled_at': '2026-12-06 12:00:00'}
SUMMARY = {'quota_bytes': 10000, 'unlimited': False, 'total_used_bytes': 1300,
           'remaining_bytes': 8700, 'available': True, 'accuracy': 'standard',
           'status': 'success', 'updated_at': '2026-12-06T12:00:00+08:00'}


def run_case(browser, width):
    context = browser.new_context(viewport={'width': width, 'height': 1000}, locale='zh-CN')
    context.add_init_script("localStorage.setItem('XBOARD_ACCESS_TOKEN', JSON.stringify({value:'Bearer admin-fixture',time:Date.now(),expire:null}));")
    page = context.new_page()
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    state = {'mode': 'normal', 'queries': [], 'detail_queries': [], 'summary': copy.deepcopy(SUMMARY)}

    def api(route):
        url = urlparse(route.request.url)
        query = parse_qs(url.query)
        assert route.request.headers.get('authorization') == 'Bearer admin-fixture'
        if state['mode'] == 'forbidden':
            route.fulfill(status=403, json={'message': '无管理员权限'})
        elif url.path.endswith('/traffic/list'):
            state['queries'].append(query)
            if state['mode'] == 'list_error':
                route.fulfill(status=500, json={'message': '模拟列表失败'})
                return
            row = dict(ROW)
            current = int(query.get('current', ['1'])[0])
            email = query.get('search', [''])[0]
            if email == 'missing@':
                route.fulfill(json={'data': [], 'total': 0})
                return
            if current > 1:
                row.update(id=11, xboard_user_id=2, email='bob@example.test')
            if email == 'deleted@':
                row.update(xboard_user_id=99, email=None)
            route.fulfill(json={'data': [row], 'total': 1 if email else 21})
        elif '/traffic/users/' in url.path:
            state['detail_queries'].append((url.path, query))
            if state['mode'] == 'detail_error':
                route.fulfill(status=500, json={'message': '模拟明细失败'})
                return
            empty = state['mode'] == 'empty'
            row = dict(ROW)
            if url.path.endswith('/2'):
                row.update(xboard_user_id=2, email='bob@example.test')
            route.fulfill(json={'data': {'user': {'id': row['xboard_user_id'], 'email': row['email']}, 'traffic': {
                'summary': state['summary'], 'period_total': {'record_count': 0 if empty else 1, 'total_bytes': 1300},
                'records': [] if empty else [{'date': '2026-12-05', 'u': 300, 'd': 1000, 'total_bytes': 1300}],
                'trend': [{'date': '2026-12-03', 'total_bytes': 0}, {'date': '2026-12-04', 'total_bytes': None}, {'date': '2026-12-05', 'total_bytes': None if empty else 1300}] if not empty else [],
            }}})
        else:
            raise AssertionError('页面请求了未声明接口：' + url.path)

    context.route('**/api/**', api)
    page.goto(BASE + '/admin/plugin/provider-bridge/traffic')
    page.wait_for_load_state('networkidle')
    expect(page.locator('#listBody')).to_contain_text('alice@example.test')
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), '列表页面整体横向溢出'
    page.screenshot(path=str(OUTPUT / f'list-{width}.png'), full_page=True)
    expect(page.get_by_role('columnheader', name='external_id', exact=True)).to_be_visible()
    expect(page.locator('#listBody')).to_contain_text('account-alice-001')
    page.get_by_label('邮箱 / external_id').fill('alice@')
    page.get_by_role('button', name='查询', exact=True).click()
    expect(page.locator('#count')).to_have_text('共 1 条记录')
    assert state['queries'][-1]['search'] == ['alice@']
    page.get_by_label('邮箱 / external_id').fill('account-alice')
    with page.expect_response(lambda response: '/traffic/list?' in response.url):
        page.get_by_role('button', name='查询', exact=True).click()
    expect(page.locator('#listBody')).to_contain_text('account-alice-001')
    assert state['queries'][-1]['search'] == ['account-alice']
    page.get_by_role('button', name='明细', exact=True).click()
    expect(page.locator('#detailContent')).to_be_visible()
    expect(page.locator('#detailEmail')).to_have_text('alice@example.test')
    expect(page.locator('#summary')).to_contain_text('8.5 KB')
    expect(page.locator('#recordsBody')).to_contain_text('1.27 KB')
    assert page.locator('#chart path').get_attribute('d').count('M') == 2, '缺失日期不得连线或补零'
    assert page.locator('#chart circle').count() == 2, '零用量应保留数据点'
    page.screenshot(path=str(OUTPUT / f'detail-{width}.png'), full_page=True)
    with page.expect_response(lambda response: '/traffic/users/1?days=90' in response.url):
        page.get_by_label('查询范围').select_option('90')
    expect(page.locator('#detailContent')).to_be_visible()
    assert state['detail_queries'][-1][1] == {'days': ['90']}
    state['mode'] = 'detail_error'
    page.get_by_role('button', name='刷新明细').click()
    expect(page.locator('#detailStatus')).to_contain_text('模拟明细失败')
    expect(page.locator('#detailContent')).to_be_hidden()
    state['mode'] = 'normal'
    state['summary'].update(status='delayed', accuracy='estimated')
    page.get_by_role('button', name='刷新明细').click()
    expect(page.locator('#summaryNote')).to_contain_text('估算')
    expect(page.locator('#summaryNote')).to_contain_text('更新延迟')
    state['mode'] = 'empty'
    page.get_by_role('button', name='刷新明细').click()
    expect(page.locator('#chartEmpty')).to_be_visible()
    expect(page.locator('#chart')).to_be_hidden()
    state['mode'] = 'normal'
    state['summary'].update(available=False, total_used_bytes=None, remaining_bytes=None, status='pending')
    page.get_by_role('button', name='刷新明细').click()
    expect(page.locator('#summary')).to_contain_text('待同步')
    page.get_by_role('button', name='关闭明细').click()
    expect(page.locator('#detailDialog')).not_to_be_visible()
    page.get_by_role('button', name='重置', exact=True).click()
    expect(page.locator('#count')).to_have_text('共 21 条记录')
    page.get_by_role('button', name='下一页').click()
    expect(page.locator('#listBody')).to_contain_text('bob@example.test')
    page.get_by_role('button', name='明细', exact=True).click()
    expect(page.locator('#detailEmail')).to_have_text('bob@example.test')
    assert state['detail_queries'][-1][0].endswith('/2'), '明细应请求当前行用户'
    page.get_by_role('button', name='关闭明细').click()
    page.get_by_label('邮箱 / external_id').fill('missing@')
    page.get_by_role('button', name='查询', exact=True).click()
    expect(page.locator('#listBody')).to_contain_text('暂无匹配')
    assert state['queries'][-1]['current'] == ['1'], '筛选应重置到第一页'
    page.get_by_label('邮箱 / external_id').fill('deleted@')
    page.get_by_role('button', name='查询', exact=True).click()
    expect(page.locator('#listBody')).to_contain_text('用户已删除')
    expect(page.get_by_role('button', name='明细', exact=True)).to_be_disabled()
    state['mode'] = 'list_error'
    page.get_by_role('button', name='刷新', exact=True).click()
    expect(page.locator('#listError')).to_contain_text('模拟列表失败')
    assert page.get_by_role('button', name='明细', exact=True).count() == 0
    state['mode'] = 'normal'
    page.get_by_role('button', name='重置', exact=True).click()
    expect(page.locator('#listBody')).to_contain_text('alice@example.test')
    state['mode'] = 'forbidden'
    page.get_by_role('button', name='刷新', exact=True).click()
    expect(page.locator('#loginPanel')).to_be_visible()
    expect(page.locator('#mainPanel')).to_be_hidden()
    assert not page.evaluate("localStorage.getItem('XBOARD_ACCESS_TOKEN')")
    assert not errors, errors
    context.close()
    print(f'通过：{width}px 邮箱查询、分页、逐行明细、范围筛选、缺失与零值、估算待同步、空态、错误重试及认证失效')


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(headless=True, channel=os.environ.get('PLAYWRIGHT_CHANNEL', 'chrome'))
    try:
        for width in [1440, 390]:
            run_case(browser, width)
    finally:
        browser.close()

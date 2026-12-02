# ProviderBridge

集成 Vox Partner API，让 Xboard 套餐同时交付「自有节点 + Vox 上游节点」，并统一核算共享流量额度。

## 👉 打开套餐资源映射

**点击进入：[套餐资源映射（一站式）](/admin/plugin/provider-bridge/mapping)**

> 套餐下拉 + Vox 地区多选 + 自建节点组选择，与 Xboard 管理端共享登录态，无需二次登录。

## 快速开始

1. 在「插件管理」填写并保存插件配置（Vox API Base URL 等）。
2. 运行 `php artisan provider-bridge:test-connection`，确认 API Key 可用。
3. 运行 `php artisan provider-bridge:sync-locations` 同步 Vox 地区。
4. 配置套餐映射（两种方式任选）：
   - **一站式页面（推荐）**：[套餐资源映射](/admin/plugin/provider-bridge/mapping)
   - 命令行：`php artisan provider-bridge:mapping <plan_id> --locations=hk,jp-tokyo --protocols=vless,wireguard`
5. 用户订阅链接自动追加 Vox 节点（VLESS）；WireGuard / AmneziaWG 走独立接口。

## 页面入口

安装并启用插件后，管理端侧边栏的「插件」菜单会渲染以下入口（由 `config.json` 的 `admin_menus` + `admin_crud` 声明）：

- 套餐资源映射（表格版）
- 上游余额（只读表格，实时查询 Vox /billing）
- 流量监控（共享流量账本，只读表格）
- Webhook 日志（事件去重与处理状态，只读表格）

安装并启用「插件菜单跳转」（`admin_menu_links`）后，侧边栏还会提供两个新标签页入口（由 `admin_menus` 的 `url` + `target` 声明）：

- 套餐映射（一站式）
- 运营监控

对应的独立页面与管理端同源共享登录态：

- 套餐资源映射（一站式，套餐下拉 + Vox 地区多选）：`/admin/plugin/provider-bridge/mapping`
- 运营监控（余额卡片 + 流量账本 + Webhook 日志）：`/admin/plugin/provider-bridge/monitoring`

## 常用命令

| 命令 | 说明 |
|---|---|
| `provider-bridge:test-connection` | 验证 Vox API Key 与连通性 |
| `provider-bridge:sync-locations` | 同步 Vox 地区列表 |
| `provider-bridge:mapping` | 命令行维护套餐映射 |
| `provider-bridge:bindings` | 查看用户绑定 |
| `provider-bridge:sync-traffic` | 采样流量并核算共享额度 |
| `provider-bridge:reconcile-entitlements` | 按权益 + 剩余额度修正上游用户 |
| `provider-bridge:check-billing` | 查询上游余额与成本 |
| `provider-bridge:set-webhook-secret` | 设置 Webhook 验签密钥 |

## 说明

- 自建节点由 Xboard 套餐的「权限组」决定；一站式页面里选的自建节点组会写入套餐权限组（下单时生效）。
- Vox 地区/协议为套餐级白名单（≤10 个地区），用户订阅时自动注入。
- 共享额度：`剩余 = 套餐流量 − 自有节点用量 − Vox 账期内用量`，余量不足自动暂停 Vox 绑定。

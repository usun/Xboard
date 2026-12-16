# 插件菜单跳转

为当前 Xboard 管理端的 `admin_menus` 增加通用的独立页面跳转能力。通过插件加载器和管理端入口中间件接入，适用于本项目只有预构建管理端资源的 Compose 部署。

## 启用

在 Xboard「插件管理」安装并启用「插件菜单跳转」。需要菜单跳转的业务插件也必须安装并启用。刷新管理后台后生效。

## 菜单声明

在业务插件的 `config.json` 中声明：

```json
{
  "admin_menus": [
    {
      "id": "custom-page",
      "title": "自定义管理页面",
      "path": "custom-page",
      "icon": "settings",
      "url": "/admin/plugin/example/custom-page",
      "target": "_blank"
    }
  ]
}
```

- `id`、`title`、`path` 等字段继续由管理端原生菜单逻辑处理；`path` 应在同一插件内唯一，不能省略。
- `url`：独立页面的站内绝对路径，或完整的 HTTP / HTTPS 地址。不支持相对路径、协议相对地址、脚本和其他协议。
- `target`：`_self` 在当前标签页打开（默认），`_blank` 在新标签页打开。
- 未声明 `url`、地址无效、插件未安装或未启用时，保留原有行为。原生 CRUD 页面继续使用 `admin_crud`。
- 页面及接口由业务插件负责提供；菜单链接本身不授予权限。独立页复用登录态时必须与管理端同源；外部网站不会自动获得登录凭据。

## 工作方式与维护

插件只在当前管理端入口注入菜单地址白名单及静态脚本。脚本根据原有内部路由识别链接，适配异步侧边栏、Hash 路由和普通路由，并通过浏览器原生链接打开目标页面。新标签页添加 `noopener noreferrer`，不会把 Token 放进 URL。

本插件是当前管理端的兼容适配层，`url` / `target` 是本项目新增的约定，并非上游已经实现的原生字段。当前无需修改 Xboard 核心文件或压缩后的管理端 JavaScript。升级上游管理端后，应回归检查侧边栏链接结构与跳转；若上游未来原生支持相同功能，可停用本插件。

菜单配置变化后刷新管理后台。支持插件未启用时，带 `url` 的菜单会回退到上游通用占位页面。

## 验证

在仓库根目录运行后端检查：

```bash
docker compose exec -T xboard php plugins/AdminMenuLinks/Tests/check.php
```

已启用本插件及 ProviderBridge 后，可用安装了 Playwright 的 Python 环境运行浏览器检查：

```bash
python plugins/AdminMenuLinks/Tests/browser_check.py
```

浏览器检查默认使用本机 Edge 的无头模式；可通过环境变量 `PLAYWRIGHT_CHANNEL` 更换已安装的浏览器通道（设为空则使用 Playwright Chromium），通过 `XBOARD_TEST_URL` 更换本地访问地址。测试覆盖实际侧边栏、新标签页、共享登录态、原有表格菜单、异步菜单、当前页跳转与不安全地址回退；API 使用模拟数据，不会操作真实用户或套餐。

ProviderBridge 的流量监控菜单也使用独立页面跳转，提供邮箱查询和逐行明细；Webhook 日志仍使用管理端内部表格路由。浏览器检查同时验证这两种入口。

同源独立菜单可显式设置 `redirect: true`，使旧 SPA 地址在首次访问、刷新或内部导航时自动迁移到独立页。流量监控已启用该选项，避免旧书签仍打开没有明细操作的兼容表格。

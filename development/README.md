# 插件与 EZ-Theme 开发说明

更新日期：2026-12-03。需求与架构以 [PROJECT_SPEC.md](../PROJECT_SPEC.md) 为准，
阶段任务见 [plan.md](../plan.md)。

## 1. 当前开发方式

| 部分 | 维护内容 |
|---|---|
| Xboard 后端 | 使用固定发行镜像，只读核查核心接口，不定制或挂载整套核心源码 |
| 原生管理端 | 保留发行资源，通过 ProviderBridge 菜单、CRUD 和插件页面扩展 |
| ProviderBridge | 在 `../plugins/ProviderBridge/` 开发 PHP、迁移、路由、任务及插件页面 |
| EZ-Theme 用户端 | 在同级 `../../EZ-Theme/` 仓库开发组件、请求封装与交付产物 |

原生账户、订单、支付、到期时间和自建节点由 Xboard 维护。插件保存供应商绑定、
资源映射及账本，复用 Xboard 身份、数据库、Redis 和队列。扩展点不足时按主规范
第 2.5 节记录缺口，不通过修改核心或原生管理端打包文件绕过。

## 2. 现有环境与验证范围

- 现有本地后端为 `http://127.0.0.1:7001`；根目录 Compose 当前仍使用 `latest`，
  固定实际运行镜像 digest 属于待完成项。部署仓库 HEAD 不能代替镜像版本。
- 用户端开发服务为 `http://127.0.0.1:8080`，生产产物预览为 `http://127.0.0.1:8081`。
  两者通过同源 `/api/v1` 代理到后端，不把 Vox Partner API 密钥交给浏览器。
- EZ-Theme 已通过依赖安装、锁文件重装、两次一致生产构建、首页/登录页浏览器加载
  和公共 API 代理检查；98 个构建文件路径和 SHA-256 一致。
- 登录后业务、支付、统一额度的双侧限制、客户端实际连接及 Vox 授权尚未验收。
  用户端依赖审计风险和构建告警见 [EZ-Theme 开发说明](../../EZ-Theme/README.development.md)。

`7001` 连接现有业务环境。订单、撤权、迁移回滚和数据重置等测试应使用独立测试
数据库及 Mock；如需新建隔离环境，使用发行镜像加插件挂载并隔离数据库、队列、
数据卷与凭证。本次没有创建 `7002` 环境，也没有进行业务数据清理。

## 3. 日常开发入口

用户端统一资源展示以 [主规范的用户端开发公约](../PROJECT_SPEC.md#22-开发方式与不定制核心源码的原因) 为准：用户只感知平台套餐、节点和流量，不显示供应商／自建来源标签、来源筛选或来源用量；管理端与内部账本继续区分来源。流量延迟、估算、待同步和错误用通用文案如实提示，不能因隐藏来源而漏算流量或清零历史。

用户端的安装、启动、配置覆盖和构建命令统一维护在
[EZ-Theme README.development.md](../../EZ-Theme/README.development.md)，
不要在 Xboard 部署仓库根目录执行用户端构建。

容器构建则通过根目录 [compose.frontend.yaml](../compose.frontend.yaml) 调用同级
EZ-Theme 的 Dockerfile，将 `ez-theme` 加入现有 Compose 项目。默认静态入口为
`127.0.0.1:8082`，由它转发 API、管理端、订阅和其他后端请求到 `xboard:7001`。
本地命令须同时包含现有 `compose.override.yaml`；构建、生产接入、更新和回滚说明见
[用户端 Docker Compose 说明](../../EZ-Theme/README.development.md#10-docker-compose-构建与统一管理)。

插件修改在 `plugins/ProviderBridge/` 进行。当前 Compose 将宿主 `plugins/` 挂载到
容器 `/www/plugins`，ProviderBridge 对应 `/www/plugins/ProviderBridge/`。
仅在目标开发环境内按需重载长驻进程，不能把宿主文件已修改
视为运行代码已更新；插件迁移和升级遵循目标版本的插件加载器约定。

从 Xboard 仓库根目录进行只读运行核查：

```powershell
docker compose config --services
docker compose images xboard
docker compose exec -T xboard php artisan list
docker compose exec -T xboard php artisan route:list --path=provider-bridge
```

先确认目标版本实际提供哪些命令和扩展能力，再执行进一步检查。镜像升级后重新
验证 Hook、身份、路由、迁移和管理菜单兼容性；插件代码存在不等于业务已通过验收。

## 4. 本次清理与保留资料

已移除旧的 `compose.baseline.yaml`、`.env.baseline.example`、源码基线操作步骤，
以及根目录仅针对旧 `development/source/` 和 `.env.baseline` 的忽略文件。
旧方案未创建源码工作树或对应容器，因此本次只清理仓库文件，不删除容器或数据卷。

保留 [FRONTEND_SOURCE_AUDIT.md](FRONTEND_SOURCE_AUDIT.md)，用于说明固定版本的
前端资源形态及路线决策原因；已去掉继续寻找两套原生前端源码的执行要求。
历史记录不保证远程仓库当前状态，也不代表后端源码不可用。

不再依赖已删除的本地 Vox API 文档副本；开发相关功能时重新核对官方文档与
OpenAPI，并将经确认的版本、字段及限制纳入契约测试。

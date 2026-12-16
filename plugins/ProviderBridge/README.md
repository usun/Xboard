# ProviderBridge

集成 Vox Partner API，让 Xboard 套餐同时交付「自有节点 + Vox 上游节点」，并统一核算共享流量额度。

## 👉 打开套餐资源映射

**点击进入：[套餐资源映射（一站式）](/admin/plugin/provider-bridge/mapping)**

> 套餐下拉 + Vox 地区多选 + 自建节点组只读展示，与 Xboard 管理端共享登录态，无需二次登录。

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

- 流量监控（独立页面；未启用菜单跳转时保留只读表格兼容入口）
- Webhook 日志（事件去重与处理状态，只读表格）

安装并启用「插件菜单跳转」（`admin_menu_links`）后，以下三个入口在新标签页打开（由 `admin_menus` 的 `url` + `target` 声明）：

- 套餐映射（一站式）
- 运营监控
- 流量监控（注册邮箱查询、分页、逐行流量明细）

对应的独立页面与管理端同源共享登录态：

- 套餐资源映射（一站式，套餐下拉 + Vox 地区多选）：`/admin/plugin/provider-bridge/mapping`
- 运营监控（上游余额与成本、计费状态及账户信息）：`/admin/plugin/provider-bridge/monitoring`

运营监控分为余额与成本、账户模式与额度、计费与接口信息三个区块。演示与正式账户均通过同一个上游 `GET /billing` 查询，当前密钥对应的账户决定模式；不提供本地模式切换。`demo=true` 显示演示模式及 `trial` 数值字段，`demo=false` 显示正式模式，未返回标识时显示模式待确认。演示额度以实际上游字段为准，不把文档中的默认限额作为账户实时数据；未识别字段保留原名展示。
- 流量监控（注册邮箱查询与明细）：`/admin/plugin/provider-bridge/traffic`

已移除重复的「套餐资源映射」「上游余额」表格菜单及对应 `admin_crud` 配置、`plan-mappings/list|save|delete` 和 `billing/list` 专属接口。套餐映射统一从一站式页面或命令行维护，余额从运营监控查看；套餐映射数据、权益解析、订阅、余额检查任务与 Webhook 处理继续保留。

2026-12-06 菜单清理验证：插件列表真实控制器响应仅保留一站式映射、运营监控、流量监控和 Webhook 日志四个菜单；四条旧专属路由已不再匹配，一站式页面及保留的表格／账单接口仍要求管理员认证。管理端浏览器 20 项、菜单适配后端 26 项、兼容性 35 项、节点 14 组、流量 19 组、客户端订阅 14 项及监控渲染检查全部通过。浏览器使用模拟 API；未修改业务数据。Octane 已重载，刷新管理后台即可获取新菜单。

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
| `provider-bridge:scan-webhook-backlog` | 补派超时 pending/processing 和重试次数内的失败事件 |
| `provider-bridge:scan-pending-orders` | 补派缺少成功同步记录的已完成订单 |

运营监控顶部提供「权益对账」「重试 Webhook」操作，分别派发异步对账和失败事件处理任务；继续保持三个内容区块。操作要求管理员认证，插件或供应商停用时拒绝执行。积压扫描默认每 10 分钟运行，订单补扫默认每 30 分钟运行，可分别通过 `webhook_backlog_schedule`、`pending_order_scan_schedule` 关闭；须确保部署环境的调度器及队列工作进程正常运行。

## 运行时能力与停用保护

- EZ-Theme 仅在 `usun-xboard` 模式请求公开只读 `GET /api/v1/provider-bridge/capabilities`，接口不返回密钥。插件启用时提供聚合节点与历史流量查询；供应商停用后仍保留这两项查询能力，关闭配置交付与设备能力，避免历史账本被隐藏。
- 能力结果在内存及 sessionStorage 缓存 5 分钟，两层缓存均按时间失效；404/405 或明确未启用时回退原生 API。网络、认证或服务异常不缓存为未启用，不静默切换到不完整的用量；节点页及流量页显示错误并可重试，仪表盘剩余额度显示暂不可用。已确认插件启用后的业务接口失败同样保留错误。
- 插件停用时移除业务 Hook，默认派发 `SuspendAllBindings` 撤销上游权限（可通过 `suspend_on_disable` 配置）；历史账本不删除。旧业务任务执行前重新确认启用状态，Webhook 任务保持 pending，重新启用后由积压扫描补派。常驻进程仍须按部署流程重载。
- Webhook 使用 `payload.created` 与绑定的 `last_event_at` 防止旧事件覆盖新状态；缺少事件时间时沿用原处理方式。额度授权、同步及对账共用 `SharedQuotaService`，共享额度耗尽时同时过滤自建节点授权并暂停上游绑定；基础权益解析与剩余额度检查分开，便于同步和撤权。
- 账本保护迁移移除供应商到流量记录的级联删除，回滚保留账本数据。已有安装应执行全部增量迁移，包含账本保护与 `last_event_at` 字段迁移。
- `ProviderRegistry` 在插件启动时绑定共享实例，通过 `app(ProviderRegistry::class)->register($code, $factory)` 注册驱动；通用服务入口为 `getProvider()`、`getClient()`，`getVox*` 保留兼容。当前 Vox 业务链路仍使用专用适配器，新供应商须另行实现协议和权益适配。

四份 Xboard Compose 配置固定镜像为 `ghcr.io/cedar2025/xboard@sha256:493c71b7c991c40eb3e114ccc6cbeda89d42b31e5a6341dd3eb9d7929dd7c13f`。升级时显式更新 digest 并重跑兼容性、节点、流量、Webhook 与客户端订阅回归，不再随 `latest` 自动漂移。

## 管理端流量查询与明细

「流量监控」沿用插件独立页面机制及管理端登录态。列表显示注册邮箱与 external_id，支持在同一个输入框中按邮箱或 external_id 完整／部分匹配查询，使用 `search` 参数；支持重置、刷新和分页，继续按用户与供应商取最近快照。管理员仍可核对自有／Vox 用量。无快照的用户不补造账本，已删除用户保留原快照并禁用明细入口。

- `GET /api/v2/{secure_path}/plugin/provider-bridge/traffic/list`：增加 `email` 查询条件及每行 `email` 字段，兼容原有 `search`、分页与排序。通用搜索也支持邮箱；邮箱通过关系预加载获取，避免逐行查询。响应禁止缓存。
- `GET /api/v2/{secure_path}/plugin/provider-bridge/traffic/users/{id}?days=30`：返回 `data.user`（ID、邮箱）及 `data.traffic`。`days` 支持 7／30／90，默认 30；用户不存在返回 404，非法范围返回 422。两条接口均要求管理员认证，普通用户与未登录请求返回 403。
- 每行「明细」打开弹窗，展示与用户端同口径的套餐额度、当前账期已用、剩余流量、查询期间已记录用量、单一趋势及每日计费上传／下载／合计。直接复用 `TrafficReadService::forCustomer()`；仅查询本地账本，不调用上游、不修改流量、套餐或用户数据。来源分账继续保留在管理列表。
- 缺失日期保持断点，零用量保留为零；待同步、估算与延迟均如实提示。切换范围、重新打开其他用户或关闭弹窗时，旧响应不会覆盖当前明细；错误时清除旧内容并支持重试。移动端支持表格内横向滚动，操作列固定在右侧。

验证命令：`docker compose exec -T xboard php /www/plugins/ProviderBridge/tests/traffic-read.php`（25 组）；`python -X utf8 plugins/ProviderBridge/tests/admin-traffic-browser.py`（1440px／390px 隔离样本）；`python -X utf8 plugins/AdminMenuLinks/Tests/browser_check.py`（管理菜单及独立页面跳转）。浏览器样本不代表真实上游连通性验收。

## 说明

- 自建节点由 Xboard 套餐的「权限组」决定；一站式页面只读显示当前节点组，保存映射不会修改或清除套餐权限组，旧客户端提交的 `group_id` / `node_group` 也不会覆盖套餐设置。
- `ext_plan_mappings.node_group` 已通过增量迁移删除，映射接口不再读写或返回此字段，命令行不再提供 `--node-group`。自建节点组唯一来源为套餐 `group_id` 及其关联权限组。已有安装运行 `php artisan migrate --path=plugins/ProviderBridge/database/migrations --force`；回滚仅恢复空列，不恢复旧组名副本。原始建表迁移保留历史定义，新安装会继续执行删除列迁移。
- 映射的「Vox 配置设备槽位」独立于套餐的 `device_limit`，仅约束 WireGuard／AmneziaWG 配置领取编号，并结合上游设备额度、演示模式取较小限制；不统计物理设备、不限制 VLESS 订阅的设备数量，也不会自动撤销已领取密钥。套餐 `device_limit` 通过原生节点用户同步及在线状态链路生效，当前插件未将它作为 Vox 槽位策略来源。
- Vox 地区/协议为套餐级白名单，用户订阅时注入全部已授权且可售的地区，不额外截断节点数量。
- 共享额度：`剩余 = 套餐流量 − 自有节点用量 − Vox 账期内用量`，余量不足自动暂停 Vox 绑定。

## 订阅拉取与失败处理

- `/s/{token}` 订阅处理全部已授权且可售的地区，先读取各地区的 60 秒短缓存，只对未命中地区并发请求配置，最多 4 个请求同时进行，并按授权地区原顺序输出。并发限制不限制订阅节点总数。
- 订阅配置请求的连接超时为 2 秒、单次总超时最多 3 秒。连接异常、超时、429、5xx 和无效 JSON 最多重试 3 次（首次请求加重试合计最多 4 次）；每轮只请求尚未成功的异常地区，最多 4 个并发，不增加退避等待。401、403、404 等明确拒绝不重试。首次订阅的账号绑定兜底仍使用短超时、单次尝试。
- 某地区发生连接失败、超时、HTTP 错误或配置无效时，仅从当次订阅中跳过该地区节点，保留其他成功节点。失败不写缓存、不修改地区或套餐授权，下次订阅会重新请求；成功配置仍只缓存 60 秒。
- 同一 HTTP 请求重复进入订阅 Hook 时，使用请求内的最终结果并避免重复添加节点，不会重置已经耗尽的重试次数。重试耗尽的地区在下一次 HTTP 订阅请求中仍可重新获取。请求内结果不保存在进程静态变量或跨请求缓存中。
- ClashMeta 系客户端订阅由插件协议子类沿用 Xboard 原有输出，并仅对插件注入的 VLESS Reality 节点增加 Mihomo 的 `reality-opts.support-x25519mlkem768: true`，避免该握手能力缺失导致 Reality 认证失败；自有节点和其他协议不变。
- 订阅流量口径与用户端流量接口一致：协议只输出 `upload/download/total`，客户端按 `total − upload − download` 计算剩余。插件在协议实例化前按 `TrafficReadService::summary()` 把 Vox 账期用量并入 `download`，`total` 保持套餐额度，因此订阅显示的已用与剩余等于用户端摘要。该折算只修改本次请求内的用户属性，不写库；账期未同步、无限额度或账本异常时保持原生 `u/d/transfer_enable`，不伪造剩余。覆盖原生 Loon／QuantumultX／Shadowrocket／SS 等所有无插件处理器的格式。
- 当前核心协议注册器没有公开的插件注册方法，插件通过反射向协议类列表追加处理器，重复启动不会重复添加。升级 Xboard 时需复查 `App\Support\ProtocolManager::$protocolClasses` 和父类响应格式，并运行兼容性检查。
- 订阅节点名称在输出时将国家和城市翻译为中文，例如 `德国（法兰克福） · Vox`、`日本（东京 2） · Vox`；覆盖当前同步的全部 19 个地区并保留线路编号。国家和城市相同时不重复显示；未来未知名称保留原文，原始地区记录不改写。
- 3 秒为单次请求超时，不是整份订阅的总时限；当前 19 个地区全部持续超时时，四轮请求的网络等待预算约为 60 秒，另有应用处理开销。本地 EZ-Theme 预览代理的 `/s/` 超时为 120 秒；其他代理应按实际授权地区数及重试预算留出余量。
- 所有地区失败时，Vox 节点列表为空，自有节点仍按 Xboard 原订阅流程输出。请求池异常时也保留已命中缓存的有效 Vox 节点；失败日志只记录用户、地区、异常类型及 HTTP 状态，不记录凭证或配置正文。
- 并发池使用发行镜像的 Laravel HTTP 客户端 `pool(..., concurrency: 4)`，已在 Laravel 12.54.1 验证。

## 主流客户端订阅格式

2026-12-06 新增插件协议适配。原订阅地址继续支持 User-Agent 自动识别；也可在订阅查询参数中指定 `flag`。格式参数必须加在订阅 URL 中，不能加在客户端唤起协议的外层。指定格式后仍恢复真实 UA 中的客户端版本，保留自建节点原有的版本过滤；版本缺失时不对空值执行比较。

| 客户端 | `flag` | 交付内容与限制 |
|---|---|---|
| sing-box / Singbox | `sing-box`、`singbox` | JSON；Vox 使用自己的 UUID，保留 Reality、Vision 和指纹。真实 UA 中的内核版本用于配置迁移；无法识别版本时输出 1.12+ 格式。 |
| Hiddify | `hiddify` | Base64 通用节点链接，由应用构造运行配置；不把 Hiddify 应用版本当作 sing-box 内核版本。 |
| FlClash / ClashMeta / Mihomo | `flclash`、`meta`、`clash-meta`、`clashmeta`、`mihomo` | ClashMeta YAML，沿用已有的 Vox 混合密钥交换选项。 |
| V2rayNG | `v2rayng` | Base64 通用节点链接。 |
| Shadowrocket | `shadowrocket` | 原生专用节点链接，保留上游独立 UUID。 |
| Surge | `surge`、`surge-ios`、`surge-mac` | conf；补齐 VLESS、Reality 和 Vision，复用已有模板及其他协议构造器。VLESS 要求 iOS 6.0.0+ 或 Mac 6.12.0+；能识别到的旧语义版本会过滤 VLESS。只有构建号或无版本的请求不推算应用版本，使用方需自行满足版本要求。 |
| Stash | `stash` | 专用 YAML；显式 flag 不再丢失真实 UA 中的版本，已知旧版本继续过滤不兼容节点。 |

sing-box 适配在返回时迁移旧模板中的入站嗅探/解析字段、特殊出站与 DNS 格式，不修改数据库模板。识别到旧内核时沿用发行处理器已有的降级逻辑。自定义模板仍需针对目标内核校验，不能据节点字段检查推断所有模板扩展均兼容。

EZ-Theme 仪表盘只在 `usun-xboard` 模式且运行时确认插件启用后，一键导入时追加相应格式参数；复制的通用订阅地址保持自动识别。导入时保留 token、节点筛选和其他查询参数，Surge 的托管更新地址也保留格式与筛选条件。

兼容层仍依赖当前发行镜像的父类方法、协议注册器以及模板占位符。升级镜像时须运行下方回归，并分别验证配置解析、客户端导入和实际连通性；模拟测试不代表所有客户端已完成实机连接验收。

## 用户端节点列表

`GET /api/v1/provider-bridge/nodes` 使用现有 `user` 认证中间件，返回 `{"data": [...]}`，仅依据当前登录用户重读套餐状态，忽略查询参数中的用户 ID。响应设置 `Cache-Control: private, no-store`，不复用原生列表的 ETag，避免切换套餐后显示旧数据。

- 原生节点复用 `UserService::isAvailable()` 和 `ServerService::getAvailableServers()`，保留权限组、展示开关、节点额度、排序及动态倍率规则，增加 `source: native`。
- Vox 节点复用 `PlanAccessManager`，只展示当前套餐授权且可售的地区；按套餐协议与地区支持协议的交集生成展示项，目前支持 `vless`、`wireguard`、`amneziawg`。同一地区多协议分别展示，VLESS ID 沿用 `vox-{location_id}`，其他协议使用 `vox-{protocol}-{location_id}`。
- 展示链路只查询本地元数据，不创建上游账户、不请求连接配置、不调用订阅合并 Hook。原生与 Vox 响应均使用展示字段白名单，不返回连接地址、端口、UUID、密码、私钥或协议配置。
- Vox 没有本地心跳数据，`is_online` 和 `last_check_at` 均返回 `null`。这表示状态未知，不保证上游实时可连接；实际订阅与配置交付仍走原有接口。Vox 扩展查询异常时记录脱敏告警并保留原生节点。
- EZ-Theme 在 `usun-xboard` 模式且运行时确认插件启用后调用该接口，插件未启用及其他面板使用 `/user/server/fetch`。节点页不显示来源标签，节点与订阅名称不自动追加供应商品牌；保留在线／离线／未知三态。缺少完整连接信息时隐藏详情和单节点导入入口，避免错误使用面板 UUID。接口失败保留错误提示与重试，不静默退回统计或资源不完整的旧列表。

后端验证：`docker compose exec -T xboard php plugins/ProviderBridge/tests/node-list.php`。脚本使用 SQLite 内存库、插件真实迁移、核心节点查询与资源类、真实权限解析器及路由，覆盖纯 Vox、混合、无权益、授权变更、原生过滤、扩展异常、字段白名单、禁止缓存和零上游 HTTP 请求，不修改业务数据库。

前端验证：在 EZ-Theme 仓库运行 `node --experimental-vm-modules scripts/verify-node-list.cjs`，覆盖四种面板的路由选择、响应格式、接口异常、状态兼容、详情入口及真实页面取数和重试函数。部署时同时更新插件和用户端构建，并按原有流程重载 Octane。

2026-12-06 验证：后端 14 组、前端 77 项检查通过；本地有效套餐用户经真实路由只读查询返回 19 个 Vox 节点、HTTP 200，均为未知在线状态且不含敏感连接字段。浏览器使用虚构登录态和拦截响应，在 1440 与 390 宽度下通过混合列表、纯 Vox、空列表、异常与重试共 8 组场景，无页面异常；检查了未知状态空心标记与卡片边界。宿主及 Linux 容器生产构建通过，本地 `ez-theme` 已更新且健康，Octane 已重载；健康检查和公共配置返回 200，未登录访问新接口返回 403。本轮验证不代表上游实时连通性验收。

## 用户端流量记录与共享额度

- `GET /api/v1/provider-bridge/traffic?days=30`：使用 `user` 认证，只读取登录用户的本地统计；`days` 为 1–90（默认 30），不接受来源筛选（`source` 非空返回 422）。返回 `data.records/trend/range/period_total/summary`。`GET /api/v1/provider-bridge/traffic/summary` 单独提供当前账期摘要，仪表盘使用此接口。两个接口均禁止缓存，忽略传入的用户 ID，套餐到期不阻止查询本人历史。后端与前端须配套更新，旧的分来源响应契约不再用于用户 API。
- 原生只读取 `v2_stat_user.record_type=d`，其上传、下载已经由 `StatUserJob` 乘过倍率；界面按计费字节展示，不能再乘 `server_rate`，也不把零倍率除回原始量。Vox 从 `ext_traffic_records` 读取，每个供应商／用户／日期的重复采样覆盖计数，不叠加采样值。
- 用户侧按已有账单日期将所有来源及倍率记录归并为一行、一条趋势线；上传、下载、合计均直接累加计费字节。日期窗口以应用时区的今天为结束标签，所有来源按相同日期标签筛选；不移动原账单日期，也不宣称已精确重分配到同一时区的自然日。缺失日期为 `null`，不是零。查询期间已记录汇总与套餐账期摘要独立。`forUser()` 内部投影继续保留来源、原记账时区、倍率和独立日期窗口，供内部核对。
- 新表 `ext_traffic_sync_states` 保存每次采样状态、最后成功时间、账期及月用量降级标记。日记录和成功状态在同一事务落库；后续上游限额调整失败不抹掉成功用量。采样失败保留上次成功数据，不持久化错误正文或凭证。成功时间超过 15 分钟标记延迟。
- 摘要实时读取原生 `user.u+d`，仅叠加同账期的 Vox 成功采样；重置后未采样返回 `available=false/remaining_bytes=null`，界面显示待同步。内部保留 `legacy_snapshot`／`utc_month_fallback` 等依据及每个来源的同步信息；用户 API 仅返回 `quota_bytes/unlimited/total_used_bytes/remaining_bytes/available/accuracy/status/updated_at`，不返回来源用量、实例、内部原因或原始采样数组。`accuracy=estimated` 统一提示估算；`status=pending/delayed/success` 表达待同步／更新延迟／正常，更新时间取相关采样中最早成功时间。不限流量用 `unlimited=true/remaining_bytes=null` 表达。
- 查询链路不调用 `syncUser()`、不上游拉取、不下发限额或暂停账户，也不把 Vox 流量写进原生计数器。现有 5 分钟采样计划继续负责采集和额度控制。EZ-Theme 仅在 `usun-xboard` 模式接入新接口；其他面板保留原接口和视图。

部署先执行新增迁移，再更新前端并重载 Octane（本地容器插件目录为挂载目录）：

```powershell
docker compose exec -T xboard php artisan migrate --path=plugins/ProviderBridge/database/migrations --force
docker compose exec -T xboard php artisan octane:reload
docker compose exec -T xboard php plugins/ProviderBridge/tests/traffic-read.php
```

前端仓库运行 `node --experimental-vm-modules scripts/verify-traffic.cjs`，浏览器运行 `python -X utf8 scripts/verify-traffic-browser.py`（默认使用系统 Chrome，预览地址默认 `http://127.0.0.1:8082`，可通过 `TRAFFIC_TEST_BROWSER` 和 `TRAFFIC_TEST_URL` 覆盖）。后端测试使用 SQLite 内存库和 HTTP 替身；浏览器使用虚构认证及拦截 API，不写入真实用户数据。历史缺失无法由日汇总无损补齐，原生节点仍需实际接入和上报。

2026-12-06 统一展示验证：流量后端 19 组通过，覆盖纯原生／纯供应商／混合用户投影、按账单日期合并、来源字段隔离、跨日跨月、零用量与缺失值、倍率不重复计算及限额 PATCH 失败仍保留成功采样；节点后端 14 组、前端节点 77 项、前端流量逻辑和四种面板兼容检查通过。浏览器使用隔离样本在 1440px／390px 验证单一趋势、合并表格、无来源信息、仅查询天数筛选、错误重试、空态、通用估算／延迟提示，以及仪表盘统一余额／待同步／摘要失败。实际用户数据经用户认证上下文路由只读查询返回统一历史与摘要，不含来源分账字段；未登录历史接口返回 403。管理端控制器和监控页仍保留来源分账。Linux 容器生产构建成功，本地预览已更新并重载 Octane。浏览器样本通过不代表原生节点已实际接入或客户端连通性已验收。

2026-12-10 订阅流量口径修复：原生协议只输出 `u/d/transfer_enable`，客户端据此算出的剩余不含 Vox 用量而偏大。插件新增订阅前折算，按用户端流量接口摘要把共享已用量并入 `download`；流量后端 25 组、客户端订阅 16 项全部通过。真实 `jiabeis@163.com` 订阅头由 `download=0` 修正为 `download=36216652; total=1073741824`，客户端剩余 1037525172 字节与用户端摘要 `remaining_bytes` 完全一致；Surge 面板与 Shadowrocket 状态行同步显示 0.97GB／1GB。Octane 已重载。

## VOX API 兼容性与设备限制

- 历史对接文档基线为 **1.7.0**；当前兼容性基线为 **1.8.0**，主路径仍为 `/partner/v1`，不通过该路径锁定次版本。
- 2026-12-03 核对官方文档、公开 changelog，并以现有连接只读查询到 `1.8.0`。该版本于 2026-11-29 发布；官方 OpenAPI 文件当时仍标注 `1.6.0`，不能只据该文件判断线上版本。
- VLESS 继续读取 `vless.address`，支持新版默认稳定域名及旧 IP；忽略新增的 `host`、`ip` 等未知字段。不默认传 `address=ip`，不把域名强制解析并固化为 IP。
- 从响应头 `X-Vox-API-Version` 记录观察到的版本；根接口无该头时回退到 `version` 或 `api_version`。版本与观察时间按上游地址、凭证摘要隔离缓存 24 小时，不修改业务表结构，也不缓存 API Key 明文。
- WG／AWG 下载先校验套餐槽位上限，再结合已有上游账户的 `max_devices`；演示模式最多 2 个槽位。请求槽位 3–5 前若没有最近 60 秒的模式信息，会只读查询 `/billing`，无法确认时拒绝本次下载。槽位 1、2 不额外依赖账单查询。
- 公开用户更新接口没有提供修改 `max_devices` 的参数，套餐限制在插件本地执行。该限制约束配置领取，不能自动撤销降级前已领取的密钥，也不等同于识别物理设备或跨自建节点统一计数。
- VLESS 文档定义为每用户一个 UUID，不能把 WG／AWG 的槽位隔离直接推导为 VLESS 的逐设备身份或撤销能力。
- 查看、重置设备必须具备当前 VOX 权益；查询不会兜底创建上游账户。无绑定返回空列表；重置无绑定返回 404。重置仅允许编号 1–5，套餐降级后仍允许重置旧槽位以撤销旧密钥。
- 设备列表返回 `plan_max_devices`、`provider_max_devices`、`binding_exists`、`demo` 和 `limit_confirmed`。无绑定或演示状态未知时，展示上限不代表已经确认上游允许所有槽位；下载仍会执行上述校验。
- 重置成功后清除当前授权地区的 VLESS 短缓存；远端重置是否影响 VLESS UUID 仍以上游语义为准，未承诺单台物理设备下线。
- `trial_*`、余额不足、鉴权、限流和连接错误有独立中文提示；422 的校验错误数组不会被直接转为字符串或写入配置审计。
- 监控接口、独立页面和管理表格补充 API 版本、连续计费、已扣费时间、透支额度、是否允许开通及 `trial` 数值摘要。`trial` 字段名尚无完整 OpenAPI 定义，保留上游数值层级，不猜测额度字段名，不保存私钥或任意字符串正文。
- `partner.trial_limit_reached`、`partner.live` 沿用账户级事件分支触发账单检查，不在回调中无条件恢复用户。

官方核对入口：

- 文档：<https://vox-vpn.com/partner-api>
- 公开变更：<https://api.vox-vpn.com/partner/v1/changelog>
- OpenAPI：<https://vox-vpn.com/partner-api.openapi.json>

## 隔离回归验证

在 Xboard 仓库根目录运行：

```powershell
docker compose exec -T xboard php plugins/ProviderBridge/tests/compatibility.php
docker compose exec -T xboard php plugins/ProviderBridge/tests/subscription-pool.php
docker compose exec -T xboard php plugins/ProviderBridge/tests/client-subscriptions.php
docker compose exec -T xboard php plugins/ProviderBridge/tests/webhook-order.php
node plugins/ProviderBridge/tests/monitoring.cjs
```

`compatibility.php` 使用发行镜像自带的框架依赖，启动后切换内存缓存、阻断数据库访问，并用 HTTP 替身禁止未声明的外部请求；不需要 PHPUnit，不使用真实 API Key。验证覆盖版本记录、VLESS 域名转换、Mihomo Reality 选项范围、WG 文本、设备上限、错误结构、账单摘要、设备控制器、事件分派，以及订阅的短超时、重试上限、重试恢复、明确拒绝不重试、中文地区名称、局部失败、缓存过期和超过十个授权地区时的完整输出。

`subscription-pool.php` 使用镜像内的 `pcntl`、`posix` 扩展启动临时本地服务，通过真实 HTTP 请求验证最多 4 个并发，以及成功、503、超时请求的独立结果、单次约 3 秒超时和最多 3 次重试；脚本会清理本地测试进程，不访问真实上游或业务数据库。Node 脚本验证实际监控渲染函数的新增字段与 HTML 转义。

`client-subscriptions.php` 使用不同的面板与 Vox UUID、内存模板和发行镜像真实订阅控制器，阻断数据库与外部请求。覆盖客户端别名、指定 flag、sing-box 多版本配置、各类订阅的凭证与 Reality 字段、策略组、Surge 旧版本过滤及托管更新参数、Stash 版本恢复、空 Provider 和节点筛选，以及订阅头流量口径（共享用量折算、账期未同步与无限额度回退、超额收敛）。可用 `--emit-sing-box=1.13.0` 输出仅含虚拟凭证的 JSON，供独立内核执行 `check`。

用户端仓库另有 `node --experimental-vm-modules scripts/verify-client-subscriptions.cjs`，执行真实仪表盘导入函数，验证所有新增格式参数、查询值编码、订阅片段以及其他面板保持原地址的行为。

用户端能力回归：`node --experimental-vm-modules scripts/verify-plugin-capabilities.cjs`，覆盖并发探测、内存及会话缓存过期、明确停用回退、网络异常不回退及重试恢复。当前节点脚本覆盖 91 项，客户端导入覆盖 36 项；后端 Webhook、补偿及运行时能力覆盖 9 组，节点 14 组、流量 22 组、兼容性 35 项通过。以上均使用隔离样本，不代表真实订单开通或客户端连接验收。

2026-12-06 收尾验证：最新 Linux 用户端镜像构建通过，本地 8082 预览已更新；1440px／390px 浏览器场景通过，包含能力接口故障时保留错误、重试恢复、仪表盘未知额度与明确停用后的原生流量回退。插件 PHP 文件语法检查、四份 Compose 配置校验通过；Octane 与 Horizon 已重载，Horizon 状态正常，10／30 分钟补偿计划已注册。构建仍有 Sass 弃用及资源体积警告。

独立内核校验示例（Windows 使用 `cmd` 管道保留中文标签的 UTF-8 字节）：

```powershell
cmd /d /c "docker compose exec -T xboard php plugins/ProviderBridge/tests/client-subscriptions.php --emit-sing-box=1.13.0 | docker run --rm -i --network none ghcr.io/sagernet/sing-box:v1.13.0 check -c /dev/stdin"
```

2026-12-06 验证记录：新增客户端回归 14 组、前端导入入口 36 项、其他面板兼容检查、订阅并发测试和监控渲染测试通过；虚拟订阅通过独立 sing-box 1.13.0 的 `check`。宿主及 Linux 容器生产构建成功，本地 `ez-theme` 已更新，Octane 工作进程已重载，健康检查与公共接口返回正常。原有 `compatibility.php` 为 34 项通过、1 项名称后缀断言不一致：测试期望 ` · V高速`，当前适配器输出 ` · Vox`；本次未改动该命名逻辑或断言。

2026-12-06 后续统一展示调整：节点与订阅名称均不再自动追加来源后缀，名称断言改为仅校验地区名称、线路编号与未知名称回退；`compatibility.php` 已重新运行，35 项全部通过。客户端订阅 14 项及订阅并发／故障隔离回归也再次通过。

上述回归不等同于真实上游开通、设备重置或客户端连接验收。2026-12-03 只读账单请求曾连接失败，真实 `trial` 完整响应和端到端业务仍需在上游连通后验证。常驻 HTTP／队列进程上线时需按既有部署流程重载，使其加载新的插件类。

2026-12-05 重载 Octane 后，使用实际订阅输出及独立 Mihomo v1.19.33 实例验证：19 个 Vox 节点均包含上述 Reality 选项，全部通过访问 HTTPS 204 测试地址的协议测速，未出现 Reality 认证失败。期间一次上游配置拉取只返回 18 个地区，下一次订阅恢复 19 个，地区级失败隔离仍生效。该结果反映当时连通性，不代表持续可用性。

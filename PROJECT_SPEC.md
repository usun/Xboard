# ProviderBridge 项目需求与技术实现方案

> 文档用途：作为 AI 编程助手、开发者和后续维护人员的项目上下文文件。\
> 文档状态：源码定制与 Provider 可选架构基线；相关兼容能力尚待实现与验收。\
> 目标：基于 Xboard 源码定制，保留完整原生业务；通过可选 ProviderBridge
> 模块接入 Vox 等上游，统一管理套餐权益、订阅交付和流量额度。
> 未安装或未启用 Provider 时，产品仍须完整支持纯自建节点运营。\
> 重要原则：本文区分"已确定的设计决策"和"必须在实际部署版本中验证的技术细节"，不得把待验证事项当作已实现能力。

------------------------------------------------------------------------

## 1. 项目背景与目标

项目计划基于开源项目 `cedar2025/Xboard` 构建订阅业务系统。Xboard 使用
Docker Compose 版本部署，项目希望通过上游 Vox Partner API
获取网络节点资源，同时保留自行购买 VPS 并通过 Xboard-Node
管理的自有节点。

核心目标：

1.  Xboard
    继续作为唯一业务主系统，负责用户、套餐、订单、支付、到期时间和原生节点管理。
2.  ProviderBridge 作为可选集成模块，复用现有 Laravel Plugin 代码，负责 Vox
    上游资源接入、用户绑定、资源授权、配置交付、流量同步和 Webhook。
3.  自有节点与 Vox 节点可以按套餐组合提供给用户。
4.  尽可能让自有节点与 Vox VLESS 节点出现在同一条 Xboard 订阅中。
5.  WireGuard / AmneziaWG 使用 ProviderBridge 独立配置入口交付。
6.  自有节点流量与 Vox 流量纳入 Xboard 套餐的统一额度核算。
7.  不引入独立 NestJS 服务、独立业务数据库、独立 Redis 或额外 Compose
    项目。
8.  同一套产品同时支持纯自建模式与 Provider 扩展模式，不维护两套用户端、
    管理端或核心业务；Provider 不得成为原生功能运行的前置条件。
9.  ProviderBridge 按统一契约与供应商适配器设计，Vox 是首个实现；新增供应商
    不应要求重写核心业务或复制一套页面。
10. 实现采用最小必要改动，优先复用现有扩展点；不因源码可修改而调整与
    Provider 无关的 Xboard 业务、接口、表结构或页面。

## 2. 已确定的技术决策

  -----------------------------------------------------------------------
  项目                                决策
  ----------------------------------- -----------------------------------
  主系统                              `cedar2025/Xboard`

  分支                                源码开发基线待版本核验；`compose`
                                      仅作为现有部署配置参考

  部署                                普通 Linux VPS + Docker Compose

  数据库                              MySQL 8.4 LTS（先验证与当前 Xboard
                                      版本兼容性）

  缓存/队列                           复用 Xboard 当前 Redis
                                      配置和队列机制

  后端                                Xboard 原生 Laravel / PHP

  扩展模块                            可选 `plugins/ProviderBridge/`，
                                      保留业务模块边界

  前端                                基于版本匹配的用户端、管理端源码增量
                                      扩展；源码仓库和技术栈须分别核验

  业务数据                            与 Xboard 共用 MySQL 数据库

  插件表                              统一使用 `ext_` 前缀

  自有节点                            继续由 Xboard-Node / Xboard
                                      原生节点机制管理

  Vox 节点                            由 ProviderBridge 直接调用 Vox
                                      Partner API 管理，不伪装成
                                      Xboard-Node

  VLESS 交付                          目标是通过 Xboard
                                      原生订阅整合，需先验证 Hook 和 DTO

  WireGuard / AmneziaWG               ProviderBridge 独立配置接口

  流量策略                            无上游权益时按原生统计；有上游权益时
                                      `shared` 共用额度，最终一致性核算

  设备策略                            Vox 设备遵循上游限制；不将该限制
                                      自动应用于纯自建套餐

  数据库迁移                          插件 database/migrations 由 Xboard
                                      在安装时自动运行，记录在 Laravel
                                      原生 migrations 表（见 10.4）
  -----------------------------------------------------------------------

### 2.1 重要架构原则

-   Xboard
    是唯一业务事实来源（用户、订单、套餐、到期时间、套餐总额度）。
-   Vox 是上游资源供应商，不是业务主系统。
-   ProviderBridge 是集成适配层，不复制一套用户/订单/支付系统。
-   公共契约、DTO 和业务编排保持供应商中立；供应商专有字段与规则隔离在
    对应适配器中（详见 2.4）。
-   Provider 是可选能力。未安装、未配置或未启用时，原生账户、套餐、订单、
    支付、节点、订阅和流量功能必须独立运行（详见 2.3）。
-   不修改 Xboard 原生用户、订单、套餐和节点表结构；优先只读这些表。
-   ProviderBridge 的业务状态保存在自己的 `ext_` 表中。
-   所有外部 API 调用必须异步化或设置合理超时；不要在支付回调事务中等待
    Vox API。
-   所有需要重试的业务任务必须幂等。
-   私钥、VLESS 凭证、WireGuard
    配置等敏感内容不得写入普通日志或长期缓存。

### 2.2 开发方式：基于源码定制，Provider 保持可选

本节及 2.3 至 2.5 是当前架构要求，取代早期“只在部署目录开发、不依赖源码”的约束。
这是开发路线调整，不表示本地已经完成源码切换、前端构建或双模式兼容。

-   在自己的 Fork 中维护版本固定的后端及匹配的前端源码；用户端和管理端
    源码的公开位置、可构建性与部署版本必须分别核验，不能用构建产物替代源码。
-   当前 `compose` 分支是部署配置，运行官方预构建镜像；后续定制版本需要
    自己的构建、镜像和发布流程。现有目录、数据卷与未提交代码应先保全，
    不直接覆盖或切换现有部署目录。
-   用户端与管理端在原页面中增量扩展，保留当前已启用的原生功能；不再把
    独立页面、重复登录和运行时菜单注入作为正式产品的主要接入方式。
-   复用 ProviderBridge 已有 API 客户端、任务、映射与账本，保持适配层边界；
    可以通过插件装载，但不再为“零核心改动”强行绕过原生页面和接口。
-   核心与 Provider 通过稳定接口和运行时能力判断协作；原生入口不得无条件
    引用可选模块的类、配置、路由或数据表。
-   源码定制遵循 2.5 的最小改动边界；能够通过现有 Hook、事件或模块完成的
    功能，不额外修改核心，不顺带重构无关业务。
-   自定义镜像、核心源码、前端产物、数据库迁移和 Provider 模块记录明确版本；
    在隔离的本地 Docker Compose 环境测试后再发布，不能用变化中的 `latest`
    充当可重复的定制版本基线。

### 2.3 Provider 可选模式与兼容要求（设计要求，尚未完整实现）

**产品模式：**

| 场景 | 产品行为 |
|---|---|
| 从未接入 Provider 的环境，包括未安装 ProviderBridge | 完整纯自建运营；不要求安装扩展表、填写 Vox 凭证或连接上游 |
| 已安装但未启用，且不存在待处理的上游权益 | 等同纯自建模式；不派发上游业务任务，不显示不可使用的用户入口 |
| Provider 已启用，但套餐没有 Provider 权益 | 该套餐仍按原生流程交付；不创建上游账户，不触发 Provider 配置获取 |
| Provider 已启用，且套餐包含相应权益 | 在原生功能上增加授权节点、配置、设备与统一流量能力 |
| Provider 超时、异常或凭证失效 | 保留原生功能及最近有效账本，标明数据更新时间和异常；不得将已消耗的上游流量清零 |

**核心和数据边界：**

-   核心保存用户、套餐、订单、支付和原生流量事实；ProviderBridge 保存供应商、
    账户绑定、权益映射、同步和上游账本。Vox 通过适配器接入，不把其字段散布
    到核心控制器和页面；后续新增供应商复用同一边界，不预先建设独立插件市场。
-   无 Provider 时，核心启动、原生迁移、接口与页面不得查询可选 `ext_` 表或
    解析未安装模块的类；空配置不应导致异常、无限加载或原生请求等待上游。
-   统一流量查询按套餐权益、账期和历史记录确定核算范围；没有上游用量时返回
    原生用量，有历史上游消耗时即使停止接入也必须保留，避免重复授额。
-   Provider 用量与原生用量分别记账，仅在聚合与额度决策时合并；Provider
    故障不应冻结纯自建套餐，含上游权益的套餐保留最近有效额度约束并显示同步异常。
-   后端根据当前安装、启用、配置及用户授权状态提供能力信息；前端据此展示
    入口。具体 API 与字段在实现时确定；隐藏按钮不能代替后端权益检查。
-   同一套前端构建与后端版本覆盖两种模式。纯自建时隐藏 Provider 专属的
    地区授权、上游余额和 WG / AWG 等入口；保留原生套餐、节点与流量页面。

**启用、停用与异常不是同一种状态：**

-   全局启用不自动把所有套餐和存量用户加入 Vox；仅为明确配置权益的套餐
    开通上游资源，同步失败可重试，重复执行不重复授权。
-   纯自建套餐必须可与含 Provider 权益的套餐同时存在；后台把 Provider 设置
    放在可选区域，不要求纯自建套餐填写上游字段。
-   已有绑定或有效权益时，停用必须先停止新增授权、处理已有上游权益、收敛
    队列和完成必要对账；保留用户、订单、订阅地址和历史账本。上游处理失败时
    显示“停用未完成”，不得直接宣称已成为纯自建模式。
-   延迟任务和重试任务执行前重新检查目标状态与权益版本，防止停用后旧任务
    重建账户或恢复权限。撤权、对账等必要收尾任务应允许受控完成。
-   关闭本地开关不等于远端已撤权；旧订阅已交付的凭证也不会自动失效，需通过
    相应供应商的撤权能力处理。停用和卸载均不得默认删除历史账本。
-   有接入历史的环境必须先完成收尾才能卸载模块；卸载后本账期核算结果仍须
    可由核心使用，不能因扩展表或适配代码不可用而返还已消耗额度。具体持久化
    方式在源码整合时确定，未完成该能力前不允许此类环境直接卸载。
-   上游故障不能自动切换成“从未接入 Provider”，也不能自动恢复已过期或已耗尽
    额度的用户。恢复后按幂等规则补偿，并展示同步结果。

**双模式验收：**

-   在未安装 ProviderBridge、无扩展表且无 Vox 凭证的全新环境，验证原生账户、
    套餐、下单支付、续费、订阅、自建节点与流量，以及当前已启用的其他原生功能。
-   验证已安装但关闭、已启用但套餐无映射、有映射、有多类套餐并存的环境；
    纯自建订单和订阅不得发起上游调用。
-   验证上游超时、凭证失效、部分同步失败、停用后旧任务重试，以及有历史上游
    用量的中途停用；确认无原生功能回退、历史流量清零或重复授额。
-   同一份构建产物完成上述场景，覆盖用户端、管理端、后台任务和 API；测试通过前，
    不得把“完全兼容”表述为已经实现。

### 2.4 供应商扩展设计（设计要求，尚未完整实现）

-   区分供应商类型与配置实例：类型选择适配器，例如 Vox；实例保存具体账号、
    凭证和启用状态。同一类型允许未来配置多个实例，不把供应商固定为唯一全局账号。
-   ProviderBridge 负责公共权益编排、任务、订阅聚合和账本；各适配器负责上游
    鉴权、API、字段转换、流量单位与时区转换、错误映射及供应商特定限制。
-   公共契约和 DTO 放在供应商无关的命名空间；不得引用 `Providers/Vox/DTO`。
    上游原始结构只在适配器内部使用，确需保存时放在受控的供应商元数据中。
-   按实际能力组织接口：账号生命周期、资源发现、订阅或配置交付、流量查询、
    设备管理、余额查询、Webhook 分别声明支持范围；不能强迫所有供应商实现
    Vox 的全部 API。不支持的能力须明确返回“不支持”，不能用虚假成功代替。
-   能力描述包含支持的协议、交付方式、统计粒度、更新时间与设备限制等信息。
    后端先做能力和权益检查，前端按描述展示；Vox 的设备数量、90 天查询窗口、
    日统计边界和 GB 换算等规则不进入公共业务默认值。
-   绑定、套餐映射、资源、任务、缓存、幂等键、Webhook 去重与账本均按供应商
    实例隔离；上游 ID 只能在所属实例内解释，避免不同供应商或账号互相覆盖。
-   一个套餐可关联零个或多个供应商实例的权益；是否实际启用多实例由业务配置
    决定。新增适配器通过统一注册机制接入，不在核心订单、订阅或流量控制器中
    散布 `if vox / else other` 分支。
-   统一流量保留来源、账期、计量口径和采样精度；缺少相应计量或限额能力的
    供应商不能直接标记为支持共享额度，须明确准入条件与不支持范围。
-   首先以 Vox 实现验证边界，再用一个不含真实凭证的替代适配器验证可替换性、
    能力缺失和实例隔离；不预先建设插件市场或通用工作流引擎。

### 2.5 Xboard 最小改动边界（实施要求）

-   接入顺序：优先使用已存在且经版本核验的 Hook、事件、插件路由和前端组件；
    确有缺口时，只在必要位置增加供应商中立的接口或扩展点。
-   核心接入范围限于权益生命周期通知、订阅聚合、统一额度决策以及对应页面
    的可选展示等实际需求；核心只依赖中立契约，供应商具体调用留在适配模块。
    无模块时扩展点返回原生结果，不要求加载可选表或供应商代码。
-   登录认证、支付渠道、订单金额与状态机、优惠券、邀请佣金、工单、公告等
    无关规则保持原行为；如需订单完成通知，只接入完成后的扩展点，不改写支付
    成功条件，也不在原生事务中等待上游调用。
-   新增供应商业务数据优先使用模块自有表，不为 Vox 专有字段修改原生表；
    现有 API 字段和语义保持兼容，扩展字段可选，原生请求不因缺少供应商配置失败。
-   前端只调整实际涉及的入口、页面和组件，复用现有认证、路由与设计规范；
    不为 Provider 接入整体重写用户端或管理端，不批量格式化无关文件。
-   每项核心改动记录文件、原因、现有扩展点为何不足、无 Provider 时的行为及
    回归范围；将核心接入、适配器、页面和无关修复分开组织，便于审查与同步上游。
-   验收同时检查功能和差异：新增替代供应商不修改核心业务；未接入 Provider
    的原生功能通过回归，且核心差异仅包含已经说明必要性的改动。

------------------------------------------------------------------------

## 3. 总体架构

``` text
用户 / 客户端
    |
    v
Xboard 用户中心、套餐、订单、支付、订阅
    |
    +-------------------------------+
    |                               |
    v                               v
Xboard 原生节点系统             ProviderBridge（可选模块）
    |                               |
Xboard-Node 自有 VPS                +-- 套餐资源映射
                                    +-- Xboard 用户 / Vox 用户绑定
                                    +-- Vox API Client
                                    +-- Vox 地区与协议同步
                                    +-- VLESS 订阅适配器
                                    +-- WG / AWG 配置接口
                                    +-- 设备管理
                                    +-- 流量账本和同步
                                    +-- Webhook 验签与处理
                                    +-- 上游余额与成本监控
                                            |
                                            v
                                     Vox Partner API

Xboard 与 ProviderBridge 共用：
- MySQL（业务数据）
- Redis（缓存、队列等运行时状态）
- Docker Compose 部署环境
```

### 3.1 逻辑职责边界

**Xboard 原生负责：**

-   用户注册、登录和账户状态。
-   套餐、订单、支付及订单完成状态。
-   套餐有效期和总流量额度。
-   自有节点、用户组和原生节点流量统计。
-   原生订阅入口和协议输出框架。

**ProviderBridge 负责：**

-   Vox Partner API 调用和错误处理。
-   Xboard 用户与 Vox 用户绑定。
-   套餐与 Vox 地区、协议、设备权益映射。
-   Vox 用户创建、更新、暂停、恢复和删除。
-   Vox VLESS 配置转换与订阅适配。
-   WireGuard / AmneziaWG 配置获取和安全交付。
-   Vox 设备查询和重置。
-   Vox 流量采样、账本、额度同步和补偿。
-   Vox Webhook 验签、去重和异步处理。
-   Vox 上游余额和成本监控。

------------------------------------------------------------------------

## 4. Vox Partner API 集成

### 4.1 API 基本信息

-   文档入口：<https://vox-vpn.com/partner/docs>
-   曾检索到的实际文档页：<https://vox-vpn.com/partner-api>
-   API Base URL：`https://api.vox-vpn.com/partner/v1`
-   开发时必须重新核对当前最新文档、字段、参数、错误码和限制，不得仅依赖本文记录。

### 4.2 已知 API 能力（开发前再次核对）

  功能            方法与路径
  --------------- -------------------------------------------
  查询地区        `GET /locations`
  创建用户        `POST /users`
  查询用户        `GET /users/{external_id}`
  更新用户        `PATCH /users/{external_id}`
  暂停用户        `POST /users/{external_id}/suspend`
  恢复用户        `POST /users/{external_id}/resume`
  删除用户        `DELETE /users/{external_id}`
  获取配置        `GET /users/{external_id}/config`
  查询流量        `GET /users/{external_id}/traffic`
  查询设备        `GET /users/{external_id}/devices`
  重置设备        `DELETE /users/{external_id}/devices/{n}`
  查询用量        `GET /usage`
  查询余额/账单   `GET /billing`

已知支持协议包括 WireGuard、AmneziaWG、VLESS +
Reality；具体地区可用协议以 `/locations` 返回结果为准。

### 4.3 Vox 用户模型注意事项

-   通过 `external_id` 与 Xboard 用户建立稳定映射。
-   `external_id` 必须符合 Vox 当前文档的长度和字符限制。
-   用户可有最多 5
    台设备，每台设备可有独立密钥；所有设备共享上游用户流量限制。
-   不要把 Vox 用户 ID、Xboard 用户 ID 和 external_id 混为一谈。
-   删除用户是不可逆操作，默认优先 suspend；只有明确业务规则要求时才
    delete。
-   用户暂停、恢复、套餐变更、退款和过期处理都应有状态机及审计日志。

### 4.4 Provider 抽象与现有代码差距

接口设计遵循 2.4，不再以包含全部 Vox 方法的单一接口作为所有供应商的要求。
公共服务通过实例解析、能力接口和中立 DTO 调用适配器，Vox 实现保留在
`Providers/Vox/`，未来新增供应商增加自己的实现与注册配置。

当前 `Contracts/ProviderInterface.php` 已存在，但仍引用
`Providers/Vox/DTO/LocationDTO` 和 `UserDTO`，且要求设备、配置与余额等方法。
这是现有代码的耦合点，不代表通用多供应商架构已经完成。

源码整合时逐步将公共 DTO 和能力边界抽出，调整现有调用方并保留 Vox 行为；
命名与签名在重构时确定。本节不把设计接口写成已经存在的 Xboard API。

------------------------------------------------------------------------

## 5. 套餐、用户和节点资源授权

### 5.1 套餐统一模型

不创建独立的 Vox 套餐。用户购买 Xboard 套餐后，ProviderBridge 根据
Xboard 的 `plan_id` 查询资源映射。

示例：

  Xboard 套餐   自有节点组   Vox 地区                   协议
  ------------- ------------ -------------------------- ----------------
  入门          Group A      日本、美国                 VLESS
  标准          Group B      日本、美国、香港、新加坡   VLESS
  高级          Group C      所有已授权地区             VLESS、WG、AWG

表中仅为示例，实际地区与协议必须以 Vox API 返回和管理员配置为准。

### 5.2 授权判断

每次返回节点或配置前，至少检查：

1.  Xboard 用户存在且状态允许使用。
2.  当前套餐有效，未过期。
3.  当前套餐存在有效资源映射。
4.  用户套餐允许 Vox。
5.  请求的地区属于套餐授权地区。
6.  请求协议属于套餐授权协议。
7.  用户没有因套餐流量耗尽或风控策略被限制。
8.  设备数量和设备状态符合规则。

自有节点仍由 Xboard 原生用户组、节点可用性及套餐逻辑控制。ProviderBridge
不得通过注入节点绕过 Xboard 对自有节点的权限检查。

### 5.3 订单与权益同步

首选候选流程：

``` text
Xboard 订单完成
    |
    v
order.open.after（需在实际 Compose commit 验证）
    |
    v
dispatch SyncOrderToVox Job
    |
    v
重新读取用户、订单和当前套餐状态
    |
    v
检查是否具有 Vox 权益
    |
    +-- 有权益：创建或更新 Vox 用户
    |
    +-- 无权益：按策略 suspend Vox 用户
    |
    v
写入 ext_user_bindings 和 ext_sync_logs
```

要求：

-   Hook 中只派发任务，不直接请求 Vox API。
-   任务必须幂等。
-   以订单 ID、用户 ID 和权益版本构建幂等键。
-   任务执行时重新读取当前状态，不能盲目相信旧事件载荷。
-   处理退款、订单取消、套餐变更、续费、过期、封禁等情况。
-   不要因一个历史订单的重试覆盖用户当前有效权益。

------------------------------------------------------------------------

## 6. 订阅与配置交付

### 6.1 自有节点

继续由 Xboard 原生节点系统和 Xboard-Node 管理。ProviderBridge
不创建虚假的 Xboard Server 记录。

### 6.2 Vox VLESS 合并订阅（关键待验证项）

目标：用户导入一条 Xboard 订阅，在支持的客户端中同时看到自有 VLESS
节点和 Vox VLESS 节点。

候选 Hook：

-   `client.subscribe.servers`：此前公开源码检索显示它可能位于订阅控制器取得自有节点后、交给协议处理器前，是优先验证对象。
-   `protocol.servers.filtered`：此前检索发现它可能位于协议基类构造阶段的服务器过滤逻辑中，是次级候选。

**不能假设任一 Hook 在实际 `compose` 分支中存在或参数一致。必须检查当前
commit 的源码。**

必须验证：

1.  Hook 是否存在、注册顺序和参数签名。
2.  Hook 接收的数据结构。
3.  各订阅控制器和协议处理器如何消费服务器对象。
4.  VLESS/Reality 需要哪些字段。
5.  能否注入非数据库持久化的临时节点对象。
6.  Clash、sing-box、V2Ray 等目标输出格式是否都支持。
7.  注入后是否会再次经过用户组、节点状态或流量过滤。
8.  用户无 Vox 权益时是否完全不输出 Vox 节点。
9.  Vox API 暂时不可用时，是否仍能正常返回自有节点订阅。

不得直接把 Vox 的 `vless://` 分享链接字符串塞进 Xboard Server
数组。应建立 `VoxSubscriptionAdapter`，将 Vox
返回的配置转换为各订阅处理器要求的 DTO/数据结构。

若原生合并不可行，降级方案是由 ProviderBridge 提供独立 VLESS
配置/订阅入口，而不是伪造 Xboard 节点数据库记录。

### 6.3 WireGuard / AmneziaWG 独立配置

建议接口（最终路由需按 Xboard 插件路由约定调整）：

``` text
GET    /api/v1/provider-bridge/config/locations
GET    /api/v1/provider-bridge/config/wireguard
GET    /api/v1/provider-bridge/config/amneziawg
GET    /api/v1/provider-bridge/devices
DELETE /api/v1/provider-bridge/devices/{device}
```

要求：

-   使用 Xboard 登录态认证。
-   校验用户套餐、地区、协议和设备权限。
-   配置内容按需从 Vox 获取。
-   敏感配置响应使用 `Cache-Control: no-store` 和 `Pragma: no-cache`。
-   不将私钥写入日志、数据库普通字段、Redis 缓存或异常追踪。
-   不在管理后台明文展示用户私钥。
-   需要考虑配置下载的访问审计，但审计日志只记录用户、地区、时间和结果，不记录配置正文。

------------------------------------------------------------------------

## 7. 统一流量账本（Shared Traffic）

### 7.1 业务目标

自有节点和 Vox 节点共用同一个 Xboard 套餐总额度。

``` text
U_total = U_self + U_vox
R = max(0, L - U_total)
```

其中：

-   `L`：Xboard 当前套餐周期总额度（统一使用 bytes）。
-   `U_self`：当前 Xboard 套餐账期内自有节点累计用量。
-   `U_vox`：当前 Xboard 套餐账期内 Vox 累计用量。
-   `R`：剩余可用流量。

### 7.2 重要限制

Vox 流量限额按 UTC 自然月；Xboard
套餐周期可能是购买日到购买日或其他周期。二者并不天然一致。

因此：

-   不得简单将 Xboard `transfer_enable` 原样写入 Vox
    `traffic_limit_gb`。
-   必须将 Vox 日流量明细与本地采样快照映射到 Xboard 当前套餐账期。
-   自有节点用量从 Xboard 原生统计获取。
-   统一使用 bytes 作为内部计算单位。
-   明确处理 UTC 月初、套餐续费、套餐重置、套餐变更和退款。
-   通过定期同步和安全余量实现最终一致性，不承诺跨系统实时原子限额。

### 7.3 建议实现

1.  每 1～5 分钟采样 Vox 流量（具体频率服从 Vox API 限流）。
2.  采集 Xboard 自有节点累计用量。
3.  写入 `ext_traffic_snapshots` 和 `ext_traffic_records`。
4.  按 Xboard 账期计算总用量和剩余额度。
5.  将剩余额度/安全余量换算成 Vox 上游限额。
6.  同时确保 Xboard 自有节点达到上限后被原生机制限制。
7.  接近额度时触发告警；达到额度时限制两类资源。
8.  定时对账，修复采样遗漏、Webhook 延迟和 API 失败。

### 7.4 Vox 自动暂停和月初恢复

Vox 达到上游月限额时可能自动 suspend，并在 UTC
月初重置/恢复。ProviderBridge 必须将 Vox 的自动状态与 Xboard
当前权益重新核对。

**禁止在 Vox 月初恢复时无条件 resume 用户。** 只有当 Xboard
用户当前套餐有效、仍有剩余额度且业务状态允许时，才能恢复。

### 7.5 共享流量的真实保证

该设计属于最终一致性方案。Vox 与 Xboard 两套系统之间存在统计延迟和 API
同步间隔，无法保证严格实时的原子级共享限额。必须使用安全余量、频繁对账、异常暂停和补偿机制降低超额风险。

------------------------------------------------------------------------

## 8. 设备管理

-   使用 Vox 原生每用户最多 5 台设备能力。
-   设备配置和密钥由 Vox 管理。
-   ProviderBridge 提供设备查询、设备重置入口。
-   必须验证设备编号和 API 语义，不能将"设备重置"误认为"删除设备"。
-   不在本地保存设备私钥。
-   设备限制应以 Vox
    实际响应为准；本地可增加展示和审计，但不能替代上游限制。

------------------------------------------------------------------------

## 9. Webhook 与异步任务

### 9.1 Webhook

已知 Vox Webhook 事件类型可能包括：

-   `user.created`
-   `user.updated`
-   `user.suspended`
-   `user.resumed`
-   `user.deleted`
-   `user.traffic_limit_reached`
-   `location.endpoint_changed`
-   `partner.low_balance`
-   `partner.balance_exhausted`
-   `partner.balance_restored`

开发时必须核对最新事件列表和签名格式。

要求：

1.  按 Vox 文档使用 HMAC-SHA256 验签。
2.  使用原始 HTTP body 验签，不要先 JSON 重编码。
3.  校验时间戳窗口（文档记录为 5 分钟，需再次核对）。
4.  使用事件 ID 去重。
5.  Webhook Controller 快速验签、持久化事件并派发队列任务。
6.  在供应商要求的时间窗口内快速返回 2xx（此前文档记录为 10
    秒内，需再次核对）。
7.  事件可能重复或乱序，处理逻辑必须幂等并以当前上游状态/本地权益为准。
8.  验签失败、处理失败和重试都要有审计记录，但不得记录密钥或配置正文。

### 9.2 队列任务建议

``` text
Jobs/
├── SyncOrderToVox.php
├── SyncUserStatus.php
├── SyncTraffic.php
├── ProcessVoxWebhook.php
├── SyncLocations.php
├── CheckVoxBilling.php
└── ReconcileProviderState.php
```

任务要求：

-   所有外部请求设置连接和总超时。
-   使用有限次数重试和退避。
-   处理 429 限流。
-   使用幂等键或数据库唯一约束防止重复执行。
-   记录请求结果摘要，不记录敏感响应。
-   Redis 队列丢失时，可依据 MySQL 状态执行补偿扫描。

------------------------------------------------------------------------

## 10. 数据库设计

所有插件业务表使用 `ext_` 前缀，与 Xboard 共用当前 Laravel 数据库连接。

### 10.1 第一批表

#### `ext_providers`

保存上游供应商配置和状态。Vox API Key
应加密存储，或使用受保护的环境变量/密钥管理方案。不得明文提交到 Git。

#### `ext_user_bindings`

建议字段：

-   `id`
-   `provider_id`
-   `xboard_user_id`
-   `external_id`
-   `provider_user_id`（中立的上游用户标识；已有 `vox_user_id` 须通过兼容迁移处理）
-   `status`
-   `last_synced_at`
-   `created_at`
-   `updated_at`

唯一约束建议：

-   `(provider_id, xboard_user_id)`
-   `(provider_id, external_id)`

#### `ext_plan_mappings`

保存 Xboard 套餐与供应商实例、资源、协议和设备权益的映射；允许无映射。
自有节点继续使用原生分组与授权机制，不要求为了接入供应商重建原生节点关系。

#### `ext_provider_locations`

保存按供应商实例隔离的地区、协议、endpoint
元数据及同步时间。不要将用户私钥或用户配置放在地区表。

#### `ext_sync_logs`

记录订单同步、用户状态同步、流量同步等任务的状态、尝试次数、错误码和时间。不得保存敏感配置正文。

### 10.2 第二批表

-   `ext_traffic_snapshots`
-   `ext_traffic_records`
-   `ext_webhook_events`

Webhook 表必须按供应商实例与事件 ID 建立去重约束，避免不同实例的事件 ID 冲突。
资源、流量采样与同步日志同样携带实例标识；新增约束须兼容迁移已有 Vox 数据。

### 10.3 第三批表

-   `ext_device_mappings`（仅在本地确实需要设备展示/审计映射时增加）

### 10.4 数据库迁移机制

已核验（`upstream/master`）：Xboard 的 `PluginManager::install()` 会自动运行
插件 `database/migrations` 目录下的迁移，记录在 **Laravel 原生 `migrations`
表**中（`runMigrations()` 调用 `$migrator->run([$migrationsPath])`）；插件
更新（`update()`）时也会再次运行增量迁移。因此**不需要**自定义
`ext_schema_migrations` 表，也不需要插件自带的 install/migrate 命令。

迁移文件放在 `plugins/ProviderBridge/database/migrations/`，使用标准 Laravel
Migration（文件名与类名对应，例如
`2026_12_01_000001_create_ext_providers_table.php` → `CreateExtProvidersTable`），
`down()` 提供 `dropIfExists` 以便回滚。

要求：

-   迁移文件名使用带时间戳的前缀，避免与主应用迁移冲突。
-   必须在当前 Xboard 的 MySQL 环境中测试索引、唯一约束、事务和迁移回滚。

------------------------------------------------------------------------

## 11. 插件目录建议

``` text
plugins/ProviderBridge/
├── Plugin.php
├── config.json
├── Contracts/
│   └── ProviderInterface.php
├── Providers/
│   └── Vox/
│       ├── VoxClient.php
│       ├── VoxProvider.php
│       ├── VoxWebhookVerifier.php
│       └── DTO/
│           ├── UserDTO.php
│           ├── LocationDTO.php
│           ├── TrafficDTO.php
│           └── ConfigDTO.php
├── Services/
│   ├── AccountManager.php
│   ├── LocationManager.php
│   ├── PlanAccessManager.php
│   ├── TrafficManager.php
│   ├── ConfigService.php
│   ├── VoxSubscriptionAdapter.php
│   ├── WebhookHandler.php
│   ├── BillingMonitor.php
│   └── OrderSyncService.php
├── Jobs/
│   ├── SyncOrderToVox.php
│   ├── SyncUserStatus.php
│   ├── SyncTraffic.php
│   ├── ProcessVoxWebhook.php
│   ├── SyncLocations.php
│   ├── CheckVoxBilling.php
│   └── ReconcileProviderState.php
├── Controllers/
│   ├── Admin/
│   ├── User/
│   └── Webhook/
├── Models/
│   ├── ExtProvider.php
│   ├── ExtUserBinding.php
│   ├── ExtPlanMapping.php
│   ├── ExtProviderLocation.php
│   ├── ExtTrafficSnapshot.php
│   ├── ExtTrafficRecord.php
│   ├── ExtWebhookEvent.php
│   └── ExtSyncLog.php
├── Database/
│   └── Migrations/
├── Commands/
│   ├── InstallCommand.php
│   ├── MigrateCommand.php
│   ├── SyncLocationsCommand.php
│   ├── SyncTrafficCommand.php
│   ├── CheckBillingCommand.php
│   └── ReconcileCommand.php
├── routes/
│   └── api.php
└── Tests/
```

此目录是建议结构，最终应服从 Xboard 当前 Plugin Loader
对命名空间、路由和文件发现的要求。

------------------------------------------------------------------------

## 12. Xboard Plugin 接入点与待核验清单

### 12.0 已核验结果（`upstream/master`，核验日期 2026-12-01）

下列 Hook 已在源码中确认存在（行号为 `upstream/master` 当前提交）。部署镜像
`ghcr.io/cedar2025/xboard:latest` 由 master 构建，开始开发前仍应通过容器内源码
（`docker compose exec xboard cat ...`）复核签名，以防镜像版本落后或领先。

| Hook | 类型 | 位置 | 签名 / 载荷 |
| --- | --- | --- | --- |
| `order.open.after` | action | `app/Services/OrderService.php:185` | `HookManager::call('order.open.after', $order)` |
| `order.cancel.after` | action | `app/Services/OrderService.php:390` | `HookManager::call('order.cancel.after', $cancelledOrder)` |
| `user.register.after` | action | `app/Services/Auth/RegisterService.php:184` | `HookManager::call('user.register.after', $user)` |
| `traffic.reset.after` | action | `app/Services/TrafficResetService.php:64` | `HookManager::call('traffic.reset.after', $user)` |
| `client.subscribe.servers` | filter | `app/Http/Controllers/V1/Client/ClientController.php:58` | `HookManager::filter('client.subscribe.servers', $servers, $user, $request)` |
| `protocol.servers.filtered` | filter | `app/Support/AbstractProtocol.php:66` | `HookManager::filter('protocol.servers.filtered', $this->filterServersByVersion())` |
| `server.users.get` | filter | `app/Services/ServerService.php:111` | `HookManager::filter('server.users.get', $users, $node)` |

补充：

-   `php artisan hook:list` 命令存在（`app/Console/Commands/HookList.php`），
    可用于在运行环境中列出已注册 Hook。
-   action 用 `$this->listen($hook, fn($payload) => ...)` 注册；filter 用
    `$this->filter($hook, fn($value, ...$args) => ...)` 注册并返回处理后结果。
-   下方旧表格中的"候选/需验证"状态已作废，以本表为准。

此前源码检索得到的候选 Hook：

  -------------------------------------------------------------------------------------------
  Hook                          预期用途                   状态
  ----------------------------- -------------------------- ----------------------------------
  `order.open.after`            订单完成后派发 Vox         候选，需在当前 commit 验证
                                同步任务                   

  `client.subscribe.servers`    合并 Vox VLESS 节点        优先候选，需验证参数和订阅处理器

  `protocol.servers.filtered`   协议基类过滤后注入节点     次级候选，需验证

  `traffic.reset.after`         套餐流量重置后的账本处理   候选，需验证

  `user.register.after`         创建本地绑定占位记录       候选，需验证

  `order.cancel.after`          订单取消后的权益补偿       候选，需验证

  `server.users.get`            用户列表过滤               暂不建议使用
  -------------------------------------------------------------------------------------------

公开插件开发资料曾显示：

-   插件主类继承 `App\Services\Plugin\AbstractPlugin`。
-   `boot()` 中注册 `$this->filter(...)` 和 `$this->listen(...)`。
-   插件 Controller 可继承 `App\Http\Controllers\PluginController`。
-   插件可以注册 Artisan Command。
-   插件可注册计划任务。

以上"公开插件开发资料"所述机制已在 `upstream/master` 源码中确认（
`AbstractPlugin`、`HookManager`、`PluginManager`、`PluginController`、
`InitializePlugins` 中间件均存在）。开发时仍需以部署镜像内的实际源码为准
（`docker compose exec xboard cat ...`），因为 `compose` 分支不含源码。

### 12.1 当前部署版本核验命令

在 Xboard 仓库根目录执行：

``` bash
git branch --show-current
git rev-parse HEAD

find app/Services/Plugin -maxdepth 2 -type f

grep -R "client.subscribe.servers" -n app plugins
grep -R "protocol.servers.filtered" -n app plugins
grep -R "order.open.after" -n app
grep -R "traffic.reset.after" -n app

docker compose exec xboard php artisan hook:list
docker compose exec xboard php artisan route:list
docker compose exec xboard php artisan list
docker compose config --services
```

必须检查实际订阅 Controller、各协议处理器、HookManager
和插件加载器源码。

------------------------------------------------------------------------

## 13. 管理后台功能规划

ProviderBridge 管理页面建议包括：

1.  **供应商设置**
    -   Vox API Base URL
    -   API Key 配置（加密/脱敏显示）
    -   连接测试
    -   上游余额状态
2.  **地区管理**
    -   从 Vox 同步地区
    -   展示地区支持的协议
    -   启用/禁用可售地区
    -   endpoint 变更状态
3.  **套餐资源映射**
    -   选择 Xboard 套餐
    -   配置自有节点组
    -   配置 Vox 地区
    -   配置协议和设备策略
4.  **用户绑定**
    -   Xboard 用户 ID
    -   Vox external_id / user ID
    -   上游用户状态
    -   最近同步时间
    -   手动重试/暂停/恢复（受权限控制）
5.  **流量监控**
    -   Xboard 账期
    -   自有节点流量
    -   Vox 流量
    -   总使用量和剩余量
    -   最后采样时间
    -   同步延迟与异常告警
6.  **Webhook 和任务日志**
    -   事件 ID、事件类型、处理状态
    -   去重结果
    -   失败原因
    -   重试操作
7.  **设备管理**
    -   用户设备列表
    -   设备编号
    -   重置操作
    -   不展示设备私钥

------------------------------------------------------------------------

## 14. 安全与可靠性要求

-   Vox API Key 不得出现在前端、Git、普通日志或错误页面。
-   敏感配置不缓存；配置响应设置 no-store。
-   Webhook 必须 HMAC 验签、校验时间戳和事件 ID 去重。
-   所有管理 API 必须验证管理员权限。
-   用户配置 API 必须验证 Xboard 登录态和当前套餐权益。
-   防止用户通过修改参数访问其他用户的 Vox external_id。
-   所有异步任务必须幂等。
-   所有外部 HTTP 请求必须有超时和错误处理。
-   处理 Vox API 限流、网络超时、余额不足和上游服务异常。
-   记录审计日志，但不记录私钥和完整配置。
-   删除上游账户必须有明确状态校验和审计。
-   数据库定期备份，插件升级前执行备份。
-   Redis 丢失后允许重建缓存；重要业务状态必须保存在
    MySQL，并有补偿扫描。
-   不要把 ProviderBridge 的关键业务状态只保存在 Redis 队列中。

------------------------------------------------------------------------

## 15. 开发阶段与交付计划

### 阶段 0：锁定运行环境和源码版本

交付：

-   Xboard `compose` 分支 commit SHA。
-   Docker Compose 服务列表。
-   MySQL 正常连接。
-   Redis 正常连接。
-   `php artisan hook:list` 输出。
-   `php artisan route:list` 输出。

验收：环境可重复启动，数据库和配置已备份。

### 阶段 1：Plugin 最小骨架

实现：

-   插件发现和加载。
-   `Plugin.php` 和 `config.json`。
-   一个受认证保护的测试 API。
-   插件 Artisan 命令。
-   插件 `database/migrations`（安装时自动运行）。
-   第一批 `ext_` 表。

验收：插件可启用、路由可访问、迁移幂等，Xboard 核心功能不受影响。

### 阶段 2：Vox API 基础接入

实现：

-   API 鉴权。
-   连接测试。
-   地区同步。
-   用户创建、查询、更新、暂停、恢复。
-   统一 DTO 和错误处理。

验收：测试环境可成功完成地区查询和测试用户生命周期。

### 阶段 3：用户绑定和订单同步

实现：

-   Xboard 用户与 Vox 用户映射。
-   订单完成 Hook。
-   异步队列任务。
-   幂等处理。
-   退款、取消、过期和套餐变更补偿。

验收：重复触发同一订单任务不会重复创建用户或重复发放权益。

### 阶段 4：套餐资源映射

实现：

-   套餐授权配置。
-   地区和协议授权。
-   自有节点组关联。
-   用户权益检查服务。

验收：不同套餐只获得被授权的资源。

### 阶段 5：VLESS 订阅适配

实现前必须先完成源码核验：

-   Hook 存在性和签名。
-   订阅数据结构。
-   VLESS Reality DTO 字段。
-   目标客户端输出格式。

验收：

-   有 Vox 权益的用户能看到授权 Vox VLESS 节点。
-   无 Vox 权益的用户看不到 Vox 节点。
-   Vox API 暂时失败不影响自有节点订阅。
-   不产生虚假的 Xboard Server 记录。

### 阶段 6：WG / AWG 配置和设备管理

验收：

-   仅有权益的用户可以获取配置。
-   配置不会被缓存。
-   私钥不写入日志。
-   第六台设备被上游正确限制或拒绝。
-   设备重置行为与 Vox API 一致。

### 阶段 7：统一流量账本

验收：

-   自有节点和 Vox 流量都正确计入 Xboard 账期。
-   处理 Vox UTC 月初重置。
-   处理 Xboard 账期与 UTC 月份不一致。
-   流量达到上限时两类资源均受限制。
-   API 延迟和采样遗漏有安全余量和补偿。
-   不发生月初无条件恢复已过期用户的情况。

### 阶段 8：Webhook、余额和运营监控

验收：

-   HMAC 验签通过/失败测试。
-   重复事件只处理一次。
-   乱序事件不会错误覆盖当前状态。
-   余额告警有效。
-   同步失败可重试。
-   MySQL 补偿任务能发现遗漏状态。

------------------------------------------------------------------------

## 16. 第一版验收标准（总表）

-   [ ] Xboard Compose 环境固定并记录 commit SHA。
-   [ ] MySQL 8.4 环境完成兼容性测试。
-   [ ] ProviderBridge Plugin 能正常加载。
-   [ ] 插件路由和权限检查正常。
-   [ ] 插件迁移可重复执行。
-   [ ] Vox API 连接和地区同步成功。
-   [ ] Xboard 用户能与 Vox 用户正确绑定。
-   [ ] 订单同步任务幂等。
-   [ ] 套餐资源映射有效。
-   [ ] 自有节点继续由 Xboard 原生系统管理。
-   [ ] Vox VLESS 合并订阅通过目标客户端测试。
-   [ ] WG / AWG 配置安全交付。
-   [ ] Vox 设备限制有效。
-   [ ] 自有节点和 Vox 流量统一核算。
-   [ ] Vox UTC 月初恢复逻辑安全。
-   [ ] Webhook 验签、去重和重试有效。
-   [ ] 上游余额告警有效。
-   [ ] Redis 队列丢失后可从 MySQL 补偿。
-   [ ] 数据库和插件文件备份、恢复演练通过。
-   [ ] 同一套产品在未安装 ProviderBridge、无扩展表和无上游配置时完整支持纯自建运营。
-   [ ] 已安装但关闭、纯自建套餐与 Provider 套餐并存均通过前后端及任务回归。
-   [ ] Provider 异常不影响纯自建业务，也不会清除历史用量或无条件恢复额度。
-   [ ] 中途停用完成远端权益处理、队列收敛和对账；重新启用不重复授权。
-   [ ] 公共契约与 DTO 不引用 Vox 专有类型；缺失能力可被后端与 UI 正确识别。
-   [ ] 替代适配器可通过注册接入且无需修改核心业务；多实例数据与任务互相隔离。
-   [ ] 核心改动清单经过核对，无 Provider 业务之外的顺带重构或接口语义变化。

------------------------------------------------------------------------

## 17. 当前项目状态与下一步

当前已知：

-   用户已选择 `cedar2025/Xboard`，部署用 `compose` 分支（纯部署配置）。
-   使用普通 Linux VPS + Docker Compose；本地开发用 Docker Compose。
-   已部署 MySQL，并已解决 Redis 连接问题。
-   Xboard 已进入可运行状态。
-   当前工作目录仍是部署分支；开发路线已调整为基于源码定制，Provider 保持
    可选（见 2.2、2.3），源码环境与构建流程尚待建立。
-   插件机制与 7 个关键 Hook 已在 `upstream/master` 源码中核验确认
    （见 12.0）。
-   已有 ProviderBridge 及管理端菜单适配代码；不再以“尚未开始实现”作为现状。
    现有代码不代表源码整合、双模式兼容或全部业务验收已经完成。

### 下一步必须先做

1.  保全当前部署目录、数据和未提交代码，记录运行版本与已完成能力。
2.  核验后端、用户端和管理端源码来源及版本匹配关系，在隔离目录建立可构建的
    源码环境，固定依赖与镜像版本。
3.  列出当前已启用的原生功能清单，先建立未安装 Provider 的运行与验收基线。
4.  核查现有 ProviderBridge 的启停、任务、账本和耦合点，按 2.3 补齐可选边界。
5.  在保留原功能的前提下逐步整合页面、接口与共享额度，并执行双模式验收。

**不得在未经容器内源码复核的情况下，直接假定 Hook 名称、参数或订阅
DTO 结构。**

------------------------------------------------------------------------

## 18. AI 编程助手协作规则

当 AI 编程助手读取本文并参与项目开发时，必须遵循：

1.  先读取实际仓库代码和当前 Git commit，不要只根据本文或上游 master
    猜测。
2.  对每个关键结论标记为：
    -   `已由当前源码验证`
    -   `由官方文档支持，待当前分支验证`
    -   `设计建议，尚未实现`
    -   `未知，需要进一步调查`
3.  不得虚构 Xboard Hook、类、方法、数据库字段、环境变量或 Vox API
    参数。
4.  对 Vox API 请求和响应，以最新官方文档为准。
5.  基于源码增量定制，保持 Provider 可选；可复用插件机制，但不以“零核心改动”
    强制新增独立页面、重复认证或运行时菜单补丁。
6.  核心修改须说明影响范围并保持模块边界；不得把 Vox 类、配置或扩展表变成
    原生业务的必需依赖，遵循 2.5 的最小改动顺序与记录要求，必须执行纯自建与
    Provider 模式回归。
7.  所有数据库变更必须提供可重复执行的迁移和回滚/恢复策略。
8.  所有外部 API 调用必须考虑幂等、超时、限流、重试和日志脱敏。
9.  所有敏感配置必须避免进入日志、前端和 Git。
10. 每个阶段先实现最小功能并提供测试，再进入下一阶段。
11. 不要一次性生成未经验证的完整大型插件。
12. 代码、配置和命令必须匹配用户当前实际部署的 Compose 版本。
13. 新增供应商遵循 2.4；公共契约、DTO、业务服务及页面不能依赖 Vox 的专属
    字段、设备限制或响应结构，不支持的能力必须明确处理。

## 19. 参考资料

开发时应重新打开并核对：

-   Xboard 仓库：<https://github.com/cedar2025/Xboard>
-   Xboard Compose 部署文档：以仓库当前 `compose` 分支文档为准。
-   Xboard 插件开发指南：以仓库当前插件文档为准。
-   Vox Partner API 文档：<https://vox-vpn.com/partner/docs>
-   Vox Partner API 页面：<https://vox-vpn.com/partner-api>

文档中记录的 API
版本、Hook、类名和行为可能随上游更新变化。实际实现必须以当前仓库 commit
和最新 Vox 文档为准。

# Vox VPN 合作伙伴 API 参考

> 原文：https://vox-vpn.com/partner-api （Partner API · v1.7.0）
> 说明：原链接 `https://vox-vpn.com/partner/docs` 为登录页，公开文档位于 `/partner-api`，本文为其完整中文翻译。

---

## 概述

Vox 合作伙伴 API 让你在 Vox 网络上运营自有品牌的 VPN。你为每个客户创建一个 **user（用户）**，并在该客户连接时请求一份可直接使用的 **WireGuard®**、**AmneziaWG** 或 **VLESS + Reality** 配置。服务器、容量与受封锁 IP 的轮换全部由我们负责。

| 项目 | 值 |
|---|---|
| Base URL | **https://api.vox-vpn.com/partner/v1** |
| 当前版本 | **1.7.0** |
| 格式 | **JSON over HTTPS（UTF-8）** |
| 版本头 | **X-Vox-API-Version** |
| OpenAPI | [**partner-api.openapi.json**](https://vox-vpn.com/partner-api.openapi.json) |

**版本策略**：API 遵循语义化版本。增量变更（新增字段、端点或过滤器）只提升 minor 版本，且永不破坏既有集成——不认识的字段忽略即可。破坏性变更会启用新的基础路径（`/partner/v2`），并提前通知。

---

## 认证

每个请求都需要在 `Authorization` 头中携带 API key。合作伙伴在后台的 *API keys* 页面创建与吊销密钥。密钥以 `vxk_` 开头，且**只显示一次**。

HTTP 头：

```
Authorization: Bearer vxk_your_secret_key
```

- **只能从你的后端调用** API。绝不要把密钥打包进移动 App、桌面 App 或网页中。
- 为不同环境（如 production、staging）使用不同密钥，这样吊销其中一个时不会造成停机。
- 密钥一旦吊销立即失效，返回 `401 invalid_api_key`。

---

## 集成流程

1. **客户注册或付费** — `POST /users`，用你自己的用户 ID 作为 `external_id`。可安全重复调用：已存在的用户会原样返回，并带 `"created": false`。
2. **客户选择节点** — `GET /locations` — 列表可缓存最多一小时；可按国家、大洲或协议过滤。
3. **客户点击连接** — `GET /users/{external_id}/config`，把返回的配置载入你的 WireGuard / AmneziaWG 客户端，或将 `vless://` 链接载入 Xray / sing-box 客户端。
4. **订阅到期或退款** — `POST /users/{external_id}/suspend` — 用户会在数秒内被断开。`POST /users/{external_id}/resume` 恢复访问。

> **连接前务必重新获取最新配置。** 当某台服务器的 IP 在某国被封锁，我们会自动把该服务器迁移到新 IP；只有新获取的配置才包含新端点。获取配置很快，且不会产生新密钥——用户在所有节点上都使用同一套密钥。

---

## 节点（Locations）

### `GET /locations`

列出你账户可用的节点。所有过滤器均为可选，且可组合使用。

| 查询参数      | 说明                                                                                       |
| --------- | ---------------------------------------------------------------------------------------- |
| country   | ISO 3166-1 alpha-2 国家代码，多个用逗号分隔：`JP,KR`                                                  |
| continent | 以下一个或多个：`asia`、`europe`、`north-america`、`south-america`、`oceania`、`middle-east`、`africa` |
| protocol  | `wireguard`、`amneziawg` 或 `vless` — 只返回支持该协议的节点                                          |
| q         | 在名称、ID 与国家代码中做不区分大小写的文本搜索                                                                |

请求示例：

```
GET /locations?continent=asia&protocol=amneziawg
```

响应示例：

```json
{
    "locations": [
        {
            "id": "hk",
            "label": "Hong Kong",
            "country": "HK",
            "country_name": "Hong Kong",
            "city": "Hong Kong",
            "continent": "asia",
            "protocols": [
                "wireguard",
                "amneziawg"
            ]
        },
        {
            "id": "jp-tokyo",
            "label": "Japan (Tokyo)",
            "country": "JP",
            "country_name": "Japan",
            "city": "Tokyo",
            "continent": "asia",
            "protocols": [
                "wireguard",
                "amneziawg"
            ]
        }
    ]
}
```

节点 ID 是稳定的，请存储下来。同一城市的第二台服务器会带后缀，例如 `jp-tokyo-2`。

---

## 用户（Users）

一个 user 就是你的一个客户。它有独立的密钥，在所有节点可用，且**最多可同时使用 5 台设备**（每台设备有自己的密钥对，见 [Configs](#configs配置)）。同一用户的所有设备共享该用户的流量额度，并且在计费上只算 **一个** 用户。

字段：

| 字段 | 类型 | 说明 |
|---|---|---|
| id | integer | Vox 用户 ID |
| external_id | string | 你侧对应该客户的 ID。1–80 字符：字母、数字及 `_ . : @ + -`。在你账户内唯一。 |
| label | string \| null | 供你自己参考的自由文本（最多 120 字符） |
| status | string | `active` 或 `suspended` |
| online | boolean | 最近 3 分钟内是否处于连接状态 |
| last_seen_at | string \| null | 最后一次 VPN 握手时间（UTC，ISO 8601） |
| last_location | string \| null | 最后一次连接的节点 |
| suspend_reason | string \| null | 被暂停时的原因：`partner`（你）、`admin`（Vox）、`traffic_limit`、`balance` 或 `trial_limit`（演示额度） |
| traffic_month | object | 当前自然月（UTC）的 `up_bytes`、`down_bytes`、`total_bytes`、`total_gb` |
| traffic_limit_gb | number \| null | 每月流量上限；`null` = 不限 |
| devices_used, max_devices | integer | 已请求过配置的设备数，以及每用户上限（5） |
| created_at, last_config_at | string | UTC 时间戳 |

| 端点                                        | 说明                                                                                                                                    |
| ----------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| `POST /users`                             | 创建用户。Body `{"external_id": "…", "label": "…", "traffic_limit_gb": 50}` — 全部可选（省略时自动生成 ID）。返回 `{"user": {…}, "created": true\|false}`。 |
| `PATCH /users/{external_id}`              | 修改 label 和/或 traffic_limit_gb（0 = 不限）。只改动你提交的字段。                                                                                      |
| `GET /users`                              | 列出用户，最新的在前。Query：`status`、`limit`（1–500，默认 100）、`offset`。返回 `{"total": n, "items": […]}`。                                             |
| `GET /users/{external_id}`                | 获取单个用户。                                                                                                                               |
| `POST /users/{external_id}/suspend`       | 断开并封禁该用户（密钥保留）。                                                                                                                       |
| `POST /users/{external_id}/resume`        | 重新启用被暂停的用户。                                                                                                                           |
| `DELETE /users/{external_id}`             | 永久删除用户及其密钥。返回 `{"deleted": true}`。                                                                                                    |
| `GET /users/{external_id}/devices`        | 用户的设备：`{"max_devices": 5, "devices": [{"device": 1, "last_seen_at", "last_location", "online", "created_at", "last_config_at"}, …]}`。 |
| `DELETE /users/{external_id}/devices/{n}` | 重置第 n 台设备：其密钥在所有服务器上被吊销，下次请求配置时会下发新的密钥对（设备丢失或更换时使用）。                                                                                  |
|                                           |                                                                                                                                       |

> 当 `external_id` 含 `@`、`+` 或 `:` 时，需要在路径中做 URL 编码。

---

## 配置（Configs）

### `GET /users/{external_id}/config`

| 查询参数     | 说明                                                                                                                                                           |
| -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| location | **必填。** 来自 `/locations` 的节点 ID                                                                                                                               |
| device   | `1`（默认）到 `5` — 该配置用于用户的哪台设备。每个设备编号有独立密钥对，因此手机和笔记本可同时连接同一节点。请求一个新编号即会创建设备。                                                                                    |
| protocol | `amneziawg`（默认）— 对深度包检测隐藏 VPN 流量；`wireguard` — 标准 WireGuard；或 `vless` — 基于 TCP 的 VLESS + Reality，用于封锁 WireGuard 系协议的网络（见 [VLESS + Reality](#vless--reality)） |
| format   | `json`（默认）；`conf` — 以 `text/plain` 返回纯 .conf 文件内容；或 `link` — 仅返回 `vless://` 分享链接（text/plain，对 vless 而言 `conf` 也返回该链接）                                        |
|          |                                                                                                                                                              |

请求示例：

```
GET /users/user-1042/config?location=hk&protocol=amneziawg
```

响应示例：

```json
{
    "account_id": 42,
    "external_id": "user-1042",
    "device": 1,
    "location": "hk",
    "location_label": "Hong Kong",
    "protocol": "amneziawg",
    "endpoint": "203.0.113.10:443",
    "config": "[Interface]\nPrivateKey = …\nAddress = 10.11.4.20/32\nDNS = 1.1.1.1\nJc = 4\nJmin = 40\nJmax = 70\nS1 = …\nS2 = …\nH1 = …\nH2 = …\nH3 = …\nH4 = …\n\n[Peer]\nPublicKey = …\nAllowedIPs = 0.0.0.0/0, ::/0\nPersistentKeepalive = 25\nEndpoint = 203.0.113.10:443\n",
    "note": "Server IPs can rotate when blocked: fetch a fresh config before connecting."
}
```

> 响应中包含用户的私钥：**不要记录日志**，只通过 HTTPS 发送给用户自己的设备，不要缓存在共享存储上。响应附带 `Cache-Control: no-store`。

---

## VLESS + Reality

某些网络——最典型的是俄罗斯的许多移动与家庭 ISP——会用深度包检测识别 WireGuard 和 AmneziaWG，并在握手后立即切断流量。这类用户请请求 `protocol=vless`。VLESS + Reality 跑在 TCP 上，看起来就像一个访问知名网站的普通 HTTPS（TLS 1.3）连接：任何没有有效凭据的探测者，都会被呈现为该网站的真实证书。

- **同一套 API，同一个用户。** 创建、暂停、恢复、删除、流量上限、用量统计与 webhook 的行为与 WireGuard 完全一致。VLESS 流量计入同样的月度流量与计费。
- **一个身份，处处可用。** 每个用户获得一个 VLESS UUID，在其 `protocols` 含 `vless` 的所有节点上都可用（`GET /locations?protocol=vless`）。用户的首次 VLESS 配置可能需要 1–3 秒。
- **即时切断。** 暂停或删除用户会在数秒内关闭其已建立的 VLESS 连接。
- **速度。** 基于 TCP，因此在良好网络下通常略慢于 WireGuard；建议作为 WireGuard / AmneziaWG 不可用时的选项，或让你的 App 自动回退到它。

请求示例：

```
GET /users/user-1042/config?location=de-frankfurt&protocol=vless
```

响应示例：

```json
{
    "account_id": 42,
    "external_id": "user-1042",
    "location": "de-frankfurt",
    "location_label": "Germany (Frankfurt)",
    "protocol": "vless",
    "endpoint": "203.0.113.20:8443",
    "config": "vless://3f2a…-…@203.0.113.20:8443?encryption=none&flow=xtls-rprx-vision&security=reality&sni=www.microsoft.com&fp=chrome&pbk=…&sid=…&type=tcp&headerType=none#Germany%20(Frankfurt)",
    "vless": {
        "address": "203.0.113.20",
        "port": 8443,
        "uuid": "3f2a…",
        "flow": "xtls-rprx-vision",
        "encryption": "none",
        "network": "tcp",
        "security": "reality",
        "sni": "www.microsoft.com",
        "fingerprint": "chrome",
        "public_key": "…",
        "short_id": "…"
    },
    "xray_outbound": {
        "protocol": "vless",
        "settings": {
            "vnext": [
                {
                    "address": "203.0.113.20",
                    "port": 8443,
                    "users": [
                        {
                            "id": "3f2a…",
                            "encryption": "none",
                            "flow": "xtls-rprx-vision"
                        }
                    ]
                }
            ]
        },
        "streamSettings": {
            "network": "tcp",
            "security": "reality",
            "realitySettings": {
                "serverName": "www.microsoft.com",
                "fingerprint": "chrome",
                "publicKey": "…",
                "shortId": "…"
            }
        }
    },
    "singbox_outbound": {
        "type": "vless",
        "tag": "proxy",
        "server": "203.0.113.20",
        "server_port": 8443,
        "uuid": "3f2a…",
        "flow": "xtls-rprx-vision",
        "tls": {
            "enabled": true,
            "server_name": "www.microsoft.com",
            "utls": {
                "enabled": true,
                "fingerprint": "chrome"
            },
            "reality": {
                "enabled": true,
                "public_key": "…",
                "short_id": "…"
            }
        }
    },
    "note": "Server IPs can rotate when blocked: fetch a fresh config before connecting."
}
```

| 字段 | 用途 |
|---|---|
| config | `vless://` 分享链接。以二维码或 deep link 形式展示——用户可在 v2rayNG、Hiddify、Streisand、NekoBox、v2RayTun、Happ、FoXray 等 Xray / sing-box 客户端中导入。非常适合 Telegram 机器人。 |
| vless | 原始连接参数，适用于你自己构建客户端配置的场景。 |
| xray_outbound | 可直接用于基于 Xray-core 的 App 的 outbound 对象（自行添加入站，如 TUN 或 SOCKS 入站）。 |
| singbox_outbound | 可直接用于基于 sing-box 的 App 的 outbound 对象。 |

Telegram 机器人：以文本 + 二维码形式发送链接

```bash
curl "https://api.vox-vpn.com/partner/v1/users/tg-123456/config?location=de-frankfurt&protocol=vless&format=link" \
  -H "Authorization: Bearer $VOX_KEY"
# → vless://…  (plain text, one line)
```

---

## 流量与上限

我们在服务器上对每个用户的流量计量（双向、所有节点）。数据大约每分钟更新一次，按 UTC 自然日保存。1 GB = 10⁹ 字节。

### `GET /users/{external_id}/traffic`

单个用户的按日明细。Query：`days`（1–90，默认 30）。

请求示例：

```
GET /users/user-1042/traffic?days=2
```

响应示例：

```json
{
    "external_id": "user-1042",
    "days": 2,
    "daily": [
        {
            "date": "2026-10-10",
            "up_bytes": 120400000,
            "down_bytes": 2310000000,
            "total_bytes": 2430400000,
            "locations": {
                "Hong Kong": 2430400000
            }
        }
    ],
    "month": {
        "up_bytes": 820000000,
        "down_bytes": 15900000000,
        "total_bytes": 16720000000,
        "total_gb": 16.72
    }
}
```

### 月度流量上限

- 创建用户时设置 `traffic_limit_gb`，或之后用 `PATCH /users/{external_id}` 修改。
- 用户达到上限时会被**自动暂停**（`suspend_reason: "traffic_limit"`），你会收到 `user.traffic_limit_reached` 事件。
- 在下个月开始（UTC）时自动恢复；或者当你把上限调到高于当前用量时立即恢复。
- 计量约每分钟运行一次，因此用户可能在被切断前略微超出上限。

---

## 用量（Usage）

### `GET /usage`

请求：

```
GET /usage
```

响应：

```json
{
    "accounts": 1250,
    "active_accounts": 1180,
    "suspended_accounts": 70,
    "max_accounts": 5000,
    "online_now": 214,
    "active_24h": 903,
    "billable_this_month": 1102,
    "month": "2026-10",
    "locations_24h": [
        {
            "location": "Hong Kong",
            "accounts": 402
        },
        {
            "location": "Japan (Tokyo)",
            "accounts": 233
        }
    ]
}
```

`billable_this_month` 统计本月（UTC）至少连接过一次的用户数，**仅用于报表**——计费基于 `active` 状态，见 [计费与额度](#计费与额度)。`/usage` 还会返回 `traffic_month` 与 `traffic_today`。

### `GET /usage/daily`

按日返回你的总流量与活跃用户数。Query：`days`（1–90，默认 30）。返回 `{"days": 30, "daily": [{"date", "up_bytes", "down_bytes", "total_bytes", "active_users"}, …]}`。

### `GET /` · `GET /changelog`

根路径返回 API 版本与你的 partner ID（可用于校验密钥是否有效）。`/changelog` 是公开的，无需密钥。

---

## 计费与额度

计费方式为**预付额度（prepaid credit）**。每个 **active** 用户（状态为 active，无论是否实际连接）都会按其处于 active 的时间持续扣费——按"月费率 ÷ 当月天数"逐日计算，大约每分钟从你的余额中扣除。暂停或删除的用户不产生费用。你的活跃用户数决定统一的一个批发价（适用于全部用户），这不是阶梯累进定价。

| 活跃用户数 | 每用户 / 月 |
|---|---|
| 1 – 999 | $1.49 |
| 1,000 – 24,999 | $0.89 |
| 25,000 – 49,999 | $0.84 |
| 50,000 – 99,999 | $0.79 |
| 100,000 – 249,999 | $0.74 |
| 250,000 – 499,999 | $0.69 |
| 500,000+ | 定制 |

**演示账户。** 新合作伙伴从**演示模式（demo mode）**开始，附带相当于 10 个用户一个月的演示额度（$14.90），扣费方式与真实额度完全一致（`GET /billing` 中会返回 `demo: true` 和一个 `trial` 对象）。演示限制：同时最多 10 个用户、累计最多创建 20 个，每用户 2 台设备，每用户 10 GB、总计 100 GB。触达限制的用户会被暂停，`suspend_reason: trial_limit`；当总量耗尽时所有用户被暂停，你会收到 `partner.trial_limit_reached`。你的客户经理会把账户切换到正式模式（`partner.live`），剩余演示额度被移除，限制不再适用。

你的余额最多可以透支到**上一次充值金额的 10%**（信用额度，`overdraft_cents`）。超过该限制时，所有活跃用户被暂停，`suspend_reason: balance`；此时 `POST /users` 和 `POST /users/{external_id}/resume` 返回 `403 insufficient_balance`。一旦充值使余额高于 $0.00，这些用户会自动恢复（`user.resumed`，`reason: balance_restored`）。额度在后台的 *Billing* 页面充值。

### `GET /billing`

请求：

```
GET /billing
```

响应：

```json
{
    "billing_mode": "credit",
    "billing_interval": "continuous",
    "balance_cents": 18250,
    "currency": "USD",
    "last_topup_cents": 50000,
    "overdraft_pct": 10,
    "overdraft_cents": 5000,
    "available_cents": 23250,
    "in_pilot": false,
    "pilot_until": null,
    "pilot_days_left": 0,
    "pilot_accounts": 10,
    "account_limit": null,
    "active_accounts": 1180,
    "rate_cents": 89,
    "custom_rate": false,
    "tier": {
        "min_accounts": 1000,
        "max_accounts": 24999,
        "rate_cents": 89
    },
    "next_tier": {
        "min_accounts": 25000,
        "max_accounts": 49999,
        "rate_cents": 84
    },
    "daily_cost_cents": 3501,
    "days_left": 6,
    "charged_month_cents": 10503,
    "total_topups_cents": 50000,
    "charged_through": "2026-11-05T14:32:00Z",
    "suspended_for_balance": false,
    "can_activate": true,
    "tiers": [
        "…"
    ]
}
```

`daily_cost_cents` 是按当前活跃用户数计算的每日成本；`available_cents` = 余额 + 透支额度；`days_left` = 可用额度 ÷ 每日成本（无扣费时为 `null`）。`charged_through` 是已扣除用量的时间点。请轮询此端点，或订阅 `partner.*` webhook，以便在余额耗尽前充值。

---

## Webhook

在后台 *Webhooks* 页面添加一个 HTTPS 端点，并选择需要的事件。我们会以 JSON Body 发起 POST，并要求在 10 秒内返回任意 2xx 响应。

| 事件 | 触发时机 |
|---|---|
| user.created | 用户被创建 |
| user.updated | label 或流量上限被修改 |
| user.suspended | 被你、Vox、流量上限或零余额暂停（reason: `partner`、`admin`、`traffic_limit`、`balance`） |
| user.resumed | 重新启用（reason: `partner`、`admin`、`monthly_reset`、`traffic_limit_raised`、`balance_restored`） |
| user.deleted | 用户被删除 |
| user.traffic_limit_reached | 月度上限用尽 — 含 `used_bytes` 与 `limit_bytes` |
| location.endpoint_changed | 某节点迁移到新 IP（通常在封锁后）。请为该节点的用户重新获取配置。 |
| partner.low_balance | 余额只够再支撑数天 — 含 `balance_cents`、`daily_cost_cents`、`days_left` |
| partner.balance_exhausted | 余额归零；所有活跃用户被暂停（`suspended_accounts`） |
| partner.balance_restored | 耗尽后已充值；被暂停用户已恢复（`resumed_accounts`） |
| partner.credit_added | 余额已充值（`amount_cents`、`balance_cents`、`method`） |
| partner.trial_limit_reached | 演示流量额度用尽 — 所有活跃用户被暂停（`used_bytes`、`limit_bytes`） |
| partner.live | 账户已从演示转为正式 |
| partner.pilot_ending | 免费试用将在数天后结束（`pilot_until`） |
| partner.pilot_ended | 免费试用已结束 — 开始按日计费 |

发送到你 URL 的请求：

```
Content-Type: application/json
X-Vox-Event: user.traffic_limit_reached
X-Vox-Event-Id: evt_3f9c…
X-Vox-Signature: t=1760140800,v1=5b2d…

{
    "id": "evt_3f9c…",
    "type": "user.traffic_limit_reached",
    "created": "2026-10-11T08:00:00Z",
    "api_version": "1.7.0",
    "data": {
        "user": {
            "external_id": "user-1042",
            "status": "suspended",
            "suspend_reason": "traffic_limit",
            "…": "…"
        },
        "used_bytes": 50012000000,
        "limit_bytes": 50000000000
    }
}
```

### 校验签名

计算 `HMAC-SHA256(secret, t + "." + raw_body)` 的十六进制值，并与签名头中的 `v1` 做**常量时间比较**。若不一致，或 `t` 距今超过 5 分钟，则拒绝该请求。请使用**收到的原始请求体**，不要重新序列化。

Node.js（Express）：

```js
app.post("/vox/webhook", express.raw({ type: "application/json" }), (req, res) => {
  const sig = Object.fromEntries(req.get("X-Vox-Signature").split(",").map(p => p.split("=")));
  const expected = crypto.createHmac("sha256", process.env.VOX_WEBHOOK_SECRET)
    .update(`${sig.t}.${req.body}`).digest("hex");
  const fresh = Math.abs(Date.now() / 1000 - Number(sig.t)) < 300;
  if (!fresh || !crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(sig.v1))) return res.sendStatus(400);
  const event = JSON.parse(req.body);
  // handle event.type …
  res.sendStatus(200);
});
```

Python：

```python
import hmac, hashlib, time

def verify(secret: str, header: str, raw_body: bytes) -> bool:
    parts = dict(p.split("=", 1) for p in header.split(","))
    expected = hmac.new(secret.encode(), f"{parts['t']}.".encode() + raw_body, hashlib.sha256).hexdigest()
    return abs(time.time() - int(parts["t"])) < 300 and hmac.compare_digest(expected, parts["v1"])
```

PHP：

```php
$raw = file_get_contents("php://input");
parse_str(str_replace(",", "&", $_SERVER["HTTP_X_VOX_SIGNATURE"] ?? ""), $sig);
$expected = hash_hmac("sha256", $sig["t"] . "." . $raw, getenv("VOX_WEBHOOK_SECRET"));
if (abs(time() - (int) $sig["t"]) > 300 || !hash_equals($expected, $sig["v1"] ?? "")) { http_response_code(400); exit; }
$event = json_decode($raw, true);
```

- **重试：** 投递失败后会在 30 秒、2 分钟、10 分钟、30 分钟、2 小时、6 小时、12 小时和 24 小时后重试。你也可以在后台手动重发任意事件。
- **顺序与重复：** 事件可能乱序或重复到达——用 `id` 去重，在顺序重要的场景下调用 API 拉取当前状态。
- 连续 200 次投递失败后该 webhook 会被关闭；在后台重新保存即可再次启用。
- 端点必须是公网 HTTPS URL；**不会跟随重定向**。

---

## 错误与限制

错误返回非 2xx 状态码和 `{"detail": "error_code"}` 形式的 JSON。请按 **code** 判断，不要按 message 判断。

| 状态码 | detail | 处理建议 |
|---|---|---|
| 400 | invalid_external_id · bad_protocol · protocol_unavailable · bad_status · bad_traffic_limit | 修正请求。 |
| 401 | invalid_api_key | 密钥缺失、错误或已吊销。 |
| 403 | account_limit_reached · account_suspended · partner_suspended · insufficient_balance · trial_traffic_limit · trial_account_limit · trial_device_limit | 当前状态下不允许（如试用账户上限）——联系客户经理。 |
| 404 | account_not_found · location_not_found | 用户不存在，或该节点未对你的账户开放。 |
| 422 | （校验错误列表） | 缺少必填参数，例如 `location`。 |
| 429 | rate_limited | 降速；短暂退避后重试。 |
| 503 | temporarily_unavailable | 指数退避重试（1s、2s、4s…）。 |

- **速率限制：** 每个合作伙伴每分钟 600 次请求（所有密钥合并计算）；配置请求每分钟 120 次。如需更高额度请联系我们。
- **超时：** 大多数调用在 100 ms 内返回。用户在新节点的首次配置请求可能需要 1–3 秒来准备服务器——客户端超时建议设为 15 秒。
- **幂等性：** `POST /users`、suspend 与 resume 都可安全重试。

---

## 代码示例

curl：

```bash
# Create (or fetch) the user
curl -X POST https://api.vox-vpn.com/partner/v1/users \
  -H "Authorization: Bearer $VOX_KEY" -H "Content-Type: application/json" \
  -d '{"external_id": "user-1042", "label": "jane@example.com"}'

# AmneziaWG config for Hong Kong as a .conf file
curl "https://api.vox-vpn.com/partner/v1/users/user-1042/config?location=hk&protocol=amneziawg&format=conf" \
  -H "Authorization: Bearer $VOX_KEY" -o user-1042-hk.conf

# VLESS + Reality share link for Frankfurt (for networks that block WireGuard)
curl "https://api.vox-vpn.com/partner/v1/users/user-1042/config?location=de-frankfurt&protocol=vless&format=link" \
  -H "Authorization: Bearer $VOX_KEY"
```

Node.js（18+）：

```js
const BASE = "https://api.vox-vpn.com/partner/v1";
const headers = { Authorization: `Bearer ${process.env.VOX_KEY}`, "Content-Type": "application/json" };

async function vox(path, init = {}) {
  const r = await fetch(BASE + path, { ...init, headers });
  const body = await r.json();
  if (!r.ok) throw new Error(`${r.status} ${body.detail}`);
  return body;
}

await vox("/users", { method: "POST", body: JSON.stringify({ external_id: "user-1042" }) });
const { config } = await vox("/users/user-1042/config?location=hk&protocol=amneziawg");
```

Python（requests）：

```python
import os, requests

BASE = "https://api.vox-vpn.com/partner/v1"
S = requests.Session()
S.headers["Authorization"] = f"Bearer {os.environ['VOX_KEY']}"

S.post(f"{BASE}/users", json={"external_id": "user-1042"}, timeout=15).raise_for_status()
r = S.get(f"{BASE}/users/user-1042/config",
          params={"location": "hk", "protocol": "amneziawg"}, timeout=15)
r.raise_for_status()
config_text = r.json()["config"]
```

PHP：

```php
$ch = curl_init("https://api.vox-vpn.com/partner/v1/users/user-1042/config?location=hk&protocol=wireguard");
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER => ["Authorization: Bearer " . getenv("VOX_KEY")],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
]);
$res = json_decode(curl_exec($ch), true);
$config = $res["config"] ?? null;
```

---

## 客户端 App

**WireGuard** 配置可配合各平台的官方 WireGuard 应用与库使用。**AmneziaWG** 配置需要支持 AmneziaWG 的客户端：AmneziaVPN / AmneziaWG 应用，或供自有 App 使用的开源库 `amneziawg-go`、`amneziawg-android`、`amneziawg-apple`。两种协议使用同一套密钥，因此你可以在受审查网络中提供 AmneziaWG，在其他场景提供 WireGuard。

**VLESS + Reality** 链接适用于基于 Xray 与 sing-box 的客户端：v2rayNG 与 Hiddify（Android），Streisand、v2RayTun、Happ 与 FoXray（iOS / macOS），Hiddify 与 NekoBox（Windows、macOS、Linux）。若为自有 App，可嵌入 Xray-core（如通过 libXray）或 sing-box（libbox），并使用接口返回的 outbound 对象。

---

## 节点列表

| id | 节点 | 国家/地区 | 大洲 | 协议 |
|---|---|---|---|---|
| au-sydney | Australia (Sydney) | AU | oceania | wireguard, amneziawg, vless |
| br-sao-paulo | Brazil (São Paulo) | BR | south-america | wireguard, amneziawg, vless |
| ca-montreal | Canada (Montreal) | CA | north-america | wireguard, amneziawg, vless |
| fr-paris | France (Paris) | FR | europe | wireguard, amneziawg, vless |
| de-frankfurt | Germany (Frankfurt) | DE | europe | wireguard, amneziawg, vless |
| hk | Hong Kong（中国香港） | HK | asia | wireguard, amneziawg, vless |
| in-mumbai | India (Mumbai) | IN | asia | wireguard, amneziawg, vless |
| id-jakarta | Indonesia (Jakarta) | ID | asia | wireguard, amneziawg, vless |
| ie-dublin | Ireland (Dublin) | IE | europe | wireguard, amneziawg, vless |
| jp-tokyo | Japan (Tokyo) | JP | asia | wireguard, amneziawg, vless |
| jp-tokyo-2 | Japan (Tokyo) 2 | JP | asia | wireguard, amneziawg, vless |
| sg | Singapore | SG | asia | wireguard, amneziawg, vless |
| kr-seoul | South Korea (Seoul) | KR | asia | wireguard, amneziawg, vless |
| se-stockholm | Sweden (Stockholm) | SE | europe | wireguard, amneziawg, vless |
| gb-london | United Kingdom (London) | GB | europe | wireguard, amneziawg, vless |
| us-ohio | United States (Ohio) | US | north-america | wireguard, amneziawg, vless |
| us-oregon | United States (Oregon) | US | north-america | wireguard, amneziawg, vless |
| us-oregon-2 | United States (Oregon) 2 | US | north-america | wireguard, amneziawg, vless |
| us-virginia | United States (Virginia) | US | north-america | wireguard, amneziawg, vless |

---

## 数据与隐私

Vox 是你终端用户数据的 GDPR 第 28 条**处理者（processor）**。我们只存储隧道运行所需的内容（你的 `external_id`、密钥对、最后握手时间、每日流量），**不存储终端用户 IP 地址或浏览数据**。完整的数据清单及保留期限、子处理者列表与数据处理协议（DPA）发布于 [vox-vpn.com/partner-dpa](https://vox-vpn.com/partner-dpa)。

---

## 更新日志

### v1.7.0 — 2026-11-06（当前）

- **演示账户**：新合作伙伴从演示模式开始，附带相当于 10 个用户一个月的演示额度，扣费方式与真实额度一致。演示限制：同时 10 个用户（累计创建 20 个），每用户 2 台设备，每用户 10 GB、总计 100 GB。`GET /billing` 中包含 `demo` 及带限制与用量信息的 `trial` 对象。
- 新增错误码：`403 trial_traffic_limit`、`trial_account_limit`、`trial_device_limit`；因演示限制被暂停的用户上报 `suspend_reason: trial_limit`。
- 新增 webhook：`partner.trial_limit_reached` 与 `partner.live`（账户从演示转为正式）。

### v1.6.0 — 2026-11-05

- 用量改为持续扣费（约每分钟一次），不再按 UTC 日一次性扣费；`GET /billing` 的 `charged_through` 为 UTC 时间戳。
- 信用额度：余额最多可透支到上次充值金额的 10%，超过后暂停活跃用户（新增字段 `overdraft_cents`、`overdraft_pct`、`available_cents`、`last_topup_cents`、`billing_interval`）。余额回到 $0.00 以上后，被暂停用户自动恢复。
- 预付合作伙伴的 `account_limit` 为 `null`：免费试用期之外没有账户数量上限。

### v1.5.0 — 2026-11-04

- 每用户最多 5 台设备：在 `GET /users/{external_id}/config` 上传 `device=1…5` 可为客户的每台设备（手机、笔记本、电视…）获取独立密钥对。同一用户的所有设备可同时在线，共享流量上限，计费上算作一个用户。
- 用户对象新增 `devices_used` 与 `max_devices`；新增 `GET /users/{external_id}/devices` 列出各设备最后连接情况，`DELETE /users/{external_id}/devices/{n}` 重置某设备（下次请求配置时下发新密钥）。

### v1.4.0 — 2026-11-04

- 预付额度计费：每个活跃用户按日从余额扣费（月费率 ÷ 当月天数）；暂停或删除的用户不产生费用。你的用户体量决定所有活跃用户的统一批发价（1–999 为 $1.49，1,000 起为 $0.89，250,000+ 降至 $0.69）。
- 新增 `GET /billing`：余额、当前费率与档位、每日成本、预计剩余天数、试用状态及完整费率表。
- 每位新合作伙伴可享 30 天免费试用（10 个用户）；试用期内不计费。
- 余额归零时所有活跃用户被暂停（`suspend_reason: balance`），且在你充值前 `POST /users` 与 `/resume` 返回 `403 insufficient_balance`；充值后自动恢复（`user.resumed`，`reason: balance_restored`）。
- 新增 webhook：`partner.low_balance`、`partner.balance_exhausted`、`partner.balance_restored`、`partner.credit_added`、`partner.pilot_ending`、`partner.pilot_ended`。

### v1.3.0 — 2026-11-02

- 新增协议 `vless`（基于 TCP 的 VLESS + Reality）：流量看起来就像访问知名网站的普通 HTTPS 连接，因此在用 DPI 封锁 WireGuard 与 AmneziaWG 的网络（例如俄罗斯）中仍可用。在 `GET /users/{external_id}/config` 上传 `protocol=vless` 请求。
- vless 配置会返回 `vless://` 分享链接（可用于 v2rayNG、Hiddify、Streisand、NekoBox、v2RayTun、Happ 等 Xray / sing-box 客户端），以及原始连接参数和可直接使用的 Xray、sing-box outbound 对象。
- `GET /locations` 在 `protocols` 中列出 vless（若该节点支持）；可用 `protocol=vless` 过滤。
- 配置端点新增 `format=link`，仅返回纯文本分享链接。
- 每个用户一个 VLESS 身份，在所有 vless 节点通用；暂停或删除用户会在数秒内断开 VLESS 会话；VLESS 流量计入流量上限与用量统计。

### v1.2.0 — 2026-10-11

- 流量计量：用户对象新增 `traffic_month`（上行/下行/总字节），`GET /usage` 增加流量汇总。
- 新增 `GET /users/{external_id}/traffic` 与 `GET /usage/daily`，提供按日流量明细。
- 每用户月度流量上限（`POST /users` 的 `traffic_limit_gb` 及新增的 `PATCH /users/{external_id}`）；触达上限时用户自动暂停，并在下月开始自动恢复。
- Webhook：`user.created`、`user.updated`、`user.suspended`、`user.resumed`、`user.deleted`、`user.traffic_limit_reached`、`location.endpoint_changed`，使用 HMAC-SHA256 签名。
- 被暂停用户开始上报 `suspend_reason`（`partner`、`admin` 或 `traffic_limit`）。

### v1.1.0 — 2026-10-10

- `GET /locations`：新增 `country`、`continent`、`protocol` 与 `q`（文本搜索）过滤器。
- 节点对象新增 `country`、`city` 与 `continent` 字段。
- 新增 `GET /partner/v1` 与 `GET /changelog` 端点；每个响应都带有 `X-Vox-API-Version` 头。
- 暂停或删除账户现可在数秒内断开其连接。
- 配置请求限制为每合作伙伴每分钟 120 次（其他端点：每分钟 600 次）。

### v1.0.0 — 2026-10-10

- 首个版本：账户（创建、列表、查询、暂停、恢复、删除）、WireGuard 与 AmneziaWG 配置、节点与用量。

---

## 给中文读者的几点提示

- 文档中的 `Hong Kong` 指中国香港地区，`Taiwan` 相关节点未出现在当前节点列表中。
- `external_id` 中的 `@` 常见于用邮箱作为用户标识的场景，记得在 URL 路径中做编码（`%40`）。
- "活跃即计费"是这套 API 最需要注意的商业逻辑：用户暂停（`suspend`）立即停止计费，比删除更安全（密钥保留，可随时 `resume`）。
- 演示模式（demo）的 10 用户 / 100 GB 总量限制容易在联调阶段被打满，压测时建议用 `traffic_limit_gb` 控制单用户消耗。

**当前路线：基于自己的 Xboard Fork 做源码定制，ProviderBridge 作为可选业务模块。**

目标是同一套后端、管理端和用户端同时支持纯自建与含 Vox 等 Provider 的运营方式。
无 Provider 时保留当前已启用的全部原生功能；启用后按套餐增加资源能力，不强制迁移所有用户。
详细开发、启停、供应商扩展与最小改动规则见 `PROJECT_SPEC.md` 的 2.2 至 2.5 节。

当前目录仍基于部署分支，尚未切换到完整源码工程。以下原则优先于后文的早期部署示例：

- 先核验后端、管理端及用户端源码的来源、版本和可构建性；不能假定编译产物就是前端源码。
- 保全现有目录、数据与未提交代码，在隔离目录建立源码环境，避免直接覆盖当前部署。
- 用户端、管理端在原页面中增量开发，复用账户、套餐、订单与支付流程。
- 复用 ProviderBridge 的 API、任务和账本代码，但核心不得无条件依赖其类、配置或数据表。
- Provider 入口依据能力和用户权益展示；未安装模块、关闭模块、套餐无映射均应可正常运行。
- 停用有存量权益的 Provider 必须处理远端权限、延迟任务和历史对账，不能只关闭开关或清空流量。
- 定制版本使用自己的固定版本镜像；同一份构建产物完成纯自建与 Provider 模式回归。
- 设计供应商中立的契约、DTO、能力描述和注册机制；Vox 是首个适配器，新增上游
  尽量只增加适配器与配置，不修改核心业务或复制整套页面。
- 按供应商实例隔离绑定、资源、缓存、任务、Webhook 与流量；不能把不同账号的
  上游 ID 混用，也不把 Vox 的设备上限、协议与统计限制固化到公共逻辑中。
- 实现优先复用已有 Hook、事件和组件；确有缺口才增加最小的中立扩展点，
  不顺带修改认证、支付规则、订单状态机、邀请佣金等无关核心业务。
- 每项核心改动记录文件、必要性、无 Provider 行为与回归范围；新增供应商用替代
  适配器验证边界，交付前检查核心差异，避免将源码定制扩大为全面重写。

不需要另起独立业务服务或维护两套产品；通过 Fork 跟踪上游，并集中维护必要的定制差异。

## **一、两种方式对比**

|对比项|Fork Xboard|新建空仓库|
|---|---|---|
|保留 Xboard 完整源码|是|需要自行导入|
|同步上游更新|方便|需要自行配置|
|开发 ProviderBridge|直接在项目内开发|需要先维护 Xboard 副本|
|后续升级维护|相对简单|相对复杂|
|推荐程度|推荐|不推荐作为主仓库|

## **二、推荐的仓库结构**

建议采用下面的方式：

**cedar2025/Xboard**

上游仓库

官方原始项目，保持不直接修改

Fork

**你的 GitHub 账号 / Xboard**

自己的仓库

基于版本对齐的源码基线开发（具体 commit 待核验；compose 仅作部署参考）

**compose**

同步上游部署配置的分支，不作为应用源码基线

**feature/provider-bridge**

当前开发分支（仍起源于部署配置，后续源码分支需另行规划）

`plugins/ProviderBridge/`

可选 ProviderBridge 模块，复用已有实现

## **三、早期部署分支操作记录（历史参考）**

本节记录早期从 `compose` 建立插件工作目录的方式，不是当前完整源码开发的操作步骤。
已有 Fork 和开发分支时，无需重复创建；实际源码分支与构建流程需在版本核验后确定。

**第 1 步：Fork 仓库**

打开：

[cedar2025/Xboard GitHub 仓库](https://github.com/cedar2025/Xboard?utm_source=chatgpt.com)

点击右上角 `Fork`，选择自己的 GitHub 账号，创建 Fork。

**第 2 步：克隆自己的仓库**

假设你的 GitHub 用户名是 `yourname`：

```
git clone -b compose https://github.com/yourname/Xboard.git

cd Xboard
```

**第 3 步：创建插件开发分支**

```
git switch -c feature/provider-bridge
```

以后 ProviderBridge 的开发都在这个分支进行。

**第 4 步：添加上游仓库**

```
git remote add upstream https://github.com/cedar2025/Xboard.git

git fetch upstream
```

检查：

```
git remote -v
```

应该看到：

```
origin    https://github.com/yourname/Xboard.git
upstream  https://github.com/cedar2025/Xboard.git
```

- `origin`：你自己的仓库。
    
- `upstream`：Xboard 原始仓库。
    

**第 5 步：提交插件代码**

```
git add plugins/ProviderBridge

git commit -m "feat: add ProviderBridge plugin"

git push -u origin feature/provider-bridge
```

## **四、后续如何同步 Xboard 更新？**

源码开发建立后，分别跟踪后端及两套前端的对应上游版本：

- 在隔离环境评估差异、迁移与依赖，选择适合的版本合入自己的定制分支。
- 同步后重新构建自己的镜像，执行原生功能和 Provider 模式回归。
- `compose` 更新只代表部署配置变化，不能代替应用源码和前端版本升级。
- 发布前记录核心、前端、Provider 模块及镜像版本，保留上一可用版本的恢复方式。

## **五、我建议你现在这样做**

**一个定制产品 + 一套原生业务 + 可选 Provider 模块。**

下一步先固定运行版本、确认完整源码来源并保全现有工作，再建立源码构建环境。
先验证没有 ProviderBridge、没有扩展表和上游凭证的纯自建基线，再接入已有模块。

Provider 已启用但套餐没有上游权益时，也必须按原生流程交付。上游故障不能被视为
“从未接入”：最近有效用量与历史账本必须保留，停用后旧任务不得重新授予权益。

本文件记录目标开发路线；源码整合与双模式兼容尚未完成，需以实际回归结果验收。

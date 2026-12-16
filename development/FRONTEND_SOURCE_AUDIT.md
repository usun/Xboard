# 固定版本的前后端源码核查记录

> 本文保留 2026-12-02 的历史核查记录，作为当前开发路线的决策依据，不代表本次重新
> 远程核查，也不保证远程分支今日仍指向相同提交。2026-12-03 已确定：Xboard 后端
> 与原生管理端仅通过插件扩展，只有 EZ-Theme 用户端继续源码开发。详见
> [项目规范第 2.2 节](../PROJECT_SPEC.md#22-开发方式与不定制核心源码的原因)。

## 结论与范围

2026-12-02 核查自己的 Fork `origin`：`https://github.com/usun/Xboard.git`。
远程 `master` 为 `d826a3b32f73bde24acce2a3ab033c6538ce121d`，与本地
`origin/master` 相同。本次结论适用于此提交及其引用的管理端子模块版本，
不推断其他分支、其他仓库或私有仓库是否存在前端源码。

| 部分 | 此提交中的内容 | 能否作为可编辑工程基线 |
|---|---|---|
| 后端 | Laravel 应用、路由、迁移、Composer 配置与 lock | 可以建立后端源码基线 |
| 用户端 | `theme/Xboard` 中的页面模板、配置与打包 JS | 可运行；不是完整前端工程 |
| 管理端 | `public/assets/admin` 子模块引用及 Blade 加载入口 | 初始化子模块后可运行；引用的是构建产物仓库 |

## 证据

### 用户端

- `theme/Xboard/dashboard.blade.php` 加载 `/theme/{{$theme}}/assets/umi.js`。
- `theme/Xboard/assets/umi.js` 是约 1.42 MB 的单个 JS 文件；同目录另有图片资源。
- 该主题还有 `config.json`、`env.js`、`env.example.js` 和 `index.html`，
  没有配套的前端工程依赖声明、组件源码和构建配置。
- 递归核查整个分支，工程依赖清单只找到根目录 `package.json`，其中只有
  `chokidar` 依赖，没有前端开发或构建脚本；也未找到 `.vue`、`.tsx`、`.jsx`
  组件及配套的 TypeScript、Vite、Webpack 或 Umi 工程配置。
- `resources/js/app.js` 只加载 `bootstrap`；`bootstrap.js` 是 Lodash、Axios
  初始化脚手架，不能据此认为已包含完整用户端。

### 管理端

- `.gitmodules` 将 `public/assets/admin` 指向
  `https://github.com/cedar2025/xboard-admin-dist.git`，并没有改为自己的 Fork。
- Git 树中的该路径是子模块，固定提交为
  `ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7`。
- 已通过 GitHub API 查看该子模块提交的根目录，包含 `assets/`、`locales/`、
  `index.html`、`manifest.json`，未包含前端工程目录与依赖声明。
- `resources/views/admin.blade.php` 通过 manifest 加载打包的 JS/CSS；这是
  页面接入模板，不是 React 组件工程。
- 所以执行 `git submodule update --init --recursive` 可补齐管理端资源，
  不会自动取得其原始 React 工程。

### README 与实际文件的边界

README 写有管理端 React + Shadcn UI、用户端 Vue3 + TypeScript + NaiveUI。
这是项目说明，不能证明此提交附带相应源码，也不能单凭 `umi.js` 文件名确认
用户端实际使用的框架。前端技术栈和版本需以找到的工程源码与锁文件为准。

## 核验方式

Git 远程查询首次发生连接重置，随后通过官方 GitHub API 核对远程分支，
确认本地缓存提交与远程一致后，再使用本地 Git 对象递归检查文件及内容。
没有把一次失败的 Git 网络请求作为“远程没有源码”的依据。

关键复核命令：

```powershell
git remote -v
git rev-parse origin/master
git ls-tree --name-only origin/master
git show origin/master:.gitmodules
git show origin/master:package.json
git ls-tree -r --name-only origin/master -- theme resources public
git ls-tree origin/master public/assets/admin
```

远程复核地址：

- `https://api.github.com/repos/usun/Xboard/branches/master`
- `https://api.github.com/repos/cedar2025/xboard-admin-dist/contents?ref=ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7`

## 对当前路线的影响

后端源码可用于只读核查插件接口，但本项目不维护核心定制分支。原生管理端使用
固定发行资源，ProviderBridge 承接运营扩展；不再将寻找原生前端工程作为实施前置条件。
用户端使用具有组件工程与构建链的 EZ-Theme，实际本地验证见
[用户端开发说明](../../EZ-Theme/README.development.md)。

不把“Fork 后端仓库”表述为已经取得完整全栈源码，不直接改打包 JS 代替工程开发。
旧源码挂载基线配置及操作说明已移除，运行镜像与插件兼容性仍须单独核验。

## cedar2025 两个独立前端仓库的追加核查

2026-12-02 按用户指定，检查 `cedar2025/xboard-user` 与
`cedar2025/xboard-admin-dist`。通过 `git ls-remote` 确认公开分支与提交，
再读取固定提交的递归 Git 树；两份 API 响应均为 `truncated: false`。
结论针对下列版本，不推断作者是否另有尚未定位的工程源码仓库。

| 仓库 | 当前公开分支与提交 | 判断 |
|---|---|---|
| `cedar2025/xboard-user` | `master`，`0fbd24ed659ca7742790f1253ae45f13e9a3e129` | 用户端发布资源，不是完整前端工程 |
| `cedar2025/xboard-admin-dist` | `main`，`ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7` | 管理端构建产物，与 Xboard 当前子模块引用一致 |

### xboard-user

完整文件树只有以下资源及其目录：

```text
assets/images/background.svg
assets/umi.js
assets/umi.js.br
assets/umi.js.gz
config.json
env.example.js
index.html
```

没有 `package.json`、依赖锁文件、`src`、组件源码或构建配置；
`.br` 与 `.gz` 是压缩交付资源，不能视为额外的工程源码。
仓库名字不带 `dist`，但内容仍是发布产物。

还核对了其与自己 Fork 中用户主题的版本关系：

| 位置 | `umi.js` 字节数 | Git blob 哈希 |
|---|---|---|
| 独立 `xboard-user` 上述提交 | 1414104 | `a966e46d9e641a873cdb2fec158ee8993919f067` |
| `origin/master` 的 `theme/Xboard/assets/umi.js` | 1420663 | `391d5f03bdbc9c81d2c1cb7caee0cc0726dd1746` |

两者内容不同，不能认定为同一份构建。差异不直接证明不兼容，但未完成接口、
页面与部署格式验证前，不直接覆盖当前主题或宣称可无缝替换。

### xboard-admin-dist

递归文件树包含 `index.html`、`manifest.json`、`locales/*.js`，以及
`assets/` 下带哈希的 JS、CSS、字体和编辑器 worker 文件。
没有 `package.json`、锁文件、`src`、React/TypeScript 组件或构建工程。
其中 `ts.worker-*.js` 是构建后的资源，不是 TypeScript 页面工程源码。

该仓库当前主分支提交与 Xboard 子模块固定提交相同，可以作为现有管理端的
版本固定运行资源，但不能因此认定已找到可构建的管理端源码。

### 本记录的适用边界

这两个仓库可用于确认已核查版本的原版页面资源，不是本项目的源码开发目标。
未来上游资源变化时重新评估兼容性；当前不复制管理端、不覆盖原生打包文件，
不因后端源码可用而恢复已放弃的全栈定制路线。

复核命令与远程地址：

```powershell
git ls-remote https://github.com/cedar2025/xboard-user.git
git ls-remote https://github.com/cedar2025/xboard-admin-dist.git
git ls-tree -l origin/master theme/Xboard/assets/umi.js
git ls-tree origin/master public/assets/admin
```

- `https://api.github.com/repos/cedar2025/xboard-user/git/trees/0fbd24ed659ca7742790f1253ae45f13e9a3e129?recursive=1`
- `https://api.github.com/repos/cedar2025/xboard-admin-dist/git/trees/ef5f43da335092cbff8fdf0ad7ff9b4d92d7d0d7?recursive=1`

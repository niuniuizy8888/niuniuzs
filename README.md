# 牛牛助手 · MacCMS10 独立插件版 v2.0.1

给**未集成牛牛助手**的苹果CMS v10 站点使用。不修改任何核心文件，通过 MacCMS 自带的插件机制（应用 → 插件）启用、禁用、卸载。
（已经在用「整合版」CMS 包的站点，后台已自带牛牛助手，**不要**再装本插件。）

## 功能
- 后台一级菜单「牛牛助手」，位置紧跟「首页」：首页、牛牛助手、系统……
- 启用时自动向 CMS「首页 → 自定义菜单配置」补入 `牛牛助手,nnzs/index`，保留其他菜单及已有入口名称、顺序，不重复添加；禁用或卸载时移除此入口，重新启用时恢复。后台文件改名后仍可访问。
- 子页面包括概览、资源推荐、影视海报、自动替换、采集任务、异步采集和助手设置，顶部右上角提供「联系TG客服」入口。资讯采集入口暂时隐藏，已有任务继续按原配置运行。
- 资源推荐提供影视 / X 分类导入，以及「选择分类 → 采集设置 → 确认保存 → 开始采集」四步向导。支持选择分类、绑定已有视频分类、保留或更换播放器、设置线路名称；预览不写入，确认时统一保存，失败回滚。
- 配置完成后可采集今日 / 本周 / 全部内容，单独添加定时任务，或操作此资源的云端异步任务（登记、开始、暂停、继续、停止、重新采集、查询进度）。异步任务需要公网可达的回调地址。
- 同步与异步采集均沿用 CMS 的入库匹配规则。官方 `v2024.1000.4045` 包默认仅按演员、导演判重；这两项为空时，不同影片可能被合并更新。使用前请在 CMS「采集参数配置」中按需要勾选片名等匹配条件，助手不会自动改写这些设置。
- 页面显示服务端返回的使用站点数量；未提供数量时显示暂未获取，不以 0 代替。
- 保留并完善自动替换（`api.php/auto/replace` 兼容商店 worker 推送、`api.php/auto/autoreplace` 定时拉取服务端 `replist` 自动替换，后台「自动替换」页支持开关控制、大库延迟命中检测与分片流式 JSONL 备份、一键替换、一键执行全部待替换、手动预览、备份一键回滚，以及宝塔计划任务一键 Shell 脚本生成器）、影视海报预览/回滚与定时接口（`api.php/auto/poster`）、采集任务宝塔一键脚本、异步采集进度条与自动轮询、一键体检与视频判重规则一键修复、运行口令管理与备份文件清理。
- 支持独立插件在线更新与一键回滚：概览页支持「检查更新」、「一键在线升级」与「升级记录一键回滚」，拉取 `{服务端}/update/macplugin/{version}.zip`（附 `.sha256` 或 `X-Store-SHA256` 校验）及 `nnzs_manifest.json`（`layout=addon`）逐文件验签，更新前自动备份、保留配置与启用状态、同步 `application/` 并刷新缓存，失败自动回滚。可使用 `php scripts/build-update-zip.php` 构建升级包、`php scripts/test-plugin.php --site=/站点路径` 执行回归校验。
- 商店广告位默认开启，位于页面导航与站点使用数量下方、采集内容上方，图片拉伸填满广告位；设置向导中不展示。
- 对外接口（**不加额外鉴权**，与原插件一致，只校验口令 auth_key）：
  - `api.php/auto/test`、`api.php/auto/replace`、`api.php/auto/autoreplace`、`api.php/auto/poster`、`api.php/auto/update`
  - `api.php/auto/rsync`：异步采集入站，商店 worker 用请求头 `X-Nnzs-Token: <auth_key>` 推送 JSON；GET 带口令返回 pong
  - `api.php/auto/heartbeat`：异步采集心跳（插件版新增，供服务器 crontab 调用）
- 站点标识 siteid 为随机值，**不由后台密码派生**

## 环境要求
- 苹果CMS v10（官方 magicblack/maccms10；新版 view_new 后台与旧版 view 后台都兼容）
- 已在官方 `v2024.1000.4045`、`v2026.1000.4057` 的 Docker 环境验证安装与功能回归（PHP 7.4、MySQL 8.0）。
- PHP 7.4 及以上（含 PHP 8.5），需 curl、json、openssl 扩展。对于 PHP 7.3.32，也已在 `2022.1000.3023`（ThinkPHP 5.0.24）验证插件启用、初始化、后台模板及分类向导。
- 服务器能访问商店 `https://api.niuniucms.cc`
- PHP 进程（如 www）对以下目录**可写**：`addons/`、`application/`（启用时要复制文件进去）、`application/extra/`、`application/data/`、`runtime/`、`static/player/`

## 安装
1. 把压缩包里的 `addons/niuniuzs` 整个目录上传到站点根目录的 `addons/` 下（最终路径：`站点根/addons/niuniuzs/info.ini`）。
2. 设置属主/权限，例如：`chown -R www:www addons/niuniuzs`
3. 后台 → 应用 → 插件（应用市场的本地插件列表）找到「牛牛助手」，点「启用」。
4. 刷新后台，顶部菜单出现「牛牛助手」（在「首页」后面），进入后按提示完成「初始化」（生成口令 auth_key，可选导入分类、接入资源站、向商店登记）。
5. 异步采集心跳（可选）：在「异步采集」页可看到心跳地址，加到服务器 crontab，每小时一次，例如：
   `0 * * * * curl -s -H "X-Nnzs-Token: 你的口令" https://你的域名/api.php/auto/heartbeat`

> 启用时插件框架会把 `addons/niuniuzs/application/` 下的文件复制到站点 `application/`：
> `admin/controller/Nnzs.php`、`admin/controller/Auto.php`（旧地址 admin.php/auto/* 跳转）、`api/controller/Auto.php`、
> `common/service/nnzs/*`、`data/nnzs/theme/*`。这些文件官方 MacCMS10 里都没有，框架的冲突检测保证不会覆盖已有文件。

后台页面直接读取插件的 `tpl/`，公共头尾自动使用当前后台的 `view_new` 或 `view`，无需手工复制模板。已适配官方 `v2026.1000.4057` 的新版后台、会话令牌及 ThinkPHP 5.0 模板语法；操作按钮统一使用带令牌的 POST，广告图片按统一高度拉伸铺满广告位。接入播放器后立即刷新前台播放器配置。

旧包提示找不到 `application/admin/view/nnzs/index.html` 或 `Call to undefined function raw()` 时，先在「应用 → 插件」禁用牛牛助手，将修复包内的 `addons/niuniuzs/` 完整覆盖到站点同名目录，重新启用，再从后台清理模板缓存。重新启用会把新的控制器复制到实际运行目录。请用「禁用」保留现有配置和口令。

分类向导兼容官方 MyISAM 分类 / 采集接口表，保存失败时撤销本次新增记录并恢复绑定和播放器配置。配置资源站时，助手从采集地址提取协议、域名和端口，优先读取 `/api.php/fapi/type/` 的视频分类。新建子类会按源站层级复用或补建父类，只有勾选的分类会绑定采集。未提供此接口的站点继续使用原采集地址的 `ac=list` 分类。

在「资源推荐」顶部打开「导入影视分类」或「导入 X 分类」，可在「分类来源」选择资源站或通用模板。预览后勾选所需分类并确认，这两个入口只导入本站视频分类。

## 权限
- 创始人（ID=1）可使用全部功能。
- 其他管理员：拥有「应用/插件管理」权限即可使用（核心权限树 auth.php 不改动，所以权限树里没有单独的牛牛助手节点）。

## 禁用 / 卸载
- **禁用**：后台 → 应用 → 插件 → 禁用。菜单消失，复制到 `application/` 的文件被删除；配置与异步采集状态保留，重新启用后继续可用。
- **卸载**：点「卸载」。会删除：插件目录 `addons/niuniuzs`、`application/extra/maccms.php` 中的 `nnzs` 配置段（含口令）、复制到 `application/` 的全部插件文件、`application/data/nnzs/`（异步采集状态等）、`runtime/nnzs_*` 锁文件；菜单随之消失。
  会保留：已添加的采集接口、播放器、分类绑定、定时采集任务（都是标准 MacCMS 数据，不依赖本插件），以及 `application/data/backup/nnzs/` 下的操作前备份。
- 卸载后商店端仍保留本站登记信息，如需注销请联系商店。

## 与整合版的差异
- 配置存放在 `application/extra/maccms.php` 的 `nnzs` 段；禁用时保留，卸载时仅清除该段，不影响其他 CMS 配置。
- 心跳定时任务不写入核心「定时任务」（核心定时任务只认内置类型），改为服务器 crontab 调用 `api.php/auto/heartbeat`。
- 支持独立插件专用在线升级包（`layout=addon`）：在概览页点「检查更新」/「一键在线升级」，也可手工先禁用插件、覆盖 `addons/niuniuzs/` 后重新启用。
- 后台入口改名（如 admin.php → xxx.php）不影响使用；对外接口固定走 `api.php`（如改过 api 入口名，在商店端登记时注意）。

## 海报更新报 SQLSTATE[42000] / 1064

旧版 `application/admin/controller/Auto.php` 的 `autoposter()` 把豆瓣 ID、图片地址和推荐等级直接拼进 SQL。商店海报没有豆瓣 ID 时，语句会以 `WHERE vod_douban_id=` 结束，触发 `near '' at line 1`；图片地址含单引号也会破坏旧版 SQL。旧版还写死了 `mac_` 表前缀。

本仓库的 `Poster` 服务使用参数绑定，过滤空值、非正整数和不合法的图片地址；展示的可匹配数量与实际更新使用同一份有效数据，更新条数按实际影响的影片行数统计。备份失败会中止，批量更新异常会回滚。

- **当前独立插件版**：按上面的升级步骤更新插件并重新启用，确认站点 `application/common/service/nnzs/Poster.php` 已更新；只覆盖插件目录而不重新启用，运行文件仍可能是旧版。
- **仍在使用旧版 `auto/autoposter`**：先备份 `application/admin/controller/Auto.php`，在站点根目录执行 `git apply --check /补丁路径/legacy-autoposter.patch`，检查通过后再执行 `git apply /补丁路径/legacy-autoposter.patch`。补丁见 [patches/legacy-autoposter.patch](patches/legacy-autoposter.patch)，只替换 `autoposter()`，保留其余旧版功能；检查不通过时不要强行覆盖整个控制器。
- **maccms10_niuniuzs 整合版**：当前 `Auto.php` 已将旧入口重定向到 `nnzs/posterapply`，不适用上述旧版补丁，也不要重复安装独立插件。如果仍看到相同错误，请核对服务器实际文件与仓库版本，并查看报错中的 SQL 和文件行号。

海报没有有效豆瓣 ID 时会跳过，不会凭片名或空 ID 覆盖影片；全部被跳过时更新 0 条属于正常结果。数据库报错还可能有其他原因，仅凭错误编号不能确定站点运行的是哪一版。

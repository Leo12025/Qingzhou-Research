# 轻舟调研

轻舟调研是一套基于 ThinkPHP 8 的自托管问卷与考试平台。后端提供问卷、考试、答卷、统计、导出、审批、权限与租户管理能力；管理端和答卷端使用零依赖静态 JavaScript（DOM API + ES5 风格）实现，不引入前端构建链。

## 功能特性

- 问卷管理：可视化草稿、丰富题型、题型互转、逻辑规则、校验规则、版本、发布审批与渠道短链；题目、逻辑或考试配置等实质内容变更的重新发布会生成新短链，旧短链会提示并自动跳转，重复发布或仅调整样式、截止时间、访问限制等设置不会换链。
- 答题体验：富文本、图片上传、灯箱预览、草稿自动保存、移动端适配、密码与访问限制；单选/多选题可设置“其他”选项，由答卷人自行填写内容。
- 考试能力：限时、及格分、随机题序、自动判分、人工阅卷、成绩单、结果释放、防作弊事件与最大尝试次数；仅高级团队可用。
- 高级功能：租户中心按团队开通高级团队，同时解锁考试模式与企微投放；普通团队保留问卷、表单、投票与查询能力，前台提供版本差异展示。
- 数据消费：队列聚合统计、答卷筛选、CSV/Excel/Word 导出、异步导出任务、签名下载链接。
- 查询模式：导入 CSV/XLSX，支持单元格图片、关键字查询、默认/隐藏条件、渠道规则、自定义展示列与标题模板，可用于准考证信息和成绩查询。
- 租户中心：由安装期配置指定的平台管理员管理全平台设置（含注册方式）、用户、团队与成员，支持平台级团队合并与拆分的可选数据迁移；团队中心由团队 owner 管理本团队资料、用户、成员和注册令牌；写操作写入审计日志。
- 注册方式：开放注册、不开放注册；不开放时必须使用注册令牌。邀请码与注册链接使用同一令牌，支持过期与次数限制，并绑定团队，注册后直接进入该团队。
- 答卷样式：平台级背景色、字体、字号、颜色、字间距和对齐方式，通过短链接口下发并由答卷页应用。
- 权限与审计：团队角色（viewer/analyst/editor/owner）、敏感字段脱敏、导出权限与操作日志。

## 界面预览

以下截图来自本地验收环境，展示首页团队版本对比、管理端概览和问卷编辑器的实际界面。

![首页团队版本对比](docs/screenshots/home-plans.png)

首页直接说明普通团队与高级团队的能力边界，考试模式与企微投放归入高级功能。

![管理端数据概览](docs/screenshots/admin-overview.png)

管理端首页汇总问卷状态、回收趋势与最近问卷，便于快速了解团队数据情况。

![问卷编辑器](docs/screenshots/admin-editor.png)

问卷编辑器提供题型面板、可视化画布、问卷设置与逻辑配置；已发布问卷显示“更新发布”，题型面板不再展示内部优先级字样。

## 环境要求

- PHP 8.1+（代码使用 `readonly` 等 PHP 8.1 语法）
- Composer 2
- MySQL 5.7+ 或 MySQL 8.0+
- PHP 扩展：`pdo_mysql`、`mbstring`、`zip`、`json`、`fileinfo`
- Web 服务器：Nginx 或 Apache，站点根目录指向 `public/`

本地开发可使用 ThinkPHP 内置服务器；生产环境请使用 Nginx/Apache + PHP-FPM。

## 安装部署

```bash
git clone <repository-url> wj
cd wj
composer install --no-dev --optimize-autoloader
```

先创建空数据库，并确保运行时目录可写：

```bash
mysql -uroot -p -e "CREATE DATABASE surveyhub DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mkdir -p runtime public/uploads
chmod -R 775 runtime public/uploads
```

启动应用后访问 `/install`：

```bash
php think run
```

浏览器打开 `http://localhost:8000/install`，按向导完成环境检查、数据库配置、迁移和首个平台管理员创建。安装成功后会写入 `runtime/install.lock`，安装入口随即失效。

也可以使用命令行安装：先在 `runtime/settings.php` 写入下表配置项，再执行迁移。

```bash
php think migrate:run
```

页面安装会把全部应用配置写入 `runtime/settings.php`（已忽略提交，权限 `0600`），包括数据库连接、应用密钥和首个平台管理员用户名；数据库密码含特殊字符时也无需手工转义。文件由安装向导生成，请勿提交到版本库。

浏览器访问：

- 管理端：`http://localhost:8000/admin`
- 答卷短链：`http://localhost:8000/s/{share_hash}`

生产环境请将 Web 根目录指向 `public/`，并将所有不存在的文件请求重写到 `public/index.php`。务必在 `runtime/settings.php` 中关闭调试：

```php
'APP_DEBUG' => false,
'APP_ENV' => 'production',
```

## 升级流程

已安装环境更新代码时，先在服务器完成文件更新，再访问 `/upgrade`。升级向导只执行数据库迁移，不会重写 `runtime/settings.php`、不会创建管理员，也不会改写 `runtime/install.lock`。

升级入口要求平台管理员登录；未登录会跳转到 `/admin`。升级过程会持有 `runtime/upgrade.lock`，避免并发重复迁移。

```bash
# 1. 更新代码（Git 或部署平台的 upgrade 流程）
# 2. 检查迁移状态
php think migrate:status

# 3. 如需手工迁移，也可直接执行；与 /upgrade 页面等价
php think migrate:run
```

升级前请备份数据库以及 `runtime/settings.php`、`runtime/install.lock`。

## 配置说明

所有应用配置集中在 `runtime/settings.php`，该文件由安装向导生成并已被忽略提交；项目不保留环境变量文件。

`runtime/settings.php` 主要配置项：

| 配置项 | 说明 |
| --- | --- |
| `APP_DEBUG` | 生产环境设为 `false` |
| `APP_ENV` | 环境名称，例如 `production` |
| `DB_TYPE` / `DB_DRIVER` | 数据库类型，通常为 `mysql` |
| `DB_HOST` / `DB_PORT` | 数据库地址与端口 |
| `DB_NAME` / `DB_USER` / `DB_PASS` | 数据库名、账号和密码 |
| `DB_CHARSET` | 建议使用 `utf8mb4` |
| `DB_PREFIX` | 表前缀，可留空 |
| `JWT_SECRET` | JWT 签名密钥，至少 32 字节，请随机生成 |
| `JWT_ALG` | 签名算法，默认 `HS256` |
| `JWT_TTL` | Token 有效期（秒），默认 `7200` |
| `APP_KEY` | 应用密钥，建议 32 字节随机值 |
| `PLATFORM_ADMIN_USERNAMES` | 仅用于迁移初始化 `users.is_platform_admin`，多个用户名用英文逗号分隔 |
| `DEFAULT_LANG` | 默认语言，默认 `zh-cn` |

可用 `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` 生成 `JWT_SECRET` 与 `APP_KEY`。旧部署升级时，请将原有配置一次性写入 `runtime/settings.php` 后再删除旧的环境变量文件；`setting()` 仍兼容读取历史 `runtime/installed.php`，但不再读取系统环境变量。

平台管理员身份由 `users.is_platform_admin` 标识，迁移时按 `PLATFORM_ADMIN_USERNAMES` 初始化一次，之后在租户中心维护；团队 owner 无法修改平台管理员账号。

管理端登录凭证通过 HttpOnly Cookie `wj_admin_token` 承载，前端不再将 JWT 写入 `localStorage`；退出登录会清除该 Cookie。

答题会话令牌通过 HttpOnly Cookie `wj_answer_sessions` 按短链保存，接口路径不再携带令牌；前端仅保留答题缓存，不再持久化会话令牌。

上传文件保存在 `public/uploads/`，附件访问通过签名 URL 控制；请勿将该目录直接开放为静态文件列表。生产环境应禁止 HTML 上传，并对上传目录强制下载与安全响应头，例如 Nginx：

```nginx
location ^~ /uploads/ {
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Disposition "attachment" always;
}

location ~* \.(js|css)$ {
    add_header Cache-Control "public, max-age=31536000, immutable" always;
}
```

## 快速使用

1. 打开管理端 `/admin`，注册首个账号。注册时会自动创建团队，该账号为团队 owner。
2. 进入“问卷管理”创建问卷，配置题型、校验规则、逻辑与访问设置。
3. 发布问卷后，在“渠道与分享”创建渠道并复制短链。
4. 答卷人打开短链填写；答卷数据进入统计与答卷明细。
5. 在统计页按渠道、时间、地区、状态筛选，并创建异步导出任务。
6. 期末考试类问卷可在“阅卷中心”评分，成绩单按释放策略展示。
7. 需要查询场景时，创建“查询模式”问卷，导入 CSV/XLSX，配置关键字列、隐藏/默认条件、渠道规则和展示列。
8. 平台管理员在“租户中心”配置平台设置、注册方式、全平台用户、团队与成员；团队 owner 在“团队中心”管理本团队资料、已有成员和注册令牌，不能在团队内新增用户。
9. 平台管理员可在“租户中心 → 团队管理”合并或拆分团队。默认仅调整成员归属；合并可勾选同时迁移问卷与附件数据，并可决定是否保留源团队（不保留时需无残留数据）；拆分可勾选带走所选成员在团队内的记录及其创建的问卷。唯一键冲突会跳过并阻止删除源团队。

### 注册方式

在“租户中心 → 平台设置”中选择：

- `open`：开放注册，任何人可注册；携带注册令牌时直接加入令牌所属团队。
- `closed`：不开放注册，用户必须填写有效注册令牌才能注册并加入团队。

邀请码和注册链接是同一种注册令牌的两种使用方式：令牌明文仅在生成时显示一次，可复制为注册码，也可复制为带 `register_token` 参数的注册链接。注册链接会自动预填令牌、展示“将加入团队”；新用户注册成功后以 `editor` 角色进入该团队。已注册用户可通过同一链接输入用户名、当前密码和令牌直接加入团队，不会重复创建账号；若已是该团队成员则不会再次消费令牌。令牌消费与成员加入/账号创建在同一事务内完成。

历史配置中的 `invite`、`link` 会在读取和升级迁移时归一化为 `closed`；历史令牌不再区分类型，均可继续用于注册。

### 答卷页自定义样式

在“租户中心 → 平台设置”中编辑答卷样式：背景色、字体、字号、字体颜色、字间距、对齐方式。保存后短链页会自动应用新样式，无需重新发布问卷。

### 图片与附件

- 支持格式：PNG、JPG/JPEG、GIF、WebP；单文件最大 10MB。答题端富文本插图每题最多 5 张，仅富文本题支持上传。
- 上传凭证：管理端通过 `POST /api/v1/uploads/sign` 获取凭证并回调 `/api/v1/uploads/callback`；答题端通过 `POST /api/s/sessions/{token}/uploads/sign` 获取凭证并回调对应会话地址。凭证有效期 10 分钟，绑定团队、归属对象以及答题会话/题目，回调时二次校验，避免跨团队或跨题目写入。
- 存储路径：文件写入 `public/uploads/team/{团队ID}/{YYYYMMDD}/{随机名}.{扩展名}`。读取统一走 `/api/v1/attachments/{id}/download` 签名链接，默认 1 小时有效；导出任务的下载链接为一次性签名 URL，首次消费后失效。
- 富文本图片：保存时只接受 `data-attachment-id` 形式的引用，不接受裸 `/uploads/...` 路径；没有附件 ID 的 `<img>` 会被清洗移除。答题端和查询模式渲染时再按附件 ID 换取签名 URL。
- 图片预览：答题端点击富文本图片可打开灯箱预览；查询模式支持导入 XLSX 单元格图片，按行列坐标对应到数据行，并在查询结果中以签名图片展示。
- 生命周期：附件与题目、选项、问卷、成功页或答题会话建立引用；取消引用后会清理无人引用的孤儿文件。团队合并/拆分时，只有勾选数据迁移才会携带附件。
- 部署要求：生产环境不要开放 `public/uploads/` 目录浏览，并应限制该目录的直接静态访问，仅通过签名下载入口提供文件。

## 项目结构

```text
app/
  controller/api/         v1 管理端 API 与 s 答题端 API
  service/                业务逻辑（问卷、考试、统计、导出、查询、租户等）
  middleware/             认证、幂等、CORS、TraceId
  exception/              统一 API 异常
config/                   应用、数据库、缓存、文件系统等配置
database/migrations/      Phinx 迁移
public/
  index.php               前端控制器
  static/admin/           管理端静态资源
  static/answer/          答卷端静态资源
  static/home/            首页静态资源
  uploads/                运行时上传目录（不提交）
route/app.php             路由定义
tools/                    辅助脚本
迭代.md                    迭代计划与验收记录
问卷调查平台开发文档.md      接口与产品说明
```

## 开发与检查

```bash
# PHP 语法检查
find app -name '*.php' -print0 | xargs -0 -n1 php -l

# 空白与差异检查
git diff --check

# 迁移状态
php think migrate:status

# 禁用 API 检查（应无输出）
grep -R -n -E 'innerHTML|outerHTML|insertAdjacentHTML|document\.write|eval\(|new Function' public/static
```

前端静态资源使用自动版本号：`index.html` 中的 `?v=__ASSET_VERSION__` 由 `route/app.php` 根据同目录 `app.js` 与 `styles.css` 的内容哈希在响应时替换，无需手工修改版本号。页面 HTML 返回 `Cache-Control: no-cache`，JS/CSS 可长期缓存。

## 发布前检查清单

- `runtime/settings.php` 未被提交，权限为 `0600`，且生产环境使用独立强随机 `JWT_SECRET` 与 `APP_KEY`。
- `APP_DEBUG=false`，错误详情不对外暴露。
- Web 根目录指向 `public/`，`runtime/` 与 `public/uploads/` 可写但不提交内容。
- 已执行 `php think migrate:run`，`php think migrate:status` 显示全部为 `up`。
- 已检查上传目录不会被 Web 服务器直接目录浏览。
- 管理端与答卷端资源版本号已更新。
- 注册方式、平台管理员账号与审计日志符合部署要求。

## 文档

- 接口与数据模型：`问卷调查平台开发文档.md`
- 迭代范围与验收记录：`迭代.md`

## 许可证

本项目基于 ThinkPHP 8 构建，遵循 Apache 2.0 开源协议。详见 `LICENSE.txt`。

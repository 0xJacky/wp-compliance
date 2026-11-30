# Compliance

WordPress 插件：阿里云手机号认证，文章、评论、昵称与图片的发布审核，历史内容扫描，以及保留原链接的图片打码。

插件通过阿里云两项服务工作：号码认证服务 PNVS 的短信认证，和内容安全增强版。两者都需要你自己开通并付费。插件只提供技术手段，**装上它不等于网站已经合规**，也不构成法律意见。

![审核任务列表](docs/images/review-tasks.png)

## 功能

- **手机号认证**：评论前弹窗验证中国大陆手机号，首次验证自动创建订阅者账号。手机号加密保存；验证码有会话、号码、IP、全站四层频率限制。管理员、作者等账号不能单凭短信登录。
- **发布前审核**：文章和页面点击发布后先进入待审，标题、摘要、正文、图片都没有风险才真正发布，定时发布同样适用。检查失败或结果不完整时保持待审。块编辑器里实时显示进度。
- **评论与昵称**：评论一律待审，机器结果显示在 WordPress 原生评论列表中，由人批准。用户昵称和简介在修改时检查。
- **图片**：画面与图中文字（OCR）分别检查。超长图切片，HEIC / HEIF / AVIF 转 JPEG，GIF 逐帧或抽帧。
- **历史扫描**：扫描公开的文章、页面、评论、资料和媒体库，只出报告，不改变公开状态。可断点续跑、暂停和重试。
- **人工复核**：逐条说明原因，可批准、隐藏、恢复，所有操作留痕。人工结论绑定内容版本，内容改动后重新审核。
- **图片打码**：实色遮挡、马赛克、高斯模糊，原图、缩略图和 OSS 上的副本一起替换，链接不变，原版备份在网站公开目录之外。

![图片打码](docs/images/image-redaction.png)

## 要求

- WordPress 6.6+，PHP 8.2+，MySQL 8.0（需要 `GET_LOCK` 和生成列；MariaDB 未测试）
- PHP 扩展：mysqli、mbstring、sodium、JSON、OpenSSL、cURL；图片打码和图片转换需要 Imagick
- 正式环境必须使用 HTTPS
- 已开通的阿里云 PNVS 短信认证与内容安全增强版

频率限制使用 Web 服务器给出的 `REMOTE_ADDR`，不信任任何转发头。站点在 CDN 或反向代理后面时，要先在 Web 服务器上还原真实 IP（如 nginx 的 `real_ip` 模块），否则所有访客会共用同一份额度。

## 安装

1. 从 [Releases](https://github.com/0xJacky/wp-compliance/releases/latest) 下载 `compliance-x.y.z.zip`，备份网站后在「插件 → 安装插件 → 上传插件」上传并启用。插件初始为关闭状态。
2. 在「认证与审核 → 服务设置」填写 RAM 子账号的 AccessKey，以及 PNVS 赠送的签名和模板 Code（模板参数为 `code`、`min`）。
3. 发布并在 WordPress 设置中指定隐私政策页面。隐私政策里要写明手机号和待审内容会发送给阿里云。
4. 勾选「启用认证与发布审核」。建议先在测试站走一遍真实短信和真实审核。

RAM 子账号只需以下权限，不要使用主账号密钥：

- `dypns:SendSmsVerifyCode`、`dypns:CheckSmsVerifyCode`
- `yundun-greenweb:TextModerationPlus`、`yundun-greenweb:ImageModeration`、`yundun-greenweb:DescribeUploadToken`

凭据用 WordPress 安全盐派生的密钥加密保存，不回显。**迁移或恢复站点时，数据库和 `wp-config.php` 里的安全盐要一起带走**，丢失安全盐后已保存的凭据和手机号密钥都无法解密。

## 后台队列

默认由 WP-Cron 每分钟处理一批。访问量低或内容多的站点建议运行常驻调度，示例见 [contrib/wp-compliance-queue.service](contrib/wp-compliance-queue.service)，并行数和间隔在后台调整。

```bash
wp --url=https://example.com compliance scan   # 开始历史扫描（只出报告）
wp --url=https://example.com compliance work   # 处理一批，约 45 秒以内
```

隐藏内容时插件会清理 WordPress 对象缓存。整页缓存可以监听 `compliance_content_changed($kind, $id, $url)`。

## 发送到外部的数据

| 数据 | 接收方 | 时机 |
| --- | --- | --- |
| 手机号、验证码 | 阿里云 PNVS | 访客请求和校验验证码 |
| 文章、评论、昵称、简介等文字 | 阿里云内容安全（上海） | 发布、提交、修改，或历史扫描 |
| 图片及图中识别出的文字 | 阿里云内容安全及其临时存储 | 上传、发布，或历史扫描 |

草稿、私有文章和修订版本不会自动送审。已标记为垃圾的评论不送审。图片送检使用审核服务的临时存储，不写入你的 OSS。

## 已知边界

- 不审核音频、视频、PDF、Office 文件和第三方嵌入页面，报告会标为需要人工核对。
- 有上传权限的账号和 WP-CLI 上传的图片先保存、后检查：检查完成前图片已经可以通过地址访问。没有上传权限的访客上传的图片先检查再保存。
- 直接改数据库或绕过 WordPress 保存流程的代码，不在保证范围内。
- 图片报告「标记为已复核」不会删除图片文件。要全网撤下，需要自己处理 OSS 对象、缩略图、引用和 CDN。
- 机器审核会误报也会漏报。历史扫描和频繁发布都会产生云端费用，全量扫描前请先确认资源包和预算告警；后台的每日短信上限不是阿里云账单的硬上限。
- 停用或删除插件不会删除 `jyc_` 开头的数据表和选项，需要时自行清理。

## 开发

```bash
python3 dev/init.py
docker compose -f dev/compose.yaml up -d
docker compose -f dev/compose.yaml exec -T wordpress php /tests/bootstrap.php
scripts/run-tests.sh
```

站点在 <http://localhost:18082>，管理员为 `compliance_admin`，密码在 `tests/admin-password`。`dev/mock-provider.php` 模拟阿里云并阻断其他外部请求，短信验证码固定为 `654321`，只在 `WP_ENVIRONMENT_TYPE=local` 且 `JYC_LOCAL_TEST=1` 时加载，不进安装包。测试会清空插件的数据表，只能在这个本地站点运行。

改动 `plugin/assets/` 后运行 `python3 scripts/build-admin-assets.py` 更新带指纹的副本，再用 `python3 scripts/package.py` 打包。

本地测试使用模拟响应，通过不代表真实云端服务、短信和 OSS / CDN 链路可用。

安全问题请看 [SECURITY.md](SECURITY.md)。

## 许可

[GPL-2.0-or-later](LICENSE)

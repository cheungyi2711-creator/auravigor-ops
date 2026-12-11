# 在 SiteGround 部署「小翼带着AuraVigor杀进美国了」

本项目使用 PHP 和 SQLite，适合部署到独立子域名，例如 ops.example.com。登录页和工作台可以切换中文、英文，工作台横幅同时显示中文和荷兰语。数据库中的业务日期与周次按上海时区计算。

## 1. 准备目录和运行环境

在 Site Tools 为专用子域名开启 HTTPS，确认其实际网站根目录。将发布包中的目录按下图上传，保留同级关系。下面的路径以 ops.example.com 为例，请换成自己的主机路径。

~~~text
/home/customer/www/ops.example.com/
  public_html/           ← 放入发布包 public/ 里的所有文件，包括隐藏文件
  app/                   ← 发布包 app/ 目录
  bin/                   ← 发布包 bin/ 目录
  private/               ← 初始化自动创建，只有站点运行账号需要访问权限
~~~

每次升级只更新 public_html、app 和 bin 的程序文件。private 包含真实数据库和历史备份。需要改用其他数据位置时，将 AURA_DATA_DIR 配置为私有目录的绝对路径，并让 Web PHP、初始化、备份和恢复命令使用同一个值。默认目录可以直接使用。

使用 PHP 8.1 或以上版本、PDO SQLite、OpenSSL 和 PHP 会话；SQLite 版本须为 3.27 或以上。建议选用主机仍提供安全更新的 PHP 版本。在 Site Tools 的 PHP Manager 中确认网站版本，并通过 SSH 检查定时任务实际使用的 PHP。下面的命令只输出版本和扩展状态。

~~~sh
cd /home/customer/www/ops.example.com
command -v php
php -r 'echo "PHP ",PHP_VERSION,PHP_EOL; foreach (["pdo_sqlite","openssl","session"] as $ext) { echo $ext," ",(extension_loaded($ext) ? "OK" : "missing"),PHP_EOL; } if (extension_loaded("pdo_sqlite")) { echo "SQLite ",(new PDO("sqlite::memory:"))->query("SELECT sqlite_version()")->fetchColumn(),PHP_EOL; } if (extension_loaded("openssl")) { echo "AES-256-GCM ",(in_array("aes-256-gcm",openssl_get_cipher_methods(),true) ? "OK" : "missing"),PHP_EOL; }'
~~~

使用站点本地磁盘存放工作数据库。SQLite WAL、文件锁和恢复时的原子替换都依赖本地文件系统。若 PHP 与 SSH 使用同一个站点账号，初始化脚本创建的私有目录权限为 0700，文件默认权限为 0600。公开目录仅包含入口与静态资源。工作台横幅储存在 app 目录，通过登录后的请求加载。[SiteGround 的 SQLite 支持说明](https://www.siteground.com/kb/is_sqlite_supported)

## 2. 创建登录账号与密码库

在站点目录的 SSH 终端运行下面的命令，按提示输入至少 12 个字符的登录密码。用户名可自行替换，密码可使用最多 72 个 UTF-8 字节。脚本在隐藏输入模式读取密码，已有数据库会阻止重复初始化。

~~~sh
php bin/init.php xiaoyi
~~~

部分 SSH 环境会限制 PHP 调用终端的隐藏输入功能。在 Bash 中可使用下面的标准输入方式。密码在提示时输入，命令历史、进程参数和文件中都不会写入这个密码。

~~~sh
read -r -s -p '输入登录密码：' aura_login_secret
echo
printf '%s\n' "$aura_login_secret" | php bin/init.php xiaoyi
unset aura_login_secret
~~~

浏览器通过子域名的 HTTPS 地址登录，打开「密码库」并设置独立解锁密码。请在个人密码管理器中保存这把独立密码，恢复快照后仍然需要它。记录正文使用 AES-256-GCM 加密，业务表与其他记录可被具有数据库文件读取权限的人访问。退出网站会关闭密码库解锁状态。主站闲置 30 分钟会退出，密码库闲置 10 分钟会重新上锁。

站点对动态页面发送禁止缓存的响应头。若该域名曾经托管其他页面，可在 Site Tools 清除一次旧的动态缓存。上线验收时，先正常登录打开工作台，再用无痕窗口访问同一地址及 `/?p=vault`。两个地址都应显示登录页。登录后打开密码库应要求创建或输入独立解锁密码。[SiteGround 动态缓存说明](https://www.siteground.com/kb/siteground-dynamic-caching-configuration)

## 3. 每周自动备份一次

先手工运行一次，确认输出本周的快照文件名。

~~~sh
php bin/backup.php
~~~

在专用子域名的 **Site Tools → Devs → Cron Jobs** 建立一条每周任务。时分按该主机调度器显示的时区执行。以下示例为每周日 03:15。

| 设置 | 示例 |
| --- | --- |
| 分、时、日、月、星期 | 15 3 * * 0 |
| Command | php /home/customer/www/ops.example.com/bin/backup.php |

若 SSH 检查得到特定的 PHP CLI 路径，可在 Command 开头使用该绝对路径。定时任务每次成功后会输出文件名；可在 Site Tools 填写通知邮箱来接收执行结果。上线时需要在实际主机创建这条任务。[SiteGround 定时任务设置](https://www.siteground.com/kb/manage-cron-jobs)

每周最多保留一个按上海时区 ISO 周编号命名的快照，如 private/backups/ops-2026-W50.sqlite。同一周重复运行会校验已有文件；若刚手动备份过，下次全新快照在下一个自然周生成。脚本用 SQLite 的 VACUUM INTO 读取一致的数据，校验数据库完整性和外键后才轮换，保留最近 **4 个周快照**。执行期间仍可使用工作台。业务记录和加密的密码库都包含在快照内。[SQLite 快照文档](https://www.sqlite.org/lang_vacuum.html)

主机内的周备份与工作数据库共享存储。若需要防范主机或账号整体损失，可通过 SFTP 将已校验的周快照下载到自己控制的加密存储中。离站副本包含完整业务数据，应限制读取权限。公开网站目录、公共分享链接和邮件附件都不适合保存这类副本。会话目录和活动数据库的 WAL 日志无需随快照传输。

## 4. 从备份恢复

恢复会替换目标站点当前的全部数据。先核对站点、周次和文件名，选择好恢复时间。下面的命令使用 private/backups 内已经存在的具体快照。

~~~sh
cd /home/customer/www/ops.example.com
php bin/restore.php ops-2026-W50.sqlite
~~~

脚本等待当前请求结束并短暂锁定应用，校验快照后再替换数据库。已有的健康数据库会先保存到 private/backups/before-restore.sqlite，下次恢复会更新这份回退副本。恢复后要重新登录。检查一条已知业务记录并用对应的独立密码打开密码库，以确认恢复的是目标周次。

在全新主机或工作库已经损坏时，上传程序，选择一个全新的私有目录。在其 backups 子目录放入一个完整的周快照，直接执行同一条恢复命令即可。恢复脚本会创建运行目录，不需要先创建空账号。确认新目录的数据后再切换站点流量。

## 5. CPU、文件数量与本地预览

页面由 PHP 按请求生成，业务记录集中存入同一个 SQLite 文件，一条订单、一件商品或一名达人都只增加数据行。静态资源随程序一次上传。线上运行无需 Node 服务、前端构建工具或常驻队列。磁盘上另有少量锁文件、会话文件、备份和数据库运行中的临时日志。过期会话由 PHP 回收，周备份也会清理过久的会话文件。每周完整性校验会读取整个快照，建议将该任务放在录入较少的时段。

素材库每次上传保存一个原文件，视频直接按原文件提供预览和下载。达人视频和参考视频都可以直接上传。从原视频预览打开参考视频库，可以查看并上传与该原视频关联的参考视频。自营素材、AI 素材、脚本文件和 Brief 文件上传时需选择商品。素材原文件保存在 `private/videos/`，数据库周备份包含文件索引和关联。迁移或备份素材时，也要通过 SFTP 同步该私有目录。单文件上限为 64 MB，可用大小还取决于主机 PHP 的上传限制。需要完整使用该额度时，将 `upload_max_filesize` 设置为 `64M`，`post_max_size` 设置为至少 `66M`。

开发环境可使用本机 PHP CLI 启动预览。先在源码目录完成独立的本地初始化，再运行以下命令。生产环境通过 SiteGround 的 HTTPS 服务提供页面。

~~~sh
php -d upload_max_filesize=64M -d post_max_size=66M -S 127.0.0.1:18435 -t public
~~~

预览账号和密码仅供本机试用。上传发布包时只使用上面列出的程序目录，并在正式站点单独创建登录账号和密码库。若要迁移已有真实业务记录，请按恢复流程传输校验通过的数据库快照。

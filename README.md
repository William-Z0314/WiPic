<div align="center">

# Wi-Pic 图床

**轻量、高速、安全加固的现代化自托管图片与视频图床系统**

[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![SQLite3](https://img.shields.io/badge/SQLite3-WAL%20%2B%20mmap-003B57?style=flat-square&logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![APCu](https://img.shields.io/badge/Cache-L1%20%2B%20APCu-18181B?style=flat-square)](https://www.php.net/manual/en/book.apcu.php)
[![Zero Dependencies](https://img.shields.io/badge/Dependencies-Zero%20Framework-10B981?style=flat-square)](#架构与性能)
[![API](https://img.shields.io/badge/API-RESTful%20%2F%20EasyImages%202.0-2563EB?style=flat-square)](#api-快速接入)

[核心特性](#核心特性) · [架构与性能](#架构与性能) · [快速部署](#快速部署) · [API 快速接入](#api-快速接入) · [安全机制](#安全纵深防护) · [测试验证](#测试与基准)

</div>

---

## 简介

**Wi-Pic 图床（WiPic）** 是一套面向个人开发者与小型团队打造的自托管图片与媒体托管平台。项目采用原生 **PHP 7.4+** 与 **SQLite3** 构建，无需安装 MySQL、Redis 或第三方 Composer 依赖，解压即可运行；同时内置 **Studio 风格明暗双主题界面**、**L1/APCu 双层缓存**、**细粒度用户组配额**、**加密相册分享** 以及兼容 **EasyImages 2.0** 的 RESTful API。

---

## 核心特性

| 模块 | 能力亮点 |
| :--- | :--- |
| **极速上传工作台** | 支持拖拽、点击、剪贴板粘贴（`Ctrl+V` / `Cmd+V`）与多文件批量并发上传；一键生成 **URL / Markdown / HTML / BBCode** 多格式外链 |
| **图片与视频托管** | 支持 `JPG / PNG / GIF / WebP / BMP / SVG` 与 `MP4 / WebM / MOV / MKV` 等主流视频；内置缩略图按需生成、可选压缩质量、文字/图片水印 |
| **相册与加密分享** | 按相册归类管理资源；支持生成独立分享链接、可选访问密码校验与有效期控制，公开图片广场支持分页与多维度排序 |
| **用户组与配额体系** | 内置 `Guest / User / VIP1 / VIP2 / VIP3` 分级策略，可独立控制总容量、单图/单视频上限、视频上传权限、单次批量数与每日 API 额度；支持邀请码注册 |
| **现代化 Studio UI** | 参考 Linear / Immich 的克制中性色设计系统，零闪烁（Zero-Flash）浅色/深色自动切换，完整适配桌面端与移动端抽屉导航 |
| **全功能管理后台** | 站点概览统计、用户与用户组管理、图片/视频审核清理、API 密钥与调用审计日志、邀请码签发、水印与压缩全局配置 |
| **RESTful API v1** | 同时兼容 `token` + `image`（EasyImages 2.0 规范）与 `X-API-Key` + `file` 标准调用，开箱对接 PicGo、Typora、ShareX 与自动化脚本 |

---

## 架构与性能

Wi-Pic 针对单机高并发场景做了完整链路优化，在极低资源占用下保持毫秒级响应：

```mermaid
flowchart LR
    Client["浏览器 / PicGo / API 客户端"] --> Nginx["Nginx (静态直出 + FastCGI Microcache)"]
    Nginx --> Static["/uploads & /assets (1y Immutable + SVG Sandbox)"]
    Nginx --> PHP["PHP 7.4-FPM + OPcache"]
    PHP --> Cache["L1 静态内存 + L2 APCu 版本化缓存"]
    Cache --> SQLite["SQLite3 (WAL + 128MB mmap + 32MB Page Cache)"]
```

### 目录结构

```text
WiPic/
├── index.php                  # 首页快速上传工作台
├── upload.php                 # 批量上传与多格式链接汇总
├── square.php                 # 公开图片与视频广场
├── manage.php                 # 个人文件与相册管理
├── share.php                  # 相册公开 / 加密分享页
├── profile.php                # 个人中心（配额 / API Key / 安全）
├── api.php                    # 内置交互式 API 参考文档
├── view.php                   # 安全文件访问代理（路径白名单）
├── admin/                     # 独立管理后台与管理接口
├── api/v1/                    # RESTful API（upload / list / delete / album / share / key / user）
├── application/               # 缩略图生成（thumb.php）与哈希删除（del.php）
├── assets/                    # 零构建原生 CSS 设计系统与前端运行时 JS
├── config/                    # SQLite3 初始化、核心业务、L1/APCu 缓存与安全防护
├── includes/                  # 公共布局、零闪烁主题引导与内联 SVG 图标集
├── deploy/                    # 生产级 Nginx 配置与 PHP-FPM / OPcache / APCu 调优模板
└── tests/                     # PHP 7.4 兼容性检查、单元/集成测试、E2E 与基准测试
```

---

## 快速部署

### 环境要求

- **PHP**：`7.4+`（需启用扩展：`sqlite3`、`gd`、`fileinfo`、`mbstring`；生产环境推荐启用 `opcache` 与 `apcu`）
- **Web 服务器**：Nginx + PHP-FPM（推荐）或 Apache（已自带 `.htaccess`）
- **目录权限**：Web 进程用户对 `data/` 与 `uploads/` 具备读写权限

### 方式一：本地 1 分钟体验

```bash
git clone https://github.com/William-Z0314/WiPic.git
cd WiPic
php -S 127.0.0.1:8080
```

打开浏览器访问 `http://127.0.0.1:8080`，首次访问时系统会自动初始化 `data/images.db` 并生成初始管理员凭证。

### 方式二：生产环境（Nginx + PHP-FPM）

1. 将代码部署至 `/var/www/wipic` 并设置权限：

```bash
git clone https://github.com/William-Z0314/WiPic.git /var/www/wipic
chown -R www-data:www-data /var/www/wipic
```

2. 参考仓库内置的生产配置模板：
   - Nginx 虚拟主机与安全阻断规则：[`deploy/nginx-pic.conf`](deploy/nginx-pic.conf)（将 `pic.example.com` 替换为你的域名与证书路径）
   - PHP-FPM 进程池与 OPcache / APCu 调优：[`deploy/php-fpm-tuning.conf`](deploy/php-fpm-tuning.conf)

3. 重载服务并访问站点完成首次初始化：

```bash
nginx -t && systemctl reload nginx
systemctl reload php7.4-fpm
```

> [!IMPORTANT]
> **首次安装管理员凭证**
> 首次运行会自动生成高强度随机管理员密码，写入 `data/INSTALL_CREDENTIALS.txt`（文件权限 `0600`）。请通过服务器终端查看该文件，登录 `/admin/login.php` 修改站点 URL、管理员密码与基础配置后**立即删除该凭证文件**。

---

## API 快速接入

### 认证方式

| 方式 | 传递位置 | 适用场景 |
| :--- | :--- | :--- |
| **Form Token（兼容 EasyImages 2.0）** | `POST` 表单字段 `token` | PicGo、Typora、ShareX 等桌面工具 |
| **HTTP Header** | `X-API-Key: <your-api-key>` | 服务端集成、自动化脚本与 CI/CD |
| **浏览器会话** | Cookie + `X-CSRF-Token` | 站内 Web 工作台同源请求 |

### 核心接口一览

| 方法 | 路径 | 说明 |
| :--- | :--- | :--- |
| `POST` | `/api/v1/upload.php` | 上传图片或视频（文件字段支持 `image` 或 `file`） |
| `GET` | `/api/v1/list.php` | 分页查询公开文件列表（支持 `page`、`per_page`、`order_by`、`order_dir`） |
| `POST` | `/api/v1/delete.php` | 鉴权删除指定文件 |
| `GET` | `/application/del.php?hash={hash}` | 使用上传返回的删除凭证快速删除文件 |
| `GET / POST` | `/api/v1/album.php` | 相册列表、创建、重命名与归档操作 |
| `GET / POST` | `/api/v1/share.php` | 创建相册分享、密码校验与分享状态管理 |
| `GET / POST` | `/api/v1/key.php` | API 密钥管理与轮换 |
| `GET / POST` | `/api/v1/user.php` | 用户资料、配额查询与密码修改 |

### 调用示例

<details open>
<summary><strong>cURL 上传</strong></summary>

```bash
# 方式一：X-API-Key 请求头
curl -X POST "https://pic.example.com/api/v1/upload.php" \
  -H "X-API-Key: your-api-key" \
  -F "file=@./example.png"

# 方式二：EasyImages 2.0 兼容表单字段
curl -X POST "https://pic.example.com/api/v1/upload.php" \
  -F "image=@./example.png" \
  -F "token=your-api-key"
```

成功响应示例：

```json
{
  "result": "success",
  "code": 200,
  "url": "https://pic.example.com/uploads/2026/05/a1b2c3d4.webp",
  "srcName": "example.png",
  "thumb": "https://pic.example.com/application/thumb.php?img=/uploads/2026/05/a1b2c3d4.webp",
  "width": 1920,
  "height": 1080,
  "file_size": 102456,
  "del": "https://pic.example.com/application/del.php?hash=..."
}
```

</details>

<details>
<summary><strong>Python (requests)</strong></summary>

```python
import requests

resp = requests.post(
    "https://pic.example.com/api/v1/upload.php",
    headers={"X-API-Key": "your-api-key"},
    files={"file": open("example.png", "rb")},
    timeout=30,
).json()

if resp.get("result") == "success":
    print("Direct URL:", resp["url"])
    print("Thumbnail :", resp["thumb"])
```

</details>

<details>
<summary><strong>PicGo 自定义图床插件（web-uploader）配置</strong></summary>

```json
{
  "url": "https://pic.example.com/api/v1/upload.php",
  "paramName": "image",
  "jsonPath": "url",
  "customBody": "{\"token\":\"your-api-key\"}"
}
```

</details>

---

## 安全纵深防护

- **上传与内容安全**：真实 MIME 检测 + 后缀白名单 + SVG 恶意脚本清洗，Nginx 直出 SVG 自动附加 `Content-Security-Policy: sandbox`
- **认证与防爆破**：全站 CSRF Token 校验、HTTP Security Headers（CSP / HSTS / `X-Frame-Options` / `X-Content-Type-Options`）、登录与接口分级限流（APCu 优先，SQLite / 文件降级）
- **访问隔离**：严格路径白名单防止目录穿越，生产级 `.htaccess` 与 `deploy/nginx-pic.conf` 双重阻断 `data/`、`config/`、`.db` 及 `uploads/` 内脚本执行
- **外链防护**：支持基于 `Referer` 的域名白名单配置与按用户/密钥粒度的每日调用限额控制

---

## 测试与基准

项目内置完整的零外部依赖自动化测试套件（PHP 7.4 兼容性检查 + 数据库/缓存/安全单元测试 + Python 端到端功能与安全回归）：

```bash
# 运行完整测试套件
bash tests/run_all.sh

# 运行性能与并发基准测试
python3 tests/benchmark.py
```

---

<div align="center">

Made with precision for self-hosted media · **Wi-Pic 图床**

</div>

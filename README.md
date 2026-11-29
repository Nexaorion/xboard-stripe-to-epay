# xboard-stripe-to-epay

专为 [XBoard](https://github.com/cedar2025/Xboard) 设计的 [stripe-to-epay](https://github.com/Nexaorion/stripe-to-epay) 支付插件。

相比 XBoard 内置的通用 EPay 插件，本插件在下单时自动读取订单对应的 **真实套餐名称 + 订阅周期** 与 **XBoard 用户邮箱**，并安全透传给 `stripe-to-epay` 收银台展示与锁定。

## 特性

- **真实商品名称展示**：自动读取 `Order -> Plan` 名称与周期（月付 / 年付 / 一次性 / 流量重置等），支持自定义商品名称模板，告别收银台只显示一串订单号。
- **用户邮箱透传与锁定**：自动读取 `Order -> User` 邮箱并通过 `customer_email` 传给 `stripe-to-epay`，收银台订单摘要展示邮箱并强制锁定不可修改，同时写入 Stripe Checkout Session 与网关后台订单记录。
- **多协议全兼容**：
  - `v1_mapi`（推荐）：V1 服务端 `POST /mapi.php`（MD5），邮箱与签名不暴露在浏览器跳转 URL 中。
  - `v1_submit`：V1 `GET /submit.php` 跳转下单（MD5）。
  - `v2`：V2 服务端 `POST /api/pay/create`（RSA2 双向签名验签）。
- **独立命名空间**：插件代码为 `stripe_to_epay`（支付方式名 `StripeToEpay`），与 XBoard 内置核心插件 `epay` 完全隔离，可共存。

## 安装方式

### 方式一：XBoard 后台直接上传 ZIP（推荐）

1. 从本仓库 [Releases](../../releases) 下载 `StripeToEpay.zip`（或直接下载本仓库源码 ZIP）。
2. 进入 XBoard 管理后台 **插件管理 -> 上传插件**，上传 ZIP 包。
3. 在插件列表中找到 **Stripe to EPay**，点击 **安装** 并 **启用**。

### 方式二：手动克隆到插件目录

在 XBoard 根目录下执行：

```bash
git clone https://github.com/Nexaorion/xboard-stripe-to-epay.git plugins/StripeToEpay
```

随后进入 XBoard 管理后台 **插件管理**，找到 **Stripe to EPay**，点击 **安装** 并 **启用**。

## 配置说明

在 XBoard 管理后台 **支付配置 -> 添加支付方式** 中，接口文件选择 `StripeToEpay`：

| 配置项 | 必填 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `url`（支付网关地址） | 是 | - | `stripe-to-epay` 网关公网地址，如 `https://pay.example.com` |
| `protocol`（接口协议模式） | 否 | `v1_mapi` | `v1_mapi`（V1 服务端 MD5，推荐）/ `v1_submit`（V1 跳转 MD5）/ `v2`（V2 RSA2） |
| `pid`（商户 ID） | 是 | - | `stripe-to-epay` 后台商户管理中的 PID |
| `key`（V1 通信密钥） | V1 必填 | - | 商户的 MD5 密钥 |
| `merchant_private_key` | V2 必填 | - | 商户自生成的 PKCS#8 RSA 私钥（对应公钥填入 `stripe-to-epay` 商户配置） |
| `platform_public_key` | V2 必填 | - | `stripe-to-epay` 商户密钥弹窗中的「平台公钥」 |
| `type`（支付渠道代码） | 否 | 空 | 对应 `stripe-to-epay` 的 `epay_type`（如 `stripe`、`alipay`、`wxpay`、`card`），留空则展示全部启用方式 |
| `product_name_template` | 否 | `{plan_name} ({period})` | 商品名称模板，可用占位符见下表 |
| `send_customer_email` | 否 | `1` | `1` 开启透传并锁定用户邮箱，`0` 关闭 |

### 商品名称模板占位符

- `{plan_name}`：套餐名称（如 `Pro 套餐`）
- `{period}`：订阅周期（`月付` / `季付` / `半年付` / `年付` / `两年付` / `三年付` / `一次性` / `流量重置`）
- `{order_type}`：订单类型（`新购` / `续费` / `升级` / `流量重置`）
- `{app_name}`：XBoard 站点名称
- `{trade_no}`：XBoard 订单号

示例：`[{app_name}] {plan_name} - {period}` → `[MyCloud] Pro 套餐 - 年付`

## 兼容性要求

- XBoard：`>= 1.0.0`（支持插件系统与 `PaymentInterface`）
- `stripe-to-epay`：支持 `customer_email` 订单透传与收银台邮箱锁定版本
- PHP：`>= 8.1`（V2 RSA2 模式需要 PHP `openssl` 扩展）

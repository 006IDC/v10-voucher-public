## 代金券 v3.0.2（正式版）

本次将已经验证的同版本安装包转为正式版。安装内容和 SHA-256 保持不变，已安装用户无需重复安装。

**[下载安装包 six_voucher-3.0.2.zip](https://github.com/006IDC/v10-voucher-public/releases/download/v3.0.2/six_voucher-3.0.2.zip)** · [安装说明](https://github.com/006IDC/v10-voucher-public/blob/main/docs/INSTALLATION.md) · [兼容范围](https://github.com/006IDC/v10-voucher-public/blob/main/docs/COMPATIBILITY.md)

只保留一套同类代金券插件。升级前核对旧版钩子。

将安装 ZIP 的内容解压到 V10 根目录下的 `public/plugins/`，保留包内的 `addon/` 目录。进入后台「应用列表」安装并确认已启用。

入口文件应为 `public/plugins/addon/six_voucher/SixVoucher.php`。

安装包现已包含 `addon/` 目录。请勿再解压到 `public/plugins/addon/`。

同一插件从 3.0.1 升级时，先备份原目录和数据库，按上面的目录覆盖本插件文件，在后台选择「本地升级」，核对版本和原配置。不要卸载重装或替换整个分类目录。

已在 V10 10.7.5 隔离环境验证新装、启停和从 v3.0.1 本地升级。用附件 `SHA256SUMS.txt` 核对安装 ZIP。GitHub 自动生成的 Source code 仅供查看源码。

<?php

namespace addon\six_voucher\service;

use think\facade\Db;

final class Schema
{
    public const PROGRAM = 'addon_six_voucher_basic_program';
    public const GRANT = 'addon_six_voucher_basic_grant';
    public const USE = 'addon_six_voucher_basic_use';

    public static function install(): void
    {
        self::assertCompatible();
        $prefix = config('database.connections.mysql.prefix') ?: 'idcsmart_';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $prefix)) {
            throw new \RuntimeException('无效数据库表前缀');
        }
        $tables = [
            self::PROGRAM => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(120) NOT NULL, face_cents BIGINT UNSIGNED NOT NULL,
                start_at BIGINT UNSIGNED NOT NULL, end_at BIGINT UNSIGNED NOT NULL,
                product_ids TEXT NOT NULL, created_at BIGINT UNSIGNED NOT NULL',
            self::GRANT => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                program_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL,
                active_order_id BIGINT UNSIGNED NULL, issued_at BIGINT UNSIGNED NOT NULL,
                UNIQUE KEY one_per_client(program_id,client_id), UNIQUE KEY one_per_order(active_order_id),
                KEY client_lookup(client_id,id)',
            self::USE => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                grant_id BIGINT UNSIGNED NOT NULL, order_id BIGINT UNSIGNED NOT NULL,
                item_id BIGINT UNSIGNED NOT NULL, order_cents BIGINT UNSIGNED NOT NULL,
                discount_cents BIGINT UNSIGNED NOT NULL, status VARCHAR(16) NOT NULL,
                created_at BIGINT UNSIGNED NOT NULL, UNIQUE KEY one_application(order_id), KEY state(status,id)',
        ];
        foreach ($tables as $name => $columns) {
            Db::execute("CREATE TABLE IF NOT EXISTS `{$prefix}{$name}` ({$columns}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }

    public static function enabled(): bool
    {
        return (int) Db::name('plugin')->where('module', 'addon')->where('name', 'SixVoucher')->value('status') === 1;
    }

    public static function assertCompatible(): void
    {
        if (version_compare((string) configuration('system_version'), '10.7.5', '<')) {
            throw new \InvalidArgumentException('代金券需要具有事务内订单事件的 V10 10.7.5 或以上');
        }
        $providers = Db::name('plugin')->where('module', 'addon')->where('status', 1);
        if ((clone $providers)->where('name', 'IdcsmartVoucher')->find()) {
            throw new \InvalidArgumentException('请先停用其他代金券提供者');
        }
        $referral = $providers->where('name', 'SixRecommend')->find();
        if ($referral && version_compare((string) $referral['version'], '4.0.0', '<')) {
            throw new \InvalidArgumentException('请先停用仍包含代金券功能的旧版推介计划');
        }

        // Match active native registrations, including stale hooks after a partial upgrade.
        $voucherHooks = ['apply_promo_code', 'before_order_create', 'before_order_cancel', 'after_order_cancel',
            'before_order_delete', 'after_order_delete', 'after_order_cancel_before_commit', 'after_order_delete_before_commit'];
        if (Db::name('plugin_hook')->where('module', 'addon')->where('status', 1)->where('plugin', 'SixRecommend')
            ->whereIn('name', $voucherHooks)->find()) {
            throw new \InvalidArgumentException('推介计划仍有已启用的旧券事件，请在应用管理中处理后重试');
        }
    }

    public static function uninstall(): void
    {
        if (Db::name(self::USE)->where('status', 'reserved')->find()) {
            throw new \RuntimeException('仍有待确认的代金券订单，处理后方可卸载');
        }
    }
}

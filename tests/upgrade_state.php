<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        private $table;
        private $filters = [];
        public static function name($table)
        {
            $query = new self();
            $query->table = $table;
            return $query;
        }
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public static function execute($sql, $params = [])
        {
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_voucher') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
        }
        public function whereIn($key, $values) { return $this; }
        public function find() { return null; } // No other voucher provider.
    }
}
namespace {
    use think\facade\Db;
    function config($key) { return $key === 'six_client_care.live_delivery' ? false : 'test_'; }
    function configuration($key) { return '10.7.5'; }
    require __DIR__ . '/../six_voucher/service/Schema.php';
    require __DIR__ . '/../six_voucher/SixVoucher.php';

    $plugin = new \addon\six_voucher\SixVoucher();
    foreach ([0, 1] as $enabled) {
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixVoucher', 'version' => '3.0.1',
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$registry !== $expected) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    echo "PASS enabled and disabled upgrades preserve configuration\n";
}

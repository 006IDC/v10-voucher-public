<?php
namespace app\common\model {
    use think\facade\Db;

    final class OrderModel
    {
        public static $reportWrongAmount = false;

        public function updateAmount(array $operation): array
        {
            $id = $operation['id'];
            $item = Db::name('order_item')->where('id', $operation['order_item_id'])->find();
            Db::name('order_item')->insert([
                'order_id' => $id, 'type' => 'manual', 'amount' => $operation['amount'],
                'description' => $operation['description'], 'host_id' => $item['host_id'], 'product_id' => $item['product_id'],
            ]);
            $order = Db::name('order')->where('id', $id)->find();
            $adjusted = bcadd($order['amount'], $operation['amount'], 2);
            Db::name('order')->where('id', $id)->update([
                'amount' => self::$reportWrongAmount ? '0.00' : $adjusted, 'amount_unpaid' => $adjusted,
            ]);
            return ['status' => 200];
        }
    }
}
namespace {
    use addon\six_voucher\service\Amount;
    use addon\six_voucher\service\Checkout;
    use addon\six_voucher\service\Grants;
    use addon\six_voucher\service\Schema;
    use app\common\model\OrderModel;
    use think\facade\Db;

    require __DIR__.'/support/MemoryDb.php';
    foreach (['Amount', 'Checkout', 'Grants', 'Schema', 'OrderGate'] as $class) {
        require __DIR__.'/../six_voucher/service/'.$class.'.php';
    }

    $actor = 11;
    function get_client_id($effective = true) { return $GLOBALS['actor']; }
    function configuration($key) { return $key === 'system_version' ? '10.7.5' : null; }
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
        echo 'PASS '.$message.PHP_EOL;
    }
    function rejects(callable $operation, string $exception, string $message): void
    {
        try {
            $operation();
        } catch (\Throwable $error) {
            if ($error instanceof $exception) {
                check(true, $message);
                return;
            }
            throw $error;
        }
        throw new \RuntimeException($message);
    }

    $sqliteDriver = class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite' : 'PDO';
    Db::$pdo = new $sqliteDriver('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $register = method_exists(Db::$pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    Db::$pdo->$register('DATABASE', static function () { return 'synthetic'; }, 0);
    Db::$pdo->$register('GET_LOCK', static function () { return 1; }, 2);
    Db::$pdo->$register('RELEASE_LOCK', static function () { return 1; }, 1);
    Db::$pdo->exec(<<<'SQL'
        CREATE TABLE 'order' (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, type TEXT,
            amount TEXT, amount_unpaid TEXT, credit TEXT, pay_time INTEGER, is_recycle INTEGER DEFAULT 0);
        CREATE TABLE order_item (id INTEGER PRIMARY KEY, order_id INTEGER, type TEXT, amount TEXT,
            description TEXT, host_id INTEGER, product_id INTEGER);
        CREATE TABLE order_tmp (id INTEGER PRIMARY KEY, order_id INTEGER);
        CREATE TABLE 'transaction' (id INTEGER PRIMARY KEY, order_id INTEGER);
        CREATE TABLE product (id INTEGER PRIMARY KEY);
        INSERT INTO product VALUES (21),(22);
        CREATE TABLE client (id INTEGER PRIMARY KEY, status INTEGER);
        INSERT INTO client VALUES (11,1),(12,1),(13,0);
        CREATE TABLE plugin (name TEXT, module TEXT, status INTEGER, version TEXT);
        CREATE TABLE plugin_hook (name TEXT, module TEXT, status INTEGER, plugin TEXT);
        CREATE TABLE addon_six_voucher_basic_program (id INTEGER PRIMARY KEY, title TEXT, face_cents INTEGER,
            start_at INTEGER,end_at INTEGER,product_ids TEXT,created_at INTEGER);
        CREATE TABLE addon_six_voucher_basic_grant (id INTEGER PRIMARY KEY, program_id INTEGER,client_id INTEGER,
            active_order_id INTEGER UNIQUE,issued_at INTEGER,UNIQUE(program_id,client_id));
        CREATE TABLE addon_six_voucher_basic_use (id INTEGER PRIMARY KEY, grant_id INTEGER,order_id INTEGER UNIQUE,
            item_id INTEGER,order_cents INTEGER,discount_cents INTEGER,status TEXT,created_at INTEGER);
        SQL);
    $referral = Db::name('plugin')->where('name', 'SixRecommend');
    Db::name('plugin')->insert(['name' => 'SixRecommend', 'module' => 'addon', 'status' => 1, 'version' => '4.0.0']);
    foreach (['after_order_create', 'before_order_pay', 'before_order_apply_credit', 'order_paid'] as $hook) {
        Db::name('plugin_hook')->insert(['name' => $hook, 'module' => 'addon', 'status' => 1, 'plugin' => 'SixRecommend']);
    }
    Schema::assertCompatible();
    check(true, 'coupon-free referral 4.0.0 may run with voucher');
    $referral->update(['version' => '3.3.19']);
    rejects([Schema::class, 'assertCompatible'], \InvalidArgumentException::class, 'enabled referral 3.3.19 is a conflict');
    $referral->update(['version' => '4.1.0']);
    rejects([Schema::class, 'assertCompatible'], \InvalidArgumentException::class, 'unknown enabled referral version fails closed');
    $referral->update(['version' => '4.0.0']);
    Db::name('plugin_hook')->insert(['name' => 'apply_promo_code', 'module' => 'addon', 'status' => 1, 'plugin' => 'SixRecommend']);
    rejects([Schema::class, 'assertCompatible'], \InvalidArgumentException::class, 'stale enabled voucher hook blocks reported referral 4.0.0');
    Db::name('plugin_hook')->where('name', 'apply_promo_code')->update(['status' => 0]);
    Db::name('plugin')->insert(['name' => 'IdcsmartVoucher', 'module' => 'addon', 'status' => 1, 'version' => '1.0']);
    rejects([Schema::class, 'assertCompatible'], \InvalidArgumentException::class, 'enabled official voucher remains a conflict');
    Db::name('plugin')->where('name', 'IdcsmartVoucher')->update(['status' => 0]);
    $createOrder = static function (int $id, int $clientId = 11) {
        Db::$pdo->prepare("INSERT INTO 'order' (id,client_id,status,type,amount,amount_unpaid,credit,pay_time)
            VALUES (?,?,'Unpaid','new','100.00','100.00','0.00',0)")->execute([$id, $clientId]);
        Db::$pdo->prepare("INSERT INTO order_item (order_id,type,amount,host_id,product_id) VALUES
            (?,'host','80.00',?,22),(?,'host','20.00',?,21)")->execute([$id, $id * 2, $id, $id * 2 + 1]);
    };
    $window = ['start_at' => time() - 20, 'end_at' => time() + 3600, 'product_ids' => [21]];
    $program = Grants::create(['title' => 'Example', 'amount' => '30.25'] + $window);
    $grant = Grants::issue($program, 11);
    check(Grants::issue($program, 11) === $grant, 'repeated issue preserves one grant per customer');
    rejects(static function () use ($program) { Grants::issue($program, 13); }, \InvalidArgumentException::class, 'disabled customer cannot receive a grant');
    rejects(static function () use ($grant) { Grants::eligibleProgram($grant, 12); }, \InvalidArgumentException::class, 'another customer cannot use the grant');
    rejects(static function () { Amount::cents('0.001'); }, \InvalidArgumentException::class, 'fractional cents are rejected');
    $future = Grants::create(['title' => 'Future', 'amount' => '0.50', 'start_at' => time()+120] + $window);
    $futureGrant = Grants::issue($future, 11);
    rejects(static function () use ($futureGrant) { Grants::eligibleProgram($futureGrant, 11); }, \InvalidArgumentException::class, 'future grant cannot be used early');

    $useVoucher = static function (int $orderId, int $grantId) {
        Db::transaction(static function () use ($orderId, $grantId) {
            Checkout::attach(['id' => $orderId, 'customfield' => [Checkout::FIELD => $grantId]]);
        });
    };
    $readOrder = static function (int $id) {
        return Db::$pdo->query('SELECT * FROM "order" WHERE id='.(int) $id)->fetch(\PDO::FETCH_ASSOC);
    };
    $status = static function (int $id) {
        return Db::name(Schema::USE)->where('order_id', $id)->value('status');
    };

    $createOrder(1);
    $createOrder(2);
    $createOrder(3, 12);
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(3, $grant); }, \InvalidArgumentException::class, 'order ownership checked');
    $useVoucher(1, $grant);
    $useVoucher(1, $grant);
    check($readOrder(1)['amount'] === '80.00' && Db::name('order_item')->where('order_id', 1)->where('type', 'manual')->count() === 1,
        'scope caps discount at the eligible item and same-order replay is idempotent');
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(2, $grant); }, \InvalidArgumentException::class, 'reserved grant cannot be used on a second order');
    check(Checkout::validatePayment(1)['status'] === 200, 'native payment can proceed against verified amounts');
    Db::name('order_item')->where('order_id', 1)->where('type','manual')->update(['amount' => '-20.01']);
    check(Checkout::validatePayment(1)['status'] === 400, 'native payment rejects a changed discount line');
    Db::name('order_item')->where('order_id', 1)->where('type','manual')->update(['amount' => '-20.00']);

    $before = $readOrder(1);
    Db::transaction(static function () use ($before) {
        Db::$pdo->exec("UPDATE 'order' SET status='Cancelled' WHERE id=1");
        Checkout::returnUnused(['orders' => [$before]]);
        Checkout::returnUnused(['orders' => [$before]]);
    });
    check($status(1) === 'released' && Grants::eligibleProgram($grant, 11)['end_at'] === $window['end_at'],
        'native cancellation releases the grant once without extending the validity window');

    OrderModel::$reportWrongAmount = true;
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(2, $grant); }, \RuntimeException::class, 'failed native amount verification aborts the transaction');
    check($readOrder(2)['amount'] === '100.00' && Db::name('order_item')->where('order_id', 2)->where('type', 'manual')->count() === 0,
        'failed adjustment rolls back order, line and voucher state');
    OrderModel::$reportWrongAmount = false;
    $useVoucher(2, $grant);
    Db::name('order_tmp')->insert(['order_id' => 2]);
    Db::transaction(static function () use ($readOrder) {
        Checkout::returnUnused(['orders' => [$readOrder(2)]]);
    });
    check($status(2) === 'reserved', 'original payment attempt prevents unsupported automatic return');
    Db::$pdo->exec("UPDATE 'order' SET status='Paid',pay_time=123 WHERE id=2");
    Checkout::markPaid(2);
    Checkout::markPaid(2);
    Db::transaction(static function () use ($readOrder) {
        Checkout::returnUnused(['orders' => [$readOrder(2)]]);
    });
    check($status(2) === 'used' && Checkout::validateCredit(2)['status'] === 200,
        'paid voucher is consumed once and existing native balance actions keep their own checks');
    check(Checkout::validatePayment(3)['status'] === 200, 'ordinary orders are unaffected');
}

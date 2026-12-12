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
    $referral->update(['version' => '4.0.1']);
    Schema::assertCompatible();
    check(true, 'coupon-free referral 4.0.1 with no conflicting hooks may coexist');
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
    check($status(1) === 'released' && (int) Grants::eligibleProgram($grant, 11)['end_at'] === $window['end_at'],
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

    // More than one page of still-valid grants must remain reachable.
    $bulk = Db::$pdo->prepare('INSERT INTO addon_six_voucher_basic_program (id,title,face_cents,start_at,end_at,product_ids,created_at) VALUES (?,?,?,?,?,?,?)');
    $issued = Db::$pdo->prepare('INSERT INTO addon_six_voucher_basic_grant (program_id,client_id,active_order_id,issued_at) VALUES (?,11,NULL,?)');
    for ($id = 1000; $id < 1105; $id++) {
        $bulk->execute([$id,'Page '.$id,100,time()-60,time()+3600,'[]',time()]);
        $issued->execute([$id,time()]);
    }
    $page1 = Grants::forClient(11,1,100);
    $page2 = Grants::forClient(11,2,100);
    check($page1['total'] >= 105 && count($page1['list']) === 100 && count($page2['list']) >= 5,
        'all valid grants are reachable by pagination with a total count');
    $adminPage1 = Grants::programs(1,100,'Page');
    $adminPage2 = Grants::programs(2,100,'Page');
    check($adminPage1['total'] === 105 && count($adminPage1['list']) === 100
        && count($adminPage2['list']) === 5, 'administrator can filter and page all voucher programs');

    $expiredId = 1105;
    $bulk->execute([$expiredId,'Archived coupon',100,time()-7200,time()-3600,'[]',time()-7200]);
    $issued->execute([$expiredId,time()-7200]);
    $expiredGrant = (int) Db::$pdo->lastInsertId();
    $reservedProgram = Grants::create(['title'=>'Reserved coupon','amount'=>'1.00'] + $window);
    $reservedGrant = Grants::issue($reservedProgram,11);
    $createOrder(4);
    $useVoucher(4,$reservedGrant);
    $used = Grants::forClient(11,1,20,'used');
    $reserved = Grants::forClient(11,1,20,'reserved');
    $upcoming = Grants::forClient(11,1,20,'upcoming');
    $expired = Grants::forClient(11,1,20,'expired');
    $available = Grants::forClient(11,1,20,'available');
    check($used['total']===1 && (int)$used['list'][0]['grant_id']===$grant
        && $used['list'][0]['state']==='used' && (int)$used['list'][0]['active_order_id']===2
        && $reserved['total']===1 && (int)$reserved['list'][0]['grant_id']===$reservedGrant
        && $upcoming['total']===1 && (int)$upcoming['list'][0]['grant_id']===$futureGrant
        && $expired['total']===1 && (int)$expired['list'][0]['grant_id']===$expiredGrant
        && $available['total']===105,
        'customer can page distinct available, upcoming, expired, reserved and used grants with matching totals');
    $all = Grants::forClient(11,1,100,'all');
    $allPage2 = Grants::forClient(11,2,100,'all');
    check($all['total']===109 && count($all['list'])===100 && count($allPage2['list'])===9,
        'customer all-status pagination reaches historical grants');
    $activePrograms = Grants::programs(1,100,'Page','active');
    $expiredPrograms = Grants::programs(1,100,'Archived','expired');
    $upcomingPrograms = Grants::programs(1,100,'Future','upcoming');
    check($activePrograms['total']===105 && $expiredPrograms['total']===1
        && $expiredPrograms['list'][0]['state']==='expired' && $upcomingPrograms['total']===1,
        'administrator status plus keyword filters use matching totals');
}

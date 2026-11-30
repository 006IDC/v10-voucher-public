<?php

namespace addon\six_voucher\service;

use app\common\model\OrderModel;
use think\facade\Db;

final class Checkout
{
    public const FIELD = 'six_voucher_id';

    /** Runs inside the host transaction that creates the order and its items. */
    public static function attach(array $event): void
    {
        $fields = $event['customfield'] ?? [];
        if (!is_array($fields) || !array_key_exists(self::FIELD, $fields)) {
            return;
        }
        Schema::assertCompatible();
        $grantId = filter_var($fields[self::FIELD], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $orderId = (int) ($event['id'] ?? 0);
        $order = self::order($orderId)->lock(true)->find();
        if (!$grantId || !self::isUnpaid($order) || (int) get_client_id(false) < 1 ||
            (int) $order['client_id'] !== (int) get_client_id(false) ||
            (int) get_client_id() !== (int) get_client_id(false)) {
            throw new \InvalidArgumentException('只有订单本人可对待付款的新购订单使用代金券');
        }

        $grant = Db::name(Schema::GRANT)->where('id', $grantId)->where('client_id', $order['client_id'])->lock(true)->find();
        if (!$grant) {
            throw new \InvalidArgumentException('代金券不可用');
        }
        $existing = self::useForOrder($orderId)->find();
        if ($existing && $existing['status'] === 'reserved' && (int) $existing['grant_id'] === $grantId &&
            (int) $grant['active_order_id'] === $orderId) {
            return;
        }
        if ($existing || $grant['active_order_id'] !== null) {
            throw new \InvalidArgumentException('订单或代金券已绑定');
        }

        $program = Grants::inWindow((int) $grant['program_id']);
        $productIds = json_decode($program['product_ids'], true, 512, JSON_THROW_ON_ERROR);
        $original = Amount::cents($order['amount']);
        if ($original !== Amount::cents($order['amount_unpaid']) || Amount::cents($order['credit']) !== 0) {
            throw new \InvalidArgumentException('订单金额已经变化');
        }
        [$item, $discount] = self::discount($orderId, $productIds, min((int) $program['face_cents'], $original - 1));
        $description = self::description($grantId);
        $result = (new OrderModel())->updateAmount([
            'id' => $orderId, 'order_item_id' => $item['id'], 'amount' => Amount::decimal(-$discount),
            'description' => $description,
        ]);
        $total = $original - $discount;
        $adjustment = self::items($orderId)->where('description', $description)->where('type', 'manual')->find();
        $saved = self::order($orderId)->find();
        if (($result['status'] ?? null) !== 200 || !$adjustment || (int) $adjustment['host_id'] !== (int) $item['host_id'] ||
            (int) $adjustment['product_id'] !== (int) $item['product_id'] ||
            Amount::cents($adjustment['amount']) !== -$discount || !$saved ||
            Amount::cents($saved['amount']) !== $total || Amount::cents($saved['amount_unpaid']) !== $total) {
            throw new \RuntimeException('未能核对原生订单抵扣');
        }

        Db::name(Schema::USE)->insert([
            'order_id' => $orderId, 'grant_id' => $grantId, 'item_id' => $adjustment['id'],
            'status' => 'reserved', 'order_cents' => $total, 'discount_cents' => $discount, 'created_at' => time(),
        ]);
        Db::name(Schema::GRANT)->where('id', $grantId)->update(['active_order_id' => $orderId]);
    }

    public static function validatePayment(int $orderId): array
    {
        if (!self::useForOrder($orderId)->find()) {
            return ['status' => 200];
        }
        try {
            OrderGate::hold($orderId);
            $use = self::useForOrder($orderId)->find();
            $order = self::order($orderId)->find();
            $line = self::items($orderId)->where('id', $use['item_id'])->where('type', 'manual')->find();
            if (!self::isUnpaid($order) || $use['status'] !== 'reserved' || !$line ||
                $line['description'] !== self::description((int) $use['grant_id']) ||
                Amount::cents($line['amount']) !== -(int) $use['discount_cents'] ||
                Amount::cents($order['amount']) !== (int) $use['order_cents'] ||
                Amount::cents($order['amount_unpaid']) + Amount::cents($order['credit']) !== (int) $use['order_cents']) {
                throw new \InvalidArgumentException('原订单或抵扣金额已变更，请取消后重新结算');
            }
            return ['status' => 200];
        } catch (\InvalidArgumentException $error) {
            return ['status' => 400, 'msg' => $error->getMessage()];
        }
    }

    public static function validateCredit(int $orderId): array
    {
        if (in_array(self::order($orderId)->value('status'), ['Paid', 'Refunded'], true)) {
            return ['status' => 200];
        }
        return self::validatePayment($orderId);
    }

    public static function protectAdjustment(int $orderId): array
    {
        return self::useForOrder($orderId)->where('status', 'reserved')->find()
            ? ['status' => 400, 'msg' => '含代金券订单请取消后重新结算']
            : ['status' => 200];
    }

    public static function markPaid(int $orderId): void
    {
        if (self::order($orderId)->value('status') === 'Paid') {
            self::useForOrder($orderId)->where('status', 'reserved')->update(['status' => 'used']);
        }
    }

    /** The core holds the order row lock while notifying cancel/delete. */
    public static function returnUnused(array $event): void
    {
        foreach ($event['orders'] ?? [] as $before) {
            $orderId = (int) $before['id'];
            $use = self::useForOrder($orderId)->where('status', 'reserved')->lock(true)->find();
            if (!$use) {
                continue;
            }
            OrderGate::hold($orderId);
            if ($before['type'] !== 'new' || !in_array($before['status'], ['Unpaid', 'Cancelled'], true) ||
                (int) $before['pay_time'] || Amount::cents($before['credit']) !== 0 ||
                Db::name('order_tmp')->where('order_id', $orderId)->find() ||
                Db::name('transaction')->where('order_id', $orderId)->find()) {
                continue;
            }
            self::useForOrder($orderId)->where('status', 'reserved')->update(['status' => 'released']);
            Db::name(Schema::GRANT)->where('id', $use['grant_id'])->where('active_order_id', $orderId)
                ->update(['active_order_id' => null]);
        }
    }

    public static function sync(): void
    {
        $uses = Db::name(Schema::USE)->alias('v')->join('order o', 'o.id=v.order_id')
            ->where('v.status', 'reserved')->where('o.status', 'Paid')->limit(100)->column('v.order_id');
        foreach ($uses as $orderId) {
            self::markPaid((int) $orderId);
        }
    }

    private static function discount(int $orderId, array $scope, int $limit): array
    {
        $potential = self::items($orderId)->where('type', 'host')->where('host_id', '>', 0)->order('id')->select()->toArray();
        $selected = [];
        $discount = 0;
        foreach ($potential as $item) {
            if ($scope && !in_array((int) $item['product_id'], $scope, true)) {
                continue;
            }
            $net = array_sum(array_map([Amount::class, 'cents'],
                self::items($orderId)->where('host_id', $item['host_id'])->column('amount')));
            $offer = min($limit, $net);
            if ($offer > $discount) {
                $discount = $offer;
                $selected = $item;
            }
        }
        if (!$selected) {
            throw new \InvalidArgumentException('本单没有符合代金券范围的可抵扣商品');
        }
        return [$selected, $discount];
    }

    private static function isUnpaid(?array $order): bool
    {
        return $order && $order['type'] === 'new' && $order['status'] === 'Unpaid' && !$order['is_recycle'] && !(int) $order['pay_time'];
    }

    private static function order(int $id)
    {
        return Db::name('order')->where('id', $id);
    }

    private static function items(int $id)
    {
        return Db::name('order_item')->where('order_id', $id);
    }

    private static function useForOrder(int $id)
    {
        return Db::name(Schema::USE)->where('order_id', $id);
    }

    private static function description(int $grantId): string
    {
        return '代金券抵扣 #'.$grantId;
    }
}

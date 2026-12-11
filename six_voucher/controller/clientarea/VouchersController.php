<?php

namespace addon\six_voucher\controller\clientarea;

use addon\six_voucher\service\Checkout;
use addon\six_voucher\service\Grants;
use addon\six_voucher\service\Schema;
use app\event\controller\PluginBaseController;
use app\home\model\CartModel;
use app\home\validate\CartValidate;
use think\facade\Db;

class VouchersController extends PluginBaseController
{
    protected function respond(callable $action)
    {
        $client = (int) get_client_id(false);
        if (!$client || $client !== (int) get_client_id() || !Schema::enabled()) {
            return json(['status' => 403, 'msg' => '请使用本人主账户访问代金券'], 403);
        }
        try {
            Schema::assertCompatible();
            return json($action($client));
        } catch (\InvalidArgumentException $error) {
            return json(['status' => 400, 'msg' => $error->getMessage()]);
        } catch (\Throwable $error) {
            return json(['status' => 500, 'msg' => '结算未完成，请刷新购物车后重试'], 500);
        }
    }

    public function available()
    {
        return $this->respond(static function (int $clientId) {
            $cart = (new CartModel())->indexCart()['list'];
            $items = [];
            foreach ($cart as $position => $item) {
                $items[] = ['position' => $position, 'product_id' => $item['product_id'],
                    'name' => $item['name'], 'qty' => $item['qty']];
            }
            return ['status' => 200, 'data' => ['vouchers' => Grants::forClient($clientId,
                max(1, (int) request()->param('page', 1)), max(1, min(100, (int) request()->param('limit', 20))),
                trim((string) request()->param('status', 'available'))),
                'cart' => $items, 'cart_version' => self::cartVersion($cart)]];
        });
    }

    public function checkout()
    {
        return $this->respond(function (int $clientId) {
            $grant = filter_var($this->request->param('grant_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $positions = $this->request->param('positions', []);
            $version = $this->request->param('cart_version', '');
            $input = ['positions' => $positions];
            if (!$grant || !is_string($version) || !(new CartValidate())->scene('settle')->check($input)) {
                throw new \InvalidArgumentException('请选择代金券和购物车商品');
            }
            $cartModel = new CartModel();
            $cart = $cartModel->indexCart()['list'];
            if (!hash_equals(self::cartVersion($cart), $version)) {
                throw new \InvalidArgumentException('购物车已变更，请刷新后确认商品');
            }
            foreach ($positions as $position) {
                if (filter_var($position, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false ||
                    !array_key_exists($position, $cart)) {
                    throw new \InvalidArgumentException('购物车商品位置无效');
                }
            }
            Grants::eligibleProgram($grant, $clientId);
            return Db::transaction(static function () use ($cartModel, $positions, $grant, $input) {
                $result = $cartModel->settle($positions, [Checkout::FIELD => $grant], $input);
                if (($result['status'] ?? null) !== 200) {
                    return $result;
                }
                $orderId = (int) ($result['data']['order_id'] ?? 0);
                if (!Db::name(Schema::USE)->where('order_id', $orderId)->where('grant_id', $grant)->find()) {
                    throw new \RuntimeException('原生结算未保存代金券抵扣');
                }
                return $result;
            });
        });
    }

    private static function cartVersion(array $cart): string
    {
        return hash('sha256', json_encode($cart, JSON_THROW_ON_ERROR));
    }
}

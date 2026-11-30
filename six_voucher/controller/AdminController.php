<?php

namespace addon\six_voucher\controller;

use addon\six_voucher\service\Grants;
use addon\six_voucher\service\Schema;
use app\event\controller\PluginAdminBaseController;

class AdminController extends PluginAdminBaseController
{
    protected function respond(callable $action)
    {
        if ((int) get_admin_id() !== 1 || !Schema::enabled()) {
            return json(['status' => 403, 'msg' => '需要系统管理员权限'], 403);
        }
        try {
            Schema::assertCompatible();
            return json(['status' => 200, 'data' => $action()]);
        } catch (\InvalidArgumentException $error) {
            return json(['status' => 400, 'msg' => $error->getMessage()]);
        } catch (\Throwable $error) {
            return json(['status' => 500, 'msg' => '处理失败，请稍后重试'], 500);
        }
    }

    public function programs() { return $this->respond(static function () { return Grants::programs(); }); }
    public function create() { return $this->respond(function () { return ['id' => Grants::create($this->request->param())]; }); }
    public function issue()
    {
        return $this->respond(function () {
            $programId = (int) $this->request->param('id');
            $clientId = filter_var($this->request->param('client_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($programId < 1 || !$clientId) {
                throw new \InvalidArgumentException('请选择代金券和有效的客户 ID');
            }
            return ['id' => Grants::issue($programId, $clientId)];
        });
    }
}

<?php
declare(strict_types=1);

namespace App\Pay\Stapleport\Impl;

use App\Entity\PayEntity;
use App\Pay\Base;
use Kernel\Exception\JSONException;

final class Pay extends Base implements \App\Pay\Pay
{
    public function trade(): PayEntity
    {
        try {
            $snapshot = Gateway::create($this);
        } catch (\Throwable) {
            throw new JSONException('Collect 暂无法创建商品支付单，请核对钱包、网络、通道及报价服务');
        }
        $entity = new PayEntity();
        $entity->setType(self::TYPE_LOCAL_RENDER);
        $entity->setUrl('/user/pay/order.' . $this->tradeNo . '.1');
        $entity->setOption(['stapleport' => $snapshot]);
        return $entity;
    }
}

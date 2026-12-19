<?php
declare(strict_types=1);

namespace App\Pay\Stapleport\Impl;

use App\Consts\Pay;
use App\Model\Order;
use App\Model\OrderOption;
use Kernel\Consts\Base;
use Kernel\Util\Context;

final class Signature implements \App\Pay\Signature
{
    public function verification(array $data, array $config): bool
    {
        try {
            $trade = $data['trade'] ?? '';
            if (!is_string($trade) || !preg_match(Gateway::TRADE, $trade) || $data !== ['trade' => $trade]
                || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
                || Context::get(Base::ROUTE) !== Gateway::CALLBACK . $trade) {
                return false;
            }
            $lock = fopen(BASE_PATH . '/runtime/stapleport-' . substr(hash('sha256', $trade), 0, 3) . '.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $order = Order::with('pay')->where('trade_no', $trade)->first();
            if (!$order || $order->trade_no !== $trade || $order->status !== 0 || $order->pay?->code !== 'usdt') {
                return false;
            }
            $option = OrderOption::get($order->id) ?? [];
            if (Gateway::check($order, $option, $config)['state'] !== 'ready') {
                return false;
            }
            Context::set(Pay::DAFA, ['trade' => $trade, 'state' => 'paid', 'cny' => $option['stapleport']['terms']['cny']]);
            register_shutdown_function(static fn() => fclose($lock));
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}

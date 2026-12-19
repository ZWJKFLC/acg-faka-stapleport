<?php
declare(strict_types=1);

namespace App\Pay\Stapleport\Impl;

use App\Model\Order;
use App\Model\OrderOption;
use App\Model\Pay;
use App\Util\PayProfile;
use UnexpectedValueException;

final class Scanner
{
    private static function notify(string $origin, string $trade): void
    {
        $request = curl_init($origin . Gateway::CALLBACK . $trade);
        curl_setopt_array($request, [
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => http_build_query(['trade' => $trade])
        ]);
        $result = curl_exec($request);
        if (curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200 || trim((string)$result) !== 'success') {
            throw new UnexpectedValueException('Callback unconfirmed');
        }
    }

    public static function run(string $origin): array
    {
        if (!preg_match('#^https://[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$#D', $origin)) {
            throw new UnexpectedValueException('Expected HTTPS origin');
        }
        $paid = $errors = $checked = 0;
        $ids = Pay::query()->where('handle', 'Stapleport')->where('code', 'usdt')->pluck('id');
        Order::with('pay')->whereIn('pay_id', $ids)->where('status', 0)
            ->where('create_time', '>=', date('Y-m-d H:i:s', time() - 86400))
            ->chunkById(50, static function ($orders) use ($origin, &$checked, &$paid, &$errors) {
                foreach ($orders as $order) {
                    try {
                        $option = OrderOption::get($order->id);
                        if (!isset($option['stapleport']['invoice']) || $option['stapleport']['invoice']['expires'] <= time()) {
                            continue;
                        }
                        ++$checked;
                        $result = Gateway::check($order, $option, PayProfile::config($order->pay));
                        if ($result['state'] === 'ready') {
                            self::notify($origin, $order->trade_no);
                            ++$paid;
                        } elseif ($result['state'] === 'review') {
                            ++$errors;
                        }
                    } catch (\Throwable) {
                        ++$errors;
                    }
                }
            });
        return compact('checked', 'paid', 'errors');
    }
}

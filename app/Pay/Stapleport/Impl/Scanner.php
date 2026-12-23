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

    public static function reconcile(string $trade): array
    {
        if (!preg_match(Gateway::TRADE, $trade)) {
            throw new UnexpectedValueException('Expected an order number');
        }
        $order = Order::with('pay')->where('trade_no', $trade)->firstOrFail();
        $state = Gateway::reconcile($order, OrderOption::get($order->id) ?? []);
        return ['trade' => $trade, 'state' => $state];
    }

    public static function run(string $origin): array
    {
        if (!preg_match('#^https://[a-z0-9][a-z0-9.-]*\.[a-z]{2,}$#D', $origin)) {
            throw new UnexpectedValueException('Expected HTTPS origin');
        }
        $paid = $errors = $checked = 0;
        $expired = [];
        $ids = Pay::query()->where('handle', 'Stapleport')->where('code', 'usdt')->pluck('id');
        Order::with('pay')->whereIn('pay_id', $ids)->where('status', 0)
            ->where('create_time', '>=', date('Y-m-d H:i:s', time() - 86400))
            ->chunkById(50, static function ($orders) use ($origin, &$checked, &$paid, &$errors, &$expired) {
                foreach ($orders as $order) {
                    try {
                        $option = OrderOption::get($order->id);
                        if (!isset($option['stapleport']['invoice'])) {
                            continue;
                        }
                        if ($option['stapleport']['invoice']['expires'] <= time()) {
                            $last = $option['stapleport']['expiryCheck'] ?? [];
                            $at = $last['at'] ?? 0;
                            if (($last['state'] ?? '') !== 'review' && $at + (($last['state'] ?? '') === 'unavailable' ? 180 : 3600) <= time()) {
                                $expired[$order->trade_no] = $at;
                                if (count($expired) > 5) {
                                    asort($expired);
                                    unset($expired[array_key_last($expired)]);
                                }
                            }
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
        $outcomes = [];
        foreach ($expired as $trade => $last) {
            ++$checked;
            try {
                $state = self::reconcile((string)$trade)['state'];
            } catch (\Throwable) {
                $state = 'unavailable';
            }
            if ($state !== 'expired') {
                ++$errors;
            }
            $outcomes[] = ['trade' => (string)$trade, 'state' => $state];
        }
        $counts = compact('checked', 'paid', 'errors');
        if ($outcomes) {
            $counts['expiryChecks'] = $outcomes;
        }
        return $counts;
    }
}

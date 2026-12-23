<?php
declare(strict_types=1);

namespace App\Pay\Stapleport\Impl;

use App\Model\Order;
use App\Model\OrderOption;
use App\Util\PayProfile;
use UnexpectedValueException;

final class Gateway
{
    public const TRADE = '/^[1-9][0-9]{17}$/D';
    public const CALLBACK = '/user/api/order/callback.';

    private static function ensure(bool $ok): void
    {
        if (!$ok) {
            throw new UnexpectedValueException('Collect order mismatch');
        }
    }

    private static function terms(string $trade, float $amount, string $code, array $config): array
    {
        $treasury = strtolower(trim($config['treasury'] ?? ''));
        $network = trim($config['network'] ?? '');
        $test = match ($network) {
            '', 'sp-testnet' => true,
            'bsc' => false,
            default => throw new UnexpectedValueException()
        };
        $cny = number_format($amount, 2, '.', '');
        self::ensure(preg_match(self::TRADE, $trade) === 1 && Collect::valid_treasury($treasury)
            && $amount > 0 && $amount < 1e8 && (float)$cny === $amount && $code === ($test ? 'usdsp' : 'usdt'));
        return compact('trade', 'cny', 'treasury', 'test');
    }

    private static function channel(array $terms, array $quote, string $nonce): string
    {
        self::ensure(preg_match('/^[0-9a-f]{32}$/D', $nonce) === 1);
        return substr(hash('sha256', json_encode([$terms, $quote, $nonce], JSON_THROW_ON_ERROR)), 0, 32);
    }

    public static function create(Pay $pay): array
    {
        self::ensure($pay->handle === 'Stapleport'
            && parse_url($pay->callbackUrl, PHP_URL_PATH) === self::CALLBACK . $pay->tradeNo);
        $terms = self::terms($pay->tradeNo, $pay->amount, $pay->code, $pay->config);
        $quote = Quote::fetch('CNY', $terms['cny']);
        $nonce = bin2hex(random_bytes(16));
        $invoice = (new Collect($terms['test']))->create(
            $terms['treasury'], self::channel($terms, $quote, $nonce), $quote['amount']
        );
        return compact('terms', 'quote', 'nonce', 'invoice');
    }

    private static function bind(Order $order, array $saved, bool $received = false, ?string $outcome = null): bool
    {
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $row = OrderOption::query()->where('order_id', $order->id)->firstOrFail();
            $data = json_decode($row->option, true, 32, JSON_THROW_ON_ERROR);
            $current = $data['stapleport'] ?? [];
            foreach (['nonce', 'terms', 'quote', 'invoice'] as $field) {
                self::ensure(($current[$field] ?? null) === $saved[$field]);
            }
            self::ensure(($current['payId'] ?? $order->pay_id) === $order->pay_id);
            $observed = $received || !empty($current['observed']);
            $data['stapleport']['payId'] = $order->pay_id;
            $data['stapleport']['observed'] = $observed;
            if ($outcome !== null) {
                $outcome = $outcome === 'expired' && $observed ? 'review' : $outcome;
                $data['stapleport']['expiryCheck'] = ['at' => time(), 'state' => $outcome];
            }
            if ($current === $data['stapleport'] || OrderOption::query()->whereKey($row->id)->where('option', $row->option)
                ->update(['option' => json_encode($data, JSON_THROW_ON_ERROR)]) === 1) {
                return $observed;
            }
        }
        throw new UnexpectedValueException('Order changed');
    }

    public static function check(Order $order, array $option, array $config): array
    {
        self::ensure($order->pay?->handle === 'Stapleport' && $order->gateway_amount !== null
            && in_array($order->status, [0, 1], true));
        $saved = $option['stapleport'] ?? [];
        self::ensure(isset($saved['terms']['treasury'], $saved['terms']['test']));
        $terms = self::terms($order->trade_no, $order->gateway_amount, $order->pay->code, [
            'treasury' => $saved['terms']['treasury'], 'network' => $saved['terms']['test'] ? 'sp-testnet' : 'bsc'
        ]);
        self::ensure($saved['terms'] === $terms && ($saved['payId'] ?? $order->pay_id) === $order->pay_id);
        $test = $terms['test'];
        $quote = $saved['quote'];
        $i = $saved['invoice'];
        self::ensure($i['chain'] === ($test ? 78756 : 56) && $i['treasury'] === $terms['treasury']
            && $i['amount'] === $quote['amount'] && $i['channel'] === self::channel($terms, $quote, $saved['nonce']));
        if ($order->status === 1) {
            self::ensure(!$test);
            $state = 'paid';
        } else {
            $state = match ((new Collect($test))->check($i, static fn() => self::bind($order, $saved, true))) {
                'simulated' => $test ? 'test_paid' : 'review',
                'paid' => $test ? 'review' : 'ready',
                'pending' => 'pending',
                'confirming' => 'confirming',
                'expired' => 'expired',
                default => 'review'
            };
            $fresh = Order::with('pay')->findOrFail($order->id);
            self::ensure($fresh->status === 0 && $fresh->trade_no === $order->trade_no
                && $fresh->pay_id === $order->pay_id && $fresh->gateway_amount === $order->gateway_amount
                && $fresh->pay?->handle === 'Stapleport' && $fresh->pay->code === $order->pay->code);
            $observed = self::bind($fresh, $saved);
            if ($observed && in_array($state, ['pending', 'expired'], true)) {
                $state = $state === 'pending' ? 'confirming' : 'review';
            }
            if ($state === 'pending') {
                PayProfile::flush('Stapleport', $fresh->pay->pay_config_id);
                self::ensure(($fresh->pay->commodity ?? 1) === 1 && ($fresh->pay->archived ?? 0) === 0
                    && self::terms($fresh->trade_no, $fresh->gateway_amount, $fresh->pay->code, $config) === $terms
                    && self::terms($fresh->trade_no, $fresh->gateway_amount, $fresh->pay->code, PayProfile::config($fresh->pay)) === $terms);
            }
        }
        return [
            'state' => $state, 'rate' => $quote['label'],
            'invoice' => [
                'id' => $i['id'], 'amount' => $i['amount'], 'address' => $state === 'pending' ? $i['wallet'] : null, 'chainId' => $i['chain'],
                'expiresAt' => $i['expires'] * 1000, 'symbol' => $test ? 'USDSP' : 'USDT',
                'token' => $test ? '0x0000000000000000000000000000000000000000' : '0x55d398326f99059fF775485246999027B3197955'
            ]
        ];
    }

    public static function reconcile(Order $order, array $option): string
    {
        $saved = $option['stapleport'] ?? [];
        self::ensure($order->status === 0 && $order->pay?->handle === 'Stapleport' && $order->pay->code === 'usdt'
            && ($saved['terms']['test'] ?? null) === false && ($saved['invoice']['expires'] ?? PHP_INT_MAX) <= time());
        try {
            $state = self::check($order, $option, [])['state'];
            self::ensure(in_array($state, ['expired', 'review'], true));
        } catch (\Throwable $error) {
            self::bind($order, $saved, false, 'unavailable');
            throw $error;
        }
        if (self::bind($order, $saved, false, $state)) {
            return 'review';
        }
        return $state;
    }

    public static function status(Order $order, ?array $option): string
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
        }
        try {
            $data = self::check($order, $option ?? [], PayProfile::config($order->pay));
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP);
        } catch (\Throwable) {
            return '{"state":"unavailable"}';
        }
    }
}

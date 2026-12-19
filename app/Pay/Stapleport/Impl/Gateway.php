<?php
declare(strict_types=1);

namespace App\Pay\Stapleport\Impl;

use App\Model\Order;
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

    public static function check(Order $order, array $option, array $config): array
    {
        self::ensure($order->pay?->handle === 'Stapleport' && $order->gateway_amount !== null
            && in_array($order->status, [0, 1], true));
        $terms = self::terms($order->trade_no, $order->gateway_amount, $order->pay->code, $config);
        $saved = $option['stapleport'] ?? [];
        self::ensure(($saved['terms'] ?? null) === $terms);
        $test = $terms['test'];
        $quote = $saved['quote'];
        $i = $saved['invoice'];
        self::ensure($i['chain'] === ($test ? 78756 : 56) && $i['treasury'] === $terms['treasury']
            && $i['amount'] === $quote['amount'] && $i['channel'] === self::channel($terms, $quote, $saved['nonce']));
        if ($order->status === 1) {
            self::ensure(!$test);
            $state = 'paid';
        } else {
            $state = match ((new Collect($test))->check($i)) {
                'simulated' => $test ? 'test_paid' : 'review',
                'paid' => $test ? 'review' : 'ready',
                'pending' => 'pending',
                'confirming' => 'confirming',
                'expired' => 'expired',
                default => 'review'
            };
        }
        return [
            'state' => $state, 'rate' => $quote['label'],
            'invoice' => [
                'id' => $i['id'], 'amount' => $i['amount'], 'address' => $i['wallet'], 'chainId' => $i['chain'],
                'expiresAt' => $i['expires'] * 1000, 'symbol' => $test ? 'USDSP' : 'USDT',
                'token' => $test ? '0x0000000000000000000000000000000000000000' : '0x55d398326f99059fF775485246999027B3197955'
            ]
        ];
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

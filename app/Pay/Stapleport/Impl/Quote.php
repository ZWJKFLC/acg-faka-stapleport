<?php

declare(strict_types=1);

namespace App\Pay\Stapleport\Impl;

use RuntimeException;

final class Quote
{
    public static function fetch(string $currency, string $total): array
    {
        if ($currency === 'USD') {
            return self::convert($currency, $total, ['base'=>'USD','quote'=>'USD','date'=>gmdate('Y-m-d'),'rate'=>1]);
        }
        if (!in_array($currency, ['CNY','EUR'], true)) {
            throw new RuntimeException('Unsupported currency');
        }
        $ch = curl_init('https://api.frankfurter.dev/v2/rate/'.$currency.'/USD?providers=ECB');
        curl_setopt_array($ch, [
            CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>7, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>['Accept: application/json']
        ]);
        $json = curl_exec($ch);
        if (!is_string($json) || strlen($json) > 2048 || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('Rate unavailable');
        }
        return self::convert($currency, $total, json_decode($json, true, 4, JSON_THROW_ON_ERROR));
    }

    public static function convert(string $currency, string $total, array $data): array
    {
        $date = $data['date'] ?? '';
        $rate = (string)($data['rate'] ?? '');
        $stamp = strtotime($date.' UTC');
        if (!in_array($currency, ['CNY','EUR','USD'], true) || ($data['base'] ?? '') !== $currency ||
            ($data['quote'] ?? '') !== 'USD' || !$stamp || gmdate('Y-m-d', $stamp) !== $date ||
            $stamp > time() || $stamp < (intdiv(time(),86400)-4)*86400 ||
            !preg_match('/^(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?$/D', $total, $price) ||
            !preg_match('/^([0-8])(?:\.([0-9]{1,8}))?$/D', $rate, $fx)) {
            throw new RuntimeException('Invalid quote');
        }
        $cents = (int)($price[1].str_pad($price[2] ?? '', 2, '0'));
        $units = (int)($fx[1].str_pad($fx[2] ?? '', 8, '0'));
        if ($cents === 0 || $units === 0 || PHP_INT_SIZE !== 8) {
            throw new RuntimeException('Invalid amount');
        }
        $usd = intdiv($cents * $units + 99999999, 100000000);
        $amount = intdiv($usd,100).'.'.sprintf('%02d', $usd%100);
        $label = $total.' '.$currency.' · 1 '.$currency.' = '.$rate.' USD · '.$date;
        return compact('amount','label');
    }
}

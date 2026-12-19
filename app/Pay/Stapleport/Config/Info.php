<?php
declare(strict_types=1);

use App\Consts\Pay;

return [
    'name' => 'Stapleport Collect',
    'version' => '0.2.0',
    'author' => 'Stapleport',
    'website' => 'https://collect.stapleport.com/',
    'description' => '商品订单按人民币报价。测试链不发货。正式 BSC 收款请配置定时补查。',
    'options' => ['usdsp' => 'USDSP · 测试链，不发货', 'usdt' => 'USDT · BSC 正式付款'],
    'callback' => [
        Pay::IS_SIGN => true,
        Pay::IS_STATUS => true,
        Pay::FIELD_STATUS_KEY => 'state',
        Pay::FIELD_STATUS_VALUE => 'paid',
        Pay::FIELD_ORDER_KEY => 'trade',
        Pay::FIELD_AMOUNT_KEY => 'cny',
        Pay::FIELD_RESPONSE => 'success'
    ]
];

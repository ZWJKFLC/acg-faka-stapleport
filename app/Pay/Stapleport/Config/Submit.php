<?php
declare(strict_types=1);

return [
    [
        'title' => '收款钱包公开地址',
        'name' => 'treasury',
        'type' => 'input',
        'required' => true,
        'placeholder' => '0x 开头的 42 位地址，切勿填写私钥或助记词'
    ],
    [
        'title' => '网络（留空测试）',
        'name' => 'network',
        'type' => 'input',
        'required' => false,
        'placeholder' => '测试 sp-testnet，正式 bsc'
    ]
];

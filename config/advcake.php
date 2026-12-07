<?php

declare(strict_types=1);

return [
    'namespace' => 'leads',
    'mapping'   => [
        'amount'      => ['price', 'orderBasket.0.price'],
        'status'      => [
            'field'   => 'status',
            'mapping' => [
                'NEW'               => 1,
                'RE_LEAD'           => 1,
                'ASSIGNED'          => 2,
                'IN_PROCESS'        => 2,
                'UNABLE_TO_CONTACT' => 3,
                'SCRIPT_FAILS'      => 3,
                'UHB'               => 2,
                'POTENTIAL'         => 2,
                'DAI'               => 2,
                'DUPLICATE'         => 3,
                'JUNK'              => 3,
                'CONVERTED'         => 2,
                'WON'               => 2,
            ],
            'default' => 1,
        ],
        'url'         => 'url',
        'description' => 'description',
        'trackId'     => 'id',
        'id'          => 'trackId',
        'promo_code'  => 'promoCode',
        'productId'   => 'orderBasket.0.id',
        'orderTitle'  => 'orderBasket.0.name',
    ],
];
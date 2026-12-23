<?php

declare(strict_types=1);

// PS: payment status and the operations journal of a request. The screens of the feature add their strings here.
return [
    'status' => [
        'unpaid' => 'Не оплачен',
        'partial' => 'Оплачен частично',
        'paid' => 'Оплачен',
        'refunded' => 'Возвращён',
    ],
    'kind' => [
        'payment' => 'Оплата',
        'refund' => 'Возврат',
    ],
];

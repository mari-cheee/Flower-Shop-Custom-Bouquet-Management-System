<?php
declare(strict_types=1);

function order_status_details(): array
{
    return [
        'pending' => ['Pending Verification', 'Your order is waiting for shop confirmation.'],
        'confirmed' => ['Assembling', 'Your order is confirmed and queued for preparation.'],
        'in_production' => ['Assembling', 'Our florist is preparing your bouquet.'],
        'ready' => ['Ready for Pickup', 'Your bouquet is ready at the shop.'],
        'out_for_delivery' => ['Out for Delivery', 'Your bouquet is on its way.'],
        'completed' => ['Completed', 'This order has been completed.'],
        'cancelled' => ['Cancelled', 'This order has been cancelled. Contact the shop if you need help.'],
    ];
}

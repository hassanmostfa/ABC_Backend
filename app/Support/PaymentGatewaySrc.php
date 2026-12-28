<?php

namespace App\Support;

class PaymentGatewaySrc
{
    public const KNET = 'knet';
    public const CC = 'cc';
    public const APPLE_PAY = 'apple_pay';

    /**
     * Online payment sources accepted when creating or paying an order.
     *
     * @return list<string>
     */
    public static function onlineOrderSources(): array
    {
        return [self::KNET, self::CC, self::APPLE_PAY];
    }

    public static function onlineOrderInRule(): string
    {
        return 'in:' . implode(',', self::onlineOrderSources());
    }

    public static function onlineOrderListLabel(): string
    {
        return 'knet, cc, or apple_pay';
    }
}

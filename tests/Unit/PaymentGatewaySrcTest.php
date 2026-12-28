<?php

namespace Tests\Unit;

use App\Services\Payment\OttuService;
use App\Support\PaymentGatewaySrc;
use Tests\TestCase;

class PaymentGatewaySrcTest extends TestCase
{
    public function test_online_order_sources_include_apple_pay(): void
    {
        $this->assertSame(['knet', 'cc', 'apple_pay'], PaymentGatewaySrc::onlineOrderSources());
        $this->assertSame('in:knet,cc,apple_pay', PaymentGatewaySrc::onlineOrderInRule());
    }

    public function test_ottu_maps_apple_pay_src_to_configured_pg_code(): void
    {
        config([
            'payments.mode' => 'test',
            'services.ottu.apple_pay_pg_code' => 'apple-pay-knet',
        ]);

        $service = new OttuService();
        $method = new \ReflectionMethod(OttuService::class, 'normalizeSrcToPgCode');
        $method->setAccessible(true);

        $this->assertSame('apple-pay-knet', $method->invoke($service, 'apple_pay'));
        $this->assertSame('apple-pay-knet', $method->invoke($service, 'apple-pay'));
        $this->assertSame('apple-pay-knet', $method->invoke($service, 'applepay'));
        $this->assertSame('knet', $method->invoke($service, 'knet'));
    }

    public function test_ottu_maps_cc_src_by_payments_mode(): void
    {
        $service = new OttuService();
        $method = new \ReflectionMethod(OttuService::class, 'normalizeSrcToPgCode');
        $method->setAccessible(true);

        config(['payments.mode' => 'test']);
        $this->assertSame('cyber-source-nbk', $method->invoke($service, 'cc'));

        config(['payments.mode' => 'live']);
        $this->assertSame('credit-card', $method->invoke($service, 'cc'));
    }

    public function test_subscription_pricing_keeps_apple_pay_as_payment_method(): void
    {
        $this->assertSame('apple_pay', \App\Support\SubscriptionPricing::paymentMethod('apple_pay'));
        $this->assertSame('credit_card', \App\Support\SubscriptionPricing::paymentMethod('cc'));
        $this->assertSame('knet', \App\Support\SubscriptionPricing::paymentMethod('knet'));
    }
}

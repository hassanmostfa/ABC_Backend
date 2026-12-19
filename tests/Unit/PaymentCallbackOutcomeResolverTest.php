<?php

namespace Tests\Unit;

use App\Services\Payment\OttuService;
use App\Services\Payment\PaymentCallbackOutcomeResolver;
use Tests\TestCase;

class PaymentCallbackOutcomeResolverTest extends TestCase
{
    public function test_paid_invoice_does_not_count_as_success_when_edit_payment_is_still_due(): void
    {
        $resolver = new PaymentCallbackOutcomeResolver();

        $outcome = $resolver->resolve(
            invoicePaid: true,
            editPaymentStillDue: true,
            sessionPaymentCompleted: false,
            hasInvoice: true,
            statusResult: [
                'is_success' => false,
                'is_failed' => false,
                'is_attempted' => true,
                'gateway_status_raw' => 'attempted',
                'gateway_state' => 'attempted',
            ],
            processResult: null,
            sessionId: 'sess-edit-1',
            redirectResult: null,
            redirectState: 'attempted',
            gatewayOrderMatches: true
        );

        $this->assertSame('failed', $outcome);
    }

    public function test_attempted_gateway_state_is_failed_even_without_edit_payment(): void
    {
        $resolver = new PaymentCallbackOutcomeResolver();

        $outcome = $resolver->resolve(
            invoicePaid: false,
            editPaymentStillDue: false,
            sessionPaymentCompleted: false,
            hasInvoice: true,
            statusResult: [
                'is_success' => false,
                'is_failed' => false,
                'is_attempted' => true,
                'gateway_status_raw' => 'attempted',
                'gateway_state' => 'attempted',
            ],
            processResult: null,
            sessionId: 'sess-1',
            redirectResult: null,
            redirectState: null,
            gatewayOrderMatches: true
        );

        $this->assertSame('failed', $outcome);
    }

    public function test_gateway_paid_session_shows_success_even_if_invoice_not_updated_yet(): void
    {
        $resolver = new PaymentCallbackOutcomeResolver();

        $outcome = $resolver->resolve(
            invoicePaid: false,
            editPaymentStillDue: true,
            sessionPaymentCompleted: false,
            hasInvoice: true,
            statusResult: [
                'is_success' => true,
                'is_failed' => false,
                'is_attempted' => false,
                'gateway_status_raw' => 'paid',
                'gateway_state' => 'paid',
            ],
            processResult: ['processed' => false],
            sessionId: 'sess-paid',
            redirectResult: null,
            redirectState: null,
            gatewayOrderMatches: true
        );

        $this->assertSame('paid', $outcome);
    }

    public function test_already_paid_invoice_without_pending_edit_still_shows_success(): void
    {
        $resolver = new PaymentCallbackOutcomeResolver();

        $outcome = $resolver->resolve(
            invoicePaid: true,
            editPaymentStillDue: false,
            sessionPaymentCompleted: false,
            hasInvoice: true,
            statusResult: null,
            processResult: null,
            sessionId: '',
            redirectResult: null,
            redirectState: null,
            gatewayOrderMatches: true
        );

        $this->assertSame('paid', $outcome);
    }

    public function test_redirect_params_alone_cannot_produce_paid(): void
    {
        $resolver = new PaymentCallbackOutcomeResolver();

        $outcome = $resolver->resolve(
            invoicePaid: false,
            editPaymentStillDue: false,
            sessionPaymentCompleted: false,
            hasInvoice: true,
            statusResult: null,
            processResult: null,
            sessionId: '',
            redirectResult: 'CAPTURED',
            redirectState: 'paid',
            gatewayOrderMatches: true
        );

        $this->assertNotSame('paid', $outcome);
        $this->assertSame('pending', $outcome);
    }

    public function test_ottu_attempted_is_not_classified_as_success(): void
    {
        $service = new OttuService();
        $result = $service->buildStatusResultFromWebhook([
            'state' => 'attempted',
            'amount' => '40.000',
            'currency_code' => 'KWD',
            'order_no' => 'CALS-2026-017525-P2026121909124217A7',
        ], 'sess-attempted');

        $this->assertFalse($result['is_success']);
        $this->assertFalse($result['is_failed']);
        $this->assertTrue($result['is_attempted']);
        $this->assertSame('attempted', $result['gateway_state']);
    }
}

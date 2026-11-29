<?php

namespace Tests\Unit;

use App\Services\YooKassa\YooKassaService;
use PHPUnit\Framework\TestCase;

class YooKassaOrderPaymentTest extends TestCase
{
    public function test_verified_provider_payment_must_match_order_and_amount(): void
    {
        $payment = [
            'id' => 'provider-payment',
            'status' => 'succeeded',
            'paid' => true,
            'amount' => '500.00',
            'currency' => 'RUB',
            'metadata' => ['orderId' => 'order-123'],
        ];
        $matches = fn (array $data) => YooKassaService::matchesOrderPayment($data, 'provider-payment', 'order-123', '500.00');
        self::assertTrue($matches($payment));
        foreach ([
            'id' => 'another-payment',
            'status' => 'waiting_for_capture',
            'paid' => false,
            'amount' => '499.99',
            'currency' => 'USD',
            'metadata' => ['orderId' => 'another-order'],
        ] as $field => $value) {
            self::assertFalse($matches(array_replace($payment, [$field => $value])), $field);
        }
        self::assertFalse($matches(array_replace($payment, ['amount' => '500.001'])));
        self::assertTrue(YooKassaService::matchesOrderPayment(
            array_replace($payment, ['status' => 'waiting_for_capture']),
            'provider-payment', 'order-123', '500.00', 'waiting_for_capture'
        ));
    }
}

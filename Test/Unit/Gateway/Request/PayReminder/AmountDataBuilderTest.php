<?php
/**
 * Buckaroo Magento 2 payment module (https://www.buckaroo.eu/)
 *
 * Copyright (c) Buckaroo B.V.
 * See LICENSE for license details.
 *
 * Support: support@buckaroo.nl
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   MIT
 */
declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request\PayReminder;


use PHPUnit\Framework\Attributes\DataProvider;
use Buckaroo\Magento2\Gateway\Request\PayReminder\AmountDataBuilder;
use Buckaroo\Magento2\Service\PayReminderService;
use Buckaroo\Magento2\Test\Unit\Gateway\Request\AbstractDataBuilderTest;
use PHPUnit\Framework\MockObject\MockObject;

class AmountDataBuilderTest extends AbstractDataBuilderTest
{
    /**
     * @var MockObject|PayReminderService
     */
    private $payReminderServiceMock;

    /**
     * @var AmountDataBuilder
     */
    private $amountDataBuilder;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->payReminderServiceMock = $this->createMock(PayReminderService::class);

        $this->amountDataBuilder = new AmountDataBuilder($this->payReminderServiceMock);
    }

    /**
     *
     * @param string $serviceAction
     * @param float  $payRemainder
     * @param array  $expectedResult
     */
    #[DataProvider('buildDataProvider')]
    public function testBuild(string $serviceAction, float $payRemainder, array $expectedResult): void
    {
        $incrementId = '100000001';

        $this->orderMock->method('getIncrementId')
            ->willReturn($incrementId);
        $this->orderMock->method('getQuoteId')->willReturn('7');

        $this->payReminderServiceMock->method('getServiceAction')
            ->with($incrementId, 'pay', 'payRemainder', 7)
            ->willReturn($serviceAction);

        if ($expectedResult !== []) {
            $this->payReminderServiceMock->method('getPayRemainder')
                ->with($this->orderMock)
                ->willReturn($payRemainder);
        }

        $result = $this->amountDataBuilder->build(['payment' => $this->getPaymentDOMock()]);
        $this->assertEquals($expectedResult, $result);
    }

    /**
     * @return array
     */
    public static function buildDataProvider(): array
    {
        return [
            ['payRemainder', 123.45, ['amountDebit' => 123.45]],
            ['payRemainderEncrypted', 123.45, ['amountDebit' => 123.45]],
            ['payRemainderWithToken', 123.45, ['amountDebit' => 123.45]],
            ['payWithToken', 0, []],
            ['otherAction', 0, []],
        ];
    }
}

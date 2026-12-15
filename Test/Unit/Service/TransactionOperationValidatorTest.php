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

namespace Buckaroo\Magento2\Test\Unit\Service;

use Buckaroo\Magento2\Gateway\Http\Client\TransactionType;
use Buckaroo\Magento2\Gateway\Request\CreditManagement\BuilderComposite;
use Buckaroo\Magento2\Gateway\Request\FollowUpOperationDataBuilder;
use Buckaroo\Magento2\Service\TransactionOperationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TransactionOperationValidatorTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array, 2: bool}>
     */
    public static function operationProvider(): array
    {
        $marker = [TransactionOperationValidator::FOLLOW_UP_OPERATION => true];

        return [
            'refund'                      => [TransactionType::REFUND, [], true],
            'capture'                     => [TransactionType::CAPTURE, [], true],
            'cancel authorize'            => [TransactionType::CANCEL, [], true],
            'cancel reserve'              => [TransactionType::CANCEL_RESERVE, [], true],
            'update reserve'              => [TransactionType::UPDATE_RESERVE, [], true],
            'extend reserve'              => [TransactionType::EXTEND_RESERVE, [], true],
            'new payment'                 => [TransactionType::PAY, [], false],
            'reserve'                     => [TransactionType::RESERVE, [], false],
            'pay remainder'               => [TransactionType::PAY_REMAINDER, [], false],
            'capture sent as pay'         => [TransactionType::PAY, $marker, true],
            'marker not set to true'      => [TransactionType::PAY, [TransactionOperationValidator::FOLLOW_UP_OPERATION => 1], false],
            'marker false'                => [TransactionType::PAY, [TransactionOperationValidator::FOLLOW_UP_OPERATION => false], false],
            'credit management refund'    => [TransactionType::PAY, [BuilderComposite::TYPE_REFUND => ['x' => 1]], true],
            'credit management void'      => [TransactionType::PAY, [BuilderComposite::TYPE_VOID => ['x' => 1]], true],
            'empty credit management'     => [TransactionType::PAY, [BuilderComposite::TYPE_REFUND => []], false],
        ];
    }

    #[DataProvider('operationProvider')]
    public function testFollowUpsAreRecognised(string $action, array $data, bool $expected): void
    {
        $this->assertSame($expected, (new TransactionOperationValidator())->shouldSkipActiveCheck($action, $data));
    }

    public function testDefaultFollowUpActions(): void
    {
        $this->assertSame(
            [
                TransactionType::REFUND,
                TransactionType::CAPTURE,
                TransactionType::CANCEL,
                TransactionType::CANCEL_RESERVE,
                TransactionType::UPDATE_RESERVE,
                TransactionType::EXTEND_RESERVE,
            ],
            (new TransactionOperationValidator())->getPostTransactionActions()
        );
    }

    public function testConfiguredActionsReplaceTheDefaults(): void
    {
        $validator = new TransactionOperationValidator([TransactionType::REFUND]);

        $this->assertTrue($validator->shouldSkipActiveCheck(TransactionType::REFUND));
        $this->assertFalse($validator->shouldSkipActiveCheck(TransactionType::UPDATE_RESERVE));
    }

    public function testTheBuilderMarksTheRequestAsAFollowUp(): void
    {
        $data = (new FollowUpOperationDataBuilder())->build([]);

        $this->assertSame([TransactionOperationValidator::FOLLOW_UP_OPERATION => true], $data);
        $this->assertTrue((new TransactionOperationValidator())->shouldSkipActiveCheck(TransactionType::PAY, $data));
    }
}

<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please send an email
 * to support@buckaroo.nl so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade this module to newer
 * versions in the future. If you wish to customize this module for your
 * needs please contact support@buckaroo.nl for more information.
 *
 * @copyright Copyright (c) Buckaroo B.V.
 * @license   https://tldrlegal.com/license/mit-license
 */

namespace Buckaroo\Magento2\Test\Unit\Model\Validator;

use Buckaroo\Magento2\Gateway\Http\Client\Json;
use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Logging\Log;
use Buckaroo\Magento2\Logging\Mail;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\Validator\PushStatusConfirmation;
use Buckaroo\Magento2\Observer\AddInTestModeMessage;
use Magento\Framework\Encryption\Encryptor;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class PushStatusConfirmationTest extends TestCase
{
    private const KEY = 'E213D80EA4D342EF9F8D9D11023614A0';

    /** @var MockObject|Json */
    private $client;

    /** @var MockObject|Data */
    private $helper;

    /** @var bool|null */
    private $storedTestMode = true;

    protected function setUp(): void
    {
        $this->client = $this->createMock(Json::class);
        $this->helper = $this->createMock(Data::class);
    }

    public function testConfirmsAPaymentBuckarooReportsAsPaid(): void
    {
        $this->client->expects($this->once())->method('setSecretKey')->with('secret');
        $this->client->expects($this->once())->method('setWebsiteKey')->with('website');
        $this->client->expects($this->once())
            ->method('doStatusRequest')
            ->with(self::KEY, Data::MODE_TEST)
            ->willReturn($this->buckarooStatus());

        $this->assertTrue($this->confirms($this->push()));
    }

    public function testUsesTheMethodModeWhenTheTestModeIsNotStored(): void
    {
        $this->storedTestMode = null;
        $this->helper->expects($this->once())
            ->method('getMode')
            ->with('buckaroo_magento2_giftcards')
            ->willReturn(Data::MODE_LIVE);
        $this->client->expects($this->once())
            ->method('doStatusRequest')
            ->with(self::KEY, Data::MODE_LIVE)
            ->willReturn($this->buckarooStatus());

        $this->assertTrue($this->confirms($this->push()));
    }

    public static function refusedProvider(): array
    {
        return [
            'not paid at Buckaroo' => [[], ['Status' => ['Code' => ['Code' => 890]]]],
            'other invoice' => [[], ['Invoice' => '300001012']],
            'other amount' => [['brq_amount' => '100.00'], []],
            'other currency' => [['brq_currency' => 'USD'], []],
            'amount not a number' => [[], ['AmountDebit' => 'x']],
        ];
    }

    /**
     * @dataProvider refusedProvider
     */
    public function testRefusesWhenBuckarooDoesNotReportTheSamePayment(array $push, array $status): void
    {
        $this->client->method('doStatusRequest')->willReturn(array_merge($this->buckarooStatus(), $status));

        $this->assertFalse($this->confirms($this->push($push)));
    }

    public function testRefusesWhenTheLookupFails(): void
    {
        $this->client->method('doStatusRequest')->willReturn(false);

        $this->assertFalse($this->confirms($this->push()));
    }

    public function testRefusesWhenTheLookupThrows(): void
    {
        $this->client->method('doStatusRequest')->willThrowException(new \RuntimeException('timeout'));

        $this->assertFalse($this->confirms($this->push()));
    }

    public function testRefusesAPaymentWithoutTransactionKey(): void
    {
        $this->client->expects($this->never())->method('doStatusRequest');

        $this->assertFalse($this->confirms($this->push(['brq_transactions' => ''])));
    }

    public function testRefusesAStatusCodeThatIsNotANumber(): void
    {
        $this->client->expects($this->never())->method('doStatusRequest');

        $this->assertFalse($this->confirms($this->push(['brq_statuscode' => '190x'])));
        $this->assertFalse($this->confirms($this->push(['brq_statuscode' => null])));
    }

    public function testUsesLiveModeForAPaymentStoredAsLive(): void
    {
        $this->storedTestMode = false;
        $this->helper->expects($this->never())->method('getMode');
        $this->client->expects($this->once())
            ->method('doStatusRequest')
            ->with(self::KEY, Data::MODE_LIVE)
            ->willReturn($this->buckarooStatus());

        $this->assertTrue($this->confirms($this->push()));
    }

    public function testDoesNotLookUpPushesWithoutStatusCode(): void
    {
        $this->client->expects($this->never())->method('doStatusRequest');

        $push = $this->push(['brq_invoicekey' => 'INVOICE-KEY', 'brq_schemekey' => 'SCHEME-KEY']);
        unset($push['brq_statuscode']);

        $this->assertTrue($this->confirms($push));
    }

    public function testDoesNotLookUpDataRequestPushes(): void
    {
        $this->client->expects($this->never())->method('doStatusRequest');

        $this->assertTrue($this->confirms($this->push(['brq_transactions' => '', 'brq_datarequest' => 'DATAREQUEST-KEY'])));
    }

    public function testDoesNotLookUpOtherStatusesOrRefunds(): void
    {
        $this->client->expects($this->never())->method('doStatusRequest');

        $this->assertTrue($this->confirms($this->push(['brq_statuscode' => '890'])));
        $this->assertTrue($this->confirms($this->push(['brq_amount_credit' => '40.05'])));
    }

    private function confirms(array $postData): bool
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn('buckaroo_magento2_giftcards');
        $payment->method('getAdditionalInformation')->willReturnMap([
            [AddInTestModeMessage::PAYMENT_IN_TEST_MODE, $this->storedTestMode],
        ]);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getIncrementId')->willReturn('300001011');

        $account = $this->getMockBuilder(Account::class)
            ->disableOriginalConstructor()
            ->addMethods(['getMerchantKey', 'getSecretKey'])
            ->getMock();
        $account->method('getSecretKey')->willReturn('enc-secret');
        $account->method('getMerchantKey')->willReturn('enc-website');

        $encryptor = $this->createMock(Encryptor::class);
        $encryptor->method('decrypt')->willReturnMap([['enc-secret', 'secret'], ['enc-website', 'website']]);

        return (new PushStatusConfirmation(
            $this->client,
            $account,
            $encryptor,
            $this->helper,
            $this->createLogMock()
        ))->confirms($order, $postData);
    }

    /**
     * Log::__destruct() mails the debug buffer, so the double needs a Mail instance.
     */
    private function createLogMock(): Log
    {
        $log = $this->createMock(Log::class);
        $mail = new \ReflectionProperty(Log::class, 'mail');
        if (PHP_VERSION_ID < 80100) {
            $mail->setAccessible(true);
        }
        $mail->setValue($log, $this->createMock(Mail::class));

        return $log;
    }

    private function push(array $override = []): array
    {
        return array_merge([
            'brq_amount'        => '40.05',
            'brq_currency'      => 'EUR',
            'brq_invoicenumber' => '300001011',
            'brq_statuscode'    => '190',
            'brq_transactions'  => self::KEY,
        ], $override);
    }

    private function buckarooStatus(): array
    {
        return [
            'Key'         => self::KEY,
            'Status'      => ['Code' => ['Code' => 190]],
            'Invoice'     => '300001011',
            'Currency'    => 'EUR',
            'AmountDebit' => 40.05,
        ];
    }
}

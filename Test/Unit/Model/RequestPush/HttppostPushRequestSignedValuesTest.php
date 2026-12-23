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

namespace Buckaroo\Magento2\Test\Unit\Model\RequestPush;

use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Model\Validator\Push as ValidatorPush;
use PHPUnit\Framework\TestCase;

/**
 * The signature of an HTTP post push covers the decoded values, so those are the values that are read.
 */
class HttppostPushRequestSignedValuesTest extends TestCase
{
    public function testValuesAreReadDecoded(): void
    {
        $request = $this->request([
            'brq_ordernumber'       => '30000115&#52;',
            'brq_invoicenumber'     => '30000115&#x34;',
            'brq_statuscode'        => '19&#48;',
            'brq_amount'            => '4&#48;.05',
            'brq_transactions'      => '&#65;BC',
            'brq_customer_name'     => 'Jansen &amp; Zn',
            'ADD_service_action'    => 'p&#97;y',
            'brq_SERVICE_visa_Authentication' => '&#85;',
        ]);

        $this->assertSame('300001154', $request->getOrderNumber());
        $this->assertSame('300001154', $request->getInvoiceNumber());
        $this->assertSame('190', $request->getStatusCode());
        $this->assertSame('40.05', $request->getAmount());
        $this->assertSame('ABC', $request->getTransactions());
        $this->assertSame('Jansen & Zn', $request->getCustomerName());
        $this->assertSame('pay', $request->getAdditionalInformation('service_action'));
        $this->assertSame('U', $request->getServiceVisaAuthentication());
        $this->assertSame('300001154', $request->getData()['brq_ordernumber']);
    }

    public function testPlainValuesAreUnchanged(): void
    {
        $request = $this->request(['brq_description' => 'Order 300001154', 'brq_amount' => '40.05']);

        $this->assertSame('Order 300001154', $request->getDescription());
        $this->assertSame('40.05', $request->getAmount());
    }

    public function testValuesThatAreNotTextAreKept(): void
    {
        $request = $this->request(['brq_amount' => ['4&#48;.05']]);

        $this->assertSame(['4&#48;.05'], $request->getAmount());
    }

    public function testOriginalRequestKeepsTheReceivedValuesForTheSignatureCheck(): void
    {
        $received = ['brq_OrderNumber' => '30000115&#52;', 'brq_signature' => 'abc'];

        $this->assertSame($received, $this->request($received)->getOriginalRequest());
    }

    private function request(array $data): HttppostPushRequest
    {
        return new HttppostPushRequest($data, $this->createMock(ValidatorPush::class));
    }
}

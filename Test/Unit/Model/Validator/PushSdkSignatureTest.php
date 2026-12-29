<?php

declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Model\Validator;

use Buckaroo\Config\DefaultConfig;
use Buckaroo\Handlers\HMAC\Generator;
use Buckaroo\Magento2\Model\Adapter\BuckarooAdapter;
use Buckaroo\Magento2\Model\ConfigProvider\Account;
use Buckaroo\Magento2\Model\ConfigProvider\Factory;
use Buckaroo\Magento2\Model\RequestPush\JsonPushRequest;
use Buckaroo\Magento2\Helper\Data;
use Buckaroo\Magento2\Logging\BuckarooLoggerInterface;
use Buckaroo\Magento2\Model\RequestPush\HttppostPushRequest;
use Buckaroo\Magento2\Model\RequestPush\RequestPushFactory;
use Buckaroo\Magento2\Model\Validator\Push;
use Buckaroo\Magento2\Model\Validator\PushSDK;
use Buckaroo\Magento2\Service\Push\RequestUriResolver;
use Buckaroo\Magento2\Service\Store\PushUrlBuilder;
use Buckaroo\Magento2\Test\BaseTest;
use Laminas\Uri\Http as HttpUri;
use Magento\Framework\Encryption\Encryptor;
use Magento\Framework\Locale\Resolver;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\Request;
use Magento\Framework\Webapi\Rest\Request as RestRequest;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Wires the full push-validation delegation stack (adapter + SDK config + JSON/HMAC),
 * so a high collaborator count is inherent to what it exercises.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class PushSdkSignatureTest extends BaseTest
{
    private const WEBSITE = 'test-website';
    private const SECRET = 'test-secret';
    private const URI = 'https://example.com/rest/V1/buckaroo/push';

    protected $instanceClass = BuckarooAdapter::class;

    public function testJsonCannotUseAValidFormSignatureWithoutHmac(): void
    {
        foreach (['Transaction', 'DataRequest'] as $root) {
            $payload = [
                $root => ['Invoice' => 'OTHER-ORDER', 'Status' => ['Code' => ['Code' => 190]]],
                'brq_statuscode' => '690',
                'brq_websitekey' => self::WEBSITE,
                'brq_signature' => sha1('brq_statuscode=690brq_websitekey=' . self::WEBSITE . self::SECRET),
            ];
            foreach ([false, '', null] as $header) {
                $this->assertFalse($this->request($payload, $header)->validate(), $root);
            }
        }
    }

    public function testValidHmacCoversTheEntireJsonEnvelope(): void
    {
        foreach (['Transaction', 'DataRequest'] as $root) {
            $payload = [$root => ['Invoice' => 'SIGNED-ORDER', 'Status' => ['Code' => ['Code' => 690]]]];
            $header = (new Generator(new DefaultConfig(self::WEBSITE, self::SECRET), $payload, self::URI))->generate();
            $this->assertTrue($this->request($payload, $header)->validate(), $root);

            $payload[$root]['Status']['Code']['Code'] = 190;
            $payload['brq_statuscode'] = '690';
            $payload['brq_websitekey'] = self::WEBSITE;
            $payload['brq_signature'] = sha1('brq_statuscode=690brq_websitekey=' . self::WEBSITE . self::SECRET);
            $this->assertFalse($this->request($payload, $header)->validate(), $root);
        }
    }

    /**
     * End to end over the real HMAC: the gateway called a URL with index.php that the rebuilt
     * push URL does not reproduce. Reading it from the request is what makes this verify; the
     * same signature presented on a different path must not.
     */
    public function testSignatureOverTheCalledUriVerifiesWithoutTheRebuiltUrl(): void
    {
        $called = 'https://shop.example/index.php/rest/default/V1/buckaroo/push';
        $payload = ['Transaction' => ['Invoice' => 'SIGNED-ORDER', 'Status' => ['Code' => ['Code' => 190]]]];
        $header = (new Generator(new DefaultConfig(self::WEBSITE, self::SECRET), $payload, $called))->generate();

        $this->assertTrue($this->validator(json_encode($payload), $header, $called)->validate(null));
        $this->assertFalse(
            $this->validator(json_encode($payload), $header, 'https://shop.example/rest/other/V1/buckaroo/push')
                ->validate(null)
        );
    }

    public function testAdapterStillSelectsHttpPostForFormPayloads(): void
    {
        $payload = [
            'Brq_statuscode' => '190',
            'Brq_websitekey' => self::WEBSITE,
            'Brq_Signature' => sha1('Brq_statuscode=190Brq_websitekey=' . self::WEBSITE . self::SECRET),
        ];
        $adapter = $this->adapter();
        $this->assertTrue($adapter->validate($payload, null, null));

        $payload['brq_statuscode'] = '690';
        $this->assertFalse($adapter->validate($payload, null, null));
    }

    /**
     * The refund push of a VVV gift card has a field name with a space
     */
    public function testAFormPushWithASpaceInAFieldNameIsAccepted(): void
    {
        $field = 'brq_SERVICE_vvvgiftcard_Additional Info';
        $signature = sha1(
            'brq_amount_credit=10.00' . $field . '=Giftcard email sentbrq_statuscode=190brq_websitekey='
            . self::WEBSITE . self::SECRET
        );
        $body = 'brq_amount_credit=10.00&' . $field . '=Giftcard+email+sent&brq_statuscode=190&brq_websitekey='
            . self::WEBSITE . '&brq_signature=' . $signature;

        $push = $this->formPush($body);
        $this->assertTrue($push->validate());
        $this->assertSame('190', $push->getStatusCode());
        $this->assertSame('10.00', $push->getAmountCredit());

        $this->assertFalse($this->formPush(str_replace('=10.00', '=99.00', $body))->validate());
        $this->assertFalse($this->formPush(str_replace('Additional Info', 'Additional_Info', $body))->validate());
    }

    /**
     * @dataProvider creditManagementLinks
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('creditManagementLinks')]
    public function testAFormMessageWithACreditManagementLinkIsAccepted(string $field, string $link): void
    {
        $fields = ['brq_amount' => '22.00', $field => $link, 'brq_statuscode' => '190', 'add_note' => 'A &amp; B'];
        $push = $this->formPush($this->signedBody($fields));

        $this->assertTrue($push->validate());
        $this->assertSame('190', $push->getStatusCode());
        $this->assertSame($link, $push->getData()[strtolower($field)]);
    }

    public static function creditManagementLinks(): array
    {
        $invoice = 'https://testcheckout.buckaroo.nl/html/?brq_paydirect_inv=DBBE31BD66AF48C2A64B553577D21F9F';

        return [
            'payment'     => ['brq_SERVICE_creditmanagement3_InvoicePayLink', $invoice],
            'invoice'     => ['brq_InvoicePayLink', $invoice],
            'debtor file' => ['brq_DebtorFilePayLink', 'https://checkout.buckaroo.nl/html/?brq_paydirect_debtor_file=123'],
        ];
    }

    public function testAFormMessageWithACreditManagementLinkMustBeCompleteAndUnchanged(): void
    {
        $name = 'brq_SERVICE_creditmanagement3_InvoicePayLink';
        $link = 'https://checkout.buckaroo.nl/html/?brq_paydirect_inv=DBBE31BD66AF48C2A64B553577D21F9F';
        $fields = ['brq_amount' => '22.00', $name => $link, 'brq_statuscode' => '190'];
        $body = $this->signedBody($fields);
        $this->assertTrue($this->formPush($body)->validate());

        $changed = [
            str_replace('=22.00', '=99.00', $body),
            str_replace('DBBE31BD', '00000000', $body),
            str_replace('brq_statuscode=190&', '', $body),
            str_replace('brq_signature=', 'brq_other=', $body),
            $body . '&brq_extra=1',
            $body . '&BRQ_amount=22.00',
            $body . '&brq_list[]=1',
        ];
        foreach ($changed as $content) {
            $this->assertFalse($this->formPush($content)->validate(), $content);
        }
    }

    public function testOtherValuesAreStillRefusedInAMessageWithACreditManagementLink(): void
    {
        $name = 'brq_InvoicePayLink';
        $link = 'https://checkout.buckaroo.nl/html/?brq_paydirect_inv=DBBE31BD66AF48C2A64B553577D21F9F';
        $refused = [
            [$name => $link . 'brq_x=1'],
            [$name => $link . '&brq_x=1'],
            [$name => $link . "\n"],
            [$name => 'text ' . $link],
            ['brq_customer_name' => $link],
            ['add_InvoicePayLink' => $link],
            [$name => $link, 'brq_customer_name' => 'Name brq_x=1'],
            [$name => $link, 'brq_websitekey' => 'other-website'],
        ];
        foreach ($refused as $fields) {
            $this->assertFalse($this->formPush($this->signedBody($fields))->validate(), json_encode($fields));
        }
    }

    private function signedBody(array $fields): string
    {
        $fields += ['brq_websitekey' => self::WEBSITE];
        uksort($fields, 'strcasecmp');
        $content = '';
        foreach ($fields as $field => $value) {
            $content .= $field . '=' . html_entity_decode($value);
        }

        return http_build_query($fields + ['brq_signature' => sha1($content . self::SECRET)]);
    }

    private function formPush(string $body): HttppostPushRequest
    {
        parse_str($body, $postData);
        $request = $this->createStub(RestRequest::class);
        $request->method('getContentType')->willReturn('application/x-www-form-urlencoded');
        $request->method('getContent')->willReturn($body);
        $request->method('getPostValue')->willReturn($postData);
        $logger = $this->createStub(BuckarooLoggerInterface::class);
        $validator = new Push($this->createStub(Data::class), $logger, $this->adapter());
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('create')->willReturnCallback(
            static fn(string $type, array $arguments) => new $type($arguments['requestData'], $validator)
        );

        return (new RequestPushFactory($objectManager, $request, $logger))->create();
    }

    public function testSdkRejectsMalformedInputThroughMagentoValidator(): void
    {
        foreach (['{invalid json', 'null', '[]'] as $payload) {
            $this->assertFalse($this->validator($payload, 'invalid-header')->validate(null));
        }
        $payload = ['Transaction' => ['Invoice' => 'TEST']];
        $this->assertFalse($this->request($payload, 'invalid-header')->validate());
    }

    private function request(array $payload, $header): JsonPushRequest
    {
        return new JsonPushRequest($payload, $this->validator(json_encode($payload), $header));
    }

    private function validator(string $content, $header, string $calledUri = self::URI): PushSDK
    {
        $httpRequest = $this->createStub(Request::class);
        $httpRequest->method('getContent')->willReturn($content);
        $httpRequest->method('getHeader')->willReturnCallback(
            fn(string $name) => $name === 'Authorization' ? $header : false
        );
        $httpRequest->method('getUri')->willReturn(new HttpUri($calledUri));
        $httpRequest->method('getScheme')->willReturn('https');
        $pushUrlBuilder = $this->createStub(PushUrlBuilder::class);
        $pushUrlBuilder->method('getCandidateUris')->willReturn([self::URI]);

        return new PushSDK(
            $this->adapter(),
            $httpRequest,
            $pushUrlBuilder,
            new RequestUriResolver($httpRequest),
            $this->createStub(BuckarooLoggerInterface::class)
        );
    }

    private function adapter(): BuckarooAdapter
    {
        $account = $this->createStub(Account::class);
        $account->method('getActive')->willReturn(2);
        $account->method('getMerchantKey')->willReturn(self::WEBSITE);
        $account->method('getSecretKey')->willReturn(self::SECRET);
        $factory = $this->createStub(Factory::class);
        $factory->method('get')->willReturn($account);
        $encryptor = $this->createStub(Encryptor::class);
        $encryptor->method('decrypt')->willReturnArgument(0);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $locale = $this->createStub(Resolver::class);
        $locale->method('getLocale')->willReturn('en_US');

        return $this->getInstance([
            'configProviderFactory' => $factory,
            'encryptor' => $encryptor,
            'storeManager' => $storeManager,
            'localeResolver' => $locale,
        ]);
    }
}

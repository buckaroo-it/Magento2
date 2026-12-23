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

namespace Buckaroo\Magento2\Test\Unit\Service\EmailProvider\Transport;

use Buckaroo\Magento2\Logging\Log;
use Buckaroo\Magento2\Model\ConfigProvider\ExternalEmailProvider;
use Buckaroo\Magento2\Service\EmailProvider\Transport\ApiTransport;
use Magento\Framework\Exception\MailException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ApiTransportTest extends TestCase
{
    #[DataProvider('acceptedProvider')]
    public function testAcceptedEmailIsReportedAsSent(string $body, ?string $messageId, array $response): void
    {
        $result = $this->send(200, $body);

        $this->assertTrue($result['success']);
        $this->assertSame($messageId, $result['message_id']);
        $this->assertSame($response, $result['response']);
    }

    public static function acceptedProvider(): array
    {
        return [
            'object with an ID' => ['{"id":"abc"}', 'abc', ['id' => 'abc']],
            'text in JSON'      => ['"OK"', null, []],
            'true'              => ['true', null, []],
            'null'              => ['null', null, []],
            'plain text'        => ['Accepted', null, []],
            'empty'             => ['', null, []],
        ];
    }

    public function testRefusedEmailThrowsAMailException(): void
    {
        $this->expectException(MailException::class);
        $this->expectExceptionMessage('wrong sender');

        $this->send(400, '{"error":"wrong sender"}');
    }

    private function send(int $status, string $body): array
    {
        $config = $this->createMock(ExternalEmailProvider::class);
        $config->method('getApiEndpoint')->willReturn('https://mail.example.com/send');
        $config->method('getApiKey')->willReturn('key');
        $curl = $this->createMock(Curl::class);
        $curl->expects($this->once())->method('post');
        $curl->method('getStatus')->willReturn($status);
        $curl->method('getBody')->willReturn($body);

        return (new ApiTransport($config, $this->createMock(Log::class), $curl, new Json()))->send([
            'to_email' => 'klant@example.com',
            'from_email' => 'shop@example.com',
            'from_name' => 'Shop',
            'subject' => 'Complete your order',
            'body_html' => '<p>Hello</p>',
        ]);
    }
}

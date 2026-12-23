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
use Buckaroo\Magento2\Service\EmailProvider\Transport\SmtpTransport;
use Magento\Framework\Exception\MailException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

class SmtpTransportTest extends TestCase
{
    private const EMAIL = [
        'to_email' => 'klant@example.com',
        'to_name' => 'J. Jansen',
        'from_email' => 'shop@example.com',
        'from_name' => 'Shop',
        'subject' => 'Complete your order',
        'body_html' => '<p>Hello</p>',
    ];

    public function testSentEmailIsReportedWithItsMessageId(): void
    {
        $symfony = $this->createMock(EsmtpTransport::class);
        $sent = null;
        $symfony->expects($this->once())->method('send')->willReturnCallback(
            function (Email $email) use (&$sent): SentMessage {
                $sent = new SentMessage($email, Envelope::create($email));
                return $sent;
            }
        );

        $result = $this->transport($symfony)->send(self::EMAIL);

        $this->assertSame(
            ['success' => true, 'message' => 'Email sent via Provider SMTP', 'message_id' => $sent->getMessageId()],
            $result
        );
    }

    public function testSentEmailWithoutMessageIsReportedAsSent(): void
    {
        $symfony = $this->createMock(EsmtpTransport::class);
        $symfony->expects($this->once())->method('send')->willReturn(null);

        $result = $this->transport($symfony)->send(self::EMAIL);

        $this->assertTrue($result['success']);
        $this->assertNull($result['message_id']);
    }

    public function testFailedEmailThrowsAMailException(): void
    {
        $symfony = $this->createMock(EsmtpTransport::class);
        $symfony->method('send')->willThrowException(new TransportException('no connection'));

        $this->expectException(MailException::class);
        $this->expectExceptionMessage('Provider SMTP error: no connection');

        $this->transport($symfony)->send(self::EMAIL);
    }

    private function transport(EsmtpTransport $symfony): SmtpTransport
    {
        $config = $this->createMock(ExternalEmailProvider::class);
        $config->method('getProviderName')->willReturn('Provider');

        $transport = $this->getMockBuilder(SmtpTransport::class)
            ->setConstructorArgs([$config, $this->createMock(Log::class)])
            ->onlyMethods(['createTransport'])
            ->getMock();
        $transport->method('createTransport')->willReturn($symfony);

        return $transport;
    }
}

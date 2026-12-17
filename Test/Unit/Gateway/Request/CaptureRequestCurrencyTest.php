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

namespace Buckaroo\Magento2\Test\Unit\Gateway\Request;

use Buckaroo\Magento2\Gateway\Request\BasicParameter\CurrencyDataBuilder;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * A capture request without a currency is sent in the SDK's default currency (EUR), so a PLN
 * authorization of 229.50 was captured as 229.50 EUR. Every capture command wired in etc/di.xml
 * must therefore build its request with the CurrencyDataBuilder.
 */
class CaptureRequestCurrencyTest extends TestCase
{
    /**
     * @var SimpleXMLElement
     */
    private $di;

    protected function setUp(): void
    {
        $this->di = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
    }

    public function testEveryCaptureCommandSendsTheTransactionCurrency(): void
    {
        $captureCommands = [];
        foreach ($this->di->xpath('//virtualType/arguments/argument[@name="commands"]/item[@name="capture"]') as $item) {
            $captureCommands[trim((string)$item)] = true;
        }

        $this->assertContains('CreditcardCaptureCommand', array_keys($captureCommands));
        $this->assertContains('CreditcardEncryptedCaptureCommand', array_keys($captureCommands));

        foreach (array_keys($captureCommands) as $command) {
            $requestBuilder = $this->resolveRequestBuilder($command);
            $this->assertNotNull($requestBuilder, sprintf('No request builder found for "%s"', $command));
            $this->assertTrue(
                $this->compositeContains($requestBuilder, CurrencyDataBuilder::class),
                sprintf('Capture request "%s" (command "%s") does not send a currency', $requestBuilder, $command)
            );
        }
    }

    /**
     * Follow the virtualType chain (and capture wrappers such as the Klarna KP update-reservation
     * command) until a requestBuilder argument is found.
     */
    private function resolveRequestBuilder(string $command, array $seen = []): ?string
    {
        if (isset($seen[$command])) {
            return null;
        }
        $seen[$command] = true;

        $nodes = $this->di->xpath(sprintf('//virtualType[@name="%s"]', $command));
        if (empty($nodes)) {
            return null;
        }
        $node = $nodes[0];

        foreach (['requestBuilder', 'captureCommand'] as $argumentName) {
            $argument = $node->xpath(sprintf('arguments/argument[@name="%s"]', $argumentName));
            if (!empty($argument)) {
                $value = trim((string)$argument[0]);
                return $argumentName === 'requestBuilder' ? $value : $this->resolveRequestBuilder($value, $seen);
            }
        }

        return $this->resolveRequestBuilder((string)$node['type'], $seen);
    }

    private function compositeContains(string $composite, string $builderClass, array $seen = []): bool
    {
        if (isset($seen[$composite])) {
            return false;
        }
        $seen[$composite] = true;

        $items = $this->di->xpath(sprintf(
            '//virtualType[@name="%s"]/arguments/argument[@name="builders"]/item',
            $composite
        ));

        foreach ($items as $item) {
            $value = trim((string)$item);
            if ($value === $builderClass || $this->compositeContains($value, $builderClass, $seen)) {
                return true;
            }
        }

        return false;
    }
}

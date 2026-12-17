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

use Buckaroo\Magento2\Gateway\Http\Client\TransactionType;
use Buckaroo\Magento2\Gateway\Request\FollowUpOperationDataBuilder;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Every follow-up command wired in etc/di.xml (capture, refund, cancel, void, reservation updates) must be seen as
 * one by the adapter: either its action is on the follow-up list, or its request carries the follow-up marker.
 * Otherwise it is sent to the environment of the current configuration instead of the order's.
 */
class FollowUpCommandWiringTest extends TestCase
{
    private const FOLLOW_UP_POOL_ITEMS = [
        'capture', 'refund', 'cancel', 'void', 'update_reservation', 'extend_reservation', 'remove',
    ];

    /**
     * Arguments of a wrapper command that point to the commands it sends
     */
    private const WRAPPED_COMMANDS = ['captureCommand', 'updateReservationCommand'];

    /**
     * @var SimpleXMLElement
     */
    private $di;

    protected function setUp(): void
    {
        $this->di = simplexml_load_file(dirname(__DIR__, 4) . '/etc/di.xml');
    }

    public function testReservationUpdatesAreFollowUpActions(): void
    {
        $actions = $this->followUpActions();

        $this->assertContains(TransactionType::UPDATE_RESERVE, $actions);
        $this->assertContains(TransactionType::EXTEND_RESERVE, $actions);
        $this->assertNotContains(TransactionType::PAY, $actions);
    }

    public function testEveryFollowUpCommandIsSeenAsOne(): void
    {
        $actions = $this->followUpActions();
        $checked = [];

        foreach (self::FOLLOW_UP_POOL_ITEMS as $poolItem) {
            $xpath = sprintf('//virtualType/arguments/argument[@name="commands"]/item[@name="%s"]', $poolItem);
            foreach ($this->di->xpath($xpath) as $item) {
                foreach ($this->sentCommands(trim((string)$item)) as $command) {
                    $action = $this->clientAction($command);
                    $requestBuilder = $this->argument($command, 'requestBuilder');
                    $this->assertNotNull($action, sprintf('No client action found for "%s"', $command));
                    $this->assertTrue(
                        in_array($action, $actions, true)
                        || ($requestBuilder !== null
                            && $this->compositeContains($requestBuilder, FollowUpOperationDataBuilder::class)),
                        sprintf('"%s" (%s) is sent with "%s" and is not marked as a follow-up', $command, $poolItem, $action)
                    );
                    $checked[$command] = $action;
                }
            }
        }

        // The Klarna captures are sent as pay and rely on the marker
        $this->assertSame(TransactionType::PAY, $checked['KlarnaCaptureCommand'] ?? null);
        $this->assertSame(TransactionType::PAY, $checked['KlarnaKpCaptureCommand'] ?? null);
        $this->assertSame(TransactionType::UPDATE_RESERVE, $checked['KlarnaKpUpdateReservationCommand'] ?? null);
        $this->assertSame(TransactionType::EXTEND_RESERVE, $checked['KlarnaExtendReservationCommand'] ?? null);
    }

    public function testNewPaymentsAreNotMarkedAsFollowUps(): void
    {
        $markedRequests = [];
        $xpath = sprintf('//virtualType[arguments/argument[@name="builders"]/item[.="%s"]]', FollowUpOperationDataBuilder::class);
        foreach ($this->di->xpath($xpath) as $composite) {
            $markedRequests[] = (string)$composite['name'];
        }

        sort($markedRequests);
        $this->assertSame(['KlarnaCaptureRequest', 'KlarnaKpCaptureRequest'], $markedRequests);
    }

    /**
     * @return string[]
     */
    private function followUpActions(): array
    {
        $items = $this->di->xpath(
            '//type[@name="Buckaroo\Magento2\Service\TransactionOperationValidator"]'
            . '/arguments/argument[@name="postTransactionActions"]/item'
        );

        return array_map(static fn ($item) => constant(trim((string)$item)), $items);
    }

    /**
     * The gateway commands a pool command sends: itself, or the commands a wrapper sends
     *
     * @param string $command
     *
     * @return string[]
     */
    private function sentCommands(string $command): array
    {
        $wrapped = [];
        foreach (self::WRAPPED_COMMANDS as $argumentName) {
            $value = $this->argument($command, $argumentName);
            if ($value !== null) {
                $wrapped[] = $value;
            }
        }

        return $wrapped ?: [$command];
    }

    private function clientAction(string $command): ?string
    {
        $client = $this->argument($command, 'client');
        if ($client === null) {
            return null;
        }
        $action = $this->argument($client, 'action');

        return $action === null ? null : constant($action);
    }

    /**
     * An argument of a virtualType, following its type chain
     */
    private function argument(string $name, string $argumentName, array $seen = []): ?string
    {
        if (isset($seen[$name])) {
            return null;
        }
        $seen[$name] = true;

        $nodes = $this->di->xpath(sprintf('//virtualType[@name="%s"]', $name));
        if (empty($nodes)) {
            return null;
        }
        $argument = $nodes[0]->xpath(sprintf('arguments/argument[@name="%s"]', $argumentName));
        if (!empty($argument)) {
            return trim((string)$argument[0]);
        }

        return $this->argument((string)$nodes[0]['type'], $argumentName, $seen);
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

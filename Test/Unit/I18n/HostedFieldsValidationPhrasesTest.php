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

namespace Buckaroo\Magento2\Test\Unit\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The credit card hosted fields show these texts instead of the SDK's built-in wording,
 * so every shipped locale must translate them and the renderer must actually use them.
 */
class HostedFieldsValidationPhrasesTest extends TestCase
{
    private const PHRASES = [
        'This is a required field.',
        'Please enter a valid cardholder name.',
        'Please enter a valid card number.',
        'Please enter a valid expiry date.',
        'Please enter a valid CVC code.',
    ];

    private const RENDERER = '/view/frontend/web/js/view/payment/method-renderer/creditcards.js';

    public static function localeProvider(): array
    {
        $files = glob(dirname(__DIR__, 3) . '/i18n/*.csv') ?: [];
        $locales = [];
        foreach ($files as $file) {
            if (basename($file) !== 'en_US.csv') {
                $locales[basename($file, '.csv')] = [$file];
            }
        }

        return $locales;
    }

    #[DataProvider('localeProvider')]
    public function testLocaleTranslatesTheHostedFieldsValidationPhrases(string $file): void
    {
        $translations = [];
        $handle = fopen($file, 'r');
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (count($row) >= 2) {
                $translations[$row[0]] = $row[1];
            }
        }
        fclose($handle);

        foreach (self::PHRASES as $phrase) {
            $this->assertArrayHasKey($phrase, $translations, basename($file) . ' misses "' . $phrase . '"');
            $this->assertNotSame('', trim($translations[$phrase]));
            $this->assertNotSame($phrase, $translations[$phrase], basename($file) . ' leaves "' . $phrase . '" in English');
        }
    }

    public function testRendererPassesTheTranslatablePhrasesToTheErrorGate(): void
    {
        $renderer = (string)file_get_contents(dirname(__DIR__, 3) . self::RENDERER);

        foreach (self::PHRASES as $phrase) {
            $this->assertStringContainsString("\$.mage.__('" . $phrase . "')", $renderer);
        }
        $this->assertStringContainsString('messages: this.getValidationMessages()', $renderer);
    }
}

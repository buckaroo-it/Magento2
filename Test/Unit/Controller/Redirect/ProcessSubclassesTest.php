<?php
/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the MIT License
 * It is available through the world-wide-web at this URL:
 * https://tldrlegal.com/license/mit-license
 * If you are unable to obtain it through the world-wide-web, please email
 * to support@buckaroo.nl, so we can send you a copy immediately.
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
declare(strict_types=1);

namespace Buckaroo\Magento2\Test\Unit\Controller\Redirect;

use Buckaroo\Magento2\Controller\Redirect\Process;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Controllers that extend Redirect\Process and have their own execute() are listed here, so that
 * a new one is reviewed before it is added.
 */
class ProcessSubclassesTest extends TestCase
{
    /**
     * Reviewed subclasses of Process with their own execute().
     *
     * @var string[]
     */
    private const REVIEWED_EXECUTE_OVERRIDES = [
        \Buckaroo\Magento2\Controller\Mrcash\Process::class,
        \Buckaroo\Magento2\Controller\Redirect\IdinProcess::class,
    ];

    public function testEveryProcessSubclassOverridingExecuteHasBeenReviewed(): void
    {
        $offenders = [];

        foreach ($this->processSubclasses() as $class) {
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            $declaringClass = $reflection->getMethod('execute')->getDeclaringClass()->getName();
            if ($declaringClass !== $class) {
                // Uses Process::execute().
                continue;
            }

            if (!in_array($class, self::REVIEWED_EXECUTE_OVERRIDES, true)) {
                $offenders[] = $class;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'Review the execute() of these controllers and add them to REVIEWED_EXECUTE_OVERRIDES: '
            . implode(', ', $offenders)
        );
    }

    /**
     * Discover all concrete controller classes that extend Redirect\Process.
     *
     * @return string[]
     */
    private function processSubclasses(): array
    {
        $controllerDir = dirname(__DIR__, 4) . '/Controller';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($controllerDir, \FilesystemIterator::SKIP_DOTS)
        );

        $classes = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = $this->classFromFile((string)$file);
            if ($class === null || !class_exists($class)) {
                continue;
            }

            if (is_subclass_of($class, Process::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * Derive the fully-qualified class name from a controller file path.
     *
     * @param string $path
     *
     * @return string|null
     */
    private function classFromFile(string $path): ?string
    {
        $marker = '/Controller/';
        $position = strpos($path, $marker);
        if ($position === false) {
            return null;
        }

        $relative = substr($path, $position + strlen($marker));
        $relative = substr($relative, 0, -strlen('.php'));

        return 'Buckaroo\\Magento2\\Controller\\' . str_replace('/', '\\', $relative);
    }
}

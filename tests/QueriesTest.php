<?php

declare(strict_types=1);

namespace Ray\MediaQuery;

use PHPUnit\Framework\TestCase;
use Ray\MediaQuery\FromDir\TodoAddInterface;
use Ray\MediaQuery\FromDir\TodoClass;
use Ray\MediaQuery\FromDir\TodoItemInterface;
use ReflectionMethod;

use function escapeshellarg;
use function exec;
use function implode;
use function sort;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use function var_export;

use const PHP_BINARY;

class QueriesTest extends TestCase
{
    public function testFromClasses(): void
    {
        $classes = [TodoAddInterface::class, TodoClass::class, TodoItemInterface::class];
        $mediaQueries = Queries::fromClasses($classes);
        $this->assertSame($classes, $mediaQueries->classes);
    }

    public function testFromDir(): void
    {
        $mediaQueries = Queries::fromDir(__DIR__ . '/Fake/FromDir');
        $classes = $mediaQueries->classes;
        sort($classes);
        $this->assertSame([
            TodoAddInterface::class,
            TodoClass::class,
            TodoItemInterface::class,
        ], $classes);
    }

    public function testFromDirCache(): void
    {
        $mediaQueries = Queries::fromDir(__DIR__ . '/Fake/FromDir');
        $classes = $mediaQueries->classes;
        sort($classes);
        $this->assertSame([
            TodoAddInterface::class,
            TodoClass::class,
            TodoItemInterface::class,
        ], $classes);
    }

    public function testFromDirInAPhar(): void
    {
        $phar = str_replace('\\', '/', sys_get_temp_dir()) . '/media-query-' . uniqid() . '.phar';
        $build = sprintf('(new Phar(%s))->buildFromDirectory(%s);', var_export($phar, true), var_export(__DIR__ . '/Fake/FromDir', true));
        exec(sprintf('%s -d phar.readonly=0 -r %s', escapeshellarg(PHP_BINARY), escapeshellarg($build)), $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));

        try {
            $classes = Queries::fromDir('phar://' . $phar)->classes;
        } finally {
            unlink($phar);
        }

        sort($classes);
        $this->assertSame([
            TodoAddInterface::class,
            TodoClass::class,
            TodoItemInterface::class,
        ], $classes);
    }

    public function testFromDirInvalidClass(): void
    {
        $mediaQueries = Queries::fromDir(__DIR__ . '/Fake/FromDirInvalidCase');
        $this->assertEmpty($mediaQueries->classes);
    }

    public function testTokenListsWithoutClassHaveNoClass(): void
    {
        $method = new ReflectionMethod(ClassesInDirectories::class, 'extractClassName');

        $this->assertNull($method->invoke(null, []));
        $this->assertNull($method->invoke(null, ['']));
    }
}

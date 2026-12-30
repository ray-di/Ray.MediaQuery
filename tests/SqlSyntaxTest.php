<?php

declare(strict_types=1);

namespace Ray\MediaQuery;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\MediaQuery\Exception\InvalidSqlException;

use function ini_set;
use function str_repeat;

class SqlSyntaxTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>}> */
    public static function splitProvider(): iterable
    {
        yield 'statements' => ['sqlite', 'A; B;', ['A', ' B', '']];
        yield 'line comment' => ['sqlite', "A -- x; y\n; B", ["A -- x; y\n", ' B']];
        yield 'block comment' => ['sqlite', 'A /* x; y **/; B', ['A /* x; y **/', ' B']];
        yield 'quote in a comment' => ['sqlite', "A -- it's\n; B -- isn't", ["A -- it's\n", " B -- isn't"]];
        yield 'string' => ['sqlite', "A 'it''s; x'; B", ["A 'it''s; x'", ' B']];
        yield 'comment mark in a string' => ['sqlite', "A '--'; B '/*'; C '*/'", ["A '--'", " B '/*'", " C '*/'"]];
        yield 'names' => ['sqlite', 'A "x;" `y;`; B', ['A "x;" `y;`', ' B']];
        yield 'backslash ends a string' => ['sqlite', "A 'C:\\'; B 'x'", ["A 'C:\\'", " B 'x'"]];
        yield 'open string' => ['sqlite', "A 'x; B", ["A 'x", ' B']];
        yield 'mysql backslash' => ['mysql', "A 'it\\'s; x'; B", ["A 'it\\'s; x'", ' B']];
        yield 'mysql hash comment' => ['mysql', "A # it's; y\n; B", ["A # it's; y\n", ' B']];
        yield 'mysql minus minus' => ['mysql', 'A 5--3; B', ['A 5--3', ' B']];
        yield 'mysql line comment' => ['mysql', "A -- x; y\n; B", ["A -- x; y\n", ' B']];
        yield 'pgsql hash operator' => ['pgsql', "A #>> '{x}'; B", ["A #>> '{x}'", ' B']];
        yield 'pgsql dollar quoted' => ['pgsql', "A \$\$x; it's\$\$; B \$f\$x; \$\$ y;\$f\$; C", ["A \$\$x; it's\$\$", ' B $f$x; $$ y;$f$', ' C']];
        yield 'pgsql escape string' => ['pgsql', "A E'it\\'s; x'; B 'C:\\'; C", ["A E'it\\'s; x'", " B 'C:\\'", ' C']];
        yield 'pgsql nested comment' => ['pgsql', 'A /* x /* y; */ z; */; B', ['A /* x /* y; */ z; */', ' B']];
        yield 'not utf-8' => ['sqlite', "A '\xE9;'; B -- \xE9;", ["A '\xE9;'", " B -- \xE9;"]];
    }

    /** @param list<string> $expected */
    #[DataProvider('splitProvider')]
    public function testSplit(string $driver, string $sql, array $expected): void
    {
        $this->assertSame($expected, (new SqlSyntax($driver))->split($sql));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function removeProvider(): iterable
    {
        yield 'safe comments stay' => ['sqlite', "/* 12:30 a::b */ A -- http://x\n", "/* 12:30 a::b */ A -- http://x\n"];
        yield 'closed quotes stay' => ['sqlite', "/* route='it\\'s?' \"x\" */ A", "/* route='it\\'s?' \"x\" */ A"];
        yield 'open quote' => ['sqlite', "A /* it's */B", 'A  B'];
        yield 'named parameter' => ['sqlite', "A -- :id\nB", "A  \nB"];
        yield 'numbered parameter' => ['sqlite', 'A /* why? */', 'A  '];
        yield 'string' => ['sqlite', "A '/* :id */' \"-- ?\"", "A '/* :id */' \"-- ?\""];
        yield 'optimizer hint' => ['mysql', "SELECT /*+ X('a' :id) */ 1", "SELECT /*+ X('a' :id) */ 1"];
        yield 'executable comment' => ['mysql', '/*!80000 A :id */ /*M! B ? */', '/*!80000 A :id */ /*M! B ? */'];
        yield 'mysql hash comment' => ['mysql', "A # it's\nB", "A  \nB"];
        yield 'mysql minus minus' => ['mysql', 'A 5--:id', 'A 5--:id'];
        yield 'pgsql hash operator' => ['pgsql', 'A #> :path', 'A #> :path'];
        yield 'pgsql nested comment' => ['pgsql', "A /* it's /* x */ y */ B", 'A   B'];
    }

    #[DataProvider('removeProvider')]
    public function testRemoveUnsafeComments(string $driver, string $sql, string $expected): void
    {
        $this->assertSame($expected, (new SqlSyntax($driver))->removeUnsafeComments($sql));
    }

    /** @return iterable<string, array{string}> */
    public static function driverProvider(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'pgsql' => ['pgsql'];
        yield 'sqlite' => ['sqlite'];
    }

    #[DataProvider('driverProvider')]
    public function testLongSql(string $driver): void
    {
        $long = str_repeat('x; *', 500_000);
        $sql = "A '" . $long . "' /* " . $long . ' */ -- ' . $long . "\n";
        $syntax = new SqlSyntax($driver);
        $statements = $syntax->split($sql . '; B');

        $this->assertCount(2, $statements);
        $this->assertTrue($sql === $statements[0]);
        $this->assertTrue($sql === $syntax->removeUnsafeComments($sql));
    }

    public function testSqlThatCannotBeReadIsNotSkipped(): void
    {
        $limit = (string) ini_set('pcre.backtrack_limit', '1');
        $jit = (string) ini_set('pcre.jit', '0');
        $syntax = new SqlSyntax('sqlite');
        $failures = 0;
        foreach ([$syntax->split(...), $syntax->removeUnsafeComments(...)] as $read) {
            try {
                $read("A 'x' /* y */; B");
            } catch (InvalidSqlException) {
                $failures++;
            }
        }

        ini_set('pcre.backtrack_limit', $limit);
        ini_set('pcre.jit', $jit);
        $this->assertSame(2, $failures);
    }
}

<?php

declare(strict_types=1);

namespace Ray\MediaQuery;

use Ray\MediaQuery\Exception\InvalidSqlException;

use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function preg_split;

/**
 * Tells the strings and the comments of a SQL file from its statements
 *
 * @internal
 */
final class SqlSyntax
{
    private const BACKTICK = '`[^`]*+`';
    private const BRACKETED = '\[[^\]]*+\]';
    private const DOUBLE_QUOTED = '"[^"]*+"';
    private const DOUBLE_QUOTED_ESCAPE = '"(?:[^"\\\\]++|\\\\.)*+"';
    private const SINGLE_QUOTED = "'[^']*+'";
    private const SINGLE_QUOTED_ESCAPE = "'(?:[^'\\\\]++|\\\\.)*+'";
    private const DOLLAR_QUOTED = '(?<![\w$\x80-\xFF])\$(?<tag>(?:[A-Za-z_\x80-\xFF][\w\x80-\xFF]*+)?+)\$.*?\$\k<tag>\$';

    private const BLOCK_COMMENT = '\/\*(?:[^*]++|\*(?!\/))*+\*\/';
    private const NESTED_BLOCK_COMMENT = '(?<nest>\/\*(?:[^*\/]++|\*(?!\/)|\/(?!\*)|(?&nest))*+\*\/)';
    private const LINE_COMMENT = '--[^\r\n]*+';

    /** "\r" alone does not end a comment in SQLite and MySQL */
    private const SQLITE_LINE_COMMENT = '--[^\n]*+';
    private const MYSQL_LINE_COMMENT = '--(?=\s|\z)[^\n]*+|#[^\n]*+';

    /** An optimizer hint or a MySQL executable comment */
    private const READ_COMMENT = '/\A\/\*(?:[+!]|M!)/';

    /** A string to the parser of Aura.Sql, unless a cast follows */
    private const QUOTED = "/(?:'(?:[^'\\\\]++|\\\\.)*+'|\"(?:[^\"\\\\]++|\\\\.)*+\")(?!:)/s";

    /** A parameter or the start of a string to the parser of Aura.Sql */
    private const PARAMETER_OR_QUOTE = '/[\'"`?$]|(?<!:):[A-Za-z_]/';

    private string $string;
    private string $comment;

    /** @param bool $backslashEscapes A setting of the MySQL or PostgreSQL connection */
    public function __construct(string $driver, bool $backslashEscapes)
    {
        $single = $backslashEscapes ? self::SINGLE_QUOTED_ESCAPE : self::SINGLE_QUOTED;
        $double = $backslashEscapes ? self::DOUBLE_QUOTED_ESCAPE : self::DOUBLE_QUOTED;
        $this->string = match ($driver) {
            'mysql' => $single . '|' . $double . '|' . self::BACKTICK,
            'pgsql' => '\b[eE]' . self::SINGLE_QUOTED_ESCAPE . '|' . $single . '|' . self::DOUBLE_QUOTED . '|' . self::DOLLAR_QUOTED,
            default => self::SINGLE_QUOTED . '|' . self::DOUBLE_QUOTED . '|' . self::BACKTICK . '|' . self::BRACKETED,
        };
        $this->comment = match ($driver) {
            'mysql' => self::BLOCK_COMMENT . '|' . self::MYSQL_LINE_COMMENT,
            'pgsql' => self::NESTED_BLOCK_COMMENT . '|' . self::LINE_COMMENT,
            'sqlite' => self::BLOCK_COMMENT . '|' . self::SQLITE_LINE_COMMENT,
            default => self::BLOCK_COMMENT . '|' . self::LINE_COMMENT,
        };
    }

    /** @return list<string> */
    public function split(string $sql): array
    {
        $statements = preg_split('/(?:' . $this->string . '|' . $this->comment . ')(*SKIP)(*FAIL)|;/s', $sql);
        if ($statements === false) {
            throw new InvalidSqlException(preg_last_error_msg());
        }

        return $statements;
    }

    /** The parser of Aura.Sql misreads comments and a string with a cast */
    public function toParsable(string $sql): string
    {
        return $this->separateCasts($this->removeUnsafeComments($sql));
    }

    public function removeComments(string $sql): string
    {
        return $this->replaceComments($sql, static fn (): string => ' ');
    }

    /** The other comments stay, for the log of the database */
    private function removeUnsafeComments(string $sql): string
    {
        return $this->replaceComments($sql, function (string $comment): string {
            if (preg_match(self::READ_COMMENT, $comment) === 1) {
                return $comment;
            }

            $unquoted = $this->read(preg_replace(self::QUOTED, '', $comment));

            return preg_match(self::PARAMETER_OR_QUOTE, $unquoted) === 1 ? ' ' : $comment;
        });
    }

    private function separateCasts(string $sql): string
    {
        return $this->read(preg_replace(
            '/(?:' . $this->comment . ')(*SKIP)(*FAIL)|(?:' . $this->string . ')(?:\K(?=::)|(*SKIP)(*FAIL))/s',
            ' ',
            $sql,
        ));
    }

    /** @param callable(string): string $replace */
    private function replaceComments(string $sql, callable $replace): string
    {
        return $this->read(preg_replace_callback(
            '/(?:' . $this->string . ')(*SKIP)(*FAIL)|' . $this->comment . '/s',
            static fn (array $match): string => $replace($match[0]),
            $sql,
        ));
    }

    private function read(string|null $sql): string
    {
        return $sql ?? throw new InvalidSqlException(preg_last_error_msg());
    }
}

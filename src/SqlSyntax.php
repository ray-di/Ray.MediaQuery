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
 * The patterns are read as bytes, so that a file in another encoding than UTF-8 is read too.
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

    /** A comment that the database reads: an optimizer hint or a MySQL executable comment */
    private const READ_COMMENT = '/\A\/\*(?:[+!]|M!)/';

    /** What the parameter parser of Aura.Sql leaves alone. It skips what comes after a string when it starts with ":". */
    private const QUOTED = "/(?:'(?:[^'\\\\]++|\\\\.)*+'|\"(?:[^\"\\\\]++|\\\\.)*+\")(?!:)/s";

    /** What the parameter parser of Aura.Sql takes for a parameter or for the start of a string */
    private const PARAMETER_OR_QUOTE = '/[\'"`?$]|(?<!:):[A-Za-z_]/';

    private string $string;
    private string $comment;

    /** @param bool $backslashEscapes Whether a backslash escapes in '...', which is a setting of the MySQL or PostgreSQL connection */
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

    /**
     * Split at each ";" that is not in a string or a comment
     *
     * @return list<string>
     */
    public function split(string $sql): array
    {
        $statements = preg_split('/(?:' . $this->string . '|' . $this->comment . ')(*SKIP)(*FAIL)|;/s', $sql);
        if ($statements === false) {
            throw new InvalidSqlException(preg_last_error_msg());
        }

        return $statements;
    }

    /**
     * Write what the parameter parser of Aura.Sql would misread in another way
     *
     * It does not know comments, and it reads no parameter after a string that a cast follows.
     */
    public function toParsable(string $sql): string
    {
        return $this->separateCasts($this->removeUnsafeComments($sql));
    }

    public function removeComments(string $sql): string
    {
        return $this->replaceComments($sql, static fn (): string => ' ');
    }

    /** Take out the comments that would be read as a parameter or as the start of a string. The others stay, for the log of the database. */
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

    /** Put a space between a string and its cast, as in '2020-01-01'::date */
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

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
    private const DOUBLE_QUOTED = '"[^"]*+"';
    private const DOUBLE_QUOTED_ESCAPE = '"(?:[^"\\\\]++|\\\\.)*+"';
    private const SINGLE_QUOTED = "'[^']*+'";
    private const SINGLE_QUOTED_ESCAPE = "'(?:[^'\\\\]++|\\\\.)*+'";
    private const DOLLAR_QUOTED = '(?<![\w$])\$(?<tag>(?:[A-Za-z_]\w*+)?+)\$.*?\$\k<tag>\$';

    private const BLOCK_COMMENT = '\/\*(?:[^*]++|\*(?!\/))*+\*\/';
    private const NESTED_BLOCK_COMMENT = '(?<nest>\/\*(?:[^*\/]++|\*(?!\/)|\/(?!\*)|(?&nest))*+\*\/)';
    private const LINE_COMMENT = '--[^\r\n]*+';
    private const MYSQL_LINE_COMMENT = '--(?=\s|\z)[^\r\n]*+|#[^\r\n]*+';

    /** A comment that the database reads: an optimizer hint or a MySQL executable comment */
    private const READ_COMMENT = '/\A\/\*(?:[+!]|M!)/';

    /** What the parameter parser of Aura.Sql leaves alone */
    private const QUOTED = "/'(?:[^'\\\\]++|\\\\.)*+'|\"(?:[^\"\\\\]++|\\\\.)*+\"/s";

    /** What the parameter parser of Aura.Sql takes for a parameter or for the start of a string */
    private const PARAMETER_OR_QUOTE = '/[\'"`?$]|(?<!:):[A-Za-z_]/';

    private string $string;
    private string $comment;

    public function __construct(string $driver)
    {
        $this->string = match ($driver) {
            'mysql' => self::SINGLE_QUOTED_ESCAPE . '|' . self::DOUBLE_QUOTED_ESCAPE . '|' . self::BACKTICK,
            'pgsql' => '\b[eE]' . self::SINGLE_QUOTED_ESCAPE . '|' . self::SINGLE_QUOTED . '|' . self::DOUBLE_QUOTED . '|' . self::DOLLAR_QUOTED,
            default => self::SINGLE_QUOTED . '|' . self::DOUBLE_QUOTED . '|' . self::BACKTICK,
        };
        $this->comment = match ($driver) {
            'mysql' => self::BLOCK_COMMENT . '|' . self::MYSQL_LINE_COMMENT,
            'pgsql' => self::NESTED_BLOCK_COMMENT . '|' . self::LINE_COMMENT,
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
     * Take out the comments that would be read as a parameter or as the start of a string
     *
     * Aura.Sql does not know comments. The other comments stay, for the log of the database.
     */
    public function removeUnsafeComments(string $sql): string
    {
        $safe = preg_replace_callback(
            '/(?:' . $this->string . ')(*SKIP)(*FAIL)|' . $this->comment . '/s',
            static function (array $match): string {
                if (preg_match(self::READ_COMMENT, $match[0]) === 1) {
                    return $match[0];
                }

                $unquoted = (string) preg_replace(self::QUOTED, '', $match[0]);

                return preg_match(self::PARAMETER_OR_QUOTE, $unquoted) === 1 ? ' ' : $match[0];
            },
            $sql,
        );
        if ($safe === null) {
            throw new InvalidSqlException(preg_last_error_msg());
        }

        return $safe;
    }
}

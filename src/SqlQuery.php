<?php

declare(strict_types=1);

namespace Ray\MediaQuery;

use Aura\Sql\ExtendedPdoInterface;
use Override;
use PDO;
use PDOException;
use PDOStatement;
use Ray\AuraSqlModule\Pagerfanta\AuraSqlPagerFactoryInterface;
use Ray\AuraSqlModule\Pagerfanta\ExtendedPdoAdapter;
use Ray\Di\InjectorInterface;
use Ray\MediaQuery\Annotation\Qualifier\SqlDir;
use Ray\MediaQuery\Exception\InvalidSqlException;
use Ray\MediaQuery\Exception\PdoPerformException;
use Ray\MediaQuery\Result\PostQueryContext;
use Ray\MediaQuery\Result\PostQueryInterface;

use function assert;
use function count;
use function file_exists;
use function file_get_contents;
use function is_array;
use function is_object;
use function json_encode;
use function preg_match;
use function preg_replace;
use function sprintf;
use function stripos;
use function trim;

use const JSON_THROW_ON_ERROR;

final class SqlQuery implements SqlQueryInterface
{
    private const C_STYLE_COMMENT = '/\/\*.*?\*\//su';
    private const COMMENT_ONLY = '/\A(?>\s+|--[^\r\n]*|#[^\r\n]*|\/\*(?!M?!).*?\*\/)*+\z/s';
    private const LINE_COMMENT = '/^\s*--[^\r\n]*/m';

    private PDOStatement|null $pdoStatement = null;

    /** @var array<string, mixed> */
    private array $lastValues = [];

    public function __construct(
        private ExtendedPdoInterface $pdo,
        #[SqlDir]
        private string $sqlDir,
        private MediaQueryLoggerInterface $logger,
        private AuraSqlPagerFactoryInterface $pagerFactory,
        private ParamConverterInterface $paramConverter,
        private InjectorInterface $injector,
        private PerformSqlInterface $performSql,
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-taint-escape sql
     */
    #[Override]
    public function exec(string $sqlId, array $values = [], FetchInterface|null $fetch = null): void
    {
        $this->perform($sqlId, $values, $fetch);
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-taint-escape sql
     */
    #[Override]
    public function getRow(string $sqlId, array $values = [], FetchInterface|null $fetch = null): array|object|null
    {
        $rowList = $this->perform($sqlId, $values, $fetch);
        if (! count($rowList)) {
            return null;
        }

        $item = $rowList[0];
        assert(is_array($item) || is_object($item));

        return $item;
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-taint-escape sql
     */
    #[Override]
    public function getRowList(string $sqlId, array $values = [], FetchInterface|null $fetch = null): array
    {
        /** @var array<array<mixed>> $list */
        $list =  $this->perform($sqlId, $values, $fetch);

        return $list;
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-taint-escape sql
     */
    #[Override]
    public function execPostQuery(string $sqlId, array $values, string $postQueryClass, FetchInterface|null $fetch = null): PostQueryInterface
    {
        $rows = $this->perform($sqlId, $values, $fetch);
        assert($this->pdoStatement instanceof PDOStatement);

        $context = new PostQueryContext($this->pdoStatement, $this->pdo, $this->lastValues, $rows);

        return $postQueryClass::fromContext($context);
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-taint-escape sql
     */
    #[Override]
    public function getCount(string $sqlId, array $values): int
    {
        return (new ExtendedPdoAdapter($this->pdo, $this->getSql($sqlId), $values))->getNbResults();
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    private function perform(string $sqlId, array $values, FetchInterface|null $fetch = null): array
    {
        $sqlFile = sprintf('%s/%s.sql', $this->sqlDir, $sqlId);
        $this->logger->start();
        ($this->paramConverter)($values);
        try {
            foreach ($this->getSqls($sqlFile) as $sql) {
                /** @psalm-suppress InaccessibleProperty */
                /** @var array<string, mixed> $values */
                $this->pdoStatement = $this->performSql->perform($this->pdo, $sqlId, $sql, $values);
            }
        } catch (PDOException $e) {
            $msg = sprintf('%s in %s.sql with values %s', $e->getMessage(), $sqlId, json_encode($values, JSON_THROW_ON_ERROR));

            throw new PdoPerformException($msg);
        }

        $pdoStatement = $this->getStatement();
        /** @var array<string, mixed> $values */
        $this->lastValues = $values;
        $lastQuery = $pdoStatement->queryString;
        $queryForDetection = $this->removeCommentsForDetection($lastQuery);
        $isSelect = stripos($queryForDetection, 'select') === 0 || stripos($queryForDetection, 'with') === 0;
        $result = $isSelect ? $this->fetchAll($pdoStatement, $fetch) : [];
        /** @var array<string, mixed> $values */
        $this->logger->log($sqlId, $values);

        return $result;
    }

    /** @return array<mixed> */
    private function fetchAll(PDOStatement $pdoStatement, FetchInterface|null $fetch): array
    {
        if ($fetch === null) {
            return $pdoStatement->fetchAll(PDO::FETCH_ASSOC);
        }

        /** @psalm-suppress PossiblyNullArgument */
        return $fetch->fetchAll($pdoStatement, $this->injector);
    }

    /**
     * Remove comments from SQL query for query type detection
     *
     * This strips both C-style (/* *\/) and line comments (--) to prevent
     * misidentification of query type. The original query sent to the database
     * remains unchanged to preserve performance hints and annotations.
     */
    private function removeCommentsForDetection(string $sql): string
    {
        // Remove C-style comments
        $sql = (string) preg_replace(self::C_STYLE_COMMENT, '', $sql);
        // Remove line comments (-- at start of line, optionally after whitespace)
        $sql = (string) preg_replace(self::LINE_COMMENT, '', $sql);

        return trim($sql);
    }

    /** @return non-empty-array<string> */
    private function getSqls(string $sqlFile): array
    {
        if (! file_exists($sqlFile)) {
            throw new InvalidSqlException($sqlFile);
        }

        $sqls = [];
        $syntax = $this->getSyntax();
        foreach ($syntax->split((string) file_get_contents($sqlFile)) as $sql) {
            $sql = trim($sql, "\\ \t\n\r\0\x0B");
            if (preg_match(self::COMMENT_ONLY, $sql) === 1) {
                continue;
            }

            $sqls[] = $syntax->removeUnsafeComments($sql);
        }

        if ($sqls === []) {
            throw new InvalidSqlException($sqlFile);
        }

        return $sqls;
    }

    public function getStatement(): PDOStatement
    {
        assert($this->pdoStatement instanceof PDOStatement);

        return $this->pdoStatement;
    }

    /**
     * {@inheritDoc}
     *
     * @psalm-taint-escape sql
     */
    #[Override]
    public function getPages(string $sqlId, array $values, int $perPage, string $queryTemplate = '/{?page}', string|null $entity = null): PagesInterface
    {
        ($this->paramConverter)($values);

        /** @var array<array<array-key, int|string>|int|string> $values */
        $pager = $this->pagerFactory->newInstance($this->pdo, $this->getSql($sqlId), $values, $perPage, $queryTemplate, $entity);

        /** @var array<string, mixed> $values */
        return new Pages($pager, $this->pdo, $this->getSql($sqlId), $values, $perPage);
    }

    private function getSql(string $sqlId): string
    {
        $sqlFile = sprintf('%s/%s.sql', $this->sqlDir, $sqlId);
        $sql = (string) file_get_contents($sqlFile);

        return $this->getSyntax()->removeUnsafeComments(trim($sql, "; \n\r\t\v\0"));
    }

    private function getSyntax(): SqlSyntax
    {
        /** @var string $driver */
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return new SqlSyntax($driver);
    }
}

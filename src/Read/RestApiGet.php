<?php

namespace Tualo\Office\DSX\Read;

use Tualo\Office\Basic\MYSQL\Database;
use Tualo\Office\Basic\TualoApplication as App;
use Tualo\Office\DSX\ErrorLogger;

/**
 * PHP implementation of the stored procedure dsx_rest_api_get.
 *
 * Request keys (all optional except tablename):
 *   tablename, filter, latefilter, concat_by, sort, reference,
 *   query, search, searchfield, filter_by_search, fulltext,
 *   start, limit, page, count, nodata, rownumber, returnfields (alias: fields),
 *   comibedfieldname, debug_query, concat_set_table, temporary_table_name,
 *   labels (1 = return ds_column_list_label / ds_column_form_label), language,
 *   syntheticid (1 = generate read-only row IDs if no DS primary key exists),
 *   strictreference (1 = require a valid reference and AND it with all other filters)
 *
 * Returns the same structure as the procedure:
 *   [data, success, msg, total, order_by, (debug_query), (query, limitterm if nodata=1)]
 *   plus [debug_sql, (debug_count_sql)] if [ds] return_sql=1
 *   plus [labels => [list => [...], form => [...]]] if labels=1
 */
class RestApiGet
{
    private Database $db;
    private SqlQuoter $quoter;
    private AccessControl $access;
    private bool $allowExtendedWhere;

    /**
     * @param bool $allowExtendedWhere accept the raw SQL `extendedwhere` of the request,
     *                                 only enable for trusted (server side) requests
     */
    public function __construct(Database $db, bool $allowExtendedWhere = false)
    {
        $this->db = $db;
        $this->quoter = new SqlQuoter($db);
        $this->access = new AccessControl($db);
        $this->allowExtendedWhere = $allowExtendedWhere;
    }

    public static function read(Database $db, array $request): array
    {
        return (new self($db))->execute($request);
    }

    /**
     * Equivalent of JSON_VALUE(request, '$.key') = n
     */
    private static function is(array $request, string $key, int $n): bool
    {
        $v = $request[$key] ?? null;
        if (is_bool($v)) $v = (int)$v;
        return is_numeric($v) && (int)$v === $n;
    }

    private static function int(array $request, string $key): ?int
    {
        $v = $request[$key] ?? null;
        if (!is_numeric($v)) return null;
        return max(0, (int)$v);
    }

    private static function decodeList(mixed $value): array
    {
        if (is_string($value)) $value = json_decode($value, true);
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * `fields` of the stores/renderers is an alias of `returnfields`
     * (previously applied by DSReadRoute by rewriting the query).
     * A contained `__rownumber` activates the row number like the old route.
     */
    private static function normalizeFields(array $request): array
    {
        if (isset($request['returnfields']) || !isset($request['fields'])) return $request;
        $fields = is_string($request['fields']) ? json_decode($request['fields'], true) : $request['fields'];
        if (!is_array($fields)) return $request;
        if (!isset($request['rownumber']) && in_array('__rownumber', $fields, true)) {
            $request['rownumber'] = 1;
        }
        $request['returnfields'] = array_values($fields);
        return $request;
    }

    /**
     * {"col": value, ...} => equal filters
     */
    private static function referenceFilters(mixed $reference): array
    {
        if (is_string($reference)) $reference = json_decode($reference, true);
        if (!is_array($reference)) return [];
        $filters = [];
        foreach ($reference as $property => $value) {
            $filters[] = ['property' => $property, 'operator' => '=', 'value' => $value];
        }
        return $filters;
    }

    /**
     * Replaces the SQL function fulltext_like:
     * every word has to be contained in the field.
     */
    public function fulltextLike(string $search, string $field): string
    {
        $search = preg_replace('/[^0-9a-z ]/', '%', strtolower($search));
        $terms = [];
        foreach (explode(' ', $search) as $word) {
            $terms[] = $this->quoter->identifier($field) . ' like ' . $this->quoter->string('%' . $word . '%');
        }
        return implode(' and ', $terms);
    }

    public function execute(array $request): array
    {
        $readingRows = false;
        try {
            $prepared = $this->prepare($request);
            $result = $prepared['result'];
            if (!is_null($prepared['dataSql'])) {
                $result['total'] = $this->total($prepared);
                $readingRows = true;
                $result['data'] = iterator_to_array($this->rows($prepared), false);
                $readingRows = false;
                if (is_null($result['total'])) {
                    $result = array_merge($result, self::totalFromRows($prepared, count($result['data'])));
                }
            }
            return $result;
        } catch (\Throwable $error) {
            $this->logError($request, $error, $readingRows);
            throw $error;
        }
    }

    /**
     * Without a count query the total is derived from the read rows:
     * start + rows of this page. A full page (rows = limit) may be followed
     * by more rows (has_more), a smaller page is the last one.
     */
    private static function totalFromRows(array $prepared, int $rowCount): array
    {
        $limit = $prepared['limit'];
        return [
            'total' => $prepared['start'] + $rowCount,
            'has_more' => !is_null($limit) && $limit > 0 && $rowCount >= $limit,
        ];
    }

    public static function readStream(Database $db, array $request, ?callable $write = null, ?callable $trailer = null): void
    {
        (new self($db))->stream($request, $write, $trailer);
    }

    /**
     * Writes the result as JSON while reading the rows (unbuffered), so the size of the
     * result is not limited by the memory_limit.
     *
     * Everything that can fail (access, definition, count, labels, query) happens before
     * the first write, so an exception thrown here means nothing has been written yet.
     * Errors while reading the rows end the JSON with "success": false and the message.
     *
     * @param callable|null $write   function(string $chunk): void, default echo + flush
     * @param callable|null $trailer function(): array, additional keys appended at the end
     */
    public function stream(array $request, ?callable $write = null, ?callable $trailer = null): void
    {
        $readingRows = false;
        try {
            $write = $write ?? function (string $chunk): void {
                echo $chunk;
                flush();
            };
            $prepared = $this->prepare($request);
            $result = $prepared['result'];

            if (is_null($prepared['dataSql'])) {
                if (!is_null($trailer)) $result = array_merge($result, $trailer());
                $write(self::json($result));
                return;
            }

            $total = $this->total($prepared);

            $rows = $this->rows($prepared);
            // starts the query, an invalid statement throws before anything is written
            $readingRows = true;
            try {
                $rows->current();
            } catch (\Throwable $error) {
                // An uncaught generator error closes the unbuffered result.
                $readingRows = false;
                throw $error;
            }

            unset($result['data'], $result['success'], $result['msg'], $result['total']);
            // a known total is sent first, otherwise it is calculated after the rows
            if (!is_null($total)) $result = ['total' => $total] + $result;
            // an empty array would be encoded as "[]", the head has to be an object
            $head = count($result) == 0 ? '{' : substr(self::json((object)$result), 0, -1) . ',';
            $write($head . '"data":[');

            $success = true;
            $msg = '';
            $buffer = '';
            $count = 0;
            try {
                for (; $rows->valid(); $rows->next()) {
                    $buffer .= ($count++ == 0 ? '' : ',') . self::json($rows->current());
                    if (strlen($buffer) > 65536) {
                        $write($buffer);
                        $buffer = '';
                    }
                }
            } catch (\Throwable $error) {
                $this->logError($request, $error, true);
                $success = false;
                $msg = $error->getMessage();
            }
            if ($success) $readingRows = false;

            $tail = ['success' => $success, 'msg' => $msg];
            if (is_null($total)) $tail = self::totalFromRows($prepared, $count) + $tail;
            if (!is_null($trailer)) $tail = array_merge($tail, $trailer());
            $write($buffer . '],' . substr(self::json($tail), 1));
        } catch (\Throwable $error) {
            $this->logError($request, $error, $readingRows);
            throw $error;
        }
    }

    private function logError(array $request, \Throwable $error, bool $connectionBusy): void
    {
        $tablename = $request['tablename'] ?? '';
        ErrorLogger::log($this->db, 'read', is_string($tablename) ? $tablename : '', $error, $connectionBusy);
    }

    private static function json(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }

    private function total(array $prepared): ?int
    {
        if (is_null($prepared['countSql'])) return null;
        $total = (int)$this->db->singleValue($prepared['countSql'], [], 'c');
        self::assertAggregateNotTruncated($this->db->getWarnings());
        return $total;
    }

    private static function assertAggregateNotTruncated(array $warnings): void
    {
        foreach ($warnings as $warning) {
            if (($warning['errno'] ?? null) == 1260) {
                throw new \RuntimeException(
                    'Das Datenbankergebnis wurde durch group_concat_max_len abgeschnitten: '
                        . ($warning['message'] ?? 'MariaDB-Warnung 1260'),
                    1260
                );
            }
        }
    }

    private function unbufferedWarnings(): array
    {
        $connection = $this->db->mysqli;
        if ($connection->warning_count === 0) return [];

        $warning = $connection->get_warnings();
        if ($warning === false) {
            throw new \RuntimeException('Datenbankwarnungen konnten nicht abgerufen werden.');
        }
        $warnings = [];
        do {
            $warnings[] = ['errno' => $warning->errno, 'message' => $warning->message];
        } while ($warning->next());
        return $warnings;
    }

    /**
     * Mapped data rows. Unbuffered if the database supports it: no other statement
     * may be executed until the generator is finished.
     */
    private function rows(array $prepared): \Generator
    {
        $unbuffered = method_exists($this->db, 'directIterate');
        $rows = $unbuffered
            ? $this->db->directIterate($prepared['dataSql'])
            : (function () use ($prepared) {
                $rows = $this->db->direct($prepared['dataSql']);
                if (is_array($rows)) yield from $rows;
            })();

        $mapper = $prepared['mapper'];
        foreach ($rows as $row) {
            yield $mapper($row);
        }
        self::assertAggregateNotTruncated($this->db->getWarnings());
        // Unbuffered warnings are available only after the result is closed.
        if ($unbuffered) self::assertAggregateNotTruncated($this->unbufferedWarnings());
    }

    /**
     * Checks the access and builds all statements; executes nothing that reads table data.
     *
     * @return array{result: array, dataSql: ?string, countSql: ?string, mapper: ?callable}
     */
    private function prepare(array $request): array
    {
        // stdClass (json_decode without assoc) => array
        $request = json_decode(json_encode($request), true);
        $request = self::normalizeFields($request);
        $q = $this->quoter;

        $tableName = $request['tablename'] ?? null;
        if (!SqlQuoter::isIdentifier($tableName)) {
            throw new \Exception('Ungültiger Tabellenname.', 15400);
        }

        $result = [
            'data' => null,
            'success' => false,
            'msg' => '-',
            'total' => null,
        ];

        $this->access->assertRead($tableName);
        $definition = TableDefinition::load($this->db, $tableName);
        $filterBuilder = new FilterBuilder($definition, $q);

        $sortBuilder = new SortBuilder($definition, $q);
        $groupSort = $sortBuilder->build($request['group'] ?? null);
        $sorts = $sortBuilder->build($request['sort'] ?? null);
        if (!is_null($groupSort)) {
            $sorts = is_null($sorts) ? $groupSort : $groupSort . ',' . $sorts;
        }
        $orderBy = is_null($sorts) ? '' : ' ORDER  BY ' . $sorts;

        $filter = self::decodeList($request['filter'] ?? null);
        $lateFilter = self::decodeList($request['latefilter'] ?? null);
        $referenceFilters = self::referenceFilters($request['reference'] ?? null);
        $strictReference = self::is($request, 'strictreference', 1);
        if (!$strictReference) {
            $filter = array_merge($filter, $referenceFilters);
        }

        $search = (isset($request['search']) && is_scalar($request['search'])) ? (string)$request['search'] : null;
        $usesFulltext = self::is($request, 'fulltext', 1) || self::is($request, 'fulltext', 2);
        if (isset($request['query']) && is_scalar($request['query'])) {
            $search = $usesFulltext
                ? '%' . $request['query'] . '%'
                : (string)$request['query'] . ($definition->isSearchAny() ? '' : '%');
            $request['filter_by_search'] = 1;
            if (!isset($request['fulltext'])) $request['fulltext'] = 0;
        }

        if (!is_null($search) && !$usesFulltext) {
            $searchField = $definition->getSearchField();
            if (array_key_exists('searchfield', $request) && !is_null($request['searchfield'])) {
                $searchField = is_string($request['searchfield']) ? $request['searchfield'] : null;
            }
            if (is_null($searchField) || $searchField == '') {
                throw new \Exception('Es ist kein Suchfeld für `' . $tableName . '` angelegt', 1001);
            }

            $wildcard = $definition->isSearchAny() ? '%' : '';
            $searchFilter = [
                'operator' => 'like',
                'property' => $searchField,
                'value' => $wildcard . $search . $wildcard
            ];

            // like the procedure: a missing "fulltext" leads to the late filter
            if (self::is($request, 'filter_by_search', 1) && self::is($request, 'fulltext', 0)) {
                array_unshift($filter, $searchFilter);
            } else {
                $lateFilter[] = $searchFilter;
            }
        }

        $concatBy = $request['concat_by'] ?? 'and';
        $where = $filterBuilder->build($filter, $concatBy);
        if (is_null($where)) {
            $where = ($this->allowExtendedWhere && isset($request['extendedwhere']) && is_string($request['extendedwhere']))
                ? $request['extendedwhere']
                : 'true';
        }
        if ($strictReference) {
            if (!$referenceFilters) {
                throw new \Exception('Für diese Abfrage fehlt die Datenstamm-Referenz.', 15400);
            }
            $readColumns = array_map('strtolower', $definition->getReadColumnNames());
            foreach ($referenceFilters as $item) {
                $property = $definition->stripPrefix((string)$item['property']);
                $validColumn = $property === '__id'
                    ? $definition->keySql($q) !== 'null'
                    : $definition->hasColumn($property) && in_array(strtolower($property), $readColumns, true);
                if (!is_string($item['property']) || !$validColumn || !is_scalar($item['value'])) {
                    throw new \Exception('Die Datenstamm-Referenz enthält eine ungültige Spalte oder einen ungültigen Wert.', 15400);
                }
            }
            $where = '(' . $where . ') AND (' . $filterBuilder->build($referenceFilters) . ')';
        }
        $having = $filterBuilder->build($lateFilter, $concatBy) ?? 'true';

        $t = $q->identifier($tableName);
        $idSql = $definition->keySql($q, $tableName);
        $displayField = $definition->getDisplayField();
        $displaySql = is_null($displayField) ? 'null' : $t . '.' . $q->identifier($displayField);
        $concatSetTable = array_key_exists('concat_set_table', $request);

        $from = ' ' . $q->identifier($definition->getReadTable()) . ' ' . $t . ' ';
        $fulltextCondition = null;
        if (!is_null($search) && self::is($request, 'fulltext', 1)) {
            $fulltextCondition = 'match(searchvalue) against(' . $q->string($search) . ' in boolean mode)';
        } else if (!is_null($search) && self::is($request, 'fulltext', 2)) {
            $fulltextCondition = $this->fulltextLike($search, 'searchvalue');
        }
        if (!is_null($fulltextCondition)) {
            $from = '( select ' . $t . '.* from ' . $q->identifier($definition->getReadTable()) . ' ' . $t . ' '
                . ' join (select * from ' . $q->identifier('ds_ftsearch_' . $tableName) . ' where ' . $fulltextCondition . ') `_FT` '
                . ' on ' . $definition->keySql($q, '_FT') . '=' . $idSql
                . ')  ' . $t;
        }

        $join = ' ';
        if ($concatSetTable) {
            $temporaryTable = $request['temporary_table_name'] ?? null;
            if (!is_string($temporaryTable) || preg_match('/^\w+(\.\w+)?$/', $temporaryTable) !== 1) {
                throw new \Exception('Ungültiger temporary_table_name.', 15400);
            }
            $join = ' join ' . implode('.', array_map([$q, 'identifier'], explode('.', $temporaryTable)))
                . ' as `temp_alias` on ' . $definition->keySql($q, 'temp_alias') . '=' . $idSql;
        }

        $syntheticId = $idSql === 'null' && self::is($request, 'syntheticid', 1);
        if ($syntheticId) {
            if ($concatSetTable || !is_null($fulltextCondition)) {
                throw new \Exception('Synthetische Zeilen-IDs sind nicht für schlüsselbasierte Joins verfügbar.', 15400);
            }
            $columns = $definition->getReadColumnNames();
            if (!$columns) {
                throw new \Exception('Für synthetische Zeilen-IDs fehlen lesbare Datenstammspalten.', 15400);
            }
            // Break collation ties; byte-identical rows are interchangeable but still get distinct IDs.
            $keys = array_map(fn(string $column) => 'cast(' . $t . '.' . $q->identifier($column) . ' as binary)', $columns);
            $idSql = 'ROW_NUMBER() OVER (ORDER BY ' . implode(', ', $keys) . ')';
            $orderBy = ' ORDER  BY ' . (is_null($sorts) ? '' : $sorts . ',') . '`__id` asc';
        }

        $readFrom = 'FROM ' . $from . $join . 'WHERE ' . $where . ' ';
        $baseQuery = 'SELECT '
            . $q->string($tableName) . ' __table_name,'
            . $idSql . ' __id,'
            . $displaySql . ' __displayfield,'
            . ($concatSetTable ? '__clientid, ' : '')
            . $t . '.* '
            . $readFrom
            . $orderBy;

        if (self::is($request, 'debug_query', 1)) {
            $result['debug_query'] = $baseQuery;
        }

        $limit = self::int($request, 'limit');
        $start = self::int($request, 'start');
        $page = self::int($request, 'page');
        if (!is_null($limit) && is_null($start)) {
            // unlike the procedure, a limit without start/page starts at the first row
            $start = is_null($page) ? 0 : max(0, ($page - 1) * $limit);
        }
        $limitTerm = (!is_null($start) && !is_null($limit)) ? ' LIMIT ' . $start . ', ' . $limit : '';
        if (is_null($start)) $start = 0;

        $dataSql = null;
        $countSql = null;
        $mapper = null;
        if (self::is($request, 'nodata', 1)) {
            $result['limitterm'] = $limitTerm;
            $result['query'] = 'select * from ( ' . $baseQuery . ' ) y HAVING ' . $having . ' ';
        } else {
            $rowNumber = self::is($request, 'rownumber', 1);
            $dataSql = 'select * from ( select y.*'
                . ($rowNumber ? ', ROW_NUMBER() OVER ( ' . $orderBy . ') + ' . $start . ' `__rownumber`' : '')
                . ' from ( ' . $baseQuery . ' ) y ) x HAVING ' . $having . ' ' . $orderBy . ' ' . $limitTerm;
            $mapper = $this->rowMapper($definition, $request, $concatSetTable, $rowNumber);
            $result['data'] = [];

            if (self::is($request, 'count', 1)) {
                if ($syntheticId) {
                    $countSql = $having === 'true'
                        ? 'select count(0) c ' . $readFrom
                        : 'select count(0) c from (select * from (' . $baseQuery . ') y HAVING ' . $having . ') x';
                } else {
                    $countSql = 'select count(0) c from (' . $baseQuery . ') x';
                }
            }
        }

        if (App::configuration('ds', 'return_sql', '0') == '1') {
            $result['debug_sql'] = $dataSql;
            if (!is_null($countSql)) $result['debug_count_sql'] = $countSql;
        }

        // $result['order_by'] = $orderBy;
        if (self::is($request, 'labels', 1)) {
            $result['labels'] = $this->labels($definition, $request);
        }
        $result['success'] = true;
        return [
            'result' => $result,
            'dataSql' => $dataSql,
            'countSql' => $countSql,
            'mapper' => $mapper,
            'start' => $limitTerm == '' ? 0 : $start,
            'limit' => $limit,
        ];
    }

    /**
     * Configured list and form labels; dataIndex matches the keys of the data rows.
     */
    private function labels(TableDefinition $definition, array $request): array
    {
        $language = (isset($request['language']) && is_string($request['language']) && $request['language'] != '')
            ? $request['language']
            : null;
        $prefix = self::is($request, 'comibedfieldname', 1) ? $definition->getTableName() . '__' : '';

        $result = [];
        foreach (['list' => $definition->getListLabels($language), 'form' => $definition->getFormLabels($language)] as $type => $labels) {
            $result[$type] = [];
            foreach ($labels as $column => $label) {
                $label['column_name'] = strtolower($column);
                $label['dataIndex'] = $prefix . strtolower($column);
                $result[$type][] = $label;
            }
        }
        return $result;
    }

    /**
     * Returns a function that builds a row object like the JSON_OBJECT(...) of the procedure.
     */
    private function rowMapper(TableDefinition $definition, array $request, bool $concatSetTable, bool $rowNumber): callable
    {
        $tableName = $definition->getTableName();
        $combinedFieldName = self::is($request, 'comibedfieldname', 1);


        $returnFields = $request['returnfields'] ?? null;
        if (is_string($returnFields)) $returnFields = json_decode($returnFields, true);
        $columns = $definition->getReadColumnNames();
        if (is_array($returnFields)) {
            $returnFields = array_map(fn($field) => is_string($field) ? strtolower($field) : $field, $returnFields);
            $columns = array_values(array_filter($columns, fn($c) => in_array(strtolower($c), $returnFields, true)));
        }

        $keys = [];
        foreach ($columns as $column) {
            $keys[$column] = ($combinedFieldName ? $tableName . '__' : '') . strtolower($column);
        }

        return function (array $row) use ($keys, $concatSetTable, $rowNumber): array {
            $item = [
                '__table_name' => $row['__table_name'],
                '__id' => $row['__id'],
                '__displayfield' => $row['__displayfield'],
            ];
            if ($concatSetTable) $item['__clientid'] = $row['__clientid'] ?? null;
            if ($rowNumber) $item['__rownumber'] = (int)$row['__rownumber'];

            if (count($keys) == 0) {
                $item['_nofields_'] = 1;
            }
            foreach ($keys as $column => $key) {
                $item[$key] = $row[strtolower($column)] ?? $row[$column] ?? null;
            }
            return $item;
        };
    }
}

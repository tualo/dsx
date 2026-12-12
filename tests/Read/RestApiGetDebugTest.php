<?php

namespace Tualo\Office\Basic {
    class TualoApplication
    {
        public static array $settings = [];

        public static function configuration(string $section, string $key, mixed $defaultReturn = false): mixed
        {
            return self::$settings[$section][$key] ?? $defaultReturn;
        }

        public static function logger(string $channel): object
        {
            return new class {
                public function error(string $message, array $context): void {}
            };
        }
    }
}

namespace Tualo\Office\Basic\MYSQL {
    class Database
    {
        public object $mysqli;
        public bool $readAllowed = true;
        public ?string $searchField = 'name';
        public bool $mixedColumn = false;
        public bool $hasPrimaryKey = true;
        public int $searchAny = 0;
        public array $dataStatements = [];
        public array $countStatements = [];
        public array $rows = [[
            '__table_name' => 'example',
            '__id' => '1',
            '__displayfield' => 'Alpha',
            '__rownumber' => 3,
            'id' => 1,
            'name' => 'Alpha',
        ]];

        public function direct(string $sql, array $parameters = []): array
        {
            if (str_contains($sql, 'from ds_access')) {
                return $this->readAllowed ? [['table_name' => 'example']] : [];
            }
            if (str_contains($sql, 'from ds_column')) {
                $columns = [
                    ['column_name' => 'id', 'data_type' => 'int', 'existsreal' => 1, 'is_primary' => (int)$this->hasPrimaryKey, 'is_generated' => 'NEVER'],
                    ['column_name' => 'name', 'data_type' => 'varchar', 'existsreal' => 1, 'is_primary' => 0, 'is_generated' => 'NEVER'],
                ];
                if ($this->mixedColumn) $columns[] = ['column_name' => 'allowForm', 'data_type' => 'tinyint', 'existsreal' => 1, 'is_primary' => 0, 'is_generated' => 'NEVER'];
                return $columns;
            }
            throw new \RuntimeException('Unexpected metadata query');
        }

        public function singleRow(string $sql, array $parameters = []): array
        {
            return [
                'table_name' => 'example',
                'read_table' => 'example',
                'displayfield' => 'name',
                'searchfield' => $this->searchField,
                'searchany' => $this->searchAny,
            ];
        }

        public function singleValue(string $sql, array $parameters = [], string $key = ''): int|string
        {
            if ($sql === 'SELECT @@hostname v') return 'test-node';
            $this->countStatements[] = $sql;
            return 7;
        }

        public function directIterate(string $sql): \Generator
        {
            $this->dataStatements[] = $sql;
            yield from $this->rows;
        }

        public function getWarnings(): array
        {
            return [];
        }

        public function escape_string(string $value): string
        {
            return addslashes($value);
        }
    }

    class DebugTestDatabase extends Database
    {
        public function __construct()
        {
            $this->mysqli = new class {
                public int $warning_count = 0;
            };
        }
    }
}

namespace {
    use Tualo\Office\Basic\MYSQL\DebugTestDatabase as Database;
    use Tualo\Office\Basic\TualoApplication as App;
    use Tualo\Office\DSX\Read\RestApiGet;

    require_once dirname(__DIR__, 2) . '/src/ErrorLogger.php';
    $readPath = dirname(__DIR__, 2) . '/src/Read/';
    foreach (['SqlQuoter', 'AccessControl', 'TableDefinition', 'FilterBuilder', 'SortBuilder', 'RestApiGet'] as $class) {
        require_once $readPath . $class . '.php';
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) throw new \RuntimeException($message);
    }

    function streamed(Database $db, array $request): array
    {
        $json = '';
        RestApiGet::readStream($db, $request, function (string $chunk) use (&$json): void {
            $json .= $chunk;
        });
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    $request = [
        'tablename' => 'example',
        'filter' => [['property' => 'name', 'operator' => 'eq', 'value' => 'Alpha']],
        'latefilter' => [['property' => 'name', 'operator' => 'eq', 'value' => "O'Reilly"]],
        'sort' => [['property' => 'id', 'direction' => 'DESC']],
        'start' => 2,
        'limit' => 5,
        'rownumber' => 1,
        'count' => 1,
    ];

    $plain = RestApiGet::read(new Database(), $request);
    check(!array_key_exists('debug_sql', $plain), 'SQL was exposed without the configuration option');
    check(!array_key_exists('debug_count_sql', $plain), 'Count SQL was exposed without the configuration option');

    $db = new Database();
    $ignored = RestApiGet::read($db, $request + ['debug_sql' => 1]);
    check($ignored === $plain, 'A request parameter enabled SQL output');

    $db = new Database();
    $stream = streamed($db, $request + ['debug_sql' => '1']);
    check(!array_key_exists('debug_sql', $stream), 'A streamed request enabled SQL output');
    check(!array_key_exists('debug_count_sql', $stream), 'A streamed request enabled count SQL output');

    $db = new Database();
    $legacy = RestApiGet::read($db, ['tablename' => 'example', 'debug_query' => 1, 'limit' => 5]);
    check(isset($legacy['debug_query']), 'Legacy debug_query is missing');
    check(str_contains($db->dataStatements[0], $legacy['debug_query']), 'Legacy base query changed');
    check(!array_key_exists('debug_sql', $legacy), 'Legacy debug_query enabled the new SQL output');
    check(!array_key_exists('debug_count_sql', $legacy), 'Legacy debug_query enabled count SQL output');

    App::$settings = parse_ini_string("[ds]\nreturn_sql=1\n", true, INI_SCANNER_RAW);

    $syntheticRequest = ['tablename' => 'example', 'syntheticid' => 1, 'count' => 1, 'start' => 2, 'limit' => 5];
    $db = new Database();
    $keyed = RestApiGet::read($db, $syntheticRequest);
    check(str_contains($keyed['debug_sql'], "concat(`example`.`id`) __id"), 'Synthetic IDs replaced the real DS key');

    $db = new Database();
    $db->hasPrimaryKey = false;
    $legacyKeyless = RestApiGet::read($db, ['tablename' => 'example']);
    check(str_contains($legacyKeyless['debug_sql'], 'null __id'), 'Synthetic IDs were not opt-in');
    $keyless = streamed($db, $syntheticRequest);
    check(str_contains($keyless['debug_sql'],
        'ROW_NUMBER() OVER (ORDER BY cast(`example`.`id` as binary), cast(`example`.`name` as binary)) __id'),
        'Missing binary ordering for synthetic IDs');
    check(preg_match('/ORDER\s+BY `__id` asc\s+LIMIT 2, 5$/', $keyless['debug_sql']) === 1, 'Synthetic paging lacks a stable sort');
    check(!str_contains($keyless['debug_count_sql'], 'ROW_NUMBER()'), 'Counting unnecessarily generates IDs');

    $referenced = streamed(new Database(), [
        'tablename' => 'example',
        'strictreference' => 1,
        'reference' => '{"id":0}',
        'concat_by' => 'or',
        'filter' => [
            ['property' => 'name', 'value' => 'Alpha'],
            ['property' => 'name', 'value' => 'Beta'],
        ],
        'count' => 1,
    ]);
    foreach (['debug_sql', 'debug_count_sql'] as $key) {
        check(preg_match('/\\(`name`\\s*=.*or `name`\\s*=.*\\) AND \\(`id`\\s*=\\s*0\\)/i', $referenced[$key]) === 1,
            'The mandatory reference is not applied independently of the OR filters');
    }
    foreach (['{}', '{"id":null}', '{"id":1,"unknown":2}'] as $invalidReference) {
        $db = new Database();
        try {
            RestApiGet::read($db, [
                'tablename' => 'example', 'strictreference' => 1, 'reference' => $invalidReference, 'count' => 1,
            ]);
            throw new \RuntimeException('Expected strict reference validation to reject the request');
        } catch (\Exception $error) {
            check($error->getCode() === 15400 && $db->dataStatements === [],
                'An incomplete reference reached the data query');
        }
    }

    $db = new Database();
    $db->mixedColumn = true;
    $db->rows[0]['allowform'] = 1;
    $mixedRequest = [
        'tablename' => 'example',
        'returnfields' => ['allowform'],
        'filter' => [['property' => 'allowform', 'operator' => 'eq', 'value' => true]],
        'sort' => [['property' => 'allowform', 'direction' => 'ASC']]
    ];
    $mixed = RestApiGet::read($db, $mixedRequest);
    check($mixed['data'][0]['allowform'] === 1 && !array_key_exists('allowForm', $mixed['data'][0]), 'Read did not lowercase mixed-case column');
    check(str_contains($mixed['debug_sql'], '`allowform` = 1'), 'Mixed-case column cannot be filtered');
    check(str_contains($mixed['debug_sql'], '`allowform` asc'), 'Mixed-case column cannot be sorted');
    $streamDb = new Database();
    $streamDb->mixedColumn = true;
    $streamDb->rows[0]['allowform'] = 1;
    check(streamed($streamDb, $mixedRequest)['data'][0]['allowform'] === 1, 'Stream lost the mixed-case column');
    $mixedRequest['comibedfieldname'] = 1;
    $mixedRequest['returnfields'] = ['allowForm'];
    $combined = RestApiGet::read($db, $mixedRequest);
    check($combined['data'][0]['example__allowform'] === 1, 'Combined read did not lowercase the field name');

    foreach ([0 => 'needle%', 1 => '%needle%'] as $searchAny => $pattern) {
        foreach ([[], ['fulltext' => 0], ['fulltext' => 0, 'filter_by_search' => 1]] as $options) {
            $db = new Database();
            $db->searchAny = $searchAny;
            $queryRequest = ['tablename' => 'example', 'query' => 'needle', 'count' => 1] + $options;
            $response = RestApiGet::read($db, $queryRequest);
            foreach ([$response['debug_sql'], $response['debug_count_sql']] as $sql) {
                check(str_contains($sql, "`name` like '$pattern'"), 'query ignored searchany: ' . $sql);
            }
            $streamDb = new Database();
            $streamDb->searchAny = $searchAny;
            $stream = streamed($streamDb, $queryRequest);
            check($stream['debug_sql'] === $response['debug_sql'], 'Streamed query differs from normal query');
        }
    }

    foreach ([1, 2, '1', '2'] as $fulltext) {
        foreach ([null, 0, 1, 2] as $filterBySearch) {
            foreach (['search', 'query'] as $searchKey) {
                $db = new Database();
                $db->searchField = null;
                $fulltextRequest = [
                    'tablename' => 'example',
                    $searchKey => 'needle',
                    'fulltext' => $fulltext,
                    'count' => 1,
                    'limit' => 5,
                    'filter' => [['property' => 'id', 'operator' => 'eq', 'value' => 1]],
                    'latefilter' => [['property' => 'name', 'operator' => 'eq', 'value' => 'Alpha']],
                ];
                if ($filterBySearch !== null) $fulltextRequest['filter_by_search'] = $filterBySearch;
                $response = RestApiGet::read($db, $fulltextRequest);
                check($response['success'] === true, 'Fulltext requires a configured searchfield');
                foreach ([$response['debug_sql'], $response['debug_count_sql']] as $sql) {
                    check(str_contains($sql, '`ds_ftsearch_example`'), 'Fulltext join missing');
                    check(!str_contains($sql, '`name` like'), 'Fulltext adds a searchfield LIKE filter');
                    check(str_contains($sql, '`id` ='), 'Fulltext removed an explicit filter');
                    check(
                        str_contains($sql, (int)$fulltext === 1 ? 'match(searchvalue)' : '`searchvalue` like'),
                        'Wrong fulltext search mode'
                    );
                }
                check(str_contains($response['debug_sql'], 'Alpha'), 'Fulltext removed an explicit late filter');
                $streamResponse = streamed(new Database(), $fulltextRequest);
                check($streamResponse['debug_sql'] === $response['debug_sql'], 'Streaming fulltext SQL differs');
            }
        }
    }

    foreach ([[], ['fulltext' => 0, 'filter_by_search' => 1]] as $searchOptions) {
        $response = RestApiGet::read(new Database(), [
            'tablename' => 'example', 'search' => 'needle', 'limit' => 5,
        ] + $searchOptions);
        check(str_contains($response['debug_sql'], '`name` like'), 'Normal searchfield filter missing');
    }

    $db = new Database();
    $debug = RestApiGet::read($db, $request);
    check($debug['debug_sql'] === $db->dataStatements[0], 'Debug SQL differs from the data query');
    check($debug['debug_count_sql'] === $db->countStatements[0], 'Debug count SQL differs from the count query');
    check(str_contains($debug['debug_sql'], 'ROW_NUMBER()'), 'Debug SQL lacks row numbering');
    check(str_contains($debug['debug_sql'], 'HAVING'), 'Debug SQL lacks the late filter');
    check(str_contains($debug['debug_sql'], "O\\'Reilly"), 'Debug SQL lacks the escaped filter value');
    check(str_contains($debug['debug_sql'], 'ORDER  BY `id` desc'), 'Debug SQL lacks sorting');
    check(str_contains($debug['debug_sql'], 'LIMIT 2, 5'), 'Debug SQL lacks pagination');
    unset($debug['debug_sql'], $debug['debug_count_sql']);
    check($debug === $plain, 'Debugging changed the normal read result');

    $db = new Database();
    $configured = RestApiGet::read($db, $request + ['debug_sql' => 0]);
    check($configured['debug_sql'] === $db->dataStatements[0], 'A request parameter disabled configured SQL output');

    $db = new Database();
    $grouped = RestApiGet::read($db, [
        'tablename' => 'example',
        'group' => '{"property":"name","direction":"ASC"}',
        'sort' => '[{"property":"id","direction":"DESC"}]',
    ]);
    check(str_contains($grouped['debug_sql'], '`name` asc,`id` desc'), 'Grouped sorting did not precede the column sort');

    $db = new Database();
    $noData = RestApiGet::read($db, ['tablename' => 'example', 'nodata' => 1, 'count' => 1, 'limit' => 5]);
    check(array_key_exists('debug_sql', $noData) && $noData['debug_sql'] === null, 'nodata must not report an executed data query');
    check(isset($noData['query'], $noData['limitterm']), 'nodata query information changed');
    check(!array_key_exists('debug_count_sql', $noData), 'nodata reported a count query');
    check($db->dataStatements === [] && $db->countStatements === [], 'nodata executed a data or count query');

    $db = new Database();
    $stream = streamed($db, $request);
    check($stream['debug_sql'] === $db->dataStatements[0], 'Streamed debug SQL differs from the data query');
    check($stream['debug_count_sql'] === $db->countStatements[0], 'Streamed count SQL differs from the count query');
    check($stream['success'] === true, 'Streamed debug response failed');

    $db = new Database();
    $db->rows = [];
    $stream = streamed($db, ['tablename' => 'example', 'limit' => 5]);
    check($stream['debug_sql'] === $db->dataStatements[0], 'Empty stream lost the debug SQL');
    check($stream['data'] === [] && $stream['total'] === 0 && $stream['has_more'] === false, 'Empty debug stream is invalid');
    check(!array_key_exists('debug_count_sql', $stream), 'Empty stream reported an unrequested count query');

    $db = new Database();
    $stream = streamed($db, ['tablename' => 'example', 'nodata' => '1']);
    check(array_key_exists('debug_sql', $stream) && $stream['debug_sql'] === null, 'Streamed nodata reported an executed query');
    check(isset($stream['query']) && $db->dataStatements === [], 'Streamed nodata behavior changed');

    $db = new Database();
    $db->readAllowed = false;
    try {
        RestApiGet::read($db, ['tablename' => 'example']);
        throw new \RuntimeException('Debugging bypassed the read access check');
    } catch (\Exception $error) {
        check($error->getCode() === 15403, 'Unexpected error for denied read access');
    }
    check($db->dataStatements === [] && $db->countStatements === [], 'Denied read executed a data or count query');

    foreach (['0', 'off'] as $value) {
        App::$settings = parse_ini_string("[ds]\nreturn_sql=$value\n", true, INI_SCANNER_RAW);
        $db = new Database();
        $db->rows = [];
        $stream = streamed($db, ['tablename' => 'example', 'debug_sql' => '1', 'limit' => 5]);
        check(!array_key_exists('debug_sql', $stream) && $stream['data'] === [], 'Disabled configuration changed the empty stream');
    }

    echo "RestApiGet debug SQL tests passed\n";
}

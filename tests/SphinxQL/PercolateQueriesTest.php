<?php

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Exception\DatabaseException;
use Foolz\SphinxQL\Exception\SphinxQLException;
use Foolz\SphinxQL\Percolate;
use Foolz\SphinxQL\Tests\TestUtil;
use Foolz\SphinxQL\SphinxQL;
/**
 * @group Manticore
 * @package Foolz\SphinxQL
 * @author Vicent Valls
 */
class PercolateQueriesTest extends \PHPUnit\Framework\TestCase
{
    public static $conn = null;


    public static function setUpBeforeClass(): void
    {
	    $conn = TestUtil::getConnectionDriver();
	    $conn->setParam('port', 9307);
	    self::$conn = $conn;

        $sphinxQL = new SphinxQL(self::$conn);
        $sphinxQL->query('TRUNCATE RTINDEX pq')->execute();
    }


    /**
     * @dataProvider insertProvider
     * @throws \Foolz\SphinxQL\Exception\SphinxQLException
     */
    public function testInsert($testNumber, $query, $index, $tags, $filter, $compiledQuery)
    {

        if ($testNumber == 2) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Index can\'t be empty');
        }

        if ($testNumber == 3) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Query can\'t be empty');
        }

        if ($testNumber == 9) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Filter contains invalid characters');
        }

        $percolate = new Percolate(self::$conn);
        $percolate = $percolate
            ->insert($query)
            ->into($index);

        if ($tags !== null) {
            $percolate->tags($tags);
        }

        if ($filter !== null) {
            $percolate->filter($filter);
        }

        $percolate->execute();

        if (in_array($testNumber, [1, 4, 5, 6, 7, 8, 11])) {
            $this->assertEquals($compiledQuery, $percolate->getLastQuery());
        }


        //$this->markTestIncomplete(true);
    }

    public function insertProvider()
    {

        /**
         * 1) Just insert
         * 2) Insert empty index
         * 3) Insert empty query
         * 4) Insert with special symbols
         * 5) Insert with tags as string without filter
         * 6) Insert with tags as array of string without filter
         * 7) Insert tags with special symbols
         * 8) Insert with filter, withowt tags
         * 9) Insert filter with special symbols (rejected, not stripped)
         * 10) Insert two filters
         * 11) Insert filter + tags
         */


        return [
            [
                1,
                'full text query terms',
                'pq',
                null,
                null,
                "INSERT INTO pq (query) VALUES ('full text query terms')"
            ],

            [
                2,
                'full text query terms',
                null,
                null,
                null,
                null
            ],

            [
                3,
                null,
                'pq',
                null,
                null,
                null
            ],

            [
                4,
                '@doc (text) \' ^ $ " | ! ~ / = >< & - \query terms',
                'pq',
                null,
                null,
                'INSERT INTO pq (query) VALUES (\'@doc (text) \\\\\\\' ^ $ \\\\\\" | \\\\! \\\\~ \\\\/ = >\\\\< & \\\\- \\\\\\\\query terms\')'
            ],

            [
                5,
                '@subject match by field',
                'pq',
                'tag2,tag3',
                'price>3',
                "INSERT INTO pq (query, tags, filters) VALUES ('@subject match by field', 'tag2,tag3', 'price>3')"
            ],

            [
                6,
                '@subject orange',
                'pq',
                ['tag2', 'tag3'],
                null,
                "INSERT INTO pq (query, tags) VALUES ('@subject orange', 'tag2,tag3')"
            ],

            [
                7,
                '@subject orange',
                'pq',
                '@doc (text) \' ^ $ " | ! ~ / = >< & - \query terms',
                null,
                'INSERT INTO pq (query, tags) VALUES (\'@subject orange\', \'@doc (text) \\\\\\\' ^ $ \\\\\" | \\\\! \\\\~ \\\\/ = >\\\\< & \\\\- \\\\\\\\query terms\')'
            ],

            [
                8,
                'catch me',
                'pq',
                null,
                'price>3',
                'INSERT INTO pq (query, filters) VALUES (\'catch me\', \'price>3\')'
            ],

            [
                9,
                'catch me if can',
                'pq',
                null,
                'p\@r\'ice>3',
                null
            ],

            [
                11,
                'orange|apple|cherry',
                'pq',
                ['tag2', 'tag3'],
                'price>3',
                "INSERT INTO pq (query, tags, filters) VALUES ('orange|apple|cherry', 'tag2,tag3', 'price>3')"
            ],
        ];
    }

    /**
     * @dataProvider callPqProvider
     * @throws \Foolz\SphinxQL\Exception\SphinxQLException
     */

    public function testPercolate($testNumber, $index, $documents, $options, $result)
    {
        if ($testNumber == 2) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Document can\'t be empty');

        } elseif ($testNumber == 3) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Index can\'t be empty');

        } elseif ($testNumber == 12) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Documents must be in json format');

        } elseif ($testNumber == 13) {
            $this->expectException(SphinxQLException::class);
            $this->expectExceptionMessage('Documents array must be associate');

        }

        $query = (new Percolate(self::$conn))
            ->callPQ()
            ->from($index)
            ->documents($documents)
            ->options($options)
            ->execute();


        // Manticore 2.x names the CALL PQ columns `UID` and `Query`, with ids
        // counting up from 1. Current Manticore names them `id` and `query`
        // and generates 64-bit ids.
        if (in_array($testNumber, [1, 4, 5, 6, 7, 8, 9, 11])) {
            $query = $query->fetchAllAssoc();
            $queryColumn = array_key_exists('Query', $query[0]) ? 'Query' : 'query';
            $this->assertEquals($result[0], $query[0][$queryColumn]);
            $this->assertEquals($result[1], count($query));
        }

        if ($testNumber == 10) {
            $query = $query->fetchAllAssoc();
            if (array_key_exists('UID', $query[0])) {
                $this->assertEquals($result[0], $query[0]['UID']);
            } else {
                $this->assertSame(array('id'), array_keys($query[0]));
                $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) $query[0]['id']);
            }
            $this->assertEquals($result[1], count($query));
        }

    }

    public function callPqProvider()
    {
        /**
         * 1) Call PQ
         * 2) Document empty
         * 3) Index empty
         * 4) Documents array of string
         * 5) Documents associate array
         * 6) Documents array of associate array
         * 7) Documents jsonObject
         * 8) Documents jsonArray of jsonObject
         * 9) Documents phpArray of jsonObject
         * 10) Option OPTION_QUERY
         * 11) Option OPTION_DOCS
         * Throws OPTION_DOCS_JSON
         * 12) Not json string
         * 13) Not array with non json string
         */


        return [
            [1, 'pq', 'full text query terms', [Percolate::OPTION_QUERY => 1], ['full text query terms', 2]],
            [2, 'pq', '', [], null],
            [3, '', 'full', [], null],
            [
                4,
                'pq',
                ['query terms', 'full text query terms'],
                [Percolate::OPTION_QUERY => 1],
                ['full text query terms', 2]
            ],
            [5, 'pq', ['subject' => 'document about orange'], [Percolate::OPTION_QUERY => 1], ['@subject orange', 2]],
            [
                6,
                'pq',
                [['subject' => 'document about orange'], ['subject' => 'match by field', 'price' => 1]],
                [Percolate::OPTION_QUERY => 1],
                ['@subject orange', 2]
            ],
            [7, 'pq', '{"subject":"document about orange"}', [Percolate::OPTION_QUERY => 1], ['@subject orange', 2]],
            [
                8,
                'pq',
                '[{"subject":"document about orange"}, {"subject":"match by field","price":10}]',
                [Percolate::OPTION_QUERY => 1],
                ['@subject match by field', 3]
            ],
            [
                9,
                'pq',
                ['{"subject":"document about orange"}', '{"subject":"match by field","price":10}'],
                [Percolate::OPTION_QUERY => 1],
                ['@subject match by field', 3]
            ],
            [10, 'pq', 'full text query terms', [Percolate::OPTION_QUERY => 0], [1, 2]],
            [
                11,
                'pq',
                ['{"subject":"document about orange"}', '{"subject":"match by field","price":10}'],
                [Percolate::OPTION_QUERY => 1, Percolate::OPTION_DOCS => 1],
                ['@subject match by field', 3]
            ],
            [12, 'pq', 'full text query terms', [Percolate::OPTION_DOCS_JSON => 1], null],
            [13, 'pq', ['full text query terms','full text'], [Percolate::OPTION_DOCS_JSON => 1], null],
        ];
    }


    private static function connection(): ConnectionInterface
    {
        $conn = self::$conn;
        if (!$conn instanceof ConnectionInterface) {
            throw new \RuntimeException('Connection not initialised');
        }

        return $conn;
    }

    /**
     * Regression: CALL PQ values were wrapped in quotes without being
     * escaped, so a quote or backslash in a document broke the SQL.
     *
     * @dataProvider callPqEscapingProvider
     * @param string|array<mixed> $documents
     */
    public function testCallPqEscapesDocuments(string|array $documents, string $compiled): void
    {
        $percolate = new Percolate(self::connection());
        $result = $percolate
            ->callPQ()
            ->from('pq')
            ->documents($documents)
            ->execute();

        $this->assertSame($compiled, $percolate->getLastQuery());
        $this->assertCount(0, $result->fetchAllAssoc());
    }

    /**
     * Regression: the index name was concatenated into CALL PQ unescaped.
     */
    public function testCallPqEscapesIndexName(): void
    {
        $percolate = new Percolate(self::connection());

        try {
            $percolate
                ->callPQ()
                ->from("p'q")
                ->documents('zzindex')
                ->execute();
            $this->fail('CALL PQ on an unknown index should fail');
        } catch (DatabaseException $e) {
            // expected: the index does not exist
        }

        $this->assertSame(
            <<<'SQL'
            CALL PQ ('p\'q', 'zzindex' , 0 as docs_json)
            SQL,
            $percolate->getLastQuery()
        );
    }

    /**
     * @return array<string, array{0: string|array<mixed>, 1: string}>
     */
    public static function callPqEscapingProvider(): array
    {
        return [
            'plain string' => [
                "it's a back\\slash",
                <<<'SQL'
                CALL PQ ('pq', 'it\'s a back\\slash' , 0 as docs_json)
                SQL,
            ],
            'array of plain strings' => [
                ["it's", 'back\\slash'],
                <<<'SQL'
                CALL PQ ('pq', ('it\'s', 'back\\slash') , 0 as docs_json)
                SQL,
            ],
            'associative array' => [
                ['subject' => "it's \"quoted\" back\\slash"],
                <<<'SQL'
                CALL PQ ('pq', '{\"subject\":\"it\'s \\\"quoted\\\" back\\\\slash\"}' , 1 as docs_json)
                SQL,
            ],
            'array of associative arrays' => [
                [['subject' => "it's"], ['subject' => 'back\\slash']],
                <<<'SQL'
                CALL PQ ('pq', ('{\"subject\":\"it\'s\"}', '{\"subject\":\"back\\\\slash\"}') , 1 as docs_json)
                SQL,
            ],
            'json object string' => [
                <<<'JSON'
                {"subject":"it's back\\slash"}
                JSON,
                <<<'SQL'
                CALL PQ ('pq', '{\"subject\":\"it\'s back\\\\slash\"}' , 1 as docs_json)
                SQL,
            ],
            'json array string' => [
                <<<'JSON'
                [{"subject":"it's"},{"subject":"back\\slash"}]
                JSON,
                <<<'SQL'
                CALL PQ ('pq', ('{\"subject\":\"it\'s\"}', '{\"subject\":\"back\\\\slash\"}') , 1 as docs_json)
                SQL,
            ],
            'array of json object strings' => [
                [
                    <<<'JSON'
                    {"subject":"it's"}
                    JSON,
                    <<<'JSON'
                    {"subject":"back\\slash"}
                    JSON,
                ],
                <<<'SQL'
                CALL PQ ('pq', ('{\"subject\":\"it\'s\"}', '{\"subject\":\"back\\\\slash\"}') , 1 as docs_json)
                SQL,
            ],
        ];
    }

    /**
     * Regression: filter() stripped "!" and "<", so "price!=1" was stored
     * as "price=1" and "<" comparisons were mangled.
     *
     * @dataProvider filterOperatorProvider
     */
    public function testFilterKeepsComparisonOperators(
        string $term,
        string $filter,
        int $matchingPrice,
        int $otherPrice
    ): void {
        $percolate = new Percolate(self::connection());
        $percolate
            ->insert($term)
            ->into('pq')
            ->filter($filter)
            ->execute();

        $this->assertSame(
            "INSERT INTO pq (query, filters) VALUES ('".$term."', '".$filter."')",
            $percolate->getLastQuery()
        );

        $matches = (new Percolate(self::connection()))
            ->callPQ()
            ->from('pq')
            ->documents(['subject' => $term, 'price' => $matchingPrice])
            ->options([Percolate::OPTION_QUERY => 1])
            ->execute()
            ->fetchAllAssoc();
        $this->assertCount(1, $matches);
        // Manticore 2.x names the column `Filters` and echoes the stored
        // filter with a leading space; current Manticore names it `filters`.
        $filtersColumn = array_key_exists('Filters', $matches[0]) ? 'Filters' : 'filters';
        $stored = $matches[0][$filtersColumn] ?? null;
        $this->assertSame($filter, is_string($stored) ? trim($stored) : $stored);

        $misses = (new Percolate(self::connection()))
            ->callPQ()
            ->from('pq')
            ->documents(['subject' => $term, 'price' => $otherPrice])
            ->execute()
            ->fetchAllAssoc();
        $this->assertCount(0, $misses);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: int}>
     */
    public static function filterOperatorProvider(): array
    {
        return [
            'not equal' => ['zzfilterneq', 'price!=1', 2, 1],
            'less than' => ['zzfilterlt', 'price<5', 4, 5],
            'less than or equal' => ['zzfilterlte', 'price<=5', 5, 6],
        ];
    }

    /**
     * @dataProvider invalidFilterProvider
     */
    public function testFilterRejectsInvalidCharacters(string $filter): void
    {
        $this->expectException(SphinxQLException::class);
        $this->expectExceptionMessage('Filter contains invalid characters');

        (new Percolate(self::connection()))
            ->insert('zzinvalidfilter')
            ->into('pq')
            ->filter($filter);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidFilterProvider(): array
    {
        return [
            'statement separator' => ['price>3; DROP TABLE pq'],
            'at sign' => ['p@rice>3'],
            'backslash' => ['price>3\\'],
            'double quote' => ['price="3"'],
            'comment' => ['price>3 #'],
            'backtick' => ['`price`>3'],
        ];
    }
}

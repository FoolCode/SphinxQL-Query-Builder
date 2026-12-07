<?php

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Helper;
use Foolz\SphinxQL\SphinxQL;
use Foolz\SphinxQL\Tests\TestUtil;

class HelperTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var ConnectionInterface
     */
    public $conn;

    protected function setUp(): void
    {
        $conn = TestUtil::getConnectionDriver();
        $conn->setParam('port', 9307);
        $this->conn = $conn;

        $this->createSphinxQL()->query('TRUNCATE RTINDEX rt')->execute();
    }

    protected function tearDown(): void
    {
        if ($this->conn) {
            try {
                $this->conn->close();
            } catch (\Exception $exception) {
                // no-op in test teardown
            }
        }
    }

    /**
     * @return SphinxQL
     */
    protected function createSphinxQL()
    {
        return new SphinxQL($this->conn);
    }

    /**
     * @return Helper
     */
    protected function createHelper()
    {
        return new Helper($this->conn);
    }

    public function testShowTables()
    {
        // The name column is `Index` on Sphinx and Manticore 2.x, `Table` on
        // current Manticore.
        $this->assertContains(
            $this->createHelper()->showTables('rt')->execute()->getStored(),
            array(
                array(array('Index' => 'rt', 'Type' => 'rt')),
                array(array('Table' => 'rt', 'Type' => 'rt')),
            )
        );
    }

    public function testShowTablesCompileVariants()
    {
        $this->assertSame('SHOW TABLES', $this->createHelper()->showTables()->compile()->getCompiled());
        $this->assertSame('SHOW TABLES', $this->createHelper()->showTables('')->compile()->getCompiled());
        $this->assertSame("SHOW TABLES LIKE 'rt'", $this->createHelper()->showTables('rt')->compile()->getCompiled());
    }

    public function testDescribe()
    {
        $describe = $this->createHelper()->describe('rt')->execute()->getStored();
        array_shift($describe);
        $describe = TestUtil::pickColumns($describe, array('Field', 'Type'));
        $this->assertContains($describe, TestUtil::describeRtShapes());
    }

    public function testSetVariable()
    {
        $this->createHelper()->setVariable('AUTOCOMMIT', 0)->execute();
        $vars = Helper::pairsToAssoc($this->createHelper()->showVariables()->execute()->getStored());
        $this->assertEquals(0, $vars['autocommit']);

        $this->createHelper()->setVariable('AUTOCOMMIT', 1)->execute();
        $vars = Helper::pairsToAssoc($this->createHelper()->showVariables()->execute()->getStored());
        $this->assertEquals(1, $vars['autocommit']);

        $this->createHelper()->setVariable('@foo', 1, true);
        $this->createHelper()->setVariable('@foo', array(0), true);
    }

    public function testCallSnippets()
    {
        $snippets = $this->createHelper()->callSnippets(
            'this is my document text',
            'rt',
            'is'
        )->execute()->getStored();
        $this->assertEquals(
            array(array('snippet' => 'this <b>is</b> my document text')),
            $snippets
        );

        $snippets = $this->createHelper()->callSnippets(
            'this is my document text',
            'rt',
            'is',
            array(
                'before_match' => '<em>',
                'after_match'  => '</em>',
            )
        )->execute()->getStored();
        $this->assertEquals(
            array(array('snippet' => 'this <em>is</em> my document text')),
            $snippets
        );

        $snippets = $this->createHelper()->callSnippets(
            array('this is my document text', 'another document'),
            'rt',
            'is',
            array('allow_empty' => 1)
        )->execute()->getStored();
        $this->assertEquals(
            array(
                array('snippet' => 'this <b>is</b> my document text'),
                array('snippet' => ''),
            ),
            $snippets
        );
    }

    public function testCallKeywords()
    {
        $keywords = $this->createHelper()->callKeywords(
            'test case',
            'rt'
        )->execute()->getStored();
        $keywords = TestUtil::pickColumns($keywords, array('qpos', 'tokenized', 'normalized'));
        $this->assertEquals(
            array(
                array(
                    'qpos'       => '1',
                    'tokenized'  => 'test',
                    'normalized' => 'test',
                ),
                array(
                    'qpos'       => '2',
                    'tokenized'  => 'case',
                    'normalized' => 'case',
                ),
            ),
            $keywords
        );

        $keywords = $this->createHelper()->callKeywords(
            'test case',
            'rt',
            1
        )->execute()->getStored();
        $keywords = TestUtil::pickColumns($keywords, array('qpos', 'tokenized', 'normalized', 'docs', 'hits'));
        $this->assertEquals(
            array(
                array(
                    'qpos'       => '1',
                    'tokenized'  => 'test',
                    'normalized' => 'test',
                    'docs'       => '0',
                    'hits'       => '0',
                ),
                array(
                    'qpos'       => '2',
                    'tokenized'  => 'case',
                    'normalized' => 'case',
                    'docs'       => '0',
                    'hits'       => '0',
                ),
            ),
            $keywords
        );
    }

    public function testUdfNotInstalled()
    {
        $this->expectException(Foolz\SphinxQL\Exception\DatabaseException::class);
        // Sphinx and Manticore 2.x fail in the expression parser. Current
        // Manticore fails in its query parser ("P09: syntax error"), and when
        // Buddy is running it answers the failed query with "Failed to parse
        // query" instead.
        $this->expectExceptionMessageMatches('/Sphinx expr: syntax error|P09: syntax error|Failed to parse query/');
        $this->conn->query('SELECT MY_UDF()');
    }

    public function testCreateFunction()
    {
        $returnType = TestUtil::isSphinx3($this->conn) ? 'BIGINT' : 'INT';
        $this->createHelper()->createFunction('my_udf', $returnType, 'test_udf.so')->execute();
        // Current Manticore lower-cases the expression's column name.
        $this->assertContains(
            $this->conn->query('SELECT MY_UDF()')->getStored(),
            array(
                array(array('MY_UDF()' => '42')),
                array(array('my_udf()' => '42')),
            )
        );
        $this->createHelper()->dropFunction('my_udf')->execute();

        $this->expectException(Foolz\SphinxQL\Exception\DatabaseException::class);
        $this->conn->query('SELECT MY_UDF()');
    }

    /**
     * @covers \Foolz\SphinxQL\Helper::truncateRtIndex
     */
    public function testTruncateRtIndex()
    {
        $this->createSphinxQL()
            ->insert()
            ->into('rt')
            ->set(array(
                'id' => 1,
                'title' => 'this is a title',
                'content' => 'this is the content',
                'gid' => 100
            ))
            ->execute();

        $result = $this->createSphinxQL()
            ->select()
            ->from('rt')
            ->execute()
            ->getStored();

        $this->assertCount(1, $result);

        $this->createHelper()->truncateRtIndex('rt')->execute();

        $result = $this->createSphinxQL()
            ->select()
            ->from('rt')
            ->execute()
            ->getStored();

        $this->assertCount(0, $result);
    }

    // actually executing these queries may not be useful nor easy to test
    public function testMiscellaneous()
    {
        $query = $this->createHelper()->showMeta();
        $this->assertEquals('SHOW META', $query->compile()->getCompiled());

        $query = $this->createHelper()->showWarnings();
        $this->assertEquals('SHOW WARNINGS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showStatus();
        $this->assertEquals('SHOW STATUS', $query->compile()->getCompiled());

        $query = $this->createHelper()->attachIndex('disk', 'rt');
        $this->assertEquals('ATTACH INDEX disk TO RTINDEX rt', $query->compile()->getCompiled());

        $query = $this->createHelper()->flushRtIndex('rt');
        $this->assertEquals('FLUSH RTINDEX rt', $query->compile()->getCompiled());

        $query = $this->createHelper()->optimizeIndex('rt');
        $this->assertEquals('OPTIMIZE INDEX rt', $query->compile()->getCompiled());

        $query = $this->createHelper()->showIndexStatus('rt');
        $this->assertEquals('SHOW INDEX rt STATUS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showIndexStatusLike('rt', 'index_type');
        $this->assertEquals("SHOW INDEX rt STATUS LIKE 'index_type'", $query->compile()->getCompiled());

        $query = $this->createHelper()->flushRamchunk('rt');
        $this->assertEquals('FLUSH RAMCHUNK rt', $query->compile()->getCompiled());

        $query = $this->createHelper()->showProfile();
        $this->assertEquals('SHOW PROFILE', $query->compile()->getCompiled());

        $query = $this->createHelper()->showPlan();
        $this->assertEquals('SHOW PLAN', $query->compile()->getCompiled());

        $query = $this->createHelper()->showThreads();
        $this->assertEquals('SHOW THREADS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showVersion();
        $this->assertEquals('SHOW VERSION', $query->compile()->getCompiled());

        $query = $this->createHelper()->showPlugins();
        $this->assertEquals('SHOW PLUGINS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showAgentStatus();
        $this->assertEquals('SHOW AGENT STATUS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showScroll();
        $this->assertEquals('SHOW SCROLL', $query->compile()->getCompiled());

        $query = $this->createHelper()->showDatabases();
        $this->assertEquals('SHOW DATABASES', $query->compile()->getCompiled());

        $query = $this->createHelper()->showCharacterSet();
        $this->assertEquals('SHOW CHARACTER SET', $query->compile()->getCompiled());

        $query = $this->createHelper()->showCollation();
        $this->assertEquals('SHOW COLLATION', $query->compile()->getCompiled());

        $query = $this->createHelper()->showCreateTable('rt');
        $this->assertEquals('SHOW CREATE TABLE rt', $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableStatus();
        $this->assertEquals('SHOW TABLE STATUS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableStatus('rt');
        $this->assertEquals('SHOW TABLE rt STATUS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableStatusLike('rt', '%');
        $this->assertEquals("SHOW TABLE rt STATUS LIKE '%'", $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableSettings('rt');
        $this->assertEquals('SHOW TABLE rt SETTINGS', $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableSettingsLike('rt', '%');
        $this->assertEquals("SHOW TABLE rt SETTINGS LIKE '%'", $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableIndexes('rt');
        $this->assertEquals('SHOW TABLE rt INDEXES', $query->compile()->getCompiled());

        $query = $this->createHelper()->showTableIndexesLike('rt', '%');
        $this->assertEquals("SHOW TABLE rt INDEXES LIKE '%'", $query->compile()->getCompiled());

        $query = $this->createHelper()->showQueries();
        $this->assertEquals('SHOW QUERIES', $query->compile()->getCompiled());

        $query = $this->createHelper()->flushAttributes();
        $this->assertEquals('FLUSH ATTRIBUTES', $query->compile()->getCompiled());

        $query = $this->createHelper()->flushHostnames();
        $this->assertEquals('FLUSH HOSTNAMES', $query->compile()->getCompiled());

        $query = $this->createHelper()->flushLogs();
        $this->assertEquals('FLUSH LOGS', $query->compile()->getCompiled());

        $query = $this->createHelper()->reloadPlugins();
        $this->assertEquals('RELOAD PLUGINS', $query->compile()->getCompiled());

        $query = $this->createHelper()->kill(123);
        $this->assertEquals('KILL 123', $query->compile()->getCompiled());

        $query = $this->createHelper()->callSuggest(
            'teh',
            'rt',
            array(
                'limit' => '5',
                'result_stats' => true,
                'search_mode' => 'WORDS',
            )
        );
        $this->assertEquals(
            "CALL SUGGEST('teh', 'rt', 5 AS limit, 1 AS result_stats, 'words' AS search_mode)",
            $query->compile()->getCompiled()
        );

        if ($this->createHelper()->supports('call_qsuggest')) {
            $query = $this->createHelper()->callQSuggest(
                'teh',
                'rt',
                array(
                    'limit' => 3,
                    'result_line' => false,
                )
            );
            $this->assertEquals(
                "CALL QSUGGEST('teh', 'rt', 3 AS limit, 0 AS result_line)",
                $query->compile()->getCompiled()
            );
        }

        if ($this->createHelper()->supports('call_autocomplete')) {
            $query = $this->createHelper()->callAutocomplete(
                'te',
                'rt',
                array(
                    'fuzzy' => 1,
                    'append' => true,
                    'preserve' => false,
                )
            );
            $this->assertEquals(
                "CALL AUTOCOMPLETE('te', 'rt', 1 AS fuzzy, 1 AS append, 0 AS preserve)",
                $query->compile()->getCompiled()
            );
        }
    }

    public function testShowWarningsAndStatusExecution()
    {
        $warnings = $this->createHelper()->showWarnings()->execute()->getStored();
        if (is_int($warnings)) {
            $this->assertGreaterThanOrEqual(0, $warnings);
        } else {
            $this->assertIsArray($warnings);
        }

        $status = $this->createHelper()->showStatus()->execute()->getStored();
        $this->assertNotEmpty($status);
        $this->assertArrayHasKey('Value', $status[0]);
    }

    /**
     * The status row naming the table type: `index_type` on Sphinx and
     * Manticore 2.x, `table_type` on current Manticore.
     *
     * @param array<int,array<string,mixed>> $statusRows
     *
     * @return string|null
     */
    private function findTypeStatusVariable(array $statusRows): ?string
    {
        $names = array_column($statusRows, 'Variable_name');
        foreach (array('index_type', 'table_type') as $name) {
            if (in_array($name, $names, true)) {
                return $name;
            }
        }

        return null;
    }

    public function testShowIndexStatusExecution()
    {
        $statusRows = $this->createHelper()->showIndexStatus('rt')->execute()->getStored();
        if (!is_array($statusRows)) {
            $this->fail('SHOW INDEX rt STATUS returned no rows.');
        }
        $this->assertNotEmpty($statusRows);

        $typeVariable = $this->findTypeStatusVariable($statusRows);
        $this->assertNotNull($typeVariable, 'Neither index_type nor table_type in SHOW INDEX rt STATUS.');

        $values = array_column($statusRows, 'Value', 'Variable_name');
        $this->assertSame('rt', (string) $values[$typeVariable]);
    }

    public function testShowIndexStatusLikeExecutionWhenSupported()
    {
        if (!TestUtil::supportsCommand($this->conn, "SHOW INDEX rt STATUS LIKE 'index_type'")) {
            $this->markTestSkipped('SHOW INDEX ... STATUS LIKE is not supported by this engine.');
        }

        $allRows = $this->createHelper()->showIndexStatus('rt')->execute()->getStored();
        if (!is_array($allRows)) {
            $this->fail('SHOW INDEX rt STATUS returned no rows.');
        }
        $typeVariable = $this->findTypeStatusVariable($allRows);
        $this->assertNotNull($typeVariable, 'Neither index_type nor table_type in SHOW INDEX rt STATUS.');

        $statusRows = $this->createHelper()->showIndexStatusLike('rt', $typeVariable)->execute()->getStored();
        $this->assertSame(array(array('Variable_name' => $typeVariable, 'Value' => 'rt')), $statusRows);
    }

    public function testShowTableLikeVariantsExecutionWhenSupported()
    {
        $executed = 0;

        if (TestUtil::supportsCommand($this->conn, "SHOW TABLE rt STATUS LIKE '%'")) {
            $rows = $this->createHelper()->showTableStatusLike('rt', '%')->execute()->getStored();
            $this->assertIsArray($rows);
            $executed++;
        }

        if (TestUtil::supportsCommand($this->conn, "SHOW TABLE rt SETTINGS LIKE '%'")) {
            $rows = $this->createHelper()->showTableSettingsLike('rt', '%')->execute()->getStored();
            $this->assertIsArray($rows);
            $executed++;
        }

        if (TestUtil::supportsCommand($this->conn, "SHOW TABLE rt INDEXES LIKE '%'")) {
            $rows = $this->createHelper()->showTableIndexesLike('rt', '%')->execute()->getStored();
            $this->assertIsArray($rows);
            $executed++;
        }

        if ($executed === 0) {
            $this->markTestSkipped('SHOW TABLE ... LIKE variants are not supported by this engine.');
        }
    }

    public function testFlushAndOptimizeExecution()
    {
        $result = $this->createHelper()->flushRamchunk('rt')->execute()->getStored();
        $this->assertIsInt($result);
        $this->assertGreaterThanOrEqual(0, $result);

        $result = $this->createHelper()->flushRtIndex('rt')->execute()->getStored();
        $this->assertIsInt($result);
        $this->assertGreaterThanOrEqual(0, $result);

        $result = $this->createHelper()->optimizeIndex('rt')->execute()->getStored();
        $this->assertIsInt($result);
        $this->assertGreaterThanOrEqual(0, $result);
    }

    public function testHelperRequiresNonEmptyIdentifiers()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('showTables() index must be null or a string.');
        $this->createHelper()->showTables(array());
    }

    public function testSetVariableValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->setVariable('invalid-name', 1)->compile();
    }

    public function testCallSnippetsValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->callSnippets('', 'rt', 'is');
    }

    public function testCallKeywordsValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->callKeywords('test case', 'rt', 2);
    }

    public function testCallKeywordsAcceptsBooleanHits(): void
    {
        $this->assertSame(
            "CALL KEYWORDS('test case', 'rt', 1)",
            $this->createHelper()->callKeywords('test case', 'rt', true)->compile()->getCompiled()
        );
        $this->assertSame(
            "CALL KEYWORDS('test case', 'rt', 0)",
            $this->createHelper()->callKeywords('test case', 'rt', false)->compile()->getCompiled()
        );

        $keywords = $this->createHelper()->callKeywords('test case', 'rt', true)->execute()->getStored();
        $this->assertIsArray($keywords);
        $this->assertCount(2, $keywords);
        $this->assertArrayHasKey('docs', $keywords[0]);
        $this->assertArrayHasKey('hits', $keywords[0]);
    }

    public function testCreateFunctionValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->createFunction('my_udf', 'INVALID', 'test_udf.so');
    }

    public function testNewHelperValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->showCreateTable('');
    }

    public function testKillValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->kill(0);
    }

    public function testSuggestOptionValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->callSuggest('teh', 'rt', array('' => 1));
    }

    public function testSuggestUnknownOptionValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('unknown option "unknown_key"');
        $this->createHelper()->callSuggest('teh', 'rt', array('unknown_key' => 1));
    }

    public function testSuggestOptionTypeValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('option "result_stats" must be boolean');
        $this->createHelper()->callSuggest('teh', 'rt', array('result_stats' => 2));
    }

    public function testSuggestOptionEnumValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('option "search_mode" must be one of: phrase, words.');
        $this->createHelper()->callSuggest('teh', 'rt', array('search_mode' => 'invalid'));
    }

    public function testSuggestOptionRangeValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('option "limit" must be >= 0.');
        $this->createHelper()->callSuggest('teh', 'rt', array('limit' => -1));
    }

    public function testAutocompleteOptionValidationWhenSupported()
    {
        $helper = $this->createHelper();
        if (!$helper->supports('call_autocomplete')) {
            $this->markTestSkipped('CALL AUTOCOMPLETE is not supported by this engine.');
        }

        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('options "fuzzy" and "fuzziness" cannot be used together');
        $helper->callAutocomplete('te', 'rt', array('fuzzy' => 1, 'fuzziness' => 2));
    }

    public function testCapabilitiesAndSupports()
    {
        $helper = $this->createHelper();
        $caps = $helper->getCapabilities();

        $this->assertInstanceOf(Foolz\SphinxQL\Capabilities::class, $caps);
        $this->assertNotEmpty($caps->getEngine());
        $this->assertTrue($helper->supports('grouped_where'));
        $this->assertIsBool($helper->supports('show_profile'));
        $this->assertIsBool($helper->supports('show_character_set'));
        $this->assertIsBool($helper->supports('show_collation'));
        $this->assertSame($helper->supports('buddy'), $helper->supports('call_qsuggest'));
        $this->assertSame($helper->supports('buddy'), $helper->supports('call_autocomplete'));
        $this->assertSame($caps->isManticore(), $caps->getEngine() === 'MANTICORE');
        $this->assertSame($caps->isSphinx2(), $caps->getEngine() === 'SPHINX2');
        $this->assertSame($caps->isSphinx3(), $caps->getEngine() === 'SPHINX3');
    }

    public function testSupportsUnknownFeatureValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->createHelper()->supports('definitely_not_a_real_feature');
    }

    public function testRequireSupportValidation()
    {
        $helper = $this->createHelper();
        if ($helper->supports('call_qsuggest')) {
            $this->assertSame($helper, $helper->requireSupport('call_qsuggest'));

            return;
        }

        $this->expectException(Foolz\SphinxQL\Exception\UnsupportedFeatureException::class);
        $this->expectExceptionMessageMatches(
            '/^testRequireSupportValidation\(\) requires feature "call_qsuggest" \(engine=[A-Z0-9_]+, version=.*\)\.$/'
        );
        $helper->requireSupport('call_qsuggest', 'testRequireSupportValidation()');
    }

    public function testShowVersionExecutionWhenSupported()
    {
        if (!TestUtil::supportsCommand($this->conn, 'SHOW VERSION')) {
            $this->markTestSkipped('SHOW VERSION is not supported by this engine.');
        }

        $rows = $this->createHelper()->showVersion()->execute()->getStored();
        $this->assertNotEmpty($rows);
    }

    public function testShowPluginsExecutionWhenSupported()
    {
        if (!TestUtil::supportsCommand($this->conn, 'SHOW PLUGINS')) {
            $this->markTestSkipped('SHOW PLUGINS is not supported by this engine.');
        }

        $rows = $this->createHelper()->showPlugins()->execute()->getStored();
        $this->assertIsArray($rows);
    }

    public function testShowCharacterSetExecutionWhenSupported()
    {
        if (!TestUtil::supportsCommand($this->conn, 'SHOW CHARACTER SET')) {
            $this->markTestSkipped('SHOW CHARACTER SET is not supported by this engine.');
        }

        $rows = $this->createHelper()->showCharacterSet()->execute()->getStored();
        $this->assertIsArray($rows);
    }

    public function testShowCollationExecutionWhenSupported()
    {
        if (!TestUtil::supportsCommand($this->conn, 'SHOW COLLATION')) {
            $this->markTestSkipped('SHOW COLLATION is not supported by this engine.');
        }

        $rows = $this->createHelper()->showCollation()->execute()->getStored();
        $this->assertIsArray($rows);
    }

    public function testSuggestExecutionWhenSupported()
    {
        if (!TestUtil::supportsCommand($this->conn, "CALL SUGGEST('teh', 'rt')")) {
            $this->markTestSkipped('CALL SUGGEST is not supported by this engine.');
        }

        $rows = $this->createHelper()->callSuggest('teh', 'rt')->execute()->getStored();
        $this->assertIsArray($rows);
    }

    /**
     * On a lane that is known to run Manticore with Buddy (EXPECT_BUDDY=1),
     * Buddy must be detected and the CALL must run: neither the
     * "unsupported" branch nor a skip counts as a pass there.
     */
    private function assertBuddyDetectedWhenExpected(string $feature): void
    {
        if (!TestUtil::expectsBuddy()) {
            return;
        }

        $caps = $this->createHelper()->getCapabilities();
        $context = 'EXPECT_BUDDY=1 but detection reported engine='.$caps->getEngine().', version='.$caps->getVersion();
        $this->assertSame('MANTICORE', $caps->getEngine(), $context);
        $this->assertTrue($caps->supports('buddy'), $context);
        $this->assertTrue($caps->supports($feature), $context);

        // The test utilities must agree. On this lane SEARCH_BUILD is unset,
        // so this exercises TestUtil's own engine detection.
        $this->assertTrue(TestUtil::isManticore($this->conn), 'TestUtil::isManticore() is false; '.$context);
        $this->assertTrue(TestUtil::supportsBuddy($this->conn), 'TestUtil::supportsBuddy() is false; '.$context);
    }

    private function seedBuddyDocuments(string $index): void
    {
        $this->createSphinxQL()
            ->insert()
            ->into($index)
            ->columns(array('id', 'title', 'content', 'gid'))
            ->values(array(1, 'test', 'teh words', 1))
            ->execute();
    }

    public function testQSuggestExecutionWhenBuddySupported()
    {
        $this->assertBuddyDetectedWhenExpected('call_qsuggest');

        if (!$this->createHelper()->supports('call_qsuggest')) {
            $this->expectException(Foolz\SphinxQL\Exception\UnsupportedFeatureException::class);
            $this->expectExceptionMessageMatches(
                '/^callQSuggest\(\) requires feature "call_qsuggest" \(engine=[A-Z0-9_]+, version=.*\)\.$/'
            );
            $this->createHelper()->callQSuggest('teh', 'rt');

            return;
        }

        $this->seedBuddyDocuments('rt');

        if (!TestUtil::expectsBuddy()
            && (!TestUtil::supportsBuddy($this->conn) || !TestUtil::supportsCommand($this->conn, "CALL QSUGGEST('teh', 'rt')"))
        ) {
            $this->markTestSkipped('CALL QSUGGEST runtime requires Manticore Buddy support.');
        }

        $rows = $this->createHelper()->callQSuggest('teh', 'rt')->execute()->getStored();
        $this->assertIsArray($rows);
        if (TestUtil::expectsBuddy()) {
            $this->assertContains('test', array_column($rows, 'suggest'));
        }
    }

    public function testAutocompleteExecutionWhenBuddySupported()
    {
        $this->assertBuddyDetectedWhenExpected('call_autocomplete');

        if (!$this->createHelper()->supports('call_autocomplete')) {
            $this->expectException(Foolz\SphinxQL\Exception\UnsupportedFeatureException::class);
            $this->expectExceptionMessageMatches(
                '/^callAutocomplete\(\) requires feature "call_autocomplete" \(engine=[A-Z0-9_]+, version=.*\)\.$/'
            );
            $this->createHelper()->callAutocomplete('te', 'rt');

            return;
        }

        $this->seedBuddyDocuments('rt');

        if (!TestUtil::expectsBuddy()
            && (!TestUtil::supportsBuddy($this->conn) || !TestUtil::supportsCommand($this->conn, "CALL AUTOCOMPLETE('te', 'rt')"))
        ) {
            $this->markTestSkipped('CALL AUTOCOMPLETE runtime requires Manticore Buddy support.');
        }

        $rows = $this->createHelper()->callAutocomplete('te', 'rt')->execute()->getStored();
        $this->assertIsArray($rows);
        if (TestUtil::expectsBuddy()) {
            $this->assertContains('test', array_column($rows, 'query'));
        }
    }
}

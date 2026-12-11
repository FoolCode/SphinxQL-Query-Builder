<?php

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Drivers\Mysqli\Connection as MysqliConnection;
use Foolz\SphinxQL\Drivers\Pdo\Connection as PdoConnection;
use Foolz\SphinxQL\Exception\SphinxQLException;
use Foolz\SphinxQL\Expression;
use Foolz\SphinxQL\MatchBuilder;
use Foolz\SphinxQL\MatchParser;
use Foolz\SphinxQL\SphinxQL;
use Foolz\SphinxQL\Tests\TestUtil;

class MatchParserTest extends \PHPUnit\Framework\TestCase
{
    private static MysqliConnection|PdoConnection|null $conn = null;

    public static function setUpBeforeClass(): void
    {
        $conn = TestUtil::getConnectionDriver();
        $conn->setParam('port', 9307);
        self::$conn = $conn;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$conn !== null) {
            try {
                self::$conn->close();
            } catch (\Exception $exception) {
                // no-op in test teardown
            }
            self::$conn = null;
        }
    }

    private function getConnection(): ConnectionInterface
    {
        $this->assertNotNull(self::$conn);

        return self::$conn;
    }

    private function createSphinxQL(): SphinxQL
    {
        return new SphinxQL($this->getConnection());
    }

    private function seedRt(): void
    {
        $this->getConnection()->query('TRUNCATE RTINDEX rt');
        $sq = $this->createSphinxQL();

        $sq->insert()
            ->into('rt')
            ->columns(array('id', 'gid', 'title', 'content'))
            ->values(array(1, 100, 'abg 94643 alpha', 'hello world common'))
            ->values(array(2, 200, 'abg 86685 beta', 'hello there common'))
            ->values(array(3, 300, 'gamma delta', 'goodbye world common'))
            ->values(array(4, 400, 'alphabet soup', 'exact words close together here'))
            ->execute();
    }

    /**
     * @return array<int,int>
     */
    private function selectMatchingIds(SphinxQL $query): array
    {
        $rows = $query->execute()->getStored();
        $this->assertIsArray($rows);

        $ids = array();
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }
        sort($ids);

        return $ids;
    }

    public function testIssue231HyphenAndPipeCases(): void
    {
        $parser = MatchParser::create();

        $this->assertSame('#abg\-86685', $parser->compile('#abg-86685'));
        $this->assertSame('(#abg\-94643) | (#abg\-86685)', $parser->compile('#abg-94643|#abg-86685'));
        $this->assertSame('foo_bar | baz_qux', $parser->compile('foo_bar | baz_qux'));
        $this->assertSame('state\-of\-the\-art', $parser->compile('state-of-the-art'));
        $this->assertSame('\-\-nodetach', $parser->compile('--nodetach'));

        // Without NOT_ONLY or a positive sibling term, standalone negations degrade safely so searchd never throws 1064.
        $this->assertSame('\-#abg\-94643', $parser->compile('-#abg-94643'));
        $this->assertSame('(\-#abg\-94643) | (\-#abg\-86685)', $parser->compile('-#abg-94643|-#abg-86685'));
        $this->assertSame('\-foo \-bar', $parser->compile('-foo -bar'));

        // With NOT_ONLY enabled (or alongside a positive match clause), negations factor into valid Sphinx/Manticore ASTs.
        $notOnlyParser = MatchParser::create(MatchParser::DEFAULT | MatchParser::NOT_ONLY);
        $this->assertSame('-(#abg\-94643)', $notOnlyParser->compile('-#abg-94643'));
        $this->assertSame('-((#abg\-94643) | (#abg\-86685))', $notOnlyParser->compile('-#abg-94643|-#abg-86685'));
        $this->assertSame('-(foo | bar)', $notOnlyParser->compile('-foo -bar'));

        // Mixed OR (`a | -b` and `-a | b`) cannot execute NOT inside OR in Sphinx/Manticore.
        $this->assertSame('foo | \-bar', $notOnlyParser->compile('foo | -bar'));
        $this->assertSame('\-foo | bar', $notOnlyParser->compile('-foo | bar'));
        $this->assertSame('-(foo | bar)', $notOnlyParser->compile('-(foo | bar)'));
    }

    public function testFlagsAndPresets(): void
    {
        $plain = new MatchParser(MatchParser::NONE);
        $this->assertSame(MatchParser::NONE, $plain->getFlags());
        $this->assertSame('\"foo\" \-bar \(baz\) a\|b', $plain->compile('"foo" | -bar (baz)* a|b'));

        $basic = new MatchParser(MatchParser::BASIC);
        $this->assertTrue($basic->hasFlag(MatchParser::PHRASES));
        $this->assertTrue($basic->hasFlag(MatchParser::OR));
        $this->assertTrue($basic->hasFlag(MatchParser::NEGATION));
        $this->assertFalse($basic->hasFlag(MatchParser::GROUPING));
        $this->assertSame('"exact phrase" | \(grouped\) -excluded', $basic->compile('"exact phrase" | (grouped) -excluded'));
        // Word operators are off in BASIC.
        $this->assertSame('cats or dogs not birds', $basic->compile('cats OR dogs NOT birds'));

        $basic->enable(MatchParser::GROUPING)->disable(MatchParser::OR);
        $this->assertTrue($basic->hasFlag(MatchParser::GROUPING));
        $this->assertFalse($basic->hasFlag(MatchParser::OR));
        $this->assertSame('a b -c', $basic->compile('(a | b) -c'));
        $this->assertSame('a\|b -c', $basic->compile('(a|b) -c'));

        $basic->setFlags(MatchParser::DEFAULT);
        $this->assertSame(MatchParser::DEFAULT, $basic->getFlags());
    }

    public function testPhrasesProximityAndQuorum(): void
    {
        $parser = new MatchParser(MatchParser::DEFAULT);

        // Unmatched quotes auto-close; inner operators are escaped so modern Manticore phrase-OR never fails.
        $this->assertSame('"unmatched quotes"', $parser->compile('"unmatched quotes'));
        $this->assertSame('"foo \| \-bar \(baz\)"', $parser->compile('"foo | -bar (baz)"'));
        $this->assertSame('"say \"hello\" now"', $parser->compile('"say \"hello\" now"'));
        $this->assertSame('"c:\\\\"', $parser->compile('"C:\\"'));
        $this->assertSame('hello', $parser->compile('"" "   " hello'));

        // Proximity & Quorum off by default: ~5 and /2 become normal words.
        $this->assertSame('"hello world" \~5', $parser->compile('"hello world"~5'));
        $this->assertSame('"a b c" \/2', $parser->compile('"a b c"/2'));

        // Proximity & Quorum enabled: valid thresholds attach, invalid thresholds (0, >1.0) fall back safely.
        $extended = new MatchParser(MatchParser::EXTENDED);
        $this->assertSame('"hello world"~5', $extended->compile('"hello world"~5'));
        $this->assertSame('"hello world" \~0', $extended->compile('"hello world"~0'));
        $this->assertSame('"a b c"/2', $extended->compile('"a b c"/2'));
        $this->assertSame('"a b c"/0.5', $extended->compile('"a b c"/0.5'));
        $this->assertSame('"a b c"/1.0', $extended->compile('"a b c"/1.0'));
        $this->assertSame('"a b c" \/0', $extended->compile('"a b c"/0'));
        $this->assertSame('"a b c" \/0.0', $extended->compile('"a b c"/0.0'));
        $this->assertSame('"a b c" \/1.5', $extended->compile('"a b c"/1.5'));
    }

    public function testGroupingAndUnmatchedParentheses(): void
    {
        $parser = new MatchParser(MatchParser::DEFAULT);

        $this->assertSame('(a b) | (c d)', $parser->compile('(a b) | (c d)'));
        // Unicode whitespace (NBSP, ideographic space) acts as a valid grouping parenthesis boundary too,
        // including immediately after 3-byte/4-byte UTF-8 characters.
        $this->assertSame('cats -(dogs | birds)', $parser->compile("cats\u{00A0}-(dogs | birds)"));
        $this->assertSame('猫 -(dogs | birds)', $parser->compile("猫\u{00A0}-(dogs | birds)"));
        $this->assertSame('(cats dogs) | birds', $parser->compile("(cats dogs)\u{3000}OR birds"));
        $this->assertSame('hello', $parser->compile('hello :)'));
        $this->assertSame('1\) first 2\) second', $parser->compile('1) first 2) second'));
        $this->assertSame('foo \(bar', $parser->compile('foo (bar'));
        $this->assertSame('item\(s\) func\(\)', $parser->compile('item(s) func()'));
        $this->assertSame('hello -(foo | bar)', $parser->compile('hello (-foo -bar)'));
        $this->assertSame('foo', $parser->compile('-(-foo)'));
        $this->assertSame('(abg -94643) | other', $parser->compile('(abg -94643) | other'));
    }

    public function testWildcardsAndModifiers(): void
    {
        $default = new MatchParser(MatchParser::DEFAULT);
        $this->assertSame('abg what 100', $default->compile('abg* what? 100% * ***'));
        $this->assertSame('\=exact \^start end\$ 100\$ \$100', $default->compile('=exact ^start end$ 100$ $100'));

        $prefixOnly = new MatchParser(MatchParser::DEFAULT | MatchParser::PREFIX);
        $this->assertSame('abg* abg* abg what "foo* bar*"', $prefixOnly->compile('abg** *abg* *abg what? "foo* *bar*"'));

        $wildcards = new MatchParser(MatchParser::DEFAULT | MatchParser::WILDCARDS);
        $this->assertSame('*abg* wh?t 100%', $wildcards->compile('*abg* wh?t 100% * ? %'));

        $modifiers = new MatchParser(MatchParser::DEFAULT | MatchParser::MODIFIERS);
        $this->assertSame('=exact ^start end$ ^=both$ ="exact phrase" \$100', $modifiers->compile('=exact ^start end$ =^both$ ="exact phrase" $100 = ^ $ ^$'));
    }

    public function testWordOperatorsAndCustomSyntax(): void
    {
        $parser = new MatchParser(MatchParser::DEFAULT);

        // Case-sensitive uppercase boolean words by default.
        $this->assertSame('cats | dogs', $parser->compile('cats OR dogs'));
        $this->assertSame('cats or dogs', $parser->compile('cats or dogs'));
        $this->assertSame('cats dogs', $parser->compile('cats AND dogs'));
        $this->assertSame('cats -dogs', $parser->compile('cats NOT dogs'));
        $this->assertSame('cats -dogs', $parser->compile('cats AND NOT dogs'));
        $this->assertSame('cats -(dogs | birds)', $parser->compile('cats (NOT dogs AND NOT birds)'));
        $this->assertSame('cats dogs | birds', $parser->compile('cats -(NOT dogs AND NOT birds)'));

        // Context-aware fallback when word operators have no operand (e.g. "Portland OR" for Oregon).
        $this->assertSame('portland or', $parser->compile('Portland OR'));
        $this->assertSame('or portland', $parser->compile('OR Portland'));
        $this->assertSame('or', $parser->compile('OR'));
        $this->assertSame('and', $parser->compile('AND'));
        $this->assertSame('not', $parser->compile('NOT'));
        $this->assertSame('foo not', $parser->compile('foo NOT'));
        $this->assertSame('portland | seattle', $parser->compile('Portland OR OR Seattle'));

        // Custom localized / case-insensitive operators and default 'OR' ("match any word") mode.
        $custom = MatchParser::create(MatchParser::DEFAULT)
            ->setDefaultOperator('OR')
            ->setCaseSensitiveKeywords(false)
            ->setOrTokens(array('||', '/'))
            ->setAndTokens(array('&&', '+'))
            ->setNotPrefixes(array('-', '!'))
            ->setOrKeywords(array('OR', 'ODER'))
            ->setAndKeywords(array('AND', 'UND'))
            ->setNotKeywords(array('NOT', 'NICHT'));

        $this->assertSame('OR', $custom->getDefaultOperator());
        $this->assertSame('red | shoes -blue', $custom->compile('red shoes !blue'));
        $this->assertSame('(red shoes) | boots', $custom->compile('red und shoes oder boots'));
        $this->assertSame('(a b) | c', $custom->compile('a + b / c'));

        // Preserving case still neutralizes Sphinx's reserved uppercase keyword operators (even with modifiers).
        $casePreserving = MatchParser::create(MatchParser::EXTENDED)->setLowercase(false);
        $this->assertSame('Write a "SENTENCE" "MAYBE"', $casePreserving->compile('Write a SENTENCE MAYBE'));
        $this->assertSame('^sentence sentence$ =sentence ^maybe$', $casePreserving->compile('^SENTENCE SENTENCE$ =SENTENCE ^MAYBE$'));

        // Custom escape character set (order-independent and always escapes `\` to prevent backslash smuggling).
        $this->assertSame('raw|expr', $parser->compile(SphinxQL::expr('raw|expr')));
        $this->assertInstanceOf(Expression::class, $parser->parse('hello | world'));
        $this->assertSame('hello | world', $parser->parse('hello | world')->value());
        $this->assertSame('""', $parser->parse('')->value());
        $this->assertSame('""', $parser->parse('|||')->value());
        $this->assertSame('', $parser->compile(null));
        $this->assertNotSame('', $parser->compile("hello \xFF world"));
        $this->assertSame('hello world', $parser->compile("hello\x00 world"));

        $customEscape = MatchParser::create(MatchParser::NONE)->setEscapeChars(array('^'));
        $this->assertSame('a\^b|c', $customEscape->compile('a^b|c'));
        $this->assertSame('a\\\\\^b', $customEscape->compile('a\^b'));

        $reorderedEscape = MatchParser::create(MatchParser::NONE)->setEscapeChars(array('@', ')', '\\'));
        $this->assertSame('foo\\\\\\)\\@secret bar', $reorderedEscape->compile('foo\)@secret bar'));

        $this->expectException(SphinxQLException::class);
        $parser->setDefaultOperator('XOR');
    }

    public function testSecurityLimitsAndLinearComplexity(): void
    {
        // Deeply nested parentheses and long NOT/OR chains complete in linear time without stack overflow.
        $unlimitedLength = MatchParser::create(MatchParser::EXTENDED)->setMaxLength(0)->setMaxTokens(0);
        $this->assertSame(0, $unlimitedLength->getMaxLength());
        $this->assertSame(0, $unlimitedLength->getMaxTokens());
        $this->assertSame(32, $unlimitedLength->getMaxNestingDepth());

        $deepParens = str_repeat('(', 2000).'alpha'.str_repeat(')', 2000);
        $compiledDeep = $unlimitedLength->compile($deepParens);
        $this->assertStringContainsString('alpha', $compiledDeep);

        // Even count of chained NOTs cancels out; odd count produces a single negation in O(1) stack depth.
        $evenNots = 'beta '.str_repeat('NOT ', 2000).'alpha';
        $this->assertSame('beta alpha', $unlimitedLength->compile($evenNots));
        $oddNots = 'beta '.str_repeat('NOT ', 2001).'alpha';
        $this->assertSame('beta -alpha', $unlimitedLength->compile($oddNots));

        // Former O(N^2) inputs: thousands of consecutive `OR` keywords and escaped quotes.
        $manyOrs = 'alpha '.str_repeat('OR ', 3000);
        $compiledManyOrs = $unlimitedLength->compile($manyOrs);
        $this->assertStringStartsWith('alpha or', $compiledManyOrs);

        $manyEscapedQuotes = '"alpha '.str_repeat('\\"', 2000);
        $this->assertStringStartsWith('"alpha ', $unlimitedLength->compile($manyEscapedQuotes));

        // Proximity & quorum overflow/underflow bounds fall back safely instead of causing 1064 errors.
        $this->assertSame('"hello world" \~2147483647', $unlimitedLength->compile('"hello world"~2147483647'));
        $this->assertSame('"hello world"~100000', $unlimitedLength->compile('"hello world"~100000'));
        $this->assertSame('"hello world" \/2147483647', $unlimitedLength->compile('"hello world"/2147483647'));
        $this->assertSame('"hello world" \/0.001', $unlimitedLength->compile('"hello world"/0.001'));
        $this->assertSame('"hello world"/0.5', $unlimitedLength->compile('"hello world"/0.500000000000'));

        // Max length UTF-8 boundary safety, max tokens cap, and max nesting depth cap.
        $bounded = MatchParser::create(MatchParser::DEFAULT)
            ->setMaxLength(9) // Cuts cleanly before splitting a multibyte UTF-8 sequence
            ->setMaxTokens(2)
            ->setMaxNestingDepth(1);
        $this->assertSame(9, $bounded->getMaxLength());
        $this->assertSame(2, $bounded->getMaxTokens());
        $this->assertSame(1, $bounded->getMaxNestingDepth());

        $utf8Cut = $bounded->compile('äääää');
        $this->assertSame(1, preg_match('//u', $utf8Cut));
        $this->assertSame('ääää', $utf8Cut);

        $tokenCapped = MatchParser::create(MatchParser::DEFAULT)->setMaxTokens(2);
        $this->assertSame('one two', $tokenCapped->compile('one two three four'));
        $this->assertSame('one | two', $tokenCapped->compile('one OR two OR three'));
        // Fallback word operators (e.g. `OR OR ...`) and pure operator floods also respect `maxTokens`.
        $this->assertSame('or or', $tokenCapped->compile(str_repeat('OR ', 300)));
        $this->assertSame('', $tokenCapped->setMaxLength(0)->compile(str_repeat('| ', 5000)));

        $depthCapped = MatchParser::create(MatchParser::DEFAULT)->setMaxNestingDepth(1);
        $this->assertSame('\(a | b\) | c', $depthCapped->compile('((a | b) | c)'));

        $invalidConfigCalls = array(
            static fn () => MatchParser::create()->setMaxLength(-1),
            static fn () => MatchParser::create()->setMaxTokens(-1),
            static fn () => MatchParser::create()->setMaxNestingDepth(-1),
            static fn () => MatchParser::create()->setOrTokens(array('(')),
            static fn () => MatchParser::create()->setAndTokens(array(')')),
            static fn () => MatchParser::create()->setNotPrefixes(array('"')),
        );
        foreach ($invalidConfigCalls as $invalidCall) {
            try {
                $invalidCall();
                $this->fail('Expected SphinxQLException for invalid MatchParser configuration.');
            } catch (SphinxQLException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        // Customizing `SphinxQL::setFullEscapeChars()` merges onto MatchParser defaults rather than dropping `)` / `@`.
        $sqReducedEscape = $this->createSphinxQL()->setFullEscapeChars(array('^'));
        $this->assertSame('foo\) \(\@secret bar', $sqReducedEscape->parseMatch('foo) (@secret bar', MatchParser::DEFAULT));
        $sqAddedEscape = $this->createSphinxQL()->setFullEscapeChars(array('~', ':'));
        $this->assertSame('foo\:bar\) \(\@secret', $sqAddedEscape->parseMatch('foo:bar) (@secret', MatchParser::DEFAULT));
    }

    public function testSphinxQLIntegrationAndLiveExecution(): void
    {
        $this->seedRt();

        // Direct parseMatch() helper on SphinxQL
        $this->assertSame('(#abg\-94643) | (#abg\-86685)', $this->createSphinxQL()->parseMatch('#abg-94643|#abg-86685'));

        // OR query with hyphenated tag syntax (#231)
        $query = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', '#abg-94643|#abg-86685', MatchParser::DEFAULT);

        $this->assertSame(
            "SELECT id FROM rt WHERE MATCH('(@title (#abg\\\\-94643) | (#abg\\\\-86685))')",
            $query->compile()->getCompiled()
        );
        $this->assertSame(array(1, 2), $this->selectMatchingIds($query));

        // Positive match clause anchors a negative-only MatchParser clause on another field!
        $anchored = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('content', 'common')
            ->match('title', '-#abg-94643|-#abg-86685', MatchParser::DEFAULT);

        $this->assertSame(
            "SELECT id FROM rt WHERE MATCH('(@content common) (@title -((#abg\\\\-94643) | (#abg\\\\-86685)))')",
            $anchored->compile()->getCompiled()
        );
        $this->assertSame(array(3), $this->selectMatchingIds($anchored));

        // Standalone negative-only query without not_terms_only_allowed degrades safely instead of throwing 1064.
        $standaloneNot = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', '-#abg-94643|-#abg-86685', MatchParser::DEFAULT);

        $this->assertSame(
            "SELECT id FROM rt WHERE MATCH('(@title (\\\\-#abg\\\\-94643) | (\\\\-#abg\\\\-86685))')",
            $standaloneNot->compile()->getCompiled()
        );
        $this->selectMatchingIds($standaloneNot);

        // Configured MatchParser instance with PREFIX wildcard and WORD_OPERATORS
        $prefixParser = MatchParser::create(MatchParser::DEFAULT | MatchParser::PREFIX);
        $wildcardQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', 'alpha* OR gamma', $prefixParser);

        $this->assertSame(
            "SELECT id FROM rt WHERE MATCH('(@title alpha* | gamma)')",
            $wildcardQuery->compile()->getCompiled()
        );
        // `tests/manticore-current.conf` sets `min_infix_len = 2` on `rt` (matching `alphabet` in row 4 too);
        // older test configs do not set `min_prefix_len` / `min_infix_len`, so `alpha*` matches `alpha` (row 1).
        $expectedWildcardIds = TestUtil::expectsBuddy() ? array(1, 3, 4) : array(1, 3);
        $this->assertSame($expectedWildcardIds, $this->selectMatchingIds($wildcardQuery));

        // Proximity query via EXTENDED preset
        $proxQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('content', '"exact together"~5', MatchParser::EXTENDED);

        $this->assertSame(array(4), $this->selectMatchingIds($proxQuery));

        // Using MatchParser::parse() with MatchBuilder (including empty/termless user input!)
        $mb = (new MatchBuilder($this->createSphinxQL()))
            ->field('title')
            ->match($prefixParser->parse('alpha* NOT soup'));
        $mbQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match($mb);
        $this->assertSame(array(1), $this->selectMatchingIds($mbQuery));

        $emptyParsedQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', $prefixParser->parse('|||'));
        $this->assertSame(array(), $this->selectMatchingIds($emptyParsedQuery));

        $emptyMb = (new MatchBuilder($this->createSphinxQL()))
            ->field('title')
            ->match($prefixParser->parse(''));
        $emptyMbQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match($emptyMb);
        $this->assertSame(array(), $this->selectMatchingIds($emptyMbQuery));

        $emptyExprQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', SphinxQL::expr(''));
        $this->assertSame(array(), $this->selectMatchingIds($emptyExprQuery));

        // Negative-only MatchBuilder clause (`@content -spam`) must not falsely anchor another negative-only clause.
        $negBuilderAndParser = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match(static function (MatchBuilder $m): void {
                $m->field('content')->not('spam');
            })
            ->match('title', '-spoiler', MatchParser::DEFAULT);
        $this->assertSame(
            "SELECT id FROM rt WHERE MATCH('(@content -spam) (@title \\\\-spoiler)')",
            $negBuilderAndParser->compile()->getCompiled()
        );

        // Positive raw Expression containing invalid UTF-8 still scrubs cleanly when probing sibling context.
        $badUtf8ExprAnchor = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('content', SphinxQL::expr("common\xFF"))
            ->match('title', '-alpha', MatchParser::DEFAULT);
        $this->assertStringContainsString('(@title -alpha)', (string) $badUtf8ExprAnchor->compile()->getCompiled());

        // Invalid UTF-8 & trailing `\|` in deprecated halfEscapeMatch() / escapeMatch() never produce broken SQL.
        $badUtf8Half = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', "alpha\xFF", true);
        $this->assertIsArray($badUtf8Half->execute()->getStored());

        $badUtf8Termless = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', "\xFF", false);
        $this->assertSame(array(), $this->selectMatchingIds($badUtf8Termless));

        $trailingEscapedSlashPipe = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match('title', 'alpha\|', true);
        $this->assertIsArray($trailingEscapedSlashPipe->execute()->getStored());

        // Manticore `OPTION not_terms_only_allowed = 1` enables real standalone negative-only queries automatically.
        $notOnlySupported = TestUtil::supportsCommand(
            $this->getConnection(),
            "SELECT id FROM rt WHERE MATCH('(@title -nonexistent)') OPTION not_terms_only_allowed = 1"
        );
        if (TestUtil::expectsBuddy()) {
            $this->assertTrue($notOnlySupported);
        }
        if ($notOnlySupported) {
            $manticoreNotOnly = $this->createSphinxQL()
                ->select(array('id'))
                ->from(array('rt'))
                ->match('title', '-alpha -beta', MatchParser::DEFAULT)
                ->option('not_terms_only_allowed', 1);

            $this->assertSame(
                "SELECT id FROM rt WHERE MATCH('(@title -(alpha | beta))') OPTION not_terms_only_allowed = 1",
                $manticoreNotOnly->compile()->getCompiled()
            );
            $this->assertSame(array(3, 4), $this->selectMatchingIds($manticoreNotOnly));
        }
    }

    /**
     * @return array<string,array{string}>
     */
    public static function adversarialInputProvider(): array
    {
        return array(
            'empty' => array(''),
            'spaces only' => array('     '),
            'single pipe' => array('|'),
            'many pipes' => array('||| | ||'),
            'single dash' => array('-'),
            'many dashes' => array('--- -- -'),
            'hashes and symbols' => array('#### @@@@ ~~~~ ^^^^ $$$$ ===='),
            'wildcards only' => array('* ? % *** ??? %%%'),
            'negated wildcard' => array('-* -? -%'),
            'empty parens' => array('() (()) ( | ) ( - )'),
            'unmatched parens' => array('((foo | bar) :) :( 1) test )('),
            'unclosed quote' => array('"hello | -world (test'),
            'quote with manticore phrase operators' => array('"foo | -bar << baz (qux)"'),
            'empty quotes' => array('"" "   " "####"'),
            'issue 231 tags' => array('#abg-94643|#abg-86685'),
            'issue 231 negated tags' => array('-#abg-94643|-#abg-86685'),
            'mixed negation in OR' => array('alpha | -beta | -gamma'),
            'leading negation in OR' => array('-alpha | beta'),
            'standalone negation' => array('-alpha'),
            'multiple standalone negations' => array('-alpha -beta -gamma'),
            'double negation' => array('-(-alpha) NOT -beta --help'),
            'dangling boolean keywords' => array('OR AND NOT'),
            'trailing OR state code' => array('Portland OR'),
            'leading OR' => array('OR Portland'),
            'trailing NOT' => array('alpha NOT'),
            'reserved sphinx keywords uppercase' => array('WRITE A SENTENCE MAYBE NEAR/3 PARAGRAPH ZONE:(h1)'),
            'reserved keywords with position modifiers' => array('^SENTENCE SENTENCE$ =SENTENCE ^MAYBE$ ^PARAGRAPH$'),
            'invalid proximity zero and overflow' => array('"hello world"~0 "hello world"~ "hello world"~2147483647 "hello world"~999999999999'),
            'invalid quorum bounds and overflow' => array('"hello world"/0 "hello world"/0.0 "hello world"/0.001 "hello world"/1.5 "hello world"/2147483647 "hello world"/0.500000000000'),
            'bare modifiers and punctuation modifiers' => array('= ^ $ ^= ^$ =$ ="" ^---a a---$ =---a'),
            'field breakout and injection attempt' => array('foo) (@content hello @nosuchfield @!(title,content) @@relaxed foo\)@content'),
            'slashes and urls' => array('https://example.com/a/b?x=1&y=2 2026/12/10'),
            'backslashes and nul bytes' => array("C:\\Users\\test\\ value\\ foo\\| a\x00b \xFF"),
            'deep nesting' => array(str_repeat('(', 100).'alpha'.str_repeat(')', 100)),
        );
    }

    /**
     * Executes every adversarial user string against the live search daemon under NONE, BASIC, DEFAULT, EXTENDED,
     * and case-preserving EXTENDED presets (both field-limited and all-fields) to guarantee zero 1064 errors.
     *
     * @dataProvider adversarialInputProvider
     */
    public function testAdversarialInputsNeverFailOnLiveEngine(string $userInput): void
    {
        $this->seedRt();

        /** @var array<int,int|MatchParser> $modes */
        $modes = array(
            MatchParser::NONE,
            MatchParser::BASIC,
            MatchParser::DEFAULT,
            MatchParser::EXTENDED,
            MatchParser::create(MatchParser::EXTENDED)->setLowercase(false),
        );

        foreach ($modes as $mode) {
            $fieldQuery = $this->createSphinxQL()
                ->select(array('id'))
                ->from(array('rt'))
                ->match('title', $userInput, $mode);
            $this->assertIsArray($fieldQuery->execute()->getStored());

            $allFieldsQuery = $this->createSphinxQL()
                ->select(array('id'))
                ->from(array('rt'))
                ->match('*', $userInput, $mode);
            $this->assertIsArray($allFieldsQuery->execute()->getStored());
        }
    }
}

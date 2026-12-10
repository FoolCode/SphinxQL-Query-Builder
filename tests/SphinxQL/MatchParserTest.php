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

        // Preserving case still neutralizes Sphinx's reserved uppercase keyword operators.
        $casePreserving = MatchParser::create(MatchParser::BASIC)->setLowercase(false);
        $this->assertSame('Write a "SENTENCE" "MAYBE"', $casePreserving->compile('Write a SENTENCE MAYBE'));

        // Custom escape character set, Expression pass-through, null, and invalid UTF-8 scrubbing.
        $this->assertSame('raw|expr', $parser->compile(SphinxQL::expr('raw|expr')));
        $this->assertInstanceOf(Expression::class, $parser->parse('hello | world'));
        $this->assertSame('hello | world', $parser->parse('hello | world')->value());
        $this->assertSame('', $parser->compile(null));
        $this->assertNotSame('', $parser->compile("hello \xFF world"));

        $customEscape = MatchParser::create(MatchParser::NONE)->setEscapeChars(array('^'));
        $this->assertSame('a\^b|c', $customEscape->compile('a^b|c'));

        $this->expectException(SphinxQLException::class);
        $parser->setDefaultOperator('XOR');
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

        // Using MatchParser::parse() with MatchBuilder
        $mb = (new MatchBuilder($this->createSphinxQL()))
            ->field('title')
            ->match($prefixParser->parse('alpha* NOT soup'));
        $mbQuery = $this->createSphinxQL()
            ->select(array('id'))
            ->from(array('rt'))
            ->match($mb);
        $this->assertSame(array(1), $this->selectMatchingIds($mbQuery));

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
            'invalid proximity zero' => array('"hello world"~0 "hello world"~'),
            'invalid quorum bounds' => array('"hello world"/0 "hello world"/0.0 "hello world"/1.5 "hello world"/'),
            'bare modifiers' => array('= ^ $ ^= ^$ =$ =""'),
            'field injection attempt' => array('@nosuchfield @!(title,content) @@relaxed foo@bar.com'),
            'slashes and urls' => array('https://example.com/a/b?x=1&y=2 2026/12/10'),
            'backslashes' => array('C:\\Users\\test\\ value\\'),
        );
    }

    /**
     * Executes every adversarial user string against the live search daemon under NONE, BASIC, DEFAULT, and EXTENDED
     * presets (both field-limited and all-fields) to guarantee zero 1064 syntax/query errors on any engine.
     *
     * @dataProvider adversarialInputProvider
     */
    public function testAdversarialInputsNeverFailOnLiveEngine(string $userInput): void
    {
        $this->seedRt();

        $presets = array(
            MatchParser::NONE,
            MatchParser::BASIC,
            MatchParser::DEFAULT,
            MatchParser::EXTENDED,
        );

        foreach ($presets as $flags) {
            $fieldQuery = $this->createSphinxQL()
                ->select(array('id'))
                ->from(array('rt'))
                ->match('title', $userInput, $flags);
            $this->assertIsArray($fieldQuery->execute()->getStored());

            $allFieldsQuery = $this->createSphinxQL()
                ->select(array('id'))
                ->from(array('rt'))
                ->match('*', $userInput, $flags);
            $this->assertIsArray($allFieldsQuery->execute()->getStored());
        }
    }
}

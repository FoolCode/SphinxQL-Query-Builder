<?php

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Expression;
use Foolz\SphinxQL\Helper;

class HelperCapabilityProbeTest extends \PHPUnit\Framework\TestCase
{
    public function testShowTableSettingsProbeUsesDiscoveredTableName()
    {
        $connection = new HelperProbeConnection(array(
            'SELECT VERSION()' => array(array('VERSION()' => '3.9.1')),
            'SHOW TABLES' => array(array('Index' => 'products', 'Type' => 'rt')),
            'SHOW TABLE rt SETTINGS' => new \RuntimeException('missing rt'),
            'SHOW TABLE products SETTINGS' => array(),
        ));

        $helper = new Helper($connection);

        $this->assertTrue($helper->supports('show_table_settings'));
        $this->assertContains('SHOW TABLE products SETTINGS', $connection->queries);
    }

    public function testCallSuggestProbeUsesDiscoveredTableName()
    {
        $connection = new HelperProbeConnection(array(
            'SELECT VERSION()' => array(array('VERSION()' => '3.9.1')),
            'SHOW TABLES' => array(array('Index' => 'products', 'Type' => 'rt')),
            "CALL SUGGEST('teh', 'rt')" => new \RuntimeException('missing rt'),
            "CALL SUGGEST('teh', 'products')" => array(),
        ));

        $helper = new Helper($connection);

        $this->assertTrue($helper->supports('call_suggest'));
        $this->assertContains("CALL SUGGEST('teh', 'products')", $connection->queries);
    }

    public function testQSuggestAndAutocompleteFollowBuddySupport()
    {
        $connection = new HelperProbeConnection(array(
            'SELECT VERSION()' => array(array('VERSION()' => '6.3.0 Manticore')),
            'SHOW VERSION' => new \RuntimeException('buddy unavailable'),
        ));

        $helper = new Helper($connection);

        $this->assertFalse($helper->supports('buddy'));
        $this->assertFalse($helper->supports('call_qsuggest'));
        $this->assertFalse($helper->supports('call_autocomplete'));
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function versionStringProvider(): array
    {
        // The Manticore strings were captured from real servers (SELECT VERSION() on 6.x+,
        // SHOW STATUS LIKE 'version' on 3.x-5.x). The Sphinx strings are format fixtures.
        return array(
            'manticore 32.1.3' => array(
                '32.1.3 9d4cd4df2@26112010 (columnar 14.5.8 12f86b4@26111616) (secondary 14.5.8 12f86b4@26111616)'
                .' (knn 14.5.8 12f86b4@26111616) (embeddings 1.1.1 12f86b4@26111616)',
                'MANTICORE',
            ),
            'manticore 6.3.6 without columnar' => array('6.3.6 593045790@24080214', 'MANTICORE'),
            'manticore 3.6.0' => array('3.6.0 96d61d8bf@210504 release', 'MANTICORE'),
            'manticore 5.0.2' => array('5.0.2 348514c86@220530 dev', 'MANTICORE'),
            'explicit manticore' => array('6.3.0 Manticore', 'MANTICORE'),
            'sphinx 3' => array('3.9.1', 'SPHINX3'),
            'sphinx 2' => array('2.3.2-id64-beta (4409612)', 'SPHINX2'),
            'unknown' => array('unknown', 'UNKNOWN'),
        );
    }

    /**
     * @dataProvider versionStringProvider
     */
    public function testEngineDetectionFromVersionString(string $version, string $expectedEngine): void
    {
        $connection = new HelperProbeConnection(array(
            'SELECT VERSION()' => array(array('VERSION()' => $version)),
            'SHOW VERSION' => new \RuntimeException('buddy unavailable'),
        ));

        $this->assertSame($expectedEngine, (new Helper($connection))->getCapabilities()->getEngine());
    }

    public function testVersionFallsBackToShowStatusWhenVersionFunctionIsMissing(): void
    {
        // Manticore 3.x-5.x reject SELECT VERSION() but expose the `version` status counter.
        $connection = new HelperProbeConnection(array(
            'SELECT VERSION()' => new \RuntimeException("syntax error, unexpected '('"),
            "SHOW STATUS LIKE 'version'" => array(array('Counter' => 'version', 'Value' => '5.0.2 348514c86@220530 dev')),
            'SHOW VERSION' => new \RuntimeException('syntax error'),
        ));

        $caps = (new Helper($connection))->getCapabilities();

        $this->assertSame('MANTICORE', $caps->getEngine());
        $this->assertSame('5.0.2 348514c86@220530 dev', $caps->getVersion());
    }

    public function testQSuggestAndAutocompleteAreSupportedOnManticoreWithBuddy(): void
    {
        // v4.0.0 reported engine=UNKNOWN for this string, so these features were always rejected.
        $connection = new HelperProbeConnection(array(
            'SELECT VERSION()' => array(array('VERSION()' => '32.1.3 9d4cd4df2@26112010 (columnar 14.5.8 12f86b4@26111616)')),
            'SHOW VERSION' => array(
                array('Component' => 'Daemon', 'Version' => '32.1.3 9d4cd4df2@26112010'),
                array('Component' => 'Buddy', 'Version' => 'buddy v4.4.11+26111914-73139908'),
            ),
        ));

        $helper = new Helper($connection);

        $this->assertTrue($helper->getCapabilities()->isManticore());
        $this->assertTrue($helper->supports('buddy'));
        $this->assertTrue($helper->supports('call_qsuggest'));
        $this->assertTrue($helper->supports('call_autocomplete'));
        $this->assertSame("CALL QSUGGEST('teh', 'rt')", $helper->callQSuggest('teh', 'rt')->compile()->getCompiled());
    }
}

class HelperProbeConnection implements ConnectionInterface
{
    /**
     * @var array<int,string>
     */
    public $queries = array();

    /**
     * @var array<string,mixed>
     */
    private $responses = array();

    /**
     * @param array<string,mixed> $responses
     */
    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function query(string $query): \Foolz\SphinxQL\Drivers\ResultSetInterface
    {
        $this->queries[] = $query;

        if (!array_key_exists($query, $this->responses)) {
            throw new \RuntimeException('Unexpected query: '.$query);
        }

        $response = $this->responses[$query];
        if ($response instanceof \Closure) {
            $response = $response($query, $this);
        }
        if ($response instanceof \Exception) {
            throw $response;
        }

        return new HelperProbeResultSet($response);
    }

    public function multiQuery(array $queue): \Foolz\SphinxQL\Drivers\MultiResultSetInterface
    {
        throw new \BadMethodCallException('Not implemented in test double.');
    }

    public function escape(string $value): string
    {
        return "'".str_replace("'", "\\'", $value)."'";
    }

    public function quote(Expression|string|null|bool|array|int|float $value): string|int|float
    {
        if ($value === null) {
            return 'null';
        }
        if ($value === true) {
            return 1;
        }
        if ($value === false) {
            return 0;
        }
        if ($value instanceof Expression) {
            return $value->value();
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $this->escape($value);
    }

    public function quoteArr(array $array = array()): array
    {
        $quoted = array();
        foreach ($array as $key => $item) {
            $quoted[$key] = $this->quote($item);
        }

        return $quoted;
    }
}

class HelperProbeResultSet implements \Foolz\SphinxQL\Drivers\ResultSetInterface
{
    /**
     * @var mixed
     */
    private $stored;

    /**
     * @param mixed $stored
     */
    public function __construct($stored)
    {
        $this->stored = $stored;
    }

    /**
     * @return mixed
     */
    public function getStored(): array|int
    {
        if (is_array($this->stored) || is_int($this->stored)) {
            return $this->stored;
        }

        return array();
    }

    public function store(): self
    {
        return $this;
    }

    public function hasRow(int $row): bool
    {
        return false;
    }

    public function toRow(int $row): self
    {
        return $this;
    }

    public function hasNextRow(): bool
    {
        return false;
    }

    public function toNextRow(): self
    {
        return $this;
    }

    public function getAffectedRows(): int
    {
        return 0;
    }

    public function fetchAllAssoc(): array
    {
        return is_array($this->stored) ? $this->stored : array();
    }

    public function fetchAllNum(): array
    {
        return is_array($this->stored) ? $this->stored : array();
    }

    public function fetchAssoc(): ?array
    {
        return null;
    }

    public function fetchNum(): ?array
    {
        return null;
    }

    public function freeResult(): self
    {
        return $this;
    }

    public function offsetExists(mixed $offset): bool
    {
        return false;
    }

    public function offsetGet(mixed $offset): mixed
    {
        return null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
    }

    public function offsetUnset(mixed $offset): void
    {
    }

    public function current(): mixed
    {
        return null;
    }

    public function next(): void
    {
    }

    public function key(): mixed
    {
        return null;
    }

    public function valid(): bool
    {
        return false;
    }

    public function rewind(): void
    {
    }

    public function count(): int
    {
        return 0;
    }
}

<?php

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Expression;
use Foolz\SphinxQL\Tests\TestUtil;

class ConnectionTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var ConnectionInterface
     */
    private $connection = null;

    protected function setUp(): void
    {
        $this->connection = TestUtil::getConnectionDriver();
        $this->connection->setParams(array('host' => '127.0.0.1', 'port' => 9307));
    }

    protected function tearDown(): void
    {
        $this->connection = null;
    }

    public function test()
    {
        $this->assertInstanceOf(ConnectionInterface::class, TestUtil::getConnectionDriver());
    }

    public function testGetParams()
    {
        $this->assertSame(
            array('host' => '127.0.0.1', 'port' => 9307, 'socket' => null),
            $this->connection->getParams()
        );

        // create a new connection and get info
        $this->connection->setParams(array('host' => '127.0.0.2'));
        $this->connection->setParam('port', 9308);
        $this->assertSame(
            array('host' => '127.0.0.2', 'port' => 9308, 'socket' => null),
            $this->connection->getParams()
        );

        $this->connection->setParam('host', 'localhost');
        $this->assertSame(
            array('host' => '127.0.0.1', 'port' => 9308, 'socket' => null),
            $this->connection->getParams()
        );

        // create a unix socket connection with host param
        $this->connection->setParam('host', 'unix:/var/run/sphinx.sock');
        $this->assertSame(
            array('host' => null, 'port' => 9308, 'socket' => '/var/run/sphinx.sock'),
            $this->connection->getParams()
        );

        // create unix socket connection with socket param
        $this->connection->setParam('host', '127.0.0.1');
        $this->connection->setParam('socket', '/var/run/sphinx.sock');
        $this->assertSame(
            array('host' => null, 'port' => 9308, 'socket' => '/var/run/sphinx.sock'),
            $this->connection->getParams()
        );
    }

    public function testGetConnectionParams()
    {
        // verify that (deprecated) getConnectionParams continues to work
        $this->assertSame(array('host' => '127.0.0.1', 'port' => 9307, 'socket' => null), $this->connection->getParams());

        // create a new connection and get info
        $this->connection->setParams(array('host' => '127.0.0.1', 'port' => 9308));
        $this->assertSame(array('host' => '127.0.0.1', 'port' => 9308, 'socket' => null), $this->connection->getParams());
    }

    public function testCredentialsParams()
    {
        $this->connection->setParam('username', 'tester');
        $this->connection->setParam('password', 'secret');

        $this->assertSame(
            array(
                'host' => '127.0.0.1',
                'port' => 9307,
                'socket' => null,
                'username' => 'tester',
                'password' => 'secret',
            ),
            $this->connection->getParams()
        );
    }

    public function testGetConnection()
    {
        $this->connection->connect();
        $this->assertNotNull($this->connection->getConnection());
    }

    public function testGetConnectionThrowsException()
    {
        $this->expectException(Foolz\SphinxQL\Exception\ConnectionException::class);
        $this->connection->getConnection();
    }

    public function testConnect()
    {
        $this->connection->connect();
        $this->assertNotNull($this->connection->getConnection());

        $this->connection->setParam('options', array(MYSQLI_OPT_CONNECT_TIMEOUT => 1));
        $this->connection->connect();
        $this->assertNotNull($this->connection->getConnection());
    }

    public function testConnectWithCredentialsParams()
    {
        $this->connection->setParam('username', null);
        $this->connection->setParam('password', null);
        $this->connection->connect();

        $this->assertNotNull($this->connection->getConnection());
    }

    public function testCredentialsParamValidation()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('setParam("username") expects null or string.');
        $this->connection->setParam('username', array('invalid'));
    }

    public function testConnectThrowsException()
    {
        $this->expectException(Foolz\SphinxQL\Exception\ConnectionException::class);
        $this->connection->setParam('port', 9308);
        $this->connection->connect();
    }

    public function testPing()
    {
        $this->connection->connect();
        $this->assertTrue($this->connection->ping());
    }

    public function testClose()
    {
        $this->expectException(Foolz\SphinxQL\Exception\ConnectionException::class);
        $encoding = mb_internal_encoding();
        $this->connection->connect();

        if (method_exists($this->connection, 'getInternalEncoding')) {
            $this->assertEquals($encoding, $this->connection->getInternalEncoding());
            $this->assertEquals('UTF-8', mb_internal_encoding());
        }

        $this->connection->close();
        $this->assertEquals($encoding, mb_internal_encoding());
        $this->connection->getConnection();
    }

    /**
     * SHOW META on a fresh connection. Current Manticore adds a
     * `total_relation` row after `total_found`; older engines do not.
     *
     * @param array<int,array<string,mixed>> $rows
     *
     * @return array<int,array<string,string>>
     */
    private function expectedEmptyMeta(array $rows): array
    {
        $expected = array(
            array('Variable_name' => 'total', 'Value' => '0'),
            array('Variable_name' => 'total_found', 'Value' => '0'),
        );
        if (in_array('total_relation', array_column($rows, 'Variable_name'), true)) {
            $expected[] = array('Variable_name' => 'total_relation', 'Value' => 'eq');
        }
        $expected[] = array('Variable_name' => 'time', 'Value' => '0.000');

        return $expected;
    }

    public function testQuery()
    {
        $this->connection->connect();
        $rows = $this->connection->query('SHOW META')->getStored();
        if (!is_array($rows)) {
            $this->fail('SHOW META returned no rows.');
        }
        $this->assertSame($this->expectedEmptyMeta($rows), $rows);
    }

    public function testMultiQuery()
    {
        $this->connection->connect();
        $query = $this->connection->multiQuery(array('SHOW META'));
        $rows = $query->getNext()->fetchAllAssoc();
        if (!is_array($rows)) {
            $this->fail('SHOW META returned no rows.');
        }
        $this->assertSame($this->expectedEmptyMeta($rows), $rows);
    }

    public function testEmptyMultiQuery()
    {
        $this->expectException(Foolz\SphinxQL\Exception\SphinxQLException::class);
        $this->expectExceptionMessage('The Queue is empty.');
        $this->connection->connect();
        $this->connection->multiQuery(array());
    }

    public function testMultiQueryThrowsException()
    {
        $this->expectException(Foolz\SphinxQL\Exception\DatabaseException::class);
        $this->expectExceptionMessage($GLOBALS['driver'] === 'Pdo' ? '[pdo][multi_query]' : '[mysqli][multi_query]');
        $this->connection->multiQuery(array('SHOW METAL'));
    }

    public function testQueryThrowsException()
    {
        $this->expectException(Foolz\SphinxQL\Exception\DatabaseException::class);
        $this->expectExceptionMessage($GLOBALS['driver'] === 'Pdo' ? '[pdo][query]' : '[mysqli][query]');
        $this->connection->query('SHOW METAL');
    }

    public function testErrorCodeIsTheServerErrorNumber(): void
    {
        // Both drivers report the server's error number. PDO used to report the SQLSTATE
        // instead (42000 here, and 0 for "HY000", the state of a lost connection).
        try {
            $this->connection->query('SHOW METAL');
            $this->fail('Expected a DatabaseException.');
        } catch (Foolz\SphinxQL\Exception\DatabaseException $exception) {
            $this->assertSame(1064, $exception->getCode());
        }

        try {
            $this->connection->multiQuery(array('SHOW METAL'));
            $this->fail('Expected a DatabaseException.');
        } catch (Foolz\SphinxQL\Exception\DatabaseException $exception) {
            $this->assertSame(1064, $exception->getCode());
        }
    }

    public function testMysqliErrorCodeWithErrorReportingOff(): void
    {
        if ($GLOBALS['driver'] !== 'Mysqli') {
            $this->markTestSkipped('Only the MySQLi driver depends on mysqli_report().');
        }

        $previous = (new \mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_OFF);

        try {
            $this->connection->query('SHOW METAL');
            $this->fail('Expected a DatabaseException.');
        } catch (Foolz\SphinxQL\Exception\DatabaseException $exception) {
            $this->assertSame(1064, $exception->getCode());
        } finally {
            mysqli_report($previous);
        }
    }

    public function testCloseIsSafeWithoutAnOpenConnection(): void
    {
        $this->connection->close();

        $this->connection->connect();
        $this->connection->close();
        $this->connection->close();

        // The next query opens a new connection, which is how callers reconnect after an error.
        $this->assertNotEmpty($this->connection->query('SHOW TABLES')->getStored());
    }

    public function testEscape()
    {
        $result = $this->connection->escape('\' "" \'\' ');
        $this->assertEquals('\'\\\' \\"\\" \\\'\\\' \'', $result);
    }

    public function testEscapeThrowsException()
    {
        $this->expectException(Foolz\SphinxQL\Exception\ConnectionException::class);
        // or we get the wrong error popping up
        $this->connection->setParam('port', 9308);
        $this->connection->connect();
        $this->connection->escape('\' "" \'\' ');
    }

    public function testQuote()
    {
        $this->connection->connect();
        $this->assertEquals('null', $this->connection->quote(null));
        $this->assertEquals(1, $this->connection->quote(true));
        $this->assertEquals(0, $this->connection->quote(false));
        $this->assertEquals("fo'o'bar", $this->connection->quote(new Expression("fo'o'bar")));
        $this->assertEquals(123, $this->connection->quote(123));
        $this->assertEquals("12.300000", $this->connection->quote(12.3));
        $this->assertEquals("'12.3'", $this->connection->quote('12.3'));
        $this->assertEquals("'12'", $this->connection->quote('12'));
    }

    public function testQuoteArr()
    {
        $this->connection->connect();
        $this->assertEquals(
            array('null', 1, 0, "fo'o'bar", 123, "12.300000", "'12.3'", "'12'"),
            $this->connection->quoteArr(array(null, true, false, new Expression("fo'o'bar"), 123, 12.3, '12.3', '12'))
        );
    }

}

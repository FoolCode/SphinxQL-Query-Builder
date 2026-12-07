<?php

use Foolz\SphinxQL\Drivers\Pdo\Connection;
use Foolz\SphinxQL\Exception\DatabaseException;

/**
 * A lost connection cannot be produced on the CI search server, so these tests
 * give the PDO driver a PDO double that fails the way PDO does after the server
 * has gone away (verified by hand against a restarted Manticore 32.1.3).
 */
class PdoConnectionLostTest extends \PHPUnit\Framework\TestCase
{
    private function goneAway(): \PDOException
    {
        $exception = new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $exception->errorInfo = array('HY000', 2006, 'MySQL server has gone away');

        return $exception;
    }

    private function connectionWith(\PDO $pdo): Connection
    {
        $connection = new PdoConnectionLostTestConnection();
        $connection->usePdo($pdo);

        return $connection;
    }

    public function testQueryReportsTheServerErrorNumber(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willThrowException($this->goneAway());

        try {
            $this->connectionWith($pdo)->query('SELECT 1');
            $this->fail('Expected a DatabaseException.');
        } catch (DatabaseException $exception) {
            $this->assertSame(2006, $exception->getCode());
            $this->assertInstanceOf(\PDOException::class, $exception->getPrevious());
        }
    }

    public function testMultiQueryReportsTheServerErrorNumber(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('query')->willThrowException($this->goneAway());

        try {
            $this->connectionWith($pdo)->multiQuery(array('SELECT 1', 'SHOW META'));
            $this->fail('Expected a DatabaseException.');
        } catch (DatabaseException $exception) {
            $this->assertSame(2006, $exception->getCode());
        }
    }

    public function testPingIsFalseWhenTheConnectionIsLost(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willThrowException($this->goneAway());

        $this->assertFalse($this->connectionWith($pdo)->ping());
    }
}

class PdoConnectionLostTestConnection extends Connection
{
    public function usePdo(\PDO $pdo): void
    {
        $this->connection = $pdo;
    }
}

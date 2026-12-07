<?php

namespace Foolz\SphinxQL\Drivers\Pdo;

use Foolz\SphinxQL\Drivers\ConnectionBase;
use Foolz\SphinxQL\Drivers\MultiResultSet;
use Foolz\SphinxQL\Drivers\ResultSet;
use Foolz\SphinxQL\Exception\ConnectionException;
use Foolz\SphinxQL\Exception\DatabaseException;
use Foolz\SphinxQL\Exception\SphinxQLException;
use PDO;
use PDOException;

class Connection extends ConnectionBase
{
    /**
     * @inheritdoc
     */
    public function query(string $query): ResultSet
    {
        $this->ensureConnection();

        try {
            $statement = $this->connection->prepare($query);
            $statement->execute();
        } catch (PDOException $exception) {
            throw new DatabaseException(
                '[pdo][query][' . $exception->getCode() . '] ' . $exception->getMessage() . ' [ ' . $query . ' ]',
                self::driverErrorCode($exception),
                $exception
            );
        }

        return new ResultSet(new ResultSetAdapter($statement));
    }

    /**
     * @inheritdoc
     */
    public function connect(): bool
    {
        $params = $this->getParams();
        $username = array_key_exists('username', $params) ? $params['username'] : null;
        $password = array_key_exists('password', $params) ? $params['password'] : null;

        $dsn = 'mysql:';
        if (isset($params['host']) && $params['host'] != '') {
            $dsn .= 'host=' . $params['host'] . ';';
        }
        if (isset($params['port'])) {
            $dsn .= 'port=' . $params['port'] . ';';
        }
        if (isset($params['charset'])) {
            $dsn .= 'charset=' . $params['charset'] . ';';
        }

        if (isset($params['socket']) && $params['socket'] != '') {
            $dsn .= 'unix_socket=' . $params['socket'] . ';';
        }

        try {
            $con = new PDO($dsn, $username, $password);
        } catch (\TypeError $exception) {
            throw new ConnectionException(
                '[pdo][connect][0] '.$exception->getMessage().' [dsn='.$dsn.']',
                0,
                $exception
            );
        } catch (PDOException $exception) {
            throw new ConnectionException(
                '[pdo][connect]['.$exception->getCode().'] '.$exception->getMessage().' [dsn='.$dsn.']',
                self::driverErrorCode($exception),
                $exception
            );
        }

        $this->connection = $con;
        $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return true;
    }

    /**
     * Checks that the server still answers on this connection.
     *
     * PDO has no native ping, so this runs a status query. It does not change
     * what SHOW META reports for the previous query.
     *
     * @return bool True if the server answered, false if the connection is lost
     * @throws ConnectionException When no connection can be opened
     */
    public function ping(): bool
    {
        $this->ensureConnection();

        try {
            $this->query("SHOW STATUS LIKE 'uptime'");
        } catch (DatabaseException $exception) {
            return false;
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function multiQuery(array $queue): MultiResultSet
    {
        $this->ensureConnection();

        if (count($queue) === 0) {
            throw new SphinxQLException('The Queue is empty.');
        }

        try {
            $statement = $this->connection->query(implode(';', $queue));
        } catch (PDOException $exception) {
            throw new DatabaseException(
                '[pdo][multi_query]['.$exception->getCode().'] '.$exception->getMessage().' [ '.implode(';', $queue).' ]',
                self::driverErrorCode($exception),
                $exception
            );
        }

        return new MultiResultSet(new MultiResultSetAdapter($statement));
    }

    /**
     * Returns the server's numeric error code (e.g. 1064, 2006) for a PDOException.
     *
     * PDOException::getCode() is the SQLSTATE, which is "HY000" for most
     * connection errors; the MySQL error number is in errorInfo[1]. Using it
     * gives the same exception codes as the MySQLi driver.
     *
     * @param PDOException $exception
     *
     * @return int
     */
    private static function driverErrorCode(PDOException $exception): int
    {
        if (isset($exception->errorInfo[1]) && is_numeric($exception->errorInfo[1])) {
            return (int) $exception->errorInfo[1];
        }

        return is_numeric($exception->getCode()) ? (int) $exception->getCode() : 0;
    }

    /**
     * @inheritdoc
     */
    public function escape(string $value): string
    {
        $this->ensureConnection();

        return $this->connection->quote($value);
    }
}

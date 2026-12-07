<?php

namespace Foolz\SphinxQL\Tests;

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Drivers\Mysqli\Connection as MysqliConnection;
use Foolz\SphinxQL\Drivers\Pdo\Connection as PdoConnection;
use Foolz\SphinxQL\Helper;

class TestUtil
{
    /**
     * @var null|string
     */
    private static $detectedSearchBuild;

    /**
     * @return PdoConnection|MysqliConnection
     */
    public static function getConnectionDriver()
    {
        $connection = '\\Foolz\\SphinxQL\\Drivers\\'.$GLOBALS['driver'].'\\Connection';

        return new $connection();
    }

    /**
     * @param ConnectionInterface|null $connection
     *
     * @return bool
     */
    public static function isSphinx3(ConnectionInterface $connection = null)
    {
        return self::getSearchBuild($connection) === 'SPHINX3';
    }

    /**
     * @param ConnectionInterface|null $connection
     *
     * @return bool
     */
    public static function isManticore(ConnectionInterface $connection = null)
    {
        return self::getSearchBuild($connection) === 'MANTICORE';
    }

    /**
     * Whether this run is on a server known to have Manticore Buddy
     * (EXPECT_BUDDY=1, set by the MANTICORE_CURRENT CI lane). Buddy tests
     * must then execute instead of accepting "unsupported" or skipping.
     *
     * @return bool
     */
    public static function expectsBuddy()
    {
        return in_array(strtolower(trim((string) getenv('EXPECT_BUDDY'))), array('1', 'true', 'yes'), true);
    }

    /**
     * @param ConnectionInterface $connection
     * @param string              $sqlProbe
     *
     * @return bool
     */
    public static function supportsCommand(ConnectionInterface $connection, $sqlProbe)
    {
        try {
            $connection->query($sqlProbe)->getStored();

            return true;
        } catch (\Exception $exception) {
            return false;
        }
    }

    /**
     * @param ConnectionInterface $connection
     *
     * @return bool
     */
    public static function supportsBuddy(ConnectionInterface $connection)
    {
        if (!self::isManticore($connection)) {
            return false;
        }

        return self::supportsCommand($connection, 'SHOW VERSION');
    }

    /**
     * `DESCRIBE rt` without the id row, as Field/Type pairs, in each shape a
     * supported engine reports: full-text fields are `field` on Sphinx and
     * Manticore 2.x, and `text` on current Manticore.
     *
     * @return array<int,array<int,array<string,string>>>
     */
    public static function describeRtShapes()
    {
        $shapes = array();
        foreach (array('field', 'text') as $fieldType) {
            $shapes[] = array(
                array('Field' => 'title', 'Type' => $fieldType),
                array('Field' => 'content', 'Type' => $fieldType),
                array('Field' => 'gid', 'Type' => 'uint'),
            );
        }

        return $shapes;
    }

    /**
     * @param array $rows
     * @param array $columns
     *
     * @return array
     */
    public static function pickColumns(array $rows, array $columns)
    {
        return array_map(function (array $row) use ($columns) {
            $picked = array();
            foreach ($columns as $column) {
                if (array_key_exists($column, $row)) {
                    $picked[$column] = $row[$column];
                }
            }

            return $picked;
        }, $rows);
    }

    /**
     * @param ConnectionInterface|null $connection
     *
     * @return string|null
     */
    private static function getSearchBuild(ConnectionInterface $connection = null)
    {
        if (self::$detectedSearchBuild !== null) {
            return self::$detectedSearchBuild;
        }

        $fromEnv = strtoupper((string) getenv('SEARCH_BUILD'));
        if ($fromEnv !== '') {
            self::$detectedSearchBuild = $fromEnv;

            return self::$detectedSearchBuild;
        }

        if ($connection === null) {
            return null;
        }

        // Reuse the library's own detection rather than a copy of it: a stale
        // copy here once classified every modern Manticore as unknown.
        // Old engines (Manticore 2.x, Sphinx 2.x) expose no version over SQL
        // and report UNKNOWN; leave that uncached so SEARCH_BUILD stays the
        // way to name them.
        try {
            $engine = (new Helper($connection))->getCapabilities()->getEngine();
        } catch (\Exception $exception) {
            return null;
        }

        if ($engine === 'UNKNOWN') {
            return null;
        }

        self::$detectedSearchBuild = $engine;

        return self::$detectedSearchBuild;
    }
}

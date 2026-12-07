.. _config:

Configuration
=============

Driver Setup
------------

MySQLi driver:

.. code-block:: php

    <?php

    use Foolz\SphinxQL\Drivers\Mysqli\Connection;

    $conn = new Connection();
    $conn->setParams([
        'host' => '127.0.0.1',
        'port' => 9306,
        'options' => [
            MYSQLI_OPT_CONNECT_TIMEOUT => 2,
        ],
    ]);

PDO driver:

.. code-block:: php

    <?php

    use Foolz\SphinxQL\Drivers\Pdo\Connection;

    $conn = new Connection();
    $conn->setParams([
        'host' => '127.0.0.1',
        'port' => 9306,
        'charset' => 'utf8',
    ]);

Connection Parameters
---------------------

``setParams()`` and ``setParam()`` support:

- ``host`` (string, default ``127.0.0.1``)
- ``port`` (int, default ``9306``)
- ``socket`` (string|null)
- ``username`` (string|null)
- ``password`` (string|null)
- ``charset`` (PDO DSN option)
- ``options`` (array, driver-specific options)

Notes:

- Setting ``host`` to ``localhost`` is normalized to ``127.0.0.1``.
- Socket notation like ``unix:/path/to/socket`` is converted to ``socket``.

Escaping and Quoting
--------------------

Value escaping and quoting are connection-driven.

.. code-block:: php

    <?php

    $quotedText = $conn->quote('hello');      // 'hello'
    $quotedInt = $conn->quote(42);            // 42
    $quotedNull = $conn->quote(null);         // null
    $quotedList = $conn->quote([1, 2, 3]);    // (1,2,3)

For raw SQL fragments, use ``SphinxQL::expr()``.

.. code-block:: php

    <?php

    use Foolz\SphinxQL\SphinxQL;

    $sql = (new SphinxQL($conn))
        ->select()
        ->from('rt')
        ->option('field_weights', SphinxQL::expr('(title=80, content=35)'))
        ->compile()
        ->getCompiled();

    // SELECT * FROM rt OPTION field_weights = (title=80, content=35)

Lost Connections and Reconnecting
---------------------------------

The library does not reconnect on its own. If the server restarts, or drops a
connection that stayed idle for longer than its ``client_timeout``, the next
query fails with a ``DatabaseException``.

Retrying automatically is not safe in general: an ``INSERT``, ``REPLACE`` or
``UPDATE`` may already have been applied when the connection dropped, and
sending it again would apply it twice. Your application knows which statements
are safe to repeat, so the retry belongs there.

Both drivers use the server's error number as the exception code, so a lost
connection can be recognised by its code:

- ``2006``: MySQL server has gone away (for example after a server restart)
- ``2013``: Lost connection to MySQL server during query

``close()`` drops the connection, and the next query opens a new one.
``close()`` does nothing if no connection is open, so it is always safe to
call before retrying.

.. code-block:: php

    <?php

    use Foolz\SphinxQL\Exception\DatabaseException;
    use Foolz\SphinxQL\SphinxQL;

    // Run a read, and retry it once on a new connection if the old one was lost.
    function readWithReconnect($conn, callable $read)
    {
        try {
            return $read();
        } catch (DatabaseException $exception) {
            if (!in_array($exception->getCode(), [2006, 2013], true)) {
                throw $exception;
            }

            $conn->close();

            return $read();
        }
    }

    $rows = readWithReconnect($conn, function () use ($conn) {
        return (new SphinxQL($conn))
            ->select()
            ->from('rt')
            ->match('title', 'galaxy')
            ->execute()
            ->fetchAllAssoc();
    });

Long-running workers can check the connection before a batch of work instead:

.. code-block:: php

    <?php

    if (!$conn->ping()) {
        $conn->close(); // the next query reconnects
    }

Notes:

- ``ping()`` returns ``false`` when the connection has been lost, and throws
  ``ConnectionException`` when no connection can be opened at all.
- A new connection is a new session: ``SHOW META``, ``SHOW WARNINGS`` and
  variables set with ``SET`` on the old connection are gone.
- A failed reconnect throws ``ConnectionException`` (for example code ``2002``
  when the server refuses the connection).

#### 4.3.0
* Added `MatchParser` (`Foolz\SphinxQL\MatchParser`) to tokenize and parse untrusted end-user search box queries into valid Sphinx/Manticore extended `MATCH()` expressions, with bitmask feature flags (`PHRASES`, `OR`, `NEGATION`, `GROUPING`, `PREFIX`, `INFIX`, `WILDCARDS`, `EXACT`, `POSITION`, `MODIFIERS`, `PROXIMITY`, `QUORUM`, `WORD_OPERATORS`, `NOT_ONLY`), presets (`NONE`, `BASIC`, `DEFAULT`, `EXTENDED`), configurable user-facing syntax (`setDefaultOperator()`, custom operator symbols/keywords, case-sensitivity, lowercasing, escape character sets), and linear-time complexity bounds (`setMaxLength()`, `setMaxTokens()`, `setMaxNestingDepth()`)
* `SphinxQL::match()` now accepts `MatchParser` flags or a `MatchParser` instance as its third argument (alongside `SphinxQL::parseMatch()`), automatically allowing negative-only clauses when anchored by a sibling positive `match()` clause or `OPTION not_terms_only_allowed = 1`
* Deprecated `SphinxQL::halfEscapeMatch()`, `SphinxQL::setHalfEscapeChars()`, and `$half = true` on `SphinxQL::match()` in favour of `MatchParser`
* Fixed `halfEscapeMatch()` leaving mid-token hyphens and hyphens following `|` unescaped (e.g. `#abg-94643|#abg-86685`, `-#abg-94643|-#abg-86685`, `a-b-c`), escaping leading/trailing pipes (including after literal backslashes), and scrubbing NUL/invalid UTF-8 bytes across `escapeMatch()` and `halfEscapeMatch()` (closes #231)
* Switched `escapeMatch()`, `halfEscapeMatch()`, and `MatchParser` character escaping to single-pass `strtr()` so custom escape character ordering cannot re-escape backslashes

#### 4.2.0
* Added `Facet::distinct($column)` for Manticore's `FACET ... DISTINCT`, which adds a `count(distinct <column>)` column to each facet group (based on #207 by @bbaronSVK)
* Fixed `match()` on a field with a value that has no letter or digit (e.g. `%%%%`, `----`, `####`, a blank string) failing with a syntax error: such values are now sent as a phrase, `(@title "%%%%")` (closes #210, #131)
* Fixed PDO batch results: `getStored()` on a result set from `multiQuery()`/`executeBatch()` (including facets) returned `0` instead of its rows
* Fixed `ping()`: it now returns `false` on a lost connection with both drivers (PDO always returned `true`, MySQLi threw `mysqli_sql_exception`)
* Fixed MySQLi `close()` throwing when no connection was open; it is now safe to call before reconnecting
* Fixed PDO `query()` letting a `PDOException` from `prepare()` escape instead of wrapping it in `DatabaseException`
* **Behaviour change:** with the PDO driver, `DatabaseException::getCode()` and `ConnectionException::getCode()` now return the server's error number (e.g. `1064`, `2006`), the same as MySQLi. They used to return the SQLSTATE cast to int (`42000` for a syntax error, `0` for a lost connection)
* Documented how to detect a lost connection (codes `2006`/`2013`) and reconnect with `close()` in `docs/config.rst`; the library still does not retry queries by itself (see #118)

#### 4.1.0
* Fixed `Percolate` `CALL PQ` SQL injection: documents and the index name are now escaped through the connection, and each document in a list is quoted on its own (a quote or backslash in a document no longer breaks the query)
* Fixed `Percolate::filter()` silently rewriting filters: comparison operators such as `!=`, `<` and `<=` are now kept (`gid!=1` no longer becomes `gid=1`)
* **Behaviour change:** `Percolate::filter()` now validates against an allowlist instead of deleting characters, and throws `SphinxQLException` for filters containing characters such as `;`, `@`, `\`, `"`, `#`, `:`, `$` or backticks. Callers who escaped `CALL PQ` documents themselves to work around the missing escaping must stop doing so, or the documents will be escaped twice
* `Percolate` now throws `SphinxQLException` when a document cannot be JSON-encoded, instead of sending an empty string
* CI now also runs the full suite against a current Manticore release with Buddy, and the Buddy tests fail when Buddy is present but not detected

#### 4.0.1
* Fixed `MATCH()` combined with `orWhere()`/`orWhereOpen()`: the WHERE clause is now grouped as `MATCH(...) AND ( ... OR ... )`, so OR conditions no longer escape the full-text filter in SELECT, UPDATE and DELETE
* Fixed `ResultSet::current()` and `MultiResultSet::current()` throwing a typed-property error when called twice before `next()`
* Fixed `Helper::callKeywords()` rejecting boolean `$hits` (`true`/`false` compile to `1`/`0` again, as in 3.x)
* Fixed Manticore being detected as `UNKNOWN` (which made `callQSuggest()`/`callAutocomplete()` always throw): detection now recognises Manticore's version format and falls back to `SHOW STATUS LIKE 'version'` on Manticore 3.x-5.x

#### 4.0.0
* Dropped support for PHP 8.1 and lower (minimum PHP is now 8.2)
* Updated CI PHP matrix to 8.2 and 8.3
* Normalized MySQLi driver exception handling for modern PHP `mysqli_sql_exception` behavior
* Hardened runtime validation for `SphinxQL`, `Facet`, `Helper`, and `Percolate` input contracts (fail-fast exceptions for invalid query-shape input)
* Standardized driver exception message prefixes for better diagnostics (`[mysqli][...]`, `[pdo][...]`)
* Expanded helper runtime API coverage (`SHOW WARNINGS`, `SHOW STATUS`, `SHOW INDEX STATUS`, `FLUSH RAMCHUNK`, `FLUSH RTINDEX`, `OPTIMIZE INDEX`, UDF lifecycle checks)
* Added fluent boolean grouping APIs (`orWhere`, `whereOpen/whereClose`, `orHaving`, `havingOpen/havingClose`) and JOIN builders (`join`, `innerJoin`, `leftJoin`, `rightJoin`, `crossJoin`)
* Added `orderByKnn()` and broader helper wrappers for operational and Manticore-oriented commands (`SHOW PROFILE/PLAN/THREADS/VERSION/PLUGINS`, table status/settings/indexes, flush/reload/kill, suggest family)
* Added capability discovery and feature-gating APIs (`Capabilities`, `getCapabilities()`, `supports()`, `requireSupport()`) with `UnsupportedFeatureException` for unsupported command families
* Added `SphinxQL::requireSupport()` passthrough and convenience engine predicates on `Capabilities` (`isManticore`, `isSphinx2`, `isSphinx3`)
* Added helper parity wrappers for `SHOW CHARACTER SET` and `SHOW COLLATION`
* Added `docs/feature-matrix.yml` as a feature-level support map across Sphinx2/Sphinx3/Manticore
* Added capability-aware runtime tests for optional engine features (`supportsCommand`, Buddy-gated checks)
* Added and stabilized Sphinx 3 compatibility coverage while preserving Sphinx 2 and Manticore test behavior
* Added support for optional connection credentials (`username`/`password`) in both PDO and MySQLi drivers (closes #208)
* Added optional-index `update($index = null)` flow for fluent `->update()->into($index)` usage (closes #184)
* Added explicit `update()->compile()/execute()` guard when no target index is set via `into($index)` (prevents invalid `UPDATE` SQL emission)
* Restored `showTables($index = null)` compatibility (`SHOW TABLES` for null/empty, `SHOW TABLES LIKE ...` for non-empty) and removed hardcoded `rt` assumptions from runtime capability probes
* Aligned Buddy capability flags so `callQSuggest()`/`callAutocomplete()` are gated by detected Buddy availability
* Added MVA insert/update array example in README (closes #178)
* Corrected escaping docs to reference connection-level helpers and clarified `quoteIdentifier()` availability (closes #203)
* Added a root `LICENSE` file (closes #171)
* Migrated CI to GitHub Actions-only validation with strict composer metadata checks
* Hardened GitHub Actions reliability with SQL-readiness checks, full-history checkout for changed-line artifacts, and digest-pinned Buddy integration runtime image
* Updated documentation and added a dedicated `MIGRATING-4.0.md` guide

#### 3.0.2
* Dropped support for PHP 7.3 and lower

#### 3.0.1
* Fixed Exception Error for PDO Driver
* Dropped support for PHP 7.0 and lower

#### 3.0.0
* Added support for PHP 8
* Dropped support for PHP 7.0 and lower
* Renamed `Foolz\SphinxQL\Match` to `Foolz\SphinxQL\MatchBuilder` (BREAKING CHANGE)

#### 2.1.0
* Added exception code and previous throwable to errors
* Added `setType` method to `SphinxQL` class
* Added support for `MATCH` to `DELETE` queries
* Updated MySQLi driver to silence internal warnings by default

#### 2.0.0
* Added support for [Manticore](https://manticoresearch.com)
* Added `Percolate` class for `Manticore`
* Added `orPhrase` method to `Match` class
* Added `resetFacets` method to `SphinxQL` class
* Added support for multi-document snippet call
* Fixed `Connection` exception thrown
* Fixed incorrect property accessibility/visibility
* Refactored `ResultSet` and `MultiResultSet` classes to reduce duplicate code
* Removed `Connection` error suppression
* Removed `SphinxQL\Drivers\ResultSetAdapterInterface` constants
* Removed static `SphinxQL::create` method
* Removed deprecated `\Foolz\SphinxQL\Connection`
* Removed support for PHP 5.3 and HHVM
* Updated fetch type for drivers to use `boolean` to return assoc/indexed arrays
* Updated PHPDoc blocks

Note: This release contains **breaking changes** around the instantiation of the `SphinxQL` class with the removal of static methods. Please refer to the README for any API changes.

#### 1.2.0
* Added support for `GROUP N BY`
* Refactored `Connection`, `\Foolz\SphinxQL\Connection` is now deprecated.
* Refactored `ResultSet` and `MultiResultSet` to reduce duplicate code

Note: This release contains **breaking changes** with the introduction of `ResultSet` and `MultiResultSet` changes. Please refer to the README for any API changes.

#### 0.9.7
* Added support for unix sockets
* Added `NOT IN` condition in `WHERE` statements

#### 0.9.6
* Added named integer lists support to `OPTION` with associative array (@alpha0010)
* Deprecated special case `OPTION` for `field_weights` and `index_weights`
* Forced `Connection` to use utf8 charset (@t1gor)

#### 0.9.5
* `Expression` support for `OPTION` value

#### 0.9.4
* Replaced `getConnectionParams()` and `setConnectionParams()` with `getParam()`, `getParams()`, `setParam()` (thanks to @FindTheBest)
* Deprecated `getConnectionParams()` and `setConnectionParams()`
* Added `ConnectionInterface`

#### 0.9.3
* HHVM support
* Added escaping of new MATCH features by lowercasing the search string

#### 0.9.2
* Created `Helper` class to contain non-query-builder query methods, all returning `SphinxQL` objects
* Deprecated all non-query-builder query methods in `SphinxQL` class
* Improved `$sq->enqueue()` in `SphinxQL` class to have a parameter to append any custom `SphinxQL` objects
* Added `$sq->query()` method to `SphinxQL` to allow setting SQL queries without executing them

#### 0.9.1
* Deprecated SphinxQL::forge() with static Connection and implemented SphinxQL::create($conn)
* Added array and * support to MATCH columns (thanks to @FindTheBest)
* Added Expression support to MATCH value

#### 0.9.0
* Refactored to be fully OOP
* Changed code style to be PSR-2 compliant
* Removed all unnecessary `static` keywords
* Removed old bootstrap file for fuelphp

#### 0.8.6
* Added Connection::ping()
* Added Connection::close()
* Fixed uncaught exception thrown by Connection::getConnection()

#### 0.8.5
* Removed Array typehints
* Removed unsupported charset argument

#### 0.8.4
* Fixed composer bootstrap
* Removed `Sphinxql` prefix on Connection and Expression classes

#### 0.8.3
* Added Queue support

#### 0.8.2
* Fixed composer bootstrap

#### 0.8.1
* Improved phpunit tests

#### 0.8.0
* Initial release

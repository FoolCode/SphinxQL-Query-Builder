<?php

namespace Foolz\SphinxQL;

use Foolz\SphinxQL\Drivers\ConnectionInterface;
use Foolz\SphinxQL\Exception\SphinxQLException;

/**
 * Query Builder class for Percolate Queries.
 *
 * ### INSERT ###
 *
 * $query = (new Percolate($conn))
 *    ->insert('full text query terms', noEscape = false)       // Allowed only one insert per query (Symbol @ indicates field in sphinx.conf)
 *                                                                 No escape tag cancels characters shielding (default on)
 *    ->into('pq')                                              // Index for insert
 *    ->tags(['tag1','tag2'])                                   // Adding tags. Can be array ['tag1','tag2'] or string delimited by coma
 *    ->filter('price>3')                                       // Adding filter (Allowed only one)
 *    ->execute();
 *
 *
 * ### CALL PQ ###
 *
 *
 * $query = (new Percolate($conn))
 *    ->callPQ()
 *    ->from('pq')                                              // Index for call pq
 *    ->documents(['multiple documents', 'go this way'])        // see getDocuments function
 *    ->options([                                               // See https://docs.manticoresearch.com/latest/html/searching/percolate_query.html#call-pq
 *          Percolate::OPTION_VERBOSE => 1,
 *          Percolate::OPTION_DOCS_JSON => 1
 *    ])
 *    ->execute();
 *
 *
 */
class Percolate
{

    /**
     * @var ConnectionInterface
     */
    protected ConnectionInterface $connection;

    /**
     * Documents for CALL PQ
     *
     * @var array|string
     */
    protected array|string|null $documents = null;

    /**
     * Index name
     *
     * @var string
     */
    protected ?string $index = null;

    /**
     * Insert query
     *
     * @var string
     */
    protected ?string $query = null;

    /**
     * Options for CALL PQ
     * @var array
     */
    protected array $options = array(self::OPTION_DOCS_JSON => 1);

    /**
     * @var string
     */
    protected string $filters = '';

    /**
     * Query type (call | insert)
     *
     * @var string
     */
    protected string $type = 'call';

    /** INSERT STATEMENT  **/

    protected string $tags = '';

    /**
     * Throw exceptions flag.
     * Activates if option OPTION_DOCS_JSON setted
     *
     * @var int
     */
    protected int $throwExceptions = 0;
    /**
     * @var array
     */
    protected array $escapeChars = array(
        '\\' => '\\\\',
        '-' => '\\-',
        '~' => '\\~',
        '<' => '\\<',
        '"' => '\\"',
        "'" => "\\'",
        '/' => '\\/',
        '!' => '\\!'
    );

    /** @var SphinxQL */
    protected SphinxQL $sphinxQL;

    /**
     * CALL PQ option constants
     */
    const OPTION_DOCS_JSON = 'as docs_json';
    const OPTION_DOCS = 'as docs';
    const OPTION_VERBOSE = 'as verbose';
    const OPTION_QUERY = 'as query';

    /**
     * Characters allowed in a stored query filter (see filter())
     */
    private const FILTER_PATTERN = '/^[A-Za-z0-9_\s.,()\[\]\'=!<>+\-*\/%&|]+$/D';

    /**
     * @param ConnectionInterface $connection
     */
    public function __construct(ConnectionInterface $connection)
    {
        $this->connection = $connection;
        $this->sphinxQL = new SphinxQL($this->connection);

    }


    /**
     * Clear all fields after execute
     */
    private function clear(): void
    {
        $this->documents = null;
        $this->index = null;
        $this->query = null;
        $this->options = array(self::OPTION_DOCS_JSON => 1);
        $this->type = 'call';
        $this->filters = '';
        $this->tags = '';
    }

    /**
     * Analog into function
     * Sets index name for query
     *
     * @param string $index
     *
     * @return $this
     * @throws SphinxQLException
     */
    public function from($index): self
    {
        if (!is_string($index) || trim($index) === '') {
            throw new SphinxQLException('Index can\'t be empty');
        }

        $this->index = trim($index);
        return $this;
    }

    /**
     * Analog from function
     * Sets index name for query
     *
     * @param string $index
     *
     * @return $this
     * @throws SphinxQLException
     */
    public function into($index): self
    {
        if (!is_string($index) || trim($index) === '') {
            throw new SphinxQLException('Index can\'t be empty');
        }
        $this->index = trim($index);
        return $this;
    }

    /**
     * Replacing bad chars
     *
     * @param string $query
     *
     * @return string mixed
     */
    protected function escapeString(string $query): string
    {
        if (!is_string($query)) {
            throw new SphinxQLException('Expected string value.');
        }

        return str_replace(
            array_keys($this->escapeChars),
            array_values($this->escapeChars),
            $query);
    }


    /**
     * @param $query
     * @return mixed
     */
    protected function clearString(string $query): string
    {
        if (!is_string($query)) {
            throw new SphinxQLException('Expected string value.');
        }

        $replaceMap = array_merge($this->escapeChars, ['@' => '']);

        return str_replace(
            array_keys($replaceMap),
            array_fill(0, count($replaceMap), ''),
            $query);
    }

    /**
     * Adding tags for insert query
     *
     * @param array|string $tags
     *
     * @return $this
     */
    public function tags($tags): self
    {
        if (is_array($tags)) {
            if (count($tags) === 0) {
                throw new SphinxQLException('Tags can\'t be empty');
            }
            foreach ($tags as $tag) {
                if (!is_string($tag)) {
                    throw new SphinxQLException('Tags array must contain strings only');
                }
            }
            $tags = array_map([$this, 'escapeString'], $tags);
            $tags = implode(',', $tags);
        } else {
            if (!is_string($tags) || trim($tags) === '') {
                throw new SphinxQLException('Tags can\'t be empty');
            }
            $tags = $this->escapeString($tags);
        }
        $this->tags = $tags;
        return $this;
    }

    /**
     * Add filter for insert query
     *
     * The filter is an attribute expression in WHERE syntax, without MATCH(),
     * for example `price>3 AND gid!=1`. It is validated against a character
     * allowlist rather than modified, so comparison operators such as `!=`,
     * `<` and `<=` are kept as written. The value is escaped as an SQL string
     * literal when the INSERT is compiled.
     *
     * @param string $filter
     * @return $this
     *
     * @throws SphinxQLException
     */
    public function filter($filter): self
    {
        if (!is_string($filter) || trim($filter) === '') {
            throw new SphinxQLException('Filter can\'t be empty');
        }
        if (preg_match(self::FILTER_PATTERN, $filter) !== 1) {
            throw new SphinxQLException(
                'Filter contains invalid characters. Allowed are letters, digits, whitespace, '
                . 'underscore, single quotes and . , ( ) [ ] = ! < > + - * / % & |'
            );
        }
        $this->filters = $filter;
        return $this;
    }

    /**
     * Add insert query
     *
     * @param string $query
     * @param bool $noEscape
     *
     * @return $this
     * @throws SphinxQLException
     */
    public function insert($query, $noEscape = false): self
    {
        $this->clear();

        if (!is_string($query) || trim($query) === '') {
            throw new SphinxQLException('Query can\'t be empty');
        }
        if (!$noEscape) {
            $query = $this->escapeString($query);
        }
        $this->query = $query;
        $this->type = 'insert';

        return $this;
    }

    /**
     * Generate array for insert, from setted class parameters
     *
     * @return array
     */
    private function generateInsert(): array
    {
        $insertArray = ['query' => $this->query];

        if (!empty($this->tags)) {
            $insertArray['tags'] = $this->tags;
        }

        if (!empty($this->filters)) {
            $insertArray['filters'] = $this->filters;
        }

        return $insertArray;
    }

    /**
     * Executs query and clear class parameters
     *
     * @return Drivers\ResultSetInterface
     * @throws Exception\ConnectionException
     * @throws Exception\DatabaseException
     * @throws SphinxQLException
     */
    public function execute(): \Foolz\SphinxQL\Drivers\ResultSetInterface
    {

        if ($this->type == 'insert') {
            return $this->sphinxQL
                ->insert()
                ->into($this->index)
                ->set($this->generateInsert())
                ->execute();
        }

        if ($this->index === null) {
            throw new SphinxQLException('Index can\'t be empty');
        }

        return $this->sphinxQL
            ->query('CALL PQ (' .
                $this->quoteString($this->index) . ', ' . $this->getDocuments() . ' ' . $this->getOptions() . ')')
            ->execute();
    }

    /**
     * Set one option for CALL PQ
     *
     * @param string $key
     * @param int $value
     *
     * @return $this
     * @throws SphinxQLException
     */
    private function setOption(string $key, int|string|bool $value): self
    {
        $value = intval($value);
        if (!in_array($key, [
            self::OPTION_DOCS_JSON,
            self::OPTION_DOCS,
            self::OPTION_VERBOSE,
            self::OPTION_QUERY
        ])) {
            throw new SphinxQLException('Unknown option');
        }

        if ($value != 0 && $value != 1) {
            throw new SphinxQLException('Option value can be only 1 or 0');
        }

        if ($key == self::OPTION_DOCS_JSON) {
            $this->throwExceptions = 1;
        }

        $this->options[$key] = $value;
        return $this;
    }

    /**
     * Set document parameter for CALL PQ
     *
     * @param array|string $documents
     * @return $this
     * @throws SphinxQLException
     */
    public function documents($documents): self
    {
        if (empty($documents)) {
            throw new SphinxQLException('Document can\'t be empty');
        }
        if (!is_string($documents) && !is_array($documents)) {
            throw new SphinxQLException('Documents must be string or array');
        }
        if (is_string($documents) && trim($documents) === '') {
            throw new SphinxQLException('Document can\'t be empty');
        }
        if (is_array($documents) && count($documents) === 0) {
            throw new SphinxQLException('Document can\'t be empty');
        }
        $this->documents = $documents;

        return $this;
    }

    /**
     * Set options for CALL PQ
     *
     * @param array $options
     * @return $this
     * @throws SphinxQLException
     */
    public function options(array $options): self
    {
        foreach ($options as $option => $value) {
            $this->setOption($option, $value);
        }
        return $this;
    }


    /**
     * Get and prepare options for CALL PQ
     *
     * @return string string
     */
    protected function getOptions(): string
    {
        $options = '';
        if (!empty($this->options)) {
            foreach ($this->options as $option => $value) {
                $options .= ', ' . $value . ' ' . $option;
            }
        }

        return $options;
    }

    /**
     * Check is array associative
     * @param array $arr
     * @return bool
     */
    private function isAssocArray(array $arr): bool
    {
        if (array() === $arr) {
            return false;
        }
        return array_keys($arr) !== range(0, count($arr) - 1);
    }

    /**
     * Get documents for CALL PQ. If option setted JSON - returns json_encoded
     *
     * Now selection of supported types work automatically. You don't need set
     * OPTION_DOCS_JSON to 1 or 0. But if you will set this option,
     * automatically enables exceptions on unsupported types
     *
     *
     * 1) If expect json = 0:
     *      a) doc can be 'catch me'
     *      b) doc can be multiple ['catch me if can','catch me']
     *
     * 2) If expect json = 1:
     *      a) doc can be jsonOBJECT {"subject": "document about orange"}
     *      b) docs can be jsonARRAY of jsonOBJECTS [{"subject": "document about orange"}, {"doc": "document about orange"}]
     *      c) docs can be phpArray of jsonObjects ['{"subject": "document about orange"}', '{"doc": "document about orange"}']
     *      d) doc can be associate array ['subject'=>'document about orange']
     *      e) docs can be array of associate arrays [['subject'=>'document about orange'], ['doc'=>'document about orange']]
     *
     *
     *
     *
     * @return string
     * @throws SphinxQLException
     */
    protected function getDocuments(): string
    {
        if (!empty($this->documents)) {

            if ($this->throwExceptions) {

                if ($this->options[self::OPTION_DOCS_JSON]) {

                    if (!is_array($this->documents)) {
                        $json = $this->prepareFromJson($this->documents);
                        if (!$json) {
                            throw new SphinxQLException('Documents must be in json format');
                        }
                    } else {
                        if (!$this->isAssocArray($this->documents) && !is_array($this->documents[0])) {
                            throw new SphinxQLException('Documents array must be associate');
                        }
                    }
                }
            }

            if (is_array($this->documents)) {
                if (!array_key_exists(0, $this->documents)) {
                    if ($this->isAssocArray($this->documents)) {
                        $this->options[self::OPTION_DOCS_JSON] = 1;
                        return $this->quoteString($this->encodeJson($this->documents));
                    }
                    throw new SphinxQLException('Documents array must be associate');
                }

                // If input is phpArray with json like
                // ->documents(['{"body": "body of doc 1", "title": "title of doc 1"}',
                //             '{"subject": "subject of doc 3"}'])
                //
                // Checking first symbol of first array value. If [ or { - call checkJson

                if (!empty($this->documents[0]) && !is_array($this->documents[0]) &&
                    ($this->documents[0][0] == '[' || $this->documents[0][0] == '{')) {

                    $json = $this->prepareFromJson($this->documents);
                    if ($json) {
                        $this->options[self::OPTION_DOCS_JSON] = 1;
                        return $json;
                    }

                } else {
                    if (!$this->isAssocArray($this->documents)) {

                        // if incoming single array like ['catch me if can', 'catch me']

                        if (is_string($this->documents[0])) {
                            $this->options[self::OPTION_DOCS_JSON] = 0;
                            $quoted = [];
                            foreach ($this->documents as $document) {
                                if (!is_scalar($document)) {
                                    throw new SphinxQLException('Documents array must contain strings only');
                                }
                                $quoted[] = $this->quoteString((string) $document);
                            }
                            return '(' . implode(', ', $quoted) . ')';
                        }

                        // if doc is array of associate arrays [['foo'=>'bar'], ['foo1'=>'bar1']]
                        if (!empty($this->documents[0]) && $this->isAssocArray($this->documents[0])) {
                            $this->options[self::OPTION_DOCS_JSON] = 1;
                            return $this->convertArrayForQuery($this->documents);
                        }

                    } else {
                        if ($this->isAssocArray($this->documents)) {
                            // Id doc is associate array ['foo'=>'bar']
                            $this->options[self::OPTION_DOCS_JSON] = 1;
                            return $this->quoteString($this->encodeJson($this->documents));
                        }
                    }
                }

            } else {
                if (is_string($this->documents)) {

                    $json = $this->prepareFromJson($this->documents);
                    if ($json) {
                        $this->options[self::OPTION_DOCS_JSON] = 1;
                        return $json;
                    }

                    $this->options[self::OPTION_DOCS_JSON] = 0;
                    return $this->quoteString($this->documents);
                }
            }
        }
        throw new SphinxQLException('Documents can\'t be empty');
    }


    /**
     * Set type
     *
     * @return $this
     */
    public function callPQ(): self
    {
        $this->clear();
        $this->type = 'call';
        return $this;
    }


    /**
     * Prepares documents for insert in valid format.
     * $data can be jsonArray of jsonObjects,
     * phpArray of jsonObjects, valid json or string
     *
     * @param string|array $data
     *
     * @return bool|string
     */
    private function prepareFromJson(array|string $data): string|false
    {
        if (is_array($data)) {
            if (is_array($data[0])) {
                return false;
            }
            $return = [];
            foreach ($data as $item) {
                $return[] = $this->prepareFromJson($item);
            }

            return '(' . implode(', ', $return) . ')';
        }
        $array = json_decode($data, true);

        if (json_last_error() == JSON_ERROR_NONE) { // if json
            if ( ! empty($array[0])) { // If docs is jsonARRAY of jsonOBJECTS
                return $this->convertArrayForQuery($array);
            }

            // If docs is jsonOBJECT
            return $this->quoteString($data);
        }

        return false;
    }


    /**
     * Converts array of associate arrays to valid for query statement
     * ('jsonOBJECT1', 'jsonOBJECT2' ...)
     *
     *
     * @param array $array
     * @return string
     */
    private function convertArrayForQuery(array $array): string
    {
        $documents = [];
        foreach ($array as $document) {
            $documents[] = $this->quoteString($this->encodeJson($document));
        }

        return '(' . implode(', ', $documents) . ')';
    }


    /**
     * Escapes a value through the connection and wraps it in single quotes,
     * making it a safe SQL string literal
     *
     * @param string $string
     * @return string
     * @throws Exception\ConnectionException
     * @throws Exception\DatabaseException
     */
    private function quoteString(string $string): string
    {
        return $this->connection->escape($string);
    }

    /**
     * JSON-encodes a document
     *
     * @param mixed $document
     * @return string
     * @throws SphinxQLException
     */
    private function encodeJson(mixed $document): string
    {
        $json = json_encode($document);
        if ($json === false) {
            throw new SphinxQLException('Document can\'t be encoded as JSON: ' . json_last_error_msg());
        }

        return $json;
    }


    /**
     * Get last compiled query
     *
     * @return string
     */
    public function getLastQuery(): ?string
    {
        return $this->sphinxQL->getCompiled();
    }
}

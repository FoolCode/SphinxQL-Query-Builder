<?php

namespace Foolz\SphinxQL;

use Foolz\SphinxQL\Exception\SphinxQLException;

/**
 * Tokenizes and parses end-user search box queries into valid Sphinx/Manticore extended MATCH() expressions.
 *
 * @phpstan-type TokenShape array{
 *     type: string,
 *     raw?: string,
 *     prefix?: string|null,
 *     core?: string,
 *     field_start?: bool,
 *     exact?: bool,
 *     field_end?: bool,
 *     text?: string,
 *     proximity?: int|null,
 *     quorum?: string|null
 * }
 */
class MatchParser
{
    public const NONE = 0;
    public const PHRASES = 1 << 0;
    public const OR = 1 << 1;
    public const NEGATION = 1 << 2;
    public const GROUPING = 1 << 3;
    public const PREFIX = 1 << 4;
    public const INFIX = 1 << 5;
    public const WILDCARDS = self::PREFIX | self::INFIX;
    public const EXACT = 1 << 6;
    public const POSITION = 1 << 7;
    public const MODIFIERS = self::EXACT | self::POSITION;
    public const PROXIMITY = 1 << 8;
    public const QUORUM = 1 << 9;
    public const WORD_OPERATORS = 1 << 10;
    public const NOT_ONLY = 1 << 11;

    public const BASIC = self::PHRASES | self::OR | self::NEGATION;
    public const DEFAULT = self::PHRASES | self::OR | self::NEGATION | self::GROUPING | self::WORD_OPERATORS;
    public const EXTENDED = self::DEFAULT | self::WILDCARDS | self::MODIFIERS | self::PROXIMITY | self::QUORUM;

    private const TOK_WORD = 'WORD';
    private const TOK_PHRASE = 'PHRASE';
    private const TOK_LPAREN = 'LPAREN';
    private const TOK_RPAREN = 'RPAREN';
    private const TOK_OR = 'OR';
    private const TOK_AND = 'AND';
    private const TOK_NOT = 'NOT';
    private const TOK_KW_OR = 'KW_OR';
    private const TOK_KW_AND = 'KW_AND';
    private const TOK_KW_NOT = 'KW_NOT';

    /**
     * Reserved uppercase Sphinx/Manticore extended query operators.
     *
     * @var array<int,string>
     */
    private const RESERVED_OPERATORS = array(
        'MAYBE',
        'NEAR',
        'SENTENCE',
        'PARAGRAPH',
        'ZONE',
        'ZONESPAN',
    );

    private int $flags;

    private string $defaultOperator = 'AND';

    /**
     * @var array<int,string>
     */
    private array $orTokens = array('|');

    /**
     * @var array<int,string>
     */
    private array $andTokens = array();

    /**
     * @var array<int,string>
     */
    private array $notPrefixes = array('-');

    /**
     * @var array<int,string>
     */
    private array $orKeywords = array('OR');

    /**
     * @var array<int,string>
     */
    private array $andKeywords = array('AND');

    /**
     * @var array<int,string>
     */
    private array $notKeywords = array('NOT');

    private bool $caseSensitiveKeywords = true;

    private bool $lowercase = true;

    private int $maxLength = 16384;

    private int $maxTokens = 256;

    private int $maxNestingDepth = 32;

    /**
     * @var array<string,string>
     */
    private array $escapeChars = array(
        '\\' => '\\\\',
        '('  => '\(',
        ')'  => '\)',
        '|'  => '\|',
        '-'  => '\-',
        '!'  => '\!',
        '@'  => '\@',
        '~'  => '\~',
        '"'  => '\"',
        '&'  => '\&',
        '/'  => '\/',
        '^'  => '\^',
        '$'  => '\$',
        '='  => '\=',
        '<'  => '\<',
    );

    public function __construct(int $flags = self::DEFAULT)
    {
        $this->flags = $flags;
    }

    public static function create(int $flags = self::DEFAULT): self
    {
        return new self($flags);
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setFlags(int $flags): self
    {
        $this->flags = $flags;

        return $this;
    }

    public function enable(int $flags): self
    {
        $this->flags |= $flags;

        return $this;
    }

    public function disable(int $flags): self
    {
        $this->flags &= ~$flags;

        return $this;
    }

    public function hasFlag(int $flag): bool
    {
        return ($this->flags & $flag) === $flag;
    }

    /**
     * Sets how space-separated positive terms are combined ('AND' or 'OR').
     *
     * @throws SphinxQLException
     */
    public function setDefaultOperator(string $operator): self
    {
        $normalized = strtoupper(trim($operator));
        if ($normalized !== 'AND' && $normalized !== 'OR') {
            throw new SphinxQLException("setDefaultOperator() expects 'AND' or 'OR'.");
        }

        $this->defaultOperator = $normalized;

        return $this;
    }

    public function getDefaultOperator(): string
    {
        return $this->defaultOperator;
    }

    /**
     * Sets symbol tokens recognized as alternation when MatchParser::OR is enabled (default: ['|']).
     *
     * @param array<int,string> $tokens
     *
     * @throws SphinxQLException
     */
    public function setOrTokens(array $tokens): self
    {
        $this->validateOperatorSymbols($tokens, 'setOrTokens');
        $this->orTokens = $this->normalizeSymbolList($tokens);

        return $this;
    }

    /**
     * Sets symbol tokens recognized as explicit conjunction (default: []).
     *
     * @param array<int,string> $tokens
     *
     * @throws SphinxQLException
     */
    public function setAndTokens(array $tokens): self
    {
        $this->validateOperatorSymbols($tokens, 'setAndTokens');
        $this->andTokens = $this->normalizeSymbolList($tokens);

        return $this;
    }

    /**
     * Sets prefix symbols recognized as negation when MatchParser::NEGATION is enabled (default: ['-']).
     *
     * @param array<int,string> $prefixes
     *
     * @throws SphinxQLException
     */
    public function setNotPrefixes(array $prefixes): self
    {
        $this->validateOperatorSymbols($prefixes, 'setNotPrefixes');
        $this->notPrefixes = $this->normalizeSymbolList($prefixes);

        return $this;
    }

    /**
     * Sets word operators recognized as alternation when MatchParser::WORD_OPERATORS and MatchParser::OR are enabled.
     *
     * @param array<int,string> $keywords
     */
    public function setOrKeywords(array $keywords): self
    {
        $this->orKeywords = $this->normalizeKeywordList($keywords);

        return $this;
    }

    /**
     * Sets word operators recognized as conjunction when MatchParser::WORD_OPERATORS is enabled.
     *
     * @param array<int,string> $keywords
     */
    public function setAndKeywords(array $keywords): self
    {
        $this->andKeywords = $this->normalizeKeywordList($keywords);

        return $this;
    }

    /**
     * Sets word operators recognized as negation when MatchParser::WORD_OPERATORS and MatchParser::NEGATION are enabled.
     *
     * @param array<int,string> $keywords
     */
    public function setNotKeywords(array $keywords): self
    {
        $this->notKeywords = $this->normalizeKeywordList($keywords);

        return $this;
    }

    /**
     * Controls whether word operators (OR, AND, NOT) must match case-sensitively (default: true).
     */
    public function setCaseSensitiveKeywords(bool $caseSensitive): self
    {
        $this->caseSensitiveKeywords = $caseSensitive;

        return $this;
    }

    /**
     * Controls whether terms and phrases are lowercased with UTF-8 case folding (default: true).
     */
    public function setLowercase(bool $lowercase): self
    {
        $this->lowercase = $lowercase;

        return $this;
    }

    /**
     * Sets the special characters to escape inside literal terms and phrases.
     * Whenever at least one character is configured for backslash-escaping, `\` itself is also escaped.
     *
     * @param array<int,string> $chars
     */
    public function setEscapeChars(array $chars): self
    {
        $this->escapeChars = array();

        return $this->addEscapeChars($chars);
    }

    /**
     * Adds extra characters to escape inside literal terms and phrases without removing existing escape rules.
     *
     * @param array<int,string> $chars
     */
    public function addEscapeChars(array $chars): self
    {
        foreach ($chars as $char) {
            if ($char !== '') {
                $this->escapeChars[$char] = '\\'.$char;
            }
        }
        if ($this->escapeChars !== array() && !isset($this->escapeChars['\\'])) {
            $this->escapeChars['\\'] = '\\\\';
        }

        return $this;
    }

    /**
     * Sets the maximum input byte length accepted before UTF-8-safe truncation (0 disables the limit).
     *
     * @throws SphinxQLException
     */
    public function setMaxLength(int $bytes): self
    {
        if ($bytes < 0) {
            throw new SphinxQLException('setMaxLength() expects a non-negative integer.');
        }

        $this->maxLength = $bytes;

        return $this;
    }

    public function getMaxLength(): int
    {
        return $this->maxLength;
    }

    /**
     * Sets the maximum number of search term/phrase tokens parsed from a query (0 disables the limit).
     *
     * @throws SphinxQLException
     */
    public function setMaxTokens(int $maxTokens): self
    {
        if ($maxTokens < 0) {
            throw new SphinxQLException('setMaxTokens() expects a non-negative integer.');
        }

        $this->maxTokens = $maxTokens;

        return $this;
    }

    public function getMaxTokens(): int
    {
        return $this->maxTokens;
    }

    /**
     * Sets the maximum parenthesis grouping depth; deeper parentheses are escaped as literals (0 disables grouping).
     *
     * @throws SphinxQLException
     */
    public function setMaxNestingDepth(int $depth): self
    {
        if ($depth < 0) {
            throw new SphinxQLException('setMaxNestingDepth() expects a non-negative integer.');
        }

        $this->maxNestingDepth = $depth;

        return $this;
    }

    public function getMaxNestingDepth(): int
    {
        return $this->maxNestingDepth;
    }

    /**
     * Parses an end-user search string and wraps the compiled expression in an Expression object.
     * When the input contains no searchable terms, returns `Expression('""')` so it remains valid inside
     * field-limited `SphinxQL::match()` and `MatchBuilder::match()` clauses.
     */
    public function parse(string|Expression|null $query, ?bool $allowNotOnly = null): Expression
    {
        if ($query instanceof Expression) {
            return $query;
        }

        $compiled = $this->compile($query, $allowNotOnly);

        return new Expression($compiled !== '' ? $compiled : '""');
    }

    /**
     * Compiles an end-user search string into a valid Sphinx/Manticore extended MATCH() query string.
     */
    public function compile(string|Expression|null $query, ?bool $allowNotOnly = null): string
    {
        if ($query === null) {
            return '';
        }

        if ($query instanceof Expression) {
            return $query->value();
        }

        $ast = $this->buildNormalizedAst($query);
        if ($ast === null) {
            return '';
        }

        $effectiveNotOnly = $allowNotOnly ?? $this->hasFlag(self::NOT_ONLY);
        if ($ast['type'] === 'not' && !$effectiveNotOnly) {
            $ast = $this->degradeNotNode($ast);
        }

        return $this->serializeAst($ast);
    }

    /**
     * Tells whether the query contains at least one positive (non-negated) search term.
     */
    public function hasPositiveTerms(string|Expression|null $query): bool
    {
        if ($query === null) {
            return false;
        }

        if ($query instanceof Expression) {
            return preg_match('/[\p{L}\p{N}]/u', $query->value()) === 1;
        }

        $ast = $this->buildNormalizedAst($query);
        if ($ast === null || $ast['type'] === 'not') {
            return false;
        }

        return $this->astHasSearchTerm($ast);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function buildNormalizedAst(string $input): ?array
    {
        $clean = $this->scrubUtf8($input);
        if ($clean === '') {
            return null;
        }

        $tokens = $this->tokenize($clean);
        $tokens = $this->resolveKeywordOperators($tokens);
        $tokens = $this->enforceMaxTerms($tokens);
        if ($tokens === array()) {
            return null;
        }

        $index = 0;
        $ast = $this->parseExpression($tokens, $index);
        if ($ast === null) {
            return null;
        }

        return $this->normalizeAst($ast);
    }

    private function scrubUtf8(string $input): string
    {
        if (strpos($input, "\x00") !== false) {
            $input = str_replace("\x00", '', $input);
        }

        if (preg_match('//u', $input) !== 1) {
            $input = mb_scrub($input, 'UTF-8');
        }

        if ($this->maxLength > 0 && strlen($input) > $this->maxLength) {
            $input = mb_strcut($input, 0, $this->maxLength, 'UTF-8');
        }

        return $input;
    }

    /**
     * @param array<int,string> $symbols
     *
     * @throws SphinxQLException
     */
    private function validateOperatorSymbols(array $symbols, string $method): void
    {
        foreach ($symbols as $symbol) {
            $trimmed = trim($symbol);
            if ($trimmed !== '' && strpbrk($trimmed, '()"') !== false) {
                throw new SphinxQLException($method.'() symbols cannot contain "(", ")", or "\"". ');
            }
        }
    }

    /**
     * @param array<int,string> $symbols
     *
     * @return array<int,string>
     */
    private function normalizeSymbolList(array $symbols): array
    {
        $filtered = array();
        foreach ($symbols as $symbol) {
            $trimmed = trim($symbol);
            if ($trimmed !== '' && !in_array($trimmed, $filtered, true)) {
                $filtered[] = $trimmed;
            }
        }

        usort($filtered, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });

        return $filtered;
    }

    /**
     * @param array<int,string> $keywords
     *
     * @return array<int,string>
     */
    private function normalizeKeywordList(array $keywords): array
    {
        $filtered = array();
        foreach ($keywords as $keyword) {
            $trimmed = trim($keyword);
            if ($trimmed !== '' && !in_array($trimmed, $filtered, true)) {
                $filtered[] = $trimmed;
            }
        }

        return $filtered;
    }

    /**
     * Pre-scans the input to locate balanced grouping parentheses at valid token boundaries,
     * capped at `$this->maxNestingDepth` in O(n) time.
     *
     * @param array<int,string> $binarySymbols
     *
     * @return array<int,bool> Byte offsets of matched '(' and ')' characters
     */
    private function findMatchedParentheses(string $input, array $binarySymbols, int|false $lastQuotePos): array
    {
        if (!$this->hasFlag(self::GROUPING) || $this->maxNestingDepth === 0) {
            return array();
        }

        $len = strlen($input);
        $phrasesEnabled = $this->hasFlag(self::PHRASES);
        $candidatePairs = array();
        /** @var array<int,int> $stack */
        $stack = array();
        $i = 0;

        while ($i < $len) {
            $ch = $input[$i];

            if ($phrasesEnabled && $ch === '"') {
                [, $i] = $this->readQuotedSegment($input, $i, $lastQuotePos);
                continue;
            }

            if ($ch === '(') {
                $stack[] = $i;
            } elseif ($ch === ')' && $stack !== array()) {
                $openPos = array_pop($stack);
                $candidatePairs[$openPos] = $i;
            }

            $i++;
        }

        if ($candidatePairs === array()) {
            return array();
        }

        ksort($candidatePairs);
        $matched = array();
        /** @var array<int,int> $activeCloses */
        $activeCloses = array();

        foreach ($candidatePairs as $openPos => $closePos) {
            while ($activeCloses !== array() && end($activeCloses) < $openPos) {
                array_pop($activeCloses);
            }

            if (count($activeCloses) >= $this->maxNestingDepth) {
                continue;
            }

            if ($this->isValidOpenParenBoundary($input, $openPos, $matched, $binarySymbols)
                && $this->isValidCloseParenBoundary($input, $closePos, $matched, $binarySymbols)
            ) {
                $matched[$openPos] = true;
                $matched[$closePos] = true;
                $activeCloses[] = $closePos;
            }
        }

        return $matched;
    }

    /**
     * @param array<int,bool>   $matched
     * @param array<int,string> $binarySymbols
     */
    private function isValidOpenParenBoundary(string $input, int $openPos, array $matched, array $binarySymbols): bool
    {
        if ($openPos === 0) {
            return true;
        }

        if ($this->isWhitespaceBefore($input, $openPos) || isset($matched[$openPos - 1])) {
            return true;
        }

        if ($this->endsWithAnyOperatorAt($input, $openPos, $binarySymbols)) {
            return true;
        }

        if ($this->hasFlag(self::NEGATION)) {
            foreach ($this->notPrefixes as $prefix) {
                $pLen = strlen($prefix);
                if ($openPos >= $pLen && substr_compare($input, $prefix, $openPos - $pLen, $pLen) === 0) {
                    $beforePrefix = $openPos - $pLen;
                    if ($beforePrefix === 0
                        || $this->isWhitespaceBefore($input, $beforePrefix)
                        || isset($matched[$beforePrefix - 1])
                        || $this->endsWithAnyOperatorAt($input, $beforePrefix, $binarySymbols)
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<int,bool>   $matched
     * @param array<int,string> $binarySymbols
     */
    private function isValidCloseParenBoundary(string $input, int $closePos, array $matched, array $binarySymbols): bool
    {
        $nextPos = $closePos + 1;
        if ($nextPos >= strlen($input)) {
            return true;
        }

        if ($this->isWhitespaceAt($input, $nextPos) || isset($matched[$nextPos])) {
            return true;
        }

        if ($this->matchAnyAt($input, $nextPos, $binarySymbols) !== null) {
            return true;
        }

        return false;
    }

    /**
     * Reads a quoted phrase starting at `$openQuotePos`, returning `[unquotedContent, offsetAfterClose]`.
     *
     * @return array{string,int}
     */
    private function readQuotedSegment(string $input, int $openQuotePos, int|false $lastQuotePos): array
    {
        $len = strlen($input);
        $i = $openQuotePos + 1;
        $rawContent = '';

        while ($i < $len) {
            $ch = $input[$i];
            if ($ch === '\\' && $i + 1 < $len && ($input[$i + 1] === '"' || $input[$i + 1] === '\\')) {
                if ($input[$i + 1] === '"') {
                    // Only treat \" as an escaped quote inside the phrase if another closing " exists later.
                    if ($lastQuotePos !== false && $lastQuotePos >= $i + 2) {
                        $rawContent .= '"';
                        $i += 2;
                        continue;
                    }
                } else {
                    $rawContent .= '\\';
                    $i += 2;
                    continue;
                }
            }

            if ($ch === '"') {
                return array($rawContent, $i + 1);
            }

            $rawContent .= $ch;
            $i++;
        }

        return array($rawContent, $len);
    }

    /**
     * @return array<int,string>
     */
    private function activeBinarySymbolTokens(): array
    {
        $tokens = $this->andTokens;
        if ($this->hasFlag(self::OR)) {
            $tokens = array_merge($tokens, $this->orTokens);
        }

        return $this->normalizeSymbolList($tokens);
    }

    /**
     * @param array<int,string> $candidates
     */
    private function matchAnyAt(string $input, int $pos, array $candidates): ?string
    {
        $len = strlen($input);
        foreach ($candidates as $candidate) {
            $cLen = strlen($candidate);
            if ($pos + $cLen <= $len && substr_compare($input, $candidate, $pos, $cLen) === 0) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<int,string> $candidates
     */
    private function endsWithAnyOperatorAt(string $input, int $endPos, array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            $cLen = strlen($candidate);
            if ($endPos >= $cLen && substr_compare($input, $candidate, $endPos - $cLen, $cLen) === 0) {
                return true;
            }
        }

        return false;
    }

    private function isAsciiWhitespace(string $ch): bool
    {
        return $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\v" || $ch === "\f";
    }

    /**
     * Skips ASCII and Unicode whitespace starting at $pos.
     */
    private function skipWhitespace(string $input, int $pos): int
    {
        $len = strlen($input);
        while ($pos < $len && $this->isAsciiWhitespace($input[$pos])) {
            $pos++;
        }

        if ($pos < $len && ord($input[$pos]) >= 0x80 && preg_match('/\G\s+/u', $input, $m, 0, $pos) === 1) {
            $pos += strlen($m[0]);
            while ($pos < $len && $this->isAsciiWhitespace($input[$pos])) {
                $pos++;
            }
        }

        return $pos;
    }

    private function isWhitespaceAt(string $input, int $pos): bool
    {
        if ($pos >= strlen($input)) {
            return false;
        }

        if ($this->isAsciiWhitespace($input[$pos])) {
            return true;
        }

        return ord($input[$pos]) >= 0x80 && preg_match('/\G\s/u', $input, $m, 0, $pos) === 1;
    }

    private function isWhitespaceBefore(string $input, int $pos): bool
    {
        if ($pos <= 0) {
            return false;
        }

        $prev = $input[$pos - 1];
        if ($this->isAsciiWhitespace($prev)) {
            return true;
        }

        if (ord($prev) < 0x80) {
            return false;
        }

        $charStart = $pos - 1;
        while ($charStart > 0 && (ord($input[$charStart]) & 0xC0) === 0x80) {
            $charStart--;
        }
        $codepoint = substr($input, $charStart, $pos - $charStart);

        return preg_match('/^\s$/u', $codepoint) === 1;
    }

    /**
     * @return array<int,TokenShape>
     */
    private function tokenize(string $input): array
    {
        $len = strlen($input);
        $binarySymbols = $this->activeBinarySymbolTokens();
        $phrasesEnabled = $this->hasFlag(self::PHRASES);
        $lastQuotePos = $phrasesEnabled ? strrpos($input, '"') : false;
        $matchedParens = $this->findMatchedParentheses($input, $binarySymbols, $lastQuotePos);
        $orEnabled = $this->hasFlag(self::OR);
        $negationEnabled = $this->hasFlag(self::NEGATION);
        $exactEnabled = $this->hasFlag(self::EXACT);
        $wordOperatorsEnabled = $this->hasFlag(self::WORD_OPERATORS);
        $maxTokens = $this->maxTokens;
        $maxRawTokens = $maxTokens > 0 ? $maxTokens * 8 : 0;

        $tokens = array();
        $termCount = 0;
        $pos = 0;
        $justEmittedPrefixNot = false;

        while ($pos < $len) {
            if ($maxTokens > 0 && ($termCount >= $maxTokens || count($tokens) >= $maxRawTokens)) {
                break;
            }

            if (!$justEmittedPrefixNot) {
                $pos = $this->skipWhitespace($input, $pos);
                if ($pos >= $len) {
                    break;
                }
            }

            if (isset($matchedParens[$pos])) {
                $tokens[] = array(
                    'type' => $input[$pos] === '(' ? self::TOK_LPAREN : self::TOK_RPAREN,
                );
                $pos++;
                $justEmittedPrefixNot = false;
                continue;
            }

            if (!$justEmittedPrefixNot) {
                if ($orEnabled) {
                    $orSym = $this->matchAnyAt($input, $pos, $this->orTokens);
                    if ($orSym !== null) {
                        $tokens[] = array('type' => self::TOK_OR);
                        $pos += strlen($orSym);
                        continue;
                    }
                }

                $andSym = $this->matchAnyAt($input, $pos, $this->andTokens);
                if ($andSym !== null) {
                    $tokens[] = array('type' => self::TOK_AND);
                    $pos += strlen($andSym);
                    continue;
                }

                if ($negationEnabled) {
                    $notSym = $this->matchPrefixNegationAt($input, $pos, $matchedParens, $binarySymbols);
                    if ($notSym !== null) {
                        $tokens[] = array(
                            'type' => self::TOK_NOT,
                            'prefix' => $notSym,
                        );
                        $pos += strlen($notSym);
                        $justEmittedPrefixNot = true;
                        continue;
                    }
                }
            }

            // Exact phrase modifier: ="exact phrase"
            if ($phrasesEnabled && $exactEnabled && $pos + 1 < $len && $input[$pos] === '=' && $input[$pos + 1] === '"') {
                $pos++;
                $phraseToken = $this->consumePhraseToken($input, $pos, true, $matchedParens, $binarySymbols, $lastQuotePos);
                if ($phraseToken !== null) {
                    $tokens[] = $phraseToken;
                    $termCount++;
                }
                $justEmittedPrefixNot = false;
                continue;
            }

            if ($phrasesEnabled && $input[$pos] === '"') {
                $phraseToken = $this->consumePhraseToken($input, $pos, false, $matchedParens, $binarySymbols, $lastQuotePos);
                if ($phraseToken !== null) {
                    $tokens[] = $phraseToken;
                    $termCount++;
                }
                $justEmittedPrefixNot = false;
                continue;
            }

            // Consume a word token up to the next delimiter
            $wordStart = $pos;
            while ($pos < $len) {
                if ($this->isWhitespaceAt($input, $pos)) {
                    break;
                }
                if (isset($matchedParens[$pos])) {
                    break;
                }
                if ($phrasesEnabled && $input[$pos] === '"') {
                    break;
                }
                if ($orEnabled && $this->matchAnyAt($input, $pos, $this->orTokens) !== null) {
                    break;
                }
                if ($this->matchAnyAt($input, $pos, $this->andTokens) !== null) {
                    break;
                }
                $pos++;
            }

            $rawWord = substr($input, $wordStart, $pos - $wordStart);
            if ($rawWord === '') {
                $justEmittedPrefixNot = false;
                continue;
            }

            if ($wordOperatorsEnabled && !$justEmittedPrefixNot) {
                $kwType = $this->classifyWordOperator($rawWord);
                if ($kwType !== null) {
                    $tokens[] = array(
                        'type' => $kwType,
                        'raw' => $rawWord,
                    );
                    $justEmittedPrefixNot = false;
                    continue;
                }
            }

            $wordToken = $this->buildWordToken($rawWord);
            if ($wordToken !== null) {
                $tokens[] = $wordToken;
                $termCount++;
            } elseif ($justEmittedPrefixNot && $tokens !== array()) {
                // Prefix negation before a stripped termless token (e.g. `-*`): drop the dangling prefix negation.
                $lastIdx = count($tokens) - 1;
                if ($tokens[$lastIdx]['type'] === self::TOK_NOT && isset($tokens[$lastIdx]['prefix'])) {
                    array_pop($tokens);
                }
            }

            $justEmittedPrefixNot = false;
        }

        return $tokens;
    }

    /**
     * Checks whether a configured negation prefix applies at $pos (start of token, not repeated like `--`,
     * and immediately followed by an actual operand character).
     *
     * @param array<int,bool>   $matchedParens
     * @param array<int,string> $binarySymbols
     */
    private function matchPrefixNegationAt(string $input, int $pos, array $matchedParens, array $binarySymbols): ?string
    {
        $len = strlen($input);

        foreach ($this->notPrefixes as $prefix) {
            $pLen = strlen($prefix);
            if ($pos + $pLen >= $len) {
                continue;
            }
            if (substr_compare($input, $prefix, $pos, $pLen) !== 0) {
                continue;
            }

            $afterPos = $pos + $pLen;

            // Repeated prefix like `--help` or `!!` is treated as literal text, not double negation.
            if ($afterPos + $pLen <= $len && substr_compare($input, $prefix, $afterPos, $pLen) === 0) {
                continue;
            }

            if ($this->isWhitespaceAt($input, $afterPos)) {
                continue;
            }

            if (isset($matchedParens[$afterPos]) && $input[$afterPos] === ')') {
                continue;
            }

            if ($this->matchAnyAt($input, $afterPos, $binarySymbols) !== null) {
                continue;
            }

            return $prefix;
        }

        return null;
    }

    /**
     * @param array<int,bool>   $matchedParens
     * @param array<int,string> $binarySymbols
     *
     * @return TokenShape|null
     */
    private function consumePhraseToken(
        string $input,
        int &$pos,
        bool $exact,
        array $matchedParens,
        array $binarySymbols,
        int|false $lastQuotePos
    ): ?array {
        [$rawContent, $pos] = $this->readQuotedSegment($input, $pos, $lastQuotePos);

        $hasSearchTerm = preg_match('/[\p{L}\p{N}]/u', $rawContent) === 1;
        $proximity = null;
        $quorum = null;

        if ($hasSearchTerm && $pos < strlen($input)) {
            $proximity = $this->tryConsumeProximity($input, $pos, $matchedParens, $binarySymbols);
            if ($proximity === null) {
                $quorum = $this->tryConsumeQuorum($input, $pos, $matchedParens, $binarySymbols);
            }
        }

        // Empty or termless quotes (e.g. `""` or `"   "`) are dropped so they do not bloat multi-term queries;
        // if the entire query ends up empty, compileMatch() handles termless field queries safely.
        if (!$hasSearchTerm) {
            return null;
        }

        $processed = $this->applyPhraseWildcards($rawContent);
        if ($this->lowercase) {
            $processed = mb_strtolower($processed, 'utf8');
        }
        $escaped = $this->escapeLiteral($processed);

        // Exact modifier cannot be combined with proximity or quorum in Sphinx/Manticore.
        $applyExact = $exact && $proximity === null && $quorum === null;

        return array(
            'type' => self::TOK_PHRASE,
            'text' => $escaped,
            'exact' => $applyExact,
            'proximity' => $proximity,
            'quorum' => $quorum,
        );
    }

    /**
     * @param array<int,bool>   $matchedParens
     * @param array<int,string> $binarySymbols
     */
    private function tryConsumeProximity(string $input, int &$pos, array $matchedParens, array $binarySymbols): ?int
    {
        if (!$this->hasFlag(self::PROXIMITY)
            || $input[$pos] !== '~'
            || preg_match('/\G~(\d+)/u', $input, $m, 0, $pos) !== 1
        ) {
            return null;
        }

        $afterMod = $pos + strlen($m[0]);
        if (!$this->isModifierEndBoundary($input, $afterMod, $matchedParens, $binarySymbols)) {
            return null;
        }

        $trimmedDigits = ltrim($m[1], '0');
        if ($trimmedDigits === '' || strlen($trimmedDigits) > 6) {
            return null;
        }

        $dist = (int) $trimmedDigits;
        if ($dist < 1 || $dist > 100000) {
            return null;
        }

        $pos = $afterMod;

        return $dist;
    }

    /**
     * @param array<int,bool>   $matchedParens
     * @param array<int,string> $binarySymbols
     */
    private function tryConsumeQuorum(string $input, int &$pos, array $matchedParens, array $binarySymbols): ?string
    {
        if (!$this->hasFlag(self::QUORUM)
            || $input[$pos] !== '/'
            || preg_match('/\G\/(\d+(?:\.\d+)?)/u', $input, $m, 0, $pos) !== 1
        ) {
            return null;
        }

        $afterMod = $pos + strlen($m[0]);
        if (!$this->isModifierEndBoundary($input, $afterMod, $matchedParens, $binarySymbols)) {
            return null;
        }

        $rawThreshold = $m[1];
        if (strpos($rawThreshold, '.') !== false) {
            $parts = explode('.', $rawThreshold, 2);
            if (strlen(ltrim($parts[0], '0')) > 1) {
                return null;
            }

            $floatVal = (float) $rawThreshold;
            // Sphinx and Manticore quantize quorum floats below ~0.01 to 0.000000 and reject them.
            if ($floatVal < 0.01 || $floatVal > 1.0) {
                return null;
            }

            $formatted = rtrim(sprintf('%.4F', $floatVal), '0');
            if (substr($formatted, -1) === '.') {
                $formatted .= '0';
            }

            $pos = $afterMod;

            return $formatted;
        }

        $trimmedDigits = ltrim($rawThreshold, '0');
        if ($trimmedDigits === '' || strlen($trimmedDigits) > 3) {
            return null;
        }

        $intVal = (int) $trimmedDigits;
        if ($intVal < 1 || $intVal > 255) {
            return null;
        }

        $pos = $afterMod;

        return (string) $intVal;
    }

    /**
     * @param array<int,bool>   $matchedParens
     * @param array<int,string> $binarySymbols
     */
    private function isModifierEndBoundary(string $input, int $pos, array $matchedParens, array $binarySymbols): bool
    {
        if ($pos >= strlen($input)) {
            return true;
        }

        if ($this->isWhitespaceAt($input, $pos) || isset($matchedParens[$pos])) {
            return true;
        }

        if ($this->hasFlag(self::PHRASES) && $input[$pos] === '"') {
            return true;
        }

        if ($this->matchAnyAt($input, $pos, $binarySymbols) !== null) {
            return true;
        }

        return false;
    }

    private function classifyWordOperator(string $rawWord): ?string
    {
        if ($this->hasFlag(self::OR) && $this->matchesKeywordList($rawWord, $this->orKeywords)) {
            return self::TOK_KW_OR;
        }

        if ($this->matchesKeywordList($rawWord, $this->andKeywords)) {
            return self::TOK_KW_AND;
        }

        if ($this->hasFlag(self::NEGATION) && $this->matchesKeywordList($rawWord, $this->notKeywords)) {
            return self::TOK_KW_NOT;
        }

        return null;
    }

    /**
     * @param array<int,string> $keywords
     */
    private function matchesKeywordList(string $word, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if ($this->caseSensitiveKeywords) {
                if ($word === $keyword) {
                    return true;
                }
            } elseif (mb_strtolower($word, 'utf8') === mb_strtolower($keyword, 'utf8')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves context-sensitive word operators (`OR`, `AND`, `NOT`): a word operator that lacks a required
     * operand (such as `"Portland OR"` or standalone `"OR"` / `"NOT"`) falls back to a normal search word.
     *
     * @param array<int,TokenShape> $tokens
     *
     * @return array<int,TokenShape>
     */
    private function resolveKeywordOperators(array $tokens): array
    {
        $count = count($tokens);
        if ($count === 0) {
            return array();
        }

        // First pass (right-to-left): a KW_NOT must be followed by something that can start an operand.
        $nextType = '';
        $hadUnset = false;
        for ($i = $count - 1; $i >= 0; $i--) {
            if ($tokens[$i]['type'] !== self::TOK_KW_NOT) {
                $nextType = $tokens[$i]['type'];
                continue;
            }

            $canStartOperand = in_array($nextType, array(
                self::TOK_WORD,
                self::TOK_PHRASE,
                self::TOK_LPAREN,
                self::TOK_NOT,
                self::TOK_KW_NOT,
            ), true);

            if ($canStartOperand) {
                $tokens[$i] = array('type' => self::TOK_NOT, 'prefix' => null);
                $nextType = self::TOK_NOT;
            } else {
                $fallback = $this->buildWordToken($tokens[$i]['raw'] ?? '');
                if ($fallback !== null) {
                    $tokens[$i] = $fallback;
                    $nextType = $fallback['type'];
                } else {
                    unset($tokens[$i]);
                    $hadUnset = true;
                }
            }
        }

        if ($hadUnset) {
            $tokens = array_values($tokens);
        }

        // Precompute in O(n) whether each token is followed (past any chained KW_OR / KW_AND) by an operand start.
        $count = count($tokens);
        if ($count === 0) {
            return array();
        }

        $hasRightOperandAt = array_fill(0, $count, false);
        $seenRightOperand = false;
        for ($i = $count - 1; $i >= 0; $i--) {
            $hasRightOperandAt[$i] = $seenRightOperand;
            $lookType = $tokens[$i]['type'];
            if ($lookType === self::TOK_KW_OR || $lookType === self::TOK_KW_AND) {
                continue;
            }
            $seenRightOperand = in_array($lookType, array(
                self::TOK_WORD,
                self::TOK_PHRASE,
                self::TOK_LPAREN,
                self::TOK_NOT,
            ), true);
        }

        // Second pass (left-to-right, O(n)): KW_OR / KW_AND acts as an operator only when bounded on both sides.
        $hasLeftOperand = false;
        for ($i = 0; $i < $count; $i++) {
            $type = $tokens[$i]['type'];

            if ($type === self::TOK_LPAREN || $type === self::TOK_OR || $type === self::TOK_AND) {
                $hasLeftOperand = false;
                continue;
            }

            if ($type === self::TOK_WORD || $type === self::TOK_PHRASE || $type === self::TOK_RPAREN) {
                $hasLeftOperand = true;
                continue;
            }

            if ($type !== self::TOK_KW_OR && $type !== self::TOK_KW_AND) {
                continue;
            }

            if ($hasLeftOperand && $hasRightOperandAt[$i]) {
                $tokens[$i] = array(
                    'type' => $type === self::TOK_KW_OR ? self::TOK_OR : self::TOK_AND,
                );
            } else {
                $fallback = $this->buildWordToken($tokens[$i]['raw'] ?? '');
                if ($fallback !== null) {
                    $tokens[$i] = $fallback;
                    $hasLeftOperand = true;
                } else {
                    $hasLeftOperand = false;
                }
            }
        }

        return array_values($tokens);
    }

    /**
     * Enforces `$this->maxTokens` after keyword-operator fallback resolution so inputs like `OR OR OR ...`
     * cannot exceed the configured term limit when fallback keywords convert to words.
     *
     * @param array<int,TokenShape> $tokens
     *
     * @return array<int,TokenShape>
     */
    private function enforceMaxTerms(array $tokens): array
    {
        if ($this->maxTokens <= 0 || $tokens === array()) {
            return $tokens;
        }

        $result = array();
        $seenTerms = 0;
        foreach ($tokens as $token) {
            $type = $token['type'];
            if ($type === self::TOK_WORD || $type === self::TOK_PHRASE) {
                if ($seenTerms >= $this->maxTokens) {
                    break;
                }
                $seenTerms++;
            } elseif ($seenTerms >= $this->maxTokens) {
                break;
            }
            $result[] = $token;
        }

        return $result;
    }

    /**
     * @return TokenShape|null
     */
    private function buildWordToken(string $rawWord): ?array
    {
        $positionEnabled = $this->hasFlag(self::POSITION);
        $exactEnabled = $this->hasFlag(self::EXACT);

        $core = $rawWord;
        $fieldStart = false;
        $exact = false;
        $fieldEnd = false;

        // Extract leading ^ and = modifiers only if a real alphanumeric term remains.
        if ($positionEnabled || $exactEnabled) {
            $cursor = 0;
            $cLen = strlen($core);
            $candStart = false;
            $candExact = false;

            while ($cursor < $cLen) {
                if ($positionEnabled && !$candStart && $core[$cursor] === '^') {
                    $candStart = true;
                    $cursor++;
                } elseif ($exactEnabled && !$candExact && $core[$cursor] === '=') {
                    $candExact = true;
                    $cursor++;
                } else {
                    break;
                }
            }

            if ($cursor > 0) {
                $rest = substr($core, $cursor);
                if (preg_match('/[\p{L}\p{N}]/u', $rest) === 1) {
                    $core = $rest;
                    $fieldStart = $candStart;
                    $exact = $candExact;
                }
            }
        }

        if ($positionEnabled && strlen($core) > 1 && substr($core, -1) === '$') {
            $rest = substr($core, 0, -1);
            if (preg_match('/[\p{L}\p{N}]/u', $rest) === 1) {
                $core = $rest;
                $fieldEnd = true;
            }
        }

        if (preg_match('/[\p{L}\p{N}]/u', $core) !== 1) {
            // Token has no letters or digits (e.g. `*`, `---`, `###`), so it cannot form a searchable keyword
            // and unquoted punctuation/wildcards like `*` or `?` trigger syntax errors in Sphinx 2.
            return null;
        }

        $core = $this->applyWordWildcards($core);
        if ($this->lowercase) {
            $core = mb_strtolower($core, 'utf8');
        }

        $isReservedKeyword = !$this->lowercase && in_array(strtoupper($core), self::RESERVED_OPERATORS, true);
        if ($isReservedKeyword && ($fieldStart || $exact || $fieldEnd)) {
            // Sphinx/Manticore lex exact uppercase MAYBE/SENTENCE/PARAGRAPH even after `^` or before `$`;
            // lowercasing neutralizes the reserved operator token while keeping the modifier intact.
            $core = strtolower($core);
            $isReservedKeyword = false;
        }
        $escapedCore = $this->escapeLiteral($core);

        if ($isReservedKeyword) {
            return array(
                'type' => self::TOK_PHRASE,
                'text' => $escapedCore,
                'exact' => false,
                'proximity' => null,
                'quorum' => null,
            );
        }

        return array(
            'type' => self::TOK_WORD,
            'core' => $escapedCore,
            'field_start' => $fieldStart,
            'exact' => $exact,
            'field_end' => $fieldEnd,
        );
    }

    private function applyWordWildcards(string $core): string
    {
        if ($this->hasFlag(self::INFIX)) {
            return (string) preg_replace('/\*+/u', '*', $core);
        }

        if ($this->hasFlag(self::PREFIX)) {
            $hasTrailingStar = substr($core, -1) === '*';
            $stripped = str_replace(array('*', '?', '%'), '', $core);

            return $hasTrailingStar && $stripped !== '' ? $stripped.'*' : $stripped;
        }

        return str_replace(array('*', '?', '%'), '', $core);
    }

    private function applyPhraseWildcards(string $content): string
    {
        if ($this->hasFlag(self::INFIX)) {
            return (string) preg_replace('/\*+/u', '*', $content);
        }

        if ($this->hasFlag(self::PREFIX)) {
            $withoutInfix = str_replace(array('?', '%'), '', $content);

            return (string) preg_replace_callback('/\S+/u', static function (array $m): string {
                $token = $m[0];
                $hasTrailingStar = substr($token, -1) === '*' && preg_match('/[\p{L}\p{N}]/u', $token) === 1;
                $clean = str_replace('*', '', $token);

                return $hasTrailingStar ? $clean.'*' : $clean;
            }, $withoutInfix);
        }

        return str_replace(array('*', '?', '%'), '', $content);
    }

    private function escapeLiteral(string $value): string
    {
        if ($this->escapeChars === array()) {
            return $value;
        }

        return strtr($value, $this->escapeChars);
    }

    /**
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parseExpression(array $tokens, int &$index): ?array
    {
        if ($this->defaultOperator === 'OR') {
            return $this->parseDefaultOrExpression($tokens, $index);
        }

        return $this->parseAndExpression($tokens, $index);
    }

    /**
     * Default 'AND' mode: implicit space & explicit AND have lower precedence than OR (`|`), matching
     * both Sphinx/Manticore native extended query precedence and Google-style web search boxes.
     *
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parseAndExpression(array $tokens, int &$index): ?array
    {
        $count = count($tokens);
        $children = array();

        while ($index < $count) {
            $type = $tokens[$index]['type'];

            if ($type === self::TOK_RPAREN) {
                break;
            }

            if ($type === self::TOK_AND || $type === self::TOK_OR) {
                // Skip leading or redundant binary operators.
                $index++;
                continue;
            }

            $branch = $this->parseOrExpression($tokens, $index);
            if ($branch !== null) {
                $children[] = $branch;
            }
        }

        if ($children === array()) {
            return null;
        }

        if (count($children) === 1) {
            return $children[0];
        }

        return array(
            'type' => 'and',
            'children' => $children,
        );
    }

    /**
     * Optional 'OR' default mode ("match any word"): space-separated positive terms combine with OR,
     * explicit AND binds tighter, and negated terms (`-foo`) still exclude across the clause via AND.
     *
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parseDefaultOrExpression(array $tokens, int &$index): ?array
    {
        $count = count($tokens);
        $positiveBranches = array();
        $negativeBranches = array();

        while ($index < $count) {
            $type = $tokens[$index]['type'];

            if ($type === self::TOK_RPAREN) {
                break;
            }

            if ($type === self::TOK_OR || $type === self::TOK_AND) {
                $index++;
                continue;
            }

            $item = $this->parseExplicitAndInOrMode($tokens, $index);
            if ($item === null) {
                continue;
            }

            if ($item['type'] === 'not') {
                $negativeBranches[] = $item;
            } else {
                $positiveBranches[] = $item;
            }
        }

        $combinedPositive = null;
        if (count($positiveBranches) === 1) {
            $combinedPositive = $positiveBranches[0];
        } elseif (count($positiveBranches) > 1) {
            $combinedPositive = array(
                'type' => 'or',
                'children' => $positiveBranches,
            );
        }

        if ($negativeBranches === array()) {
            return $combinedPositive;
        }

        $all = $combinedPositive !== null
            ? array_merge(array($combinedPositive), $negativeBranches)
            : $negativeBranches;

        if (count($all) === 1) {
            return $all[0];
        }

        return array(
            'type' => 'and',
            'children' => $all,
        );
    }

    /**
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parseExplicitAndInOrMode(array $tokens, int &$index): ?array
    {
        $left = $this->parseUnaryExpression($tokens, $index);
        if ($left === null) {
            return null;
        }

        $children = array($left);
        $count = count($tokens);

        while ($index < $count && $tokens[$index]['type'] === self::TOK_AND) {
            while ($index < $count && $tokens[$index]['type'] === self::TOK_AND) {
                $index++;
            }

            if ($index >= $count || $tokens[$index]['type'] === self::TOK_RPAREN || $tokens[$index]['type'] === self::TOK_OR) {
                break;
            }

            $right = $this->parseUnaryExpression($tokens, $index);
            if ($right !== null) {
                $children[] = $right;
            }
        }

        if (count($children) === 1) {
            return $children[0];
        }

        return array(
            'type' => 'and',
            'children' => $children,
        );
    }

    /**
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parseOrExpression(array $tokens, int &$index): ?array
    {
        $left = $this->parseUnaryExpression($tokens, $index);
        if ($left === null) {
            return null;
        }

        $children = array($left);
        $count = count($tokens);

        while ($index < $count && $tokens[$index]['type'] === self::TOK_OR) {
            while ($index < $count && $tokens[$index]['type'] === self::TOK_OR) {
                $index++;
            }

            // Skip stray AND right after OR (e.g. `a | AND b`).
            while ($index < $count && $tokens[$index]['type'] === self::TOK_AND) {
                $index++;
            }

            if ($index >= $count || $tokens[$index]['type'] === self::TOK_RPAREN) {
                break;
            }

            $right = $this->parseUnaryExpression($tokens, $index);
            if ($right !== null) {
                $children[] = $right;
            }
        }

        if (count($children) === 1) {
            return $children[0];
        }

        return array(
            'type' => 'or',
            'children' => $children,
        );
    }

    /**
     * Parses unary negation iteratively so arbitrarily long chains of `NOT NOT ...` use O(1) call-stack depth.
     *
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parseUnaryExpression(array $tokens, int &$index): ?array
    {
        $count = count($tokens);
        if ($index >= $count) {
            return null;
        }

        /** @var array<int,string|null> $notPrefixes */
        $notPrefixes = array();
        while ($index < $count && $tokens[$index]['type'] === self::TOK_NOT) {
            $notPrefixes[] = $tokens[$index]['prefix'] ?? null;
            $index++;
        }

        $operand = $this->parsePrimaryExpression($tokens, $index);
        if ($operand === null) {
            return null;
        }

        if (count($notPrefixes) % 2 === 1) {
            return array(
                'type' => 'not',
                'prefix' => $notPrefixes[0],
                'child' => $operand,
            );
        }

        return $operand;
    }

    /**
     * @param array<int,TokenShape> $tokens
     *
     * @return array<string,mixed>|null
     */
    private function parsePrimaryExpression(array $tokens, int &$index): ?array
    {
        $count = count($tokens);
        if ($index >= $count) {
            return null;
        }

        $token = $tokens[$index];
        $type = $token['type'];

        if ($type === self::TOK_LPAREN) {
            $index++;
            $inner = $this->parseExpression($tokens, $index);
            if ($index < $count && $tokens[$index]['type'] === self::TOK_RPAREN) {
                $index++;
            }

            return $inner;
        }

        if ($type === self::TOK_WORD) {
            $index++;

            return array(
                'type' => 'word',
                'core' => $token['core'] ?? '',
                'field_start' => $token['field_start'] ?? false,
                'exact' => $token['exact'] ?? false,
                'field_end' => $token['field_end'] ?? false,
            );
        }

        if ($type === self::TOK_PHRASE) {
            $index++;

            return array(
                'type' => 'phrase',
                'text' => $token['text'] ?? '',
                'exact' => $token['exact'] ?? false,
                'proximity' => $token['proximity'] ?? null,
                'quorum' => $token['quorum'] ?? null,
            );
        }

        $index++;

        return null;
    }

    /**
     * Enforces Sphinx and Manticore AST computability rules:
     *  - Double negations `Not(Not(X))` unwrap to `X`.
     *  - An `And` node with only `Not` children collapses to `Not(Or(...))` (avoiding "node consists of NOT operators only").
     *  - An `Or` node where all children are `Not` factors to `Not(Or(...))`.
     *  - An `Or` node with mixed positive and `Not` children degrades its `Not` children (since Sphinx/Manticore forbid NOT inside OR).
     *
     * @param array<string,mixed> $node
     *
     * @return array<string,mixed>
     */
    private function normalizeAst(array $node): array
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';

        if ($type === 'word' || $type === 'phrase') {
            return $node;
        }

        if ($type === 'not') {
            /** @var array<string,mixed> $rawChild */
            $rawChild = $node['child'];
            $child = $this->normalizeAst($rawChild);
            if ($child['type'] === 'not') {
                /** @var array<string,mixed> $unwrapped */
                $unwrapped = $child['child'];

                return $unwrapped;
            }

            return array(
                'type' => 'not',
                'prefix' => $node['prefix'],
                'child' => $child,
            );
        }

        /** @var array<int,array<string,mixed>> $rawChildren */
        $rawChildren = $node['children'];
        $children = array();
        foreach ($rawChildren as $rawChild) {
            $normalizedChild = $this->normalizeAst($rawChild);
            if ($normalizedChild['type'] === $type) {
                /** @var array<int,array<string,mixed>> $nested */
                $nested = $normalizedChild['children'];
                foreach ($nested as $nestedChild) {
                    $children[] = $nestedChild;
                }
            } else {
                $children[] = $normalizedChild;
            }
        }

        if (count($children) === 1) {
            return $children[0];
        }

        $allNot = true;
        $anyNot = false;
        foreach ($children as $child) {
            if ($child['type'] === 'not') {
                $anyNot = true;
            } else {
                $allNot = false;
            }
        }

        if ($type === 'and') {
            if ($allNot) {
                return $this->factorAllNotToOr($children, 'and');
            }

            return array(
                'type' => 'and',
                'children' => $children,
            );
        }

        // $type === 'or'
        if ($allNot) {
            return $this->factorAllNotToOr($children, 'or');
        }

        if ($anyNot) {
            $degraded = array();
            foreach ($children as $child) {
                $degraded[] = $child['type'] === 'not' ? $this->degradeNotNode($child) : $child;
            }

            return array(
                'type' => 'or',
                'children' => $degraded,
            );
        }

        return array(
            'type' => 'or',
            'children' => $children,
        );
    }

    /**
     * Combines `[Not(A), Not(B), ...]` into `Not(Or(A, B, ...))`, preserving original per-branch prefixes
     * in case the resulting `Not` node must later be degraded to literal terms.
     *
     * @param array<int,array<string,mixed>> $notNodes
     *
     * @return array<string,mixed>
     */
    private function factorAllNotToOr(array $notNodes, string $originalOp): array
    {
        $inner = array();
        foreach ($notNodes as $notNode) {
            /** @var array<string,mixed> $child */
            $child = $notNode['child'];
            if ($child['type'] === 'or') {
                /** @var array<int,array<string,mixed>> $orItems */
                $orItems = $child['children'];
                foreach ($orItems as $orItem) {
                    $inner[] = $orItem;
                }
            } else {
                $inner[] = $child;
            }
        }

        return array(
            'type' => 'not',
            'prefix' => null,
            'original_nots' => $notNodes,
            'original_op' => $originalOp,
            'child' => count($inner) === 1
                ? $inner[0]
                : array(
                    'type' => 'or',
                    'children' => $inner,
                ),
        );
    }

    /**
     * Converts a disallowed `Not` node into a positive node by restoring any symbol prefix (such as `-`)
     * as an escaped literal character on a word, or unwrapping keyword/grouped negations.
     *
     * @param array<string,mixed> $notNode
     *
     * @return array<string,mixed>
     */
    private function degradeNotNode(array $notNode): array
    {
        if (isset($notNode['original_nots']) && is_array($notNode['original_nots'])) {
            $degradedBranches = array();
            /** @var array<int,array<string,mixed>> $originals */
            $originals = $notNode['original_nots'];
            foreach ($originals as $orig) {
                $degradedBranches[] = $this->degradeNotNode($orig);
            }

            $joinOp = isset($notNode['original_op']) && $notNode['original_op'] === 'and' ? 'and' : 'or';

            return count($degradedBranches) === 1
                ? $degradedBranches[0]
                : array(
                    'type' => $joinOp,
                    'children' => $degradedBranches,
                );
        }

        /** @var array<string,mixed> $child */
        $child = $notNode['child'];
        $prefix = is_string($notNode['prefix'] ?? null) ? $notNode['prefix'] : null;

        if ($prefix !== null && $child['type'] === 'word') {
            $prefixFormatted = $this->lowercase ? mb_strtolower($prefix, 'utf8') : $prefix;
            $escapedPrefix = $this->escapeLiteral($prefixFormatted);
            $childCore = is_string($child['core'] ?? null) ? $child['core'] : '';

            return array(
                'type' => 'word',
                'core' => $escapedPrefix.$childCore,
                'field_start' => $child['field_start'],
                'exact' => $child['exact'],
                'field_end' => $child['field_end'],
            );
        }

        return $child;
    }

    /**
     * @param array<string,mixed> $node
     */
    private function astHasSearchTerm(array $node): bool
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        if ($type === 'word' || $type === 'phrase') {
            return true;
        }

        if ($type === 'not') {
            return false;
        }

        /** @var array<int,array<string,mixed>> $children */
        $children = $node['children'];
        foreach ($children as $child) {
            if ($this->astHasSearchTerm($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $node
     */
    private function serializeAst(array $node): string
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';

        if ($type === 'word') {
            $out = '';
            if (!empty($node['field_start'])) {
                $out .= '^';
            }
            if (!empty($node['exact'])) {
                $out .= '=';
            }
            $out .= is_string($node['core'] ?? null) ? $node['core'] : '';
            if (!empty($node['field_end'])) {
                $out .= '$';
            }

            return $out;
        }

        if ($type === 'phrase') {
            $text = is_string($node['text'] ?? null) ? $node['text'] : '';
            $out = (!empty($node['exact']) ? '=' : '').'"'.$text.'"';
            if (is_int($node['proximity'] ?? null)) {
                $out .= '~'.(string) $node['proximity'];
            } elseif (is_string($node['quorum'] ?? null)) {
                $out .= '/'.$node['quorum'];
            }

            return $out;
        }

        if ($type === 'not') {
            /** @var array<string,mixed> $child */
            $child = $node['child'];
            $inner = $this->serializeAst($child);
            if ($child['type'] === 'and' || $child['type'] === 'or' || $this->isCompoundWordNode($child)) {
                return '-('.$inner.')';
            }

            return '-'.$inner;
        }

        if ($type === 'or') {
            /** @var array<int,array<string,mixed>> $children */
            $children = $node['children'];
            $parts = array();
            foreach ($children as $child) {
                $serialized = $this->serializeAst($child);
                // Because `|` binds tighter than implicit AND in Sphinx/Manticore—and default `charset_table`
                // splits hyphenated/punctuated tokens like `abg\-94643` into implicit-AND subtokens—wrap
                // multi-term AND branches and compound words in parentheses.
                $needsParens = $child['type'] === 'and' || $this->isCompoundWordNode($child);
                $parts[] = $needsParens ? '('.$serialized.')' : $serialized;
            }

            return implode(' | ', $parts);
        }

        // $type === 'and'
        /** @var array<int,array<string,mixed>> $children */
        $children = $node['children'];
        $parts = array();
        foreach ($children as $child) {
            $parts[] = $this->serializeAst($child);
        }

        return implode(' ', $parts);
    }

    /**
     * Tells whether a word node contains internal non-alphanumeric separators (such as `#abg\-94643` or `spider\-man`)
     * that Sphinx/Manticore split into multiple implicit-AND tokens when the separator is not in `charset_table`.
     *
     * @param array<string,mixed> $node
     */
    private function isCompoundWordNode(array $node): bool
    {
        if (($node['type'] ?? null) !== 'word') {
            return false;
        }

        $core = is_string($node['core'] ?? null) ? $node['core'] : '';

        return preg_match('/[\p{L}\p{N}_][^\p{L}\p{N}_*?%]+[\p{L}\p{N}_]/u', $core) === 1;
    }
}

MatchParser
===========

``MatchParser`` tokenizes and parses untrusted end-user search box queries into valid Sphinx/Manticore extended ``MATCH()`` expressions. It replaces the deprecated ``halfEscapeMatch()`` / ``$half = true`` mode with a real lexer and AST normalizer, plus bitmask flags and syntax hooks so you choose which search features end users may use.

Quick Start
-----------

Pass feature flags or a configured ``MatchParser`` instance as the third argument to ``SphinxQL::match()``:

.. code-block:: php

    <?php

    use Foolz\SphinxQL\MatchParser;
    use Foolz\SphinxQL\SphinxQL;

    // Default web search preset: phrases, OR (`|` and `OR`), negation (`-` and `NOT`), `AND`, and `(...)` grouping
    $rows = (new SphinxQL($conn))
        ->select()
        ->from('rt')
        ->match(['title', 'content'], $userQuery, MatchParser::DEFAULT)
        ->execute()
        ->getStored();

    // Custom feature selection (e.g. add trailing `word*` prefix wildcards)
    $rows = (new SphinxQL($conn))
        ->select()
        ->from('rt')
        ->match('title', $userQuery, MatchParser::DEFAULT | MatchParser::PREFIX)
        ->execute()
        ->getStored();

You can also compile strings directly or produce an ``Expression`` for ``MatchBuilder``:

.. code-block:: php

    <?php

    use Foolz\SphinxQL\MatchBuilder;
    use Foolz\SphinxQL\MatchParser;

    $parser = MatchParser::create(MatchParser::DEFAULT | MatchParser::PREFIX);

    $compiled = $parser->compile('#abg-94643|#abg-86685');
    // (#abg\-94643) | (#abg\-86685)

    $match = (new MatchBuilder($sq))
        ->field('title')
        ->match($parser->parse('alpha* NOT soup'));

Feature Flags and Presets
-------------------------

Individual flags (combine with ``|``):

- ``MatchParser::NONE`` — Escape all operators; treat input as plain words.
- ``MatchParser::PHRASES`` — Double-quoted phrases ``"exact phrase"`` (auto-closes unmatched quotes and escapes inner operators).
- ``MatchParser::OR`` — Alternation via ``|`` (and ``OR`` when ``WORD_OPERATORS`` is enabled).
- ``MatchParser::NEGATION`` — Exclusion via leading ``-term`` / ``-"phrase"`` / ``-(group)`` (and ``NOT`` when ``WORD_OPERATORS`` is enabled).
- ``MatchParser::GROUPING`` — Balanced parentheses ``(a b) | (c d)`` at token boundaries; unmatched or mid-word parentheses like ``:)`` or ``item(s)`` are escaped safely.
- ``MatchParser::PREFIX`` — Trailing prefix wildcard ``word*`` on alphanumeric terms.
- ``MatchParser::INFIX`` — Leading/inner ``*``, ``?``, and ``%`` wildcards (``MatchParser::WILDCARDS`` enables ``PREFIX | INFIX``). When wildcards are disabled, ``*``, ``?``, and ``%`` are stripped so indexes with ``min_infix_len`` do not run unintended wildcard expansions (e.g. ``password?`` matches ``password``).
- ``MatchParser::EXACT`` — Exact word/phrase form modifier ``=word``, ``="exact phrase"``.
- ``MatchParser::POSITION`` — Field-start and field-end modifiers ``^word``, ``word$`` (``MatchParser::MODIFIERS`` enables ``EXACT | POSITION``).
- ``MatchParser::PROXIMITY`` — Phrase proximity ``"hello world"~5`` (validates distance ``>= 1``).
- ``MatchParser::QUORUM`` — Phrase quorum ``"a b c"/2`` or ``"a b c"/0.5`` (validates integer ``>= 1`` or float ``(0.0, 1.0]``).
- ``MatchParser::WORD_OPERATORS`` — Web-style boolean keywords ``OR``, ``AND``, ``NOT`` (uppercase case-sensitive by default; context-aware so ``Portland OR`` without a right operand searches ``portland or``).
- ``MatchParser::NOT_ONLY`` — Allow standalone negative-only output (such as ``-spoiler``). When used inside ``SphinxQL::match()``, negative-only clauses are also automatically allowed whenever another ``match()`` clause provides positive terms or ``->option('not_terms_only_allowed', 1)`` is set on Manticore.

Presets:

- ``MatchParser::BASIC`` — ``PHRASES | OR | NEGATION``
- ``MatchParser::DEFAULT`` — ``PHRASES | OR | NEGATION | GROUPING | WORD_OPERATORS``
- ``MatchParser::EXTENDED`` — ``DEFAULT | WILDCARDS | MODIFIERS | PROXIMITY | QUORUM``

Customizing User-Facing Syntax
------------------------------

End-user search syntax does not need to mirror Sphinx's internal operators 1:1:

.. code-block:: php

    <?php

    use Foolz\SphinxQL\MatchParser;

    $parser = MatchParser::create(MatchParser::DEFAULT)
        ->setDefaultOperator('OR')              // Space-separated words match ANY word (`red | shoes`), while `-blue` still excludes
        ->setCaseSensitiveKeywords(false)       // Allow lowercase `or`, `and`, `not`
        ->setOrTokens(['|', '||'])
        ->setAndTokens(['&&', '+'])
        ->setNotPrefixes(['-', '!'])
        ->setOrKeywords(['OR', 'ODER'])
        ->setAndKeywords(['AND', 'UND'])
        ->setNotKeywords(['NOT', 'NICHT']);

    $rows = (new SphinxQL($conn))
        ->select()
        ->from('rt')
        ->match('content', $userQuery, $parser)
        ->execute()
        ->getStored();

Input and Complexity Limits
---------------------------

``MatchParser`` enforces linear-time ``O(n)`` parsing and built-in bounds against oversized or deeply nested untrusted queries (pass ``0`` to disable a byte/token limit, or ``0`` to ``setMaxNestingDepth()`` to disable grouping):

- ``setMaxLength(int $bytes)`` — Maximum UTF-8 byte length before character-safe truncation (default: ``16384``).
- ``setMaxTokens(int $maxTokens)`` — Maximum number of search term/phrase tokens parsed (default: ``256``).
- ``setMaxNestingDepth(int $depth)`` — Maximum parenthesis grouping depth; deeper parentheses are escaped as literals (default: ``32``).

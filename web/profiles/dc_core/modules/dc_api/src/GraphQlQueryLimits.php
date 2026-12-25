<?php

namespace Drupal\dc_api;

/**
 * Cheap, linear-time limits on the shape of a GraphQL request.
 *
 * Webonyx/graphql-php 14.x (all drupal/graphql 4.x can use) has open
 * advisories where a small crafted query costs quadratic or exponential time,
 * or overflows the stack, in the parser, validator or executor. This looks at
 * the raw text first, so such a query never reaches the library.
 *
 * Do NOT "simplify" this into the server's own query_depth/query_complexity
 * settings: they run inside the validator, and turning them on exposes the
 * advisory about nested fragment spreads in QueryDepth and QueryComplexity.
 *
 * One object covers one HTTP request: the queries in a batch share the limits.
 */
final class GraphQlQueryLimits {

  /**
   * Default limits.
   *
   * They leave at least three times what the largest generated
   * decoupled-client query on a live site needed (2026-12: 77 KB, 11,900
   * tokens, 10 levels, 8,400 fields). Measure real sites before lowering any.
   *
   * - strings: bytes inside string literals; long values belong in variables.
   * - roots: fields selected directly on Query or Mutation.
   * - aliases: on a list, each one repeats its field for every item.
   * - pairs: fields with the same response key at the same place, which the
   *   validator compares two by two.
   * - conflicts: pairs that ask for different things. Each becomes an error
   *   object before the validator can stop.
   */
  public const DEFAULTS = [
    'bytes' => 262144,
    'tokens' => 40000,
    'strings' => 16384,
    'depth' => 30,
    'operations' => 20,
    'fragments' => 200,
    'fields' => 30000,
    'roots' => 100,
    'aliases' => 1000,
    'introspection' => 5,
    'pairs' => 20000,
    'conflicts' => 1000,
  ];

  /**
   * Strings and comments first, so their contents never count as syntax.
   */
  private const LEXER = '/"""(?:[^"\\\\]|\\\\"""|\\\\|"(?!""))*+"""|"(?:[^"\\\\\r\n]|\\\\.)*+"|#[^\r\n]*+|\.\.\.|[A-Za-z_]\w*+|-?\d[\w.+-]*+|[^\s,]/';

  /**
   * How much of each limit the request has used.
   */
  private array $used;

  /**
   * Constructs a GraphQlQueryLimits.
   */
  public function __construct(private readonly array $limits = self::DEFAULTS) {
    $this->used = array_fill_keys(array_keys(self::DEFAULTS), 0);
  }

  /**
   * Adds a query to the request.
   *
   * @return string|null
   *   The name of the limit it goes over, or NULL if it is acceptable.
   */
  public function check(string $query): ?string {
    if ($this->over('bytes', strlen($query))) {
      return 'bytes';
    }
    if (preg_match_all(self::LEXER, $query, $matches) === FALSE) {
      return 'tokens';
    }
    $tokens = [];
    foreach ($matches[0] as $token) {
      if ($token[0] === '"' && $this->over('strings', strlen($token))) {
        return 'strings';
      }
      if ($token[0] !== '#') {
        $tokens[] = $token;
      }
    }
    if ($this->over('tokens', count($tokens))) {
      return 'tokens';
    }
    return $this->walk($tokens);
  }

  /**
   * Uses up part of a limit and tells whether that goes over it.
   */
  private function over(string $limit, int $amount): bool {
    return ($this->used[$limit] += $amount) > $this->limits[$limit];
  }

  /**
   * Reads the tokens once, then sizes the document with fragments expanded.
   */
  private function walk(array $tokens): ?string {
    $count = count($tokens);
    // A fragment's fields can end up anywhere, so with fragments present the
    // same key counts as the same place everywhere: stricter, never looser.
    $has_fragments = FALSE;
    for ($i = 2; $i < $count; $i++) {
      if ($tokens[$i] === 'on' && $tokens[$i - 2] === 'fragment') {
        $has_fragments = TRUE;
        break;
      }
    }

    $fragments = $operations = $seen = $variants = [];
    $depth = $parentheses = 0;
    // The definition being read, its fragment name, the field a "{" would
    // belong to, and the place of each open selection.
    $current = $name = $field = NULL;
    $places = [''];
    for ($i = 0; $i < $count; $i++) {
      $token = $tokens[$i];
      if ($depth === 0 && $current === NULL) {
        $current = ['fields' => 0, 'depth' => 0, 'spreads' => []];
        $name = $token === 'fragment' ? ($tokens[$i + 1] ?? '') : NULL;
        $on_root = $name === NULL || in_array($tokens[$i + 3] ?? '', ['Query', 'Mutation', 'Subscription'], TRUE);
        $places = [$on_root ? '' : 'fragment'];
        $field = NULL;
      }
      if ($token === '{' || $token === '(' || $token === '[') {
        $current['depth'] = max($current['depth'], ++$depth);
        if ($depth > $this->limits['depth']) {
          return 'depth';
        }
        if ($token === '(') {
          $parentheses++;
        }
        elseif ($token === '{' && $parentheses === 0) {
          // An inline fragment (no field) stays at the same place.
          $place = end($places);
          $places[] = $field === NULL ? $place : md5("$place/$field");
          $field = NULL;
        }
      }
      elseif ($token === '}' || $token === ')' || $token === ']') {
        // Unbalanced input is a syntax error; the parser reports it.
        $depth = max(0, $depth - 1);
        if ($token === ')') {
          $parentheses = max(0, $parentheses - 1);
        }
        elseif ($token === '}' && $parentheses === 0) {
          if (count($places) > 1) {
            array_pop($places);
          }
          $field = NULL;
        }
        if ($depth === 0 && $token === '}') {
          if ($name === NULL) {
            $operations[] = $current;
          }
          else {
            $fragments[$name] = $current;
          }
          if ($this->over($name === NULL ? 'operations' : 'fragments', 1)) {
            return $name === NULL ? 'operations' : 'fragments';
          }
          $current = NULL;
          $parentheses = 0;
        }
      }
      elseif ($depth === 0 || $parentheses > 0) {
        continue;
      }
      elseif ($token === '...') {
        $field = NULL;
        $next = $tokens[$i + 1] ?? '';
        if ($next === 'on') {
          $i += 2;
        }
        elseif (self::isName($next)) {
          [$times, $level] = $current['spreads'][$next] ?? [0, 0];
          $current['spreads'][$next] = [$times + 1, max($level, $depth)];
          $i++;
        }
      }
      elseif ($token === '@') {
        // A directive's name is not a field.
        $i++;
      }
      elseif (self::isName($token)) {
        $current['fields']++;
        $field = $token;
        $actual = $token;
        if (($tokens[$i + 1] ?? '') === ':') {
          $actual = $tokens[$i + 2] ?? '';
          $i += 2;
          if ($this->over('aliases', 1)) {
            return 'aliases';
          }
        }
        $place = end($places);
        if ($place === '' && $this->over('roots', 1)) {
          return 'roots';
        }
        if (($actual === '__schema' || $actual === '__type') && $this->over('introspection', 1)) {
          return 'introspection';
        }
        // The validator drops plain repeats of a field, so they cost nothing.
        $next = $tokens[$i + 1] ?? '';
        if ($next === '(' || $next === '{' || $actual !== $token) {
          $key = $has_fragments ? $token : "$place/$token";
          $variant = $actual . ($next === '(' ? self::arguments($tokens, $i + 2) : '');
          $same = $variants[$key][$variant] ?? 0;
          $before = $seen[$key] ?? 0;
          $seen[$key] = $before + 1;
          $variants[$key][$variant] = $same + 1;
          if ($this->over('conflicts', $before - $same)) {
            return 'conflicts';
          }
          if ($this->over('pairs', $before)) {
            return 'pairs';
          }
        }
      }
    }

    // Size and depth once every spread is written out. Each fragment is
    // resolved once, however often it is used.
    $resolved = [];
    foreach ($operations as $operation) {
      [$size, $level] = $this->expand($operation, $fragments, $resolved, 0);
      if ($level > $this->limits['depth']) {
        return 'depth';
      }
      if ($this->over('fields', $size)) {
        return 'fields';
      }
    }
    // Fragments no operation uses are still validated.
    foreach (array_keys($fragments) as $fragment) {
      [$size, $level] = $this->fragment((string) $fragment, $fragments, $resolved, 0);
      if ($level > $this->limits['depth'] || $size > $this->limits['fields']) {
        return $level > $this->limits['depth'] ? 'depth' : 'fields';
      }
    }
    return NULL;
  }

  /**
   * Whether a token is a GraphQL name.
   */
  private static function isName(string $token): bool {
    return $token !== '' && ($token[0] === '_' || ctype_alpha($token[0]));
  }

  /**
   * A fingerprint of the arguments that start at a position.
   */
  private static function arguments(array $tokens, int $i): string {
    $arguments = '';
    for (; isset($tokens[$i]) && $tokens[$i] !== ')'; $i++) {
      $arguments .= ' ' . $tokens[$i];
    }
    return md5($arguments);
  }

  /**
   * Expanded size and depth of a definition.
   */
  private function expand(array $definition, array $fragments, array &$resolved, int $chain): array {
    $size = $definition['fields'];
    $level = $definition['depth'];
    foreach ($definition['spreads'] as $name => [$times, $at]) {
      [$fragment_size, $fragment_level] = $this->fragment((string) $name, $fragments, $resolved, $chain);
      // Capped, so repeated multiplication can't overflow.
      $size = min($size + $times * ($fragment_size + 1), $this->limits['fields'] + 1);
      $level = max($level, $at + $fragment_level);
    }
    return [$size, $level];
  }

  /**
   * Expanded size and depth of a named fragment.
   */
  private function fragment(string $name, array $fragments, array &$resolved, int $chain): array {
    if (isset($resolved[$name])) {
      return $resolved[$name];
    }
    if (!isset($fragments[$name])) {
      return [0, 0];
    }
    // Also ends the walk on fragments that spread each other in a cycle.
    if ($chain >= $this->limits['depth']) {
      return [0, $this->limits['depth'] + 1];
    }
    return $resolved[$name] = $this->expand($fragments[$name], $fragments, $resolved, $chain + 1);
  }

}

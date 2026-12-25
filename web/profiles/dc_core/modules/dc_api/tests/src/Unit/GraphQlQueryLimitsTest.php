<?php

namespace Drupal\Tests\dc_api\Unit;

use Drupal\dc_api\GraphQlQueryLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the limits on GraphQL documents.
 */
class GraphQlQueryLimitsTest extends TestCase {

  /**
   * Each document is refused for the expected reason, or allowed.
   */
  #[DataProvider('documents')]
  public function testCheck(string $query, ?string $expected): void {
    self::assertSame($expected, (new GraphQlQueryLimits())->check($query));
  }

  /**
   * Documents and the limit each one exceeds.
   */
  public static function documents(): array {
    $repeat = static fn(int $times, callable $part) => implode(' ', array_map($part, range(0, $times - 1)));
    $doubling = $repeat(13, fn($i) => "fragment f$i on Query { a { ...f" . ($i + 1) . ' } b { ...f' . ($i + 1) . ' } }') . ' fragment f13 on Query { a }';
    $chain = $repeat(150, fn($i) => "fragment f$i on Query { ...f" . ($i + 1) . ' }');
    // Like a generated client query: the same fields on many types.
    $types = $repeat(80, fn($i) => "... on Paragraph$i { __typename id title image { url alt variations(styles: [LARGE]) { url } } items { id } }");
    // The largest generated query on a live site repeats its fields per type.
    $large = $repeat(40, fn($n) => "... on Node$n { __typename id title body { value } sections { " . $repeat(18, fn($i) => "... on Paragraph$i { id description { value processed } image { url variations(styles: [LARGE]) { url } } }") . ' } }');
    return [
      'simple' => ['{ route(path: "/") { __typename } }', NULL],
      'empty' => ['', NULL],
      'syntax error' => ['}}} ... ) fragment', NULL],
      'generated client query' => ["query (\$path: String!) { route(path: \$path) { ... on RouteInternal { entity { $types } } } }", NULL],
      'many types that share fields' => ["query (\$path: String!) { route(path: \$path) { ... on RouteInternal { entity { $large } } } }", 'pairs'],
      'braces in a string' => ['{ a(x: "' . str_repeat('{', 100) . '") }', NULL],
      'braces in a block string' => ['{ a(x: """' . str_repeat('{"', 100) . ' \\""" """) }', NULL],
      'comment ended by a carriage return' => ["{ a #\r" . str_repeat('{', 40) . "\n}", 'depth'],
      'same field in different places' => ['{' . $repeat(90, fn($i) => "a$i: a { b { c } }") . '}', NULL],
      'too long' => [str_repeat(' ', 270000), 'bytes'],
      'too many tokens' => ['{ a {' . str_repeat('a ', 40000) . '} }', 'tokens'],
      'long strings' => ['{ a(x: "' . str_repeat('a', 17000) . '") }', 'strings'],
      'deep selections' => [str_repeat('{a', 31), 'depth'],
      'deep lists' => ['{ a(x: ' . str_repeat('[', 40), 'depth'],
      'deep through fragments' => ["{ ...f0 } $chain", 'depth'],
      'fragment cycle' => ['{ ...a } fragment a on Query { ...b } fragment b on Query { ...a }', 'depth'],
      'doubling fragments' => ["{ ...f0 } $doubling", 'fields'],
      'doubling fragments nobody uses' => ["{ a } $doubling", 'fields'],
      'many operations' => [str_repeat('query a { b } ', 21), 'operations'],
      'many root fields' => ['{' . $repeat(101, fn($i) => "a$i: b") . '}', 'roots'],
      'root fields in an inline fragment' => ['{ ... on Query {' . $repeat(101, fn($i) => "a$i: b") . '} }', 'roots'],
      'root fields in a fragment' => ['{ ...f } fragment f on Query {' . $repeat(101, fn($i) => "a$i: b") . '}', 'roots'],
      'many aliases' => ['{ z {' . $repeat(1001, fn($i) => "a$i: b") . '} }', 'aliases'],
      'many introspections' => ['{' . $repeat(6, fn($i) => "a$i: __schema { types { name } }") . '}', 'introspection'],
      'repeated field' => ['{ z {' . str_repeat('a { b } ', 210) . '} }', 'pairs'],
      'repeated field under a repeated parent' => ['{ z {' . str_repeat('... on Z { a { b } } ', 210) . '} }', 'pairs'],
      'conflicting arguments' => ['{ z {' . $repeat(50, fn($i) => "x: route(path: \"/$i\") { id }") . '} }', 'conflicts'],
      'conflicting aliases' => ['{ z {' . $repeat(50, fn($i) => "x: z$i") . '} }', 'conflicts'],
    ];
  }

  /**
   * The queries in a batch share the limits.
   */
  public function testBatch(): void {
    $limits = new GraphQlQueryLimits();
    $query = '{' . str_repeat(' a', 60) . '}';
    self::assertNull($limits->check($query));
    self::assertSame('roots', $limits->check($query));
  }

}

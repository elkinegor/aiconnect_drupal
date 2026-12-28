<?php

namespace Drupal\aiconnect\Mcp;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;

/**
 * The two tools of the MCP server: search_nodes and get_node.
 *
 * They read the site's published content as an anonymous visitor sees it: a
 * node is listed only when an anonymous user may view it, and its text is the
 * node rendered in its full view mode while the request runs as that user, so
 * a module that hides part of a page from visitors hides it from the tools.
 */
final class ContentTools {

  /**
   * The most matches one search returns.
   */
  public const MAX_RESULTS = 10;

  /**
   * The longest query, in characters.
   */
  public const MAX_QUERY = 400;

  /**
   * The length of one part of a node's text, in characters.
   */
  public const MAX_CONTENT = 8000;

  /**
   * The words of an excerpt.
   */
  public const EXCERPT_WORDS = 40;

  /**
   * The words of a query a search for any of them reads, and the shortest word it keeps.
   */
  public const MAX_WORDS = 8;
  public const MIN_WORD = 3;

  /**
   * The characters of a long text's passage around the query's words.
   */
  public const PASSAGE_LENGTH = 400;

  /**
   * The start of a block element's tag or a line break, which separates words once markup is stripped.
   */
  /**
   * The field types whose text a search reads, besides the title.
   */
  private const TEXT_FIELD_TYPES = ['text', 'text_long', 'text_with_summary', 'string_long'];

  private const BLOCK_TAGS = '/<(?=\/?(?:address|article|aside|blockquote|br|caption|dd|details|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul)\b)/i';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly RendererInterface $renderer,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * The tools, as tools/list gives them.
   */
  public function definitions(): array {
    return [
      [
        'name' => 'search_nodes',
        'description' => sprintf('Search the published pages of this site. Returns each match with its id, title, address, date and excerpt, those with every word first, then those with the most of them. A text longer than %s characters also gives passage, the part where the words appear, and passage_start, the start to give get_node to read from there. Use get_node with an id to read one in full.', number_format(self::MAX_CONTENT)),
        'inputSchema' => [
          'type' => 'object',
          'properties' => [
            'query' => [
              'type' => 'string',
              'maxLength' => self::MAX_QUERY,
              'description' => 'The words to search for, such as a topic or a product name.',
            ],
            'limit' => [
              'type' => 'integer',
              'minimum' => 1,
              'maximum' => self::MAX_RESULTS,
              'description' => 'How many matches to return. Defaults to 5.',
            ],
          ],
          'required' => ['query'],
        ],
      ],
      [
        'name' => 'get_node',
        'description' => sprintf('Read one page of this site in full, by the id search_nodes returned. A text longer than %s characters comes in parts: the result then gives the length of the whole text and, until the last part, next_start, the start to give to read on.', number_format(self::MAX_CONTENT)),
        'inputSchema' => [
          'type' => 'object',
          'properties' => [
            'id' => [
              'type' => 'integer',
              'minimum' => 1,
              'description' => 'The id of the page.',
            ],
            'start' => [
              'type' => 'integer',
              'minimum' => 0,
              'description' => 'Where to start reading, in characters: the next_start of the previous part. Defaults to 0.',
            ],
          ],
          'required' => ['id'],
        ],
      ],
    ];
  }

  /**
   * Runs a tool and gives its MCP result.
   */
  public function call(string $name, array $arguments): array {
    // The tools read as an anonymous visitor, whoever sent the request.
    $this->accountSwitcher->switchTo(new AnonymousUserSession());
    try {
      return match ($name) {
        'search_nodes' => $this->search($arguments),
        'get_node' => $this->read($arguments),
        default => self::error('Unknown tool.'),
      };
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * The search_nodes tool.
   */
  private function search(array $arguments): array {
    $query = $arguments['query'] ?? '';
    if (!is_string($query) || trim($query) === '') {
      return self::error('Give the words to search for in query.');
    }
    $query = trim($query);
    if (mb_strlen($query) > self::MAX_QUERY) {
      return self::error(sprintf('Give a query of %d characters at most.', self::MAX_QUERY));
    }
    $limit = self::wholeNumber($arguments['limit'] ?? 5);
    if ($limit === NULL) {
      return self::error('Give limit as a whole number of matches to return.');
    }
    $limit = max(1, min(self::MAX_RESULTS, $limit));
    $words = self::queryWords($query);
    if (!$words) {
      return self::error('Give at least one word of three letters or more.');
    }

    // Every word first; when no page holds them all, the pages with the most of them.
    $ids = $this->matchingIds($words, TRUE, $limit);
    if (!$ids && count($words) > 1) {
      $held = [];
      foreach ($words as $word) {
        foreach ($this->matchingIds([$word], TRUE, self::MAX_RESULTS) as $id) {
          $held[$id] = ($held[$id] ?? 0) + 1;
        }
      }
      arsort($held);
      $ids = array_slice(array_keys($held), 0, $limit);
    }

    $entries = [];
    foreach ($this->visibleNodes($ids) as $node) {
      $entries[] = $this->foundEntry($node, $words);
    }
    if (!$entries) {
      return self::text(sprintf('No page matches "%s". Try other words.', $query));
    }
    return self::text(self::json($entries));
  }

  /**
   * The get_node tool.
   */
  private function read(array $arguments): array {
    $id = self::wholeNumber($arguments['id'] ?? 0) ?? 0;
    $start = self::wholeNumber($arguments['start'] ?? 0);
    if ($start === NULL) {
      return self::error('Give start as a whole number of characters.');
    }
    $start = max(0, $start);
    $nodes = $id > 0 ? $this->visibleNodes([$id]) : [];
    if (!$nodes) {
      return self::error('No published page has this id.');
    }
    $node = reset($nodes);
    $content = $this->plainText($node);
    $length = mb_strlen($content);
    if ($start > 0 && $start >= $length) {
      return self::error(sprintf('This text has %d characters. Give a start below it.', $length));
    }
    $entry = $this->summary($node, $content);
    if ($start > 0 || $length > self::MAX_CONTENT) {
      $entry['length'] = $length;
    }
    $end = min($length, $start + self::MAX_CONTENT);
    if ($end < $length) {
      $entry['next_start'] = $end;
      $entry['note'] = sprintf('This is part of a longer text. Call get_node with start %d to read on.', $end);
    }
    $entry['content'] = mb_substr($content, $start, $end - $start);
    return self::text(self::json($entry));
  }

  /**
   * The ids of the published nodes whose title or body hold the words.
   *
   * @param string[] $words
   *   The words.
   * @param bool $all
   *   TRUE for the nodes that hold every word.
   * @param int $limit
   *   The most ids to return.
   */
  private function matchingIds(array $words, bool $all, int $limit): array {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      // Access is checked per node as an anonymous visitor in visibleNodes().
      ->accessCheck(FALSE)
      ->condition('status', NodeInterface::PUBLISHED)
      ->sort('changed', 'DESC')
      ->range(0, $limit);
    $group = $all ? $query->andConditionGroup() : $query->orConditionGroup();
    $fields = $this->textFields();
    foreach ($words as $word) {
      $any = $query->orConditionGroup()->condition('title', $word, 'CONTAINS');
      foreach ($fields as $field) {
        $any->condition($field . '.value', $word, 'CONTAINS');
      }
      $group->condition($any);
    }
    return array_values($query->condition($group)->execute());
  }

  /**
   * The names of the nodes' text fields, such as body, on whichever content types have them.
   *
   * @return string[]
   *   The field names.
   */
  private function textFields(): array {
    $names = [];
    foreach ($this->entityFieldManager->getFieldStorageDefinitions('node') as $name => $storage) {
      if (!$storage->isBaseField() && in_array($storage->getType(), self::TEXT_FIELD_TYPES, TRUE)) {
        $names[] = $name;
      }
    }
    return $names;
  }

  /**
   * The nodes an anonymous visitor may view, in the order of the ids.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The nodes.
   */
  private function visibleNodes(array $ids): array {
    if (!$ids) {
      return [];
    }
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($ids);
    $visible = [];
    foreach ($ids as $id) {
      $node = $nodes[$id] ?? NULL;
      if ($node instanceof NodeInterface && $node->isPublished() && $node->access('view')) {
        $visible[] = $node;
      }
    }
    return $visible;
  }

  /**
   * A match of search_nodes, with the passage of a long text.
   */
  private function foundEntry(NodeInterface $node, array $words): array {
    $content = $this->plainText($node);
    $entry = $this->summary($node, $content);
    if (mb_strlen($content) > self::MAX_CONTENT) {
      $lower = mb_strtolower($content);
      $first = NULL;
      foreach ($words as $word) {
        $at = mb_strpos($lower, $word);
        if ($at !== FALSE && ($first === NULL || $at < $first)) {
          $first = $at;
        }
      }
      if ($first !== NULL) {
        $begin = max(0, $first - intdiv(self::PASSAGE_LENGTH, 4));
        $entry['passage'] = mb_substr($content, $begin, self::PASSAGE_LENGTH);
        $entry['passage_start'] = $begin;
      }
    }
    return $entry;
  }

  /**
   * The fields both tools give a node.
   */
  private function summary(NodeInterface $node, string $content): array {
    return [
      'id' => (int) $node->id(),
      'title' => $node->label(),
      'url' => $node->toUrl('canonical', ['absolute' => TRUE])->toString(),
      'date' => $this->dateFormatter->format($node->getChangedTime(), 'custom', 'Y-m-d', 'UTC'),
      'excerpt' => self::trimWords($content, self::EXCERPT_WORDS),
    ];
  }

  /**
   * The node's text as a visitor reads it on its page, without markup.
   */
  private function plainText(NodeInterface $node): string {
    $build = $this->entityTypeManager->getViewBuilder('node')->view($node, 'full');
    $html = (string) $this->renderer->renderInIsolation($build);
    $html = preg_replace(['/<(script|style|template)\b.*?<\/\1>/is', self::BLOCK_TAGS], [' ', ' <'], $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $text));
  }

  /**
   * The words of a query a search reads, lowercase, three letters or more.
   */
  private static function queryWords(string $query): array {
    $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $kept = array_filter(array_unique($words), fn(string $word) => mb_strlen($word) >= self::MIN_WORD);
    return array_slice(array_values($kept), 0, self::MAX_WORDS);
  }

  /**
   * The first words of a text, with an ellipsis when it goes on.
   */
  private static function trimWords(string $text, int $count): string {
    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return count($words) > $count ? implode(' ', array_slice($words, 0, $count)) . '…' : implode(' ', $words);
  }

  /**
   * A whole number from the caller, or NULL for any other value.
   */
  private static function wholeNumber(mixed $value): ?int {
    if (is_int($value)) {
      return $value;
    }
    if (is_string($value) && ctype_digit($value)) {
      return (int) $value;
    }
    if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
      return (int) $value;
    }
    return NULL;
  }

  private static function json(array $value): string {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }

  private static function text(string $text): array {
    return ['content' => [['type' => 'text', 'text' => $text]]];
  }

  private static function error(string $message): array {
    return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => TRUE];
  }

}

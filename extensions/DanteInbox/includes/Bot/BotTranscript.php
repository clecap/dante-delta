<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use MediaWiki\Config\Config;
use MediaWiki\Content\Content;
use MediaWiki\Content\TextContent;
use MediaWiki\Json\FormatJson;
use MediaWiki\MediaWikiServices;

/**
 * In-memory form of a bot conversation: settings plus the list of messages. Converts from and to the JSON page text.
 *
 * Stored format:
 *   { "settings": { "model", "temperature", "max_tokens", "reasoning_effort", "history", "system" },
 *     "messages": [ { "role": "user", "content", "time", "user" }, { "role": "assistant", "content", "time", "model", "usage", "duration", "finish_reason" }, ... ] }
 */
class BotTranscript {

  /** Allowed values of the reasoning effort setting; '' means: do not send, use the model's default */
  public const EFFORTS = [ '', 'minimal', 'low', 'medium', 'high' ];

  /** Maximal length of a question in characters */
  public const MAX_QUESTION = 100000;

  /** Maximal length of the system prompt in characters */
  public const MAX_SYSTEM = 20000;

  /** @var array Current settings (always complete, see defaults()) */
  private array $settings;

  /** @var array[] Messages in chronological order */
  private array $messages = [];

  /** @var string|null Error text if the stored JSON could not be read */
  private ?string $broken = null;

  /**
   * @param array $data Decoded JSON (associative)
   */
  private function __construct( array $data ) {
    $this->settings = self::sanitizeSettings( is_array( $data['settings'] ?? null ) ? $data['settings'] : [], self::defaults() );
    foreach ( ( is_array( $data['messages'] ?? null ) ? $data['messages'] : [] ) as $m ) {  // keep only well-formed messages
      if ( is_array( $m ) && in_array( $m['role'] ?? '', [ 'user', 'assistant' ], true ) && is_string( $m['content'] ?? null ) ) { $this->messages[] = $m; }
    }
  }

  /**
   * Transcript from page content; null or empty content yields an empty conversation with default settings.
   *
   * @param Content|null $content
   * @return self
   */
  public static function fromContent( ?Content $content ): self {
    return self::fromText( $content instanceof TextContent ? $content->getText() : '' );
  }

  /**
   * Transcript from JSON text; unreadable JSON yields an empty, marked-broken transcript.
   *
   * @param string $text
   * @return self
   */
  public static function fromText( string $text ): self {
    if ( trim( $text ) === '' ) { return new self( [] ); }
    $status = FormatJson::parse( $text, FormatJson::FORCE_ASSOC );
    if ( !$status->isGood() || !is_array( $status->getValue() ) ) {  // not a JSON object: show an error instead of losing data
      $t = new self( [] );
      $t->broken = 'The page text is not a valid conversation (invalid JSON).';
      return $t;
    }
    return new self( $status->getValue() );
  }

  /**
   * Page content for this transcript.
   *
   * @return BotContent
   */
  public function toContent(): BotContent {
    return new BotContent( FormatJson::encode( [ 'settings' => $this->settings, 'messages' => $this->messages ], "  ", FormatJson::ALL_OK ) );
  }

  /**
   * Default settings, taken from the configuration.
   *
   * @return array
   */
  public static function defaults(): array {
    $config = self::config();
    return [ 'model' => (string)$config->get( 'DanteBotDefaultModel' ), 'temperature' => null, 'max_tokens' => null, 'reasoning_effort' => '', 'history' => 0, 'system' => (string)$config->get( 'DanteBotDefaultSystemPrompt' ) ];
  }

  /**
   * Validate and normalize raw settings (from storage or from the browser). Invalid values fall back to the given defaults.
   *
   * @param array $raw
   * @param array $fallback Complete settings used for missing or invalid entries
   * @return array Complete settings
   */
  public static function sanitizeSettings( array $raw, array $fallback ): array {
    $s = $fallback;
    if ( isset( $raw['model'] ) && is_string( $raw['model'] ) && preg_match( '#^[\w.:/@+-]{1,100}$#', trim( $raw['model'] ) ) ) { $s['model'] = trim( $raw['model'] ); }  // model ids are simple tokens
    if ( array_key_exists( 'temperature', $raw ) ) { $s['temperature'] = self::number( $raw['temperature'], 0.0, 2.0, false ); }  // empty: model default
    if ( array_key_exists( 'max_tokens', $raw ) ) { $s['max_tokens'] = self::number( $raw['max_tokens'], 1, 1000000, true ); }  // empty: no limit
    if ( isset( $raw['reasoning_effort'] ) && in_array( $raw['reasoning_effort'], self::EFFORTS, true ) ) { $s['reasoning_effort'] = $raw['reasoning_effort']; }
    if ( array_key_exists( 'history', $raw ) ) { $s['history'] = self::number( $raw['history'], 0, 10000, true ) ?? 0; }  // 0: whole conversation
    if ( isset( $raw['system'] ) && is_string( $raw['system'] ) ) { $s['system'] = mb_substr( str_replace( "\r\n", "\n", $raw['system'] ), 0, self::MAX_SYSTEM ); }
    return $s;
  }

  /**
   * Parse a number within a range.
   *
   * @param mixed $v
   * @param float|int $min
   * @param float|int $max
   * @param bool $int Whether an integer is required
   * @return float|int|null Null for empty or invalid input
   */
  private static function number( $v, $min, $max, bool $int ) {
    if ( $v === null || $v === '' || !is_numeric( $v ) ) { return null; }
    $n = $int ? (int)$v : round( (float)$v, 2 );
    return ( $n < $min || $n > $max ) ? null : $n;
  }

  /**
   * Replace the settings.
   *
   * @param array $raw Raw settings from the browser
   * @return bool Whether anything changed
   */
  public function setSettings( array $raw ): bool {
    $new = self::sanitizeSettings( $raw, $this->settings );
    $changed = $new !== $this->settings;
    $this->settings = $new;
    return $changed;
  }

  /** @return array */
  public function getSettings(): array {
    return $this->settings;
  }

  /** @return array[] */
  public function getMessages(): array {
    return $this->messages;
  }

  /** @return string|null Error text if the page text could not be read */
  public function getBroken(): ?string {
    return $this->broken;
  }

  /** @return array|null The last message */
  public function lastMessage(): ?array {
    return $this->messages ? $this->messages[count( $this->messages ) - 1] : null;
  }

  /** @return bool Whether the last message is a question still waiting for an answer */
  public function isPending(): bool {
    return ( $this->lastMessage()['role'] ?? '' ) === 'user';
  }

  /**
   * Append a message; adds the time stamp.
   *
   * @param array $m Message without time
   * @return int Index of the new message
   */
  public function addMessage( array $m ): int {
    $this->messages[] = [ 'role' => $m['role'], 'content' => $m['content'], 'time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ] + $m;  // role, content, time first for readable JSON
    return count( $this->messages ) - 1;
  }

  /**
   * Messages to send to the language model: the system prompt, then the last `history` messages (all if 0).
   *
   * @return array[] [ [ 'role' => ..., 'content' => ... ], ... ]
   */
  public function apiMessages(): array {
    $list = array_map( static fn ( $m ) => [ 'role' => $m['role'], 'content' => $m['content'] ], $this->messages );
    $n = (int)$this->settings['history'];
    if ( $n > 0 && count( $list ) > $n ) { $list = array_slice( $list, -$n ); }  // limited context window
    if ( trim( $this->settings['system'] ) !== '' ) { array_unshift( $list, [ 'role' => 'system', 'content' => $this->settings['system'] ] ); }
    return $list;
  }

  /**
   * Statistics shown in the footer, computed from the stored messages (so source edits cannot make them inconsistent).
   *
   * @return array
   */
  public function stats(): array {
    $s = [ 'messages' => count( $this->messages ), 'questions' => 0, 'answers' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'reasoning_tokens' => 0, 'total_tokens' => 0, 'context_tokens' => 0, 'duration' => 0.0 ];
    foreach ( $this->messages as $m ) {
      if ( $m['role'] === 'user' ) { $s['questions']++; continue; }
      $s['answers']++;
      $u = is_array( $m['usage'] ?? null ) ? $m['usage'] : [];
      foreach ( [ 'prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'total_tokens' ] as $k ) { $s[$k] += (int)( $u[$k] ?? 0 ); }
      $s['context_tokens'] = (int)( $u['total_tokens'] ?? 0 );  // size of the last exchange: roughly the input size of the next request
      $s['duration'] += (float)( $m['duration'] ?? 0 );
    }
    $s['duration'] = round( $s['duration'], 1 );
    return $s;
  }

  /** @return Config */
  private static function config(): Config {
    return MediaWikiServices::getInstance()->getMainConfig();
  }
}

<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;
use MediaWiki\Html\Html;
use MediaWiki\Language\Language;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Throwable;

/**
 * HTML of the bot interface: the transcript of messages and the footer with input area, settings and statistics.
 * Used by the page view (parser output), the edit action and the API (single messages).
 */
class BotRenderer {

  /** @var MarkdownConverter|null|false Cached converter; false if league/commonmark is not available */
  private static $converter = null;

  /**
   * HTML of the whole interface.
   *
   * @param BotTranscript $t
   * @param Title $title The bot page
   * @param Language $lang User interface language
   * @return string
   */
  public static function page( BotTranscript $t, Title $title, Language $lang ): string {
    $msg = static fn ( string $key, ...$p ) => wfMessage( $key, ...$p )->inLanguage( $lang );
    $html = '';
    if ( $t->getBroken() !== null ) { $html .= Html::errorBox( htmlspecialchars( $t->getBroken() ) . ' ' . $msg( 'danteinbox-bot-broken' )->escaped() ); }  // unreadable JSON: point to source editing
    $items = '';
    foreach ( $t->getMessages() as $i => $m ) { $items .= self::message( $m, $i, $lang ); }
    $html .= Html::rawElement( 'div', [ 'class' => 'dantebot-transcript' ], $items . Html::element( 'div', [ 'class' => 'dantebot-empty' ], $msg( 'danteinbox-bot-empty' )->text() ) );  // empty note is hidden by CSS if messages exist
    $html .= self::footer( $t, $title, $lang );
    return Html::rawElement( 'div', [ 'class' => 'dantebot', 'data-title' => $title->getPrefixedText(), 'data-pending' => $t->isPending() ? '1' : '0' ], $html );
  }

  /**
   * HTML of one message.
   *
   * @param array $m Message as stored
   * @param int $index Position in the transcript
   * @param Language $lang
   * @return string
   */
  public static function message( array $m, int $index, Language $lang ): string {
    $msg = static fn ( string $key, ...$p ) => wfMessage( $key, ...$p )->inLanguage( $lang );
    $user = $m['role'] === 'user';
    $head = Html::element( 'span', [ 'class' => 'dantebot-who' ], $user ? (string)( $m['user'] ?? $msg( 'danteinbox-bot-role-user' )->text() ) : (string)( $m['model'] ?? $msg( 'danteinbox-bot-role-assistant' )->text() ) );
    if ( isset( $m['time'] ) ) { $head .= ' ' . Html::element( 'time', [ 'class' => 'dantebot-time', 'datetime' => (string)$m['time'] ], str_replace( [ 'T', 'Z' ], [ ' ', ' UTC' ], (string)$m['time'] ) ); }  // JS shows it in local time
    if ( !$user ) {  // usage information of answers
      $meta = [];
      $u = is_array( $m['usage'] ?? null ) ? $m['usage'] : [];
      if ( $u ) { $meta[] = $msg( 'danteinbox-bot-meta-tokens', $lang->formatNum( (int)( $u['prompt_tokens'] ?? 0 ) ), $lang->formatNum( (int)( $u['completion_tokens'] ?? 0 ) ) )->text(); }
      if ( !empty( $u['reasoning_tokens'] ) ) { $meta[] = $msg( 'danteinbox-bot-meta-reasoning', $lang->formatNum( (int)$u['reasoning_tokens'] ) )->text(); }
      if ( isset( $m['duration'] ) ) { $meta[] = $msg( 'danteinbox-bot-meta-duration', $lang->formatNum( (float)$m['duration'] ) )->text(); }
      if ( ( $m['finish_reason'] ?? '' ) === 'length' ) { $meta[] = $msg( 'danteinbox-bot-meta-truncated' )->text(); }  // hit max_tokens
      elseif ( ( $m['finish_reason'] ?? '' ) === 'content_filter' ) { $meta[] = $msg( 'danteinbox-bot-meta-filtered' )->text(); }
      if ( $meta ) { $head .= ' ' . Html::element( 'span', [ 'class' => 'dantebot-meta' ], implode( ' · ', $meta ) ); }
    }
    $body = $user ? Html::element( 'div', [ 'class' => 'dantebot-plain' ], $m['content'] ) : self::markdown( $m['content'] );
    return Html::rawElement( 'div', [ 'class' => 'dantebot-msg dantebot-msg-' . ( $user ? 'user' : 'assistant' ), 'data-index' => $index ], Html::rawElement( 'div', [ 'class' => 'dantebot-msg-head' ], $head ) . Html::rawElement( 'div', [ 'class' => 'dantebot-msg-body' ], $body ) );
  }

  /**
   * Safe HTML for Markdown text of an answer: raw HTML is escaped and unsafe links are dropped. Without league/commonmark the text is shown as is.
   *
   * @param string $md
   * @return string
   */
  public static function markdown( string $md ): string {
    if ( self::$converter === null ) {  // build once per request
      self::$converter = false;
      if ( class_exists( MarkdownConverter::class ) ) {
        $env = new Environment( [ 'html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 50, 'external_link' => [ 'open_in_new_window' => true, 'nofollow' => 'external', 'noopener' => 'external', 'noreferrer' => 'external', 'internal_hosts' => [] ] ] );
        $env->addExtension( new CommonMarkCoreExtension() );
        $env->addExtension( new GithubFlavoredMarkdownExtension() );  // tables, strikethrough, autolinks, task lists
        $env->addExtension( new ExternalLinkExtension() );
        self::$converter = new MarkdownConverter( $env );
      }
    }
    if ( self::$converter ) {
      try {
        return Html::rawElement( 'div', [ 'class' => 'dantebot-md' ], self::$converter->convert( $md )->getContent() );
      } catch ( Throwable $e ) {
        wfDebugLog( 'DanteInbox', 'DanteBot markdown: ' . $e->getMessage() );  // fall through to plain text
      }
    }
    return Html::element( 'div', [ 'class' => 'dantebot-plain' ], $md );
  }

  /**
   * HTML of the footer: input area, settings, statistics and links.
   *
   * @param BotTranscript $t
   * @param Title $title
   * @param Language $lang
   * @return string
   */
  private static function footer( BotTranscript $t, Title $title, Language $lang ): string {
    $msg = static fn ( string $key, ...$p ) => wfMessage( $key, ...$p )->inLanguage( $lang );
    $s = $t->getSettings();
    $p = 'danteinbox-bot-';

    $input = Html::rawElement( 'div', [ 'class' => 'dantebot-input-row' ],  // question and send button
      Html::element( 'textarea', [ 'class' => 'dantebot-input', 'rows' => 3, 'placeholder' => $msg( "{$p}input-placeholder" )->text(), 'aria-label' => $msg( "{$p}input-label" )->text(), 'disabled' => true ] )
      . Html::element( 'button', [ 'type' => 'button', 'class' => 'dantebot-send', 'disabled' => true ], $msg( "{$p}send" )->text() ) );

    $models = (array)MediaWikiServices::getInstance()->getMainConfig()->get( 'DanteBotModels' );
    $options = '';
    foreach ( array_unique( array_merge( [ $s['model'] ], $models ) ) as $id ) { $options .= Html::element( 'option', [ 'value' => $id ] ); }  // suggestions; JS adds those of the service
    $efforts = '';
    foreach ( BotTranscript::EFFORTS as $e ) { $efforts .= Html::element( 'option', [ 'value' => $e, 'selected' => $e === $s['reasoning_effort'] ], $e === '' ? $msg( "{$p}default" )->text() : $e ); }

    $field = static fn ( string $name, string $control ) => Html::rawElement( 'label', [ 'class' => "dantebot-field dantebot-field-$name", 'title' => $msg( "{$p}$name-help" )->text() ], Html::element( 'span', [], $msg( "{$p}$name" )->text() ) . $control );
    $settings = $field( 'model', Html::element( 'input', [ 'type' => 'text', 'name' => 'model', 'list' => 'dantebot-models', 'value' => $s['model'], 'size' => 16, 'autocomplete' => 'off', 'spellcheck' => 'false' ] ) . Html::rawElement( 'datalist', [ 'id' => 'dantebot-models' ], $options ) )
      . $field( 'temperature', Html::element( 'input', [ 'type' => 'number', 'name' => 'temperature', 'min' => 0, 'max' => 2, 'step' => 0.1, 'value' => $s['temperature'] ?? '', 'placeholder' => $msg( "{$p}default" )->text() ] ) )
      . $field( 'max_tokens', Html::element( 'input', [ 'type' => 'number', 'name' => 'max_tokens', 'min' => 1, 'step' => 1, 'value' => $s['max_tokens'] ?? '', 'placeholder' => $msg( "{$p}nolimit" )->text() ] ) )
      . $field( 'reasoning_effort', Html::rawElement( 'select', [ 'name' => 'reasoning_effort' ], $efforts ) )
      . $field( 'history', Html::element( 'input', [ 'type' => 'number', 'name' => 'history', 'min' => 0, 'step' => 1, 'value' => $s['history'] ?: '', 'placeholder' => $msg( "{$p}all" )->text() ] ) );
    $system = Html::rawElement( 'details', [ 'class' => 'dantebot-system', 'open' => trim( $s['system'] ) !== '' ],  // open if set, so it is noticed
      Html::element( 'summary', [], $msg( "{$p}system" )->text() )
      . Html::element( 'textarea', [ 'name' => 'system', 'rows' => 3, 'placeholder' => $msg( "{$p}system-placeholder" )->text() ], $s['system'] ) );

    $st = $t->stats();
    $stats = '';
    foreach ( [ 'messages', 'prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'total_tokens', 'context_tokens', 'duration' ] as $k ) {  // values are updated by JS after each answer
      $stats .= Html::rawElement( 'span', [ 'class' => 'dantebot-stat', 'title' => $msg( "{$p}stat-$k-help" )->text() ], Html::element( 'span', [ 'class' => 'dantebot-stat-label' ], $msg( "{$p}stat-$k" )->text() ) . ' ' . Html::element( 'span', [ 'class' => 'dantebot-stat-value', 'data-stat' => $k ], $lang->formatNum( $st[$k] ) ) );
    }

    $links = Html::element( 'a', [ 'href' => $title->getLocalURL( [ 'action' => 'edit', 'botsource' => 1 ] ) ], $msg( "{$p}source" )->text() ) . ' · '
      . Html::element( 'a', [ 'href' => $title->getLocalURL( [ 'action' => 'history' ] ) ], $msg( "{$p}versions" )->text() );

    return Html::rawElement( 'div', [ 'class' => 'dantebot-footer' ],
      Html::element( 'div', [ 'class' => 'dantebot-status', 'aria-live' => 'polite' ] )
      . Html::rawElement( 'noscript', [], Html::element( 'div', [ 'class' => 'dantebot-noscript' ], $msg( "{$p}noscript" )->text() ) )
      . $input
      . Html::rawElement( 'div', [ 'class' => 'dantebot-settings' ], $settings ) . $system
      . Html::rawElement( 'div', [ 'class' => 'dantebot-stats' ], $stats )
      . Html::rawElement( 'div', [ 'class' => 'dantebot-links' ], $links ) );
  }
}

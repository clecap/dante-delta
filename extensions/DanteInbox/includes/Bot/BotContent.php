<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use MediaWiki\Content\JsonContent;
use MediaWiki\Json\FormatJson;

/**
 * Content of a page in namespace Bot: a conversation with a language model, stored as JSON in the normal page text.
 */
class BotContent extends JsonContent {

  /** Content model id */
  public const MODEL = 'dante-bot';

  /**
   * @param string $text JSON text
   * @param string $modelId
   */
  public function __construct( $text, $modelId = self::MODEL ) {
    parent::__construct( $text, $modelId );
  }

  /**
   * Search index sees the conversation text instead of the JSON structure.
   *
   * @return string
   */
  public function getTextForSearchIndex() {
    $data = FormatJson::decode( $this->getText(), true );
    if ( !is_array( $data ) || !isset( $data['messages'] ) || !is_array( $data['messages'] ) ) { return parent::getTextForSearchIndex(); }  // broken JSON: index as is
    return implode( "\n\n", array_map( static fn ( $m ) => is_array( $m ) ? (string)( $m['content'] ?? '' ) : '', $data['messages'] ) );
  }
}

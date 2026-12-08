<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use MediaWiki\Content\Content;
use MediaWiki\Content\JsonContentHandler;
use MediaWiki\Content\Renderer\ContentParseParams;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOutput;

/**
 * Content handler of the model dante-bot (default model of namespace Bot): renders the conversation as chat interface
 * and replaces the edit action by the same interface.
 */
class BotContentHandler extends JsonContentHandler {

  /** @param string $modelId */
  public function __construct( $modelId = BotContent::MODEL ) {
    parent::__construct( $modelId );
  }

  /** @return string */
  protected function getContentClass() {
    return BotContent::class;
  }

  /** @return BotContent */
  public function makeEmptyContent() {
    return BotTranscript::fromText( '' )->toContent();  // empty conversation with default settings
  }

  /**
   * Edit shows the bot interface too (the JSON source editor stays reachable with &botsource=1).
   *
   * @return array
   */
  public function getActionOverrides() {
    return [ 'edit' => BotEditAction::class ];
  }

  /**
   * Render the chat interface.
   *
   * @param Content $content
   * @param ContentParseParams $cpoParams
   * @param ParserOutput &$parserOutput
   */
  protected function fillParserOutput( Content $content, ContentParseParams $cpoParams, ParserOutput &$parserOutput ) {
    if ( !$cpoParams->getGenerateHtml() ) { $parserOutput->setRawText( null ); return; }  // only meta data wanted
    '@phan-var BotContent $content';
    $title = MediaWikiServices::getInstance()->getTitleFactory()->newFromPageReference( $cpoParams->getPage() );
    $lang = $cpoParams->getParserOptions()->getUserLangObj();  // splits the parser cache by language
    $parserOutput->setRawText( BotRenderer::page( BotTranscript::fromText( $content->getText() ), $title, $lang ) );
    $parserOutput->addModuleStyles( [ 'ext.danteInbox.bot.styles' ] );
    $parserOutput->addModules( [ 'ext.danteInbox.bot' ] );
  }
}

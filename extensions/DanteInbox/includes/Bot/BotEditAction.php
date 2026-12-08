<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use EditAction;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Edit (and create) action of bot pages: shows the chat interface instead of a text editor.
 * With the URL parameter botsource=1 the normal source editor for the JSON is shown.
 */
class BotEditAction extends EditAction {

  /**
   * Show the bot interface with the latest content (or an empty conversation for a new page).
   */
  public function show() {
    if ( $this->getRequest()->getBool( 'botsource' ) ) { parent::show(); return; }  // explicit source editing
    $out = $this->getOutput();
    $out->setRobotPolicy( 'noindex,nofollow' );
    $out->disableClientCache();  // always the latest state
    $title = $this->getTitle();
    $page = $this->getWikiPage();
    $page->loadPageData( IDBAccessObject::READ_LATEST );
    $transcript = BotTranscript::fromContent( $page->exists() ? $page->getContent( RevisionRecord::RAW ) : null );
    $out->setPageTitle( $title->getPrefixedText() );
    $out->addHTML( BotRenderer::page( $transcript, $title, $this->getLanguage() ) );
    $out->addModuleStyles( [ 'ext.danteInbox.bot.styles' ] );
    $out->addModules( [ 'ext.danteInbox.bot' ] );
  }
}

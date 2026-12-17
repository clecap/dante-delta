<?php
namespace MediaWiki\Extension\DanteInbox\Bot;

use MediaWiki\Api\ApiBase;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Json\FormatJson;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\RequestTimeout\RequestTimeout;
use WikiPage;

/**
 * API module action=dantebot: the browser side of the bot interface.
 *   op=ask       store a question (and the current settings) in the page
 *   op=answer    send the conversation to the language model and store the answer
 *   op=settings  store changed settings
 *   op=models    list the model ids offered by the service
 * Every change is saved immediately as a normal revision of the page.
 */
class ApiDanteBot extends ApiBase {

  /**
   * Execute the requested operation.
   */
  public function execute() {
    $params = $this->extractRequestParams();
    $this->checkUserRightsAny( 'dantebot' );
    if ( $params['op'] === 'models' ) { $this->getResult()->addValue( null, $this->getModuleName(), [ 'models' => $this->models() ] ); return; }

    $title = Title::newFromText( (string)$params['title'] );  // bot page and permissions
    if ( $title === null || !$title->canExist() ) { $this->dieWithError( [ 'apierror-invalidtitle', wfEscapeWikiText( (string)$params['title'] ) ] ); }
    $page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
    $page->loadPageData( IDBAccessObject::READ_LATEST );
    $model = $page->exists() ? $page->getContentModel() : $title->getContentModel();
    if ( $model !== BotContent::MODEL ) { $this->dieWithError( [ 'danteinbox-bot-api-notbot', wfEscapeWikiText( $title->getPrefixedText() ) ], 'notbotpage' ); }
    $this->checkTitleUserPermissions( $title, $page->exists() ? [ 'edit' ] : [ 'edit', 'create' ] );
    $transcript = BotTranscript::fromContent( $page->exists() ? $page->getContent( RevisionRecord::RAW ) : null );
    if ( $transcript->getBroken() !== null ) { $this->dieWithError( [ 'danteinbox-bot-api-broken' ], 'brokenpage' ); }  // never overwrite unreadable text

    $settings = $params['settings'] !== null ? FormatJson::decode( $params['settings'], true ) : null;
    if ( $params['settings'] !== null && !is_array( $settings ) ) { $this->dieWithError( [ 'danteinbox-bot-api-badsettings' ], 'badsettings' ); }
    $result = match ( $params['op'] ) {
      'ask' => $this->ask( $page, $transcript, (string)$params['text'], $settings ),
      'answer' => $this->answer( $page ),
      'settings' => $this->settings( $page, $transcript, $settings ?? [] ),
    };
    $this->getResult()->addValue( null, $this->getModuleName(), $result );
  }

  /**
   * Store a question.
   *
   * @param WikiPage $page
   * @param BotTranscript $t
   * @param string $text
   * @param array|null $settings
   * @return array API result
   */
  private function ask( WikiPage $page, BotTranscript $t, string $text, ?array $settings ): array {
    $text = rtrim( str_replace( "\r\n", "\n", $text ) );
    if ( trim( $text ) === '' ) { $this->dieWithError( [ 'danteinbox-bot-api-empty' ], 'emptyquestion' ); }
    if ( mb_strlen( $text ) > BotTranscript::MAX_QUESTION ) { $this->dieWithError( [ 'danteinbox-bot-api-toolong', BotTranscript::MAX_QUESTION ], 'toolong' ); }
    if ( $settings !== null ) { $t->setSettings( $settings ); }
    $i = $t->addMessage( [ 'role' => 'user', 'content' => $text, 'user' => $this->getUser()->getName() ] );
    $revId = $this->save( $page, $t, 'DanteBot: question' );
    return [ 'index' => $i, 'html' => BotRenderer::message( $t->getMessages()[$i], $i, $this->getLanguage() ), 'stats' => $t->stats(), 'revid' => $revId ];
  }

  /**
   * Ask the language model for the answer to the pending question and store it.
   *
   * @param WikiPage $page
   * @return array API result
   */
  private function answer( WikiPage $page ): array {
    $t = BotTranscript::fromContent( $page->getContent( RevisionRecord::RAW ) );
    if ( !$t->isPending() ) { $this->dieWithError( [ 'danteinbox-bot-api-nothing' ], 'nothingtoanswer' ); }
    if ( $this->getUser()->pingLimiter( 'dantebot' ) ) { $this->dieWithError( 'apierror-ratelimited' ); }  // each answer costs money
    $timeout = (int)$this->getConfig()->get( 'DanteBotTimeout' );
    $rt = RequestTimeout::singleton();
    if ( $rt->getWallTimeLimit() !== INF && $rt->getWallTimeLimit() < $timeout + 30 ) { $rt->setWallTimeLimit( $timeout + 30 ); }  // long answers take minutes
    ignore_user_abort( true );  // the answer is stored even if the browser gives up
    try {
      $r = ( new ChatClient( $this->getConfig() ) )->chat( $t->apiMessages(), $t->getSettings() );
    } catch ( BotException $e ) {
      $this->dieWithError( [ 'danteinbox-bot-api-service', wfEscapeWikiText( $e->getMessage() ) ], 'serviceerror' );
    }
    $page->loadPageData( IDBAccessObject::READ_LATEST );  // re-read: the page may have changed while waiting
    $t = BotTranscript::fromContent( $page->getContent( RevisionRecord::RAW ) );
    $i = $t->addMessage( [ 'role' => 'assistant', 'content' => $r['content'], 'model' => $r['model'], 'usage' => $r['usage'], 'duration' => $r['duration'], 'finish_reason' => $r['finish_reason'] ] );
    $revId = $this->save( $page, $t, 'DanteBot: answer by ' . $r['model'] . ' (' . $r['usage']['total_tokens'] . ' tokens)' );
    return [ 'index' => $i, 'html' => BotRenderer::message( $t->getMessages()[$i], $i, $this->getLanguage() ), 'stats' => $t->stats(), 'revid' => $revId ];
  }

  /**
   * Store changed settings (no revision if nothing changed).
   *
   * @param WikiPage $page
   * @param BotTranscript $t
   * @param array $settings
   * @return array API result
   */
  private function settings( WikiPage $page, BotTranscript $t, array $settings ): array {
    $changed = $t->setSettings( $settings );
    $revId = $changed ? $this->save( $page, $t, 'DanteBot: settings changed' ) : $page->getLatest();
    return [ 'changed' => $changed, 'settings' => $t->getSettings(), 'revid' => $revId ];
  }

  /**
   * Model ids for the model field: configured ones first, then those offered by the service (cached for a day).
   *
   * @return string[]
   */
  private function models(): array {
    $config = $this->getConfig();
    $configured = array_values( (array)$config->get( 'DanteBotModels' ) );
    $client = new ChatClient( $config );
    if ( !$client->isConfigured() ) { return $configured; }
    $cache = MediaWikiServices::getInstance()->getMainWANObjectCache();
    $remote = $cache->getWithSetCallback( $cache->makeKey( 'dantebot-models', md5( (string)$config->get( 'DanteBotApiUrl' ) ) ), $cache::TTL_DAY, static function ( $old, &$ttl ) use ( $client ) {
      try {
        return $client->listModels();
      } catch ( BotException $e ) {
        $ttl = 300;  // retry soon
        return [];
      }
    } );
    return array_values( array_unique( array_merge( $configured, (array)$remote ) ) );
  }

  /**
   * Save the transcript as a new revision of the page.
   *
   * @param WikiPage $page
   * @param BotTranscript $t
   * @param string $summary
   * @return int Revision id
   */
  private function save( WikiPage $page, BotTranscript $t, string $summary ): int {
    $updater = $page->newPageUpdater( $this->getAuthority() );
    $updater->setContent( SlotRecord::MAIN, $t->toContent() );
    $rev = $updater->saveRevision( CommentStoreComment::newUnsavedComment( $summary ), $page->exists() ? EDIT_UPDATE : EDIT_NEW );
    if ( !$updater->wasSuccessful() ) { $this->dieStatus( $updater->getStatus() ); }
    return $rev ? $rev->getId() : $page->getLatest();  // null revision if unchanged
  }

  /** @return bool */
  public function mustBePosted() {
    return true;
  }

  /** @return bool */
  public function isWriteMode() {
    return true;
  }

  /** @return string */
  public function needsToken() {
    return 'csrf';
  }

  /** @return array */
  public function getAllowedParams() {
    return [
      'op' => [ ParamValidator::PARAM_TYPE => [ 'ask', 'answer', 'settings', 'models' ], ParamValidator::PARAM_REQUIRED => true ],
      'title' => [ ParamValidator::PARAM_TYPE => 'string' ],
      'text' => [ ParamValidator::PARAM_TYPE => 'text' ],
      'settings' => [ ParamValidator::PARAM_TYPE => 'text' ],
    ];
  }

  /** @return array */
  protected function getExamplesMessages() {
    return [ 'action=dantebot&op=ask&title=Bot:Test&text=Hello&token=123ABC' => 'apihelp-dantebot-example-ask', 'action=dantebot&op=answer&title=Bot:Test&token=123ABC' => 'apihelp-dantebot-example-answer' ];
  }
}

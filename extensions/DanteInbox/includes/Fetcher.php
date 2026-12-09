<?php
namespace MediaWiki\Extension\DanteInbox;

use MediaWiki\MediaWikiServices;
use MediaWiki\User\User;
use Throwable;

/**
 * Retrieves the mails of all configured accounts and stores them via PageWriter.
 * Used by the maintenance script (cron) and by the job (MediaWiki job queue).
 */
class Fetcher {

  /** Name of the database lock which prevents concurrent runs (cron and job queue) */
  private const LOCK = 'DanteInbox-fetch';

  /** Key part of the object stash entry holding the time of the last run */
  private const STASH_KEY = 'danteinbox-lastrun';

  /** @var callable Receives progress lines */
  private $log;

  /** @param callable|null $log Called with one string per progress line */
  public function __construct( ?callable $log = null ) {
    $this->log = $log ?? static function ( string $msg ) { wfDebugLog( 'DanteInbox', $msg ); };
  }

  /**
   * Fetch mails for every user who has configured accounts.
   *
   * @param bool $respectInterval Skip the run if the last run is more recent than $wgDanteInboxAutoFetchInterval (used by the job)
   * @param string|null $userName Restrict to this user
   * @return bool False if skipped because another run is active or the interval has not passed
   */
  public function run( bool $respectInterval = false, ?string $userName = null ): bool {
    $services = MediaWikiServices::getInstance();
    $stash = $services->getMainObjectStash();
    $key = $stash->makeKey( self::STASH_KEY );
    $interval = (int)$services->getMainConfig()->get( 'DanteInboxAutoFetchInterval' );
    if ( $respectInterval && time() - (int)$stash->get( $key ) < $interval ) { ( $this->log )( 'skipped: last run too recent' ); return false; }
    $dbw = $services->getConnectionProvider()->getPrimaryDatabase();
    if ( !$dbw->lock( self::LOCK, __METHOD__, 0 ) ) { ( $this->log )( 'skipped: another retrieval is running' ); return false; }
    try {
      $stash->set( $key, time(), $stash::TTL_MONTH );
      foreach ( $this->users( $userName ) as $user ) { $this->runForUser( $user ); }
    } finally {
      $dbw->unlock( self::LOCK, __METHOD__ );
    }
    return true;
  }

  /**
   * @param string|null $userName
   * @return User[] Users with a non-empty account preference and the right danteinbox
   */
  private function users( ?string $userName ): array {
    $services = MediaWikiServices::getInstance();
    $ids = $services->getConnectionProvider()->getReplicaDatabase()->newSelectQueryBuilder()->select( 'up_user' )->from( 'user_properties' )->where( [ 'up_property' => 'danteinbox-accounts' ] )->caller( __METHOD__ )->fetchFieldValues();
    $users = [];
    foreach ( $ids as $id ) {
      $user = $services->getUserFactory()->newFromId( (int)$id );
      if ( $userName !== null && $user->getName() !== $userName ) { continue; }
      if ( !$services->getPermissionManager()->userHasRight( $user, 'danteinbox' ) ) { ( $this->log )( "user {$user->getName()}: lacks right danteinbox, skipped" ); continue; }
      $users[] = $user;
    }
    return $users;
  }

  /**
   * Process all accounts of one user and record a status line in the user's hidden preference danteinbox-status.
   *
   * @param User $user
   */
  public function runForUser( User $user ): void {
    $services = MediaWikiServices::getInstance();
    $options = $services->getUserOptionsManager();
    $senders = self::parseSenders( (string)$options->getOption( $user, 'danteinbox-senders', '' ) );
    $writer = new PageWriter( $user );
    $report = [];
    foreach ( Account::parseAll( (string)$options->getOption( $user, 'danteinbox-accounts', '' ) ) as [ $number, $account ] ) {
      if ( is_string( $account ) ) { $report[] = "Account $number: not used, $account"; continue; }
      try { $report[] = $account->label() . ': ' . $this->runAccount( $account, $senders, $writer ); }
      catch ( Throwable $e ) { $report[] = $account->label() . ': ERROR ' . $e->getMessage(); }  // one broken account must not stop the others
    }
    $status = gmdate( 'Y-m-d H:i' ) . " UTC\n" . ( $report ? implode( "\n", $report ) : 'no active accounts' );  // one line per account, shown in the preferences
    ( $this->log )( "user {$user->getName()}: " . str_replace( "\n", '; ', $status ) );
    $options->setOption( $user, 'danteinbox-status', mb_strcut( $status, 0, 2000 ) );
    $options->saveOptions( $user );
  }

  /**
   * Process one account.
   *
   * @param Account $account
   * @param array $senders Accepted senders, empty for all
   * @param PageWriter $writer
   * @return string Summary for the status line
   * @throws MailException On connection level errors
   */
  private function runAccount( Account $account, array $senders, PageWriter $writer ): string {
    $config = MediaWikiServices::getInstance()->getMainConfig();
    $max = (int)$config->get( 'DanteInboxMaxMessagesPerRun' );
    $client = MailClient::forAccount( $account, (bool)$config->get( 'DanteInboxVerifyTLS' ), (int)$config->get( 'DanteInboxTimeout' ), $config->get( 'DanteInboxProcessedMailbox' ) );
    $imported = 0;
    $failed = [];
    try {
      $client->connect();
      $client->setSenderHint( $senders );
      foreach ( $client->listIds() as $id ) {
        if ( $imported >= $max ) { break; }  // remaining mails are taken next time
        if ( $senders ) {  // exact sender check on the header only, so non-matching mails are not downloaded
          [ , $from ] = MimeMessage::parse( $client->fetchHeader( $id ) )->getFrom();
          if ( !self::senderMatches( $from, $senders ) ) { continue; }
        }
        $mail = MimeMessage::parse( $client->fetchMessage( $id ) );
        try { $title = $writer->store( $mail, $account ); }
        catch ( Throwable $e ) { $failed[] = "#$id: " . $e->getMessage(); ( $this->log )( $account->label() . " message $id: " . $e->getMessage() ); continue; }  // keep the mail on the server for a later attempt
        $client->markProcessed( $id );
        $imported++;
        ( $this->log )( $account->label() . ' imported ' . $title->getPrefixedText() );
      }
    } finally {
      $client->disconnect();
    }
    return "$imported imported" . ( $failed ? '; FAILED ' . implode( ', ', $failed ) : '' );
  }

  /**
   * @param string $text Preference value: addresses separated by blanks (commas and semicolons are tolerated)
   * @return array Lower case entries
   */
  public static function parseSenders( string $text ): array {
    return array_values( array_unique( array_map( 'strtolower', preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY ) ) ) );
  }

  /**
   * @param string $address Lower case sender address
   * @param array $senders Lower case addresses or @domain entries
   * @return bool
   */
  public static function senderMatches( string $address, array $senders ): bool {
    foreach ( $senders as $s ) {
      if ( $address === $s || ( str_starts_with( $s, '@' ) && str_ends_with( $address, $s ) ) ) { return true; }
    }
    return false;
  }
}

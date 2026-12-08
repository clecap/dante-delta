<?php
namespace MediaWiki\Extension\DanteInbox;

use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\User\User;
use Skin;

/**
 * Hook handlers of DanteInbox.
 */
class Hooks {

  /** Preferences section of all DanteInbox fields: tab DanteWiki, subsection Email */
  private const SECTION = 'dante/danteinbox-email';

  /**
   * Adds the subsection Email to the preferences tab DanteWiki: a repeatable form block per account, the sender list and the status of the last run.
   *
   * @param User $user
   * @param array &$preferences
   */
  public static function onGetPreferences( $user, &$preferences ) {
    $services = MediaWikiServices::getInstance();
    if ( !$services->getPermissionManager()->userHasRight( $user, 'danteinbox' ) ) { return; }
    $lookup = $services->getUserOptionsLookup();
    $p = 'danteinbox-prefs-';  // message prefix

    $preferences['danteinbox-accounts'] = [  // one fieldset per account, with add and remove buttons
      'class' => AccountsCloner::class, 'section' => self::SECTION,  // core cloner with a create button that adds exactly one row 'cssclass' => 'danteinbox-accounts',
      'label-message' => "{$p}accounts", 'help-message' => "{$p}accounts-help",
      'row-legend' => "{$p}account-legend", 'create-button-message' => "{$p}account-add", 'delete-button-message' => "{$p}account-remove",
      'default' => AccountsFilter::rowsForForm( (string)$lookup->getOption( $user, 'danteinbox-accounts', '' ) ),  // set here, so the stored value is shown without passwords
      'filter' => new AccountsFilter( $user ),  // JSON storage, keeps stored passwords
      'validation-callback' => [ self::class, 'validateAccounts' ],
      'fields' => [
        'name'     => [ 'type' => 'text',     'label-message' => "{$p}name",     'help-message' => "{$p}name-help",     'placeholder-message' => "{$p}name-placeholder", 'maxlength' => 80 ],
        'enabled'  => [ 'type' => 'check',    'label-message' => "{$p}enabled",  'help-message' => "{$p}enabled-help",  'default' => true ],
        'type'     => [ 'type' => 'select',   'label-message' => "{$p}type",     'help-message' => "{$p}type-help",     'options-messages' => [ "{$p}type-imap" => 'imap', "{$p}type-pop3" => 'pop3' ], 'default' => 'imap' ],
        'security' => [ 'type' => 'select',   'label-message' => "{$p}security", 'help-message' => "{$p}security-help", 'options-messages' => [ "{$p}security-tls" => 'tls', "{$p}security-starttls" => 'starttls', "{$p}security-plain" => 'plain' ], 'default' => 'tls' ],
        'host'     => [ 'type' => 'text',     'label-message' => "{$p}host",     'help-message' => "{$p}host-help",     'placeholder-message' => "{$p}host-placeholder", 'required' => true ],
        'port'     => [ 'type' => 'int',      'label-message' => "{$p}port",     'help-message' => "{$p}port-help",     'placeholder-message' => "{$p}port-placeholder", 'min' => 1, 'max' => 65535 ],
        'username' => [ 'type' => 'text',     'label-message' => "{$p}username", 'help-message' => "{$p}username-help", 'required' => true, 'autocomplete' => 'off' ],
        'password' => [ 'type' => 'password', 'label-message' => "{$p}password", 'help-message' => "{$p}password-help", 'autocomplete' => 'new-password' ],  // never prefilled; empty keeps the stored one
        'mailbox'  => [ 'type' => 'text',     'label-message' => "{$p}mailbox",  'help-message' => "{$p}mailbox-help",  'placeholder' => 'INBOX', 'hide-if' => [ '!==', 'type', 'imap' ] ],
      ],
    ];

    $preferences['danteinbox-senders'] = [  // one tag per address
      'type' => 'tagmultiselect', 'section' => self::SECTION, 'allowArbitrary' => true,
      'label-message' => "{$p}senders", 'help-message' => "{$p}senders-help", 'placeholder' => wfMessage( "{$p}senders-placeholder" )->text(),
      'default' => ( new SendersFilter() )->filterForForm( $lookup->getOption( $user, 'danteinbox-senders', '' ) ),
      'filter' => SendersFilter::class,
      'validation-callback' => [ self::class, 'validateSenders' ],
    ];

    $preferences['danteinbox-status'] = [ 'type' => 'api' ];  // written by the fetcher, not editable
    $status = trim( (string)$lookup->getOption( $user, 'danteinbox-status', '' ) );
    $preferences['danteinbox-status-display'] = [
      'type' => 'info', 'section' => self::SECTION, 'label-message' => "{$p}status", 'raw' => true,
      'default' => $status !== '' ? implode( '<br>', array_map( 'htmlspecialchars', explode( "\n", $status ) ) ) : wfMessage( "{$p}status-none" )->escaped(),  // one line per account
    ];
  }

  /**
   * Validation of the account rows as a whole (single fields are validated by their own field definitions).
   *
   * @param array|mixed $rows
   * @param array $allData
   * @return bool|string True if valid, else the error message
   */
  public static function validateAccounts( $rows, $allData ) {
    if ( !is_array( $rows ) ) { return true; }
    $errors = [];
    $n = 0;
    foreach ( $rows as $row ) {
      $n++;
      $err = is_array( $row ) ? Account::checkRow( $row ) : null;
      if ( $err !== null ) { $errors[] = wfMessage( 'danteinbox-prefs-invalid-account', $n, $err )->escaped(); }
    }
    return $errors ? implode( '<br>', $errors ) : true;
  }

  /**
   * Validation of the sender list: each entry must look like an email address or @domain.
   *
   * @param string|null $value Newline separated
   * @param array $allData
   * @return bool|string
   */
  public static function validateSenders( $value, $allData ) {
    $bad = array_filter( Fetcher::parseSenders( (string)$value ), static fn ( $s ) => !preg_match( '/^[^@\s]*@[^@\s]+\.[^@\s]+$/', $s ) );
    return $bad ? wfMessage( 'danteinbox-prefs-invalid-senders', implode( ', ', $bad ), count( $bad ) )->escaped() : true;
  }

  /**
   * Adds the styles of the preferences form on Special:Preferences, and implements the MediaWiki based periodic retrieval:
   * queue a fetch job at most once per $wgDanteInboxAutoFetchInterval. The job runs through the job queue ($wgJobRunRate or runJobs.php);
   * the job itself re-checks the interval persistently.
   *
   * @param OutputPage $out
   * @param Skin $skin
   */
  public static function onBeforePageDisplay( $out, $skin ) {
    if ( $out->getTitle() && $out->getTitle()->isSpecial( 'Preferences' ) ) {
      $out->addModuleStyles( 'ext.danteInbox.preferences' );     // nicer account blocks
      $out->addModules( 'ext.danteInbox.preferences.js' );       // "Add an email account" button
    }
    $services = MediaWikiServices::getInstance();
    $interval = (int)$services->getMainConfig()->get( 'DanteInboxAutoFetchInterval' );
    if ( $interval <= 0 ) { return; }  // automatic mechanism disabled
    $cache = $services->getObjectCacheFactory()->getLocalClusterInstance();
    $key = $cache->makeKey( 'danteinbox-autofetch' );
    if ( $cache->get( $key ) !== false ) { return; }  // queued recently
    $cache->set( $key, time(), $interval );
    $services->getJobQueueGroup()->lazyPush( new FetchJob() );
  }
}

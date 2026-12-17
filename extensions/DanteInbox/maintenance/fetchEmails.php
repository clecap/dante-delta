<?php
/**
 * Retrieve emails of all DanteInbox accounts and store them as wiki pages. Meant to be called by cron (see README.md).
 * Usage: php extensions/DanteInbox/maintenance/fetchEmails.php [--user=Name]
 */

use MediaWiki\Extension\DanteInbox\Fetcher;
use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' ) ?: __DIR__ . '/../../..';  // wiki root
require_once "$IP/maintenance/Maintenance.php";

/** Maintenance script for the cron based retrieval. */
class DanteInboxFetchEmails extends Maintenance {

  /** Define description and options. */
  public function __construct() {
    parent::__construct();
    $this->addDescription( 'Retrieve emails from the IMAP/POP3 accounts configured in the DanteInbox preferences and store them in namespace Email' );
    $this->addOption( 'user', 'Only process the accounts of this user', false, true );
    $this->requireExtension( 'DanteInbox' );
  }

  /** Run the retrieval. */
  public function execute() {
    $ok = ( new Fetcher( fn ( string $msg ) => $this->output( "$msg\n" ) ) )->run( false, $this->getOption( 'user' ) );
    if ( !$ok ) { $this->fatalError( 'Retrieval not performed' ); }
  }
}

$maintClass = DanteInboxFetchEmails::class;
require_once RUN_MAINTENANCE_IF_MAIN;

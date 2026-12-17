<?php
namespace MediaWiki\Extension\DanteInbox;

use GenericParameterJob;
use Job;

/**
 * Job which retrieves the emails of all users; queued periodically by Hooks::onBeforePageDisplay.
 */
class FetchJob extends Job implements GenericParameterJob {

  /** @param array $params Unused */
  public function __construct( array $params = [] ) {
    parent::__construct( 'danteInboxFetch', $params );
    $this->removeDuplicates = true;  // at most one pending fetch job
  }

  /** @inheritDoc */
  public function run() {
    ( new Fetcher() )->run( true );
    return true;  // errors are recorded per user and must not cause job retries
  }
}

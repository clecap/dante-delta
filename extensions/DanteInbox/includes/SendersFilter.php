<?php
namespace MediaWiki\Extension\DanteInbox;

use MediaWiki\Preferences\Filter;

/**
 * Converts the sender list between storage (blank separated, as specified) and the tag field of the form (newline separated).
 */
class SendersFilter implements Filter {

  /** @param mixed $value Stored value @return string Newline separated */
  public function filterForForm( $value ) {
    return implode( "\n", Fetcher::parseSenders( (string)$value ) );
  }

  /** @param mixed $value Newline separated value from the form @return string Blank separated */
  public function filterFromForm( $value ) {
    return implode( ' ', Fetcher::parseSenders( (string)$value ) );
  }
}

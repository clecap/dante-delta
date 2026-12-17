<?php
namespace MediaWiki\Extension\DanteInbox;

use MediaWiki\MediaWikiServices;
use MediaWiki\Preferences\Filter;
use MediaWiki\User\UserIdentity;

/**
 * Converts the preference danteinbox-accounts between its stored form (JSON) and the rows of the cloner field in the preferences form.
 * Passwords are never sent to the browser; an empty password field keeps the stored password of the same account.
 */
class AccountsFilter implements Filter {

  /** @param UserIdentity $user Owner of the preferences, needed to look up the stored passwords */
  public function __construct( private UserIdentity $user ) {
  }

  /**
   * Rows for the form, without passwords.
   *
   * @param mixed $value Stored value
   * @return array
   */
  public function filterForForm( $value ) {
    return self::rowsForForm( is_string( $value ) ? $value : '' );
  }

  /**
   * @param string $stored Stored preference value
   * @return array Rows for the form, passwords removed
   */
  public static function rowsForForm( string $stored ): array {
    return array_map( static fn ( $r ) => [ 'password' => '' ] + $r, Account::rowsFromPreference( $stored ) );  // + keeps the left value, so the password is blanked
  }

  /**
   * JSON for storage; empty password fields take the stored password of the account with the same type, server and user name.
   *
   * @param mixed $value Rows from the cloner field
   * @return string
   */
  public function filterFromForm( $value ) {
    if ( !is_array( $value ) ) { return is_string( $value ) ? $value : ''; }  // not from our form, leave unchanged
    $stored = (string)MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->user, 'danteinbox-accounts', '' );
    $old = [];
    foreach ( Account::rowsFromPreference( $stored ) as $r ) { $old[self::matchKey( $r )] ??= $r['password']; }
    $rows = [];
    foreach ( $value as $row ) {
      $row = Account::normalizeRow( $row );
      if ( $row === null || ( $row['host'] === '' && $row['username'] === '' && $row['password'] === '' ) ) { continue; }  // drop empty rows
      if ( $row['password'] === '' ) { $row['password'] = $old[self::matchKey( $row )] ?? ''; }  // keep the stored password
      if ( $row['type'] === 'pop3' ) { $row['mailbox'] = ''; }  // only meaningful for IMAP
      $rows[] = $row;
    }
    return $rows ? json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
  }

  /**
   * @param array $row Normalized row
   * @return string Identification of an account for keeping its password
   */
  private static function matchKey( array $row ): string {
    return $row['type'] . '|' . strtolower( $row['host'] ) . '|' . $row['username'];
  }
}

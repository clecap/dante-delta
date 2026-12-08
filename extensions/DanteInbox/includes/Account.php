<?php
namespace MediaWiki\Extension\DanteInbox;

/**
 * One mail account as configured by a user in the preference danteinbox-accounts.
 *
 * The preference stores a JSON list of rows as produced by the preferences form:
 *   { name, enabled, type: imap|pop3, security: tls|starttls|plain, host, port, username, password, mailbox }
 * Values written by the first version (one account per line: protocol host[:port] username password [mailbox]) are still understood.
 */
class Account {

  /** protocol name => [ isImap, security mode, default port ]; security mode is one of tls, starttls, plain */
  private const PROTOCOLS = [
    'imaps'      => [ true,  'tls',      993 ],
    'imap'       => [ true,  'starttls', 143 ],
    'imap-plain' => [ true,  'plain',    143 ],
    'pop3s'      => [ false, 'tls',      995 ],
    'pop3'       => [ false, 'starttls', 110 ],
    'pop3-plain' => [ false, 'plain',    110 ],
  ];

  /**
   * @param string $protocol One of the keys of PROTOCOLS
   * @param string $host Host name of the mail server
   * @param int $port TCP port
   * @param string $user Login name
   * @param string $password Login password
   * @param string $mailbox IMAP mailbox to be read (ignored for POP3)
   * @param string $name Optional name given by the user
   */
  public function __construct( public readonly string $protocol, public readonly string $host, public readonly int $port, public readonly string $user, public readonly string $password, public readonly string $mailbox, public readonly string $name = '' ) {
  }

  /** @return bool True for IMAP accounts, false for POP3 accounts */
  public function isImap(): bool {
    return self::PROTOCOLS[$this->protocol][0];
  }

  /** @return string Security mode: tls, starttls or plain */
  public function security(): string {
    return self::PROTOCOLS[$this->protocol][1];
  }

  /** @return string Human readable identification of the account which does not reveal the password */
  public function label(): string {
    $tech = "{$this->protocol}://{$this->user}@{$this->host}:{$this->port}" . ( $this->isImap() ? "/{$this->mailbox}" : '' );
    return $this->name !== '' ? "{$this->name} ($tech)" : $tech;
  }

  /**
   * @param bool $isImap
   * @param string $security tls, starttls or plain
   * @return int Standard port
   */
  public static function defaultPort( bool $isImap, string $security ): int {
    foreach ( self::PROTOCOLS as [ $imap, $sec, $port ] ) { if ( $imap === $isImap && $sec === $security ) { return $port; } }
    return $isImap ? 993 : 995;
  }

  /**
   * Rows (as used by the preferences form and stored as JSON) from the stored preference value.
   *
   * @param string $value Stored preference value: JSON, or the line format of the first version
   * @return array List of rows
   */
  public static function rowsFromPreference( string $value ): array {
    $value = trim( $value );
    if ( $value === '' ) { return []; }
    $json = json_decode( $value, true );
    if ( is_array( $json ) ) { return array_values( array_filter( array_map( [ self::class, 'normalizeRow' ], $json ) ) ); }
    $rows = [];  // legacy line format; invalid lines are dropped
    foreach ( preg_split( '/\r\n|\r|\n/', $value ) as $line ) {
      $line = trim( $line );
      if ( $line === '' || str_starts_with( $line, '#' ) ) { continue; }
      try { $rows[] = self::parseLine( $line )->toRow(); } catch ( MailException $e ) { }
    }
    return $rows;
  }

  /**
   * Bring a row into canonical form (all keys present, strings trimmed).
   *
   * @param mixed $row
   * @return array|null Null if it is no array
   */
  public static function normalizeRow( $row ): ?array {
    if ( !is_array( $row ) ) { return null; }
    $s = static fn ( $k ) => is_scalar( $row[$k] ?? null ) ? trim( (string)$row[$k] ) : '';
    return [
      'name'     => $s( 'name' ),
      'enabled'  => !array_key_exists( 'enabled', $row ) || (bool)$row['enabled'],  // missing means enabled
      'type'     => $s( 'type' ) === 'pop3' ? 'pop3' : 'imap',
      'security' => in_array( $s( 'security' ), [ 'tls', 'starttls', 'plain' ], true ) ? $s( 'security' ) : 'tls',
      'host'     => $s( 'host' ),
      'port'     => $s( 'port' ),
      'username' => $s( 'username' ),
      'password' => is_scalar( $row['password'] ?? null ) ? (string)$row['password'] : '',  // passwords are not trimmed
      'mailbox'  => $s( 'mailbox' ),
    ];
  }

  /** @return array This account as a row */
  public function toRow(): array {
    return [ 'name' => $this->name, 'enabled' => true, 'type' => $this->isImap() ? 'imap' : 'pop3', 'security' => $this->security(), 'host' => $this->host, 'port' => $this->port === self::defaultPort( $this->isImap(), $this->security() ) ? '' : (string)$this->port, 'username' => $this->user, 'password' => $this->password, 'mailbox' => $this->isImap() && $this->mailbox !== 'INBOX' ? $this->mailbox : '' ];
  }

  /**
   * Build an account from a row.
   *
   * @param array $row
   * @return Account
   * @throws MailException If the row is invalid
   */
  public static function fromRow( array $row ): Account {
    $row = self::normalizeRow( $row );
    $isImap = $row['type'] === 'imap';
    $protocol = array_search( [ $isImap, $row['security'] ], array_map( static fn ( $p ) => [ $p[0], $p[1] ], self::PROTOCOLS ), true );
    $port = $row['port'] === '' ? self::defaultPort( $isImap, $row['security'] ) : ( ctype_digit( $row['port'] ) ? (int)$row['port'] : -1 );
    if ( $row['username'] === '' ) { throw new MailException( 'the user name is missing' ); }
    if ( $row['password'] === '' ) { throw new MailException( 'the password is missing' ); }
    return self::make( $protocol, $row['host'], $port, $row['username'], $row['password'], $isImap && $row['mailbox'] !== '' ? $row['mailbox'] : 'INBOX', $row['name'] );
  }

  /**
   * Check a row as entered in the form; the password may be empty since a stored password is kept.
   *
   * @param array $row
   * @return string|null Error message, or null if fine
   */
  public static function checkRow( array $row ): ?string {
    $row = self::normalizeRow( $row );
    if ( $row['password'] === '' ) { $row['password'] = 'placeholder'; }
    try { self::fromRow( $row ); return null; } catch ( MailException $e ) { return $e->getMessage(); }
  }

  /**
   * Enabled accounts of the stored preference value, for the fetcher.
   *
   * @param string $value Stored preference value
   * @return array List of [ int number (1-based position in the form), Account|string ] where a string is an error message
   */
  public static function parseAll( string $value ): array {
    $result = [];
    foreach ( self::rowsFromPreference( $value ) as $i => $row ) {
      if ( !$row['enabled'] ) { continue; }  // switched off by the user
      try { $result[] = [ $i + 1, self::fromRow( $row ) ]; }
      catch ( MailException $e ) { $result[] = [ $i + 1, ( $row['name'] !== '' ? "{$row['name']}: " : '' ) . $e->getMessage() ]; }
    }
    return $result;
  }

  /**
   * Parse one line of the legacy line format: protocol host[:port] username password [mailbox]
   *
   * @param string $line A non-empty, non-comment line
   * @return Account
   * @throws MailException If the line is malformed
   */
  public static function parseLine( string $line ): Account {
    preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"|(\S+)/', $line, $m, PREG_SET_ORDER );  // tokens: quoted strings or runs of non-blanks
    $tok = array_map( static fn ( $x ) => ( isset( $x[2] ) && $x[2] !== '' ) ? $x[2] : preg_replace( '/\\\\(.)/', '$1', $x[1] ), $m );  // unescape quoted tokens
    if ( count( $tok ) < 4 || count( $tok ) > 5 ) { throw new MailException( 'expected: protocol host[:port] username password [mailbox]' ); }
    $protocol = strtolower( $tok[0] );
    if ( !isset( self::PROTOCOLS[$protocol] ) ) { throw new MailException( "unknown protocol '$tok[0]'" ); }
    $host = $tok[1];
    $port = self::PROTOCOLS[$protocol][2];
    if ( preg_match( '/^(.+):(\d{1,5})$/', $host, $hm ) ) { $host = $hm[1]; $port = (int)$hm[2]; }  // explicit port
    if ( isset( $tok[4] ) && !self::PROTOCOLS[$protocol][0] ) { throw new MailException( 'a mailbox can only be given for IMAP accounts' ); }
    return self::make( $protocol, $host, $port, $tok[2], $tok[3], $tok[4] ?? 'INBOX', '' );
  }

  /**
   * Validate the parts and build the account.
   *
   * @param string $protocol
   * @param string $host
   * @param int $port
   * @param string $user
   * @param string $password
   * @param string $mailbox
   * @param string $name
   * @return Account
   * @throws MailException
   */
  private static function make( string $protocol, string $host, int $port, string $user, string $password, string $mailbox, string $name ): Account {
    $host = trim( $host, '[] ' );  // allow [ipv6] notation
    if ( $host === '' ) { throw new MailException( 'the server name is missing' ); }
    if ( !preg_match( '/^[A-Za-z0-9.\-:]+$/', $host ) ) { throw new MailException( "invalid server name '$host'" ); }
    if ( $port < 1 || $port > 65535 ) { throw new MailException( 'the port must be a number between 1 and 65535' ); }
    foreach ( [ $user, $password, $mailbox ] as $v ) {  // CR, LF and NUL would allow command injection into the protocol
      if ( preg_match( '/[\r\n\0]/', $v ) ) { throw new MailException( 'control characters are not allowed' ); }
    }
    return new Account( $protocol, $host, $port, $user, $password, $mailbox, $name );
  }
}

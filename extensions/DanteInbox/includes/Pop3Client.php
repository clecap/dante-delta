<?php
namespace MediaWiki\Extension\DanteInbox;

/**
 * Minimal POP3 client (RFC 1939, STLS from RFC 2595) with the operations needed by DanteInbox.
 * Messages are addressed by their message number within the session; DELE only takes effect at QUIT.
 */
class Pop3Client extends MailClient {

  /** @inheritDoc */
  public function connect(): void {
    $sec = $this->account->security();
    $this->open( $sec === 'tls' );
    $this->expectOk( $this->readLine(), 'greeting' );
    if ( $sec === 'starttls' ) {  // upgrade the plain connection
      $this->command( 'STLS', 'STLS (server may not support it; use pop3s or pop3-plain)' );
      $this->enableTls();
    }
    $this->command( 'USER ' . $this->account->user, 'USER' );
    $this->command( 'PASS ' . $this->account->password, 'PASS' );  // label hides the password in errors
  }

  /** @inheritDoc */
  public function listIds(): array {
    $this->command( 'LIST', 'LIST' );
    $ids = [];
    foreach ( explode( "\n", $this->readMultiline() ) as $line ) { if ( preg_match( '/^(\d+)\s/', $line, $m ) ) { $ids[] = (int)$m[1]; } }
    return $ids;
  }

  /** @inheritDoc */
  public function fetchHeader( int $id ): string {
    try { $this->command( "TOP $id 0", 'TOP' ); }  // TOP is optional in POP3
    catch ( MailException $e ) { return $this->fetchMessage( $id ); }
    return $this->readMultiline();
  }

  /** @inheritDoc */
  public function fetchMessage( int $id ): string {
    $this->command( "RETR $id", 'RETR' );
    return $this->readMultiline();
  }

  /** @inheritDoc */
  public function markProcessed( int $id ): void {
    $this->command( "DELE $id", 'DELE' );
  }

  /** @inheritDoc */
  public function disconnect(): void {
    if ( $this->stream ) {
      try { $this->command( 'QUIT', 'QUIT' ); } catch ( MailException $e ) { }  // without QUIT the deletions are rolled back by the server
    }
    $this->close();
  }

  /**
   * @param string $cmd Command line without CRLF
   * @param string $label Name used in error messages (never contains credentials)
   * @return string The status line
   * @throws MailException
   */
  private function command( string $cmd, string $label ): string {
    $this->write( "$cmd\r\n" );
    return $this->expectOk( $this->readLine(), $label );
  }

  /**
   * @param string $line Status line from the server
   * @param string $label
   * @return string The line
   * @throws MailException If it is not +OK
   */
  private function expectOk( string $line, string $label ): string {
    if ( !str_starts_with( $line, '+OK' ) ) { throw new MailException( "POP3 $label failed: " . substr( trim( $line ), 0, 300 ) ); }
    return $line;
  }

  /** @return string Body of a multi-line response, dot-unstuffed, with CRLF line ends. @throws MailException */
  private function readMultiline(): string {
    $lines = [];
    while ( true ) {
      $line = $this->readLine();
      if ( $line === ".\r\n" || $line === ".\n" ) { break; }  // terminating line
      if ( str_starts_with( $line, '..' ) ) { $line = substr( $line, 1 ); }  // byte stuffing
      $lines[] = $line;
    }
    return implode( '', $lines );
  }
}

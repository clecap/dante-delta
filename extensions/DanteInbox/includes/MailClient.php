<?php
namespace MediaWiki\Extension\DanteInbox;

/**
 * Common socket handling of the IMAP and POP3 clients.
 * The clients are implemented on plain sockets since PHP 8.4 no longer bundles ext-imap.
 */
abstract class MailClient {

  /** @var resource|null The connection to the server */
  protected $stream = null;

  /**
   * @param Account $account Account to connect to
   * @param bool $verifyTls Whether TLS certificates are verified
   * @param int $timeout Network timeout in seconds
   */
  public function __construct( protected Account $account, protected bool $verifyTls = true, protected int $timeout = 30 ) {
  }

  /**
   * Create the right client for an account.
   *
   * @param Account $account
   * @param bool $verifyTls
   * @param int $timeout
   * @param string $processedMailbox IMAP mailbox for processed mails
   * @return MailClient
   */
  public static function forAccount( Account $account, bool $verifyTls, int $timeout, string $processedMailbox ): MailClient {
    return $account->isImap() ? new ImapClient( $account, $verifyTls, $timeout, $processedMailbox ) : new Pop3Client( $account, $verifyTls, $timeout );
  }

  /** Connect, (STARTTLS,) authenticate and select the mailbox. @throws MailException */
  abstract public function connect(): void;

  /** @return array Identifiers (IMAP UIDs or POP3 message numbers) of the messages available, in server order. @throws MailException */
  abstract public function listIds(): array;

  /** @param int $id @return string Raw header block of a message. @throws MailException */
  abstract public function fetchHeader( int $id ): string;

  /** @param int $id @return string Complete raw message. @throws MailException */
  abstract public function fetchMessage( int $id ): string;

  /** Move (IMAP) or delete (POP3) a successfully processed message. @param int $id @throws MailException */
  abstract public function markProcessed( int $id ): void;

  /** Log out (POP3: this commits the deletions) and close the connection; never throws. */
  abstract public function disconnect(): void;

  /**
   * Restrict the listed messages to these senders, where the server is able to do so (IMAP SEARCH).
   * The caller still has to check the senders exactly.
   *
   * @param array $senders Lower case addresses or @domain entries
   */
  public function setSenderHint( array $senders ): void {
  }

  /**
   * Open the TCP connection, with implicit TLS if requested.
   *
   * @param bool $implicitTls
   * @throws MailException
   */
  protected function open( bool $implicitTls ): void {
    $host = $this->account->host;
    $ctx = stream_context_create( [ 'ssl' => [ 'verify_peer' => $this->verifyTls, 'verify_peer_name' => $this->verifyTls, 'allow_self_signed' => !$this->verifyTls, 'peer_name' => $host, 'SNI_enabled' => true ] ] );
    $target = ( $implicitTls ? 'tls' : 'tcp' ) . '://' . ( str_contains( $host, ':' ) ? "[$host]" : $host ) . ':' . $this->account->port;  // bracket IPv6 literals
    $errno = 0;
    $errstr = '';
    $stream = @stream_socket_client( $target, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx );
    if ( !$stream ) { throw new MailException( "cannot connect to {$host}:{$this->account->port}: $errstr ($errno)" ); }
    stream_set_timeout( $stream, $this->timeout );
    $this->stream = $stream;
  }

  /** Upgrade the open connection to TLS (after STARTTLS / STLS). @throws MailException */
  protected function enableTls(): void {
    if ( @stream_socket_enable_crypto( $this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ) !== true ) { throw new MailException( 'TLS negotiation failed' ); }
  }

  /** @return string One line including its line terminator. @throws MailException */
  protected function readLine(): string {
    $line = fgets( $this->stream );
    if ( $line === false ) { throw new MailException( stream_get_meta_data( $this->stream )['timed_out'] ? 'timeout while reading from server' : 'connection closed by server' ); }
    return $line;
  }

  /** @param int $n @return string Exactly $n bytes. @throws MailException */
  protected function readBytes( int $n ): string {
    $buf = '';
    while ( strlen( $buf ) < $n ) {  // fread may return less than requested on network streams
      $chunk = fread( $this->stream, min( 65536, $n - strlen( $buf ) ) );
      if ( $chunk === false || ( $chunk === '' && feof( $this->stream ) ) ) { throw new MailException( 'connection closed while reading data' ); }
      if ( $chunk === '' && stream_get_meta_data( $this->stream )['timed_out'] ) { throw new MailException( 'timeout while reading data' ); }
      $buf .= $chunk;
    }
    return $buf;
  }

  /** @param string $data Data to send completely. @throws MailException */
  protected function write( string $data ): void {
    while ( $data !== '' ) {  // fwrite may write partially
      $n = @fwrite( $this->stream, $data );
      if ( $n === false || $n === 0 ) { throw new MailException( 'cannot write to server' ); }
      $data = substr( $data, $n );
    }
  }

  /** Close the socket if open. */
  protected function close(): void {
    if ( $this->stream ) { @fclose( $this->stream ); }
    $this->stream = null;
  }
}

<?php
namespace MediaWiki\Extension\DanteInbox;

/**
 * Minimal IMAP4rev1 client (RFC 3501) with the operations needed by DanteInbox.
 * All message addressing is done by UID.
 */
class ImapClient extends MailClient {

  /** @var int Counter for command tags */
  private int $tagNo = 0;

  /** @var array Upper case capabilities announced by the server */
  private array $caps = [];

  /** @var string|null Resolved name of the mailbox for processed mails, null until first needed */
  private ?string $processedMailbox = null;

  /** @var array Sender restriction for the server side search */
  private array $senderHint = [];

  /**
   * @param Account $account
   * @param bool $verifyTls
   * @param int $timeout
   * @param string $processedName Name of the mailbox for processed mails
   */
  public function __construct( Account $account, bool $verifyTls = true, int $timeout = 30, private string $processedName = 'dantewiki-processed' ) {
    parent::__construct( $account, $verifyTls, $timeout );
  }

  /** @inheritDoc */
  public function connect(): void {
    $sec = $this->account->security();
    $this->open( $sec === 'tls' );
    [ $greeting ] = $this->readResponse();
    if ( !preg_match( '/^\* (OK|PREAUTH)\b/i', $greeting, $gm ) ) { throw new MailException( 'unexpected IMAP greeting: ' . substr( $greeting, 0, 200 ) ); }
    $this->loadCapabilities();
    if ( $sec === 'starttls' ) {  // upgrade the plain connection
      if ( !in_array( 'STARTTLS', $this->caps, true ) ) { throw new MailException( 'server does not offer STARTTLS; use imaps or imap-plain' ); }
      $this->command( 'STARTTLS', 'STARTTLS' );
      $this->enableTls();
      $this->loadCapabilities();  // capabilities must be re-read after TLS
    }
    if ( strtoupper( $gm[1] ) !== 'PREAUTH' ) { $this->login(); }
    $this->loadCapabilities();  // capabilities may change after authentication
    $this->command( 'SELECT ' . $this->quoteMailbox( $this->account->mailbox ), 'SELECT' );
  }

  /** @inheritDoc */
  public function setSenderHint( array $senders ): void {
    $this->senderHint = array_values( $senders );
  }

  /** @inheritDoc */
  public function listIds(): array {
    $criteria = 'ALL';
    if ( $this->senderHint ) {  // build OR FROM a OR FROM b FROM c (substring search; exact check is done by the caller)
      $terms = array_map( fn ( $s ) => 'FROM ' . $this->quote( $s ), $this->senderHint );
      $criteria = array_pop( $terms );
      while ( $terms ) { $criteria = 'OR ' . array_pop( $terms ) . ' ' . $criteria; }
    }
    $ids = [];
    foreach ( $this->command( "UID SEARCH $criteria", 'SEARCH' ) as [ $text ] ) {
      if ( preg_match( '/^\* SEARCH\b(.*)$/i', $text, $m ) ) { foreach ( preg_split( '/\s+/', trim( $m[1] ), -1, PREG_SPLIT_NO_EMPTY ) as $uid ) { $ids[] = (int)$uid; } }
    }
    sort( $ids );  // oldest first
    return $ids;
  }

  /** @inheritDoc */
  public function fetchHeader( int $id ): string {
    return $this->fetchLiteral( $id, 'BODY.PEEK[HEADER]' );
  }

  /** @inheritDoc */
  public function fetchMessage( int $id ): string {
    return $this->fetchLiteral( $id, 'BODY.PEEK[]' );
  }

  /** @inheritDoc */
  public function markProcessed( int $id ): void {
    $target = $this->quoteMailbox( $this->processedMailbox() );
    if ( in_array( 'MOVE', $this->caps, true ) ) { $this->command( "UID MOVE $id $target", 'MOVE' ); return; }  // RFC 6851
    $this->command( "UID COPY $id $target", 'COPY' );  // fallback: copy, flag deleted, expunge
    $this->command( "UID STORE $id +FLAGS.SILENT (\\Deleted)", 'STORE' );
    $this->command( in_array( 'UIDPLUS', $this->caps, true ) ? "UID EXPUNGE $id" : 'EXPUNGE', 'EXPUNGE' );
  }

  /** @inheritDoc */
  public function disconnect(): void {
    if ( $this->stream ) {
      try { $this->command( 'LOGOUT', 'LOGOUT' ); } catch ( MailException $e ) { }  // nothing to do if logout fails
    }
    $this->close();
  }

  /**
   * Authenticate. LOGIN with quoted strings is used for printable ASCII credentials, AUTHENTICATE PLAIN otherwise.
   *
   * @throws MailException
   */
  private function login(): void {
    $user = $this->account->user;
    $pass = $this->account->password;
    if ( preg_match( '/^[\x20-\x7e]*$/', $user . $pass ) && !in_array( 'LOGINDISABLED', $this->caps, true ) ) {
      $this->command( 'LOGIN ' . $this->quote( $user ) . ' ' . $this->quote( $pass ), 'LOGIN' );  // label hides the password in errors
      return;
    }
    $tag = $this->nextTag();  // SASL PLAIN (RFC 4616) with continuation
    $this->write( "$tag AUTHENTICATE PLAIN\r\n" );
    [ $line ] = $this->readResponse();
    if ( !str_starts_with( $line, '+' ) ) { throw new MailException( 'AUTHENTICATE PLAIN refused: ' . substr( $line, 0, 200 ) ); }
    $this->write( base64_encode( "\0$user\0$pass" ) . "\r\n" );
    $this->finishCommand( $tag, 'AUTHENTICATE' );
  }

  /** Read the capability list of the server. @throws MailException */
  private function loadCapabilities(): void {
    foreach ( $this->command( 'CAPABILITY', 'CAPABILITY' ) as [ $text ] ) {
      if ( preg_match( '/^\* CAPABILITY (.*)$/i', $text, $m ) ) { $this->caps = array_map( 'strtoupper', preg_split( '/\s+/', trim( $m[1] ) ) ); }
    }
  }

  /**
   * Fetch one data item of a message which the server returns as literal.
   *
   * @param int $uid
   * @param string $item e.g. BODY.PEEK[]
   * @return string
   * @throws MailException
   */
  private function fetchLiteral( int $uid, string $item ): string {
    foreach ( $this->command( "UID FETCH $uid ($item)", 'FETCH' ) as [ $text, $literals ] ) {
      if ( !preg_match( '/^\* \d+ FETCH\b/i', $text ) ) { continue; }  // skip unrelated untagged responses
      if ( preg_match( '/\bUID (\d+)/i', $text, $um ) && (int)$um[1] !== $uid ) { continue; }  // unsolicited fetch of another message
      if ( $literals ) { return $literals[0]; }
      if ( preg_match( '/BODY\[[^\]]*\] "((?:[^"\\\\]|\\\\.)*)"/i', $text, $qm ) ) { return stripslashes( $qm[1] ); }  // tiny data may come as quoted string
    }
    throw new MailException( "message UID $uid not found on server" );
  }

  /**
   * Find or create the mailbox for processed mails. Some servers only allow mailboxes below INBOX, so this is tried as a fallback.
   *
   * @return string Mailbox name (UTF-8)
   * @throws MailException
   */
  private function processedMailbox(): string {
    if ( $this->processedMailbox !== null ) { return $this->processedMailbox; }
    $name = $this->processedName;
    if ( !$this->mailboxExists( $name ) ) {
      try { $this->command( 'CREATE ' . $this->quoteMailbox( $name ), 'CREATE' ); }
      catch ( MailException $e ) {  // retry as sub mailbox of INBOX using the hierarchy delimiter of the server
        $delim = '.';
        foreach ( $this->command( 'LIST "" ""', 'LIST' ) as [ $text ] ) { if ( preg_match( '/^\* LIST \([^)]*\) "(.)"/i', $text, $dm ) ) { $delim = $dm[1]; } }
        $name = "INBOX$delim" . $this->processedName;
        if ( !$this->mailboxExists( $name ) ) { $this->command( 'CREATE ' . $this->quoteMailbox( $name ), 'CREATE' ); }
      }
      try { $this->command( 'SUBSCRIBE ' . $this->quoteMailbox( $name ), 'SUBSCRIBE' ); } catch ( MailException $e ) { }  // only cosmetic, makes the box visible in mail clients
    }
    return $this->processedMailbox = $name;
  }

  /** @param string $name Mailbox name (UTF-8) @return bool Whether it exists. @throws MailException */
  private function mailboxExists( string $name ): bool {
    foreach ( $this->command( 'LIST "" ' . $this->quoteMailbox( $name ), 'LIST' ) as [ $text ] ) { if ( preg_match( '/^\* LIST /i', $text ) ) { return true; } }
    return false;
  }

  /**
   * Send a command and collect the untagged responses until the tagged completion.
   *
   * @param string $cmd Command without tag
   * @param string $label Name of the command used in error messages (so that credentials never appear in messages)
   * @return array List of [ string text, array literals ]
   * @throws MailException If the server does not answer OK
   */
  private function command( string $cmd, string $label ): array {
    $tag = $this->nextTag();
    $this->write( "$tag $cmd\r\n" );
    return $this->finishCommand( $tag, $label );
  }

  /**
   * Read responses until the tagged completion of $tag.
   *
   * @param string $tag
   * @param string $label
   * @return array List of [ string text, array literals ]
   * @throws MailException
   */
  private function finishCommand( string $tag, string $label ): array {
    $responses = [];
    while ( true ) {
      [ $text, $literals ] = $this->readResponse();
      if ( str_starts_with( $text, "$tag " ) ) {  // tagged completion
        if ( !preg_match( '/^\S+ OK\b/i', $text ) ) { throw new MailException( "IMAP $label failed: " . substr( $text, strlen( $tag ) + 1, 300 ) ); }
        return $responses;
      }
      if ( str_starts_with( $text, '+' ) ) { $this->write( "\r\n" ); continue; }  // unexpected continuation request: cancel it
      $responses[] = [ $text, $literals ];
    }
  }

  /**
   * Read one response line, including any literals ({n} followed by n bytes) embedded in it.
   *
   * @return array [ string text with literals replaced by {LITERAL}, array literals ]
   * @throws MailException
   */
  private function readResponse(): array {
    $text = '';
    $literals = [];
    while ( true ) {
      $line = $this->readLine();
      if ( preg_match( '/\{(\d+)\+?\}\r?\n$/', $line, $m ) ) {  // line ends announcing a literal
        $text .= substr( $line, 0, -strlen( $m[0] ) ) . '{LITERAL}';
        $literals[] = $this->readBytes( (int)$m[1] );
        continue;  // the response continues after the literal
      }
      return [ $text . rtrim( $line, "\r\n" ), $literals ];
    }
  }

  /** @return string A fresh command tag */
  private function nextTag(): string {
    return sprintf( 'D%04d', ++$this->tagNo );
  }

  /** @param string $s @return string IMAP quoted string */
  private function quote( string $s ): string {
    return '"' . str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], $s ) . '"';
  }

  /** @param string $name UTF-8 mailbox name @return string Quoted mailbox name in modified UTF-7 (RFC 3501 5.1.3) */
  private function quoteMailbox( string $name ): string {
    return $this->quote( strcasecmp( $name, 'INBOX' ) === 0 ? 'INBOX' : mb_convert_encoding( $name, 'UTF7-IMAP', 'UTF-8' ) );
  }
}

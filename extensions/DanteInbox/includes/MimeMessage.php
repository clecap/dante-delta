<?php
namespace MediaWiki\Extension\DanteInbox;

use DateTimeImmutable;
use Exception;
use ValueError;

/**
 * Small MIME parser (RFC 5322, 2045-2047, 2231) sufficient for extracting header data, a text body and attachments.
 */
class MimeMessage {

  /** Maximal nesting depth of multiparts we follow */
  private const MAX_DEPTH = 20;

  /** @var array Lower case header name => list of raw (unfolded, undecoded) values */
  private array $headers = [];

  /** @var string Raw body of this part */
  private string $body = '';

  /** @var MimeMessage[] Sub parts of a multipart */
  private array $parts = [];

  /**
   * Parse a raw message.
   *
   * @param string $raw Complete message as received from the server
   * @return MimeMessage
   */
  public static function parse( string $raw ): MimeMessage {
    return self::parsePart( str_replace( "\r\n", "\n", $raw ), 0 );  // binary parts are base64 encoded in practice, so normalising line ends is safe
  }

  /**
   * @param string $raw Part with \n line ends
   * @param int $depth Current nesting depth
   * @return MimeMessage
   */
  private static function parsePart( string $raw, int $depth ): MimeMessage {
    $p = new self();
    $pos = str_starts_with( $raw, "\n" ) ? 0 : strpos( $raw, "\n\n" );  // a part may have no headers at all
    $head = $pos === false ? $raw : substr( $raw, 0, $pos );
    $p->body = $pos === false ? '' : substr( $raw, $pos + ( $pos === 0 ? 1 : 2 ) );
    foreach ( explode( "\n", preg_replace( "/\n[ \t]+/", ' ', $head ) ) as $line ) {  // unfold continuation lines, then split
      if ( preg_match( '/^([!-9;-~]+):\s*(.*)$/', $line, $m ) ) { $p->headers[strtolower( $m[1] )][] = trim( $m[2] ); }
    }
    [ $type, $params ] = $p->contentType();
    if ( str_starts_with( $type, 'multipart/' ) && isset( $params['boundary'] ) && $params['boundary'] !== '' && $depth < self::MAX_DEPTH ) {
      foreach ( self::splitMultipart( $p->body, $params['boundary'] ) as $chunk ) { $p->parts[] = self::parsePart( $chunk, $depth + 1 ); }
    }
    return $p;
  }

  /**
   * Split the body of a multipart into the raw sub parts.
   *
   * @param string $body
   * @param string $boundary
   * @return array List of raw parts
   */
  private static function splitMultipart( string $body, string $boundary ): array {
    $parts = [];
    $current = null;  // null while in the preamble
    foreach ( explode( "\n", $body ) as $line ) {
      $t = rtrim( $line, " \t" );
      if ( $t === "--$boundary" || $t === "--$boundary--" ) {  // delimiter line
        if ( $current !== null ) { $parts[] = implode( "\n", $current ); }
        if ( $t === "--$boundary--" ) { return $parts; }  // the epilogue is ignored
        $current = [];
        continue;
      }
      if ( $current !== null ) { $current[] = $line; }
    }
    if ( $current !== null ) { $parts[] = implode( "\n", $current ); }  // missing closing delimiter
    return $parts;
  }

  /**
   * @param string $name Header name (any case)
   * @return string|null First value, MIME decoded to UTF-8
   */
  public function getHeader( string $name ): ?string {
    $v = $this->headers[strtolower( $name )][0] ?? null;
    return $v === null ? null : self::decodeHeader( $v );
  }

  /** @return string Subject, or empty string */
  public function getSubject(): string {
    return trim( $this->getHeader( 'Subject' ) ?? '' );
  }

  /** @return array [ string name, string address ] of the From header; address is lower case, both may be empty */
  public function getFrom(): array {
    return self::parseAddress( $this->getHeader( 'From' ) ?? '' );
  }

  /** @return DateTimeImmutable|null Date of sending as given in the Date header, in the sender's time zone */
  public function getDate(): ?DateTimeImmutable {
    $d = $this->getHeader( 'Date' );
    if ( $d === null ) { return null; }
    $d = preg_replace( '/\s*\([^)]*\)\s*$/', '', $d );  // strip trailing comments like (CET)
    try { return new DateTimeImmutable( $d ); } catch ( Exception $e ) { return null; }
  }

  /**
   * Parse an address header value like: "Name" <addr@host>, or addr@host (Name); only the first address is used.
   *
   * @param string $value Decoded header value
   * @return array [ string name, string address ]
   */
  public static function parseAddress( string $value ): array {
    if ( preg_match( '/^\s*(.*?)\s*<([^>]*)>/s', $value, $m ) ) { return [ trim( stripslashes( trim( $m[1], " \t\"" ) ) ), strtolower( trim( $m[2] ) ) ]; }
    if ( preg_match( '/([^\s<>,;"]+@[^\s<>,;"]+)(?:\s*\(([^)]*)\))?/', $value, $m ) ) { return [ trim( $m[2] ?? '' ), strtolower( $m[1] ) ]; }
    return [ trim( $value ), '' ];
  }

  /**
   * Text of the message: the first text/plain part, else the first text/html part converted to text.
   *
   * @return string UTF-8 text
   */
  public function getText(): string {
    $html = null;
    foreach ( $this->leaves() as $leaf ) {
      if ( $leaf->isAttachment() ) { continue; }
      [ $type ] = $leaf->contentType();
      if ( $type === 'text/plain' ) { return $leaf->decodedText(); }
      if ( $type === 'text/html' && $html === null ) { $html = $leaf->decodedText(); }
    }
    return $html === null ? '' : self::htmlToText( $html );
  }

  /**
   * Attachments of the message (everything which is not the body text, including inline images).
   *
   * @return array List of [ 'filename' => string, 'mime' => string, 'data' => string ]
   */
  public function getAttachments(): array {
    $result = [];
    foreach ( $this->leaves() as $leaf ) {
      if ( !$leaf->isAttachment() ) { continue; }
      [ $type ] = $leaf->contentType();
      $name = $leaf->filename();
      if ( $name === '' ) { $name = $type === 'message/rfc822' ? 'message.eml' : 'attachment'; }
      $result[] = [ 'filename' => $name, 'mime' => $type, 'data' => $leaf->decodedBody() ];
    }
    return $result;
  }

  /** @return MimeMessage[] All non-multipart parts, depth first */
  private function leaves(): array {
    if ( !$this->parts ) { return [ $this ]; }
    return array_merge( ...array_map( static fn ( $p ) => $p->leaves(), $this->parts ) );
  }

  /** @return bool Whether this leaf part is an attachment rather than body text */
  private function isAttachment(): bool {
    [ $type ] = $this->contentType();
    [ $disp ] = self::parseParams( $this->headers['content-disposition'][0] ?? '' );
    if ( $disp === 'attachment' ) { return true; }
    if ( $type !== 'text/plain' && $type !== 'text/html' ) { return true; }  // images, pdf, message/rfc822 etc.
    return $this->filename() !== '' && $disp !== 'inline';  // named text files
  }

  /** @return string File name from Content-Disposition or Content-Type name parameter, without any path */
  private function filename(): string {
    [ , $dp ] = self::parseParams( $this->headers['content-disposition'][0] ?? '' );
    [ , $tp ] = $this->contentType();
    $name = $dp['filename'] ?? $tp['name'] ?? '';
    $name = self::decodeHeader( $name );  // some mailers MIME-encode file names (not RFC conform, but common)
    return trim( basename( str_replace( '\\', '/', $name ) ) );
  }

  /** @return array [ string lower case type, array params ]; defaults to text/plain */
  private function contentType(): array {
    [ $type, $params ] = self::parseParams( $this->headers['content-type'][0] ?? '' );
    return [ $type === '' || !str_contains( $type, '/' ) ? 'text/plain' : $type, $params ];
  }

  /** @return string Body with the content transfer encoding removed */
  private function decodedBody(): string {
    $cte = strtolower( trim( $this->headers['content-transfer-encoding'][0] ?? '' ) );
    if ( $cte === 'base64' ) { return (string)base64_decode( preg_replace( '/[^A-Za-z0-9+\/=]/', '', $this->body ) ); }
    if ( $cte === 'quoted-printable' ) { return quoted_printable_decode( $this->body ); }
    return $this->body;
  }

  /** @return string Decoded body converted to UTF-8 according to the charset parameter */
  private function decodedText(): string {
    [ , $params ] = $this->contentType();
    return self::toUtf8( $this->decodedBody(), $params['charset'] ?? '' );
  }

  /**
   * Split a structured header value like  text/plain; charset="utf-8"  into the main value and its parameters (incl. RFC 2231).
   *
   * @param string $value Raw header value
   * @return array [ string lower case main value, array lower case param name => UTF-8 value ]
   */
  public static function parseParams( string $value ): array {
    $semi = strpos( $value, ';' );
    $main = strtolower( trim( $semi === false ? $value : substr( $value, 0, $semi ) ) );
    $params = [];
    $ext = [];  // RFC 2231 pieces: name => [ index => [ encoded?, value ] ]
    if ( $semi !== false ) {
      preg_match_all( '/;\s*([^=\s;]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;]*)/s', substr( $value, $semi ), $mm, PREG_SET_ORDER );
      foreach ( $mm as $m ) {
        $key = strtolower( $m[1] );
        $val = trim( $m[2] );
        if ( str_starts_with( $val, '"' ) ) { $val = preg_replace( '/\\\\(.)/s', '$1', substr( $val, 1, -1 ) ); }  // unquote
        if ( preg_match( '/^(.+?)\*(?:(\d+)(\*)?|)$/', $key, $km ) ) {  // name*  name*0  name*0*
          $idx = isset( $km[2] ) && $km[2] !== '' ? (int)$km[2] : 0;
          $ext[$km[1]][$idx] = [ ( $km[2] ?? '' ) === '' || isset( $km[3] ), $val ];
        } else {
          $params[$key] = $val;
        }
      }
    }
    foreach ( $ext as $name => $pieces ) {  // assemble RFC 2231 continuations and decode them
      ksort( $pieces );
      $charset = '';
      $out = '';
      foreach ( $pieces as $i => [ $encoded, $val ] ) {
        if ( $encoded && $i === array_key_first( $pieces ) && preg_match( "/^([^']*)'[^']*'(.*)$/s", $val, $cm ) ) { $charset = $cm[1]; $val = $cm[2]; }
        $out .= $encoded ? rawurldecode( $val ) : $val;
      }
      $params[$name] = self::toUtf8( $out, $charset );
    }
    return [ $main, $params ];
  }

  /**
   * Decode RFC 2047 encoded words; raw 8 bit headers are assumed to be UTF-8 or else ISO-8859-1.
   *
   * @param string $value
   * @return string UTF-8
   */
  public static function decodeHeader( string $value ): string {
    if ( !mb_check_encoding( $value, 'UTF-8' ) ) { $value = mb_convert_encoding( $value, 'UTF-8', 'ISO-8859-1' ); }
    if ( !str_contains( $value, '=?' ) ) { return $value; }
    $value = preg_replace( '/(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?)/', '$1', $value );  // whitespace between encoded words is not displayed
    $decoded = preg_replace_callback( '/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', static function ( $m ) {
      $charset = preg_replace( '/\*.*$/', '', $m[1] );  // drop RFC 2231 language suffix
      $data = strtoupper( $m[2] ) === 'B' ? base64_decode( $m[3] ) : quoted_printable_decode( str_replace( '_', ' ', $m[3] ) );
      return self::toUtf8( (string)$data, $charset );
    }, $value );
    return $decoded ?? $value;
  }

  /**
   * Convert a string from the given charset to valid UTF-8.
   *
   * @param string $s
   * @param string $charset Empty for unknown
   * @return string
   */
  public static function toUtf8( string $s, string $charset ): string {
    $charset = strtoupper( trim( $charset ) );
    if ( $charset === '' || $charset === 'UTF-8' || $charset === 'US-ASCII' ) { return mb_check_encoding( $s, 'UTF-8' ) ? $s : mb_convert_encoding( $s, 'UTF-8', 'ISO-8859-1' ); }
    try { $r = mb_convert_encoding( $s, 'UTF-8', $charset === 'ISO-8859-1' ? 'Windows-1252' : $charset ); }  // senders labelling cp1252 as latin1 is the usual case
    catch ( ValueError $e ) { $r = @iconv( $charset, 'UTF-8//IGNORE', $s ); }  // mbstring does not know the charset
    return ( $r === false || $r === null ) ? mb_scrub( $s, 'UTF-8' ) : $r;
  }

  /**
   * Very simple HTML to plain text conversion; links are kept as "text ( url )".
   *
   * @param string $html
   * @return string
   */
  public static function htmlToText( string $html ): string {
    $t = preg_replace( '#<(head|script|style|title)\b[^>]*>.*?</\1\s*>#is', '', $html );  // invisible content
    $t = preg_replace( '#<a\b[^>]*\bhref\s*=\s*["\']?([^"\'\s>]+)["\']?[^>]*>(.*?)</a\s*>#is', '$2 ( $1 )', $t );  // keep link targets
    $t = preg_replace( '#<\s*br\b[^>]*>#i', "\n", $t );  // explicit line breaks
    $t = preg_replace( '#<\s*li\b[^>]*>#i', "\n* ", $t );  // list items
    $t = preg_replace( '#</?\s*(p|div|tr|h[1-6]|ul|ol|table|blockquote|section|article)\b[^>]*>#i', "\n\n", $t );  // block elements
    $t = html_entity_decode( strip_tags( $t ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );  // remaining tags and entities
    $t = preg_replace( "/[ \t\x{00A0}]+\n/u", "\n", $t ) ?? $t;  // trailing blanks
    return trim( preg_replace( "/\n{3,}/", "\n\n", $t ) );
  }
}

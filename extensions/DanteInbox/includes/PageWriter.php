<?php
namespace MediaWiki\Extension\DanteInbox;

use DateTimeImmutable;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use UploadBase;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Turns a parsed email into a page in namespace Email, uploads its attachments and maintains the list page.
 */
class PageWriter {

  /** Maximal length (in characters) of the subject part of a page title */
  private const MAX_SUBJECT = 120;

  /** Maximal number of URLs listed in the Links section */
  private const MAX_LINKS = 200;

  /** @param User $user The user in whose name pages are created and files are uploaded */
  public function __construct( private User $user ) {
  }

  /**
   * Store one email in the wiki.
   *
   * @param MimeMessage $mail
   * @param Account $account Account the mail came from (for the meta data)
   * @return Title The created page
   * @throws MailException If the page cannot be created
   */
  public function store( MimeMessage $mail, Account $account ): Title {
    $date = $mail->getDate() ?? new DateTimeImmutable();
    $title = $this->uniqueTitle( $this->baseTitle( $mail, $date ) );
    $attachments = [];
    foreach ( $mail->getAttachments() as $att ) { $attachments[] = $this->uploadAttachment( $att, $mail, $title, $date ); }
    $this->save( $title, $this->pageText( $mail, $account, $date, $attachments ), 'DanteInbox: email imported', EDIT_NEW );
    $this->appendToList( $title );
    return $title;
  }

  /**
   * Title text without disambiguation number: subject - sender - date.
   *
   * @param MimeMessage $mail
   * @param DateTimeImmutable $date
   * @return string
   */
  private function baseTitle( MimeMessage $mail, DateTimeImmutable $date ): string {
    [ $name, $address ] = $mail->getFrom();
    $subject = self::sanitizeTitlePart( $mail->getSubject() );
    if ( $subject === '' ) { $subject = '(no subject)'; }
    if ( mb_strlen( $subject ) > self::MAX_SUBJECT ) { $subject = rtrim( mb_substr( $subject, 0, self::MAX_SUBJECT - 1 ) ) . '…'; }  // keep titles below 255 bytes
    $sender = self::sanitizeTitlePart( $name !== '' ? $name : $address );
    if ( $sender === '' ) { $sender = 'unknown sender'; }
    return mb_strcut( "$subject - " . mb_substr( $sender, 0, 60 ), 0, 220 ) . ' - ' . $date->format( 'Y-m-d' );
  }

  /**
   * Replace characters which are not allowed or problematic in MediaWiki titles.
   *
   * @param string $s
   * @return string
   */
  private static function sanitizeTitlePart( string $s ): string {
    $s = preg_replace( '/[#<>\[\]|{}\x00-\x1f\x7f]/u', ' ', $s ) ?? '';  // illegal title characters
    $s = preg_replace( '/%([0-9A-Fa-f]{2})/', '% $1', $s );  // percent escapes are illegal
    $s = str_replace( [ '/', '~~~' ], [ '-', '~ ~ ~' ], $s );  // no sub pages, relative paths or signatures
    $s = trim( preg_replace( '/[\s_]+/u', ' ', $s ), " :." );  // collapse blanks; no leading colon or dots
    return $s;
  }

  /**
   * Find a free title, appending (2), (3), ... if necessary.
   *
   * @param string $base
   * @return Title
   * @throws MailException
   */
  private function uniqueTitle( string $base ): Title {
    for ( $n = 1; $n < 1000; $n++ ) {
      $title = Title::makeTitleSafe( NS_EMAIL, $n === 1 ? $base : "$base ($n)" );
      if ( $title === null ) { throw new MailException( "cannot build a valid page title from '$base'" ); }
      if ( !$title->exists( IDBAccessObject::READ_LATEST ) ) { return $title; }
    }
    throw new MailException( "too many pages named '$base'" );
  }

  /**
   * Upload an attachment as a wiki file.
   *
   * @param array $att [ filename, mime, data ] as returned by MimeMessage::getAttachments
   * @param MimeMessage $mail
   * @param Title $page The email page (for the file description)
   * @param DateTimeImmutable $date
   * @return array [ 'name' => original name, 'mime' => type, 'size' => bytes, 'file' => Title|null, 'error' => string|null ]
   */
  private function uploadAttachment( array $att, MimeMessage $mail, Title $page, DateTimeImmutable $date ): array {
    $info = [ 'name' => $att['filename'], 'mime' => $att['mime'], 'size' => strlen( $att['data'] ), 'file' => null, 'error' => null ];
    if ( !UploadBase::isEnabled() ) { $info['error'] = 'uploads are disabled in this wiki'; return $info; }
    $services = MediaWikiServices::getInstance();
    $orig = $att['filename'];
    $ext = strtolower( pathinfo( $orig, PATHINFO_EXTENSION ) );
    $stem = pathinfo( $orig, PATHINFO_FILENAME );
    if ( $ext === '' ) { $ext = $services->getMimeAnalyzer()->getExtensionFromMimeTypeOrNull( $att['mime'] ) ?? 'bin'; }  // derive an extension
    $stem = trim( mb_substr( wfStripIllegalFilenameChars( $stem ), 0, 80 ) );
    if ( $stem === '' ) { $stem = 'attachment'; }
    $repo = $services->getRepoGroup()->getLocalRepo();
    $destName = null;
    for ( $n = 1; $n < 1000; $n++ ) {  // free file name: "stem (email 2026-12-06).ext", then with a counter
      $candidate = $stem . ' (email ' . $date->format( 'Y-m-d' ) . ( $n > 1 ? ", $n" : '' ) . ").$ext";
      $t = Title::makeTitleSafe( NS_FILE, $candidate );
      if ( $t === null ) { $info['error'] = 'illegal file name'; return $info; }
      if ( !$repo->newFile( $t )->exists() ) { $destName = $candidate; break; }
    }
    if ( $destName === null ) { $info['error'] = 'no free file name'; return $info; }
    $tmp = tempnam( wfTempDir(), 'dinbox' );
    file_put_contents( $tmp, $att['data'] );
    try {
      $upload = new AttachmentUpload( $destName, $tmp );
      $verification = $upload->verifyUpload();
      if ( $verification['status'] !== UploadBase::OK ) { $info['error'] = 'rejected by the upload checks (' . $upload->getVerificationErrorCode( $verification['status'] ) . ( isset( $verification['finalExt'] ) ? ': .' . $verification['finalExt'] : '' ) . ')'; return $info; }
      $status = $upload->performUpload( 'DanteInbox: attachment of [[' . $page->getPrefixedText() . ']]', $this->fileDescription( $att, $mail, $page, $date ), false, $this->user );
      if ( !$status->isOK() ) { $info['error'] = 'upload failed: ' . $status->getWikiText( false, false, 'en' ); return $info; }
      $info['file'] = $upload->getLocalFile()->getTitle();
      return $info;
    } finally {
      if ( is_file( $tmp ) ) { @unlink( $tmp ); }  // performUpload normally consumes the file
    }
  }

  /**
   * Wikitext of the file description page of an attachment.
   *
   * @param array $att
   * @param MimeMessage $mail
   * @param Title $page
   * @param DateTimeImmutable $date
   * @return string
   */
  private function fileDescription( array $att, MimeMessage $mail, Title $page, DateTimeImmutable $date ): string {
    [ $name, $address ] = $mail->getFrom();
    $cat = MediaWikiServices::getInstance()->getMainConfig()->get( 'DanteInboxAttachmentCategory' );
    return "== Summary ==\nAttachment of the email [[" . $page->getPrefixedText() . "]].\n\n"
      . '* Original file name: ' . self::nowiki( $att['filename'] ) . "\n"
      . '* MIME type: ' . self::nowiki( $att['mime'] ) . "\n"
      . '* From: ' . self::nowiki( trim( "$name <$address>" ) ) . "\n"
      . '* Subject: ' . self::nowiki( $mail->getSubject() ) . "\n"
      . '* Date: ' . $date->format( 'Y-m-d H:i:s T' ) . "\n"
      . '* Message-ID: ' . self::nowiki( $mail->getHeader( 'Message-ID' ) ?? '' ) . "\n"
      . ( $cat !== '' ? "\n[[Category:$cat]]\n" : '' );
  }

  /**
   * Wikitext of the email page.
   *
   * @param MimeMessage $mail
   * @param Account $account
   * @param DateTimeImmutable $date
   * @param array $attachments Results of uploadAttachment
   * @return string
   */
  private function pageText( MimeMessage $mail, Account $account, DateTimeImmutable $date, array $attachments ): string {
    $rows = [ 'From' => $mail->getHeader( 'From' ), 'To' => $mail->getHeader( 'To' ), 'Cc' => $mail->getHeader( 'Cc' ), 'Subject' => $mail->getSubject(), 'Date' => $date->format( 'Y-m-d H:i:s T' ), 'Message-ID' => $mail->getHeader( 'Message-ID' ), 'Account' => $account->label() ];
    $t = "{| class=\"wikitable danteinbox-header\"\n";
    foreach ( $rows as $k => $v ) { if ( $v !== null && $v !== '' ) { $t .= "! $k\n| " . self::nowiki( $v ) . "\n|-\n"; } }  // header table
    $t .= "|}\n\n== Content ==\n";
    $text = $mail->getText();
    $t .= '<pre style="white-space: pre-wrap;">' . htmlspecialchars( $text, ENT_NOQUOTES ) . "</pre>\n";  // pre suppresses wiki markup; escaping prevents leaving it
    preg_match_all( '#\bhttps?://[^\s<>"\[\]{}|\\\\^`]+#i', $text, $um );
    $urls = array_slice( array_unique( array_map( static fn ( $u ) => rtrim( $u, '.,;:!?)\'' ), $um[0] ) ), 0, self::MAX_LINKS );
    if ( $urls ) {  // make links in the text clickable
      $t .= "\n== Links ==\n";
      foreach ( $urls as $u ) { $t .= '* [' . str_replace( "'", '%27', $u ) . ' ' . self::nowiki( mb_strimwidth( $u, 0, 100, '…' ) ) . "]\n"; }
    }
    if ( $attachments ) {
      $t .= "\n== Attachments ==\n";
      $images = [];
      foreach ( $attachments as $a ) {
        $desc = self::nowiki( $a['mime'] ) . ', ' . number_format( $a['size'] ) . ' bytes';
        if ( $a['file'] ) {
          $t .= '* [[:' . $a['file']->getPrefixedText() . ']] (' . $desc . ")\n";
          if ( str_starts_with( $a['mime'], 'image/' ) ) { $images[] = $a['file']->getPrefixedText(); }
        } else {
          $t .= '* ' . self::nowiki( $a['name'] ) . " ($desc) – ''not uploaded: " . self::nowiki( $a['error'] ?? '' ) . "''\n";
        }
      }
      if ( $images ) { $t .= "\n<gallery>\n" . implode( "\n", $images ) . "\n</gallery>\n"; }  // preview of image attachments
    }
    return $t;
  }

  /**
   * Add a link to the new page at the end of the list page; the list page is created if missing.
   *
   * @param Title $title
   * @throws MailException
   */
  private function appendToList( Title $title ): void {
    $list = Title::makeTitleSafe( NS_EMAIL, MediaWikiServices::getInstance()->getMainConfig()->get( 'DanteInboxListPage' ) );
    if ( $list === null ) { throw new MailException( 'invalid $wgDanteInboxListPage' ); }
    $page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $list );
    $page->loadPageData( IDBAccessObject::READ_LATEST );
    $content = $page->getContent( RevisionRecord::RAW );
    $text = $content instanceof TextContent ? rtrim( $content->getText() ) : "This page lists the pages generated by DanteInbox from incoming emails.\n";
    $this->save( $list, $text . "\n* [[" . $title->getPrefixedText() . "]]\n", 'DanteInbox: added [[' . $title->getPrefixedText() . ']]', 0 );
  }

  /**
   * Save wikitext as a new revision.
   *
   * @param Title $title
   * @param string $text
   * @param string $summary
   * @param int $flags EDIT_NEW etc.
   * @throws MailException
   */
  private function save( Title $title, string $text, string $summary, int $flags ): void {
    $page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
    $updater = $page->newPageUpdater( $this->user );
    $updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
    $updater->saveRevision( CommentStoreComment::newUnsavedComment( $summary ), $flags );
    if ( !$updater->wasSuccessful() ) { throw new MailException( 'cannot save [[' . $title->getPrefixedText() . ']]: ' . $updater->getStatus()->getWikiText( false, false, 'en' ) ); }
  }

  /**
   * Make a string safe for inclusion in wikitext (single line, no markup).
   *
   * @param string $s
   * @return string
   */
  private static function nowiki( string $s ): string {
    $s = trim( preg_replace( '/\s+/u', ' ', $s ) ?? '' );
    return $s === '' ? '' : '<nowiki>' . htmlspecialchars( $s, ENT_NOQUOTES ) . '</nowiki>';
  }
}

<?php
namespace MediaWiki\Extension\DanteInbox;

use UploadBase;

/**
 * Upload of a file which is already present in the local file system (an email attachment).
 * Using UploadBase gives us the regular MediaWiki checks (permitted extensions, MIME verification, size, virus scan).
 */
class AttachmentUpload extends UploadBase {

  /**
   * @param string $destName Desired file name
   * @param string $tempPath Path of a temporary file; it is removed after the upload
   */
  public function __construct( string $destName, string $tempPath ) {
    $this->initializePathInfo( $destName, $tempPath, filesize( $tempPath ), true );
  }

  /** @inheritDoc */
  public function initializeFromRequest( &$request ) {  // never used, uploads do not come from a request
  }

  /** @inheritDoc */
  public function getSourceType() {
    return 'file';
  }
}

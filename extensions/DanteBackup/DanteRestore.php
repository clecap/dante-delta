<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\User\UserIdentity;

require_once ("Executor.php");       // TODO: should move away from this
require_once ("DanteCommon.php");    // TODO: really? check ?!



require_once ("extensions/DanteCommon/ServiceEndpointHelper.php");
require_once ("extensions/DanteCommon/ServiceExecutor.php");    

class DanteRestore extends DanteSpecialPage {

public function __construct() {parent::__construct( 'DanteRestore', 'dante-restore' ); }

// page provides hint to read-only mode engine that it might do a write
public function doesWrites() {return true;}

// passwords and SCP credentials go into the environment, not into the command, so they are neither shown in the progress display nor visible in the process list
protected function adjustEnvironment ( array $env ): array {
  $request = $this->getRequest();
  if ( $request->getVal ( 'encpw', '' ) !== '' ) { $env['LOCAL_FILE_ENC'] = $request->getVal ( 'encpw' ); }   // sent only for an encrypted file; always entered manually, no stored password
  if ( $request->getVal ( 'scpUser' ) === null ) { return $env; }   // only for the SCP form
  $env['DANTE_SCP_USER'] = $request->getVal ( 'scpUser' );
  $env['DANTE_SCP_PW']   = $request->getVal ( 'scpPassword', '' );   // always entered manually, no fallback to a stored password
  return $env;
}

/**
 * Additionally to the standard behaviour, answer the AJAX request ?action=scplist of the Load button with a JSON listing of the dump files in the SCP directory.
 *
 * @param string|null $par
 * @return void
 */
public function execute ( $par ): void {
  $request = $this->getRequest();
  if ( $request->getVal ( 'action' ) !== 'scplist' ) { parent::execute ( $par ); return; }

  $this->checkPermissions();   // same right as for the page itself
  $this->getOutput()->disable();
  header ( "Content-Type: application/json; charset=utf-8" );

  // POST with a valid CSRF token only, since the request carries a password and makes the server connect to a host
  if ( !$request->wasPosted() || !$this->getContext()->getCsrfTokenSet()->matchToken ( $request->getVal ( 'token', '' ) ) ) { echo json_encode ( [ 'ok' => false, 'error' => 'Invalid or expired token, please reload the page' ] ); return; }

  try   { echo json_encode ( [ 'ok' => true, 'files' => self::listScpDirectory ( $request->getVal ( 'scpUser', '' ), $request->getVal ( 'scpHost', '' ), $request->getVal ( 'scpPath', '' ), $request->getVal ( 'scpPassword', '' ), DanteCommon::hostKeyOption ( $this->getUser(), $request->getCheck ( 'scpSkipHostKey' ) ) ) ] ); }
  catch ( Exception $e ) { echo json_encode ( [ 'ok' => false, 'error' => $e->getMessage() ] ); }   // the password never appears in a message or in the log
}

/**
 * List the dump files in a directory at an SCP host via SFTP, newest first.
 *
 * @param string $dir Absolute directory, or relative to the home directory of $user
 * @param string $hostKeyOption curl option pinning the host key, from DanteCommon::hostKeyOption
 * @return array[] Each with name, type (Pages, Database, Files or Preferences), time (Y-m-d H:i) and size in bytes
 * @throws Exception on an illegal host or when the listing fails
 */
private static function listScpDirectory ( string $user, string $host, string $dir, string $pw, string $hostKeyOption ): array {
  DanteCommon::checkScpHost ( $host );
  $url = DanteCommon::scpUrl ( "sftp", $host, $dir );
  if ( !str_ends_with ( $url, '/' ) ) { $url .= '/'; }   // trailing slash: curl lists the directory

  // credentials through the environment, as for the restore; short timeouts, since the page waits for the answer
  $env  = [ 'DANTE_SCP_USER' => $user, 'DANTE_SCP_PW' => $pw ];
  $proc = proc_open ( "curl -sS --fail --connect-timeout 5 --max-time 10 $hostKeyOption --user \"\$DANTE_SCP_USER:\$DANTE_SCP_PW\" " . escapeshellarg ( $url ), [ 1 => ['pipe', 'w'], 2 => ['pipe', 'w'] ], $pipes, null, $env );
  if ( $proc === false ) { throw new Exception ( "Could not start curl" ); }
  $out = stream_get_contents ( $pipes[1] );  $err = stream_get_contents ( $pipes[2] );   // both are small, reading one after the other cannot block
  fclose ( $pipes[1] );  fclose ( $pipes[2] );
  if ( proc_close ( $proc ) !== 0 ) { throw new Exception ( "Listing $host:$dir failed: " . trim ( $err ) ); }
  return self::parseSftpListing ( $out );
}

/**
 * Turn the ls -l style listing curl returns for an sftp:// directory into the dump files it contains, newest first.
 *
 * @param string $listing Lines like "-rw-r--r--  1 user group  1234 Oct 30 17:39 name"
 * @return array[] Each with name, type, time and size
 */
private static function parseSftpListing ( string $listing ): array {
  $files = [];
  foreach ( explode ( "\n", $listing ) as $line ) {
    $p = preg_split ( '/\s+/', trim ( $line ), 9 );                                // permissions links owner group size month day time-or-year name
    if ( count ( $p ) < 9 || $p[0][0] !== '-' ) { continue; }                     // regular files only
    [ , , , , $size, $mon, $day, $timeOrYear, $name ] = $p;
    if ( ( $type = self::dumpType ( $name ) ) === null ) { continue; }            // dump files only, as in the AWS list
    $recent = str_contains ( $timeOrYear, ':' );                                  // ls shows the time for recent files, the year for older ones
    $ts     = strtotime ( "$mon $day " . ( $recent ? date ( 'Y' ) . " $timeOrYear" : "$timeOrYear 00:00" ) );
    if ( $recent && $ts > time() + 86400 ) { $ts = strtotime ( "-1 year", $ts ); }   // e.g. a December file listed in January belongs to the previous year
    $files[] = [ 'name' => $name, 'type' => $type, 'time' => date ( 'Y-m-d H:i', $ts ), 'size' => (int) $size, 'ts' => $ts ];
  }
  usort ( $files, fn ( $a, $b ) => $b['ts'] <=> $a['ts'] );                        // newest first
  return array_map ( function ( $f ) { unset ( $f['ts'] ); return $f; }, $files );
}

// display names of the dump types returned by checkName
const DUMP_TYPES = [ "xml" => "Pages", "sql" => "Database", "tar" => "Files", "json" => "Preferences" ];

// Pages, Database, Files or Preferences for a dump file name, null for any other file
private static function dumpType ( string $name ): ?string {
  try { [$type] = self::checkName ( $name ); } catch ( Exception $e ) { return null; }
  return self::DUMP_TYPES[$type];
}


/**
 * Password field for decrypting the selected file; ext.DanteBackup.restore shows it only while a file with suffix .aes is selected.
 * Not required here, since the hidden field would block the submit for unencrypted files; requireDecryptionPassword checks it on the server.
 *
 * @param string $section Section of the form in which the field appears
 * @return array HTMLForm descriptor with this single field
 */
private static function decryptionField ( string $section ): array {
  return [ 'encpw' => [ 'type' => 'password', 'name' => 'encpw', 'label' => 'Decryption Password', 'section' => $section, 'size' => 30, 'cssclass' => 'dante-enc-field', 'autocomplete' => 'new-password' ] ];   // entered every time, never stored or prefilled
}


protected function showForm  (): void  {
  // send post data to THIS url and add action=submit to the URL so we can distinguish showing this page from submitting data to it
  $action = $this->getPageTitle()->getLocalURL( [ 'action' => 'submit' ] );  

  $out    = $this->getOutput();
  $out->addModuleStyles ( ['ext.DanteBackup.specialpage.styles'] );  // this is a styles-only module which mediawiki loads early enough to prevent FOUC
  $out->addHTML (wfMessage ("dante-page-restore-intro"));
  $out->addHelpLink( 'index.php?title=Help:DanteRestore', true );  // provide a help link   // TODO: must fill with contents

  // FORM PART: LOCAL FILE
  $out->addHTML ("<h2>Restore from Local File</h2>");   
  $out->addHTML ("<details><summary>Restore by selecting a local file on your computer</summary>"); 
  $form = [ 'xmlimport' => ['type' => 'file','name' => 'xmlimport', 'section' => 'select-local-file', 'required' => true, ] ] + self::decryptionField ( 'select-local-file' );   // no accept filter: browsers grey out dump files whose type the operating system does not know, e.g. .aes or .sql on macOS; checkName checks the name on the server
  self::standardForm ($form, $action, "LOCAL", "Restore from file");
  $out->addHTML ("</details>");

  // FORM PART: AWS S3
  $out->addHTML ("<h2>Restore from AWS S3</h2>");          
  $out->addHTML ("<details><summary>Restore by selecting a file from the configured AWS S3 storage</summary>");  
  $out->addHTML ("The type (Pages, Database, Files, Preferences) determines the restored elements. Preferences are always restored for the user who is logged in.");
  $form = [ 'awsRadio'  => [ 'type' => 'radio', 'section' => 'restore-from-aws', 'options' => $this->getFileArray (),   'name' => 'awsRadio', 'required' => true  ] ] + self::decryptionField ( 'restore-from-aws' );
  self::standardForm ($form, $action, "AWS", "Restore from AWS");
  $out->addHTML ("</details>");

  // FORM PART: Internet URL
  $out->addHTML ("<h2>Restore from an Internet URL</h2>");   
  $out->addHTML ("<details><summary>Restore from a file defined by an Internet URL</summary>"); 
  $form = [ 'url' => [ 'type' => 'text', 'name' => 'url', 'label-message' => 'label-textfield', 'section' => 'restore-from-url',  'required' => true,  ] ] + self::decryptionField ( 'restore-from-url' );
  self::standardForm ($form, $action, "URL", "Restore from URL");
   $out->addHTML ("</details>");

  // FORM PART SSH/SCP
  $out->addHTML ("<h2>Restore from an SSH/SCP location</h2>");   
  $out->addHTML ("<details><summary>Restore by selecting a file residing on an ssh/scp accessible location</summary>");   
  $sshUser     = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'ssh-restore-user' );   // defaults from the preferences, tab DanteWiki
  $sshHost     = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'ssh-host' );
  $form =    [ 'scpUser'     => [ 'type' => 'text',     'name' => 'scpUser',     'label' => 'SCP User',     'section' => 'restore-from-scp', 'required' => true, 'default' => $sshUser ] ]
           + [ 'scpHost'     => [ 'type' => 'text',     'name' => 'scpHost',     'label' => 'SCP Host',     'section' => 'restore-from-scp', 'required' => true, 'default' => $sshHost ] ]
           + [ 'scpPath'     => [ 'type' => 'text',     'name' => 'scpPath',     'label' => 'SCP Path',     'section' => 'restore-from-scp', 'required' => true ] ]   // directory of the dumps
           + [ 'scpPassword' => [ 'type' => 'password', 'name' => 'scpPassword', 'label' => 'SCP Password', 'section' => 'restore-from-scp', 'required' => true, 'autocomplete' => 'new-password' ] ]   // entered every time, never stored or prefilled
           + [ 'scpSkipHostKey' => [ 'type' => 'check', 'name' => 'scpSkipHostKey', 'label' => 'Skip Host Key Check', 'section' => 'restore-from-scp' ] ]   // applies to Load and to the restore; never checked by default
           + [ 'scpLoad'     => [ 'type' => 'info',     'raw' => true, 'section' => 'restore-from-scp',
                                  'default' => '<button type="button" id="dante-scp-load">Load</button><div id="dante-scp-list"></div>' ] ]   // ext.DanteBackup.restore fills the list with radio buttons named scpFile
           + self::decryptionField ( 'restore-from-scp' );
  self::standardForm ($form, $action, "SCP", "Restore via SCP");
  $out->addModules ( [ 'ext.DanteBackup.restore' ] );   // JS for the Load button and for the decryption password in all forms
  $out->addHTML ("</details>");

  // FORM PART: GITHUB
  $out->addHTML ("<h2>Restore from GIT</h2>");             
  $out->addHTML ("<details><summary>Restore all files stored in the provided git.</summary>"); 
  $repository  = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'git-repository' );
  $branch      = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'git-branch' );
  $token       = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'git-read-token' );   // as in DanteDump
  $form =    [ 'gitRepository'    =>  [ 'type' => 'text',  'name' => 'gitRepository', 'label' => 'Repository URL', 'section' => 'restore-from-github', 'required' => true, 'default' =>  $repository   ] ]
           + [ 'gitBranch'        =>  [ 'type' => 'text',  'name' => 'gitBranch',     'label' => 'Branch',         'section' => 'restore-from-github', 'required' => true, 'default' =>  $branch       ] ]
           + [ 'gitReadToken'     =>  [ 'type' => 'text',  'name' => 'gitToken',      'label' => 'Read Token',   'section' => 'restore-from-github', 'required' => true, 'default' =>  $token        ] ];
  self::standardForm ($form, $action, "GITHUB", "Restore via GITHUB");
  $out->addHTML ("</details>");

   // FORM PART: GITHUB
  $out->addHTML ("<h2>Restore System Files</h2>");             
  $out->addHTML ("<details><summary>Restore all system files stored on the configured github. System files only.</summary>"); 
  $danteRepository  = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'git-dante-system-repository' );
  $danteBranch      = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'git-dante-system-repository-branch' );
  $danteReadToken       = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'git-dante-system-read-token' );  
  $form =    [ 'gitDanteSystemRepository'           =>  [ 'type' => 'text',  'name' => 'gitDanteSystemRepository',   'label' => 'Repository URL',          'section' => 'restore-from-github-dante', 'required' => true, 'default' =>  $danteRepository   ] ]
           + [ 'gitDanteSystemRepositoryBranch'     =>  [ 'type' => 'text',  'name' => 'gitDanteSystemBranch',       'label' => 'Branch',                         'section' => 'restore-from-github-dante', 'required' => true, 'default' =>  $danteBranch       ] ]
           + [ 'gitDanteSystemReadToken'            =>  [ 'type' => 'text',  'name' => 'gitDanteSystemReadToken',    'label' => 'Read Token',     'section' => 'restore-from-github-dante', 'required' => true, 'default' =>  $danteReadToken   ] ];
  self::standardForm ($form, $action, "GITHUBSYSTEM", "Restore via GITHUB");
  $out->addHTML ("</details>");

}


// returns the specific command sequence required for executing the necessary functions in dependence of the selected form
protected function getSpecificCommands ( $formId ): mixed {
  $request = $this->getRequest();
  switch ($formId) {
    case 'formId_LOCAL':
      $arr = $this->getCommandsLOCAL ( $_FILES['xmlimport'] );   
      break;

    case 'formId_AWS':
      $fileName = $request->getVal ("awsRadio");                                         
      $arr = $this->getCommandsAWS ($fileName);                                         
      break;

    case 'formId_URL':
      $url = $request->getVal ("url");
      $arr = $this->getCommandsURL ( $url );   
      break;

    case 'formId_GITHUB':
      $url    = $request->getVal ( 'gitRepository' );
      $branch = $request->getVal ( 'gitBranch' );
      $token  = $request->getVal ( 'gitToken' );
      $arr = $this->gitClone ( $url, $branch, $token );
      break; 

    case 'formId_GITHUBSYSTEM':
      $url    = $request->getVal ( 'gitDanteSystemRepository' );
      $branch = $request->getVal ( 'gitDanteSystemBranch' );
      $token  = $request->getVal ( 'gitDanteSystemReadToken' );
      $arr = $this->gitClone ( $url, $branch, $token );
      break; 

    case 'formId_SCP':
      $dir  = $request->getVal ( 'scpPath', '' );
      $file = $request->getVal ( 'scpFile', '' );
      if ( $file === '' || str_contains ( $file, '/' ) ) { throw new Exception ( "Please press Load and select a file from the list" ); }   // a plain name from the listing, so it cannot leave the directory
      $arr = $this->getCommandsSCP ( $request->getVal ( 'scpHost', '' ), ( $dir === '' ? $file : rtrim ( $dir, '/' ) . '/' . $file ) );   // user and password come through the environment, see adjustEnvironment
      break;

    default:
       throw new Exception ("Not yet implemented case: ".$formId);
       break;
    }

    // clear the sidebar cache before and after the restore: the first step always runs, so even a restore that fails midway cannot leave a cache from before the restore
    array_unshift ( $arr, new DanteCallableCommand ( [ TreeAndMenu::class, 'invalidateSidebarCache' ], [], "Clearing the sidebar cache before the restore" ) );
    $arr[] = new DanteCallableCommand ( [ TreeAndMenu::class, 'invalidateSidebarCache' ], [], "Clearing the sidebar cache" );   // restore may have changed MediaWiki:Sidebar, so drop the cache after all restore commands ran

    return $arr;
}



/**
 *
 * Analyze the suffix structure of a filename and return an array [type, enc, zip]
 * This is needed to understand requirements how to handle a file selected for restore
 *
 * @param mixed $fileName
 * @return array [type, enc, zip]; type is xml (pages), sql (database), tar (uploaded files) or json (user preferences); enc and zip are boolean
 * @throws Exception
 */
private static function checkName ($fileName) {
  if ( !preg_match ( '/\.(xml|sql|tar|json)(\.gz)?(\.aes)?\z/', $fileName ?? '', $m ) ) { throw new Exception ("incompatible file extension found in file $fileName"); }
  return [ $m[1], ( $m[3] ?? '' ) !== '', ( $m[2] ?? '' ) !== '' ];   // suffixes as appended by DanteDump::archiveName
}


/**
 * Check the additional rights which some types of dumps need besides dante-restore; to be called before any work is done.
 * Database dumps replace the whole database, including user accounts; restoring them needs the separate right dante-dbrestore.
 * Preferences need the right editmyoptions, which MediaWiki requires for every change of the own preferences.
 *
 * @param string $type Type of the file to be restored, as determined by checkName
 * @param User   $user User who requests the restore
 * @throws PermissionsError if the right is missing; MediaWiki shows its usual permission error page
 */
private static function requireRestoreRight ( string $type, User $user ): void {
  $right = [ "sql" => 'dante-dbrestore', "json" => 'editmyoptions' ][$type] ?? null;
  if ( $right !== null && !$user->isAllowed ( $right ) ) { throw new PermissionsError ( $right ); }
}


/**
 * Stop before any work if the selected file is encrypted but no password was entered.
 *
 * @param bool $enc Whether the file is encrypted, as determined by checkName
 * @return void
 * @throws Exception if the password is missing
 */
private function requireDecryptionPassword ( bool $enc ): void {
  if ( $enc && $this->getRequest()->getVal ( 'encpw', '' ) === '' ) { throw new Exception ( "The selected file is encrypted, but no decryption password was entered" ); }
}


/**
 * Commands for restoring a dump streamed from $source, according to its type; common to all places from which a dump can be restored.
 *
 * @param string $type   Type of the dump, as determined by checkName
 * @param string $source Shell command writing the dump to stdout, ending in a pipe, e.g. "cat 'x.xml.gz' | "
 * @param User   $user   User who requests the restore; preferences are restored for this user
 * @return DanteCommand[]
 * @throws Exception on an unknown type
 */
private static function getRestoreCommands ( string $type, string $source, $zip, $enc, User $user ): array {
  switch ( $type ) {
    case "xml":   return self::getPagesRestoreCommands       ( $source, $zip, $enc );
    case "sql":   return self::getDBRestoreCommands          ( $source, $zip, $enc );
    case "tar":   return self::getFilesRestoreCommands       ( $source, $zip, $enc );
    case "json":  return self::getPreferencesRestoreCommands ( $source, $zip, $enc, $user );
    default:      throw new Exception ( "Unknown dump type: $type" );
  }
}


/**
 * Commands for restoring a page archive streamed from $source: each step reads the archive anew, MediaWiki: and Template: pages first, since the other pages need them.
 *
 * @param string $source Shell command writing the archive to stdout, ending in a pipe, e.g. "curl -L 'https://...' | "
 * @return DanteCommand[]
 */
private static function getPagesRestoreCommands ( string $source, $zip, $enc ): array {
  global $IP;
  $cmd = [];
  $cmd[] = new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, " php $IP/extensions/DanteBackup/countFilter.php ",                   $zip, $enc ) );
  $cmd[] = new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, " php $IP/maintenance/importDump.php --report=10 --namespaces '8' ",  $zip, $enc ) );
  $cmd[] = new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, " php $IP/maintenance/importDump.php --report=10 --namespaces '10' ", $zip, $enc ) );
  $cmd[] = new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, " php $IP/maintenance/importDump.php --report=10 --uploads ",         $zip, $enc ) );
  return self::addPostImportCommands ( $cmd );   // do maintenance stuff we need to do after every import
}


/**
 * Commands for restoring a file archive (as made by DanteDump "Dump Files Only") into the upload directory.
 *
 * @param string $source Shell command writing the archive to stdout, ending in a pipe, e.g. "cat 'x.tar.gz' | "
 * @return DanteCommand[]
 */
private static function getFilesRestoreCommands ( string $source, $zip, $enc ): array {
  global $IP, $wgUploadDirectory;
  /** @var string $wgUploadDirectory */   // for the IDE only: includes/config-vars.php is a stub declaring all $wg settings as null; at runtime Setup.php makes this a string, by default "$IP/images"
  $parent =dirname ( rtrim ( $wgUploadDirectory, '/' ) );   // archive paths start with the name of the upload directory, e.g. images/a/ab/File.png
  $cmd = [];
  // decrypt and decompress as for the other archives; -v lists every restored file; existing files are overwritten
  // never restore .htaccess (at any depth): it keeps Apache from executing uploads, and a crafted one from a foreign archive could enable e.g. PHP in the upload directory
  $cmd[] = new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, " tar -xvf - -C " . escapeshellarg ( $parent ) . " --exclude='.htaccess'", $zip, $enc ), "<b>Restoring</b> uploaded files" );
  $cmd[] = new DanteStringCommand ( "php $IP/maintenance/rebuildImages.php --missing", "Registering files which did not yet have a database record" );
  return $cmd;
}


/**
 * Commands for restoring a database dump (as made by DanteDump "Dump Database Tables") into the wiki database; replaces all tables contained in the dump.
 *
 * @param string $source Shell command writing the dump to stdout, ending in a pipe, e.g. "cat 'x.sql.gz' | "
 * @return DanteCommand[]
 */
private static function getDBRestoreCommands ( string $source, $zip, $enc ): array {
  global $wgDBname, $wgDBserver, $wgDBadminuser;
  // same options as the mysqldump in DanteDump::commandDB; password comes from MYSQL_PWD in the environment, see DanteCommon::getEnvironmentUser
  $consume = " mysql --skip-ssl --default-character-set=binary --host=" . escapeshellarg ($wgDBserver) . " --user=" . escapeshellarg ($wgDBadminuser) . " " . escapeshellarg ($wgDBname);
  $cmd = [];
  $cmd[] = new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, $consume, $zip, $enc ), "<b>Restoring</b> the database" );
  return $cmd;
}


/**
 * Commands for restoring a preferences dump (as made by DanteDump "Dump User Preferences") into the preferences of $user; preferences not contained in the dump stay unchanged.
 *
 * @param string $source Shell command writing the dump to stdout, ending in a pipe, e.g. "cat 'x.json.gz' | "
 * @param User   $user   User whose preferences are restored, always the one who is logged in, no matter from whom the dump is
 * @return DanteCommand[]
 */
private static function getPreferencesRestoreCommands ( string $source, $zip, $enc, User $user ): array {
  global $IP;
  $consume = " php $IP/extensions/DanteBackup/restorePreferences.php --user=" . escapeshellarg ( $user->getName() );   // reports names of preferences only, never values, since these contain credentials
  return [ new DanteStringCommand ( DanteCommon::cmdZipEncRestore ( $source, $consume, $zip, $enc ), "<b>Restoring</b> the preferences of " . htmlspecialchars ( $user->getName() ) ) ];
}


/**
 * Commands for restoring from a file uploaded from the local machine of the user.
 * The upload is kept in the temp directory, since PHP deletes it at the end of this request but the commands run later in serviceEndpoint.php; the last command removes it.
 *
 * @param array $upload Entry of $_FILES for the uploaded file, with keys name, type, size, tmp_name, error
 * @return DanteCommand[]
 * @throws PermissionsError if the user lacks an additional right needed for the type of the dump, see requireRestoreRight
 * @throws Exception if the password for an encrypted file is missing or the upload cannot be kept
 */
private function getCommandsLOCAL ( array $upload ): array {

  /*
  danteLog ("DanteBackup", "name " . $upload['name'] . "\n");
  danteLog ("DanteBackup", "mime: " . $upload['type'] . "\n");
  danteLog ("DanteBackup", "size " . $upload['size'] . "\n");
  danteLog ("DanteBackup", "tmp name " . $upload['tmp_name'] . "\n");
  danteLog ("DanteBackup", "error " . $upload['error'] . "\n");
  */

  try { [$type, $enc, $zip] = self::checkName ( $upload['name'] ); }
  catch ( Exception $x ) { return [ new DanteStringCommand ( "echo " . escapeshellarg ( "Incorrect file extension found for file " . $upload['name'] ) ) ]; }  
  self::requireRestoreRight ( $type, $this->getUser() );
  $this->requireDecryptionPassword ( $enc );

  // keep the upload under a fresh name
  $fileName = tempnam ( sys_get_temp_dir(), "dante_restore_" );
  if ( $fileName === false || !move_uploaded_file ( $upload['tmp_name'], $fileName ) ) { throw new Exception ( "Could not keep the uploaded file" ); }

  // define the command array, starting with the information on the uploaded file
  $info   = "Name: " . $upload['name'] . " Size " . number_format ( floatval ( $upload['size'] ) / (1024 * 1024), 2 ) . "[MB]";
  $cmd    = [];
  $cmd[]  = new DanteStringCommand ( "echo " . escapeshellarg ( $info ) );   // quoted, since the uploaded file name is user input
  $source = "cat " . escapeshellarg ( $fileName ) . " | ";

  $cmd = array_merge ( $cmd, self::getRestoreCommands ( $type, $source, $zip, $enc, $this->getUser() ) );   // according to the type of the file

  // remove the kept upload; NOTE: skipped if a command before fails; then the file stays in the temp directory
  $cmd[] = new DanteStringCommand ( "rm -f " . escapeshellarg ( $fileName ), "Removing uploaded file" );

  return $cmd;
}


// generate the commands for restoring from $file from AWS S3 instance
private function getCommandsAWS ($fileName) {
  try { [$type, $enc, $zip] = self::checkName ($fileName); }  
  catch ( Exception $x ) { return [ new DanteStringCommand ( "echo " . escapeshellarg ( "Incorrect file extension found for file " . $fileName ) ) ]; }   

  self::requireRestoreRight ( $type, $this->getUser() );
  $this->requireDecryptionPassword ( $enc );
  $env = DanteCommon::getEnvironmentUser ($this->getUser());

  $bucketName = $env["AWS_BUCKET_NAME"];  // TODO: move to a configurable preference which may override. needs similar stuff as in scp for listing this

  danteLog ("DanteBackup", "getCommandsAWS: doImportAWS: $fileName, enc:" .print_r ($enc, true). " zip: ". print_r($zip,true)."\n");
  danteLog ("DanteBackup", "we have " . ($enc ? "ENC " : " NO-ENC ") . "  "  . ($zip ? "ZIP" : " NO-ZIp" )  . "\n");

  //  cmdZipEncRestore ("/opt/myenv/bin/aws s3 cp s3://$bucketName/$fileName - | ", " php $IP/maintenance/importDump.php --namespaces '8' --debug 2>&1 ", $zip, $enc);

  danteLog ("DanteBackup", "\n Selected file is $fileName \n");

  $cmd    = [];
  $source = "/opt/myenv/bin/aws s3 cp " . escapeshellarg ( "s3://$bucketName/$fileName" ) . " - | ";   // quoted for injection security

  $cmd = self::getRestoreCommands ( $type, $source, $zip, $enc, $this->getUser() );   // according to the type of the file

  return $cmd;
}



// generate the commands for restoring from the file at $url
private function getCommandsURL ($url) {
  try { [$type, $enc, $zip] = self::checkName ($url); }  
  catch ( Exception $x ) { return [ new DanteStringCommand ( "echo " . escapeshellarg ( "Incorrect file extension found for file " . $url ) ) ]; }  
  self::requireRestoreRight ( $type, $this->getUser() );
  $this->requireDecryptionPassword ( $enc );

  $cmd    = [];
  $cmd[]  = new DanteStringCommand ( "echo " . escapeshellarg ( $url ) );
  $source = "curl -sS -L --fail " . escapeshellarg ( $url ) . " | ";
  // -L follows redirects; --fail makes an HTTP error fail the step (exit code via pipefail) instead of feeding the error page into the restore; -sS hides the progress meter but still shows errors; URL quoted, since it comes from the request

  $cmd = array_merge ( $cmd, self::getRestoreCommands ( $type, $source, $zip, $enc, $this->getUser() ) );   // according to the type of the file

  return $cmd;
}


/**
 * Commands for restoring from a file at an SCP location, streamed without local storage, as for AWS S3.
 * A file archive or database dump is read once; a page archive is fetched anew for each import step.
 *
 * @param string $host Host name, optionally with :port
 * @param string $path Absolute path, or relative to the home directory of the SCP user
 * @return DanteCommand[]
 * @throws Exception on an illegal host or a missing password for an encrypted file; an unsupported file type is reported by an echo command
 */
private function getCommandsSCP ( string $host, string $path ): array {
  DanteCommon::checkScpHost ( $host );
  try { [$type, $enc, $zip] = self::checkName ( $path ); }  // throws exception if incompatible file selected
  catch ( Exception $x ) { return [ new DanteStringCommand ( "echo " . escapeshellarg ( "Incorrect file extension found for file " . $path ) ) ]; }   
  self::requireRestoreRight ( $type, $this->getUser() );
  $this->requireDecryptionPassword ( $enc );
  $url =DanteCommon::scpUrl ( "scp", $host, $path );

  $cmd    = [ new DanteStringCommand ( "echo " . escapeshellarg ( "Restoring from SCP: $host:$path" ) ) ];

  // curl speaks scp and takes the password; without -o it writes to stdout, so it is the start of the pipe
  // credentials from the environment, so the displayed command does not contain them; host key pinned by the fingerprint from the preferences
  $source = "curl -sS --fail " . DanteCommon::hostKeyOption ( $this->getUser(), $this->getRequest()->getCheck ( 'scpSkipHostKey' ) ) . " --user \"\$DANTE_SCP_USER:\$DANTE_SCP_PW\" " . escapeshellarg ( $url ) . " | ";
  
  $cmd = array_merge ( $cmd, self::getRestoreCommands ( $type, $source, $zip, $enc, $this->getUser() ) );   // according to the type of the file

  return $cmd;
}





// generates a prefix for the choice form with Database: Pages: Files: or Preferences: as prefix
private static function getPrefix ($name) {
  $type = self::dumpType ( $name );
  return "<b class='prefix-" . strtolower ( $type ) . "'>$type: </b>";
}



// does an ls of the  AWS S3 bucket and returns the result apropriately formatted for a radio button selection form for the file
private function getFileArray () {
  $bucketName       = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption( $this->getUser(), 'aws-bucketname' );

  $env = DanteCommon::getEnvironmentUser ($this->getUser());
  $cmd = "/opt/myenv/bin/aws s3api list-objects-v2 --bucket {$bucketName} --query 'Contents[].[Key,LastModified,Size]' --output json";
  $retCode = Executor::executeAWS_FG_RET ( $cmd, $env, $output, $error );  // TODO: still written in blocking mode - might want to fix eventually
  $retArray = array ();

  // parse the result
  if ($retCode == 0) {
    $objects = json_decode($output, true);  // Decode the JSON output into a PHP array // TODO: could be in error
    if (is_array($objects)) {
      $filtered = array_filter($objects, fn ($object) => self::dumpType ( $object[0] ) !== null );   // dump files only
      $filtered = array_values ( $filtered );

      usort($filtered, function ($a, $b) {return strtotime($b[1]) - strtotime($a[1]);});    // Sort the objects by LastModified in descending order

      foreach ($filtered as $object) {
        $retArray[  "<span class='table-name'  >". self::getPrefix($object[0]). trim($object[0])."</span> ".     // blanks between the spans, since no CSS rule separates them
                    "<span class='table-stamp' >". $object[1] . "</span> ".
                    "<span class='table-size'  >". number_format ($object[2]/ (1024*1024), 2)  . "[MB] </span>"]   = $object[0];
       }  // foreach
    }
    else { $retArray["<div style='color:red;'><p>ERROR: Could not parse the following JSON return from aws:</p><p><code>$output</code></p></div>"]= "ERROR";}
  }
  else {
    $retArray["<div style='color:red;'><p>ERROR: An error occured while processing the following aws listing command:</p/><code>$cmd</code><p>The stderr contained this information: $error.</p><p>The command exit code was $retCode</p></div>"] = "ERROR";
  }
  return $retArray;
}


// service function: appends to the command array $cmd all those commands required after an import of an xml archive; return the new command array
// this is the command version
private static function addPostImportCommands ( $cmd ) {
  global $IP;
  // see https://www.mediawiki.org/wiki/Manual:ImportDump.php about how we must run this after an import // TODO: really all of this ????
   
  $cmd[]=  new DanteStringCommand ("php $IP/maintenance/rebuildrecentchanges.php") ; 
  $cmd[]=  new DanteStringCommand ("php $IP/maintenance/initSiteStats.php --update ") ;
  $cmd[]=  new DanteStringCommand ("php $IP/maintenance/rebuildImages.php") ; 
  $cmd[]=  new DanteStringCommand ("php $IP/maintenance/rebuildall.php") ; 
  $cmd[]=  new DanteStringCommand ("php $IP/maintenance/checkImages.php") ; 
  $cmd[]=  new DanteStringCommand ("php $IP/maintenance/refreshFileHeaders.php --verbose") ;
  return $cmd;
}




// returns commands to prepare a local git instance and place files in there from git
private function gitClone ( $url, $branch, $token ) {
  global $IP;

  // all form inputs end up in shell commands: URL-encode the token and shell-quote every argument, so quotes or $(...) in them cannot inject commands
  $repoUrl   = escapeshellarg ( DanteCommon::gitAuthUrl ( $url, $token ) );
  $targetDir = InfoExtractor::makeTempDir ();
  $branchArg = escapeshellarg ( $branch );
  $dirArg    = escapeshellarg ( $targetDir );
  $urlHtml   = htmlspecialchars ( $url );

  $cmds = [
    new DanteStringCommand ( "git clone --depth=1 --single-branch --branch $branchArg $repoUrl $dirArg",                  "<b>Cloning</b> $urlHtml branch " . htmlspecialchars ( $branch ) ),   // clone remote repository
    new DanteStringCommand ( "php $IP/extensions/DanteCommon/importDirectory.php --ddir $dirArg --slug --overwrite",      "<b>Importing</b> into the wiki" ),               // import contents into wiki
    new DanteStringCommand ( "rm -Rf $dirArg",                                                                            "Removing temporary directory" )                  // clean temporary directory
  ];
  return $cmds;
}


} // end class





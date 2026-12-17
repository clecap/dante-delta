<?php

/** DanteCommon contains some common code used in several parts of the DanteBackup extension */

require_once ("Executor.php");

use MediaWiki\MediaWikiServices;

// returns the list of all subpages of a page
// $titleText for example: "DumpCollections"
// $namespace: for example:  NS_MEDIAWIKI
function getSubPagesFor( $titleText, $namespace ) {
  $title      = Title::newFromText( $titleText, NS_MEDIAWIKI );                              // build title object 
  $lb = MediaWikiServices::getInstance()->getDBLoadBalancer();
  $dbr = $lb->getConnection( DB_REPLICA );
  $conditions = ['page_namespace' => $title->getNamespace(),'page_title'  . $dbr->buildLike( $title->getDBkey() . '/', $dbr->anyString() ) ];  // inspired by https://raw.githubusercontent.com/ProfessionalWiki/SubPageList/master/src/Lister/SimpleSubPageFinder.php
  $conditions['page_is_redirect'] = 0;
  $options = [];
  $result = $dbr->select( 'page', [ 'page_id', 'page_namespace', 'page_title', 'page_is_redirect' ], $conditions, __METHOD__, $options);
  
  $titleIterator = MediaWikiServices::getInstance()->getTitleFactory()->newTitleArrayFromResult( $result );  // TitleArray was removed from core; TitleFactory replaces it
  $titleArray    = iterator_to_array( $titleIterator );
  $func = function($title) {    return $title->getDBKey(); };
  $mapped = array_map ( $func, $titleArray );

  return $mapped;
}


class DanteCommon {


  const DUMP_PATH = "/var/backups/dantewiki";  // dump directory for target "server", outside the web root; must be writable by the web server user


  // $ext: archive type before compression and encryption, one of xml, sql, tar, json
  public static function contentTypeHeader ($zip, $enc, $ext = "xml") {
    $plain = [ "xml" => "application/xml; charset=utf-8", "sql" => "application/sql; charset=utf-8", "tar" => "application/x-tar", "json" => "application/json; charset=utf-8" ];
    if ($enc) { header( "Content-type: application/octet-stream" );}
    else      { if ($zip) { header( "Content-type: application/x-gzip" );  } else { header( "Content-type: " . ( $plain[$ext] ?? "application/octet-stream" ) );}  }
  }




  // command decorator. result then gets piped/redirected into different sinks
public static function cmdZipEncRestore ( $cmdGenerate, $cmdConsume, $zip, $enc ) {
  // danteLog ("DanteBackup", "\n DanteCommon::cmdZipEncRestore generate: $cmdGenerate \n $cmdConsume \n  " . ($zip ? "  compressed": "  UNcompressed")."\n   $enc \n\n");
  $ret = "set -o pipefail; " .  $cmdGenerate . ($enc ? "  openssl  aes-256-cbc -d -salt -pbkdf2 -iter 100000 -pass env:LOCAL_FILE_ENC | " : "" ) . ($zip ? " gunzip -c | " : "") .  $cmdConsume;
  // danteLog ("DanteBackup", "\n DanteCommon::cmdZipEncRestore returns $ret \n\n");
  return $ret;
}


/**
 * Builds the authenticated git URL for a repository given by its full https URL by inserting the access token as credentials.
 *
 * @param string $url    full https URL of the repository, e.g. https://github.com/owner/repository.git
 * @param string $token  access token for the repository
 * @return string        URL with credentials, not yet shell-quoted
 * @throws Exception     when the URL is not a plain https URL
 */
public static function gitAuthUrl ( string $url, string $token ): string {
  // accept only a plain https URL; credentials come from the token, not from the URL
  $parts = parse_url ( trim ( $url ) );
  if ( $parts === false || strtolower ( $parts['scheme'] ?? '' ) !== 'https' || empty ( $parts['host'] ) || isset ( $parts['user'] ) || isset ( $parts['query'] ) || isset ( $parts['fragment'] ) ) { throw new Exception ( "Repository URL must be of the form https://host/owner/repository.git" ); }

  // insert the URL-encoded token; GitHub accepts any user name together with a token
  $hostPath = $parts['host'] . ( isset ( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '' );
  return 'https://x-access-token:' . rawurlencode ( $token ) . '@' . $hostPath;
}


public static function getEnvironmentUser (User $user) {
  global $wgDBadminpassword;                                                                    // password of the installer user, which mysqldump and mysql use in dump and restore
  $accessKey        = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption ( $user, 'aws-accesskey' );
  $secretAccessKey  = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption ( $user, 'aws-secretaccesskey' );
  $awsRegion        = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption ( $user, 'aws-region' );
  $awsBucketName    = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption ( $user, 'aws-bucketname' );
  $awsEncPW         = MediaWiki\MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption ( $user, 'aws-encpw' );
  return array ( "AWS_ACCESS_KEY_ID"     => "$accessKey", 
                 "AWS_SECRET_ACCESS_KEY" => "$secretAccessKey", 
                 "AWS_REGION"            => "$awsRegion",
                 "AWS_BUCKET_NAME"       => "$awsBucketName",
                 "LOCAL_FILE_ENC"        => "$awsEncPW",
                 "MYSQL_PWD"             => "$wgDBadminpassword"     // read by mysqldump / mysql, keeps the password out of the process list
               );
}


/**
 * curl option pinning the SSH host key to the SHA256 fingerprint in the preference ssh-host-pubsha256, so no known_hosts file is needed.
 * libssh2 negotiates the ECDSA host key if the server offers one, so this must be the fingerprint of /etc/ssh/ssh_host_ecdsa_key.pub on the server.
 *
 * @param \MediaWiki\User\UserIdentity $user User whose preference holds the fingerprint
 * @param bool $skip True if the user checked Skip Host Key Check: curl then accepts any host key
 * @return string --hostpubsha256 with the quoted fingerprint, or -k when skipping, for insertion into a curl command
 * @throws Exception when not skipping and the preference is empty or not a SHA256 fingerprint
 */
public static function hostKeyOption ( \MediaWiki\User\UserIdentity $user, bool $skip ): string {
  if ( $skip ) { return "-k"; }   // insecure: no host key check at all, neither fingerprint nor known_hosts
  $fp = trim ( (string) MediaWikiServices::getInstance()->getUserOptionsLookup()->getOption ( $user, 'ssh-host-pubsha256' ) );
  $fp = preg_replace ( '/^SHA256:/', '', $fp );   // as printed by ssh-keygen -l; curl does not accept the prefix
  // base64 of 32 bytes: 43 characters plus optional padding
  if ( $fp === '' )                                         { throw new Exception ( "No SSH host key fingerprint configured: set SSH Host Key Fingerprint in the preferences" ); }
  if ( !preg_match ( '/^[A-Za-z0-9+\/]{43}=?$/', $fp ) )   { throw new Exception ( "SSH host key fingerprint in the preferences is not a SHA256 fingerprint" ); }
  return "--hostpubsha256 " . escapeshellarg ( $fp );
}

// only a host name, optionally with :port; anything else could change the URL, e.g. user@other-host
public static function checkScpHost ( string $host ): void {
  if ( !preg_match ( '/^[A-Za-z0-9.-]+(:[0-9]+)?$/', $host ) ) { throw new Exception ( "Illegal SCP host '$host'" ); }
}

// URL for curl (scp:// or sftp://): an absolute path stays absolute, a relative one is taken relative to the home directory (/~/); every path segment URL-encoded
public static function scpUrl ( string $scheme, string $host, string $path ): string {
  $urlPath = implode ( '/', array_map ( 'rawurlencode', explode ( '/', ltrim ( $path, '/' ) ) ) );
  return "$scheme://$host" . ( str_starts_with ( $path, '/' ) ? "/" : "/~/" ) . $urlPath;
}


} // end CLASS


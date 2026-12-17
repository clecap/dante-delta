<?php

/**
 * Endpoint delivering the snip of a page as a complete HTML document, e.g. for the hover iframe of DanteLinks.
 * Query: snipEndpoint.php?wiki-wgtitle=<page name>
 * Content: the first <div class="dante-snip"> of the page (produced by <snip>, see DanteSnippets).
 * The HTML is taken from the parser cache; a page render only happens on a cache miss.
 */

error_reporting(E_ALL); ini_set('display_errors', 'On');

require_once ("danteEndpoint.php");

use MediaWiki\MediaWikiServices;

class SnipEndpoint extends DanteEndpoint {

  private array $moduleStyles = [];    // style modules required by the delivered HTML, collected from the ParserOutput


  /**
   * Builds the complete HTML document for the requested snip.
   * If there is nothing to show (invalid or missing page, no snip), the HTTP status is 204 with an empty body, so callers can skip showing a frame.
   * @return string The HTML document.
   */
  public function process () : string {
    $title = Title::newFromText ($this->title);
    if ( !$title ) { return $this->notFound ("Invalid page name: " . $this->title); }

    // cut the first snip out of the page
    $html = $this->getPageHtml ($title);
    if ( $html === null ) { return $this->notFound ("No such page: " . $title->getPrefixedText()); }
    $snip = $this->extractSnip ($html);
    return ($snip === null) ? $this->notFound ("No snip on page " . $title->getPrefixedText()) : $this->decorate ($snip);
  }


  /**
   * Sets HTTP status 204 (No Content) and returns an empty body; a 204 is not logged as failed request in the browser console.
   * The reason is only written to the endpoint log.
   * @param string $text - Plain text giving the reason.
   * @return string The empty string.
   */
  private function notFound ( string $text ): string {
    self::Log ("SnipEndpoint: nothing to show: $text");
    http_response_code (204);
    return '';
  }


  /**
   * Returns the rendered HTML of a page, from the parser cache if possible, and records its style modules.
   * @param Title $title - The page.
   * @return string|null The HTML, or null if the page does not exist or cannot be rendered.
   */
  private function getPageHtml ( Title $title ): ?string {
    if ( !$title->exists() ) { return null; }
    $services = MediaWikiServices::getInstance();
    $page     = $services->getWikiPageFactory()->newFromTitle ($title);
    $popts    = ParserOptions::newFromUser ($this->userId);                                   // same options as a page view of this user, so the cache entry is shared
    $status   = $services->getParserOutputAccess()->getParserOutput ($page, $popts);          // cache hit, or page render plus cache store
    if ( !$status->isOK() ) { return null; }
    $po = $status->getValue();
    $this->moduleStyles = array_merge ($this->moduleStyles, $po->getModuleStyles());
    return $po->runOutputPipeline ($popts, [ 'enableSectionEditLinks' => false, 'allowTOC' => false ])->getContentHolderText();
  }


  /**
   * Returns the content of the first div.dante-snip in the given HTML.
   * @param string $html - Page HTML.
   * @return string|null Inner HTML of the snip, or null if there is none.
   */
  private function extractSnip ( string $html ): ?string {
    $doc = \Dom\HTMLDocument::createFromString ($html, LIBXML_NOERROR, 'UTF-8');   // HTML5 parser of PHP 8.4
    $div = $doc->querySelector ('div.dante-snip');
    return $div ? $div->innerHTML : null;
  }


  /**
   * Stylesheets: skin styles, the style modules of the page and the endpoint css.
   * @return array URLs.
   */
  public function getCssPaths () {
    global $wgScriptPath, $wgExtensionAssetsPath;
    $modules = array_unique ( array_merge ( ['skins.vector.styles.legacy', 'ext.Parsifal', 'ext.dantelinks.styles'], $this->moduleStyles ) );
    return [ htmlspecialchars ("$wgScriptPath/load.php?lang=en&modules=" . rawurlencode (implode ('|', $modules)) . "&only=styles&skin=vector"),
             "$wgExtensionAssetsPath/DantePresentations/endpoints/showEndpoint.css" ];   // absolute: the document is shown via srcdoc, where relative URLs resolve against the calling page
  }


  /**
   * Wraps the snip as in a normal page, so the skin and content styles apply.
   * @param string $text - Snip HTML.
   * @return string HTML for the body.
   */
  public function decorateBody ( string $text ) : string {
    return "<div id='bodyContent' class='vector-body'><div id='mw-content-text' class='mw-body-content mw-content-ltr'><div class='mw-parser-output'>$text</div></div></div>";
  }

} // class


$point = new SnipEndpoint ();
$point->execute ();

<?php

/*!
 *  \author   Clemens H. Cap
 *  \brief    Tag hook for <snip>: marks a passage of a page as snip; the endpoint DantePresentations/endpoints/snipEndpoint.php cuts it out of the cached page HTML
 */

use MediaWiki\MediaWikiServices;

class Snippets {

  /**
   * Registers the <snip> tag hook.
   * @param Parser $parser - The parser being initialized.
   * @return void
   */
  public static function onParserFirstCallInit ( Parser $parser ) {
    $parser->setHook ( 'snip', [ self::class, 'renderTagSnip' ] );
  }


  /**
   * Appends a line to the LOG file of this extension.
   * @param string $text - Text to append.
   * @return void
   */
  private static function debugLog ($text) {
    global $IP;
    if ($tmpFile = fopen ("$IP/extensions/DanteSnippets/LOG", 'a')) { fwrite ($tmpFile, $text);  fclose ($tmpFile); }  // close immediately to flush
  }


  /**
   * Tag hook for <snip>...</snip>: renders the content as normal wikitext inside <div class="dante-snip">.
   * Attributes (presence counts, values are ignored except for collapsed):
   *   visible             content is shown in the page (default)
   *   invisible           content is in the HTML but hidden (attribute hidden); wins over visible and collapsed
   *   collapsed="text"    content is shown inside a closed <details>; "text" (wikitext) is the <summary>, default "Snip"
   * In all cases div.dante-snip holds exactly the snip content, so the endpoint can cut it out of the page HTML.
   * @param string|null $input - Wikitext between <snip> and </snip>; null for a self-closing <snip/>.
   * @param array $args        - Tag attributes (visible, invisible, collapsed).
   * @param Parser $parser     - The active parser.
   * @param PPFrame $frame     - The preprocessor frame, needed for parsing the content recursively.
   * @return string HTML for the page containing the tag.
   */
  public static function renderTagSnip ( $input, array $args, Parser $parser, PPFrame $frame ) {
    try {  // always catch in tag functions, so we get feedback and not a http 500 in DantePresentations endpoints
      $html = $parser->recursiveTagParseFully ($input ?? '', $frame);                     // fully: also paragraphs and lists (doBlockLevels)

      if ( array_key_exists ('invisible', $args) ) { return "<div class=\"dante-snip\" hidden>$html</div>"; }   // in the HTML for the endpoint, not shown in the page

      $div = "<div class=\"dante-snip\">$html</div>";
      if ( array_key_exists ('collapsed', $args) ) {                                     // closed <details>, summary from the attribute value
        $summaryText = trim ($args['collapsed']) === '' ? 'Snip' : $args['collapsed'];
        $summary     = $parser->recursiveTagParse ($summaryText, $frame);                 // inline wikitext, no paragraphs
        return "<details class=\"dante-snip-details\"><summary>$summary</summary>$div</details>";
      }
      return $div;                                                                        // visible (default)
    }
    catch (Throwable $ex) { self::debugLog ("*** Exception in renderTagSnip: " . $ex->getMessage() . "\n");  return "Exception in renderTagSnip"; }
  }

}

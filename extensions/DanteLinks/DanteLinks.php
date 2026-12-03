<?php

use MediaWiki\MediaWikiServices;

class DanteLinks {

static function debugLog ($text) {
  global $wgAllowVerbose;
  if (!$wgAllowVerbose) {return;}
  if($tmpFile = fopen( __DIR__."/DANTELINKS-LOGFILE", 'a')) {fwrite($tmpFile, $text);  fclose($tmpFile); }    // __DIR__ is important so this works for Dante-ndpoints and mediawiki calls
  else {throw new Exception ("debugLog could not log");}
}


// &$url: The URL of the external link
// &$text: The link text that would normally be displayed on the page
// &$link: The link HTML if you choose to override the default.
// &$attribs: Link attributes (added in MediaWiki 1.15, r48223)
// $linktype: Type of external link, e.g. 'free', 'text', 'autonumber'. Gets added to the css classes. (added in MediaWiki 1.15, r48226)
public static function onLinkerMakeExternalLink(  &$url, &$text, &$link, &$attribs, $linktype ) {
  global $wgServer, $wgScriptPath;
  global $wgAllowVerbose; $VERBOSE = false && $wgAllowVerbose;

  if ($VERBOSE) {
    self::debugLog ("onLinkerMakeExternalLink called, parameters seen are: \n");
    self::debugLog ("  url      =" . $url ."\n"); 
    self::debugLog ("  text     =" . HtmlArmor::getHtml ($text) ."\n"); 
    self::debugLog ("  link     =" . $link ."\n");     
    self::debugLog ("  attribs  =" . print_r ($attribs, true) ."\n");  
    self::debugLog ("  linktype =" . $linktype ."\n\n\n");  
  }

    // some links might have looked like external hmlt links to the mediawiki parser, since they started as a normal URL
    // however, we do not want them to display the markup used for external links (ie the specific icon for it)
    if ( str_starts_with ($url, $wgServer.$wgScriptPath."/" ) ||
         str_starts_with ($url, "javascript:")
    ) { $attribs["class"] = str_replace ("external", "", $attribs["class"]); }

  // implement some shorthand notations for the target
  if ( str_ends_with ($text, "\w")) { $attribs["target"] = "_window";    $text= rtrim (substr ($text,0, strlen($text)-2)) . ' ◾' ;  }
  if ( str_ends_with ($text, "\s")) { $attribs["target"] = "_sside";     $text= rtrim (substr ($text,0, strlen($text)-2)) . ' ▪' ;  }
  if ( str_ends_with ($text, "\S")) { $attribs["target"] = "_lside";     $text= rtrim (substr ($text,0, strlen($text)-2)) . ' ▮';  }

  $text = str_replace ("\\|", "¦", $text);  //    \| is treated the same as a broken pipe symbol

  $flag = self::extractAttributes ($text, $attribs);      // implements the neccessary modifications in $text and $attribs
  // self::debugLog ("MakeExt: AFTER attributes=" . print_r ($attribs, true) ."\n");  

  if ($flag) {
    $aText ="";
    foreach ($attribs as $key => $value) {  $aText .= $key."='".$value."'";}
    $link="<a href='$url' " .$aText. ">$text</a>  ";
    return false;                                    // modify the link
  }
   else {return true;}                             // do not modify the link
}


/**
 * Splits a link text of the form   <prefix>[ ]@key1="value1" @key2="value2" ...   into its parts.
 * The prefix ends at the first  @key="  ; one blank directly before that is treated as separator and dropped.
 * Pairs are separated by blanks; a key starts with a letter or _ and may contain letters, digits, _ and -; a value may not contain a double quote.
 * Later pairs with the same key overwrite earlier ones.
 * The markers \s \S \w \W (literal backslash + letter, case-sensitive) are detected and removed from prefix and rest; values of @key="value" pairs are left untouched.
 * @param string $s - The link text to analyse.
 * @return array{prefix: string, attribs: array<string,string>, rest: string, stripped: string, flags: array{s: bool, S: bool, w: bool, W: bool}}
 *   prefix   - text before the first pair (the complete text if there is none), markers removed,
 *   attribs  - key => value mappings in order of appearance,
 *   rest     - unparsable remainder after the pairs (e.g. a malformed pair), "" if everything was parsed, markers removed,
 *   stripped - the input with all @key="value" portions and markers removed: prefix, followed by a blank and rest if rest is not empty,
 *   flags    - for each of s, S, w, W: true if the marker \s, \S, \w resp. \W occurred.
 */
private static function parseLinkSpec (string $s): array {
  $res = ['prefix' => $s, 'attribs' => [], 'rest' => '', 'stripped' => $s, 'flags' => ['s' => false, 'S' => false, 'w' => false, 'W' => false]];

  // locate the end of the prefix: the first @key=" ; if there is none, everything is prefix
  if (preg_match ('/@[A-Za-z_][\w-]*="/', $s, $m, PREG_OFFSET_CAPTURE)) {
    $start = $m[0][1];
    $res['prefix'] = substr ($s, 0, $start);
    if (str_ends_with ($res['prefix'], ' ')) { $res['prefix'] = substr ($res['prefix'], 0, -1); }   // drop the optional blank separator

    // consume the tail pair by pair, anchored by \G at the current position
    $tail = substr ($s, $start);
    $re   = '/\G\s*@([A-Za-z_][\w-]*)="([^"]*)"/';            // group 1: key, group 2: value
    $pos  = 0;
    while ($pos < strlen ($tail) && preg_match ($re, $tail, $t, 0, $pos)) {
      $res['attribs'][$t[1]] = $t[2];
      $pos += strlen ($t[0]);
    }
    $res['rest'] = trim (substr ($tail, $pos));               // whatever could not be parsed
  }

  // detect and remove the markers \s \S \w \W from prefix and rest
  foreach (['prefix', 'rest'] as $part) {
    $removed = false;
    foreach (array_keys ($res['flags']) as $c) {
      $res[$part] = str_replace ('\\' . $c, '', $res[$part], $n);   // '\\' . $c is a literal backslash followed by the letter
      if ($n > 0) { $res['flags'][$c] = true; $removed = true; }
    }
    if ($removed) { $res[$part] = trim (preg_replace ('/ {2,}/', ' ', $res[$part])); }   // tidy up blanks left behind by a removed marker
  }

  $res['stripped'] = ($res['rest'] === '') ? $res['prefix'] : $res['prefix'] . ' ' . $res['rest'];   // input without the @ portions and markers; unparsable rest is kept
  return $res;
}



/**
 * Hook HtmlPageLinkRendererBegin: runs for internal and interwiki links before MediaWiki computes href, existence (red link) and title.
 * Target and link text are analysed with parseLinkSpec for  @key="value"  pairs and the markers \s \S \w \W.
 * If any of these is found, the link is rendered by us: for the stripped target (so href and red-link state refer to the real page),
 * with the stripped text and with the attributes data-view, class, style and data-other.
 * Samples:  [[<target>]]           the markup is in the target (and in the text MediaWiki derives from it)
 *           [[<target> | <text>]]  the markup may be in the text and/or in the target
 * @param MediaWiki\Linker\LinkRenderer $linkRenderer - The renderer, used to build the replacement link.
 * @param Title $target - The link target as seen by MediaWiki (possibly still containing the markup).
 * @param string|HtmlArmor|null &$text - The link text; null if MediaWiki shall derive it from the target.
 * @param array &$customAttribs - Extra attributes for the <a> tag.
 * @param array &$query - Query parameters for the URL.
 * @param string|null &$ret - Receives the finished link HTML when we render the link ourselves.
 * @return bool false if the link was rendered into $ret, true to let MediaWiki continue unchanged.
 */
public static function onHtmlPageLinkRendererBegin ( MediaWiki\Linker\LinkRenderer $linkRenderer, $target, &$text, &$customAttribs, &$query, &$ret ) {
  static $busy = false;                                                                  // re-entry guard for our own makeLink call below
  if ($busy) { return true; }

  // analyse the target; the fragment is included, since in [[Foo#sec \w]] the markup ends up in the fragment
  $targetText = $target->getPrefixedText () . ($target->hasFragment () ? '#' . $target->getFragment () : '');
  $tSpec  = self::parseLinkSpec ($targetText);
  $tFound = ($tSpec['stripped'] !== $targetText);                                        // something was removed, so markup was present

  // analyse the text; the parser hands it over as HTML, where a double quote might appear as entity
  $textStr = ($text === null) ? null : str_replace (['&quot;', '&#34;'], '"', (string) HtmlArmor::getHtml ($text));
  $xSpec   = ($textStr === null) ? null : self::parseLinkSpec ($textStr);
  $xFound  = ($xSpec !== null && $xSpec['stripped'] !== $textStr);

  if (!$tFound && !$xFound) { return true; }                                             // plain link: leave it to MediaWiki

  // new target: the stripped target text, so href, title and red-link state refer to the real page
  $newTarget = $target;
  if ($tFound) {
    $newTarget = Title::newFromText ($tSpec['stripped']);
    if ($newTarget === null) { self::debugLog ("DanteLinks: no valid title left for: $targetText\n");  return true; }   // e.g. [[@a="x"]]: leave untouched
  }

  // new text: the stripped text, keeping it HTML (HtmlArmor) if it came as HTML; null lets MediaWiki derive it from the new target
  if      ($xFound)          { $newText = ($text instanceof HtmlArmor) ? new HtmlArmor ($xSpec['stripped']) : $xSpec['stripped']; }
  else if ($textStr === null) { $newText = null; }
  else                       { $newText = $text; }

  // merge the findings of target and text; for [[Foo \w]] both contain the same markup, so merging avoids doubled values
  $flags = [];
  foreach (['s', 'S', 'w', 'W'] as $c) { $flags[$c] = ($tFound && $tSpec['flags'][$c]) || ($xFound && $xSpec['flags'][$c]); }
  $specAttribs = array_merge ($tFound ? $tSpec['attribs'] : [], $xFound ? $xSpec['attribs'] : []);                           // text overrides target for equal keys

  $jf = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;   // json_encode makes null vs "" and the array contents visible
  self::debugLog ("DanteLinks: target=" . json_encode ($targetText, $jf) . " text=" . json_encode ($textStr, $jf) . " -> newTarget=" . json_encode ($newTarget->getPrefixedText (), $jf) . " specAttribs=" . json_encode ($specAttribs, $jf) . " flags=" . json_encode ($flags, $jf) . "\n");

  // set data-view from the markers; if several are present, the largest view wins
  if      ($flags['W']) { $customAttribs["data-view"] = "x-large"; }   // \W
  else if ($flags['w']) { $customAttribs["data-view"] = "large";   }   // \w
  else if ($flags['S']) { $customAttribs["data-view"] = "medium";  }   // \S
  else if ($flags['s']) { $customAttribs["data-view"] = "small";   }   // \s

  // @key="value" pairs: class and style are appended to existing values, all other keys are collected into data-other
  $other = [];
  foreach ($specAttribs as $key => $value) {
    if      ($key === "class") { $customAttribs["class"] = trim (($customAttribs["class"] ?? "") . " " . $value); }                // space-separated class list; MediaWiki adds its own classes (new, mw-redirect, ...) later
    else if ($key === "style") { $customAttribs["style"] = ltrim (rtrim ($customAttribs["style"] ?? "", " ;") . "; " . $value, "; "); }   // semicolon-separated declarations
    else                       { $other[$key] = $value; }
  }
  if (count ($other) > 0) { $customAttribs["data-other"] = json_encode ($other, $jf); }   // JSON object, in JS: JSON.parse (a.dataset.other)

  // render the link for the stripped target; makeLink decides between existing (blue) and missing (red) link
  $busy = true;
  try     { $ret = $linkRenderer->makeLink ($newTarget, $newText, $customAttribs, $query); }
  finally { $busy = false; }
  return false;
}










// $text is a string or Armor object which may contain a broken pipe symbol
// $attribs is an array of attributes
// return false if we did not find a match
private static function extractAttributes ( &$text, &$attribs ) {
  $text = HtmlArmor::getHtml ($text);                    // need a text here but text might also be an HtmlArmor object.
  if ( $text === null ) {return false;} 

  $arr  = preg_split( '/¦/u', $text );     // split the input text on the broken pipe symbol;  need u for unicode matching
  //self::debugLog ("*** extractAttributes: preg_split input:  ".$text."\n");
  //self::debugLog ("*** extractAttributes: preg_split output: ".print_r ($arr, true)." with length ". count($arr)."\n\n\n");

  if ( count($arr) < 2 ) {return false;}               // did not find a match

  $text = array_shift( $arr );             // the text to be used for the link is the part before the first vertical bar
    
  foreach ( $arr as $a ) {                 // iterate over the remaining portions as they are seperated by a pipe symbol ¦
    $pair = explode( '=', $a );           
    if ( isset( $pair[1] ) ) {            // we found an x=y form
      if (  in_array( trim($pair[0]), array ('class', 'style') ) ) {  // for class and style we AMEND existing values
        if ( isset( $attribs[trim($pair[0])] ) ) {$attribs[trim($pair[0])] = $attribs[trim($pair[0])] . ' ' . trim($pair[1]);}  // if set, amend
        else                                     {$attribs[trim($pair[0])] = trim($pair[1]); }                                  // if not yet set: set freshly                          
      }
      else if ( in_array( trim($pair[0]), array ('title', 'target') ) ) { $attribs[trim($pair[0])] = trim($pair[1]); }    // found an attribute for a set freshly strategy     
      else {}                                                                                                             // other attribute names are ignored
    }
    else { $attribs["data-other"]= trim($a); }  // if it is only a value and NOT an x=y structure, then place the value into data-other 
  }
  return true;
}




public static function onBeforePageDisplay( OutputPage $out, Skin $skin ) { 
  $out->addModuleStyles('ext.dantelinks.styles');   // style-only module, emitted as <link> in the <head> so styles apply before first paint
  $out->addModules('ext.dantelinks');
}

}
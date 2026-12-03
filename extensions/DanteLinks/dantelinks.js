
// console.error ("dantelinks.js loading now");

DL = (() => {






})();




/**
 * 
 +
 +
 +
 +
 * Fetches the snip of the page a link points to and shows it in a frame; if the page has no snip (endpoint answers 204) or the request fails, no frame is shown.
 * @param {MouseEvent} e - The mouseover event; e.target is the element under the pointer (normally the link)
 * @returns {Promise<void>}
 */

async function checkPopup (e) {
  const VERBOSE = true;
  const VERBOSE_DET = false;  // verbose in the details of the placement

  if (VERBOSE) {console.info ("checkPopup called");}

  const snip = pageFromHref (e.target);                                                     // the page the link points to
  if (snip === null) { console.warn ("checkPopup: could not determine page name from href: ", e.target.href); return; }


  const wikiBase = mw.config.get ('wgServer') + mw.config.get ('wgScriptPath') + '/'; 

  let endpoint = ( e.target.dataset.useendpoint === undefined ? wikiBase + "index.php?title="  :  wikiBase +  "extensions/DantePresentations/endpoints/showEndpoint.php" + "?wiki-wgtitle="  );

  endpoint = wikiBase +  "extensions/DantePresentations/endpoints/snipEndpoint.php" + "?wiki-wgtitle="   // delivers the snip of the page (see snipEndpoint.php)

  let url = endpoint + encodeURIComponent (snip);   // encode, so page names containing & # ? + or blanks survive as one query parameter

  // determine snip size: get and normalize snip size
  let snipWidth  = localStorage.getItem ("snipWidth");    snipWidth = parseInt (snipWidth);     if (VERBOSE) {console.log ("snipWidth found: ", snipWidth);}
  let snipHeight = localStorage.getItem ("snipHeight");   snipHeight = parseInt (snipHeight);   if (VERBOSE) {console.log ("snipHeight found: ", snipHeight);}
  if (typeof snipWidth  !== 'number' || isNaN(snipWidth)  || snipWidth < 100  || snipWidth > window.innerWidth   ) { console.warn ("snipWidth is reset" );  snipWidth  = 600;}
  if (typeof snipHeight !== 'number' || isNaN(snipHeight) || snipHeight < 100 || snipHeight > window.innerHeight ) { console.warn ("snipHeight is reset");  snipHeight = 800;}

  // if a frame for this snip is already shown, do nothing
  if (document.getElementById ( url )) {return;}

  // fetch the snip first; no snip (204 No Content) or a failed request means: no frame at all
  let html;
  try {
    const response = await fetch (url);
    if (!response.ok || response.status === 204) { if (VERBOSE) {console.info ("checkPopup: no snip for ", snip, " status ", response.status);} return; }   // 204 counts as ok, so check it explicitly
    html = await response.text ();
  }
  catch (ex) { console.warn ("checkPopup: fetching the snip failed: ", ex); return; }
  if (document.getElementById ( url )) {return;}                                            // a frame may have been created during the fetch

  let ifra = getSnipFrame ( url, snipWidth, snipHeight, snip );

  // *** calculate the space we have to the boundaries of the window
  let spaceToTheRight  = window.innerWidth - e.pageX;
  let spaceToTheLeft   = e.pageX;
  let spaceToTheTop    = e.pageY;
  let spaceToTheBottom = window.innerHeight - e.pageY;

  // *** place snip frame
  if (spaceToTheRight > spaceToTheLeft) { if (VERBOSE_DET) {console.log ("placing to the right of the cursor, .left=", e.pageX);} ifra.parentNode.style.left =   e.pageX + "px";} 
  else {  if (VERBOSE_DET) {console.log ("placing to the left, .right=", e.pageX - snipWidth);}  let d = e.pageX - snipWidth; ifra.parentNode.style.left = (d > 0 ? d : 0 ) + "px";  }

  if (spaceToTheTop < spaceToTheBottom) {  if (VERBOSE_DET) {console.log ("placing below, .top=", e.pageY);} ifra.parentNode.style.top   =  e.pageY + "px"; }
  else { if (VERBOSE_DET) {console.log ("placing on top, e.pageY", e.pageY, " snipHeight ", snipHeight, " .top=", (e.pageY - snipHeight) );} let d = e.pageY -snipHeight; ifra.parentNode.style.top   = (d > 0 ? d : 0 ) + "px"; }

  // *** show the fetched document; srcdoc avoids loading it a second time (relative URLs in it resolve against this page, so the endpoint uses absolute paths)
  ifra.srcdoc = html;

};



/**
 * Determines the wiki page a link points to, from its href.
 * @param {HTMLAnchorElement} a - The link.
 * @returns {string|null} Page name in URL form (e.g. Main_Page; underscores are accepted by MediaWiki), or null if the link
 *                        does not point to an existing page of this wiki that can be viewed (other server, edit or red link, old revision, Special: or Media:).
 */
function pageFromHref (a) {
  let url;
  try { url = new URL (a.href); } catch (ex) { return null; }                                // no or invalid href, e.g. selflinks without href
  if (url.origin !== location.origin) { return null; }                                       // other server
  if (["action", "oldid", "diff"].some (p => url.searchParams.has (p))) { return null; }     // edit links, red links (action=edit&redlink=1), old revisions, diffs
  let page = url.searchParams.get ("title");                                                 // form /wiki-dir/index.php?title=Main_Page
  if (page === null) {                                                                       // form /wiki-dir/index.php/Main_Page (wgArticlePath = /wiki-dir/index.php/$1)
    const prefix = mw.config.get ("wgArticlePath").replace ("$1", "");
    if (!url.pathname.startsWith (prefix)) { return null; }
    page = decodeURIComponent (url.pathname.substring (prefix.length));
  }
  const title = mw.Title.newFromText (page);
  if (title === null || title.getNamespaceId () < 0) { return null; }                        // invalid name, Special: or Media:
  return page;
}


// TODO: double escape turns off the nippets for this page - and gives feedback  TODO: also implement turnign on and off as part of the UI clickable section in the sidebar
// TODO: do these snippets also work on top of latex parsifal links ????

/**
 * 
 * @param {string} id    string identifying the iframe 
 * @param {*} width 
 * @param {*} height 
 * @param {string} title   optional title for display in the titlebar of the snippet
 * @returns 
 */

function getSnipFrame ( id, width, height, title ) {
  let ifra = document.getElementById ( id );
  if (ifra) {return ifra;}

  let container = document.createElement ("div");
  container.style = "box-sizing:border-box;position: absolute; resize:both; overflow-y:scroll; overflow-x:hidden; width: "+width+"px; height:"+height+"px; min-width:100px; min-height:20px; border:1px solid black; background-color:white;box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1), 0 6px 20px rgba(0, 0, 0, 0.1);";
  
  ifra      = document.createElement ("iframe");
  ifra.id   = id;
  ifra.style = "position:absolute; bottom:0px;background:white; box-sizing:border-box;border:0px; height:calc(100% - 20px); width:100%; overflow:hidden;"; // height:400px; width:800px; z-index:80000; position:relative; top:30px;";

  let bar = document.createElement ("div"); // titlebar of the frame
  bar.style = "position:absolute; box-sizing:border-box;text-align:center; height:20px; width:100%;left:20px;user-select:none; background-color:AliceBlue;border-width:0px 0px 1px 1px;border-color:grey;border-style:solid; cursor:move;";
  bar.innerHTML = (title ? title : "Snip");
  bar.title = "Doubleclick to toggle";

  // if the container has a .hasOldHeight then this denotes the size to which we open it after a double click
  // if the container has no .hasOldHeight then it closes to a small line only 
  bar.addEventListener ("dblclick", (e) => {
    if (e.target.parentNode.hasOldHeight)  { e.target.parentNode.style.height = e.target.parentNode.hasOldHeight; e.target.parentNode.hasOldHeight = false;}
    else                                    { e.target.parentNode.hasOldHeight = e.target.parentNode.style.height;  e.target.parentNode.style.height="20px";}
  });

  const resizeObserver = new ResizeObserver(ents => {
    for (let ent of ents) {
      console.log (`DIV resized to ${ent.contentRect.width}px x ${ent.contentRect.height}px`);
      if (ent.contentRect.width < 0 || ent.contentRect.height < 100) {return;}  // ignore too small as well as == 0 (happens when removed)
      localStorage.setItem ( "snipWidth", ent.contentRect.width);
      localStorage.setItem ( "snipHeight", ent.contentRect.height);
      ent.target.hasOldHeight = null; // if we do a double click after a resize we collapse it to small

    }
  });

  resizeObserver.observe (container);


  // define element on which we can close the snip element
  let closer = document.createElement ("div");
  closer.style = "box-sizing:border-box; border-bottom:1px solid grey; position:absolute; top:0px; left:0px; width:20px; min-width:20px; height:20px; min-height:20px; max-height:20px; background-color:lightgray; text-align:center; cursor:pointer;";
  closer.title = "Close this frame";
  closer.innerHTML = "&times;";

  // wire up the closing action for a click on the closing element
  closer.addEventListener ("click", (e) => {e.target.parentNode.parentNode.removeChild (e.target.parentNode);});

  // add all these decorating elements to the container
  container.appendChild (bar);
  container.appendChild (closer);
  container.appendChild (ifra);

  document.body.appendChild(container);


  let isDragging = false;
  let offsetX, offsetY;

  bar.addEventListener('pointerdown', (e) => {
    bar.setPointerCapture (e.pointerId);
    isDragging = true;
    offsetX = e.clientX - container.getBoundingClientRect().left;
    offsetY = e.clientY - container.getBoundingClientRect().top;
    bar.style.cursor = 'grabbing';
    e.preventDefault();  // Prevent text selection
  });

  bar.addEventListener('pointermove', (e) => { if (isDragging) { container.style.left = `${e.clientX - offsetX}px`; container.style.top = `${e.clientY - offsetY}px`; } } );
  bar.addEventListener('pointerup', (e) => { isDragging = false;  bar.releasePointerCapture (e.pointerId);  bar.style.cursor = 'move'; });
  bar.addEventListener('pointercancel', (e) => { if (isDragging) {isDragging = false; bar.releasePointerCapture(e.pointerId); bar.style.cursor = 'move'; } } );

  return ifra;
} /** end get snip frame */






let windowList = [];

// slots for positions of externally opened windows
let slots = new Array (null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null);

// implement proper opening of links by the user
//
/*
data-view=
  small           opens on the left side in a reasonable small size 
  medium  opens on the left side in a reasonable medium size 
  large             opens in a new window, similar size as opener
*/

// CAVE: attributes are not case sensitive in html!
// CAVE: we need the Math.random below since otherwise we have the same name for the target window and this may lead to some spurous "about:" window opening somewhere else. do not know why.

function onReady () {
  const GAP = 30;     // distance for distinguishing different slot positions
  const SKIP = 80;    // distance which we skip for menu area in MacOS

  const WINDOW     = 0;
  const SMALL_SIDE = 1;
  const LARGE_SIDE = 2;

  // helper function for positioning externally opened windows
  const helper2 = (mode) => {
    const index = slots.findIndex ( entry => entry === null || (entry && entry.closed === true) );  // find the first slot which is unused or has been closed
    let left, top, h, w;
    switch (mode) {
      case WINDOW:
       left = -1000 + index * GAP;   // -1000 for the left monitor
        top  = SKIP + index * GAP;
        h    = window.screen.availHeight - SKIP - index * GAP ;
        w    = window.width;
        break;
      case SMALL_SIDE:
        left = -1000 + index * GAP;   // -1000 for the left monitor
        top  = SKIP + index * GAP;
        h    = window.screen.availHeight/2 - SKIP ;
        w    = 800;
        break;

      case LARGE_SIDE:
        left = -1000 + index * GAP;   // -1000 for the left monitor
        top  = SKIP + index * GAP;
        h    = window.screen.availHeight - SKIP - index * GAP ;
        w    = 800;
        break;
    }
    let ret = `left=${left},top=${top},height=${h},width=${w}`;  // note: if we add noopener here then window.open returns null and we cannot determine the closing status of the window any longer
    console.log ("helper2 returning: " + ret);
  return ret;
  };

  const ins = (win) => { // inserts a fresh window into the slot table, into an empty slot or a slot whose window was closed by the user.
    const index = slots.findIndex ( entry => entry === null || (entry && entry.closed === true) );
    slots [index] = win;
  };


  // given the target anchor element, return the URL for the endpoint to be loaded: either normal or full view endpoint
  // full === true        forces content endpoint
  // full === false       forces normal page
  // full === undefined   do auto detection
  const getEndpoint = (t, full) => { console.log ("getEndpoint called with: " + t);
    if ( full === false || ( full === undefined && t.classList.contains ("external") ) ) { return t.href;}    // for external links it is always the original href attribute

    const urlObj = new URL(t);
    const params = new URLSearchParams(urlObj.search);
    const title  = params.get('title');      // Returns null if 'title' does not exist
    const action = params.get ('action');    // need to check this to prevent error on edit links 
    const pathComponents = urlObj.pathname.split('/').filter(Boolean);
    const lastComponent = pathComponents.length > 0 ? pathComponents[pathComponents.length - 1] : null;      // Return the last component, or null if there is none

    // use a fallback 
    let fullviewEndpoint = t.getAttribute ("data-useendpoint") ||   mw.config.get('wgServer') + "/" + mw.config.get('wgScriptPath') + "/extensions/DantePresentations/endpoints/showEndpoint.php";  // 
 
//      let scriptPath = mw.config.get('wgScriptPath'); // TODO
//      let scer = mw.config.get('wgServer);

//fullviewEndpoint =  $wgServer."/".$wgScriptPath . "/extensions/DantePresentations/endpoints/showEndpoint.php";

    console.log ("fullviewEndpoint=", fullviewEndpoint);
    console.log ("title=", title);

    // const finalist = fullviewEndpoint + "?" + fullviewQuery + "&" + title;
    const finalist = fullviewEndpoint + "?" + "wiki-wgtitle=" + title;

//    if (fullviewQuery === null || fullviewEndpoint === null ) {console.error ("Could not properly form DanteLink endpoint" ); return t.href;}
    if (action !== null) {console.warn ("non-view action found for DanteLink mechanism"); return t.href;}

    console.log ("getEndpoint returning: ", finalist);
    return finalist; 
  };  // *** END getEndpoint


  $('a[data-view=large]').click(  (e)   => {  e.preventDefault();   var win = window.open( getEndpoint (e.currentTarget) , "_"+Math.random(), helper2 (WINDOW) )     ;  ins (win);  return false; });
  $('a[data-view=small]').click(  (e)   => {  e.preventDefault();   var win = window.open( getEndpoint (e.currentTarget) , "_"+Math.random(), helper2 (SMALL_SIDE) ) ;  ins (win);  return false; });
  $('a[data-view=medium]').click( (e)   => {  e.preventDefault();   var win = window.open( getEndpoint (e.currentTarget) , "_"+Math.random(), helper2 (LARGE_SIDE) ) ;  ins (win);  return false; });

    // external links always open in a fresh tab
   // $('a[class*="external"]').click( () => { e.preventDefault (); window.open(this.href, "_blank", "noopener=1,noreferrer=1");  return false; });


  
   // delayed popup on every internal link of the page content, except links to sections of the same page (#section)
   activateMouseover ('.mw-parser-output a[href]', checkPopup, 1000, 'danteHoverPending', a => !a.getAttribute ('href').startsWith ('#') && pageFromHref (a) !== null);

  /**
   * Makes the page title a switch for the invisible snips (<snip invisible> of DanteSnippets): a click on the title shows them, a second click hides them again.
   * Only active if the page contains such a snip; the title then gets the class danteSnipToggle (pointer cursor) and a tooltip.
   * The visibility is controlled by the class danteShowInvisibleSnips on <body>, see danteLinks.css.
   * @returns {void}
   */
  function activateSnipToggle () {
    const heading = document.getElementById ("firstHeading");
    if (!heading || !document.querySelector (".mw-parser-output .dante-snip[hidden]")) { return; }   // no title or no invisible snip: nothing to do
    heading.classList.add ("danteSnipToggle");
    heading.title = "Click to show or hide the invisible snips";
    heading.addEventListener ("click", () => { document.body.classList.toggle ("danteShowInvisibleSnips"); });
  }

  activateSnipToggle ();   // click on the page title shows / hides the invisible snips

  /**
   * Instruments elements with a delayed hover: on entering, `className` is added at once; after `delay` ms it is removed again and `callback` is called.
   * Afterwards the element stays inactive until the pointer has left it.
   * Leaving the element or opening the context menu (right-click) before the delay has passed cancels the callback and removes the class;
   * after a context menu the element also stays inactive until the pointer has left it.
   * Uses mouseenter/mouseleave, which (unlike mouseover/mouseout) do not fire again when the pointer moves between child elements,
   * and whose e.target is always the instrumented element itself.
   * Elements added to the page later are not instrumented.
   * The title attribute of every instrumented element is removed, so no browser tooltip appears.
   * @param {string} selector                               - CSS selector of the elements to instrument.
   * @param {function(MouseEvent, Element): void} callback  - Called after the delay with the original mouseenter event and the element;
   *                                                          e.target is still valid then, but e.currentTarget is already null.
   * @param {number} [delay=700]                            - Delay in milliseconds between entering the element and calling `callback`.
   * @param {string} [className='danteHoverPending']        - CSS class present on the element while the callback is pending.
   * @param {?function(Element): boolean} [filter=null]     - Optional; only elements for which it returns true are instrumented.
   * @returns {void}
   */
  function activateMouseover (selector, callback, delay = 700, className = 'danteHoverPending', filter = null) {
    document.querySelectorAll (selector).forEach (el => {
      if (filter && !filter (el)) { return; }               // element not wanted
      el.removeAttribute ("title");                         // the browser tooltip would cover the hover popup
      let timer = null;     // pending timeout while the pointer rests on the element
      let used  = false;    // true after the callback ran or a context menu was opened, until the pointer leaves the element

      // cancel a pending callback and remove the class
      const cancel = () => { if (timer !== null) { clearTimeout (timer);  timer = null;  el.classList.remove (className); } };

      // entering: add the class at once, call the callback after the delay
      el.addEventListener ("mouseenter", (e) => {
        if (used || timer !== null) { return; }                            // inactive until the pointer has left
        el.classList.add (className);
        timer = setTimeout (() => { timer = null;  used = true;  el.classList.remove (className);  callback (e, el); }, delay);
      });

      // context menu (right-click): no callback, inactive until the pointer has left
      el.addEventListener ("contextmenu", () => { cancel ();  used = true; });

      // leaving: cancel a pending callback and re-enable the element
      el.addEventListener ("mouseleave", () => { cancel ();  used = false; });
    });
  }




  let startX, startY;  // for the detection of the drag distance
  $("a").on("dragstart", async function(event) {startX = event.originalEvent.pageX; startY = event.originalEvent.pageY; 
   let details = await window.getScreenDetails();
   // console.log (details);
   // await requestPermission();
  });

 $("a").on("drag", function(e) {
    let endX = e.originalEvent.pageX; let endY = e.originalEvent.pageY;
    let dist = Math.sqrt(Math.pow(endX - startX, 2) + Math.pow(endY - startY, 2));
    if      ( dist > 20 && dist < 40) {e.originalEvent.target.style.border= "3px solid blue";}
    else if ( dist >= 40) {e.originalEvent.target.style.border= "3px solid red";}
  } );

  $("a").on("dragend", function (e) {let endX = e.originalEvent.pageX; let endY = e.originalEvent.pageY;
     let dist = Math.sqrt(Math.pow(endX - startX, 2) + Math.pow(endY - startY, 2));
     e.originalEvent.target.style.border= "0px solid red";
     if ( dist > 20 && dist < 40) { var win = window.open (getEndpoint (e.currentTarget.href, true), "_"+Math.random(), helper2 () ); ins (win); }
     else if ( dist >= 40)        { var win = window.open (getEndpoint (e.currentTarget.href, true), "_"+Math.random(), helper2 () ); ins (win); }

  });

//  console.error ("dantelinks:onready completed");

}



$(onReady);

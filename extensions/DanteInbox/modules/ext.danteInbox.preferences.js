/* DanteInbox: "Add an email account" button in Special:Preferences.
 * Replaces core's cloner.js handling for this one field, since core binds its handler once per firing of htmlform.enhance,
 * which Special:Preferences fires twice (document and tab panel), so one click added two accounts. See includes/AccountsCloner.php.
 */
( function () {
  let counter = 0;  // makes the keys and ids of new rows unique

  /**
   * Append a new, empty account block to the cloner list which precedes the button.
   *
   * @param {jQuery} $button The element carrying the create button class (OOUI widget or plain input)
   */
  function appendRow( $button ) {
    const $ul = $button.prevAll( 'ul.mw-htmlform-cloner-ul' ).first();
    if ( !$ul.length ) { return; }                                                          // unexpected markup: do nothing
    counter++;
    const html = String( $ul.attr( 'data-template' ) )                                     // attr instead of data: no type conversion by jQuery
      .replace( new RegExp( mw.util.escapeRegExp( String( $ul.attr( 'data-unique-id' ) ) ), 'g' ), 'dinbox' + counter )  // field names and ids of the new row
      .replace( /(ooui-php-[0-9]*)/gm, '$1-dinbox' + counter );                             // OOUI widget ids must be unique as well (same as core)
    const $li = $( '<li>' ).addClass( 'mw-htmlform-cloner-li' ).html( html ).appendTo( $ul );
    mw.hook( 'htmlform.enhance' ).fire( $li );                                              // core wires the remove button, hide-if and widgets of the new row
  }

  /**
   * One delegated handler for the whole document; it is registered exactly once, however often htmlform.enhance fires.
   *
   * @param {jQuery.Event} e
   */
  $( document ).on( 'click', '.danteinbox-cloner-create-button', function ( e ) {
    const $button = $( this ).closest( '.danteinbox-cloner-create-button' );
    if ( $button.hasClass( 'oo-ui-widget-disabled' ) ) { return; }                         // respect a disabled form
    e.preventDefault();                                                                     // do not submit the form
    appendRow( $button );
  } );
}() );

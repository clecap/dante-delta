/**
 * DanteBot: browser side of the chat interface on pages in namespace Bot.
 * Sends questions and settings to the API module action=dantebot, which stores every change as a revision of the page.
 */
( function () {
  'use strict';

  const config = require( './config.json' );  // DanteBotTimeout
  const api = new mw.Api();

  /**
   * Show the times of messages in the local time zone of the browser.
   *
   * @param {Element} container
   */
  function localizeTimes( container ) {
    container.querySelectorAll( 'time.dantebot-time[datetime]' ).forEach( ( el ) => {
      const d = new Date( el.getAttribute( 'datetime' ) );
      if ( !isNaN( d ) ) { el.textContent = d.toLocaleString(); el.title = el.getAttribute( 'datetime' ); }  // keep UTC as tooltip
    } );
  }

  /**
   * Readable text of an API failure.
   *
   * @param {string} code Error code given by mw.Api
   * @param {Object} data Response
   * @return {string}
   */
  function errorText( code, data ) {
    if ( data && data.error && data.error.info ) { return data.error.info; }
    if ( code === 'http' && data && data.textStatus === 'timeout' ) { return mw.msg( 'danteinbox-bot-timeout' ); }
    return code || 'unknown error';
  }

  /**
   * Wire up one bot interface.
   *
   * @param {HTMLElement} root The .dantebot element
   */
  function init( root ) {
    const title = root.dataset.title;
    const transcript = root.querySelector( '.dantebot-transcript' );
    const footer = root.querySelector( '.dantebot-footer' );
    const input = root.querySelector( '.dantebot-input' );
    const send = root.querySelector( '.dantebot-send' );
    const status = root.querySelector( '.dantebot-status' );
    const fields = footer.querySelectorAll( '.dantebot-settings [name], .dantebot-system [name]' );
    let busy = false;
    let timer = null;

    localizeTimes( transcript );

    /**
     * Current settings of the footer form.
     *
     * @return {Object}
     */
    function readSettings() {
      const s = {};
      fields.forEach( ( f ) => { s[ f.name ] = f.value; } );
      return s;
    }

    /**
     * Show a status line, optionally as error and with a retry button.
     *
     * @param {string} text
     * @param {string} [kind] 'error' or 'progress'
     * @param {boolean} [retry] Whether to offer the "Get answer" button
     */
    function setStatus( text, kind, retry ) {
      status.textContent = text;
      status.className = 'dantebot-status' + ( kind ? ' dantebot-status-' + kind : '' );
      if ( retry ) {  // repeat the answer request for a pending question
        const b = document.createElement( 'button' );
        b.type = 'button';
        b.className = 'dantebot-retry';
        b.textContent = mw.msg( 'danteinbox-bot-retry' );
        b.addEventListener( 'click', answer );
        status.append( ' ', b );
      }
    }

    /**
     * Enable or disable the controls during a request.
     *
     * @param {boolean} on
     */
    function setBusy( on ) {
      busy = on;
      send.disabled = on;
      input.readOnly = on;
      root.classList.toggle( 'dantebot-busy', on );
      if ( !on && timer ) { clearInterval( timer ); timer = null; }
    }

    /**
     * Insert the HTML of a new message, update the statistics and scroll to it.
     *
     * @param {Object} r API result with html and stats
     */
    function addMessage( r ) {
      const holder = document.createElement( 'div' );
      holder.innerHTML = r.html;  // server-rendered and escaped
      const el = holder.firstElementChild;
      localizeTimes( el );
      transcript.insertBefore( el, transcript.querySelector( '.dantebot-empty' ) );  // the empty note stays last and is hidden by CSS
      root.dataset.pending = el.classList.contains( 'dantebot-msg-user' ) ? '1' : '0';
      Object.keys( r.stats || {} ).forEach( ( k ) => {
        const v = footer.querySelector( '[data-stat="' + k + '"]' );
        if ( v ) { v.textContent = mw.language.convertNumber( r.stats[ k ] ); }
      } );
      el.scrollIntoView( { behavior: 'smooth', block: 'start' } );
      mw.hook( 'wikipage.content' ).fire( $( el ) );  // let other modules enhance the new content
    }

    /**
     * Ask the server to get the answer for the pending question.
     *
     * @return {jQuery.Promise}
     */
    function answer() {
      setBusy( true );
      const start = Date.now();
      const tick = () => setStatus( mw.msg( 'danteinbox-bot-thinking', mw.language.convertNumber( Math.round( ( Date.now() - start ) / 1000 ) ) ), 'progress' );
      tick();
      timer = setInterval( tick, 1000 );  // elapsed seconds
      return api.postWithToken( 'csrf', { action: 'dantebot', op: 'answer', title: title, formatversion: 2 }, { timeout: ( config.DanteBotTimeout + 60 ) * 1000 } )
        .then( ( r ) => { addMessage( r.dantebot ); setStatus( '' ); } )
        .catch( ( code, data ) => { setStatus( mw.msg( 'danteinbox-bot-error', errorText( code, data ) ), 'error', true ); } )
        .always( () => { setBusy( false ); input.focus(); } );
    }

    /**
     * Store the question, then get the answer.
     */
    function ask() {
      const text = input.value;
      if ( busy || !text.trim() ) { return; }
      setBusy( true );
      setStatus( mw.msg( 'danteinbox-bot-sending' ), 'progress' );
      api.postWithToken( 'csrf', { action: 'dantebot', op: 'ask', title: title, text: text, settings: JSON.stringify( readSettings() ), formatversion: 2 } )
        .then( ( r ) => { input.value = ''; addMessage( r.dantebot ); setBusy( false ); return answer(); } )
        .catch( ( code, data ) => { setBusy( false ); setStatus( mw.msg( 'danteinbox-bot-error', errorText( code, data ) ), 'error' ); } );  // question stays in the input field
    }

    /**
     * Store changed settings immediately.
     */
    function saveSettings() {
      if ( busy ) { return; }  // will be stored with the question anyway
      api.postWithToken( 'csrf', { action: 'dantebot', op: 'settings', title: title, settings: JSON.stringify( readSettings() ), formatversion: 2 } )
        .then( ( r ) => { if ( r.dantebot.changed ) { setStatus( mw.msg( 'danteinbox-bot-settings-saved' ) ); } } )
        .catch( ( code, data ) => { setStatus( mw.msg( 'danteinbox-bot-error', errorText( code, data ) ), 'error' ); } );
    }

    /**
     * Add the models offered by the service to the suggestions of the model field.
     */
    function loadModels() {
      const list = root.querySelector( '#dantebot-models' );
      if ( !list ) { return; }
      api.postWithToken( 'csrf', { action: 'dantebot', op: 'models', formatversion: 2 } ).then( ( r ) => {
        const have = new Set( Array.from( list.options, ( o ) => o.value ) );
        r.dantebot.models.forEach( ( id ) => { if ( !have.has( id ) ) { const o = document.createElement( 'option' ); o.value = id; list.append( o ); } } );
      } );  // failures only mean fewer suggestions
    }

    // Enable the interface only for users who may use it
    mw.user.getRights().then( ( rights ) => {
      const editable = mw.config.get( 'wgIsProbablyEditable' ) || mw.config.get( 'wgRelevantPageIsProbablyEditable' );
      const rev = mw.config.get( 'wgRevisionId' );  // 0 in the edit action
      const oldRevision = rev > 0 && rev !== mw.config.get( 'wgCurRevisionId' );  // viewing an old version: do not continue from here
      if ( !editable || !rights.includes( 'dantebot' ) || oldRevision ) {
        setStatus( mw.msg( 'danteinbox-bot-readonly' ) );
        fields.forEach( ( f ) => { f.disabled = true; } );
        return;
      }
      input.disabled = false;
      send.disabled = false;
      send.addEventListener( 'click', ask );
      input.addEventListener( 'keydown', ( e ) => { if ( e.key === 'Enter' && ( e.ctrlKey || e.metaKey ) ) { e.preventDefault(); ask(); } } );  // Ctrl+Enter sends
      fields.forEach( ( f ) => f.addEventListener( 'change', saveSettings ) );
      if ( root.dataset.pending === '1' ) { setStatus( mw.msg( 'danteinbox-bot-pending' ), 'error', true ); }  // question without answer, e.g. after an error
      loadModels();
      if ( mw.config.get( 'wgAction' ) === 'edit' || !transcript.querySelector( '.dantebot-msg' ) ) { input.focus(); }
    } );

    const msgs = transcript.querySelectorAll( '.dantebot-msg' );
    const last = msgs[ msgs.length - 1 ];
    if ( last ) { last.scrollIntoView( { block: 'start' } ); }  // continue where the conversation ended
  }

  // Initialize every bot interface of the page (normally exactly one)
  $( () => { document.querySelectorAll( '.dantebot' ).forEach( init ); } );
}() );

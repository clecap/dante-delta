//alert ("ext.DanteBackup.specialpage.js loaded");

var siteName = mw.config.get('wgSiteName');

// alert (siteName);

function timestamp () {
  const d = new Date();
  return ( d.getFullYear().toString() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0") + "-at-" + String(d.getHours()).padStart(2, "0") + "-" + String(d.getMinutes()).padStart(2, "0") + "-" + String(d.getSeconds()).padStart(2, "0")   // seconds, as in DanteDump::archiveName
  );
}

// return a string describing the source selection
function getSrces () {
  return ["nopages", "listed", "category", "categories", "all"].map (
    txt => {
      let ele = document.getElementById ("mw-input-srces-" + txt);
      return (ele.checked ? txt : "" )
    }
   ).join('');
}


function getFiles () {
  return ["nofiles", "metadata", "separate", "include"].map (
    txt => {
      let ele = document.getElementById ("mw-input-files-" + txt);
      return (ele.checked ? txt : "" )
    }
   ).join('');
}


// return a string describing the source selection
function getSrcFeatures () {
  return ["current", "allrevisions"].map (
    txt => {
      let ele = document.getElementById ("mw-input-srcFeatures-" + txt);
      return (ele.checked ? txt : "" )
    }
   ).join('');
}

function getSuffix ( sup=false ) { // if sup true then suppress the gz (needed for tar)
  let compressed = document.getElementById ("mw-input-compressed").checked;
  let encrypted  = document.getElementById ("mw-input-encrypted").checked;
  if (sup !== true) {}

  return (sup !== true ? (compressed ? ".gz" : "") : "") + (encrypted ? ".aes"  : "");
}

function wireup () {
  ["nopages", "listed", "category", "categories", "all"].forEach ( txt => document.getElementById ("mw-input-srces-" + txt).addEventListener ('change', initialize));
  ["currentversion", "allrevisions"].forEach ( txt => document.getElementById ("mw-input-srcFeatures-" + txt).addEventListener ('change', initialize));
  ["mw-input-compressed",  "mw-input-encrypted"].forEach ( txt => document.getElementById (txt).addEventListener ('change', initialize) );
  ["nofiles", "metadata", "separate", "include"].forEach ( txt => document.getElementById ("mw-input-files-" + txt).addEventListener ('change', initialize));
  document.getElementById ("mw-input-tag").addEventListener ("input", initialize );

  // prevent automatic submit on enter in the input field
 // document.getElementById ("mw-input-tag").addEventListener ('keydown', (e) => {
 //   if (e.key === 'Enter' || e.keyCode === 13) {e.preventDefault();}
 // });

}


function initialize () {
  console.error ("running initialize");
  let eleTag = document.getElementById ("mw-input-tag");      
  let eleFinalName = document.getElementById ("mw-input-archiveName");

  eleFinalName.value = siteName + "-" + eleTag.value + "-" +timestamp () + "-" + getSrces() + "-" + getSrcFeatures() + "-" + getFiles() + ".xml" + getSuffix();
}

/**
 * Show the SSH / SCP fields of a form only while its target SSH / SCP is selected.
 *
 * @param {HTMLFormElement} form A dump form containing the target radio buttons
 */
function toggleScpFields ( form ) {
  const ssh = form.querySelector ( "input[name='target'][value='ssh']" );
  form.querySelectorAll ( ".dante-scp-field" ).forEach ( ele => { ele.hidden = !( ssh && ssh.checked ); } );
}

/**
 * Show the password fields of a form only while Encrypt is checked, and check that both entries are the same.
 *
 * @param {HTMLFormElement} form A dump form containing the Encrypt checkbox
 */
function toggleEncFields ( form ) {
  const on = form.querySelector ( "input[name='encrypted']" ).checked;
  form.querySelectorAll ( ".dante-enc-field" ).forEach ( ele => { ele.hidden = !on; } );

  // hidden fields are disabled, so they neither block the submit nor send a password
  const pw  = form.querySelector ( "input[name='encpw']" );
  const pw2 = form.querySelector ( "input[name='encpw2']" );
  [ pw, pw2 ].forEach ( ele => { ele.required = on;  ele.disabled = !on; } );
  pw2.setCustomValidity ( pw.value === pw2.value ? "" : "The passwords do not match" );   // blocks the submit and is shown by the browser
}

// wire up every dump form with an Encrypt checkbox; done before wireup, so a failure there cannot prevent it
document.querySelectorAll ( "form" ).forEach ( form => {
  if ( !form.querySelector ( "input[name='encrypted']" ) ) { return; }
  [ "encrypted", "encpw", "encpw2" ].forEach ( name => form.querySelector ( `input[name='${name}']` ).addEventListener ( "input", () => toggleEncFields ( form ) ) );
  window.addEventListener ( "pageshow", () => toggleEncFields ( form ) );   // the browser may restore the checkbox when going back
  toggleEncFields ( form );
} );

// wire up every dump form with target radio buttons; done before wireup, so a failure there cannot prevent it
document.querySelectorAll ( "form" ).forEach ( form => {
  if ( !form.querySelector ( "input[name='target']" ) ) { return; }
  form.querySelectorAll ( "input[name='target']" ).forEach ( radio => radio.addEventListener ( "change", () => toggleScpFields ( form ) ) );
  toggleScpFields ( form );
} );

wireup();
initialize ();


<?php
namespace MediaWiki\Extension\DanteInbox;

use MediaWiki\HTMLForm\Field\HTMLFormFieldCloner;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\HTMLForm\HTMLFormField;
use MediaWiki\Parser\Sanitizer;

/**
 * Cloner field for the email accounts whose create button is handled by our own script (modules/ext.danteInbox.preferences.js).
 *
 * Reason: core's cloner.js binds its click handler on every firing of the hook htmlform.enhance. Special:Preferences fires that hook
 * for the whole document and again for the tab panel when it is opened, so the core button would add two rows per click (MediaWiki 1.43).
 * The button therefore gets a different CSS class which core's cloner.js does not know. Without JavaScript the button still works as a submit button.
 */
class AccountsCloner extends HTMLFormFieldCloner {

  /** CSS class of the create button, used by modules/ext.danteInbox.preferences.js */
  public const CREATE_CLASS = 'danteinbox-cloner-create-button';

  /**
   * Same as the core implementation, except for the CSS class.
   *
   * @return HTMLFormField
   */
  protected function getCreateButtonHtml(): HTMLFormField {
    $name = "{$this->mName}[create]";  // non-JS clients submit this, which the core field handles
    return HTMLForm::loadInputFromParameters( $name, [
      'type' => 'submit', 'formnovalidate' => true, 'name' => $name,
      'id' => Sanitizer::escapeIdForAttribute( "{$this->mID}--create" ),
      'cssclass' => self::CREATE_CLASS,
      'default' => $this->getMessage( $this->mParams['create-button-message'] ?? 'htmlform-cloner-create' )->text(),
      'disabled' => $this->mParams['disabled'] ?? false,
    ], $this->mParent );
  }
}

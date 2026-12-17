<?php

// Command line script, called by DanteRestore: restores the preferences of a user from a JSON dump as made by DanteDump

use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\MediaWikiServices;
use MediaWiki\Preferences\DefaultPreferencesFactory;
use MediaWiki\User\Options\UserOptionsManager;
use MediaWiki\User\User;

require_once __DIR__ . '/../../maintenance/Maintenance.php';

class RestorePreferences extends Maintenance {

  private array     $kinds;      // preference name => kind, as determined by MediaWiki
  private ?HTMLForm $form;       // form of Special:Preferences, whose fields validate the values
  private array     $current;    // current preferences of the user

  public function __construct () {
    parent::__construct();
    $this->addDescription ( 'Reads a JSON object { "preference-name": value, ... } from stdin and sets these preferences for a user. Other preferences stay unchanged.' );
    $this->addOption ( 'user', 'Name of the user whose preferences are restored', true, true );
    $this->addOption ( 'dry-run', 'Only report what would be changed' );
  }

  /**
   * Restore the preferences. Output contains only names of preferences, never values, since these may be credentials.
   *
   * @return void
   */
  public function execute () {
    $services = MediaWikiServices::getInstance();
    $manager  = $services->getUserOptionsManager();

    // the user must exist
    $user = $services->getUserFactory()->newFromName ( $this->getOption ( 'user' ) );
    if ( !$user || !$user->isRegistered() ) { $this->fatalError ( "Unknown user" ); }
    $user = $user->getInstanceForUpdate();

    // the whole input must be a JSON object, so a damaged file changes nothing
    $prefs = json_decode ( stream_get_contents ( STDIN ) );
    if ( !is_object ( $prefs ) ) { $this->fatalError ( "Input is not a JSON object with preferences" ); }
    $prefs = get_object_vars ( $prefs );

    $this->prepareValidation ( $user, $prefs );

    // set what differs and is valid
    $changed = [];  $skipped = [];  $same = 0;
    foreach ( $prefs as $name => $value ) {
      $name = (string) $name;   // PHP turns numeric keys into integers
      if ( $this->isCurrent ( $name, $value ) )                        { $same++; continue; }
      if ( ( $reason = $this->reject ( $name, $value ) ) !== null )    { $skipped[] = "$name ($reason)"; continue; }
      $manager->setOption ( $user, $name, $value );   // null resets to the default
      $changed[] = $name;
    }
    $dry = $this->hasOption ( 'dry-run' );
    if ( $changed && !$dry ) { $user->saveSettings(); }   // as in the MediaWiki API module for options

    // report
    $this->output ( "Preferences in the file: " . count ( $prefs ) . "\n" );
    $this->output ( "Already up to date: $same\n" );
    $this->output ( ( $dry ? "Would be changed: " : "Changed: " ) . count ( $changed ) . ( $changed ? "\n  " . implode ( "\n  ", $changed ) : "" ) . "\n" );
    $this->output ( "Skipped: " . count ( $skipped ) . ( $skipped ? "\n  " . implode ( "\n  ", $skipped ) : "" ) . "\n" );
  }

  /**
   * Collect what is needed for checking the preferences: same approach as in the MediaWiki API module for options (ApiOptionsBase).
   *
   * @param User  $user  User whose preferences are restored
   * @param array $prefs Preferences to be restored, name => value
   * @return void
   */
  private function prepareValidation ( User $user, array $prefs ): void {
    $factory = MediaWikiServices::getInstance()->getPreferencesFactory();
    $context = RequestContext::getMain();
    $context->setUser ( $user );
    $context->setTitle ( SpecialPage::getTitleFor ( 'Preferences' ) );   // forms need a title
    $this->current = MediaWikiServices::getInstance()->getUserOptionsManager()->getOptions ( $user );
    $this->kinds   = $factory->getResetKinds ( $user, $context, $prefs );
    $this->form    = new HTMLForm ( DefaultPreferencesFactory::simplifyFormDescriptor ( $factory->getFormDescriptor ( $user, $context ) ), $context );
  }

  /**
   * Whether the preference already has this value. The database stores strings, so scalars are compared as strings, e.g. true equals "1".
   *
   * @param string $name
   * @param mixed  $value
   * @return bool
   */
  private function isCurrent ( string $name, $value ): bool {
    $old = $this->current[$name] ?? null;
    if ( $old === null || $value === null ) { return $old === $value; }
    return is_scalar ( $old ) && is_scalar ( $value ) && (string) $old === (string) $value;
  }

  /**
   * Check whether the preference can be set to this value; may be normalized for options stored as boolean.
   *
   * @param string $name
   * @param mixed  &$value
   * @return string|null Reason for rejecting it, without the value; null if it is fine
   */
  private function reject ( string $name, &$value ): ?string {
    if ( $value !== null && !is_scalar ( $value ) )                                                       { return "not a simple value"; }
    if ( is_string ( $value ) && strlen ( $value ) > UserOptionsManager::MAX_BYTES_OPTION_VALUE )       { return "value too long"; }

    switch ( $this->kinds[$name] ?? 'unused' ) {
      case 'registered':   // shown in Special:Preferences: validated by its form field
        if ( $value === null ) { return null; }
        return $this->form->getField ( $name )->validate ( $value, $this->current ) === true ? null : "value not valid in this wiki";
      case 'registered-multiselect':
      case 'registered-checkmatrix':
        if ( $value !== null ) { $value = (bool) $value; }
        return null;
      case 'userjs':       // set by user scripts
        return strlen ( $name ) <= 255 && preg_match ( '/^[a-zA-Z0-9_-]+\z/', $name ) ? null : "illegal name";
      case 'special':
        return "cannot be set as preference";
      default:
        return "unknown in this wiki";
    }
  }

}

$maintClass = RestorePreferences::class;
require_once RUN_MAINTENANCE_IF_MAIN;

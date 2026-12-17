<?php

use MediaWiki\Hook\SkinTemplateNavigation__UniversalHook;

/** Moves selected entries from the tab line into the "More" menu. Registered via HookHandlers, so it runs after legacy-style handlers such as JsonForms. */
class DanteTabsMoreMenu implements SkinTemplateNavigation__UniversalHook {

  private const MOVE_TO_MORE = [ 'slotedit', 'jsonedit' ];  // keys set by JsonForms: "Edit slots", "Edit schema"

  /**
   * Moves the entries listed in MOVE_TO_MORE from 'views' (tab line) to 'actions' ("More" menu).
   *
   * @param SkinTemplate $sktemplate the current skin
   * @param array &$links            the navigation menus, modified in place
   * @return void
   */
  public function onSkinTemplateNavigation__Universal( $sktemplate, &$links ): void {
    foreach ( self::MOVE_TO_MORE as $key ) {
      if ( !isset( $links['views'][$key] ) ) { continue; }  // entry was not generated for this page or user
      $links['actions'][$key] = $links['views'][$key];
      unset( $links['views'][$key] );
    }
  }
}

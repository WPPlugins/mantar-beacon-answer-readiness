/**
 * Beacon in the block editor: a sidebar (like Yoast SEO's) plus a short
 * summary in the document settings panel. Uses wp.editor's slots, falling
 * back to wp.editPost's on WordPress versions before 6.6.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var editorSlots = wp.editor || {};
	var editPostSlots = wp.editPost || {};
	var PluginSidebar = editorSlots.PluginSidebar || editPostSlots.PluginSidebar;
	var PluginSidebarMoreMenuItem = editorSlots.PluginSidebarMoreMenuItem || editPostSlots.PluginSidebarMoreMenuItem;
	var PluginDocumentSettingPanel = editorSlots.PluginDocumentSettingPanel || editPostSlots.PluginDocumentSettingPanel;

	if ( ! PluginSidebar || ! window.beaconPanel || ! wp.plugins ) {
		return;
	}

	var SIDEBAR = 'beacon-sidebar';

	function openSidebar() {
		var name = 'beacon/' + SIDEBAR;
		var editPostStore = wp.data.dispatch( 'core/edit-post' );
		if ( editPostStore && editPostStore.openGeneralSidebar ) {
			editPostStore.openGeneralSidebar( name );
			return;
		}
		var interfaceStore = wp.data.dispatch( 'core/interface' );
		if ( interfaceStore && interfaceStore.enableComplementaryArea ) {
			interfaceStore.enableComplementaryArea( 'core', name );
		}
	}

	function BeaconEditorPlugin() {
		var postId = wp.data.useSelect( function ( select ) {
			return select( 'core/editor' ).getCurrentPostId();
		}, [] );

		return el(
			Fragment,
			null,
			PluginSidebarMoreMenuItem ? el( PluginSidebarMoreMenuItem, { target: SIDEBAR, icon: 'visibility' }, __( 'Beacon', 'mantar-beacon-answer-readiness' ) ) : null,
			el(
				PluginSidebar,
				{ name: SIDEBAR, title: __( 'Beacon', 'mantar-beacon-answer-readiness' ), icon: 'visibility' },
				el( window.beaconPanel.Panel, { postId: postId, context: 'block-editor' } )
			),
			PluginDocumentSettingPanel
				? el(
						PluginDocumentSettingPanel,
						{ name: 'beacon-summary', title: __( 'Beacon', 'mantar-beacon-answer-readiness' ), className: 'beacon-summary' },
						el( window.beaconPanel.Summary, { postId: postId, onOpen: openSidebar } )
				  )
				: null
		);
	}

	wp.plugins.registerPlugin( 'beacon', { render: BeaconEditorPlugin, icon: 'visibility' } );
} )( window.wp );

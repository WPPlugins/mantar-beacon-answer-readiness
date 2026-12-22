/**
 * Beacon in the classic editor: mounts the same panel in the Beacon meta box.
 */
( function ( wp ) {
	'use strict';

	wp.domReady( function () {
		var root = document.getElementById( 'beacon-panel-root' );
		if ( ! root || ! window.beaconPanel ) {
			return;
		}
		var postId = parseInt( root.getAttribute( 'data-post-id' ), 10 );
		window.beaconPanel.mount( root, { postId: postId, context: 'classic' } );
	} );
} )( window.wp );

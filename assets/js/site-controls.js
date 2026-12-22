( function ( wp, config ) {
	'use strict';
	var el = wp.element.createElement;
	var useEffect = wp.element.useEffect;
	var useState = wp.element.useState;
	var Button = wp.components.Button;
	var Notice = wp.components.Notice;
	var ToggleControl = wp.components.ToggleControl;
	var __ = wp.i18n.__;
	var root = document.getElementById( 'beacon-site-controls' );
	if ( ! root ) return;

	function App() {
		var view = root.dataset.view;
		var state = useState( null ), data = state[ 0 ], setData = state[ 1 ];
		var failure = useState( '' ), error = failure[ 0 ], setError = failure[ 1 ];
		var busyState = useState( '' ), busy = busyState[ 0 ], setBusy = busyState[ 1 ];
		var manualToken = useState( Object.keys( config.crawlers )[ 0 ] );
		var manualAllow = useState( true );
		var messageState = useState( {} ), messages = messageState[ 0 ], setMessages = messageState[ 1 ];
		useEffect( function () {
			wp.apiFetch( { path: config.restPath + view } ).then( setData ).catch( function ( reason ) { setError( reason.message || __( 'Beacon could not load these settings.', 'mantar-beacon-answer-readiness' ) ); } );
		}, [ view ] );

		function save( body, key ) {
			setBusy( key ); setError( '' ); setMessages( Object.assign( {}, messages, { [ key ]: __( 'Saving', 'mantar-beacon-answer-readiness' ) } ) );
			return wp.apiFetch( { path: config.restPath + view, method: 'POST', headers: { 'X-Beacon-Nonce': data.nonce }, data: body } )
				.then( function ( next ) { setData( next ); setMessages( Object.assign( {}, messages, { [ key ]: __( 'Confirmed', 'mantar-beacon-answer-readiness' ) } ) ); } )
				.catch( function ( reason ) {
					var changed = reason && ( reason.code === 'beacon_robots_overridden' || reason.code === 'beacon_robots_undo_conflict' );
					setMessages( Object.assign( {}, messages, { [ key ]: changed ? __( 'Changed by another plugin', 'mantar-beacon-answer-readiness' ) : __( 'Could not save', 'mantar-beacon-answer-readiness' ) } ) );
					setError( reason.message || __( 'Beacon could not save this setting.', 'mantar-beacon-answer-readiness' ) );
				} ).finally( function () { setBusy( '' ); } );
		}

		if ( error && ! data ) return el( Notice, { status: 'error', isDismissible: false }, error );
		if ( ! data ) return el( 'div', { className: 'beacon-control-skeleton', 'aria-label': __( 'Loading settings', 'mantar-beacon-answer-readiness' ) } );
		if ( view === 'llms' ) {
			var owns = data.owner === 'Beacon';
			return el( 'section', { className: 'beacon-control-panel' },
				error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
				el( 'h2', null, owns ? ( data.enabled ? __( 'Beacon publishes your llms.txt.', 'mantar-beacon-answer-readiness' ) : __( 'Publishing llms.txt is off.', 'mantar-beacon-answer-readiness' ) ) : data.owner + ' ' + __( 'publishes your llms.txt. Beacon checks it on every scan.', 'mantar-beacon-answer-readiness' ) ),
				owns ? el( ToggleControl, { label: __( 'Publish llms.txt', 'mantar-beacon-answer-readiness' ), checked: !! data.enabled, disabled: !! busy, onChange: function ( enabled ) { save( { enabled: enabled }, 'llms' ); } } ) : null,
				el( 'p', { role: 'status', 'aria-live': 'polite' }, messages.llms || '' ),
				owns && data.journal ? el( Button, { variant: 'secondary', disabled: !! busy, onClick: function () { save( { action: 'undo', journalId: data.journal.id }, 'llms' ); } }, __( 'Undo', 'mantar-beacon-answer-readiness' ) ) : null,
				owns ? el( 'pre', { className: 'beacon-file-preview' }, data.preview ) : null
			);
		}

		if ( data.physical ) return el( 'section', { className: 'beacon-control-panel' },
			el( Notice, { status: 'warning', isDismissible: false }, __( "Your site has a robots.txt file, so Beacon can't change it. Add these lines:", 'mantar-beacon-answer-readiness' ) ),
			el( wp.components.SelectControl, {
				label: __( 'Crawler', 'mantar-beacon-answer-readiness' ),
				value: manualToken[ 0 ], onChange: manualToken[ 1 ],
				options: Object.keys( config.crawlers ).map( function ( token ) { return { label: token, value: token }; } )
			} ),
			el( ToggleControl, { label: __( 'Allow this crawler', 'mantar-beacon-answer-readiness' ), checked: manualAllow[ 0 ], onChange: manualAllow[ 1 ] } ),
			el( 'pre', { className: 'beacon-file-preview' }, 'User-agent: ' + manualToken[ 0 ] + '\n' + ( manualAllow[ 0 ] ? 'Allow: /' : 'Disallow: /' ) )
		);
		var rows = Object.keys( config.crawlers ).map( function ( token ) {
			var allowed = data.rules[ token ] !== false;
			return el( 'tr', { key: token },
				el( 'th', { scope: 'row' }, token, el( 'span', { className: 'description beacon-crawler-vendor' }, config.crawlers[ token ] ) ),
				el( 'td', null, allowed ? __( 'Allowed', 'mantar-beacon-answer-readiness' ) : __( 'Blocked', 'mantar-beacon-answer-readiness' ) ),
				el( 'td', null, el( ToggleControl, { label: wp.i18n.sprintf( __( 'Allow %s on this site', 'mantar-beacon-answer-readiness' ), token ), hideLabelFromVision: true, checked: allowed, disabled: !! busy,
					onChange: function ( next ) { if ( next || window.confirm( __( 'Block this crawler from the whole site?', 'mantar-beacon-answer-readiness' ) ) ) save( { token: token, allowed: next }, token ); } } ) ),
				el( 'td', { role: 'status', 'aria-live': 'polite' }, messages[ token ] || '' )
			);
		} );
		return el( 'section', { className: 'beacon-control-panel' },
			error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
			el( 'table', { className: 'widefat striped beacon-crawler-table' }, el( 'caption', { className: 'screen-reader-text' }, __( 'AI crawler access', 'mantar-beacon-answer-readiness' ) ),
				el( 'thead', null, el( 'tr', null, el( 'th', null, __( 'Crawler', 'mantar-beacon-answer-readiness' ) ), el( 'th', null, __( 'Status', 'mantar-beacon-answer-readiness' ) ), el( 'th', null, __( 'Access', 'mantar-beacon-answer-readiness' ) ), el( 'th', null, __( 'Save state', 'mantar-beacon-answer-readiness' ) ) ) ), el( 'tbody', null, rows ) ),
			data.journal ? el( Button, { variant: 'secondary', disabled: !! busy, onClick: function () { save( { action: 'undo', journalId: data.journal.id }, 'undo' ); } }, __( 'Undo last crawler change', 'mantar-beacon-answer-readiness' ) ) : null
		);
	}

	if ( wp.element.createRoot ) {
		wp.element.createRoot( root ).render( el( App ) );
	} else {
		wp.element.render( el( App ), root );
	}
} )( window.wp, window.beaconSiteControls );

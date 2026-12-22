/**
 * Beacon editor panel.
 *
 * Plain ES2017 on WordPress's script globals (wp.element, wp.components,
 * wp.data, wp.apiFetch, wp.i18n). No build step, no bundler, no JSX.
 * Used by the block editor sidebar (sidebar.js) and the classic editor meta
 * box (metabox.js).
 *
 * Layout follows Beacon's Page drafts design: a before/after ledger for each
 * change, and a live-check receipt once it is applied.
 */
( function ( wp, config ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var components = wp.components;
	var apiFetch = wp.apiFetch;

	// Applying these rewrites what the editor holds, so the editor reloads to show the saved value.
	var RELOAD_FIELDS = [ 'title', 'excerpt', 'body', 'seo_title', 'description' ];

	var STATUS_LABELS = {
		pending: __( 'To review', 'mantar-beacon-answer-readiness' ),
		stale: __( 'Out of date', 'mantar-beacon-answer-readiness' ),
		applied: __( 'Applied', 'mantar-beacon-answer-readiness' ),
		undone: __( 'Undone', 'mantar-beacon-answer-readiness' ),
		rejected: __( 'Rejected', 'mantar-beacon-answer-readiness' ),
		failed: __( 'Did not save', 'mantar-beacon-answer-readiness' ),
	};

	var cache = {};
	var cacheOrder = 0;
	var panelListeners = {};
	// Script-lifetime admission memory contains only post keys, an opaque
	// request ID and safety flags. Never retain a ledger, nonce or error body.
	// Unresolved entries have no TTL and are never evicted to admit more work.
	var admissions = {};
	var MAX_ADMISSIONS = 100;

	function announceAdmission( postId ) {
		publishPanel( postId, undefined, null, cacheOrder, 'admission' );
	}

	function admissionError() {
		return { code: 'beacon_mutation_outcome_unknown', message: __( 'The save may have completed. Reload the editor and check the saved ledger before repeating this action.', 'mantar-beacon-answer-readiness' ) };
	}

	function releaseUndispatchedAdmission( owner ) {
		var admission = owner.ownedAdmission;
		if ( admission && ! admission.dispatched && admissions[ owner.postId ] === admission ) {
			admission.refused = true;
			delete admissions[ owner.postId ];
			announceAdmission( owner.postId );
		}
	}

	function publishPanel( postId, response, error, generation, event ) {
		( panelListeners[ postId ] || [] ).slice().forEach( function ( listener ) { listener( response, error, generation, event ); } );
	}

	function accessDenied( error ) {
		return error && ( error.code === 'beacon_not_published' || error.code === 'beacon_connection_changed' || error.data && [ 401, 403, 404 ].indexOf( error.data.status ) !== -1 );
	}

	function retryableRead( error ) {
		if ( ! error || accessDenied( error ) ) { return false; }
		var status = error.data && error.data.status;
		return ! status || status === 408 || status === 429 || status >= 500;
	}

	function invalidatePanel( postId, error ) {
		var entry = cache[ postId ];
		delete cache[ postId ];
		if ( entry ) { entry.cancelled = true; cancelOwnedRequests( entry ); }
		publishPanel( postId, null, error, ++cacheOrder );
	}

	function ownCancellation( owner, cancel ) {
		if ( ! owner ) { return function () {}; }
		owner.requests = owner.requests || [];
		owner.requests.push( cancel );
		return function () { owner.requests = owner.requests.filter( function ( request ) { return request !== cancel; } ); };
	}

	function cancelOwnedRequests( owner ) {
		( owner.requests || [] ).slice().forEach( function ( cancel ) { cancel(); } );
	}

	function cancelledRequest() {
		return { code: 'beacon_request_cancelled', message: __( 'This editor request was cancelled.', 'mantar-beacon-answer-readiness' ) };
	}

	function boundedRequest( options, owner, onDispatch ) {
		var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
		return new Promise( function ( resolve, reject ) {
			var settled = false;
			var timer;
			var release = function () {};
			function cancel() {
				if ( settled ) { return; }
				settled = true;
				window.clearTimeout( timer );
				release();
				if ( controller ) { controller.abort(); }
				reject( cancelledRequest() );
			}
			if ( owner && owner.active === false ) { cancel(); return; }
			release = ownCancellation( owner, cancel );
			timer = window.setTimeout( function () {
				if ( settled ) { return; }
				settled = true;
				release();
				if ( controller ) { controller.abort(); }
				reject( { code: 'beacon_request_timeout', message: options.method === 'POST'
					? __( 'The request timed out. The save may have completed. Reload the editor and check the saved ledger before repeating this action.', 'mantar-beacon-answer-readiness' )
					: __( 'The saved ledger could not be loaded in time. Reload the editor to try again.', 'mantar-beacon-answer-readiness' ) } );
			}, 30000 );
			Promise.resolve().then( function () {
				if ( settled || owner && owner.active === false ) { cancel(); return; }
				if ( onDispatch ) { onDispatch(); }
				return apiFetch( Object.assign( {}, options, controller ? { signal: controller.signal } : {} ) );
			} ).then( function ( value ) {
				if ( settled ) { return; }
				settled = true;
				window.clearTimeout( timer );
				release();
				resolve( value );
			}, function ( error ) {
				if ( settled ) { return; }
				settled = true;
				window.clearTimeout( timer );
				release();
				reject( error );
			} );
		} );
	}

	function fetchPanel( postId, force, owner ) {
		var entry = cache[ postId ];
		if ( force || ! entry || entry.cancelled || Date.now() - entry.at > 60000 ) {
			entry = { at: Date.now(), order: ++cacheOrder, promise: null, requests: [], consumers: 0, settled: false, cancelled: false };
			entry.promise = boundedRequest( { path: '/beacon/v1/posts/' + postId }, entry ).then( function ( response ) {
				if ( ! response || response.postId !== postId || ! Array.isArray( response.changes ) ) {
					throw { message: __( 'This response belongs to a different page or could not be verified. Reload the editor.', 'mantar-beacon-answer-readiness' ) };
				}
				if ( cache[ postId ] === entry ) {
					publishPanel( postId, response, null, entry.order );
				}
				return response;
			} ).catch( function ( error ) {
				if ( cache[ postId ] === entry ) {
					delete cache[ postId ];
					publishPanel( postId, null, error, entry.order );
				}
				throw error;
			} ).then( function ( response ) {
				entry.settled = true;
				return response;
			}, function ( error ) {
				entry.settled = true;
				throw error;
			} );
			cache[ postId ] = entry;
			// Announce the request generation before any response. This fences a
			// summary's direct promise completion as well as the shared publisher.
			publishPanel( postId, undefined, null, entry.order );
			// A long-lived editor must not retain an unbounded private post cache.
			Object.keys( cache ).sort( function ( a, b ) { return cache[ b ].at - cache[ a ].at || cache[ b ].order - cache[ a ].order; } ).slice( 100 ).forEach( function ( key ) { delete cache[ key ]; } );
		}
		if ( owner ) { owner.readGeneration = entry.order; }
		// Each view owns its wait; the shared HTTP read is cancelled only after
		// its last consumer leaves. Return the captured entry, not an evicted key.
		return new Promise( function ( resolve, reject ) {
			var released = false;
			var remove = function () {};
			entry.consumers++;
			function release() {
				if ( released ) { return; }
				released = true;
				remove();
				entry.consumers--;
				if ( ! entry.consumers && ! entry.settled ) {
					entry.cancelled = true;
					cancelOwnedRequests( entry );
				}
			}
			remove = ownCancellation( owner, function () { release(); reject( cancelledRequest() ); } );
			entry.promise.then( function ( response ) { release(); resolve( response ); }, function ( error ) { release(); reject( error ); } );
		} );
	}

	function uncertainMutation( error ) {
		var status = error && error.data && error.data.status;
		// Only an explicit native client-error response is a refusal. A lost
		// response, parsing error or server error cannot prove no write occurred.
		if ( error && error.code && status >= 400 && status < 500 ) { return null; }
		return { code: 'beacon_mutation_outcome_unknown', message: __( 'The save may have completed. Reload the editor and check the saved ledger before repeating this action.', 'mantar-beacon-answer-readiness' ) };
	}

	function validRequestId( requestId ) {
		return typeof requestId === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test( requestId );
	}

	function verifiedSelection( selection ) {
		return selection && validRequestId( selection.requestId ) && [ 'running', 'done', 'failed', 'cancelled', 'canceled' ].indexOf( selection.status ) !== -1 &&
			Number.isSafeInteger( selection.localQueued ) && selection.localQueued >= 0 && selection.localQueued <= 5000 &&
			Number.isSafeInteger( selection.serverQueued ) && selection.serverQueued >= 0 && selection.serverQueued <= selection.localQueued;
	}

	function selectionBlocksDraft( selection ) {
		return !! selection && [ 'done', 'failed' ].indexOf( selection.state ) === -1;
	}

	function errorText( error ) {
		if ( error && error.message ) {
			return error.message;
		}
		return __( 'Something went wrong. Reload the page and try again.', 'mantar-beacon-answer-readiness' );
	}

	// Use core's dirty state plus the whole classic/Woo form, not only the
	// three content fields covered by autosave. Beacon's own draft editor is
	// excluded: changing a proposed value must not look like a merchant edit.
	function editorIsDirty( context ) {
		if ( context === 'block-editor' ) {
			var editor = wp.data.select( 'core/editor' );
			return !! ( editor && editor.isEditedPostDirty && editor.isEditedPostDirty() );
		}
		var nativeDirtyCheck = wp.autosave && wp.autosave.server && wp.autosave.server.postChanged;
		if ( nativeDirtyCheck && nativeDirtyCheck() ) {
			return true;
		}
		if ( window.tinymce && window.tinymce.get ) {
			var richFields = [ 'content', 'excerpt' ];
			for ( var r = 0; r < richFields.length; r++ ) {
				var richEditor = window.tinymce.get( richFields[ r ] );
				if ( richEditor && ! richEditor.isHidden() && richEditor.isDirty() ) {
					return true;
				}
			}
		}
		var form = document.getElementById( 'post' );
		if ( ! form ) {
			return false;
		}
		var fields = form.querySelectorAll( 'input, textarea, select' );
		for ( var i = 0; i < fields.length; i++ ) {
			var field = fields[ i ];
			if ( field.disabled || field.closest( '.beacon-panel' ) || [ 'hidden', 'submit', 'button', 'reset' ].indexOf( field.type ) !== -1 ) {
				continue;
			}
			if ( [ 'content', 'excerpt' ].indexOf( field.id ) !== -1 ) {
				var editor = window.tinymce && window.tinymce.get && window.tinymce.get( field.id );
				// Core resets these fields' comparison baseline after TinyMCE
				// normalization. A visible editor's isDirty() is authoritative too.
				if ( nativeDirtyCheck || editor && ! editor.isHidden() ) { continue; }
			}
			if ( field.type === 'checkbox' || field.type === 'radio' ) {
				if ( field.checked !== field.defaultChecked ) {
					return true;
				}
			} else if ( field.tagName === 'SELECT' ) {
				var options = Array.prototype.slice.call( field.options );
				var hasDefault = options.some( function ( option ) { return option.defaultSelected; } );
				if ( options.some( function ( option, index ) { return option.selected !== ( option.defaultSelected || ( ! hasDefault && ! field.multiple && index === 0 ) ); } ) ) {
					return true;
				}
			} else if ( field.value !== field.defaultValue ) {
				return true;
			}
		}
		return false;
	}

	function formatTime( iso ) {
		if ( ! iso ) {
			return '';
		}
		var date = new Date( iso );
		return isNaN( date.getTime() ) ? '' : date.toLocaleString();
	}

	// This is a reading aid, not an HTML renderer or a sanitizer. Rebuild only
	// static text/formatting with React; never install authored HTML, attributes,
	// URLs, media, styles or executable content in the admin document.
	var MAX_PREVIEW = 32768;
	function decodeText( value ) {
		// WordPress's native HTML-entities package decodes the complete HTML
		// vocabulary in an inert text control. Only lexical text reaches it:
		// literal markup is never supplied or inserted in the admin document.
		if ( value.indexOf( '<' ) !== -1 ) { return null; }
		if ( wp.htmlEntities && typeof wp.htmlEntities.decodeEntities === 'function' ) {
			try {
				var decoded = wp.htmlEntities.decodeEntities( value );
				return typeof decoded === 'string' ? decoded : null;
			} catch ( error ) { return null; }
		}
		// An incomplete/missing native dependency must not produce an inaccurate
		// reading preview or a simple editor that double-escapes unknown names.
		// Do not reimplement HTML's case-sensitive names, legacy references or
		// numeric replacement rules. Exact source remains usable without it.
		return value.indexOf( '&' ) === -1 ? value : null;
	}

	function htmlPreview( source ) {
		if ( source.length > MAX_PREVIEW ) { return null; }
		var allowed = { p: 'p', div: 'div', span: 'span', strong: 'strong', b: 'strong', em: 'em', i: 'em',
			h1: 'h4', h2: 'h4', h3: 'h4', h4: 'h4', h5: 'h4', h6: 'h4', ul: 'ul', ol: 'ol', li: 'li',
			blockquote: 'blockquote', code: 'code', pre: 'pre', a: 'span', br: 'br', hr: 'hr', details: 'div', summary: 'strong' };
		var tokens = /<!--[\s\S]*?-->|<[^>]*>|[^<]+/g;
		var root = { children: [] };
		var stack = [ root ];
		var cursor = 0;
		var count = 0;
		var token;
		while ( ( token = tokens.exec( source ) ) ) {
			if ( token.index !== cursor || ++count > 500 ) { return null; }
			cursor += token[ 0 ].length;
			var text = token[ 0 ];
			if ( text.indexOf( '<!--' ) === 0 ) {
				if ( ! /^<!--\s*\/?wp:[a-z0-9-]+(?:\/[a-z0-9-]+)?(?:\s+\{[\s\S]*\})?\s*-->$/i.test( text ) ) { return null; }
				continue;
			}
			if ( text.charAt( 0 ) !== '<' ) {
				var decodedText = decodeText( text );
				if ( decodedText === null ) { return null; }
				stack[ stack.length - 1 ].children.push( decodedText ); continue;
			}
			var tag = /^<(\/?)([a-z][a-z0-9-]*)(\s+(?:[^<>"']|"[^"<>]*"|'[^'<>]*')*)?\s*(\/?)>$/i.exec( text );
			if ( ! tag ) { return null; }
			var name = tag[ 2 ].toLowerCase();
			if ( ! Object.prototype.hasOwnProperty.call( allowed, name ) ) { return null; }
			if ( tag[ 1 ] ) {
				if ( tag[ 3 ] && tag[ 3 ].trim() || tag[ 4 ] || stack.length === 1 || stack[ stack.length - 1 ].name !== name ) { return null; }
				stack.pop();
			} else {
				var node = { name: name, tag: allowed[ name ], children: [] };
				stack[ stack.length - 1 ].children.push( node );
				if ( name !== 'br' && name !== 'hr' ) {
					if ( tag[ 4 ] || stack.length >= 16 ) { return null; }
					stack.push( node );
				}
			}
		}
		if ( cursor !== source.length || stack.length !== 1 ) { return null; }
		function renderNode( node, index ) {
			return typeof node === 'string' ? node : el( node.tag, { key: index }, node.children.length ? node.children.map( renderNode ) : undefined );
		}
		return root.children.map( renderNode );
	}

	var SCHEMA_LABELS = { '@context': __( 'Schema vocabulary', 'mantar-beacon-answer-readiness' ), '@type': __( 'Content type', 'mantar-beacon-answer-readiness' ),
		'@id': __( 'Identifier', 'mantar-beacon-answer-readiness' ), '@graph': __( 'Items', 'mantar-beacon-answer-readiness' ), name: __( 'Name', 'mantar-beacon-answer-readiness' ),
		description: __( 'Description', 'mantar-beacon-answer-readiness' ), offers: __( 'Offers', 'mantar-beacon-answer-readiness' ), price: __( 'Price', 'mantar-beacon-answer-readiness' ),
		priceCurrency: __( 'Currency', 'mantar-beacon-answer-readiness' ), availability: __( 'Availability', 'mantar-beacon-answer-readiness' ),
		mainEntity: __( 'Questions or main content', 'mantar-beacon-answer-readiness' ), acceptedAnswer: __( 'Answer', 'mantar-beacon-answer-readiness' ), text: __( 'Text', 'mantar-beacon-answer-readiness' ) };
	function jsonValue( source, forEditing ) {
		if ( source.length > ( forEditing ? 500000 : MAX_PREVIEW ) ) { return null; }
		try { var parsed = JSON.parse( source ); return parsed && typeof parsed === 'object' ? parsed : null; } catch ( error ) { return null; }
	}
	function schemaPreview( source ) {
		var parsed = jsonValue( source );
		if ( ! parsed ) { return null; }
		var count = 0;
		function renderValue( value, depth ) {
			if ( ++count > 100 || depth > 6 ) { throw new Error( 'preview_limit' ); }
			if ( value === null ) { return __( 'Not set', 'mantar-beacon-answer-readiness' ); }
			if ( typeof value === 'boolean' ) { return value ? __( 'Yes', 'mantar-beacon-answer-readiness' ) : __( 'No', 'mantar-beacon-answer-readiness' ); }
			if ( typeof value !== 'object' ) { return String( value ); }
			if ( Array.isArray( value ) ) { return el( 'ol', null, value.map( function ( item, index ) { return el( 'li', { key: index }, renderValue( item, depth + 1 ) ); } ) ); }
			return el( 'dl', { className: 'beacon-schema-fields' }, Object.keys( value ).map( function ( key ) {
				return el( Fragment, { key: key }, el( 'dt', null, Object.prototype.hasOwnProperty.call( SCHEMA_LABELS, key ) ? SCHEMA_LABELS[ key ] : key ), el( 'dd', null, renderValue( value[ key ], depth + 1 ) ) );
			} ) );
		}
		try { return renderValue( parsed, 0 ); } catch ( error ) { return null; }
	}

	function Value( props ) {
		var sourceState = useState( false );
		var sourceOpen = sourceState[ 0 ];
		if ( props.value === null || props.value === undefined || props.value === '' ) {
			return el( 'div', { className: 'beacon-value is-empty' }, __( 'Not set', 'mantar-beacon-answer-readiness' ) );
		}
		if ( props.format === 'text' ) { return el( 'div', { className: 'beacon-value beacon-value-text' }, props.value ); }
		var source = String( props.value );
		var preview = props.format === 'html' ? htmlPreview( source ) : schemaPreview( source );
		return el( 'div', { className: 'beacon-comparison' },
			preview ? el( 'div', { className: 'beacon-value beacon-readable' }, preview ) : el( Fragment, null,
				el( 'p', { className: 'beacon-muted' }, source.length > MAX_PREVIEW ? __( 'This preview is shortened. Open the source to review all content.', 'mantar-beacon-answer-readiness' ) : __( 'Open the source to review this content.', 'mantar-beacon-answer-readiness' ) ),
				el( 'pre', { className: 'beacon-value' }, source.slice( 0, MAX_PREVIEW ) ) ),
			preview ? el( 'p', { className: 'beacon-muted' }, __( 'Reading preview only. Page styling and embedded content are not shown.', 'mantar-beacon-answer-readiness' ) ) : null,
			el( components.Button, { variant: 'tertiary', 'aria-expanded': sourceOpen, onClick: function () { sourceState[ 1 ]( ! sourceOpen ); } }, sourceOpen ? __( 'Hide source', 'mantar-beacon-answer-readiness' ) : __( 'View source', 'mantar-beacon-answer-readiness' ) ),
			sourceOpen ? el( 'pre', { className: 'beacon-value beacon-source', tabIndex: 0 }, source ) : null
		);
	}

	// Only the exact static blocks emitted by wordpress-faq-body-v1 get simple
	// controls. Everything outside the edited text slot stays byte-for-byte intact.
	function editableFaq( source ) {
		if ( source.length > MAX_PREVIEW || ! htmlPreview( source ) ) { return []; }
		var pattern = /<!-- wp:details -->\n<details class="wp-block-details"><summary>((?:[^<]|<br>)*)<\/summary><!-- wp:paragraph -->\n<p>((?:[^<]|<br>)*)<\/p>\n<!-- \/wp:paragraph --><\/details>\n<!-- \/wp:details -->/g;
		var pairs = [];
		var match;
		while ( ( match = pattern.exec( source ) ) && pairs.length < 20 ) {
			// A generated block must be at the top level, not inside code or a
			// merchant wrapper. An incomplete prefix cannot attest to that slot.
			if ( ! htmlPreview( source.slice( 0, match.index ) ) ) { continue; }
			pairs.push( { start: match.index, raw: match[ 0 ], question: decodeText( match[ 1 ].replace( /<br>/g, '\n' ) ), answer: decodeText( match[ 2 ].replace( /<br>/g, '\n' ) ) } );
		}
		return pairs;
	}
	function escapeFaqText( value ) {
		return value.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ).replace( /"/g, '&quot;' ).replace( /'/g, '&#039;' ).replace( /\r\n?/g, '\n' ).replace( /\n/g, '<br>' );
	}
	function DraftEditor( props ) {
		var pairs = props.format === 'html' ? editableFaq( props.value ) : [];
		function updatePair( index, field, value ) {
			var pair = pairs[ index ];
			var pattern = field === 'question' ? /(<summary>)[\s\S]*?(<\/summary>)/ : /(<p>)[\s\S]*?(<\/p>)/;
			var replacement = pair.raw.replace( pattern, function ( full, before, after ) { return before + escapeFaqText( value ) + after; } );
			props.onChange( props.value.slice( 0, pair.start ) + replacement + props.value.slice( pair.start + pair.raw.length ) );
		}
		var source = el( components.TextareaControl, { label: props.format === 'html' ? __( 'HTML source', 'mantar-beacon-answer-readiness' ) : props.format === 'json' ? __( 'Structured data (JSON)', 'mantar-beacon-answer-readiness' ) : __( 'Your version', 'mantar-beacon-answer-readiness' ), value: props.value, onChange: props.onChange, rows: props.format === 'text' ? 3 : 10, disabled: props.disabled } );
		return el( 'div', { className: 'beacon-draft-editor' },
			pairs.length ? el( Fragment, null, pairs.map( function ( pair, index ) {
				return el( 'div', { key: index, className: 'beacon-faq-edit' },
					el( components.TextareaControl, { label: sprintf( __( 'Question %d', 'mantar-beacon-answer-readiness' ), index + 1 ), rows: 2, value: pair.question, disabled: props.disabled, onChange: function ( value ) { updatePair( index, 'question', value ); } } ),
					el( components.TextareaControl, { label: sprintf( __( 'Answer %d', 'mantar-beacon-answer-readiness' ), index + 1 ), rows: 3, value: pair.answer, disabled: props.disabled, onChange: function ( value ) { updatePair( index, 'answer', value ); } } ) );
			} ), el( 'details', { className: 'beacon-source-edit' }, el( 'summary', null, __( 'Edit HTML source', 'mantar-beacon-answer-readiness' ) ), source ) ) : source,
			props.format === 'json' && ! jsonValue( props.value, true ) ? el( 'p', { role: 'status', className: 'beacon-muted' }, __( 'Check the JSON before applying this version.', 'mantar-beacon-answer-readiness' ) ) : null
		);
	}

	function Ledger( props ) {
		return el(
			'div',
			{ className: 'beacon-ledger' },
			el(
				'div',
				{ className: 'beacon-ledger-col' },
				el( 'div', { className: 'beacon-ledger-label' }, props.leftLabel ),
				el( Value, { value: props.left, format: props.format } )
			),
			el(
				'div',
				{ className: 'beacon-ledger-col' },
				el( 'div', { className: 'beacon-ledger-label' }, props.rightLabel ),
				props.right
			)
		);
	}

	function Score( props ) {
		var page = props.page;
		var content;
		var received = page && typeof page.fetchedAt === 'number' && isFinite( page.fetchedAt ) && page.fetchedAt > 0 && Math.floor( page.fetchedAt ) === page.fetchedAt && page.fetchedAt <= Date.now() / 1000 ? new Date( page.fetchedAt * 1000 ) : null;
		if ( received && ! isFinite( received.getTime() ) ) { received = null; }
		var needsRefresh = page && [ 'stale', 'unavailable' ].indexOf( page.availability ) !== -1;
		if ( page && page.availability === 'unavailable' ) {
			content = el( 'p', { className: 'beacon-muted' }, __( 'Page scores are unavailable. Try refreshing in a few minutes.', 'mantar-beacon-answer-readiness' ) );
		} else if ( ! hasScore( page ) ) {
			content = el( 'p', { className: 'beacon-muted' }, page && page.availability === 'stale' ? __( 'This is an older page result. Current page scores are unavailable.', 'mantar-beacon-answer-readiness' ) : __( 'Beacon hasn’t checked this page yet.', 'mantar-beacon-answer-readiness' ) );
		} else {
			content = el(
				Fragment,
				null,
				page.availability === 'stale' ? el( 'p', { className: 'beacon-muted' }, __( 'Old score — page results could not be refreshed.', 'mantar-beacon-answer-readiness' ) ) : null,
				el(
					'div',
					{ className: 'beacon-score' },
					el( 'span', { className: 'beacon-score-value' }, String( page.score ) ),
					page.maxScore !== null && page.maxScore !== undefined ? el( 'span', { className: 'beacon-score-max' }, ' / ' + page.maxScore ) : null,
					page.grade ? el( 'span', { className: 'beacon-grade' }, page.grade ) : null
				),
				page.reason ? el( 'p', { className: 'beacon-muted' }, page.reason ) : null
			);
		}
		return el(
			Fragment,
			null,
			content,
			page ? el( 'p', { className: 'beacon-muted' }, __( 'Last received:', 'mantar-beacon-answer-readiness' ), ' ', received ? el( 'time', { dateTime: received.toISOString() }, received.toLocaleString() ) : __( 'Unknown', 'mantar-beacon-answer-readiness' ) ) : null,
			needsRefresh && config.homeUrl ? el( 'p', { className: 'beacon-muted' },
				el( 'a', { href: config.homeUrl, target: '_blank', rel: 'noopener noreferrer' }, __( 'Open Beacon to refresh scores (opens in a new tab)', 'mantar-beacon-answer-readiness' ) ),
				el( 'br' ), __( 'Your unsaved editor changes stay in this tab.', 'mantar-beacon-answer-readiness' )
			) : null
		);
	}

	function hasScore( page ) {
		return !! page && page.score !== null && page.score !== undefined;
	}

	function CheckList( props ) {
		return el(
			'ul',
			{ className: 'beacon-checks-list' },
			props.checks.map( function ( check ) {
				return el(
					'li',
					{ key: check.id || check.label },
					el( 'strong', null, check.label ),
					check.fix ? el( 'div', { className: 'beacon-muted' }, check.fix ) : null
				);
			} )
		);
	}

	// A page's own checks appear only beside its own score. Older Beacon
	// servers sent the homepage's failures on every page; never list those here.
	function FailedChecks( props ) {
		var page = props.page;
		if ( ! hasScore( page ) || page.availability === 'unavailable' ) {
			return null;
		}
		var checks = page.failedChecks || [];
		if ( ! checks.length ) {
			return page.availability !== 'stale' ? el( 'p', { className: 'beacon-muted' }, __( 'This page passes every check Beacon ran.', 'mantar-beacon-answer-readiness' ) ) : null;
		}
		return el(
			Fragment,
			null,
			/* translators: %d: number of failed checks. */
			el( 'h3', null, sprintf( _n( '%d check to fix on this page', '%d checks to fix on this page', checks.length, 'mantar-beacon-answer-readiness' ), checks.length ) ),
			el( CheckList, { checks: checks } )
		);
	}

	// The site audit grades the homepage. For a page Beacon hasn't checked,
	// its failures appear here, labelled as site-wide rather than as the page's.
	function SiteWideChecks( props ) {
		if ( hasScore( props.page ) || ! props.checks || ! props.checks.length ) {
			return null;
		}
		return el(
			'div',
			{ className: 'beacon-site-checks' },
			el( 'h3', null, __( 'Site-wide', 'mantar-beacon-answer-readiness' ) ),
			el( 'p', { className: 'beacon-muted' }, __( 'These come from Beacon’s check of your homepage.', 'mantar-beacon-answer-readiness' ) ),
			el( CheckList, { checks: props.checks } )
		);
	}

	function EngineList( props ) {
		var rows = props.rows;
		if ( rows === null || rows === undefined ) {
			return null;
		}
		return el(
			'div',
			{ className: 'beacon-engines' },
			el( 'h3', null, props.title ),
			rows.length
				? el(
						'ul',
						null,
						rows.map( function ( row, index ) {
							var label = row.engine + ( row.count !== null && row.count !== undefined ? ': ' + row.count : '' );
							return el(
								'li',
								{ key: row.engine + index },
								row.url ? el( components.ExternalLink, { href: row.url }, label ) : label
							);
						} )
				  )
				: el( 'p', { className: 'beacon-muted' }, props.empty )
		);
	}

	function VisibilitySummary( props ) {
		var rows = props.rows;
		if ( rows === null || rows === undefined ) {
			return null;
		}
		var services = {};
		var questions = [];
		rows.forEach( function ( row ) {
			var engine = row && typeof row.engine === 'string' ? row.engine.trim().toLowerCase() : '';
			if ( engine && typeof row.count === 'number' && row.count > 0 ) {
				services[ engine ] = true;
			}
			var prompt = row && typeof row.prompt === 'string' ? row.prompt.trim() : '';
			if ( prompt && questions.indexOf( prompt ) === -1 && questions.length < 100 ) {
				questions.push( prompt );
			}
		} );
		var named = Math.min( Object.keys( services ).length, 11 );
		return el( 'div', { className: 'beacon-visibility-summary' },
			el( 'h3', null,
				/* translators: 1: services that named this page, 2: all services Beacon checks. */
				sprintf( __( 'Named by %1$d of %2$d', 'mantar-beacon-answer-readiness' ), named, 11 )
			),
			questions.length ? el( 'details', null,
				el( 'summary', null, __( 'Questions', 'mantar-beacon-answer-readiness' ) ),
				el( 'ul', null, questions.map( function ( question ) { return el( 'li', { key: question }, question ); } ) )
			) : el( 'p', { className: 'beacon-muted' }, __( 'No matching questions found yet.', 'mantar-beacon-answer-readiness' ) ),
			el( EngineList, { title: __( 'Service detail', 'mantar-beacon-answer-readiness' ), rows: rows, empty: __( 'No AI mentions found yet.', 'mantar-beacon-answer-readiness' ) } )
		);
	}

	function LiveCheck( props ) {
		var change = props.change;
		var check = change.liveCheck;
		var lines = [];
		if ( check ) {
			lines.push(
				check.reason === 'written_existence_unknown'
					? __( 'Local read-back could not be verified for this older receipt.', 'mantar-beacon-answer-readiness' )
					: check.matches
					? __( 'Local read-back: WordPress has the applied value.', 'mantar-beacon-answer-readiness' )
					: __( 'Local read-back: this field has changed since it was applied.', 'mantar-beacon-answer-readiness' )
			);
		}
		if ( change.liveAt ) {
			/* translators: %s: date and time. */
			lines.push( sprintf( __( 'Saved in WordPress %s.', 'mantar-beacon-answer-readiness' ), formatTime( change.liveAt ) ) );
		}
		if ( check || change.liveAt ) {
			lines.push( __( 'A local save does not verify the public page or measure its effect.', 'mantar-beacon-answer-readiness' ) );
		}
		lines.push( change.reported ? __( 'Reported to Beacon.', 'mantar-beacon-answer-readiness' ) : ( change.reportBlocked ? __( 'Refresh this page’s drafts in Beacon before reporting again.', 'mantar-beacon-answer-readiness' ) : __( 'Waiting to report to Beacon; it retries every hour.', 'mantar-beacon-answer-readiness' ) ) );
		if ( change.error ) {
			lines.push( change.error );
		}
		var result = change.result;
		var before = result && result.before;
		var after = result && result.after;
		return el(
			'div',
			{ className: 'beacon-live-check' },
			lines.map( function ( line, index ) {
				return el( 'div', { key: index }, line );
			} ),
			before && after && before.score !== null && after.score !== null
				? el(
						'div',
						{ className: 'beacon-result' },
						/* translators: 1: score before, 2: score after. */
						sprintf( __( 'Beacon score for this page: %1$s before, %2$s after.', 'mantar-beacon-answer-readiness' ), before.score, after.score )
				  )
				: null,
			result && result.lift ? el( Measurement, { lift: result.lift } ) : null
		);
	}

	// A signed server reading is separate from local write/read-back receipts.
	// Preserve the server label; displaying counts never manufactures a verdict.
	function Measurement( props ) {
		var lift = props.lift;
		if ( ! lift || typeof lift.state !== 'string' || typeof lift.label !== 'string' ) {
			return null;
		}
		var counts = lift.counts && lift.counts.treated;
		var line = '';
		if ( lift.state !== 'stopped' && counts && Number.isSafeInteger( counts.pairs ) && counts.pairs > 0 && Number.isSafeInteger( counts.before ) && Number.isSafeInteger( counts.after ) && counts.before >= 0 && counts.after >= 0 && counts.before <= counts.pairs && counts.after <= counts.pairs ) {
			/* translators: 1: citations after, 2: comparable answer pairs, 3: citations before. */
			line = sprintf( __( 'Cited in %1$d of %2$d answers after the change, %3$d of %2$d before.', 'mantar-beacon-answer-readiness' ), counts.after, counts.pairs, counts.before );
		}
		var early = Number.isInteger( lift.followupChecks ) && lift.followupChecks >= 0 && lift.followupChecks < 4 && lift.state !== 'stopped';
		return el( 'div', { className: 'beacon-result', 'aria-label': __( 'Beacon measurement', 'mantar-beacon-answer-readiness' ) },
			early ? el( 'span', { className: 'beacon-eyebrow' }, __( 'Early read', 'mantar-beacon-answer-readiness' ) ) : null,
			el( 'strong', null, lift.label ),
			line ? el( 'p', null, line ) : null,
			early ? el( 'p', { className: 'beacon-muted' }, __( 'Beacon waits for 4 follow-up checks before calling a result.', 'mantar-beacon-answer-readiness' ) ) : null,
			el( 'p', { className: 'beacon-muted' }, __( 'Measurement reported by Beacon; separate from WordPress apply and undo receipts.', 'mantar-beacon-answer-readiness' ) )
		);
	}

	// The Apply contract's words (shared/beacon-apply-contract.ts in Beacon;
	// includes/class-beacon-contract.php here). Tests pin them to the app's copy.
	var contract = {
		sheetTitle: function ( count, page ) {
			/* translators: 1: number of changes, 2: page title. */
			return sprintf( _n( 'Apply %1$d change to %2$s?', 'Apply %1$d changes to %2$s?', count, 'mantar-beacon-answer-readiness' ), count, page );
		},
		button: function ( count ) {
			/* translators: %d: number of changes. */
			return sprintf( _n( 'Apply %d change', 'Apply %d changes', count, 'mantar-beacon-answer-readiness' ), count );
		},
		applying: function ( count, page, saved ) {
			/* translators: 1: number of changes, 2: page title, 3: saved so far. */
			return sprintf( _n( 'Applying %1$d change to %2$s · %3$d saved', 'Applying %1$d changes to %2$s · %3$d saved', count, 'mantar-beacon-answer-readiness' ), count, page, saved );
		},
		applyingBody: __( 'If this takes more than a minute, reload and check the change log before you apply again. The save may already have gone through.', 'mantar-beacon-answer-readiness' ),
		applied: function ( count, page ) {
			/* translators: 1: number of changes, 2: page title. */
			return sprintf( _n( '%1$d change is live on %2$s.', '%1$d changes are live on %2$s.', count, 'mantar-beacon-answer-readiness' ), count, page );
		},
		appliedBody: function ( when, who ) {
			/* translators: 1: date and time, 2: person, 3: WordPress or Shopify. */
			return sprintf( __( 'Applied %1$s by %2$s. %3$s has the new values. Beacon checks the public page on its next check.', 'mantar-beacon-answer-readiness' ), when, who, 'WordPress' );
		},
		failed: function ( field ) {
			/* translators: %s: field label, lower case. */
			return sprintf( __( 'The %s didn’t save.', 'mantar-beacon-answer-readiness' ), field.toLowerCase() );
		},
		failedBody: function ( reason ) {
			/* translators: %s: the reason WordPress gave. */
			return sprintf( __( '%s Nothing else on the page changed.', 'mantar-beacon-answer-readiness' ), reason );
		},
		undone: function ( field ) {
			/* translators: %s: field label, lower case. */
			return sprintf( __( 'The %s is back to its old text.', 'mantar-beacon-answer-readiness' ), field.toLowerCase() );
		},
		undoneBody: function ( when, who ) {
			/* translators: 1: date and time, 2: person. */
			return sprintf( __( 'Undone %1$s by %2$s. Beacon read the field back and it matches the text saved before the change.', 'mantar-beacon-answer-readiness' ), when, who );
		},
		pageEdited: __( 'This draft is out of date.', 'mantar-beacon-answer-readiness' ),
		pageEditedBody: function ( page, readOn ) {
			/* translators: 1: page title, 2: date. */
			return sprintf( __( '%1$s changed after Beacon read it on %2$s. Your edits win, so Apply is off. Ask for a new draft.', 'mantar-beacon-answer-readiness' ), page, readOn );
		},
		fieldEdited: function ( field ) {
			/* translators: %s: field label, lower case. */
			return sprintf( __( 'Undo is off for the %s.', 'mantar-beacon-answer-readiness' ), field.toLowerCase() );
		},
		// WordPress records no date for the later edit, so this is the undated sentence.
		fieldEditedBody: function () {
			/* translators: %s: WordPress or Shopify. */
			return sprintf( __( 'Someone edited this field in %s after Beacon’s change. Undo would overwrite that edit. To go back, copy the old text and paste it in.', 'mantar-beacon-answer-readiness' ), 'WordPress' );
		},
	};

	function shortDate( seconds ) {
		var date = new Date( seconds * 1000 );
		return isNaN( date.getTime() ) ? '' : date.toLocaleDateString( undefined, { day: 'numeric', month: 'short' } );
	}

	function nowLabel() {
		return new Date().toLocaleString( undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' } );
	}

	function pageName( data ) {
		return data && data.sheet && data.sheet.page ? data.sheet.page : __( 'this page', 'mantar-beacon-answer-readiness' );
	}

	function applyAll( props, list ) {
		if ( props.onApply ) {
			props.onApply( list );
			return;
		}
		list.forEach( function ( item ) {
			props.onAct( item.change, 'apply', item.value );
		} );
	}

	/**
	 * The confirm sheet before Apply: each field's before and after, what
	 * happens, what Beacon never changes and who is logged. Nothing is written
	 * until its one filled button is pressed.
	 */
	// The Apply sheet's exit, matching .beacon-sheet-backdrop.is-closing in admin.css.
	var CLOSE_MS = 200;
	// Beacon's Page drafts, where WordPress and Shopify changes share one log.
	var CHANGE_LOG_URL = 'https://prompeteer.ai/beacon?view=page-drafts';

	function ApplySheet( props ) {
		var sheet = props.sheet || {};
		var rows = props.rows;
		var tickState = useState( function () {
			var ticked = {};
			// Pressing one card's Apply ticks that change; Review all ticks every one.
			rows.forEach( function ( row ) {
				ticked[ row.change.id ] = ! row.change.heldBack && ( ! props.pressedId || row.change.id === props.pressedId );
			} );
			return ticked;
		} );
		var ticked = tickState[ 0 ];
		var setTicked = tickState[ 1 ];
		var closingState = useState( false );
		var closing = closingState[ 0 ];
		var node = useRef( null );
		var closeTimer = useRef( null );

		useEffect( function () {
			return function () {
				window.clearTimeout( closeTimer.current );
			};
		}, [] );

		// Cancel and Escape play the 200ms exit before the sheet unmounts. Apply acts at once.
		function cancel() {
			if ( closing ) {
				return;
			}
			closingState[ 1 ]( true );
			closeTimer.current = window.setTimeout( props.onCancel, CLOSE_MS );
		}
		var titleId = 'beacon-apply-sheet-title';
		var chosen = rows.filter( function ( row ) {
			return ! row.change.heldBack && ticked[ row.change.id ];
		} );

		useEffect( function () {
			var first = node.current && node.current.querySelector( 'input:not([disabled]), button:not([disabled])' );
			if ( first ) {
				first.focus();
			}
		}, [] );

		function onKeyDown( event ) {
			if ( event.key === 'Escape' ) {
				event.stopPropagation();
				cancel();
				return;
			}
			if ( event.key !== 'Tab' || ! node.current ) {
				return;
			}
			var focusable = Array.prototype.slice.call( node.current.querySelectorAll( 'input:not([disabled]), button:not([disabled])' ) );
			if ( ! focusable.length ) {
				return;
			}
			var first = focusable[ 0 ];
			var last = focusable[ focusable.length - 1 ];
			if ( event.shiftKey && document.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		}

		return el(
			'div',
			{ className: 'beacon-sheet-backdrop' + ( closing ? ' is-closing' : '' ) },
			el(
				'div',
				{ className: 'beacon-sheet', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId, ref: node, onKeyDown: onKeyDown },
				el( 'h2', { id: titleId, className: 'beacon-sheet-title' }, contract.sheetTitle( chosen.length, sheet.page || __( 'this page', 'mantar-beacon-answer-readiness' ) ) ),
				el(
					'ul',
					{ className: 'beacon-sheet-fields' },
					rows.map( function ( row ) {
						var change = row.change;
						var held = !! change.heldBack;
						var boxId = 'beacon-sheet-tick-' + change.id;
						return el(
							'li',
							{ key: change.id, className: 'beacon-sheet-field' + ( held ? ' is-held' : '' ) },
							el(
								'label',
								{ htmlFor: boxId, className: 'beacon-sheet-label' },
								el( 'input', {
									id: boxId,
									type: 'checkbox',
									checked: ! held && !! ticked[ change.id ],
									disabled: held,
									onChange: function () {
										var next = Object.assign( {}, ticked );
										next[ change.id ] = ! ticked[ change.id ];
										setTicked( next );
									},
								} ),
								el( 'strong', null, change.fieldLabel ),
								change.destination ? el( 'span', { className: 'beacon-muted' }, change.destination ) : null
							),
							held
								? el( 'p', { className: 'beacon-sheet-held' }, change.heldBack )
								: el(
										'div',
										{ className: 'beacon-sheet-compare' },
										el( 'div', { className: 'beacon-sheet-before' }, el( 'span', { className: 'beacon-sheet-tag' }, __( 'Now', 'mantar-beacon-answer-readiness' ) ), el( Value, { value: change.current, format: change.format } ) ),
										el( 'div', { className: 'beacon-sheet-after' }, el( 'span', { className: 'beacon-sheet-tag' }, __( 'After Apply', 'mantar-beacon-answer-readiness' ) ), el( Value, { value: row.value === undefined ? change.proposed : row.value, format: change.format } ) )
								  )
						);
					} )
				),
				el( 'h3', null, sheet.whatHappensHeading ),
				el( 'ul', { className: 'beacon-sheet-list' }, ( sheet.whatHappens || [] ).map( function ( line, index ) {
					return el( 'li', { key: index }, line );
				} ) ),
				el( 'h3', null, sheet.neverChangesHeading ),
				el( 'ul', { className: 'beacon-sheet-list beacon-never-changes' }, ( sheet.neverChanges || [] ).map( function ( item, index ) {
					return el( 'li', { key: index }, item );
				} ) ),
				sheet.actor
					? el( 'p', { className: 'beacon-muted' },
						/* translators: 1: person, 2: date. */
						sprintf( __( 'Logged as %1$s, %2$s', 'mantar-beacon-answer-readiness' ), sheet.actor, sheet.today ) )
					: null,
				el(
					'div',
					{ className: 'beacon-sheet-actions' },
					el( components.Button, { variant: 'tertiary', onClick: cancel }, __( 'Cancel', 'mantar-beacon-answer-readiness' ) ),
					el(
						components.Button,
						{
							variant: 'primary',
							disabled: ! chosen.length,
							onClick: function () {
								props.onConfirm( chosen.map( function ( row ) {
									return { change: row.change, value: row.value };
								} ) );
							},
						},
						contract.button( chosen.length )
					)
				)
			)
		);
	}

	/**
	 * Applied, but Undo is off because the field no longer holds Beacon's text:
	 * someone edited it after the write. Older receipts that can't be checked
	 * are a different case and say so on their own.
	 */
	function editedSince( change ) {
		return change.status === 'applied' && ! change.canUndo &&
			! ( change.liveCheck && ( change.liveCheck.reason === 'written_existence_unknown' || change.liveCheck.matches ) );
	}

	/**
	 * A failed change's reason in the WP admin error colour, with an icon, never a
	 * filled box. The "Did not save" label keeps the word, so colour is never alone.
	 */
	function ErrorLine( props ) {
		return el(
			'p',
			{ className: 'beacon-error-line', role: props.alert ? 'alert' : undefined },
			el( 'span', { className: 'dashicons dashicons-warning', 'aria-hidden': 'true' } ),
			el( 'span', null, props.reason )
		);
	}

	/**
	 * Undo is off because the field changed after Beacon's write; offer the old text to copy.
	 */
	function FieldEdited( props ) {
		var change = props.change;
		var copiedState = useState( false );
		return el(
			'div',
			// No colour: the Edited since label and Copy old text carry it.
			{ className: 'beacon-state' },
			el( 'strong', null, contract.fieldEdited( change.fieldLabel ) ),
			el( 'p', null, contract.fieldEditedBody() ),
			el(
				components.Button,
				{
					variant: 'secondary',
					onClick: function () {
						var clipboard = window.navigator && window.navigator.clipboard;
						if ( clipboard && clipboard.writeText ) {
							clipboard.writeText( change.previous || '' ).then( function () { copiedState[ 1 ]( true ); }, function () {} );
						}
					},
				},
				__( 'Copy old text', 'mantar-beacon-answer-readiness' )
			),
			copiedState[ 0 ] ? el( 'span', { role: 'status', className: 'beacon-muted' }, __( 'Copied.', 'mantar-beacon-answer-readiness' ) ) : null
		);
	}

	function ChangeCard( props ) {
		var change = props.change;
		var busy = props.busy;
		var locked = busy || props.locked;
		var editingState = useState( false );
		var editing = editingState[ 0 ];
		var setEditing = editingState[ 1 ];
		var draftState = useState( change.proposed );
		var draft = draftState[ 0 ];
		var setDraft = draftState[ 1 ];
		var dirty = props.dirty;
		var applied = change.status === 'applied' || change.status === 'undone';

		var right = editing
			? el( DraftEditor, { value: draft, format: change.format, onChange: setDraft, disabled: locked } )
			: el( Value, { value: applied ? change.written : change.proposed, format: change.format } );

		var actions = [];
		if ( change.canApply ) {
			actions.push(
				el(
					components.Button,
					{
						key: 'apply',
						variant: 'primary',
						isBusy: busy,
						disabled: locked || dirty || editing && change.format === 'json' && ! jsonValue( draft, true ),
						onClick: function ( event ) {
							var value = editing ? draft : undefined;
							if ( props.onRequestApply ) {
								props.onRequestApply( change, value, event && event.currentTarget );
								return;
							}
							props.onAct( change, 'apply', value );
						},
					},
					editing ? __( 'Apply my version', 'mantar-beacon-answer-readiness' ) : __( 'Apply', 'mantar-beacon-answer-readiness' )
				)
			);
			actions.push(
				el(
					components.Button,
					{
						key: 'edit',
						variant: 'secondary',
						disabled: locked,
						onClick: function () {
							setDraft( change.proposed );
							setEditing( ! editing );
						},
					},
					editing ? __( 'Cancel', 'mantar-beacon-answer-readiness' ) : __( 'Edit', 'mantar-beacon-answer-readiness' )
				)
			);
		}
		if ( change.canReject && ! editing ) {
			actions.push(
				el(
					components.Button,
					{
						key: 'reject',
						variant: 'tertiary',
						isDestructive: true,
						disabled: locked,
						onClick: function () {
							props.onAct( change, 'reject' );
						},
					},
					__( 'Reject', 'mantar-beacon-answer-readiness' )
				)
			);
		}
		if ( change.status === 'applied' ) {
			actions.push(
				el(
					components.Button,
					{
						key: 'undo',
						variant: 'secondary',
						isBusy: busy,
						disabled: locked || dirty || ! change.canUndo,
						onClick: function () {
							props.onAct( change, 'undo' );
						},
					},
					__( 'Undo', 'mantar-beacon-answer-readiness' )
				)
			);
		}

		return el(
			components.Card,
			{ className: 'beacon-change beacon-change-' + change.status, size: 'small' },
			el(
				components.CardHeader,
				null,
				el( 'strong', null, change.fieldLabel ),
				// One neutral label for every state: the word carries it, and Applied adds a check.
				el(
					'span',
					{ className: 'beacon-status beacon-status-' + change.status },
					change.status === 'applied' && ! editedSince( change ) ? el( 'span', { className: 'dashicons dashicons-yes', 'aria-hidden': 'true' } ) : null,
					editedSince( change ) ? __( 'Edited since', 'mantar-beacon-answer-readiness' ) : STATUS_LABELS[ change.status ] || change.status
				)
			),
			el(
				components.CardBody,
				null,
				change.targetUrl ? el( 'img', { className: 'beacon-thumb', src: change.targetUrl, alt: '' } ) : null,
				el( Ledger, {
					leftLabel: applied ? __( 'Before', 'mantar-beacon-answer-readiness' ) : __( 'Now', 'mantar-beacon-answer-readiness' ),
					left: applied ? change.previous : change.current,
					rightLabel: applied ? __( 'After', 'mantar-beacon-answer-readiness' ) : __( 'Beacon’s draft', 'mantar-beacon-answer-readiness' ),
					right: right,
					format: change.format,
				} ),
				change.reason ? el( 'p', { className: 'beacon-reason' }, change.reason ) : null,
				change.checks && change.checks.length
					? el(
							'p',
							{ className: 'beacon-muted' },
							/* translators: %s: list of check names. */
							sprintf(
								__( 'Addresses: %s', 'mantar-beacon-answer-readiness' ),
								change.checks
									.map( function ( check ) {
										return check.label;
									} )
									.join( ', ' )
							)
					  )
					: null,
				change.dropped && change.dropped.length
					? el(
							components.Notice,
							{ status: 'info', isDismissible: false },
							/* translators: %s: list of left-out values. */
							sprintf( __( 'Left out because it is not on the page: %s', 'mantar-beacon-answer-readiness' ), change.dropped.join( ', ' ) )
					  )
					: null,
				change.status === 'stale'
					? el(
							'div',
							{ className: 'beacon-state beacon-state-warning' },
							el( 'strong', null, contract.pageEdited ),
							el( 'p', null, contract.pageEditedBody( props.page || __( 'this page', 'mantar-beacon-answer-readiness' ), shortDate( change.receivedAt ) ) ),
							props.onRedraft ? el( components.Button, { variant: 'secondary', onClick: props.onRedraft, disabled: locked }, __( 'Ask for a new draft', 'mantar-beacon-answer-readiness' ) ) : null
					  )
					: null,
				change.status === 'failed' && change.error ? el( ErrorLine, { reason: change.error } ) : null,
				[ 'applied', 'undone', 'rejected' ].indexOf( change.status ) !== -1 ? el( LiveCheck, { change: change } ) : null,
				change.status === 'applied' && ! change.canUndo
					? ( change.liveCheck && change.liveCheck.reason === 'written_existence_unknown'
						? el( 'p', { className: 'beacon-muted' }, __( 'Undo is unavailable because this older receipt cannot verify the saved field. Edit it directly in WordPress.', 'mantar-beacon-answer-readiness' ) )
						: editedSince( change )
							? el( FieldEdited, { change: change } )
							: el( 'p', { className: 'beacon-muted' }, __( 'Undo is unavailable for this field. Check its current state and your WordPress permissions.', 'mantar-beacon-answer-readiness' ) ) )
					: null
			),
			actions.length ? el( components.CardFooter, null, el( 'div', { className: 'beacon-actions' }, actions ) ) : null
		);
	}

	function Pipeline( props ) {
		var counts = { pending: 0, applied: 0, stale: 0 };
		props.changes.forEach( function ( change ) {
			if ( counts[ change.status ] !== undefined ) {
				counts[ change.status ] += 1;
			}
		} );
		var parts = [
			/* translators: %d: number of changes. */
			sprintf( _n( '%d to review', '%d to review', counts.pending, 'mantar-beacon-answer-readiness' ), counts.pending ),
			/* translators: %d: number of changes. */
			sprintf( _n( '%d applied', '%d applied', counts.applied, 'mantar-beacon-answer-readiness' ), counts.applied ),
		];
		if ( counts.stale ) {
			/* translators: %d: number of changes. */
			parts.push( sprintf( _n( '%d out of date', '%d out of date', counts.stale, 'mantar-beacon-answer-readiness' ), counts.stale ) );
		}
		return el( 'p', { className: 'beacon-pipeline' }, parts.join( ' · ' ) );
	}

	function Panel( props ) {
		var postId = props.postId;
		var context = props.context || 'block-editor';
		var dataState = useState( null );
		var data = dataState[ 0 ];
		var setData = dataState[ 1 ];
		var errorState = useState( null );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];
		var busyState = useState( null );
		var busyId = busyState[ 0 ];
		var setBusyId = busyState[ 1 ];
		var noticeState = useState( null );
		var notice = noticeState[ 0 ];
		var setNotice = noticeState[ 1 ];
		var progressState = useState( null );
		var progress = progressState[ 0 ];
		var setProgress = progressState[ 1 ];
		var outcomeState = useState( [] );
		var outcomes = outcomeState[ 0 ];
		var setOutcomes = outcomeState[ 1 ];
		var identityRef = useRef( null );
		var panelNode = useRef( null );
		if ( ! identityRef.current || identityRef.current.postId !== postId ) {
			if ( identityRef.current ) {
				identityRef.current.active = false;
				releaseUndispatchedAdmission( identityRef.current );
				cancelOwnedRequests( identityRef.current );
				window.clearTimeout( identityRef.current.reloadTimer );
			}
			identityRef.current = { postId: postId, active: true, read: 0, readGeneration: 0, mutating: false, refreshing: false, uncertain: null, reloadTimer: null, selection: null };
		}
		var identity = identityRef.current;
		var classicState = useState( false );
		var classicDirty = classicState[ 0 ];
		var setClassicDirty = classicState[ 1 ];
		var blockDirty = wp.data.useSelect(
			function ( select ) {
				if ( context !== 'block-editor' ) {
					return false;
				}
				var editor = select( 'core/editor' );
				return !! ( editor && editor.isEditedPostDirty && editor.isEditedPostDirty() );
			},
			[ context ]
		);
		var dirty = context === 'block-editor' ? blockDirty : classicDirty;

		function rememberFocus() {
			var origin = document.activeElement;
			if ( panelNode.current && panelNode.current.contains( origin ) ) { identity.focusOrigin = origin; }
		}

		useEffect( function () {
			var origin = identity.focusOrigin;
			if ( ! origin || identity.refreshing || identity.mutating || identity.reloadTimer || busyId != null ) { return; }
			identity.focusOrigin = null;
			if ( ! identity.active || identityRef.current !== identity ) { return; }
			// Restore only the initiating control, or the removed control's
			// feedback. Never move focus away from new work in the native editor.
			if ( document.activeElement !== origin && document.activeElement !== document.body ) { return; }
			if ( origin.isConnected && ! origin.disabled ) { origin.focus(); return; }
			var target = panelNode.current && panelNode.current.querySelector( '[data-beacon-focus-target]' );
			if ( target ) { target.focus(); }
		}, [ data, error, busyId, postId ] );

		function syncAdmission( response ) {
			var admission = admissions[ postId ];
			if ( ! admission ) {
				if ( identity.selection && identity.selection.admission && identity.selection.admission.refused ) {
					if ( identity.scopeLost ) { identity.selection.admission = null; identity.selection.state = 'scope-changed'; }
					else { identity.selection = null; }
					return true;
				}
				return;
			}
			if ( ! identity.selection || identity.selection.admission !== admission ) {
				identity.selection = { postId: postId, nonce: response ? response.nonce : null, requestId: admission.requestId, state: 'unreconciled', admission: admission };
			}
			if ( identity.selection.nonce === null && response ) { identity.selection.nonce = response.nonce; }
			identity.selection.requestId = admission.requestId;
			if ( admission.scopeLost ) { identity.scopeLost = true; identity.selection.state = 'scope-changed'; }
			if ( admission.uncertain ) { identity.uncertain = admissionError(); }
		}

		function reconcileSelection( response ) {
			syncAdmission( response );
			var current = response.manualSelection;
			var present = current !== null && current !== undefined;
			var pending = identity.selection;
			if ( ! pending && ! present ) { return response; }
			if ( ! pending ) {
				pending = identity.selection = { postId: postId, nonce: response.nonce, requestId: validRequestId( current.requestId ) ? current.requestId : null, state: 'unreconciled' };
			}
			pending.replacement = null;
			// The native read authorizes the current actor and connection. Keep
			// its admission nonce and opaque request identity with this post epoch;
			// a different scope or missing ID cannot release a claimed selection.
			if ( identity.scopeLost || pending.postId !== response.postId || pending.nonce !== response.nonce || ! response.connected || ! response.canSend ) {
				identity.scopeLost = true;
				if ( pending.admission ) { pending.admission.scopeLost = true; }
				pending.state = 'scope-changed';
			} else if ( pending.admission && ! pending.requestId ) {
				// A fresh empty read, or another selection, cannot identify an
				// unanswered POST or prove it was refused. No set-aside bypass.
				pending.state = 'unverified';
			} else if ( ! present ) {
				pending.state = 'missing';
			} else if ( ! verifiedSelection( current ) || ! pending.requestId ) {
				pending.state = 'unverified';
			} else if ( current.requestId !== pending.requestId ) {
				pending.state = 'different';
				pending.replacement = current;
			} else {
				pending.state = current.status === 'canceled' ? 'cancelled' : current.status;
				if ( pending.admission && ! pending.admission.pending && ! pending.admission.uncertain && [ 'done', 'failed' ].indexOf( pending.state ) !== -1 && admissions[ postId ] === pending.admission ) {
					delete admissions[ postId ];
				}
				return response;
			}
			return Object.assign( {}, response, { manualSelection: null } );
		}

		function receive( response, err, generation, event ) {
			if ( ! identity.active || identityRef.current !== identity || generation < identity.readGeneration ) { return; }
			// Admission events do not authorize a status read. Dispatch fences
			// direct pre-admission completions without advancing GET authority.
			if ( event === 'dispatch' ) { identity.read++; }
			if ( ! event ) { identity.readGeneration = generation; }
			var refused = syncAdmission( response );
			if ( response === undefined ) {
				// Keep the raw authorized response local to this Panel, so releasing
				// a refused admission can restore a newer observed selection.
				var restored = refused && identity.authorizedResponse && ! identity.accessLost && ! identity.statusSetAside ? reconcileSelection( identity.authorizedResponse ) : null;
				setData( function ( saved ) { return saved && ( restored || Object.assign( {}, saved, admissions[ postId ] ? { manualSelection: null } : {} ) ); } );
				if ( admissions[ postId ] && ! identity.accessLost ) { setError( identity.uncertain ); }
				return;
			}
			identity.refreshing = false;
			if ( ! identity.mutating && ! identity.reloadTimer ) { setBusyId( null ); }
			if ( err ) {
				if ( identity.selection ) { identity.selection.state = 'read-failed'; }
				if ( accessDenied( err ) ) { identity.accessLost = true; identity.authorizedResponse = null; setData( null ); setNotice( null ); }
				setError( err );
			} else {
				identity.accessLost = false;
				identity.statusGeneration = generation;
				identity.statusSetAside = false;
				identity.authorizedResponse = response;
				setData( reconcileSelection( response ) );
				setError( identity.uncertain );
			}
		}
		useEffect( function () {
			if ( context === 'block-editor' ) {
				return;
			}
			function check() { setClassicDirty( editorIsDirty( context ) ); }
			check();
			document.addEventListener( 'input', check );
			document.addEventListener( 'change', check );
			// TinyMCE runs in an iframe; core's dirty check is cheap and does
			// not require a dependency on a particular editor initialization.
			var timer = window.setInterval( check, 1000 );
			return function () {
				document.removeEventListener( 'input', check );
				document.removeEventListener( 'change', check );
				window.clearInterval( timer );
			};
		}, [ context, postId ] );

		function load( force ) {
			if ( ! postId ) {
				return;
			}
			var read = ++identity.read;
			identity.refreshing = true;
			if ( force ) {
				setBusyId( 'refresh' );
			}
			var request = fetchPanel( postId, force, identity );
			var generation = identity.readGeneration;
			return request
				.then( function ( response ) {
					if ( ! identity.active || identityRef.current !== identity || read !== identity.read || generation !== identity.readGeneration ) {
						return;
					}
					if ( ! response || response.postId !== postId ) {
						throw { message: __( 'This response belongs to a different page. Reload the editor.', 'mantar-beacon-answer-readiness' ) };
					}
					receive( response, null, generation );
				} )
				.catch( function ( err ) {
					if ( ! identity.active || identityRef.current !== identity || read !== identity.read || generation !== identity.readGeneration ) {
						return;
					}
					receive( null, err || {}, generation );
				} )
				.then( function () {
					if ( identity.active && identityRef.current === identity && read === identity.read && generation === identity.readGeneration ) {
						identity.refreshing = false;
						if ( ! identity.mutating && ! identity.reloadTimer ) {
							setBusyId( null );
						}
					}
				} );
		}

		useEffect(
			function () {
				identity.active = true;
				setBusyId( null );
				setNotice( null );
				setError( null );
				setData( null );
				panelListeners[ postId ] = ( panelListeners[ postId ] || [] ).concat( receive );
				syncAdmission();
				// A retained admission requires a current authorized status read,
				// even if another mount left a settled post-admission cache entry.
				load( !! admissions[ postId ] );
				return function () {
					identity.active = false;
					releaseUndispatchedAdmission( identity );
					cancelOwnedRequests( identity );
					identity.read++;
					window.clearTimeout( identity.reloadTimer );
					panelListeners[ postId ] = ( panelListeners[ postId ] || [] ).filter( function ( listener ) { return listener !== receive; } );
					if ( ! panelListeners[ postId ].length ) { delete panelListeners[ postId ]; }
				};
			},
			[ postId ]
		);

		function act( change, action, value ) {
			if ( ! identity.active || identity.accessLost || identity.mutating || identity.refreshing || identity.reloadTimer || ! data || data.postId !== postId || error ) {
				return;
			}
			if ( action !== 'reject' && editorIsDirty( context ) ) {
				setNotice( { status: 'warning', text: __( 'Save or discard your edits before applying or undoing a change.', 'mantar-beacon-answer-readiness' ) } );
				return;
			}
			identity.mutating = true;
			rememberFocus();
			setBusyId( change.id );
			setNotice( null );
			setOutcomes( [] );
			var request = {
				path: '/beacon/v1/posts/' + postId + '/changes/' + change.id + '/' + action,
				method: 'POST',
				headers: { 'X-Beacon-Nonce': data.nonce },
				data: value === undefined ? {} : { value: value },
			};
			boundedRequest( request, identity )
				.then( function () {
					if ( ! identity.active || identityRef.current !== identity ) {
						return;
					}
					if ( action !== 'reject' && RELOAD_FIELDS.indexOf( change.field ) !== -1 ) {
						if ( editorIsDirty( context ) ) {
							setNotice( { status: 'warning', text: __( 'Saved in WordPress. The editor was not reloaded because you have unsaved edits. Copy those edits before reloading; saving this old editor can overwrite the applied field.', 'mantar-beacon-answer-readiness' ) } );
							load( true );
							return;
						}
						setNotice( {
							status: 'success',
							text: action === 'undo' ? __( 'Undone. Reloading the editor to show the restored value…', 'mantar-beacon-answer-readiness' ) : __( 'Applied. Reloading the editor to show the change…', 'mantar-beacon-answer-readiness' ),
						} );
						identity.reloadTimer = window.setTimeout( function () {
							identity.reloadTimer = null;
							if ( ! identity.active || identityRef.current !== identity ) {
								return;
							}
							if ( editorIsDirty( context ) ) {
								setNotice( { status: 'warning', text: __( 'Saved in WordPress. The editor was not reloaded because you have unsaved edits. Copy those edits before reloading; saving this old editor can overwrite the applied field.', 'mantar-beacon-answer-readiness' ) } );
								setBusyId( null );
								load( true );
								return;
							}
							window.location.reload();
						}, 900 );
						return;
					}
					if ( action === 'reject' ) {
						setNotice( { status: 'success', text: __( 'Rejected.', 'mantar-beacon-answer-readiness' ) } );
					} else {
						setOutcomes( [ action === 'undo' ? { kind: 'undone', change: change, when: nowLabel() } : { kind: 'applied', count: 1, when: nowLabel() } ] );
					}
					load( true );
				} )
				.catch( function ( err ) {
					if ( ! identity.active || identityRef.current !== identity ) {
						return;
					}
					var uncertain = uncertainMutation( err );
					if ( action === 'apply' && ! uncertain && ! accessDenied( err ) ) {
						setOutcomes( [ { kind: 'failed', change: change, reason: errorText( err ) } ] );
					} else {
						setNotice( { status: 'error', text: errorText( err ) } );
					}
					if ( accessDenied( err ) ) { setData( null ); setError( err ); invalidatePanel( postId, err ); }
					if ( uncertain ) { identity.uncertain = uncertain; setError( uncertain ); }
					load( true );
				} )
				.then( function () {
					identity.mutating = false;
					if ( identity.active && identityRef.current === identity && ! identity.refreshing && ! identity.reloadTimer ) {
						setBusyId( null );
					}
				} );
		}

		// Apply the sheet's ticked changes one at a time, in order. Each is its own
		// claimed write; the first failure stops the rest so nothing is written
		// past a field WordPress refused. One editor reload follows.
		function applyMany( list ) {
			if ( list.length === 1 ) {
				act( list[ 0 ].change, 'apply', list[ 0 ].value );
				return;
			}
			if ( ! list.length || ! identity.active || identity.accessLost || identity.mutating || identity.refreshing || identity.reloadTimer || ! data || data.postId !== postId || error ) {
				return;
			}
			if ( editorIsDirty( context ) ) {
				setNotice( { status: 'warning', text: __( 'Save or discard your edits before applying or undoing a change.', 'mantar-beacon-answer-readiness' ) } );
				return;
			}
			identity.mutating = true;
			rememberFocus();
			setNotice( null );
			setOutcomes( [] );
			setProgress( { count: list.length, saved: 0 } );
			var saved = 0;
			var reload = false;
			var failed = null;
			var stopped = null;
			var chain = Promise.resolve();
			list.forEach( function ( item ) {
				chain = chain.then( function () {
					if ( failed || stopped || ! identity.active || identityRef.current !== identity ) {
						return;
					}
					setBusyId( item.change.id );
					return boundedRequest( {
						path: '/beacon/v1/posts/' + postId + '/changes/' + item.change.id + '/apply',
						method: 'POST',
						headers: { 'X-Beacon-Nonce': data.nonce },
						data: item.value === undefined ? {} : { value: item.value },
					}, identity ).then( function () {
						saved++;
						if ( RELOAD_FIELDS.indexOf( item.change.field ) !== -1 ) {
							reload = true;
						}
						if ( identity.active ) {
							setProgress( { count: list.length, saved: saved } );
						}
					}, function ( err ) {
						if ( uncertainMutation( err ) || accessDenied( err ) ) {
							stopped = err;
						} else {
							failed = { kind: 'failed', change: item.change, reason: errorText( err ), partial: saved > 0 };
						}
					} );
				} );
			} );
			chain.then( function () {
				identity.mutating = false;
				if ( ! identity.active || identityRef.current !== identity ) {
					return;
				}
				setProgress( null );
				if ( stopped ) {
					setNotice( { status: 'error', text: errorText( stopped ) } );
					if ( accessDenied( stopped ) ) { setData( null ); setError( stopped ); invalidatePanel( postId, stopped ); }
					var uncertain = uncertainMutation( stopped );
					if ( uncertain ) { identity.uncertain = uncertain; setError( uncertain ); }
					load( true );
					return;
				}
				var next = [];
				if ( saved ) {
					next.push( { kind: 'applied', count: saved, when: nowLabel() } );
				}
				if ( failed ) {
					next.push( failed );
				}
				setOutcomes( next );
				if ( reload && ! editorIsDirty( context ) ) {
					identity.reloadTimer = window.setTimeout( function () {
						identity.reloadTimer = null;
						if ( ! identity.active || identityRef.current !== identity ) {
							return;
						}
						if ( editorIsDirty( context ) ) {
							setNotice( { status: 'warning', text: __( 'Saved in WordPress. The editor was not reloaded because you have unsaved edits. Copy those edits before reloading; saving this old editor can overwrite the applied field.', 'mantar-beacon-answer-readiness' ) } );
							setBusyId( null );
							load( true );
							return;
						}
						window.location.reload();
					}, 900 );
					return;
				}
				if ( reload ) {
					setNotice( { status: 'warning', text: __( 'Saved in WordPress. The editor was not reloaded because you have unsaved edits. Copy those edits before reloading; saving this old editor can overwrite the applied field.', 'mantar-beacon-answer-readiness' ) } );
				}
				if ( ! identity.refreshing ) {
					setBusyId( null );
				}
				load( true );
			} );
		}

		function redraft() {
			if ( ! identity.active || identity.accessLost || identity.statusGeneration !== identity.readGeneration || identity.mutating || identity.refreshing || identity.reloadTimer || ! data || data.postId !== postId || ! data.connected || ! data.canSend || error || identity.uncertain || admissions[ postId ] || selectionBlocksDraft( identity.selection ) ) {
				return;
			}
			if ( Object.keys( admissions ).length >= MAX_ADMISSIONS ) {
				setNotice( { status: 'info', text: __( 'This editor has too many unresolved selections. Check their progress before requesting another draft.', 'mantar-beacon-answer-readiness' ) } );
				return;
			}
			var admission = admissions[ postId ] = { requestId: null, pending: true, dispatched: false, uncertain: false, scopeLost: false };
			identity.ownedAdmission = admission;
			identity.selection = { postId: postId, nonce: data.nonce, requestId: null, state: 'unreconciled', admission: admission };
			identity.mutating = true;
			setBusyId( 'redraft' );
			setNotice( null );
			announceAdmission( postId );
			boundedRequest( {
				path: '/beacon/v1/posts/' + postId + '/draft',
				method: 'POST',
				headers: { 'X-Beacon-Nonce': data.nonce },
			}, identity, function () {
				admission.dispatched = true;
				// Retire pre-admission reads without taking another consumer's
				// transport cancellation ownership. Their completions are obsolete.
				delete cache[ postId ];
				publishPanel( postId, undefined, null, ++cacheOrder, 'dispatch' );
			} )
				.then( function ( receipt ) {
					if ( ! receipt || typeof receipt.localQueued !== 'number' || receipt.localQueued % 1 !== 0 || receipt.localQueued < 0 || receipt.localQueued > 1 || typeof receipt.serverQueued !== 'number' || receipt.serverQueued % 1 !== 0 || receipt.serverQueued < 0 || receipt.serverQueued > receipt.localQueued || ( receipt.localQueued === 1 && ! validRequestId( receipt.requestId ) ) ) {
						throw { code: 'beacon_invalid_draft_receipt', message: __( 'Beacon did not confirm this draft request. Check the page in Beacon before requesting it again.', 'mantar-beacon-answer-readiness' ), data: { status: 502 } };
					}
					admission.pending = false;
					if ( receipt.localQueued === 1 ) { admission.requestId = receipt.requestId; }
					else { admission.refused = true; if ( admissions[ postId ] === admission ) { delete admissions[ postId ]; } }
					announceAdmission( postId );
					if ( ! identity.active || identityRef.current !== identity || identity.accessLost ) { return; }
					setNotice( receipt.localQueued === 1 ? {
						status: 'success', text: __( 'This selection was queued locally for background sending to Beacon. Check progress for an update.', 'mantar-beacon-answer-readiness' ),
					} : {
						status: 'warning', text: __( 'No eligible published page was queued for this selection.', 'mantar-beacon-answer-readiness' ),
					} );
					if ( receipt.localQueued === 1 ) {
						syncAdmission();
						// One authoritative read after admission, never a polling loop.
						return load( true );
					}
				} )
				.catch( function ( err ) {
					admission.pending = false;
					var uncertain = admission.dispatched ? uncertainMutation( err ) : null;
					if ( uncertain ) { admission.uncertain = true; }
					else if ( admissions[ postId ] === admission ) { admission.refused = true; delete admissions[ postId ]; }
					announceAdmission( postId );
					if ( ! identity.active || identityRef.current !== identity ) {
						return;
					}
					setNotice( { status: 'error', text: errorText( err ) } );
					if ( accessDenied( err ) ) { setData( null ); setError( err ); invalidatePanel( postId, err ); }
					if ( uncertain ) { identity.uncertain = uncertain; setError( uncertain ); }
				} )
				.then( function () {
					identity.mutating = false;
					if ( identity.active && identityRef.current === identity && ! identity.refreshing && ! identity.reloadTimer ) {
						setBusyId( null );
					}
				} );
		}

		function checkProgress() {
			if ( ! identity.active || identity.accessLost || identityRef.current !== identity || identity.scopeLost || identity.mutating || identity.refreshing || identity.reloadTimer || ! data || data.postId !== postId ) { return; }
			rememberFocus();
			load( true );
		}

		function retryLoad() {
			if ( ! identity.active || identity.accessLost || identityRef.current !== identity || identity.scopeLost || identity.mutating || identity.refreshing || identity.reloadTimer || data || ! retryableRead( error ) ) { return; }
			rememberFocus();
			load( true );
		}

		function setAsideSelection() {
			var pending = identity.selection;
			if ( ! identity.active || identity.accessLost || identity.statusGeneration !== identity.readGeneration || identityRef.current !== identity || identity.mutating || identity.refreshing || identity.reloadTimer || ! data || ! pending || [ 'missing', 'different', 'cancelled' ].indexOf( pending.state ) === -1 || error || identity.uncertain ) { return; }
			// This explicit action makes no POST. Fence any abandoned completion
			// before showing the latest observed selection or an empty state.
			identity.read++;
			cancelOwnedRequests( identity );
			var replacement = pending.replacement;
			// Preserve this local dismissal until a genuinely newer authorized GET.
			identity.statusSetAside = ! replacement;
			if ( pending.admission && admissions[ postId ] === pending.admission ) { delete admissions[ postId ]; }
			identity.selection = replacement ? { postId: postId, nonce: data.nonce, requestId: replacement.requestId, state: replacement.status === 'canceled' ? 'cancelled' : replacement.status, replacement: null } : null;
			setData( Object.assign( {}, data, { manualSelection: replacement || null } ) );
			setNotice( { status: 'info', text: __( 'Selection set aside. You can choose whether to request another draft.', 'mantar-beacon-answer-readiness' ) } );
		}

		return el( PanelView, {
			panelRef: panelNode,
			data: data && data.postId === postId ? data : null,
			error: error,
			notice: notice,
			busyId: busyId,
			dirty: dirty,
			onAct: act,
			onApply: applyMany,
			progress: progress,
			outcomes: outcomes,
			onRedraft: redraft,
			selection: identity.selection,
			statusPending: identity.statusGeneration !== identity.readGeneration,
			onCheckProgress: checkProgress,
			onRetryLoad: retryLoad,
			onSetAsideSelection: setAsideSelection,
			onDismissNotice: function () {
				setNotice( null );
			},
		} );
	}

	/**
	 * The panel's markup for given data. Everything comes from props; the only
	 * local state is which changes the open Apply sheet lists.
	 *
	 * @param {Object} props Panel state and handlers.
	 */
	function PanelView( props ) {
		var sheetState = useState( null );
		var open = sheetState[ 0 ];
		var setOpen = sheetState[ 1 ];
		var data = props.data;

		function requestApply( change, value, trigger ) {
			if ( ! data ) {
				return;
			}
			if ( ! change ) {
				setOpen( {
					rows: data.changes.filter( function ( item ) {
						return item.status === 'pending' && ( item.canApply || item.heldBack );
					} ).map( function ( item ) {
						return { change: item, value: undefined };
					} ),
					pressedId: null,
					trigger: trigger || document.activeElement,
				} );
				return;
			}
			// Every waiting change goes on the sheet: the one you pressed with its
			// edited value, the others as drafted, held-back ones unticked.
			var rows = data.changes.filter( function ( item ) {
				return item.status === 'pending' && ( item.canApply || item.heldBack );
			} ).map( function ( item ) {
				return { change: item, value: item.id === change.id ? value : undefined };
			} );
			if ( ! rows.some( function ( row ) { return row.change.id === change.id; } ) ) {
				rows.unshift( { change: change, value: value } );
			}
			setOpen( { rows: rows, pressedId: change.id, trigger: trigger || document.activeElement } );
		}

		function close( list ) {
			var trigger = open && open.trigger;
			setOpen( null );
			// Focus goes back to the control that opened the sheet first, so the
			// panel's own focus restore after the save starts from it.
			if ( trigger && trigger.isConnected && typeof trigger.focus === 'function' ) {
				trigger.focus();
			}
			if ( list ) {
				applyAll( props, list );
			}
		}

		return el(
			Fragment,
			null,
			panelContent( props, requestApply ),
			open && data ? el( ApplySheet, { rows: open.rows, pressedId: open.pressedId, sheet: data.sheet, onCancel: function () { close( null ); }, onConfirm: close } ) : null
		);
	}

	function ApplyOutcome( props ) {
		var outcome = props.outcome;
		var who = props.sheet && props.sheet.actor ? props.sheet.actor : __( 'you', 'mantar-beacon-answer-readiness' );
		if ( outcome.kind === 'applied' ) {
			return el( 'div', { className: 'beacon-state beacon-state-success', role: 'status' },
				el( 'strong', null, contract.applied( outcome.count, props.page ) ),
				el( 'p', null, contract.appliedBody( outcome.when, who ) ),
				// The shared change log is in Beacon's Page drafts.
				el( 'a', { href: CHANGE_LOG_URL, target: '_blank', rel: 'noopener noreferrer' }, __( 'View change log', 'mantar-beacon-answer-readiness' ) ) );
		}
		if ( outcome.kind === 'undone' ) {
			return el( 'div', { className: 'beacon-state beacon-state-success', role: 'status' },
				el( 'strong', null, contract.undone( outcome.change.fieldLabel ) ),
				el( 'p', null, contract.undoneBody( outcome.when, who ) ) );
		}
		return el( 'div', { className: 'beacon-state' },
			el( 'strong', null, contract.failed( outcome.change.fieldLabel ) ),
			// "Nothing else changed" is only true when no earlier field in the batch saved.
			el( ErrorLine, { alert: true, reason: outcome.partial ? outcome.reason : contract.failedBody( outcome.reason ) } ),
			el( components.Button, { variant: 'secondary', disabled: props.locked, onClick: function () { applyAll( props.handlers, [ { change: outcome.change, value: undefined } ] ); } }, __( 'Try again', 'mantar-beacon-answer-readiness' ) ) );
	}

	function panelContent( props, requestApply ) {
		var data = props.data;
		var error = props.error;
		var notice = props.notice;
		var busyId = props.busyId;
		var dirty = props.dirty;
		var statusText = busyId === 'refresh' ? __( 'Loading Beacon data…', 'mantar-beacon-answer-readiness' )
			: busyId === 'redraft' ? __( 'Sending this draft request…', 'mantar-beacon-answer-readiness' )
				: busyId != null ? __( 'Saving your Beacon change…', 'mantar-beacon-answer-readiness' )
					: error ? __( 'Beacon data could not be loaded.', 'mantar-beacon-answer-readiness' ) : __( 'Beacon data loaded.', 'mantar-beacon-answer-readiness' );
		var feedback = el( 'p', { role: 'status', 'aria-live': 'polite', 'aria-atomic': true, tabIndex: -1, 'data-beacon-focus-target': true, className: 'screen-reader-text' }, statusText );

		if ( error && ! data ) {
			var notPublished = error.code === 'beacon_not_published';
			return el(
				'div',
				{ className: 'beacon-panel', ref: props.panelRef, 'aria-busy': busyId != null },
				feedback,
				el(
					components.Notice,
					{ status: notPublished ? 'info' : 'error', isDismissible: false },
					notPublished ? __( 'Publish this page to see its Beacon score and drafts.', 'mantar-beacon-answer-readiness' ) : errorText( error )
					),
				props.onRetryLoad && retryableRead( error ) ? el( components.Button, { variant: 'secondary', onClick: props.onRetryLoad, disabled: busyId != null, isBusy: busyId === 'refresh' }, __( 'Retry loading Beacon data', 'mantar-beacon-answer-readiness' ) ) : null
			);
		}
		if ( ! data ) {
			return el( 'div', { className: 'beacon-panel beacon-loading', ref: props.panelRef, 'aria-busy': true }, el( 'p', { role: 'status', 'aria-live': 'polite' }, el( components.Spinner, null ), __( 'Loading Beacon data…', 'mantar-beacon-answer-readiness' ) ) );
		}

		var waiting = data.changes.filter( function ( change ) {
			return change.status === 'pending' || change.status === 'stale' || change.status === 'failed';
		} );
		var history = data.changes.filter( function ( change ) {
			return waiting.indexOf( change ) === -1;
		} );
		var applicable = data.changes.filter( function ( change ) {
			return change.status === 'pending' && change.canApply;
		} );
		var hasStale = waiting.some( function ( change ) {
			return change.status === 'stale';
		} );
		var page = data.page;
		var selection = props.selection || ( data.manualSelection ? { state: verifiedSelection( data.manualSelection ) ? ( data.manualSelection.status === 'canceled' ? 'cancelled' : data.manualSelection.status ) : 'unverified' } : null );
		var blocked = selectionBlocksDraft( selection );
		var recovery = selection && [ 'missing', 'different', 'cancelled' ].indexOf( selection.state ) !== -1;

		return el(
			'div',
			{ className: 'beacon-panel', ref: props.panelRef, 'aria-busy': busyId != null },
			feedback,
			error ? el( components.Notice, { status: 'error', isDismissible: false }, errorText( error ), ' ', __( 'Showing the last saved ledger. Reload the editor to refresh it before making another change.', 'mantar-beacon-answer-readiness' ) ) : null,
				notice ? el( components.Notice, { status: notice.status, onRemove: props.onDismissNotice }, notice.text ) : null,
				props.progress ? el( 'div', { className: 'beacon-state', role: 'status' },
					el( 'strong', null, contract.applying( props.progress.count, pageName( data ), props.progress.saved ) ),
					el( 'p', null, contract.applyingBody ) ) : null,
				( props.outcomes || ( props.outcome ? [ props.outcome ] : [] ) ).map( function ( outcome, index ) {
					return el( ApplyOutcome, { key: index, outcome: outcome, sheet: data.sheet, page: pageName( data ), locked: busyId != null || !! props.progress, handlers: props } );
				} ),
				selection && ( ! data.manualSelection || recovery || selection.state !== data.manualSelection.status ) ? el( 'p', { className: 'beacon-muted' },
					selection.state === 'scope-changed' ? __( 'This page’s connection or access changed. Reload the editor before checking this selection.', 'mantar-beacon-answer-readiness' ) :
					selection.state === 'cancelled' ? __( 'This selection was canceled. Review this page in Beacon before setting the selection aside.', 'mantar-beacon-answer-readiness' ) :
					selection.state === 'unreconciled' ? __( 'Checking progress for this selection. Another draft can be requested after its outcome is confirmed.', 'mantar-beacon-answer-readiness' ) :
					recovery ? __( 'Progress for this selection could not be confirmed. Check progress, or review this page in Beacon before setting the selection aside.', 'mantar-beacon-answer-readiness' ) :
					__( 'Progress for this selection could not be verified. Check progress to try again.', 'mantar-beacon-answer-readiness' )
				) : data.manualSelection ? el( 'p', { className: 'beacon-muted' },
					data.manualSelection.status === 'failed' ? __( 'Background sending stopped. Beacon may have received part of this selection. Check this page in Beacon before requesting another draft.', 'mantar-beacon-answer-readiness' ) :
					data.manualSelection.status === 'done' ? ( data.manualSelection.serverQueued > 0 ? __( 'Background sending finished. Beacon confirmed draft requests from this selection. Drafting may still be waiting.', 'mantar-beacon-answer-readiness' ) : __( 'Background sending finished. Beacon accepted no draft requests for this selection.', 'mantar-beacon-answer-readiness' ) ) :
					data.manualSelection.error ? __( 'Background sending is waiting to retry. Check progress for an update.', 'mantar-beacon-answer-readiness' ) :
					__( 'This selection is waiting to be sent to Beacon. Check progress for an update.', 'mantar-beacon-answer-readiness' )
				) : null,
				props.onCheckProgress && ( selection || error ) ? el( components.Button, { variant: 'secondary', onClick: props.onCheckProgress, disabled: busyId != null || selection && selection.state === 'scope-changed', isBusy: busyId === 'refresh' }, __( 'Check progress', 'mantar-beacon-answer-readiness' ) ) : null,
				props.onSetAsideSelection && recovery ? el( components.Button, { variant: 'tertiary', onClick: props.onSetAsideSelection, disabled: busyId != null || !! error || props.statusPending }, __( 'Set aside selection', 'mantar-beacon-answer-readiness' ) ) : null,
				recovery ? el( 'p', { className: 'beacon-muted' }, __( 'This clears the selection from this panel; work already sent to Beacon may still finish.', 'mantar-beacon-answer-readiness' ) ) : null,
			! data.connected
				? el(
						components.Notice,
						{ status: 'warning', isDismissible: false },
						__( 'This site is not connected to Beacon, so scores and drafts may be out of date.', 'mantar-beacon-answer-readiness' ),
						config.settingsUrl ? el( 'a', { href: config.settingsUrl, className: 'beacon-notice-link' }, __( 'Open Beacon settings', 'mantar-beacon-answer-readiness' ) ) : null
				  )
				: null,
			el(
				components.PanelBody,
				{ title: __( 'Beacon score', 'mantar-beacon-answer-readiness' ), initialOpen: true },
				el( Score, { page: page } ),
				el( FailedChecks, { page: page } ),
				el( SiteWideChecks, { page: page, checks: data.siteChecks } ),
				data.siteServices && data.siteServices.length ? el( 'section', null,
					el( 'h3', null, __( 'AI services checking this site', 'mantar-beacon-answer-readiness' ) ),
					el( 'ul', null, data.siteServices.map( function ( row ) { return el( 'li', { key: row.name }, el( 'strong', null, row.name ), ' ', row.reading ); } ) )
				) : null,
				page ? el( VisibilitySummary, { rows: page.mentions } ) : null,
				page ? el( EngineList, { title: __( 'AI citations', 'mantar-beacon-answer-readiness' ), rows: page.citations, empty: __( 'No AI citations found yet.', 'mantar-beacon-answer-readiness' ) } ) : null
			),
			data.result && data.result.lift
				? el( components.PanelBody, { title: __( 'Beacon measurement', 'mantar-beacon-answer-readiness' ), initialOpen: true }, el( Measurement, { lift: data.result.lift } ) )
				: null,
			el(
				components.PanelBody,
				{
					/* translators: %d: number of changes waiting. */
					title: sprintf( __( 'Pending changes (%d)', 'mantar-beacon-answer-readiness' ), waiting.filter( function ( c ) { return c.status === 'pending'; } ).length ),
					initialOpen: true,
				},
				el( Pipeline, { changes: data.changes } ),
				applicable.length > 1 ? el( components.Button, {
					variant: 'secondary',
					className: 'beacon-review-all',
					disabled: busyId != null || !! error || dirty || !! props.progress,
					onClick: function ( event ) { requestApply( null, undefined, event && event.currentTarget ); },
				},
				/* translators: %d: number of changes. */
				sprintf( __( 'Review all %d changes', 'mantar-beacon-answer-readiness' ), applicable.length ) ) : null,
				dirty ? el( components.Notice, { status: 'warning', isDismissible: false }, __( 'Save or discard your edits first. Applying a change reloads the editor.', 'mantar-beacon-answer-readiness' ) ) : null,
				waiting.length === 0
					? el( 'p', { className: 'beacon-muted' }, __( 'Nothing to review. Beacon’s drafts appear here, and nothing changes on your site until someone approves one.', 'mantar-beacon-answer-readiness' ) )
					: waiting.map( function ( change ) {
							return el( ChangeCard, { key: change.id, change: change, busy: busyId === change.id, locked: busyId != null || !! error || !! props.progress, dirty: dirty, onAct: props.onAct, onRequestApply: requestApply, onRedraft: data.canSend && data.connected ? props.onRedraft : null, page: pageName( data ) } );
					  } ),
				data.canSend
					? el(
							components.Button,
							{ variant: hasStale ? 'primary' : 'secondary', onClick: props.onRedraft, disabled: busyId != null || !! error || blocked || ! data.connected || props.statusPending, isBusy: busyId === 'redraft', className: 'beacon-redraft' },
							hasStale ? __( 'Ask Beacon for a new draft', 'mantar-beacon-answer-readiness' ) : __( 'Ask Beacon to draft this page', 'mantar-beacon-answer-readiness' )
					  )
					: null
			),
			history.length
				? el(
						components.PanelBody,
						{ title: __( 'Applied and past changes', 'mantar-beacon-answer-readiness' ), initialOpen: history.some( function ( c ) { return c.status === 'applied'; } ) },
						history.map( function ( change ) {
							return el( ChangeCard, { key: change.id, change: change, busy: busyId === change.id, locked: busyId != null || !! error || !! props.progress, dirty: dirty, onAct: props.onAct, onRequestApply: requestApply, page: pageName( data ) } );
						} )
				  )
				: null
		);
	}

	function Summary( props ) {
		var dataState = useState( null );
		var data = dataState[ 0 ];
		var setData = dataState[ 1 ];
		var errorState = useState( null );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];
		var identity = useRef( props.postId );
		identity.current = props.postId;

		useEffect(
			function () {
				var postId = props.postId;
				var active = true;
				var owner = { active: true, requests: [] };
				setData( null );
				setError( null );
				if ( ! props.postId ) {
					return;
				}
				var newestGeneration = 0;
				function receive( response, error, generation ) {
					if ( ! active || identity.current !== postId || generation < newestGeneration ) { return; }
					newestGeneration = generation;
					if ( response !== undefined ) { setData( response ); setError( error || null ); }
				}
				panelListeners[ postId ] = ( panelListeners[ postId ] || [] ).concat( receive );
				var read = fetchPanel( postId, false, owner );
				var generation = owner.readGeneration;
				read.then( function ( response ) { receive( response, null, generation ); } )
					.catch( function ( err ) { receive( null, err || {}, generation ); } );
				return function () {
					active = false;
					owner.active = false;
					cancelOwnedRequests( owner );
					panelListeners[ postId ] = ( panelListeners[ postId ] || [] ).filter( function ( listener ) { return listener !== receive; } );
					if ( ! panelListeners[ postId ].length ) { delete panelListeners[ postId ]; }
				};
			},
			[ props.postId ]
		);

		if ( error ) {
			return el( 'p', { role: 'alert', className: 'beacon-muted' }, error.code === 'beacon_not_published' ? __( 'Publish this page to see its Beacon score.', 'mantar-beacon-answer-readiness' ) : errorText( error ) );
		}
		if ( ! data || data.postId !== props.postId ) {
			return el( 'div', { role: 'status', 'aria-live': 'polite', 'aria-busy': true }, el( components.Spinner, null ), __( 'Loading Beacon summary…', 'mantar-beacon-answer-readiness' ) );
		}
		var pending = data.changes.filter( function ( change ) {
			return change.status === 'pending';
		} ).length;
		return el(
			Fragment,
			null,
			el( Score, { page: data.page } ),
			el(
				'p',
				null,
				pending
					? /* translators: %d: number of changes. */
					  sprintf( _n( '%d change to review', '%d changes to review', pending, 'mantar-beacon-answer-readiness' ), pending )
					: __( 'No changes to review.', 'mantar-beacon-answer-readiness' )
			),
			props.onOpen ? el( components.Button, { variant: 'secondary', onClick: props.onOpen }, __( 'Open Beacon panel', 'mantar-beacon-answer-readiness' ) ) : null
		);
	}

	function mount( node, props ) {
		var tree = el( Panel, props );
		if ( wp.element.createRoot ) {
			wp.element.createRoot( node ).render( tree );
		} else {
			wp.element.render( tree, node );
		}
	}

	window.beaconPanel = { Panel: Panel, PanelView: PanelView, Summary: Summary, mount: mount };
} )( window.wp, window.beaconPanelConfig || {} );

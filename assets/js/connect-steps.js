( function () {
	'use strict';
	var key = document.getElementById( 'beacon-key' );
	var consent = document.getElementById( 'beacon-consent' );
	var connect = document.getElementById( 'beacon-connect-submit' );
	if ( ! key || ! consent || ! connect || key.form !== consent.form ) return;

	var __ = window.wp.i18n.__;
	var form = key.form;
	form.classList.add( 'beacon-connect-steps' );
	var keyRow = key.closest( 'tr' );
	var consentRow = consent.closest( 'tr' );
	var connectRow = connect.closest( 'p' );
	var tools = document.createElement( 'p' );
	var title = document.createElement( 'h2' );
	var next = document.createElement( 'button' );
	var back = document.createElement( 'button' );
	title.setAttribute( 'aria-live', 'polite' );
	next.type = back.type = 'button';
	next.className = 'button button-primary';
	back.className = 'button button-secondary';
	next.textContent = __( 'Continue', 'mantar-beacon-answer-readiness' );
	back.textContent = __( 'Back', 'mantar-beacon-answer-readiness' );
	form.insertBefore( title, form.firstChild );
	form.insertBefore( tools, connectRow );
	tools.appendChild( next );
	tools.appendChild( back );

	function showConsent( review ) {
		title.textContent = review ? __( 'Review what this site sends', 'mantar-beacon-answer-readiness' ) : __( 'Enter your connection key', 'mantar-beacon-answer-readiness' );
		keyRow.hidden = next.hidden = review;
		consentRow.hidden = back.hidden = connectRow.hidden = ! review;
		consent.disabled = ! review;
		if ( review ) consent.focus();
	}

	next.addEventListener( 'click', function () {
		if ( key.reportValidity() ) showConsent( true );
	} );
	back.addEventListener( 'click', function () {
		showConsent( false );
		key.focus();
	} );
	form.addEventListener( 'submit', function ( event ) {
		if ( consent.disabled ) {
			event.preventDefault();
			if ( key.reportValidity() ) showConsent( true );
		}
	} );
	showConsent( false );
} )();

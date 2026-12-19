/**
 * Template Library → Starter Sites: Import / Export.
 *
 * Import: upload the .zip in small pieces → show what is inside → run the import in short steps.
 * Every step is one request, so a slow host never times out; a step that fails can be run again.
 */
( function () {
	'use strict';

	var cfg  = window.upwStarter;
	var root = document.getElementById( 'upw-ss' );
	if ( ! cfg || ! root ) { return; }

	var t        = cfg.i18n;
	var $        = function ( id ) { return document.getElementById( id ); };
	var intake   = $( 'upw-ss-import' );
	var preview  = $( 'upw-ss-preview' );
	var status   = $( 'upw-ss-status' );
	var busy     = false;

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( busy ) { e.preventDefault(); e.returnValue = ''; }
	} );

	/* ---------- helpers ---------- */

	/** el( 'p', { class: 'x' }, 'text', child… ) — text is always text, never HTML. */
	function el( tag, attrs ) {
		var n = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( k === 'on' ) {
				Object.keys( attrs.on ).forEach( function ( ev ) { n.addEventListener( ev, attrs.on[ ev ] ); } );
			} else if ( attrs[ k ] === true ) {
				n.setAttribute( k, '' );
			} else if ( attrs[ k ] !== false && attrs[ k ] != null ) {
				n.setAttribute( k, attrs[ k ] );
			}
		} );
		[].slice.call( arguments, 2 ).forEach( function add( c ) {
			if ( Array.isArray( c ) ) { c.forEach( add ); return; }
			if ( c == null || c === false ) { return; }
			n.appendChild( typeof c === 'object' ? c : document.createTextNode( c ) );
		} );
		return n;
	}

	function fill( s ) {
		var a = [].slice.call( arguments, 1 );
		return s.replace( /%(?:(\d)\$)?[sd]/g, function ( m, i ) { return i ? a[ i - 1 ] : a.shift(); } );
	}

	function show( box, kind, children ) {
		box.textContent = '';
		if ( children ) {
			box.appendChild( el( 'div', { 'class': 'notice notice-' + kind + ' inline' }, children ) );
		}
	}

	function progress( box, label, percent ) {
		box.textContent = '';
		box.appendChild( el( 'p', {}, label ) );
		box.appendChild( el( 'progress', percent == null ? {} : { max: 100, value: percent } ) );
	}

	function post( action, data, done ) {
		var body = new FormData();
		body.append( 'action', 'fw_starter_' + action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( data ).forEach( function ( k ) {
			if ( Array.isArray( data[ k ] ) ) {
				data[ k ].forEach( function ( v ) { body.append( k + '[]', v ); } );
			} else {
				body.append( k, data[ k ] );
			}
		} );
		fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.text(); } )
			.then( function ( txt ) {
				var r;
				try { r = JSON.parse( txt.slice( Math.max( 0, txt.indexOf( '{' ) ) ) ); } catch ( e ) { r = null; }
				if ( ! r ) { done( { message: t.failed, dead: true } ); return; }
				if ( ! r.success ) { done( { message: ( r.data && r.data.message ) || t.failed } ); return; }
				done( null, r.data || {} );
			} )
			.catch( function () { done( { message: t.failed, dead: true } ); } );
	}

	function checked( box, name ) {
		return [].map.call( box.querySelectorAll( 'input[name="' + name + '"]:checked:not(:disabled)' ), function ( i ) { return i.value; } );
	}

	/* ---------- upload ---------- */

	var file = $( 'upw-ss-file' );
	var drop = $( 'upw-ss-drop' );

	file.addEventListener( 'change', function () { if ( file.files[ 0 ] ) { upload( file.files[ 0 ] ); } } );
	[ 'dragover', 'dragleave', 'drop' ].forEach( function ( ev ) {
		drop.addEventListener( ev, function ( e ) {
			e.preventDefault();
			drop.classList.toggle( 'is-over', ev === 'dragover' );
			if ( ev === 'drop' && e.dataTransfer.files[ 0 ] ) { upload( e.dataTransfer.files[ 0 ] ); }
		} );
	} );

	function upload( f ) {
		if ( busy ) { return; }
		if ( ! /\.zip$/i.test( f.name ) ) { show( status, 'error', el( 'p', {}, t.notZip ) ); return; }
		var count = Math.max( 1, Math.ceil( f.size / cfg.piece ) );
		var job   = '';
		busy = true;
		file.disabled = true;

		( function next( i ) {
			progress( status, i + 1 === count ? t.checking : t.uploading, Math.round( 100 * i / count ) );
			post( 'upload', { index: i, count: count, job: job, piece: f.slice( i * cfg.piece, ( i + 1 ) * cfg.piece ) }, function ( err, r ) {
				if ( ! err && i + 1 < count ) { job = r.job; next( i + 1 ); return; }
				busy = false;
				file.disabled = false;
				file.value = '';
				if ( err ) { show( status, 'error', el( 'p', {}, err.message ) ); return; }
				status.textContent = '';
				choose( r );
			} );
		} )( 0 );
	}

	/* ---------- preview ---------- */

	function tick( name, value, label, on, note ) {
		return el( 'label', {}, el( 'input', { type: 'checkbox', name: name, value: value, checked: !! on } ), ' ', label, note ? el( 'em', {}, note ) : null );
	}

	function choose( r ) {
		intake.hidden = true;
		preview.hidden = false;
		preview.textContent = '';

		var h     = r.has;
		var parts = [];
		if ( h.look ) { parts.push( tick( 'parts', 'look', t.look, false, t.wholeSite ) ); }
		if ( h.header ) { parts.push( tick( 'parts', 'header', t.header, false, t.wholeSite ) ); }
		if ( h.menus ) { parts.push( tick( 'parts', 'menus', fill( t.menus, h.menus ), true ) ); }
		if ( h.forms ) { parts.push( tick( 'parts', 'forms', fill( t.forms, h.forms ), true ) ); }
		if ( h.posts ) { parts.push( tick( 'parts', 'posts', fill( t.posts, h.posts ), false ) ); }

		var fresh  = el( 'input', { type: 'radio', name: 'mode', value: 'fresh' } );
		var add    = el( 'input', { type: 'radio', name: 'mode', value: 'add', checked: true } );
		var modes  = el( 'fieldset', { 'class': 'upw-ss__modes' },
			el( 'label', {}, add, el( 'span', {}, el( 'strong', {}, t.modeAdd ), t.modeAddText ) ),
			el( 'label', {}, fresh, el( 'span', {}, el( 'strong', {}, t.modeFresh ), t.modeFreshText ) )
		);
		// Start fresh is the whole thing; adding to a site leaves its look alone.
		modes.addEventListener( 'change', function () {
			preview.querySelectorAll( 'input[name="parts"]' ).forEach( function ( i ) {
				if ( i.value === 'look' || i.value === 'header' || i.value === 'posts' ) { i.checked = fresh.checked; }
			} );
			if ( fresh.checked ) {
				preview.querySelectorAll( 'input[name="pages"]' ).forEach( function ( i ) { i.checked = true; } );
			}
		} );

		var exts = r.extensions.map( function ( x ) {
			return x.installed
				? tick( 'extensions', x.slug, fill( t.turnOn, x.name ), true )
				: el( 'p', {}, fill( t.notHere, x.name ), ' ', el( 'a', { href: cfg.extensions, target: '_blank' }, t.openExt ) );
		} );

		preview.appendChild( el( 'div', {},
			el( 'h3', {}, r.title ),
			el( 'p', { 'class': 'description' }, [ r.description, r.version ? fill( t.version, r.version ) : '' ].filter( Boolean ).join( ' · ' ) ),
			r.notes.length ? el( 'div', { 'class': 'notice notice-warning inline' }, r.notes.map( function ( n ) { return el( 'p', {}, n ); } ) ) : null,
			modes,
			el( 'div', { 'class': 'upw-ss__cols' },
				r.pages.length ? el( 'fieldset', {}, el( 'legend', {}, el( 'strong', {}, t.pages ) ), el( 'div', { 'class': 'upw-ss__list' },
					r.pages.map( function ( p ) {
						return tick( 'pages', p.key, p.title, true, [ p.front ? t.home : '', p.taken ? t.taken : '' ].filter( Boolean ).join( ', ' ) );
					} ) ) ) : null,
				el( 'div', {},
					parts.length ? el( 'fieldset', {}, el( 'legend', {}, el( 'strong', {}, t.also ) ), parts ) : null,
					exts.length ? el( 'fieldset', {}, el( 'legend', {}, el( 'strong', {}, t.needs ) ), exts ) : null,
					r.elements && r.elements.length ? el( 'p', { 'class': 'description' }, fill( t.elements, r.elements.map( function ( x ) { return x.name + ' (' + x.size + ')'; } ).join( ', ' ) ) ) : null,
					h.photos ? el( 'p', { 'class': 'description' }, fill( t.photos, h.photos ) ) : null
				)
			),
			el( 'p', { 'class': 'upw-ss__go' },
				el( 'button', { type: 'button', 'class': 'button button-primary', on: { click: function () {
					if ( fresh.checked && ! window.confirm( t.freshSure ) ) { return; }
					start( r.job, {
						start: 1,
						fresh: fresh.checked ? 1 : 0,
						pages: checked( preview, 'pages' ),
						parts: checked( preview, 'parts' ),
						extensions: checked( preview, 'extensions' )
					} );
				} } }, t.import ),
				' ',
				el( 'button', { type: 'button', 'class': 'button', on: { click: function () {
					post( 'cancel', { job: r.job }, function () {} );
					reset();
				} } }, t.cancel )
			)
		) );
		preview.querySelector( 'input[name="mode"]' ).focus();
	}

	function reset() {
		preview.hidden = true;
		preview.textContent = '';
		intake.hidden = false;
		status.textContent = '';
	}

	/* ---------- running ---------- */

	function start( job, choices ) {
		preview.querySelectorAll( 'input, button' ).forEach( function ( i ) { i.disabled = true; } );
		busy = true;
		progress( status, t.keepOpen, 0 );
		var fails = 0;

		( function step( data ) {
			data.job = job;
			post( 'run', data, function ( err, r ) {
				if ( err && err.dead && ++fails < 4 ) {
					// The request died (time, memory): the job carries on from where it was.
					window.setTimeout( function () { step( fails === 1 && data.start ? data : {} ); }, 2500 );
					return;
				}
				if ( err ) { busy = false; failed( job, err.message, choices ); return; }
				if ( r.done ) { busy = false; finished( r.result ); return; }
				fails = 0;
				progress( status, r.label + ' ' + t.keepOpen, r.percent );
				window.setTimeout( function () { step( {} ); }, r.wait ? 3000 : 50 );
			} );
		} )( choices );
	}

	function failed( job, message, choices ) {
		// A refused choice (nothing ticked) is the person's to fix; anything else can be run again or undone.
		show( status, 'error', [
			el( 'p', {}, message ),
			el( 'p', {},
				el( 'button', { type: 'button', 'class': 'button', on: { click: function () { start( job, choices ); } } }, t.again ), ' ',
				el( 'button', { type: 'button', 'class': 'button', on: { click: function () { undo( job, status, true ); } } }, t.undoPart )
			)
		] );
		preview.querySelectorAll( 'input, button' ).forEach( function ( i ) { i.disabled = false; } );
	}

	function finished( r ) {
		preview.hidden = true;
		show( status, 'success', [
			el( 'p', {}, el( 'strong', {}, r.status === 'draft' && r.pages.length ? t.doneDraft : t.done ) ),
			r.layouts ? el( 'p', {}, t.layoutsOff ) : null,
			r.warnings.length ? el( 'ul', { 'class': 'upw-ss__notes' }, r.warnings.map( function ( w ) { return el( 'li', {}, w ); } ) ) : null,
			r.pages.length ? el( 'ul', { 'class': 'upw-ss__pages' }, r.pages.map( function ( p ) {
				return el( 'li', {}, p.title, ' ', el( 'a', { href: p.view, target: '_blank' }, t.view ), ' · ', el( 'a', { href: p.edit }, t.edit ) );
			} ) ) : null,
			el( 'p', {},
				el( 'a', { 'class': 'button button-primary', href: r.home, target: '_blank' }, t.viewSite ), ' ',
				el( 'button', { type: 'button', 'class': 'button', on: { click: function () { undo( r.id, status ); } } }, t.undo )
			)
		] );
	}

	function undo( job, box, sure ) {
		if ( ! sure && ! window.confirm( t.undoSure ) ) { return; }
		busy = true;
		progress( box, t.undoing );
		post( 'undo', { job: job }, function ( err, r ) {
			busy = false;
			if ( err ) { show( box, 'error', el( 'p', {}, err.message ) ); return; }
			show( box, 'success', [
				el( 'p', {}, t.undone ),
				r.kept.length ? el( 'p', {}, t.kept ) : null,
				r.kept.length ? el( 'ul', { 'class': 'upw-ss__notes' }, r.kept.map( function ( k ) { return el( 'li', {}, k ); } ) ) : null
			] );
			var b = root.querySelector( '[data-undo="' + job + '"]' );
			if ( b ) { b.closest( 'li' ).remove(); }
			if ( box === status ) { preview.hidden = true; intake.hidden = false; }
		} );
	}

	root.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( '[data-undo]' );
		if ( b && ! busy ) { undo( b.getAttribute( 'data-undo' ), $( 'upw-ss-undo-status' ) ); }
		var a = e.target.closest( '[data-all]' );
		if ( a ) {
			$( 'upw-ss-export' ).querySelectorAll( 'input[name="pages[]"]' ).forEach( function ( i ) { i.checked = a.getAttribute( 'data-all' ) === '1'; } );
		}
	} );

	/* ---------- export ---------- */

	$( 'upw-ss-export' ).addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var form = e.target;
		var box  = $( 'upw-ss-export-status' );
		var btn  = form.querySelector( '[type="submit"]' );
		btn.disabled = true;
		progress( box, t.exporting );
		post( 'export', {
			title: form.elements.title.value,
			description: form.elements.description.value,
			pages: checked( form, 'pages[]' ),
			parts: checked( form, 'parts[]' )
		}, function ( err, r ) {
			btn.disabled = false;
			if ( err ) { show( box, 'error', el( 'p', {}, err.message ) ); return; }
			show( box, 'success', [
				el( 'p', {}, fill( t.exported, r.file, r.size ), ' ', el( 'a', { href: r.url }, t.download ) ),
				r.warnings.length ? el( 'p', {}, el( 'strong', {}, t.know ) ) : null,
				r.warnings.length ? el( 'ul', { 'class': 'upw-ss__notes' }, r.warnings.map( function ( w ) { return el( 'li', {}, w ); } ) ) : null
			] );
			window.location.href = r.url;
		} );
	} );
} )();

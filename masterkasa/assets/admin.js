/**
 * MasterKasa: screen behaviour without a build step. The script has no strings of its own: texts come from PHP.
 * - forms with data-masterkasa-confirm are submitted only after consent in the browser dialog;
 * - a form with data-masterkasa-dirty-guard warns about leaving the page with unsaved changes;
 * - in the payment methods table, "Details" shows the field for the selected means of payment;
 * - product quick edit fills in the current MasterKasa details.
 */
( function () {
	'use strict';
	var each = function ( selector, fn, root ) {
		Array.prototype.forEach.call( ( root || document ).querySelectorAll( selector ), fn );
	};

	each( 'form[data-masterkasa-confirm]', function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			var text = form.getAttribute( 'data-masterkasa-confirm' );
			if ( text && ! window.confirm( text ) ) {
				event.preventDefault();
			}
		} );
	} );

	each( 'form[data-masterkasa-dirty-guard]', function ( form ) {
		var dirty = false;
		var mark = function () {
			dirty = true;
		};
		form.addEventListener( 'input', mark );
		form.addEventListener( 'change', mark );
		form.addEventListener( 'submit', function () {
			dirty = false;
		} );
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( dirty ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	} );

	each( 'tr[data-masterkasa-method]', function ( row ) {
		var select = row.querySelector( 'select[data-masterkasa-means]' );
		if ( ! select ) {
			return;
		}
		var sync = function () {
			each( '[data-masterkasa-for]', function ( el ) {
				el.hidden = el.getAttribute( 'data-masterkasa-for' ) !== select.value;
			}, row );
		};
		select.addEventListener( 'change', sync );
	} );

	var list = document.getElementById( 'the-list' );
	if ( list && document.querySelector( '.masterkasa-quick-edit' ) ) {
		list.addEventListener( 'click', function ( event ) {
			var link = event.target.closest ? event.target.closest( 'button.editinline, a.editinline' ) : null;
			if ( ! link ) {
				return;
			}
			var row = link.closest( 'tr' );
			var id = row && row.id ? row.id.replace( 'post-', '' ) : '';
			window.setTimeout( function () {
				var data = document.getElementById( 'inline_' + id );
				var edit = document.getElementById( 'edit-' + id );
				if ( ! data || ! edit ) {
					return;
				}
				[ '_masterkasa_uktzed', '_masterkasa_excise_kind' ].forEach( function ( key ) {
					var src = data.querySelector( '.masterkasa' + key );
					var dst = edit.querySelector( '[name="' + key + '"]' );
					if ( src && dst ) {
						dst.value = src.textContent;
					}
				} );
			}, 0 );
		} );
	}
} )();

/**
 * Excise stamps in the order meta box: a separate form to admin-post.php, not the order form.
 */
( function () {
	'use strict';
	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-post]' ), function ( box ) {
		var button = box.querySelector( '[data-masterkasa-submit]' );
		if ( ! button ) {
			return;
		}
		button.addEventListener( 'click', function () {
			var form = document.createElement( 'form' );
			form.method = 'post';
			form.action = box.getAttribute( 'data-masterkasa-post' );
			var add = function ( name, value ) {
				var input = document.createElement( 'input' );
				input.type = 'hidden';
				input.name = name;
				input.value = value;
				form.appendChild( input );
			};
			add( 'action', box.getAttribute( 'data-action' ) );
			add( '_wpnonce', box.getAttribute( 'data-nonce' ) );
			add( 'receipt', box.getAttribute( 'data-receipt' ) );
			if ( box.getAttribute( 'data-back' ) ) {
				add( 'masterkasa_back', box.getAttribute( 'data-back' ) );
			}
			Array.prototype.forEach.call( box.querySelectorAll( 'textarea[data-line]' ), function ( area ) {
				add( 'labels[' + area.getAttribute( 'data-line' ) + ']', area.value );
			} );
			document.body.appendChild( form );
			form.submit();
		} );
	} );
} )();

/**
 * KATOTTG suggestions (REST masterkasa/v1/katottg, 250 ms pause, from 2 characters), shift journal
 * of the active register (REST masterkasa/v1/shifts), copying the bookkeeper token, opening the KEP help.
 */
( function () {
	'use strict';
	var esc = function ( s ) {
		var d = document.createElement( 'div' );
		d.textContent = null === s || undefined === s ? '' : String( s );
		return d.innerHTML;
	};

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-katottg]' ), function ( box ) {
		var input = box.querySelector( '[data-katottg-search]' );
		var code = box.querySelector( '[data-katottg-code]' );
		var list = box.querySelector( '[data-katottg-list]' );
		if ( ! input || ! code || ! list ) {
			return;
		}
		var texts = JSON.parse( box.getAttribute( 'data-texts' ) || '{}' );
		var timer = null;
		var show = function ( html ) {
			list.innerHTML = html;
		};
		input.addEventListener( 'input', function () {
			window.clearTimeout( timer );
			var q = input.value.trim();
			if ( q.length < 2 ) {
				show( '' );
				return;
			}
			timer = window.setTimeout( function () {
				show( '<li>' + esc( texts.searching ) + '</li>' );
				var url = box.getAttribute( 'data-masterkasa-katottg' );
				url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'q=' + encodeURIComponent( q );
				fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': box.getAttribute( 'data-nonce' ) } } )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( data ) {
						var hits = data && data.hits ? data.hits : [];
						if ( ! hits.length ) {
							show( '<li>' + esc( data && data.error ? data.error : texts.none ) + '</li>' );
							return;
						}
						show(
							hits
								.map( function ( h ) {
									var cat = texts.cats && texts.cats[ h.category ] ? texts.cats[ h.category ] + ' ' : '';
									return '<li><button type="button" class="button-link" data-code="' + esc( h.code ) + '" data-name="' + esc( h.name ) + '">' + esc( cat + h.name ) + '</button>' + ( h.path ? ' <span class="description">' + esc( h.path ) + '</span>' : '' ) + '</li>';
								} )
								.join( '' )
						);
					} )
					.catch( function () {
						show( '<li>' + esc( texts.none ) + '</li>' );
					} );
			}, 250 );
		} );
		list.addEventListener( 'click', function ( ev ) {
			var b = ev.target.closest ? ev.target.closest( 'button[data-code]' ) : null;
			if ( ! b ) {
				return;
			}
			code.value = b.getAttribute( 'data-code' );
			input.value = b.getAttribute( 'data-name' );
			show( '<li>' + esc( String( texts.chosen || '%s' ).replace( '%s', code.value ) ) + '</li>' );
		} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-shifts]' ), function ( box ) {
		var t = JSON.parse( box.getAttribute( 'data-texts' ) || '{}' );
		var money = function ( kop ) {
			var n = parseInt( kop || '0', 10 );
			return ( n / 100 ).toFixed( 2 );
		};
		var report = function ( shiftId ) {
			return '<form method="post" action="' + esc( box.getAttribute( 'data-post' ) ) + '" style="display:inline"><input type="hidden" name="action" value="masterkasa_report"><input type="hidden" name="_wpnonce" value="' + esc( box.getAttribute( 'data-report-nonce' ) ) + '"><input type="hidden" name="register" value="' + esc( box.getAttribute( 'data-register' ) ) + '"><input type="hidden" name="shift" value="' + esc( shiftId || '' ) + '"><button type="submit" class="button button-small">' + esc( shiftId ? t.z : t.x ) + '</button></form>';
		};
		fetch( box.getAttribute( 'data-masterkasa-shifts' ), { credentials: 'same-origin', headers: { 'X-WP-Nonce': box.getAttribute( 'data-nonce' ) } } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( data ) {
				if ( ! data || ! data.ok ) {
					box.innerHTML = '<p>' + esc( t.failed ) + '</p>';
					return;
				}
				if ( ! data.shifts.length ) {
					box.innerHTML = '<p>' + esc( t.none ) + '</p>';
					return;
				}
				var rows = data.shifts.map( function ( s ) {
					var view = 'closed' === s.status && s.id ? report( s.id ) : 'open' === s.status ? report( '' ) : '—';
					var ret = '0' === s.returnsKop ? '—' : '−' + money( s.returnsKop );
					return '<tr data-shift="' + esc( s.status ) + '"><td>' + esc( s.openedText ) + '</td><td>' + esc( s.closedText ) + '</td><td>' + view + '</td><td class="num">' + esc( money( s.salesKop ) ) + '</td><td class="num">' + esc( ret ) + '</td><td>№ ' + esc( s.number || '—' ) + ' · ' + esc( 'open' === s.status ? t.open : t.shut ) + '</td></tr>';
				} );
				box.innerHTML = '<table class="widefat striped" style="max-width:960px"><thead><tr><th>' + esc( t.opened ) + '</th><th>' + esc( t.closed ) + '</th><th>' + esc( t.view ) + '</th><th class="num">' + esc( t.sales ) + ', ' + esc( t.currency ) + '</th><th class="num">' + esc( t.returns ) + ', ' + esc( t.currency ) + '</th><th>' + esc( t.shift ) + '</th></tr></thead><tbody>' + rows.join( '' ) + '</tbody></table>';
			} )
			.catch( function () {
				box.innerHTML = '<p>' + esc( t.failed ) + '</p>';
			} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-copy]' ), function ( btn ) {
		btn.addEventListener( 'click', function () {
			var src = document.querySelector( '[data-masterkasa-copy-source]' );
			if ( ! src ) {
				return;
			}
			var done = function () {
				btn.textContent = btn.getAttribute( 'data-copied' );
			};
			var fail = function () {
				src.select();
				btn.insertAdjacentHTML( 'afterend', ' <span class="description">' + esc( btn.getAttribute( 'data-failed' ) ) + '</span>' );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( src.value ).then( done, fail );
			} else {
				fail();
			}
		} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-open-help]' ), function ( a ) {
		a.addEventListener( 'click', function () {
			var help = document.getElementById( 'masterkasa-kep-help' );
			if ( help ) {
				help.open = true;
			}
		} );
	} );
} )();

/**
 * Status polling through REST masterkasa/v1/status (journal: 5000 ms, card: 2000 → 5000 ms,
 * Overview: 4000 ms; only while the tab is visible), receipt QR (REST masterkasa/v1/receipts/<id>/qr),
 * return receipt confirmation, copying a link, custom period of the journal.
 */
( function () {
	'use strict';
	var IN_FLIGHT = [ 'PENDING', 'SUBMITTED', 'RECONCILE', 'WAITING_SHIFT' ];
	var errorText = ( window.masterkasaAdmin && window.masterkasaAdmin.pollError ) || '';

	// The user is already leaving the page (link, form, address): polling does not reload it over
	// the started navigation and no longer calls REST.
	var leaving = false;
	window.addEventListener( 'beforeunload', function () {
		leaving = true;
	} );
	window.addEventListener( 'pagehide', function () {
		leaving = true;
	} );
	window.addEventListener( 'pageshow', function () {
		leaving = false;
	} );
	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-status]' ), function ( box ) {
		var scope = box.getAttribute( 'data-scope' );
		var ids = ( box.getAttribute( 'data-ids' ) || '' ).split( ',' ).filter( Boolean );
		var known = {};
		if ( 'card' === scope && ids.length ) {
			known[ ids[ 0 ] ] = box.getAttribute( 'data-status' );
			if ( IN_FLIGHT.indexOf( known[ ids[ 0 ] ] ) === -1 ) {
				return;
			}
		}
		if ( 'journal' === scope && ! ids.length ) {
			return;
		}
		var delay = 'card' === scope ? 2000 : parseInt( box.getAttribute( 'data-every' ) || '5000', 10 );
		var setup = box.getAttribute( 'data-setup' );
		var waiting = box.getAttribute( 'data-waiting' );
		var tick = function () {
			if ( leaving ) {
				return;
			}
			if ( document.visibilityState !== 'visible' ) {
				window.setTimeout( tick, delay );
				return;
			}
			var url = box.getAttribute( 'data-masterkasa-status' );
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'ids=' + encodeURIComponent( ids.join( ',' ) );
			fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': box.getAttribute( 'data-nonce' ) } } )
				.then( function ( r ) {
					if ( ! r.ok ) {
						throw new Error( String( r.status ) );
					}
					return r.json();
				} )
				.then( function ( data ) {
					var changed = false;
					if ( 'overview' === scope ) {
						// A single reload: the setup changed its state or the queue became empty. The page is not reloaded
						// for every issued receipt: after a loss of access the queue is issued one receipt
						// at a time, and the Overview would reload over and over.
						changed = data.setup !== setup || ( parseInt( waiting, 10 ) > 0 && 0 === parseInt( data.waiting, 10 ) );
					} else {
						ids.forEach( function ( id ) {
							var now = data.statuses && data.statuses[ id ];
							if ( 'card' === scope ? now !== known[ id ] : now && IN_FLIGHT.indexOf( now ) === -1 ) {
								changed = true;
							}
						} );
					}
					if ( leaving ) {
						return;
					}
					if ( changed ) {
						window.location.reload();
						return;
					}
					if ( 'card' === scope ) {
						delay = Math.min( 5000, delay + 1000 );
					}
					window.setTimeout( tick, delay );
				} )
				.catch( function () {
					box.innerHTML = '<p class="description">' + ( box.getAttribute( 'data-error' ) || errorText ) + '</p>';
				} );
		};
		window.setTimeout( tick, delay );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-qr]' ), function ( wrap ) {
		var g = wrap.querySelector( '.masterkasa-tape-qr' );
		var label = wrap.querySelector( '.masterkasa-tape-qr-label' );
		var svgNs = 'http://www.w3.org/2000/svg';
		var link = function ( href, child ) {
			if ( ! href ) {
				return child;
			}
			var a = document.createElementNS( svgNs, 'a' );
			a.setAttribute( 'href', href );
			a.setAttribute( 'target', '_blank' );
			a.setAttribute( 'rel', 'noopener noreferrer' );
			a.appendChild( child );
			return a;
		};
		var fallback = function () {
			var href = wrap.getAttribute( 'data-fallback' );
			if ( g ) {
				g.parentNode.removeChild( g );
			}
			if ( label && href ) {
				var parent = label.parentNode;
				parent.replaceChild( link( href, label.cloneNode( true ) ), label );
			}
		};
		fetch( wrap.getAttribute( 'data-masterkasa-qr' ), { credentials: 'same-origin', headers: { 'X-WP-Nonce': wrap.getAttribute( 'data-nonce' ) } } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( data ) {
				if ( ! data || ! data.ok || ! g ) {
					fallback();
					return;
				}
				var rect = g.querySelector( 'rect' );
				var img = document.createElementNS( svgNs, 'image' );
				img.setAttribute( 'x', rect.getAttribute( 'x' ) );
				img.setAttribute( 'y', rect.getAttribute( 'y' ) );
				img.setAttribute( 'width', rect.getAttribute( 'width' ) );
				img.setAttribute( 'height', rect.getAttribute( 'height' ) );
				img.setAttribute( 'href', data.image );
				img.setAttribute( 'class', 'masterkasa-qr-image' );
				g.appendChild( link( data.href, img ) );
				if ( label ) {
					label.textContent = 'public' === data.target ? wrap.getAttribute( 'data-public' ) : wrap.getAttribute( 'data-dps' );
				}
			} )
			.catch( fallback );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( 'a[data-masterkasa-confirm-link]' ), function ( a ) {
		a.addEventListener( 'click', function ( ev ) {
			if ( ! window.confirm( a.getAttribute( 'data-masterkasa-confirm-link' ) ) ) {
				ev.preventDefault();
			}
		} );
	} );

	// A button that must not be pressed twice (Kasa invoice: the server has no repeat protection, the plugin provides it).
	Array.prototype.forEach.call( document.querySelectorAll( 'input[data-masterkasa-once]' ), function ( btn ) {
		if ( ! btn.form ) {
			return;
		}
		btn.form.addEventListener( 'submit', function () {
			window.setTimeout( function () {
				btn.disabled = true;
			}, 0 );
		} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-copy-text]' ), function ( btn ) {
		btn.addEventListener( 'click', function () {
			var text = btn.getAttribute( 'data-masterkasa-copy-text' );
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then(
					function () {
						btn.textContent = btn.getAttribute( 'data-copied' );
					},
					function () {
						window.prompt( '', text );
					}
				);
			} else {
				window.prompt( '', text );
			}
		} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '[data-masterkasa-range]' ), function ( sel ) {
		sel.addEventListener( 'change', function () {
			Array.prototype.forEach.call( document.querySelectorAll( '.masterkasa-range-custom' ), function ( el ) {
				el.hidden = 'custom' !== sel.value;
			} );
		} );
	} );
} )();

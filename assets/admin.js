/**
 * PurchaseDesk admin behaviour.
 *
 * Dependency-free and defensive: every block feature-detects its own markup and
 * no-ops when absent, so this one file is safe to enqueue on every plugin
 * screen. Nothing here is required for the plugin to work — the server handles
 * every action; this only removes friction.
 */
( function () {
	'use strict';

	var config = window.purchasedeskAdmin || {};
	var i18n = config.i18n || {};

	/**
	 * Confirm before a destructive submit. The server still verifies the nonce
	 * and capability — this only guards against a mis-click.
	 */
	document.addEventListener( 'click', function ( event ) {
		var trigger = event.target.closest( '.pdwc-wrap button.delete, .pdwc-wrap .button-link.delete' );
		if ( ! trigger ) {
			return;
		}

		var message = trigger.getAttribute( 'data-pdwc-confirm' ) || i18n.confirmDelete;
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );

	/**
	 * "Receive all" — fill every receive box with what is still outstanding.
	 * Each input already carries its remaining quantity as max/placeholder, so
	 * the button is pure convenience over data the server sent.
	 */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-pdwc-receive-all]' );
		if ( ! button ) {
			return;
		}

		event.preventDefault();

		var inputs = document.querySelectorAll( '.pdwc-wrap input[name^="receive["]' );
		Array.prototype.forEach.call( inputs, function ( input ) {
			var remaining = input.getAttribute( 'max' );
			if ( remaining ) {
				input.value = remaining;
			}
		} );
	} );

	/**
	 * Read typed money the way the SERVER does (Support\Number::read()): with both
	 * marks the last is the decimal one; the mark that is not the shop's decimal
	 * mark groups thousands only in the shape grouping has. NaN when it is not one
	 * number.
	 */
	function readMoney( text ) {
		var dec = config.decimalSep || '.';
		var raw = text.trim();

		if ( '.' !== dec && ',' !== dec ) {
			raw = raw.split( dec ).join( '.' );
			dec = '.';
		}

		raw = raw.replace( /^[1-9]\d{0,2}(?:[\s\u2019']\d{3})+(?=[.,]|$)/, function ( found ) {
			return found.replace( /\D/g, '' );
		} );

		function grouped( part, mark ) {
			return new RegExp( '^[1-9]\\d{0,2}(?:\\' + mark + '\\d{3})+$' ).test( part );
		}

		var comma = raw.lastIndexOf( ',' );
		var dot = raw.lastIndexOf( '.' );
		var mark = comma > dot ? ',' : '.';
		var bits = raw.split( mark );

		if ( comma > -1 && dot > -1 ) {
			if ( 2 !== bits.length || ! grouped( bits[ 0 ], ',' === mark ? '.' : ',' ) ) {
				return NaN;
			}
			raw = bits[ 0 ].replace( /[.,]/g, '' ) + '.' + bits[ 1 ];
		} else if ( ( bits.length > 2 || mark !== dec ) && grouped( raw, mark ) ) {
			raw = bits.join( '' );
		} else if ( 2 === bits.length ) {
			raw = bits.join( '.' );
		}

		return /^(\d+\.?\d*|\.\d+)$/.test( raw ) ? parseFloat( raw ) : NaN;
	}

	/**
	 * A field of the order as a number. A number input's value is dot-decimal in
	 * every shop, so it never goes through the shop's marks. An empty cost keeps
	 * the recorded one on save, so it reads as the canonical data-pdwc-cost.
	 */
	function readNumber( input ) {
		if ( ! input ) {
			return NaN;
		}

		var raw = input.value.trim();

		if ( 'number' === input.type || '' === raw ) {
			return parseFloat( raw || input.getAttribute( 'data-pdwc-cost' ) );
		}

		return readMoney( raw );
	}

	/** Format a number the way the store shows money, so the two never disagree. */
	function formatMoney( value ) {
		var decimals = ( config.decimals === undefined ) ? 2 : config.decimals;
		var fixed = ( isNaN( value ) ? 0 : value ).toFixed( decimals );
		var parts = fixed.split( '.' );

		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, config.thousandSep || ',' );

		var joined = parts.join( config.decimalSep || '.' );
		var format = config.priceFormat || '%1$s%2$s';

		return format
			.replace( '%1$s', config.currency || '' )
			.replace( '%2$s', joined );
	}

	/**
	 * Keep the running line total honest while quantities and costs are edited,
	 * so the buyer sees the order value before saving.
	 */
	function refreshTotal() {
		var rows = document.querySelectorAll( '.pdwc-wrap tr[data-pdwc-line]' );
		var target = document.querySelector( '[data-pdwc-order-total]' );
		if ( ! rows.length || ! target ) {
			return;
		}

		var total = 0;
		Array.prototype.forEach.call( rows, function ( row ) {
			var qty = readNumber( row.querySelector( 'input[name^="qty["]' ) );
			var cost = readNumber( row.querySelector( 'input[name^="cost["]' ) );
			if ( ! isNaN( qty ) && ! isNaN( cost ) ) {
				total += qty * cost;
			}
		} );

		target.innerHTML = formatMoney( total );

		// Goods plus freight and duty, shown only while there is a bill to add.
		var extraInput = document.querySelector( '[data-pdwc-extra]' );
		var landed = document.querySelector( '[data-pdwc-landed-total]' );
		if ( extraInput && landed ) {
			var extra = readNumber( extraInput );
			landed.parentNode.hidden = ! ( extra > 0 );
			landed.innerHTML = formatMoney( total + ( extra > 0 ? extra : 0 ) );
		}
	}

	document.addEventListener( 'input', function ( event ) {
		if ( event.target.closest( '.pdwc-wrap tr[data-pdwc-line], .pdwc-wrap [data-pdwc-extra]' ) ) {
			refreshTotal();
		}
	} );

	/* ------------------------------------------------------------------ *
	 * The order form: one form, many buttons
	 * ------------------------------------------------------------------ */

	( function () {
		var form = document.querySelector( '[data-pdwc-order-form]' );
		if ( ! form ) {
			return;
		}

		// Enter in the add-a-product box adds it; elsewhere Enter saves the order.
		form.addEventListener( 'keydown', function ( event ) {
			var add = event.target.closest( '[data-pdwc-add]' );
			if ( add && 'Enter' === event.key && 'INPUT' === event.target.tagName ) {
				event.preventDefault();
				add.querySelector( 'button[formaction]' ).click();
			}
		} );

		// data-pdwc-saved is what the order holds; a field that says otherwise has
		// been typed in, scanned into or filled.
		function changed( field ) {
			return field.value !== field.getAttribute( 'data-pdwc-saved' );
		}

		// Of a long order only the lines that were touched are posted: PHP takes
		// 1000 fields and drops the rest. The server reads a line that is not there
		// as unchanged.
		form.addEventListener( 'formdata', function ( event ) {
			Array.prototype.forEach.call( form.querySelectorAll( 'tr[data-pdwc-line] [data-pdwc-saved]' ), function ( field ) {
				if ( ! changed( field ) ) {
					event.formData.delete( field.name );
				}
			} );
		} );

		// Every button saves what was typed. A link away from the page does not,
		// so the browser asks first.
		var leaving = false;
		document.addEventListener( 'submit', function ( event ) {
			var opener = event.submitter;
			leaving = ! opener || '_blank' !== opener.getAttribute( 'formtarget' );
		} );
		window.addEventListener( 'pageshow', function () {
			leaving = false;
		} );
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( ! leaving && Array.prototype.some.call( form.querySelectorAll( '[data-pdwc-saved]' ), changed ) ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	} )();

	/**
	 * A page the browser kept whole and shows again with Back has done its work
	 * already, and the server would refuse it: fetch it as it is now.
	 */
	( function () {
		var sent = false;
		document.addEventListener( 'submit', function ( event ) {
			var opener = event.submitter;
			if ( event.target.querySelector( '[name="pdwc_form"]' ) && ( ! opener || '_blank' !== opener.getAttribute( 'formtarget' ) ) ) {
				sent = true;
			}
		} );
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted && sent ) {
				window.location.reload();
			}
		} );
	} )();

	/**
	 * Stock adjustments: a reason that has a direction of its own sets the
	 * direction box and locks it. (Locked, it is not posted; the server derives
	 * the same direction from the reason.) Any other asks for a choice.
	 */
	( function () {
		var reason = document.getElementById( 'pdwc-adj-reason' );
		var direction = document.getElementById( 'pdwc-adj-dir' );
		if ( ! reason || ! direction ) {
			return;
		}

		function follow() {
			var way = reason.options[ reason.selectedIndex ].getAttribute( 'data-direction' );
			if ( way ) {
				direction.value = way;
			} else if ( direction.disabled ) {
				direction.value = '';
			}
			direction.disabled = !! way;
			direction.required = ! way;
		}

		reason.addEventListener( 'change', follow );
		window.addEventListener( 'pageshow', follow );
		follow();
	} )();

	/* ------------------------------------------------------------------ *
	 * Product picker
	 *
	 * Replaces "type an exact product ID" with a real search. The hidden
	 * companion input carries the chosen id; the server still resolves the
	 * typed text when JavaScript is off, so this is an accelerator, never a
	 * requirement.
	 * ------------------------------------------------------------------ */

	/**
	 * Say something to a screen reader. Falls back to silence rather than
	 * throwing when wp.a11y is not enqueued.
	 */
	function announce( message ) {
		if ( ! message ) {
			return;
		}
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}
	}

	/**
	 * Escape for BOTH text and attribute positions.
	 *
	 * The old version set textContent on a detached div and read innerHTML back.
	 * That escapes < > and &, but a browser does not escape " or ' when
	 * serializing text — and this function's output is concatenated into
	 * attributes (src, data-id, data-cost). Today's values are ints, floats and
	 * a sanitized filename so nothing escapes, but "safe because of what the
	 * caller happens to pass" is not an escaper.
	 */
	function esc( value ) {
		return String( null === value || undefined === value ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function resultsBox( input ) {
		var box = input.parentNode.querySelector( '.pdwc-search-results' );
		return box || null;
	}

	function closeResults( box ) {
		if ( box ) {
			box.hidden = true;
			box.innerHTML = '';
		}
	}

	function renderResults( box, rows ) {
		if ( ! rows.length ) {
			box.innerHTML = '<div class="pdwc-search-empty">' + esc( i18n.noResults ) + '</div>';
			box.hidden = false;
			return;
		}

		var html = rows
			.map( function ( row ) {
				var meta = [];
				if ( row.sku ) {
					meta.push( esc( row.sku ) );
				}
				if ( row.barcode && row.barcode !== row.sku ) {
					meta.push( esc( row.barcode ) );
				}
				meta.push(
					row.stock === null || row.stock === undefined
						? esc( i18n.noStock )
						: esc( row.stock ) + ' ' + esc( i18n.inStock )
				);

				// Already on its way. Without this the picker says "12 in stock"
				// and stays silent about the 200 arriving on Thursday, which is
				// exactly how the same thing gets ordered twice.
				if ( row.on_order ) {
					meta.push( esc( row.on_order ) + ' ' + esc( i18n.onOrder ) );
				}

				if ( row.supplier ) {
					meta.push( esc( row.supplier ) );
				}

				// Recognition beats reading when names are near-identical.
				var thumb = row.thumb
					? '<img src="' + esc( row.thumb ) + '" alt="" width="32" height="32" loading="lazy" />'
					: '<span class="pdwc-hit-nothumb" aria-hidden="true"></span>';

				return (
					'<button type="button" class="pdwc-search-hit" data-id="' +
					esc( row.id ) +
					'" data-cost="' +
					esc( row.cost === null ? '' : row.cost ) +
					'">' +
					thumb +
					'<span class="pdwc-hit-body"><strong>' +
					esc( row.name ) +
					'</strong><span>' +
					meta.join( ' · ' ) +
					'</span></span></button>'
				);
			} )
			.join( '' );

		box.innerHTML = html;
		box.hidden = false;
	}

	var searchTimer = null;

	document.addEventListener( 'input', function ( event ) {
		var input = event.target.closest( '.pdwc-product-search' );
		if ( ! input || ! config.ajaxUrl ) {
			return;
		}

		// A new keystroke invalidates any id chosen a moment ago, or the form
		// would submit yesterday's product with today's text.
		var hidden = input.parentNode.querySelector( '.pdwc-product-id' );
		if ( hidden ) {
			hidden.value = '';
		}

		var box = resultsBox( input );
		var term = input.value.trim();

		if ( ! box ) {
			return;
		}

		if ( term.length < 2 ) {
			closeResults( box );
			return;
		}

		window.clearTimeout( searchTimer );
		searchTimer = window.setTimeout( function () {
			var url =
				config.ajaxUrl +
				'?action=' +
				encodeURIComponent( config.action ) +
				'&nonce=' +
				encodeURIComponent( config.nonce ) +
				'&term=' +
				encodeURIComponent( term );

			window
				.fetch( url, { credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					if ( ! payload || ! payload.success ) {
						closeResults( box );
						return;
					}
					var found = payload.data.results || [];
					renderResults( box, found );
					announce(
						found.length
							? String( found.length ) + ' ' + ( i18n.resultsFound || '' )
							: ( i18n.noResults || '' )
					);
				} )
				.catch( function () {
					closeResults( box );
				} );
		}, 250 );
	} );

	document.addEventListener( 'click', function ( event ) {
		var hit = event.target.closest( '.pdwc-search-hit' );

		if ( hit ) {
			event.preventDefault();

			var wrap = hit.closest( '.pdwc-inline-form, td, .pdwc-card' ) || document;
			var input = wrap.querySelector( '.pdwc-product-search' );
			var hidden = wrap.querySelector( '.pdwc-product-id' );

			if ( input ) {
				input.value = hit.querySelector( 'strong' ).textContent;
			}
			if ( hidden ) {
				hidden.value = hit.getAttribute( 'data-id' );
			}

			closeResults( hit.closest( '.pdwc-search-results' ) );
			return;
		}

		// Clicking anywhere else dismisses an open list.
		if ( ! event.target.closest( '.pdwc-product-search' ) ) {
			Array.prototype.forEach.call(
				document.querySelectorAll( '.pdwc-search-results' ),
				closeResults
			);
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key ) {
			Array.prototype.forEach.call(
				document.querySelectorAll( '.pdwc-search-results' ),
				closeResults
			);
		}
	} );

	/* ------------------------------------------------------------------ *
	 * Scan to receive
	 *
	 * A barcode scanner is just a keyboard that types fast and presses Enter.
	 * Match the code against the lines already on this order and bump that
	 * line's receive box by one — no round-trip, because everything needed is
	 * already in the page.
	 * ------------------------------------------------------------------ */

	function feedback( element, message, ok ) {
		var note = document.querySelector( '[data-pdwc-scan-note]' );
		if ( ! note ) {
			return;
		}
		note.textContent = message;
		note.className = ok ? 'pdwc-scan-ok' : 'pdwc-scan-bad';
		announce( message );
		element.select();
	}

	document.addEventListener( 'keydown', function ( event ) {
		var scan = event.target.closest( '[data-pdwc-scan]' );
		if ( ! scan || 'Enter' !== event.key ) {
			return;
		}

		// Enter in the scan box must not submit the receiving form.
		event.preventDefault();

		var code = scan.value.trim();
		if ( ! code ) {
			return;
		}

		var rows = document.querySelectorAll( '.pdwc-wrap tr[data-pdwc-line]' );
		var matched = null;

		Array.prototype.forEach.call( rows, function ( row ) {
			if ( matched ) {
				return;
			}
			var codes = ( row.getAttribute( 'data-pdwc-codes' ) || '' ).split( '|' );
			if (
				codes.some( function ( candidate ) {
					return candidate && candidate.toLowerCase() === code.toLowerCase();
				} )
			) {
				matched = row;
			}
		} );

		if ( ! matched ) {
			feedback( scan, i18n.scanNone || '', false );
			return;
		}

		var input = matched.querySelector( 'input[name^="receive["]' );
		if ( ! input ) {
			feedback( scan, i18n.scanNone || '', false );
			return;
		}

		var max = parseFloat( input.getAttribute( 'max' ) );
		var next = ( parseFloat( input.value ) || 0 ) + 1;
		if ( ! isNaN( max ) && next > max ) {
			next = max;
		}
		input.value = next;

		matched.classList.add( 'pdwc-scanned' );
		window.setTimeout( function () {
			matched.classList.remove( 'pdwc-scanned' );
		}, 600 );

		feedback(
			scan,
			( i18n.scanAdded || '' ) + ' · ' + matched.querySelector( 'strong' ).textContent,
			true
		);
		scan.value = '';
	} );

	/* ------------------------------------------------------------------ *
	 * Select-all (planning grid, order list)
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'change', function ( event ) {
		var master = event.target.closest( '[data-pdwc-check-all]' );
		if ( ! master ) {
			return;
		}

		var table = master.closest( 'table' );
		if ( ! table ) {
			return;
		}

		// The attribute names the field it drives; the planning grid predates it
		// and carries the attribute bare, so that stays the default.
		var name = master.getAttribute( 'data-pdwc-check-all' ) || 'rows[]';

		Array.prototype.forEach.call(
			table.querySelectorAll( 'tbody input[name="' + name + '"]' ),
			function ( box ) {
				box.checked = master.checked;
			}
		);

		announce(
			master.checked
				? ( i18n.allSelected || '' )
				: ( i18n.allCleared || '' )
		);
	} );

	/* ------------------------------------------------------------------ *
	 * Bulk actions: confirm a destructive one, and never submit an empty
	 * selection just to be told off by the server on the next page load.
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target.closest( '[data-pdwc-bulk]' );
		if ( ! form ) {
			return;
		}

		var select = form.querySelector( '[name="bulk_action"]' );
		var picked = form.querySelectorAll( 'input[name="orders[]"]:checked' );
		var action = select ? select.value : '';

		if ( ! action || ! picked.length ) {
			event.preventDefault();
			announce( i18n.bulkNothing || '' );
			window.alert( i18n.bulkNothing || '' );
			return;
		}

		if ( 'delete' === action ) {
			var message = ( i18n.confirmBulkDelete || '' ).replace( '%s', String( picked.length ) );
			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		}
	} );


	/* ------------------------------------------------------------------ *
	 * Auto-continue a long-running step (the chunked CSV import).
	 *
	 * The form works without this — the merchant presses Continue. This just
	 * presses it for them, after a beat so the progress figure is readable.
	 * ------------------------------------------------------------------ */

	( function () {
		var form = document.querySelector( '[data-pdwc-autosubmit]' );
		if ( ! form ) {
			return;
		}

		var button = form.querySelector( 'button[type="submit"]' );

		window.setTimeout( function () {
			if ( button ) {
				button.disabled = true;
			}
			form.submit();
		}, 400 );
	} )();

} )();

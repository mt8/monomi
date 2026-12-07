/* global monomiAdmin */
( function () {
	'use strict';

	var apiFetch = window.wp && window.wp.apiFetch;
	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function ( s ) {
		return s;
	};
	var sprintf = window.wp && window.wp.i18n ? window.wp.i18n.sprintf : function ( s ) {
		return s;
	};
	var data = window.monomiAdmin || {};

	if ( ! apiFetch ) {
		return;
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	// Runs an evidence job one slice at a time until it is no longer running.
	function driveJob( id ) {
		return apiFetch( {
			path: '/monomi/v1/jobs/' + encodeURIComponent( id ) + '/run',
			method: 'POST',
		} ).then( function ( job ) {
			if ( job && job.status === 'running' ) {
				return wait( job.locked ? 2000 : 0 ).then( function () {
					return driveJob( id );
				} );
			}
			return job;
		} );
	}

	// Analyze, then finish the evidence job if one was started.
	function analyze( slug, force ) {
		return apiFetch( {
			path: '/monomi/v1/analyze',
			method: 'POST',
			data: { slug: slug, force: !! force },
		} ).then( function ( result ) {
			if ( result && result.job && result.job.status === 'running' ) {
				return driveJob( result.job.id );
			}
			return result;
		} );
	}

	function setProgress( text ) {
		var el = document.querySelector( '.monomi-progress' );
		if ( el ) {
			el.textContent = text;
		}
	}

	// Analyze one plugin at a time to avoid admin timeouts, then reload to render results server-side.
	function runSequential( items ) {
		var i = 0;
		var failed = 0;
		function next() {
			if ( i >= items.length ) {
				setProgress( failed ? sprintf( __( 'Done with %d error(s). Reloading…', 'monomi' ), failed ) : __( 'Done. Reloading…', 'monomi' ) );
				window.location.reload();
				return;
			}
			var item = items[ i++ ];
			setProgress( sprintf( __( 'Analyzing %1$d of %2$d…', 'monomi' ), i, items.length ) );
			analyze( item.slug, item.force )
				.catch( function () {
					failed++;
				} )
				.then( next );
		}
		next();
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.monomi-analyze' );
		if ( button ) {
			event.preventDefault();
			button.disabled = true;
			button.textContent = __( 'Analyzing…', 'monomi' );
			analyze( button.getAttribute( 'data-slug' ), button.getAttribute( 'data-force' ) === '1' )
				.then( function () {
					window.location.reload();
				} )
				.catch( function ( error ) {
					button.disabled = false;
					button.textContent = ( error && error.message ) || __( 'Analysis failed', 'monomi' );
				} );
			return;
		}
		var all = event.target.closest( '.monomi-analyze-all' );
		if ( all ) {
			event.preventDefault();
			all.disabled = true;
			var items = [];
			document.querySelectorAll( '.monomi-analyze' ).forEach( function ( el ) {
				items.push( { slug: el.getAttribute( 'data-slug' ), force: false } );
			} );
			if ( ! items.length && data.badges ) {
				Object.keys( data.badges ).forEach( function ( file ) {
					items.push( { slug: data.badges[ file ].slug, force: false } );
				} );
			}
			runSequential( items );
		}
	} );

	// AI fix suggestions: show the exact lines first, send them only after the user agrees.
	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function numbered( block ) {
		return block.lines
			.map( function ( text, i ) {
				return String( block.start + i ) + '| ' + text;
			} )
			.join( '\n' );
	}

	// The part of a changed line that differs from its counterpart (what is left after the common start and end).
	function changedPart( text, other ) {
		var start = 0;
		var max = Math.min( text.length, other.length );
		while ( start < max && text[ start ] === other[ start ] ) {
			start++;
		}
		var end = 0;
		while ( end < max - start && text[ text.length - 1 - end ] === other[ other.length - 1 - end ] ) {
			end++;
		}
		return [ start, text.length - end ];
	}

	// Rows from Fix_Suggester::with_diff(): removed lines (-), added lines (+) and unchanged lines around them.
	function renderDiff( rows ) {
		var table = el( 'table', 'monomi-diff' );
		var body = el( 'tbody' );
		var removed = rows.filter( function ( row ) {
			return row.op === '-';
		} );
		var added = rows.filter( function ( row ) {
			return row.op === '+';
		} );
		// Line by line when as many lines are added as removed: mark what changed inside each line.
		var paired = removed.length === added.length;
		var labels = { '-': __( 'Removed:', 'monomi' ), '+': __( 'Added:', 'monomi' ) };
		rows.forEach( function ( row ) {
			var tr = el( 'tr', row.op === '-' ? 'monomi-diff-del' : row.op === '+' ? 'monomi-diff-add' : '' );
			tr.appendChild( el( 'td', 'monomi-diff-no', row.old === null ? '' : String( row.old ) ) );
			tr.appendChild( el( 'td', 'monomi-diff-no', row[ 'new' ] === null ? '' : String( row[ 'new' ] ) ) );
			var sign = el( 'td', 'monomi-diff-op', row.op === '-' ? '\u2212' : row.op === '+' ? '+' : '' );
			if ( labels[ row.op ] ) {
				sign.appendChild( el( 'span', 'screen-reader-text', labels[ row.op ] ) );
			}
			tr.appendChild( sign );
			var code = el( 'td', 'monomi-diff-code' );
			var other = null;
			if ( paired && row.op === '-' ) {
				other = added[ removed.indexOf( row ) ];
			} else if ( paired && row.op === '+' ) {
				other = removed[ added.indexOf( row ) ];
			}
			var part = other ? changedPart( row.text, other.text ) : null;
			// When most of the line changed, marking the part says nothing: the whole line is the change.
			if ( part && ( part[ 1 ] - part[ 0 ] ) > row.text.trim().length * 0.6 ) {
				part = null;
			}
			if ( part ) {
				code.appendChild( document.createTextNode( row.text.slice( 0, part[ 0 ] ) ) );
				if ( part[ 1 ] > part[ 0 ] ) {
					code.appendChild( el( row.op === '-' ? 'del' : 'ins', '', row.text.slice( part[ 0 ], part[ 1 ] ) ) );
				}
				code.appendChild( document.createTextNode( row.text.slice( part[ 1 ] ) ) );
			} else {
				code.textContent = row.text;
			}
			tr.appendChild( code );
			body.appendChild( tr );
		} );
		table.appendChild( body );
		var wrap = el( 'div', 'monomi-scroll' );
		var legend = el( 'p', 'monomi-diff-legend' );
		legend.appendChild( el( 'span', 'monomi-diff-legend-del', __( 'Removed line', 'monomi' ) ) );
		legend.appendChild( el( 'span', 'monomi-diff-legend-add', __( 'Added line', 'monomi' ) ) );
		wrap.appendChild( legend );
		wrap.appendChild( table );
		return wrap;
	}

	function showSuggestion( box, result ) {
		box.textContent = '';
		if ( ! result || result.status !== 'suggested' ) {
			box.appendChild( el( 'p', '', result && result.reason === 'syntax' ? __( 'The AI provider suggested a change that would break the file, so it is not shown.', 'monomi' ) : __( 'The AI provider did not suggest a change.', 'monomi' ) ) );
			if ( result && result.explanation ) {
				box.appendChild( el( 'p', '', result.explanation ) );
			}
			return;
		}
		var types = {
			replace: [ 'monomi-fix-type monomi-fix-replace', __( 'Replacement', 'monomi' ), __( 'Uses what replaces it in the new version.', 'monomi' ) ],
			remove: [ 'monomi-fix-type monomi-fix-remove', __( 'Removes the code', 'monomi' ), __( 'This code no longer has an effect after the update.', 'monomi' ) ],
			guard: [ 'monomi-fix-type monomi-fix-guard', __( 'Existence check only', 'monomi' ), __( 'Avoids the error, but the feature stops working. No replacement was found.', 'monomi' ) ],
		};
		var type = types[ result.fix_type ] || types.guard;
		var head = el( 'p', 'monomi-fix-head' );
		head.appendChild( el( 'span', type[ 0 ], type[ 1 ] ) );
		head.appendChild( document.createTextNode( ' ' + type[ 2 ] ) );
		box.appendChild( head );
		box.appendChild( el( 'p', '', result.explanation ) );
		box.appendChild( renderDiff( result.diff ) );
		var notes = [ sprintf( __( 'Confidence: %s.', 'monomi' ), result.confidence ) ];
		if ( result.warnings.indexOf( 'still_mentions' ) !== -1 ) {
			notes.push( __( 'The suggestion still uses the removed or changed name: check that it is behind an existence check.', 'monomi' ) );
		}
		if ( result.warnings.indexOf( 'risky_code' ) !== -1 ) {
			notes.push( __( 'Warning: the suggestion adds code that runs commands or code, reaches the network, writes files or changes users or options. A fix for a removed function should not need that. Do not apply it unless you understand why.', 'monomi' ) );
		}
		if ( result.warnings.indexOf( 'syntax_unchecked' ) !== -1 ) {
			notes.push( __( 'The syntax of the result could not be checked.', 'monomi' ) );
		}
		box.appendChild( el( 'p', 'monomi-fix-warning', notes.join( ' ' ) ) );
		box.appendChild( el( 'p', 'description', __( 'A suggestion from AI, not a verified fix: Monomi cannot run it. Review it, apply it yourself and test on staging. Monomi does not change files.', 'monomi' ) ) );
	}

	// What was sent to the AI provider, folded under the answer.
	function sentBlock( sent ) {
		var more = el( 'details', 'monomi-more' );
		more.appendChild( el( 'summary', '', __( 'What was sent to the AI provider', 'monomi' ) ) );
		var blocks = [ [ sent.usage.component_type + ': ' + sent.usage.component + ' / ' + sent.usage.path, numbered( sent.code ) ] ];
		if ( sent.definition ) {
			blocks.push( [ sent.plugin.slug + ' ' + sent.plugin.installed + ' / ' + sent.definition.path, numbered( sent.definition ) ] );
		}
		if ( sent.new_version && sent.new_version.lines ) {
			blocks.push( [ sent.plugin.slug + ' ' + sent.plugin[ 'new' ] + ' / ' + sent.new_version.path, numbered( sent.new_version ) ] );
		}
		if ( sent.changelog ) {
			blocks.push( [ __( 'Changelog', 'monomi' ), sent.changelog.join( '\n' ) ] );
		}
		blocks.forEach( function ( block ) {
			more.appendChild( el( 'strong', '', block[ 0 ] ) );
			more.appendChild( el( 'pre', '', block[ 1 ] ) );
		} );
		return more;
	}

	// One click asks the AI provider. While it is asked the button reads "Cancel"; once the answer is shown, "Close".
	var suggestRequests = new WeakMap();

	function openSuggest( button ) {
		var row = button.closest( 'tr' );
		var running = suggestRequests.get( button );
		if ( button.getAttribute( 'aria-expanded' ) === 'true' ) {
			if ( running ) {
				// The answer is dropped; a request the server already passed on to the provider still completes there.
				running.abort();
				suggestRequests.delete( button );
			}
			if ( row.nextElementSibling && row.nextElementSibling.classList.contains( 'monomi-fix' ) ) {
				row.nextElementSibling.remove();
			}
			button.textContent = __( 'Suggest a fix', 'monomi' );
			button.setAttribute( 'aria-expanded', 'false' );
			return;
		}
		var controller = new window.AbortController();
		suggestRequests.set( button, controller );
		button.textContent = __( 'Cancel', 'monomi' );
		button.setAttribute( 'aria-expanded', 'true' );
		var fixRow = el( 'tr', 'monomi-fix' );
		var box = el( 'td' );
		box.colSpan = row.cells.length;
		box.setAttribute( 'aria-live', 'polite' );
		var busy = el( 'p', 'monomi-fix-busy', __( 'Asking the AI provider…', 'monomi' ) );
		busy.insertBefore( el( 'span', 'spinner is-active' ), busy.firstChild );
		box.appendChild( busy );
		fixRow.appendChild( box );
		row.parentNode.insertBefore( fixRow, row.nextSibling );
		function done() {
			suggestRequests.delete( button );
			button.textContent = __( 'Close', 'monomi' );
		}
		function ask( confirmSecrets ) {
			apiFetch( {
				path: '/monomi/v1/suggest',
				method: 'POST',
				data: { slug: button.getAttribute( 'data-slug' ), usage: parseInt( button.getAttribute( 'data-usage' ), 10 ), confirm_secrets: !! confirmSecrets },
				signal: controller.signal,
			} )
				.then( function ( result ) {
					if ( controller.signal.aborted ) {
						return;
					}
					done();
					showSuggestion( box, result );
					if ( result && result.sent ) {
						box.appendChild( sentBlock( result.sent ) );
					}
				} )
				.catch( function ( error ) {
					if ( controller.signal.aborted ) {
						return;
					}
					box.textContent = '';
					// Lines that may hold a password or key: nothing was sent. Show them and ask.
					if ( error && error.code === 'monomi_fix_secrets' && error.data && error.data.lines ) {
						box.appendChild( el( 'p', 'monomi-fix-warning', error.message ) );
						box.appendChild( el( 'pre', '', error.data.lines.map( function ( line ) {
							return String( line.line ) + '| ' + line.text;
						} ).join( '\n' ) ) );
						box.appendChild( el( 'p', 'description', __( 'This is a guess from the names and the look of the values. If these lines hold no secret, you can send them. They are sent together with the lines around them.', 'monomi' ) ) );
						var send = el( 'button', 'button', __( 'Send anyway', 'monomi' ) );
						send.type = 'button';
						send.addEventListener( 'click', function () {
							box.textContent = '';
							box.appendChild( busy );
							ask( true );
						} );
						box.appendChild( send );
						return;
					}
					done();
					box.textContent = ( error && error.message ) || __( 'The suggestion failed.', 'monomi' );
				} );
		}
		ask( false );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.monomi-suggest' );
		if ( button ) {
			event.preventDefault();
			openSuggest( button );
		}
	} );

	// "Details" links from the Plugins and Updates screens point at #monomi-{slug}: open that plugin's details.
	function openFromHash() {
		var hash = window.location.hash;
		if ( ! hash || hash.indexOf( '#monomi-' ) !== 0 ) {
			return;
		}
		var target = document.getElementById( decodeURIComponent( hash.slice( 1 ) ) );
		var details = target && target.querySelector( 'details.monomi-details' );
		if ( details ) {
			details.open = true;
			var summary = details.querySelector( 'summary' );
			if ( summary ) {
				summary.focus();
			}
		}
	}
	openFromHash();
	window.addEventListener( 'hashchange', openFromHash );

	// Jobs left running (e.g. the page was reloaded): continue them while the page is open.
	var pendingJobs = Array.prototype.slice.call( document.querySelectorAll( '[data-monomi-job]' ) );
	if ( pendingJobs.length ) {
		pendingJobs
			.reduce( function ( chain, el ) {
				return chain.then( function () {
					el.textContent = __( 'Collecting evidence…', 'monomi' );
					return driveJob( el.getAttribute( 'data-monomi-job' ) ).catch( function () {} );
				} );
			}, Promise.resolve() )
			.then( function () {
				window.location.reload();
			} );
	}

	// update-core.php: add badges next to each plugin row and a bulk button.
	if ( data.screen === 'update-core.php' && data.badges ) {
		var table = document.getElementById( 'update-plugins-table' );
		if ( ! table ) {
			return;
		}
		Object.keys( data.badges ).forEach( function ( file ) {
			var input = table.querySelector( 'input[type="checkbox"][value="' + window.CSS.escape( file ) + '"]' );
			if ( ! input ) {
				return;
			}
			var cell = input.closest( 'tr' ).querySelector( 'td.plugin-title' );
			if ( ! cell ) {
				return;
			}
			var span = document.createElement( 'p' );
			span.className = 'monomi-inline';
			// Server-rendered, escaped HTML from Admin_Page::badge().
			span.innerHTML = data.badges[ file ].html;
			cell.appendChild( span );
		} );
		// Sit next to core's "Update Plugins" button, in the paragraph right above the table;
		// create our own paragraph if core's markup has changed.
		var coreButton = document.getElementById( 'upgrade-plugins' );
		var bar = coreButton && coreButton.parentNode.nextElementSibling === table ? coreButton.parentNode : null;
		if ( ! bar ) {
			bar = document.createElement( 'p' );
			table.parentNode.insertBefore( bar, table );
		}
		bar.classList.add( 'monomi-update-core-bar' );
		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button monomi-analyze-all';
		button.textContent = __( 'Analyze update risk for all plugins', 'monomi' );
		var progress = document.createElement( 'span' );
		progress.className = 'monomi-progress';
		progress.setAttribute( 'aria-live', 'polite' );
		bar.appendChild( button );
		bar.appendChild( progress );
	}
} )();

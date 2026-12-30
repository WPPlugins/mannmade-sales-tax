/**
 * MannMade Sales Tax admin: every table heading sorts and every pager turns, in place.
 *
 * - A paged table (data-mannmade-sales-tax-sort="server") asks the server for the page in the
 *   new order and swaps in its region ([data-mannmade-sales-tax-region]); the address
 *   bar follows, so a reload keeps the order.
 * - The pagers over and under a paged table (MannMade_Tax_Admin::pager()) load a page or a
 *   new number of rows the same way.
 * - Tables carry data-mmi-sort="off" so MannMade's shared table script, which
 *   other MannMade plugins load on every admin screen, leaves them to this one.
 * - Any other table sorts its rows in the browser, as numbers where both cells
 *   read as numbers, otherwise as text.
 */
( function () {
	'use strict';

	function cellValue( row, index ) {
		var cell = row.children[ index ];
		var text = cell ? ( cell.hasAttribute( 'data-sort-value' ) ? cell.getAttribute( 'data-sort-value' ) : cell.textContent ).trim() : '';
		var num = parseFloat( text.replace( /[^0-9.\-]/g, '' ) );
		return { text: text.toLowerCase(), num: /\d/.test( text ) && ! isNaN( num ) ? num : null };
	}

	function sortInBrowser( table, th ) {
		var index = Array.prototype.indexOf.call( th.parentNode.children, th );
		var asc = th.getAttribute( 'aria-sort' ) !== 'ascending';
		var body = table.tBodies[ 0 ];
		if ( ! body ) {
			return;
		}
		var rows = Array.prototype.slice.call( body.rows );
		rows.sort( function ( a, b ) {
			var x = cellValue( a, index );
			var y = cellValue( b, index );
			var r = x.num !== null && y.num !== null ? x.num - y.num : x.text.localeCompare( y.text, undefined, { numeric: true } );
			return asc ? r : -r;
		} );
		rows.forEach( function ( row ) {
			body.appendChild( row );
		} );
		Array.prototype.forEach.call( th.parentNode.children, function ( h ) {
			h.removeAttribute( 'aria-sort' );
		} );
		th.setAttribute( 'aria-sort', asc ? 'ascending' : 'descending' );
	}

	function sortOnServer( table, th ) {
		var url = new URL( window.location.href );
		var key = th.getAttribute( 'data-sort-key' );
		var asc = url.searchParams.get( 'orderby' ) === key ? url.searchParams.get( 'order' ) !== 'asc' : false;
		url.searchParams.set( 'orderby', key );
		url.searchParams.set( 'order', asc ? 'asc' : 'desc' );
		url.searchParams.delete( 'paged' );
		load( url, table.closest( '[data-mannmade-sales-tax-region]' ) );
	}

	/** Opens an address of this screen: into the region in place, or by page load without one. */
	function load( url, region ) {
		if ( ! region || ! window.fetch ) {
			window.location.href = url.toString();
			return;
		}
		region.style.opacity = '0.5';
		fetch( url.toString(), { credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.text();
			} )
			.then( function ( html ) {
				var doc = new DOMParser().parseFromString( html, 'text/html' );
				var fresh = doc.querySelector( '[data-mannmade-sales-tax-region]' );
				if ( ! fresh ) {
					window.location.href = url.toString();
					return;
				}
				region.replaceWith( fresh );
				window.history.replaceState( null, '', url.toString() );
				mark( fresh );
			} )
			.catch( function () {
				window.location.href = url.toString();
			} );
	}

	/** Shows the current server-side order on a region's headings. */
	function mark( root ) {
		var params = new URL( window.location.href ).searchParams;
		root.querySelectorAll( 'table[data-mannmade-sales-tax-sort="server"] th[data-sort-key]' ).forEach( function ( th ) {
			if ( th.getAttribute( 'data-sort-key' ) === params.get( 'orderby' ) ) {
				th.setAttribute( 'aria-sort', params.get( 'order' ) === 'asc' ? 'ascending' : 'descending' );
			}
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		var th = e.target.closest( '.mannmade-sales-tax-uniform thead th' );
		if ( ! th || e.target.closest( 'a, button, input, select, label' ) ) {
			return;
		}
		var table = th.closest( 'table' );
		if ( table.getAttribute( 'data-mannmade-sales-tax-sort' ) === 'server' ) {
			if ( th.hasAttribute( 'data-sort-key' ) ) {
				sortOnServer( table, th );
			}
			return;
		}
		sortInBrowser( table, th );
	} );

	document.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '.mannmade-sales-tax-pager a' );
		if ( ! link || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
			return;
		}
		e.preventDefault();
		load( new URL( link.href ), link.closest( '[data-mannmade-sales-tax-region]' ) );
	} );

	document.addEventListener( 'change', function ( e ) {
		if ( ! e.target.matches( '.mannmade-sales-tax-rows' ) ) {
			return;
		}
		var url = new URL( window.location.href );
		url.searchParams.set( 'per_page', e.target.value );
		url.searchParams.delete( 'paged' );
		load( url, e.target.closest( '[data-mannmade-sales-tax-region]' ) );
	} );

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.mannmade-sales-tax-uniform:not([data-mannmade-sales-tax-sort="server"])' ).forEach( function ( t ) {
			t.classList.add( 'is-client-sorted' );
		} );
		mark( document );
	} );
} )();

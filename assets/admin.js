/* Blotato admin: ask before actions that can't be undone, and show the price of credits. */
( function () {
	document.addEventListener( 'submit', function ( event ) {
		var message = event.target.getAttribute( 'data-blotato-confirm' );
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );

	// Pages waiting on Blotato (a source or a visual) reload themselves.
	var waiting = document.querySelector( '[data-blotato-refresh]' );
	if ( waiting ) {
		window.setTimeout( function () {
			window.location.reload();
		}, ( parseInt( waiting.getAttribute( 'data-blotato-refresh' ), 10 ) || 15 ) * 1000 );
	}

	var quantity = document.getElementById( 'blotato-as-credits-quantity' );
	var total = document.getElementById( 'blotato-as-credits-total' );
	if ( quantity && total ) {
		var update = function () {
			var price = parseFloat( quantity.getAttribute( 'data-price' ) ) || 0;
			var amount = ( ( parseInt( quantity.value, 10 ) || 0 ) / 1000 ) * price;
			total.textContent = '$' + amount.toFixed( 2 );
		};
		quantity.addEventListener( 'input', update );
		update();
	}
} )();

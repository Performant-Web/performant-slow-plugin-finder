import { test, expect, Page } from '@wordpress/e2e-test-utils-playwright';

const SCREEN = 'tools.php?page=performant-slow-plugin-finder';
const REPORT = `${ SCREEN }&path=%2F`;

/** One Delete button per listed address: count 1 when listed, 0 when gone. */
function row( page: Page, path: string ) {
	return page.locator( `#perfslow-addresses .perfslow-delete[data-path="${ path }"]` );
}

/** Measure an address through the form and wait for the redirect to its report. */
async function measure( page: Page, url: string ) {
	await page.locator( '#perfslow-url' ).fill( url );
	await page.getByRole( 'button', { name: 'Measure' } ).click();
	await expect( page ).toHaveURL( /[&?]run=/, { timeout: 60_000 } );
}

test.describe.serial( 'Delete results and compare two runs', () => {
	test( 'measure two addresses', async ( { admin, page } ) => {
		test.setTimeout( 120_000 );
		await admin.visitAdminPage( SCREEN );
		await measure( page, '/' );
		await admin.visitAdminPage( SCREEN );
		await measure( page, '/sample-page/' );
		await admin.visitAdminPage( SCREEN );
		await expect( row( page, '/sample-page/' ) ).toHaveCount( 1 );
		await expect( row( page, '/' ) ).toHaveCount( 1 );
	} );

	test( 'dismissing the confirm deletes nothing', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		let asked = '';
		page.once( 'dialog', ( dialog ) => {
			asked = dialog.message();
			dialog.dismiss();
		} );
		await page.locator( '.perfslow-delete[data-path="/sample-page/"]' ).click();
		await expect.poll( () => asked ).toContain( '/sample-page/' );
		await admin.visitAdminPage( SCREEN );
		await expect( row( page, '/sample-page/' ) ).toHaveCount( 1 );
		await expect( row( page, '/' ) ).toHaveCount( 1 );
	} );

	test( 'Compare is enabled with exactly two runs ticked', async ( { admin, page } ) => {
		test.setTimeout( 120_000 );
		// Two more runs of '/', so it has three in all.
		await admin.visitAdminPage( SCREEN );
		await measure( page, '/' );
		await admin.visitAdminPage( SCREEN );
		await measure( page, '/' );

		await admin.visitAdminPage( REPORT );
		const go = page.locator( '#perfslow-compare-go' );
		const picks = page.locator( '.perfslow-pick' );
		await expect( picks ).toHaveCount( 3 );

		await expect( go ).toBeDisabled();
		await picks.nth( 0 ).check();
		await expect( go ).toBeDisabled();
		await picks.nth( 1 ).check();
		await expect( go ).toBeEnabled();
		await picks.nth( 2 ).check();
		await expect( go ).toBeDisabled();
	} );

	test( 'accepting the confirm deletes that address only', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.locator( '.perfslow-delete[data-path="/sample-page/"]' ).click();
		await expect( row( page, '/sample-page/' ) ).toHaveCount( 0, { timeout: 30_000 } );
		await expect( row( page, '/' ) ).toHaveCount( 1 );
	} );
} );

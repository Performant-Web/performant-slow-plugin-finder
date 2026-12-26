import { test, expect, Page } from '@wordpress/e2e-test-utils-playwright';

const SCREEN = 'tools.php?page=performant-slow-plugin-finder';
const REPORT = `${ SCREEN }&path=%2F`;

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
		const addresses = page.locator( '#perfslow-addresses' );
		await expect( addresses ).toContainText( '/sample-page/' );
		await expect( addresses ).toContainText( '/' );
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
		const addresses = page.locator( '#perfslow-addresses' );
		await expect( addresses ).toContainText( '/sample-page/' );
		await expect( addresses ).toContainText( '/' );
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
		const addresses = page.locator( '#perfslow-addresses' );
		await expect( addresses ).not.toContainText( '/sample-page/', { timeout: 30_000 } );
		await expect( addresses ).toContainText( '/' );
	} );
} );

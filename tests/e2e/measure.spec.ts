import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab } from './utils/lab';

const SCREEN = 'tools.php?page=performant-slow-plugin-finder';

test.describe( 'Measure an address', () => {
	test.beforeAll( () => lab( 'on', [ 'lab-queries', 'lab-pages.php' ] ) );
	test.afterAll( () => lab( 'off', [ 'lab-queries', 'lab-pages.php' ] ) );

	test( 'an administrator measures the home page and reads the per-plugin report', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.locator( '#perfslow-url' ).fill( '/' );
		await page.getByRole( 'button', { name: 'Measure' } ).click();
		await expect( page.locator( '#perfslow-status' ) ).toContainText( 'Measuring' );
		await expect( page.locator( '.wp-list-table' ) ).toBeVisible( { timeout: 30_000 } );
		const row = page.locator( '.wp-list-table tbody tr', { hasText: /lab.queries/i } );
		await expect( row.locator( 'td.column-queries' ) ).toHaveText( /^7/ );
		for ( const text of [ 'queries: call stack', 'load time: plugin file include, not hooks', 'scripts and styles: file path', 'autoload: option name prefix' ] ) {
			await expect( page.getByText( text ) ).toBeVisible();
		}
	} );

	test( 'a cached page shows why no result arrived', async ( { admin, page } ) => {
		test.setTimeout( 90_000 );
		await admin.visitAdminPage( SCREEN );
		await page.locator( '#perfslow-url' ).fill( '/lab-cached/' );
		await page.getByRole( 'button', { name: 'Measure' } ).click();
		const notice = page.locator( '.notice-error' );
		await expect( notice ).toContainText( 'No result arrived within 30 seconds.', { timeout: 45_000 } );
		await expect( notice ).toContainText( 'A page cache served this page without running WordPress.' );
		await expect( notice ).toContainText( 'Fix: exclude addresses containing perfslow_run from the page cache' );
	} );
} );

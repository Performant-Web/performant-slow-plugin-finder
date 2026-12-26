import type { APIRequestContext, Browser } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [
	'/performant-slow-plugin-finder/v1',
	'/performant-slow-plugin-finder/v1/measure',
	'/performant-slow-plugin-finder/v1/runs',
	'/performant-slow-plugin-finder/v1/diagnostics',
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfslow_keep_data', 'admin_post_perfslow_loader' ];
const ROUTES: { method: 'GET' | 'POST' | 'DELETE'; path: string; data?: Record< string, string > }[] = [
	{ method: 'POST', path: 'measure', data: { url: '/' } },
	{ method: 'GET', path: 'runs' },
	{ method: 'DELETE', path: 'runs?all=true' },
	{ method: 'GET', path: 'diagnostics' },
];
const ACTIONS = [ 'perfslow_keep_data', 'perfslow_loader' ];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

const SUBSCRIBER = { username: 'perfslow_subscriber', email: 'perfslow-subscriber@example.com', password: 'Sub-scriber-1-pass' };

/** The signed-in user's own nonce for an action, from the security probe. */
async function nonceFor( request: APIRequestContext, action: string ): Promise< string > {
	const response = await request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
	return ( ( await response.json() ) as Probe ).nonce;
}

async function subscriberRequest( browser: Browser ): Promise< { request: APIRequestContext; close: () => Promise< void > } > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	await submitLoginForm( await context.newPage(), SUBSCRIBER.username, SUBSCRIBER.password );
	return { request: context.request, close: () => context.close() };
}

test.describe( 'Org pain suite: our entry points', () => {
	let subscriberId = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		const user = await requestUtils.createUser( { ...SUBSCRIBER, roles: [ 'subscriber' ] } );
		subscriberId = user.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		securityProbe( 'off' );
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ subscriberId }`, params: { force: true, reassign: 1 } } );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'REST routes refuse anonymous users, a subscriber and an administrator with no or a wrong nonce', async ( { page, browser, playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL } );
		const subscriber = await subscriberRequest( browser );
		const subscriberNonce = await nonceFor( subscriber.request, 'wp_rest' );
		for ( const route of ROUTES ) {
			const url = `/index.php?rest_route=/performant-slow-plugin-finder/v1/${ route.path.replace( '?', '&' ) }`;
			const send = ( request: APIRequestContext, nonce?: string ) =>
				request.fetch( url, { method: route.method, data: route.data, headers: nonce === undefined ? {} : { 'X-WP-Nonce': nonce } } );
			const label = `${ route.method } ${ route.path }`;
			expect( ( await send( anonymous ) ).status(), `${ label }: anonymous` ).toBe( 401 );
			expect( ( await send( subscriber.request, subscriberNonce ) ).status(), `${ label }: subscriber with a valid nonce` ).toBe( 403 );
			expect( ( await send( page.request ) ).status(), `${ label }: administrator, no nonce` ).toBeGreaterThanOrEqual( 401 );
			expect( ( await send( page.request, 'wrong' ) ).status(), `${ label }: administrator, wrong nonce` ).toBe( 403 );
		}
		await anonymous.dispose();
		await subscriber.close();
	} );

	test( 'admin-post actions change nothing for anonymous users, a subscriber and a missing or wrong nonce', async ( { page, browser, playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL } );
		const subscriber = await subscriberRequest( browser );
		for ( const action of ACTIONS ) {
			const post = ( request: APIRequestContext, nonce?: string ) =>
				request.post( `/wp-admin/admin-post.php?action=${ action }`, {
					form: nonce === undefined ? { keep_data: '1' } : { keep_data: '1', _wpnonce: nonce },
					maxRedirects: 0,
				} );
			const valid = await nonceFor( subscriber.request, action );
			// Anonymous: there is no nopriv hook, so admin-post.php refuses before our code runs.
			expect( ( await post( anonymous, valid ) ).status(), `${ action }: anonymous` ).toBe( 403 );
			expect( ( await post( subscriber.request, valid ) ).status(), `${ action }: subscriber with a valid nonce` ).toBe( 403 );
			expect( ( await post( page.request ) ).status(), `${ action }: administrator, no nonce` ).toBe( 403 );
			expect( ( await post( page.request, 'wrong' ) ).status(), `${ action }: administrator, wrong nonce` ).toBe( 403 );
		}
		await anonymous.dispose();
		await subscriber.close();
	} );
} );

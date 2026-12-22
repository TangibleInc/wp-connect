const { test, expect } = require( '@playwright/test' );

const hub = '/wp-admin/options-general.php?page=tangible-home';
const requests = async ( page ) => ( await page.request.get( '/?fake-tangible-one=requests' ) ).json();

test.beforeEach( async ( { page } ) => {
	await page.goto( '/wp-admin/' );
	await page.request.get( '/?fake-tangible-one=reset' );
	await page.goto( hub );
} );

const shot = ( page, name ) => page.screenshot( { path: `test-results/screens/${ name }.png` } );

test( 'the Hub connects, turns usage data off and disconnects', async ( { page } ) => {
	await expect( page.getByRole( 'heading', { name: 'Tangible Hub', level: 1 } ) ).toBeVisible();
	await expect( page.locator( '#adminmenu a.current' ) ).toHaveText( 'Tangible Hub' );
	await expect( page.getByRole( 'row', { name: /Connect Demo 0\.1\.0 Not connected Free/ } ) ).toBeVisible();
	await expect( page.getByText( 'Nobody here has been asked' ) ).toBeVisible();
	expect( await requests( page ) ).toEqual( [] );
	await shot( page, '8-hub' );

	await page.getByRole( 'link', { name: 'Connect this site' } ).click();
	await page.getByRole( 'link', { name: 'Approve' } ).click();
	await expect( page ).toHaveURL( /page=tangible-home/ );
	await expect( page.getByRole( 'status' ) ).toHaveText( 'This site is connected to tangible.one.' );
	await expect( page.getByRole( 'heading', { name: 'Connected as Fake Account' } ) ).toBeVisible();
	await expect( page.getByRole( 'row', { name: /Connect Demo 0\.1\.0 Free Via your tangible\.one connection/ } ) ).toBeVisible();
	await page.getByText( 'Why?' ).click();
	await expect( page.getByText( 'is a local site, which tangible.one cannot reach' ) ).toBeVisible();
	await expect( page.getByRole( 'link', { name: 'Check again' } ) ).toHaveCount( 0 );
	await shot( page, '9-hub-connected' );

	await page.getByRole( 'button', { name: 'Stop sending usage data' } ).click();
	await expect( page.getByText( 'Not sent from this site, by any Tangible plugin.' ) ).toBeVisible();
	await expect( page.getByRole( 'status' ) ).toHaveCount( 0 );

	await page.getByRole( 'link', { name: 'Disconnect' } ).click();
	await expect( page.getByRole( 'status' ) ).toHaveText( 'This site is no longer connected.' );
	await expect( page.getByRole( 'link', { name: 'Connect this site' } ) ).toBeVisible();
	await expect( page.getByText( 'Not sent from this site, by any Tangible plugin.' ) ).toBeVisible();
	await shot( page, '10-hub-disconnected' );

	const sent = await requests( page );
	expect( sent.map( ( { path } ) => path ) ).toEqual( [ '/api/v1/connect/exchange', '/api/edd', '/api/v1/connect/disconnect' ] );
	expect( sent[ 1 ].body.answers[ 0 ] ).toMatchObject( { key: 'telemetry_extended', answer: 'declined' } );
} );

test( 'cancelling on tangible.one says so', async ( { page } ) => {
	await page.getByRole( 'link', { name: 'Connect this site' } ).click();
	await page.getByRole( 'link', { name: 'Cancel' } ).click();
	await expect( page.getByRole( 'status' ) ).toHaveText( 'Connection cancelled.' );
} );

test( 'the Hub fits a phone', async ( { page } ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.reload();
	await expect( page.getByRole( 'link', { name: 'Connect this site' } ) ).toBeVisible();
	expect( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ) ).toBe( true );
	await shot( page, '11-hub-phone' );
} );

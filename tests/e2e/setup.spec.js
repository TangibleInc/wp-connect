const { test, expect } = require( '@playwright/test' );

const setup = '/wp-admin/admin.php?page=connect-demo-setup';

// What reached the stand-in for tangible.one (tests/fixtures/mu-plugins).
const requests = async ( page ) => ( await page.request.get( '/?fake-tangible-one=requests' ) ).json();

// Each test starts from a site nobody has connected or answered for.
test.beforeEach( async ( { page } ) => {
	await page.goto( '/wp-admin/' );
	await page.request.get( '/?fake-tangible-one=reset' );
	await page.goto( setup );
} );

// Steps cross-fade into each other; a screenshot waits for that to end.
const shot = async ( page, name ) => {
	await page.evaluate( () => Promise.allSettled( document.getAnimations().map( ( animation ) => animation.finished ) ) );
	await page.screenshot( { path: `test-results/screens/${ name }.png`, fullPage: true } );
};

const rail = ( page ) => page.getByRole( 'navigation', { name: 'Setup progress' } ).getByRole( 'listitem' );

test( 'connecting from Welcome leaves two screens, and nothing is sent before approval', async ( { page } ) => {
	await expect( rail( page ) ).toHaveText( [ 'Welcome', 'Usage data', 'Done' ] );
	await expect( page.getByRole( 'heading', { name: 'Connect this site to tangible.one' } ) ).toBeVisible();
	await shot( page, '1-welcome' );

	await page.getByRole( 'link', { name: 'Connect to tangible.one' } ).click();
	await expect( page ).toHaveTitle( 'Fake tangible.one' );
	expect( await requests( page ) ).toEqual( [] );
	await page.getByRole( 'link', { name: 'Approve' } ).click();

	// Back where they were, connected.
	await expect( page ).toHaveURL( /page=connect-demo-setup/ );
	await expect( page.getByText( 'Connected as Fake Account' ) ).toBeVisible();
	await expect( page.getByText( 'This is a local site' ) ).toBeVisible();
	await expect( rail( page ) ).toHaveText( [ 'Welcome', 'Done' ] );
	await shot( page, '2-welcome-connected' );

	await page.getByRole( 'button', { name: 'Get started' } ).click();
	await expect( page.getByRole( 'heading', { name: 'Demo is ready' } ) ).toBeVisible();
	await expect( page.getByText( 'f***@example.com, your tangible.one account email' ) ).toBeVisible();
	await expect( page.getByRole( 'textbox' ) ).toHaveCount( 0 );
	await expect( page.getByRole( 'button', { name: /finish setup/i } ) ).toHaveCount( 1 );
	await shot( page, '5-done-connected' );
	await page.getByRole( 'button', { name: 'Finish Setup' } ).click();
	await expect( page ).toHaveURL( /plugins\.php/ );

	const [ exchange, consent ] = await requests( page );
	expect( exchange.path ).toBe( '/api/v1/connect/exchange' );
	expect( consent.token ).toMatch( /^tgo_site_/ );
	expect( consent.body.answers ).toHaveLength( 1 );
	expect( consent.body.answers[ 0 ] ).toMatchObject( { key: 'marketing', answer: 'granted' } );
	expect( consent.body.answers[ 0 ].email ).toBeUndefined();
} );

test( 'cancelling on tangible.one lets setup continue without an account', async ( { page } ) => {
	await page.getByRole( 'link', { name: 'Connect to tangible.one' } ).click();
	await page.getByRole( 'link', { name: 'Cancel' } ).click();
	await expect( page.getByRole( 'link', { name: 'Connect to tangible.one' } ) ).toBeVisible();
	expect( await requests( page ) ).toEqual( [] );
	await page.getByRole( 'button', { name: 'Get started' } ).click();

	await expect( page.getByRole( 'heading', { name: 'Share usage data from this site?' } ) ).toBeVisible();
	await expect( page.getByText( 'Local development' ) ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Skip this step' } ) ).toHaveCount( 0 );
	await shot( page, '3-usage-data' );
	await page.getByRole( 'button', { name: 'Share usage data' } ).click();

	const address = page.getByRole( 'textbox', { name: 'Send to' } );
	await expect( address ).toHaveValue( /@/ );
	await shot( page, '4-done' );
	await address.fill( 'person@example.com' );
	await page.getByRole( 'button', { name: 'Finish Setup' } ).click();
	await expect( page ).toHaveURL( /plugins\.php/ );

	const sent = await requests( page );
	expect( sent.map( ( { path, token, body } ) => [ path, token, body.answers[ 0 ].key, body.answers[ 0 ].email ] ) ).toEqual( [
		[ '/api/edd', null, 'telemetry_extended', undefined ],
		[ '/api/edd', null, 'marketing', 'person@example.com' ],
	] );
} );

test( 'a no sends nothing, and a no after going back on a yes takes it back', async ( { page } ) => {
	await page.getByRole( 'button', { name: 'Get started' } ).click();
	await page.getByRole( 'button', { name: "Don't share" } ).click();
	await expect( page.getByRole( 'heading', { name: 'Demo is ready' } ) ).toBeVisible();
	expect( await requests( page ) ).toEqual( [] );

	await page.getByRole( 'button', { name: 'Back' } ).click();
	await page.getByRole( 'button', { name: 'Share usage data' } ).click();
	await expect( page.getByRole( 'heading', { name: 'Demo is ready' } ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Back' } ).click();
	await page.getByRole( 'button', { name: "Don't share" } ).click();
	await expect( page.getByRole( 'heading', { name: 'Demo is ready' } ) ).toBeVisible();
	expect( ( await requests( page ) ).map( ( { body } ) => body.answers[ 0 ].answer ) ).toEqual( [ 'granted', 'declined' ] );
} );

test( 'leaving through Exit setup subscribes nobody', async ( { page } ) => {
	await page.getByRole( 'button', { name: 'Get started' } ).click();
	await page.getByRole( 'button', { name: "Don't share" } ).click();
	await page.getByRole( 'link', { name: 'Exit setup' } ).click();
	await expect( page ).toHaveURL( /plugins\.php/ );
	expect( await requests( page ) ).toEqual( [] );
} );

test( 'disconnecting from Welcome brings the usage data question back', async ( { page } ) => {
	await page.getByRole( 'link', { name: 'Connect to tangible.one' } ).click();
	await page.getByRole( 'link', { name: 'Approve' } ).click();
	await page.getByRole( 'link', { name: 'Disconnect' } ).click();
	await expect( page.getByRole( 'link', { name: 'Connect to tangible.one' } ) ).toBeVisible();
	await expect( rail( page ) ).toHaveText( [ 'Welcome', 'Usage data', 'Done' ] );
	expect( ( await requests( page ) ).map( ( { path } ) => path ) ).toEqual( [ '/api/v1/connect/exchange', '/api/v1/connect/disconnect' ] );
} );

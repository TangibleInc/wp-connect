const { test, expect } = require( '@playwright/test' );

// The demo plugin beside one still on tangible/framework, which loads first on one site and
// last on the other. They share one connection and one set of answers.
const hub = '/wp-admin/options-general.php?page=tangible-home';
const setup = '/wp-admin/admin.php?page=connect-demo-setup';
const frameworkSetup = '/wp-admin/admin.php?page=framework-demo-setup';
const json = async ( page, url ) => ( await page.request.get( url ) ).json();
const framework = ( page ) => json( page, '/?framework-demo=state' );

// Any PHP message is a failure: the site shows them.
const clean = async ( page ) => {
	expect( await page.content() ).not.toMatch( /<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|critical error/ );
};

test.beforeEach( async ( { page } ) => {
	await page.goto( '/wp-admin/' );
	await page.request.get( '/?framework-demo=product' );
	await page.request.get( '/?fake-tangible-one=reset' );
} );

test( 'both plugins load, in the order this site is for', async ( { page }, { project } ) => {
	const { active } = await framework( page );
	const position = active.findIndex( ( file ) => file.endsWith( '/framework-demo.php' ) );
	expect( active ).toHaveLength( 2 );
	expect( position ).toBe( project.name === 'beside-framework-first' ? 0 : 1 );
	for ( const url of [ '/wp-admin/plugins.php', hub, setup, frameworkSetup ] ) {
		await page.goto( url );
		await clean( page );
	}
} );

test( 'connecting in one connects the other, and either can end it', async ( { page } ) => {
	await page.goto( setup );
	await page.getByRole( 'link', { name: 'Connect to tangible.one' } ).click();
	await page.getByRole( 'link', { name: 'Approve' } ).click();
	await expect( page.getByText( 'Connected as Fake Account' ) ).toBeVisible();
	expect( ( await framework( page ) ).connected ).toBe( true );

	// Ended from the framework's setup.
	await page.goto( frameworkSetup );
	await expect( page.getByText( 'Connected as Fake Account' ) ).toBeVisible();
	await page.getByRole( 'button', { name: 'Disconnect' } ).click();
	await page.goto( setup );
	await expect( page.getByRole( 'link', { name: 'Connect to tangible.one' } ) ).toBeVisible();

	// And started there, ended here.
	await page.goto( frameworkSetup );
	await page.getByRole( 'button', { name: 'Connect to tangible.one' } ).click();
	await page.getByRole( 'link', { name: 'Approve' } ).click();
	await page.goto( setup );
	await expect( page.getByText( 'Connected as Fake Account' ) ).toBeVisible();
	await page.getByRole( 'link', { name: 'Disconnect' } ).click();
	expect( ( await framework( page ) ).connected ).toBe( false );

	// Each step ran once, whichever copy handled it.
	expect( ( await json( page, '/?fake-tangible-one=requests' ) ).map( ( { path } ) => path ) ).toEqual( [
		'/api/v1/connect/exchange', '/api/v1/connect/disconnect', '/api/v1/connect/exchange', '/api/v1/connect/disconnect',
	] );
} );

test( 'a no in either is a no in both', async ( { page } ) => {
	await page.goto( setup );
	await page.getByRole( 'button', { name: 'Get started' } ).click();
	await page.getByRole( 'button', { name: "Don't share" } ).click();
	await expect( page.getByRole( 'heading', { name: 'Demo is ready' } ) ).toBeVisible();
	expect( ( await framework( page ) ).answer ).toBe( 'declined' );
	await page.goto( frameworkSetup );
	await expect( page.getByRole( 'navigation', { name: 'Setup progress' } ) ).not.toContainText( 'Usage data' );

	await page.request.get( '/?fake-tangible-one=reset' );
	await page.goto( frameworkSetup );
	await page.getByRole( 'button', { name: 'Get started' } ).click();
	await page.getByRole( 'button', { name: "Don't share" } ).click();
	await page.goto( setup );
	await expect( page.getByRole( 'navigation', { name: 'Setup progress' } ).getByRole( 'listitem' ) ).toHaveText( [ 'Welcome', 'Done' ] );
	expect( await json( page, '/?fake-tangible-one=requests' ) ).toEqual( [] );
} );

test( 'there is one Hub: the framework\'s while it shows, this package\'s otherwise', async ( { page } ) => {
	const link = page.locator( '#adminmenu a[href$="page=tangible-home"]' );
	await page.goto( hub );
	await expect( link ).toHaveCount( 1 );
	await expect( page.getByRole( 'rowheader', { name: /Framework Demo/ } ) ).toBeVisible();
	await expect( page.getByRole( 'rowheader', { name: /Connect Demo/ } ) ).toHaveCount( 0 );

	// Its code is loaded, but nothing brings its Hub.
	await page.request.get( '/?framework-demo=library' );
	await page.goto( hub );
	await expect( link ).toHaveCount( 1 );
	await expect( page.getByRole( 'rowheader', { name: /Connect Demo/ } ) ).toBeVisible();
	await clean( page );

	// Once connected, the framework shows its own again, at the same address: still one, and it can disconnect.
	await page.getByRole( 'link', { name: 'Connect this site' } ).click();
	await page.getByRole( 'link', { name: 'Approve' } ).click();
	await expect( page ).toHaveURL( /page=tangible-home/ );
	await expect( link ).toHaveCount( 1 );
	await expect( page.getByText( 'Connected as Fake Account' ) ).toBeVisible();
	await expect( page.getByRole( 'button', { name: 'Disconnect' } ) ).toBeVisible();
	await page.screenshot( { path: 'test-results/screens/12-frameworks-hub-connected.png' } );
} );

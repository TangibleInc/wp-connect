const { test, expect } = require( '@playwright/test' );

// The same demo plugin, not registered with Connect: its setup is the onboarder's alone.
test( 'without Connect, setup is whole and contacts nobody', async ( { page } ) => {
	await page.goto( '/wp-admin/' );
	await page.request.get( '/?fake-tangible-one=reset' );
	await page.goto( '/wp-admin/admin.php?page=connect-demo-setup' );

	const rail = page.getByRole( 'navigation', { name: 'Setup progress' } ).getByRole( 'listitem' );
	await expect( rail ).toHaveText( [ 'Welcome', 'Done' ] );
	await expect( page.locator( '.tgbl-welcome__form' ) ).toHaveCount( 0 );
	await page.screenshot( { path: 'test-results/screens/6-welcome-without.png', fullPage: true } );
	await page.getByRole( 'button', { name: 'Get started' } ).click();

	await expect( page.getByRole( 'heading', { name: 'Demo is ready' } ) ).toBeVisible();
	await expect( page.getByText( 'Get release notes' ) ).toHaveCount( 0 );
	await page.screenshot( { path: 'test-results/screens/7-done-without.png', fullPage: true } );
	await page.getByRole( 'button', { name: 'Finish setup' } ).click();
	await expect( page ).toHaveURL( /plugins\.php/ );
	expect( await ( await page.request.get( '/?fake-tangible-one=requests' ) ).json() ).toEqual( [] );
} );

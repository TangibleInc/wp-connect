// Browser tests run against four Playground demo sites, which need the fixtures built first
// (`npm run fixture` and `npm run fixture:framework`): the demo plugin with Connect
// (`npm run site`), the same plugin without it (`npm run site:without`), and beside a plugin on
// tangible/framework that loads first (`site:beside-first`) or last (`site:beside-last`). None
// can reach tangible.one: a must-use plugin stands in for it.
const { defineConfig } = require( '@playwright/test' );

// A static file: with --login, every WordPress URL redirects until the client holds the
// login cookie, and this readiness check keeps none.
const server = ( script, port ) => ( {
	command: `npm run ${ script }`,
	url: `http://127.0.0.1:${ port }/wp-includes/images/blank.gif`,
	timeout: 180_000,
	reuseExistingServer: ! process.env.CI,
} );

module.exports = defineConfig( {
	timeout: 60_000,
	retries: process.env.CI ? 1 : 0,
	// One site, one test at a time: they share its connection and its answers.
	workers: 1,
	reporter: process.env.CI ? [ [ 'github' ], [ 'list' ] ] : 'list',
	use: { trace: 'retain-on-failure' },
	projects: [
		{ name: 'demo', testDir: 'tests/e2e', use: { baseURL: 'http://127.0.0.1:9410' } },
		{ name: 'without', testDir: 'tests/e2e-without', use: { baseURL: 'http://127.0.0.1:9411' } },
		{ name: 'beside-framework-first', testDir: 'tests/e2e-beside', use: { baseURL: 'http://127.0.0.1:9412' } },
		{ name: 'beside-framework-last', testDir: 'tests/e2e-beside', use: { baseURL: 'http://127.0.0.1:9413' } },
	],
	webServer: [ server( 'site', 9410 ), server( 'site:without', 9411 ), server( 'site:beside-first', 9412 ), server( 'site:beside-last', 9413 ) ],
} );

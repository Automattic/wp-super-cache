import { describe, expect, beforeAll, beforeEach, test } from '@jest/globals';
import axios from 'axios';
import { updateSettings } from '../lib/plugin-settings';
import { deleteCacheDirectory, getAuthCookie, getSiteUrl } from '../lib/plugin-tools';
import { loadPage } from '../lib/test-tools';
import { resetEnvironmnt, wpcli } from '../lib/wordpress-tools';

/**
 * Requests the page with a different Host header, on a site that builds its
 * URLs from the Host (see X-WPSC-Test-Reflect-Host in mu-test-helpers.php).
 *
 * @param {string} host The Host header to send.
 * @param {string} path The path to load.
 */
async function loadPageWithHost( host: string, path = '/' ): Promise< string > {
	const response = await axios.get( getSiteUrl( path ), {
		headers: { Accept: 'text/html', Host: host, 'X-WPSC-Test-Reflect-Host': '1' },
		maxRedirects: 0,
	} );
	expect( response.status ).toBe( 200 );

	return response.data;
}

describe( 'a request on another port uses its own cache files', () => {
	beforeAll( async () => {
		await resetEnvironmnt();
		await wpcli( 'plugin', 'activate', 'wp-super-cache' );
		await updateSettings( await getAuthCookie(), {
			wp_cache_enabled: true,
		} );
	} );

	beforeEach( async () => {
		await deleteCacheDirectory();
	} );

	test( 'a request on another port does not change the canonical page', async () => {
		const other = await loadPageWithHost( 'localhost:9999' );
		expect( other ).toContain( 'localhost:9999' );

		expect( await loadPage() ).not.toContain( 'localhost:9999' );
	} );

	test( 'a request without the port does not change the canonical page', async () => {
		const other = await loadPageWithHost( 'localhost' );
		expect( other ).toContain( 'http://localhost/' );

		expect( await loadPage() ).not.toContain( 'http://localhost/' );
	} );
} );

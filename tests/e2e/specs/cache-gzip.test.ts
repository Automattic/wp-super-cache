import { describe, expect, beforeAll, beforeEach, test } from '@jest/globals';
import axios from 'axios';
import { updateSettings } from '../lib/plugin-settings';
import { deleteCacheDirectory, getAuthCookie, getSiteUrl } from '../lib/plugin-tools';
import { resetEnvironmnt, wpcli } from '../lib/wordpress-tools';

/**
 * Load a page, asking for it gzipped or not.
 *
 * @param {string}  path - Path within the test site.
 * @param {boolean} gzip - Whether to accept a gzipped response.
 */
async function loadPageWith( path: string, gzip: boolean ): Promise< string > {
	const response = await axios.get( getSiteUrl( path ), {
		headers: { Accept: 'text/html', 'Accept-Encoding': gzip ? 'gzip' : 'identity' },
	} );
	expect( response.status ).toBe( 200 );

	return response.data;
}

describe( 'compressed and uncompressed requests', () => {
	beforeAll( async () => {
		await resetEnvironmnt();
		await wpcli( 'plugin', 'activate', 'wp-super-cache' );
		await updateSettings( await getAuthCookie(), {
			wp_cache_enabled: true,
			cache_compression: true,
		} );
	} );

	beforeEach( async () => {
		await deleteCacheDirectory();
	} );

	test( 'keep separate cache files', async () => {
		const plain = await loadPageWith( '/?s=foogzip', false );
		expect( plain ).toContain( 'foogzip' );
		expect( await loadPageWith( '/?s=foogzip', false ) ).toBe( plain );

		expect( await loadPageWith( '/?s=foo', true ) ).not.toContain( 'foogzip' );
	} );
} );

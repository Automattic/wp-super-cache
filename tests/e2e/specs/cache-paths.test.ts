import { describe, expect, beforeAll, beforeEach, test } from '@jest/globals';
import { updateSettings } from '../lib/plugin-settings';
import { deleteCacheDirectory, getAuthCookie } from '../lib/plugin-tools';
import { loadPage } from '../lib/test-tools';
import { resetEnvironmnt, wpcli } from '../lib/wordpress-tools';

describe( 'a request only writes cache files its own URL is served', () => {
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

	test( 'a path the cache folder cleans up does not change the page at the clean path', async () => {
		const other = await loadPage( '/search/x()/' );
		expect( other ).toContain( 'x()' );

		expect( await loadPage( '/search/x/' ) ).not.toContain( 'x()' );
	} );
} );

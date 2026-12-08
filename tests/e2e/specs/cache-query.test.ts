import { describe, expect, beforeAll, beforeEach, test } from '@jest/globals';
import { updateSettings } from '../lib/plugin-settings';
import { deleteCacheDirectory, getAuthCookie } from '../lib/plugin-tools';
import { loadPage } from '../lib/test-tools';
import { resetEnvironmnt, wpcli } from '../lib/wordpress-tools';

describe( 'pages with a query string', () => {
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

	test( 'query strings with brackets are served from the cache', async () => {
		const first = await loadPage( '/?filter[color]=red' );
		const second = await loadPage( '/?filter[color]=red' );

		expect( first ).toBe( second );
	} );
} );

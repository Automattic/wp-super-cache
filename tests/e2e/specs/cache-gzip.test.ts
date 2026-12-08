import { describe, expect, beforeAll, test } from '@jest/globals';
import { updateSettings } from '../lib/plugin-settings';
import { getAuthCookie } from '../lib/plugin-tools';
import { loadPage } from '../lib/test-tools';
import { resetEnvironmnt, wpcli } from '../lib/wordpress-tools';

const uncompressed = { 'Accept-Encoding': 'identity' };
const compressed = { 'Accept-Encoding': 'gzip' };

describe( 'compressed and uncompressed requests', () => {
	beforeAll( async () => {
		await resetEnvironmnt();
		await wpcli( 'plugin', 'activate', 'wp-super-cache' );
		await updateSettings( await getAuthCookie(), {
			wp_cache_enabled: true,
			cache_compression: true,
		} );
	} );

	test( 'keep separate cache files', async () => {
		const plain = await loadPage( '/', { s: 'foogzip' }, uncompressed );
		expect( plain ).toContain( 'foogzip' );
		expect( await loadPage( '/', { s: 'foogzip' }, uncompressed ) ).toBe( plain );

		expect( await loadPage( '/', { s: 'foo' }, compressed ) ).not.toContain( 'foogzip' );
	} );
} );

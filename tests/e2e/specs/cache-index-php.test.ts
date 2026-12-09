import { describe, expect, afterAll, beforeAll, beforeEach, test } from '@jest/globals';
import { decodeContainerFile, writeContainerFile } from '../lib/docker-tools';
import { updateSettings } from '../lib/plugin-settings';
import { deleteCacheDirectory, getAuthCookie } from '../lib/plugin-tools';
import { loadPage } from '../lib/test-tools';
import { resetEnvironmnt, wpcli } from '../lib/wordpress-tools';

const configFile = '/var/www/html/wp-content/wp-cache-config.php';

/**
 * Take index.php off the rejected URIs, which it is on by default. Sites with
 * /index.php/ permalinks have to do this to be cached at all.
 */
async function stopRejectingIndexPhp() {
	const config = await decodeContainerFile( configFile );
	const updated = config.replace( /,\s*'index\\\\\.php'/, '' );
	expect( updated ).not.toBe( config );
	await writeContainerFile( configFile, updated );
}

async function enableCaching() {
	await wpcli( 'plugin', 'activate', 'wp-super-cache' );
	await updateSettings( await getAuthCookie(), {
		wp_cache_enabled: true,
	} );
	await stopRejectingIndexPhp();
}

describe( 'sites with /index.php/ permalinks', () => {
	let postId = '';

	beforeAll( async () => {
		await resetEnvironmnt();
		await wpcli( 'rewrite', 'structure', '/index.php/%postname%/' );
		postId = (
			await wpcli(
				'post',
				'create',
				'--post_title=Index PHP test',
				'--post_name=index-php-test',
				'--post_status=publish',
				'--porcelain'
			)
		).trim();
		await enableCaching();
	} );

	afterAll( async () => {
		if ( postId ) {
			await wpcli( 'post', 'delete', postId, '--force' );
		}
		await wpcli( 'rewrite', 'structure', '/%year%/%monthnum%/%postname%/' );
	} );

	beforeEach( async () => {
		await deleteCacheDirectory();
	} );

	test( 'posts are served from the cache', async () => {
		const first = await loadPage( '/index.php/index-php-test/' );
		expect( first ).toContain( 'Index PHP test' );

		expect( await loadPage( '/index.php/index-php-test/' ) ).toBe( first );
	} );

	test( 'editing a post clears its cached page', async () => {
		const first = await loadPage( '/index.php/index-php-test/' );
		// It was cached, so the check below means something.
		expect( await loadPage( '/index.php/index-php-test/' ) ).toBe( first );

		await wpcli( 'post', 'update', postId, '--post_title=Index PHP edited' );

		expect( await loadPage( '/index.php/index-php-test/' ) ).toContain( 'Index PHP edited' );
	} );
} );

describe( 'a request with /index.php in its path, when index.php is not rejected', () => {
	beforeAll( async () => {
		await resetEnvironmnt();
		await enableCaching();
	} );

	beforeEach( async () => {
		await deleteCacheDirectory();
	} );

	test( 'does not change the page at the path without it', async () => {
		const other = await loadPage( '/index.php/search/x()/' );
		expect( other ).toContain( 'x()' );
		// It was cached, so the check below means something.
		expect( await loadPage( '/index.php/search/x()/' ) ).toBe( other );

		expect( await loadPage( '/search/x/' ) ).not.toContain( 'x()' );
	} );
} );

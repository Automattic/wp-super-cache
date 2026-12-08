import { expect } from '@jest/globals';
import axios from 'axios';
import { getSiteUrl } from './plugin-tools';

/**
 * Loads the specified page and returns the response body. Expects a 200 response so tests fail otherwise.
 *
 * @param {string} path    The path within the test site to load.
 * @param {object} params  GET parameters to add to the URL.
 * @param {object} headers Request headers to add or override.
 */
export async function loadPage( path = '/', params = {}, headers = {} ): Promise< string > {
	const response = await axios.get( getSiteUrl( path, params ), {
		headers: { Accept: 'text/html', ...headers },
	} );
	expect( response.status ).toBe( 200 );

	return response.data;
}

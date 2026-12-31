/**
 * Tests for the changelog entries taken from PR descriptions.
 *
 * Usage: `make test-release-scripts` (or `node --test scripts/test-release-notes.mjs`).
 */
import assert from 'node:assert/strict';
import test from 'node:test';
import { getReleaseNote } from './release-notes.mjs';

const noteFrom = ( section ) =>
	getReleaseNote( { number: 1, title: 'PR title', body: `## What changed\n\nText.\n\n### Release Notes\n\n${ section }` } );

const SESSION_LINK = 'https://claude.ai/code/session_0123';
const GENERATED_BY = '🤖 Generated with [Claude Code](https://claude.com/claude-code)';

test( 'an attribution at the end of the PR stays out of the changelog', () => {
	const note = '* Fix: the first thing.\n* Fix: the second thing.';

	for ( const attribution of [
		SESSION_LINK,
		GENERATED_BY,
		'Made with [Cursor](https://cursor.com)',
		'Co-authored-by: Someone <someone@example.com>',
		`---\n\n${ GENERATED_BY }\n\n${ SESSION_LINK }`,
	] ) {
		assert.equal( noteFrom( `${ note }\n\n${ attribution }\n` ), note, attribution );
	}

	assert.equal( noteFrom( `${ note }\n${ SESSION_LINK }` ), note, 'no blank line before the attribution' );

	// Descriptions edited on github.com have CRLF line endings.
	assert.equal( noteFrom( `* Fix: a thing.\r\n\r\n${ SESSION_LINK }\r\n` ), '* Fix: a thing.' );
} );

test( 'a PR with only an attribution under the heading is left out of the changelog', () => {
	assert.equal( noteFrom( SESSION_LINK ), '' );
} );

test( 'a PR without a release notes heading is listed by its title', () => {
	assert.equal( getReleaseNote( { number: 12, title: 'PR title', body: 'Text.' } ), '* PR title (#12)' );
} );

test( 'links, tool names and layout that are part of a note are kept', () => {
	for ( const note of [
		'* Added: a guide to expert mode.\n  See https://example.com/guide',
		'* Added: a guide to expert mode:\n  https://example.com/guide',
		'* Added: a guide to expert mode:\n\nhttps://example.com/guide',
		'* Fix: a thing.\n\n  More about the thing.',
		'* Fix: pages made with [Elementor](https://example.com) are cached again.',
		'Expert mode now works when the cache is in a custom location.',
	] ) {
		assert.equal( noteFrom( note ), note );
	}
} );

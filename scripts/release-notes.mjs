// What AI tools add at the end of a PR description: a session link,
// "Generated with [Tool](link)" or a co-author, sometimes below a divider.
const ATTRIBUTION = /(^|\n)[ \t]*(-{3,}\s*\n\s*)?(https:\/\/(claude\.ai|chatgpt\.com)\/\S+|(🤖 )?(Generated|Made|Created) (with|by) \[[^\]]+\]\(\S+\)|Co-authored-by: .+)$/iu;

/**
 * Get a merged PR's changelog entry from its description.
 *
 * @param {Object} pr        The PR, as returned by `gh pr list --json number,title,body`.
 * @param {number} pr.number The PR number.
 * @param {string} pr.title  The PR title, used when the body has no release notes heading.
 * @param {string} pr.body   The PR description.
 * @return {string} The entry, or an empty string to leave the PR out of the changelog.
 */
export function getReleaseNote( { number, title, body } ) {
	const section = ( body || '' ).match( /### Release Notes([\S\s]*?)(?:\n#{1,6} |\n<!--|$)/ );

	if ( ! section ) {
		return `* ${ title } (#${ number })`;
	}
	let note = section[ 1 ].trim();
	while ( ATTRIBUTION.test( note ) ) {
		note = note.replace( ATTRIBUTION, '' ).trimEnd();
	}
	return /\w/.test( note ) ? note : '';
}

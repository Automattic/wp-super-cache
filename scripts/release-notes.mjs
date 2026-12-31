// Lines AI tools add at the end of a PR description: a session link on its own,
// "Generated with [Tool](link)", or a co-author, sometimes below a divider.
const ATTRIBUTION_LINE = /^(https?:\/\/\S+|(🤖 )?(Generated|Made|Created) (with|by) \[[^\]]+\]\(\S+\)|Co-authored-by: .+|-{3,})$/iu;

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
	const paragraphs = section[ 1 ].trim().split( /(?:\r?\n[ \t]*){2,}/ );
	while ( paragraphs.length && paragraphs.at( -1 ).split( '\n' ).every( ( line ) => ATTRIBUTION_LINE.test( line.trim() ) ) ) {
		paragraphs.pop();
	}
	const note = paragraphs.join( '\n\n' );
	return /\w/.test( note ) ? note : '';
}

import { testsCli } from './debug-log';

// The lab fixtures (tests/fixtures/lab) installed into the dev or tests site through WP-CLI.
const SRC = 'wp-content/plugins/performant-slow-plugin-finder/tests/fixtures/lab';
const MU_FILES = [ 'lab-mu-loader.php', 'lab-pages.php' ];
const PLUGINS = [ 'lab-queries', 'lab-helper', 'lab-caller', 'lab-mu-loaded', 'lab-hooks', 'lab-http', 'lab-errors' ];
const NAME = /^[a-z0-9.-]+$/;

/** 'on': copy the named plugins or mu files in (plugins are also activated); 'off': remove and deactivate them. */
export function lab( state: 'on' | 'off', names: string[] ): void {
	for ( const name of names ) {
		if ( ! NAME.test( name ) ) {
			throw new Error( `Unknown lab name: ${ name }` );
		}
		if ( MU_FILES.includes( name ) ) {
			testsCli(
				state === 'on'
					? `mkdir -p wp-content/mu-plugins && cp ${ SRC }/mu/${ name } wp-content/mu-plugins/${ name }`
					: `rm -f wp-content/mu-plugins/${ name }`
			);
			continue;
		}
		if ( ! PLUGINS.includes( name ) ) {
			throw new Error( `Unknown lab name: ${ name }` );
		}
		if ( state === 'on' ) {
			testsCli( `cp -r ${ SRC }/plugins/${ name } wp-content/plugins/${ name }` );
			if ( name === 'lab-queries' ) {
				testsCli( 'mkdir -p wp-content/cache/lab && echo "/* lab combined */" > wp-content/cache/lab/combined.min.js' );
			}
			// lab-mu-loaded is loaded by a must-use file, not activated.
			if ( name !== 'lab-mu-loaded' ) {
				testsCli( `wp plugin activate ${ name }` );
			}
		} else {
			testsCli( `wp plugin deactivate ${ name } 2>/dev/null; rm -rf wp-content/plugins/${ name }` );
			if ( name === 'lab-queries' ) {
				testsCli( 'rm -rf wp-content/cache/lab; wp option delete lab_queries_a lab_queries_b' );
			}
		}
	}
}

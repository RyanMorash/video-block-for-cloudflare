#!/usr/bin/env node
/**
 * Run the wp-codebox recipes for Video Block for Cloudflare Stream.
 *
 * Usage (from anywhere; the script switches to the plugin root):
 *
 *   node tests/codebox/run.mjs                    # phpunit, smoke, editor, frontend, admin
 *   node tests/codebox/run.mjs phpunit smoke      # selected recipes
 *   node tests/codebox/run.mjs phpunit --filter UtilsTest
 *   node tests/codebox/run.mjs --validate-only    # offline `recipe validate`
 *   node tests/codebox/run.mjs smoke --dry-run    # resolved plan, no runtime
 *   npm run test:codebox -- smoke
 *
 * Options:
 *   --validate-only        Only run `recipe validate` for each recipe.
 *   --dry-run              `recipe-run --dry-run` (plan only).
 *   --filter <pattern>     PHPUnit --filter for the phpunit recipe.
 *   --artifacts <dir>      Artifacts root (default: artifacts/codebox).
 *   --timeout <duration>   recipe-run --timeout (default: 25m).
 *   --keep-going           Run every recipe even after a failure (default: on).
 *   --bail                 Stop at the first failing recipe.
 *   --verbose              Stream wp-codebox stderr.
 *
 * wp-codebox CLI resolution (first match wins):
 *   1. WP_CODEBOX_BIN   path to the CLI entry (.js/.mjs run with node) or an executable.
 *   2. WP_CODEBOX_DIR   a wp-codebox checkout (packages/cli/dist/index.js, else bin/wp-codebox-source.mjs).
 *   3. ../wp-codebox    sibling checkout of the plugin directory.
 *   4. npx --yes wp-codebox
 *
 * The phpunit recipe mounts tests/codebox/harness/vendor (phpunit 9.6 + wp-phpunit +
 * yoast polyfills); it is installed with Composer on first use.
 * Browser/editor recipes need Playwright's Chromium for wp-codebox
 * (`node ./node_modules/playwright/cli.js install chromium` inside the wp-codebox
 * checkout; PLAYWRIGHT_BROWSERS_PATH is passed through) and a built plugin
 * (`npm run build`).
 *
 * Exit status: 0 when every selected recipe passed, 1 otherwise.
 */

/* eslint-disable no-console */

import { spawn, spawnSync } from 'node:child_process';
import {
	existsSync,
	readFileSync,
	readdirSync,
	statSync,
	writeFileSync,
	rmSync,
} from 'node:fs';
import { dirname, join, resolve, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname( fileURLToPath( import.meta.url ) );
const PLUGIN_ROOT = resolve( HERE, '..', '..' );
const ALL_RECIPES = [ 'phpunit', 'smoke', 'editor', 'frontend', 'admin' ];
const NEEDS_BUILD = new Set( [ 'smoke', 'editor', 'frontend', 'admin' ] );

/* ---------------------------------------------------------------- args -- */

function parseArgs( argv ) {
	const opts = {
		recipes: [],
		validateOnly: false,
		dryRun: false,
		filter: '',
		artifacts: join( PLUGIN_ROOT, 'artifacts', 'codebox' ),
		timeout: '25m',
		bail: false,
		verbose: false,
	};
	for ( let i = 0; i < argv.length; i++ ) {
		const arg = argv[ i ];
		const next = () => {
			if ( i + 1 >= argv.length ) {
				throw new Error( `${ arg } needs a value` );
			}
			return argv[ ++i ];
		};
		switch ( arg ) {
			case '--validate-only':
				opts.validateOnly = true;
				break;
			case '--dry-run':
				opts.dryRun = true;
				break;
			case '--filter':
				opts.filter = next();
				break;
			case '--artifacts':
				opts.artifacts = resolve( process.cwd(), next() );
				break;
			case '--timeout':
				opts.timeout = next();
				break;
			case '--bail':
				opts.bail = true;
				break;
			case '--keep-going':
				opts.bail = false;
				break;
			case '--verbose':
			case '-v':
				opts.verbose = true;
				break;
			case '--help':
			case '-h':
				opts.help = true;
				break;
			default:
				if ( arg.startsWith( '--filter=' ) ) {
					opts.filter = arg.slice( 9 );
				} else if ( arg.startsWith( '--' ) ) {
					throw new Error( `Unknown option ${ arg }` );
				} else {
					opts.recipes.push( arg.replace( /\.recipe\.json$/, '' ) );
				}
		}
	}
	if ( ! opts.recipes.length ) {
		opts.recipes = [ ...ALL_RECIPES ];
	}
	for ( const name of opts.recipes ) {
		if ( ! existsSync( recipePath( name ) ) ) {
			throw new Error(
				`Unknown recipe "${ name }" (expected one of: ${ ALL_RECIPES.join( ', ' ) })`
			);
		}
	}
	return opts;
}

function recipePath( name ) {
	return join( HERE, `${ name }.recipe.json` );
}

/* ----------------------------------------------------------------- cli -- */

function resolveCli() {
	const fromBin = process.env.WP_CODEBOX_BIN;
	if ( fromBin ) {
		const abs = resolve( process.cwd(), fromBin );
		return /\.(c|m)?js$/.test( abs )
			? { command: process.execPath, prefix: [ abs ], label: abs }
			: { command: abs, prefix: [], label: abs };
	}
	const dirs = [];
	if ( process.env.WP_CODEBOX_DIR ) {
		dirs.push( resolve( process.cwd(), process.env.WP_CODEBOX_DIR ) );
	}
	dirs.push( resolve( PLUGIN_ROOT, '..', 'wp-codebox' ) );
	for ( const dir of dirs ) {
		for ( const entry of [
			'packages/cli/dist/index.js',
			'bin/wp-codebox-source.mjs',
		] ) {
			const file = join( dir, entry );
			if ( existsSync( file ) ) {
				return {
					command: process.execPath,
					prefix: [ file ],
					label: file,
				};
			}
		}
		if ( process.env.WP_CODEBOX_DIR && dir === dirs[ 0 ] ) {
			throw new Error(
				`WP_CODEBOX_DIR=${ dir } has no packages/cli/dist/index.js; run \`npm install && npm run build\` there.`
			);
		}
	}
	return {
		command: process.platform === 'win32' ? 'npx.cmd' : 'npx',
		prefix: [ '--yes', 'wp-codebox' ],
		label: 'npx wp-codebox',
	};
}

function runCli( cli, args, { verbose } ) {
	return new Promise( ( done ) => {
		const child = spawn( cli.command, [ ...cli.prefix, ...args ], {
			cwd: PLUGIN_ROOT,
			env: process.env,
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		} );
		let stdout = '';
		let stderr = '';
		child.stdout.on( 'data', ( chunk ) => {
			stdout += chunk;
		} );
		child.stderr.on( 'data', ( chunk ) => {
			stderr += chunk;
			if ( verbose ) {
				process.stderr.write( chunk );
			}
		} );
		child.on( 'error', ( error ) =>
			done( { code: 127, stdout, stderr: stderr + String( error ) } )
		);
		child.on( 'close', ( code ) =>
			done( { code: code ?? 1, stdout, stderr } )
		);
	} );
}

function parseJson( text ) {
	const start = text.indexOf( '{' );
	const end = text.lastIndexOf( '}' );
	if ( start < 0 || end < start ) {
		return null;
	}
	try {
		return JSON.parse( text.slice( start, end + 1 ) );
	} catch {
		return null;
	}
}

/* ------------------------------------------------------------- helpers -- */

function ensureHarness() {
	const harness = join( HERE, 'harness' );
	if (
		existsSync( join( harness, 'vendor', 'autoload.php' ) ) &&
		existsSync(
			join(
				harness,
				'vendor',
				'wp-phpunit',
				'wp-phpunit',
				'includes',
				'bootstrap.php'
			)
		)
	) {
		return;
	}
	const composer = process.env.COMPOSER_BIN || 'composer';
	console.log(
		`• Installing the PHPUnit harness (${ relative( PLUGIN_ROOT, harness ) }) with ${ composer }…`
	);
	const result = spawnSync(
		composer,
		[
			'install',
			'--no-interaction',
			'--no-progress',
			'--prefer-dist',
			'--working-dir',
			harness,
		],
		{ stdio: 'inherit' }
	);
	if ( result.status !== 0 ) {
		throw new Error(
			'Composer install of tests/codebox/harness failed. Install Composer (https://getcomposer.org) or set COMPOSER_BIN.'
		);
	}
}

function checkBuild() {
	const missing = [
		'build/blocks/video/block.json',
		'build/blocks/playlist/block.json',
		'build/blocks/latest-videos/block.json',
		'build/player/index.js',
	].filter( ( file ) => ! existsSync( join( PLUGIN_ROOT, file ) ) );
	if ( missing.length ) {
		console.warn(
			`! Plugin build output missing (${ missing.join( ', ' ) }). Run \`npm run build\` first; block/editor/frontend checks will fail without it.`
		);
		return false;
	}
	return true;
}

function filesNamed( root, name, since, out = [] ) {
	if ( ! existsSync( root ) ) {
		return out;
	}
	for ( const entry of readdirSync( root, { withFileTypes: true } ) ) {
		if (
			entry.name === 'playground-internal-shared' ||
			entry.name === 'node_modules'
		) {
			continue;
		}
		const full = join( root, entry.name );
		if ( entry.isDirectory() ) {
			filesNamed( full, name, since, out );
		} else if ( entry.name === name && statSync( full ).mtimeMs >= since ) {
			out.push( full );
		}
	}
	return out;
}

function readJson( file ) {
	try {
		return JSON.parse( readFileSync( file, 'utf8' ) );
	} catch {
		return null;
	}
}

/* ---------------------------------------------------------- post-checks -- */

function checkPhpunit( dir, since ) {
	const problems = [];
	const notes = [];
	const results = filesNamed( dir, 'test-results.json', since )
		.map( readJson )
		.filter( Boolean );
	if ( ! results.length ) {
		problems.push( 'no files/test-results.json in the artifact bundle' );
		return { problems, notes };
	}
	for ( const result of results ) {
		const s = result.summary || {};
		notes.push(
			`phpunit: ${ s.passed ?? '?' } passed, ${ s.failed ?? '?' } failed, ${ s.skipped ?? '?' } skipped of ${ s.total ?? '?' }`
		);
		if ( result.status !== 'passed' ) {
			problems.push( `phpunit status "${ result.status }"` );
		}
	}
	const raw = filesNamed( dir, '.pg-test-result.txt', since );
	if ( raw.length && problems.length ) {
		const text = readFileSync( raw[ raw.length - 1 ], 'utf8' );
		notes.push(
			`phpunit output (tail):\n${ text.split( '\n' ).slice( -60 ).join( '\n' ) }`
		);
	}
	return { problems, notes };
}

function checkEditor( dir, since ) {
	const problems = [];
	const notes = [];
	const validations = filesNamed( dir, 'editor-validate-blocks.json', since )
		.map( readJson )
		.filter( Boolean );
	if ( ! validations.length ) {
		problems.push( 'no editor-validate-blocks.json artifact' );
	}
	for ( const validation of validations ) {
		const r = validation.result || {};
		const flat = [];
		const walk = ( items ) =>
			( items || [] ).forEach( ( item ) => {
				flat.push( item );
				walk( item.innerBlocks || item.inner_blocks || item.children );
			} );
		walk( r.results );
		const names = flat.map( ( item ) => item.name || item.blockName );
		notes.push(
			`editor-validate-blocks: ${ r.valid_blocks ?? '?' }/${ r.total_blocks ?? '?' } valid`
		);
		if ( ! r.total_blocks ) {
			problems.push( 'editor-validate-blocks parsed no blocks' );
		}
		if ( r.invalid_blocks ) {
			const invalid = flat
				.filter( ( item ) => item.isValid === false )
				.map(
					( item ) =>
						`${ item.name }: ${ JSON.stringify( item.issues || item.validationIssues || [] ).slice( 0, 400 ) }`
				);
			problems.push(
				`${ r.invalid_blocks } invalid block(s): ${ invalid.join( ' | ' ) }`
			);
		}
		if ( names.includes( 'core/missing' ) ) {
			problems.push(
				'a block was parsed as core/missing (block not registered in the editor)'
			);
		}
		for ( const required of [
			'vbfc/video',
			'vbfc/playlist',
			'vbfc/latest-videos',
		] ) {
			if ( ! names.includes( required ) ) {
				problems.push(
					`${ required } not found among validated blocks`
				);
			}
		}
	}
	const states = filesNamed( dir, 'editor-action-state.json', since )
		.map( readJson )
		.filter( Boolean );
	if ( ! states.length ) {
		problems.push( 'no editor-action-state.json artifact' );
	} else {
		const text = JSON.stringify( states );
		if ( ! text.includes( 'vbfc/video' ) ) {
			problems.push( 'editor-actions state does not contain vbfc/video' );
		}
		if ( ! text.includes( 'ea95132c15732412d22c1476fa83f27a' ) ) {
			problems.push(
				'vbfc/video uid attribute did not survive save + reload'
			);
		}
		notes.push( `editor-actions: ${ states.length } state snapshot(s)` );
	}
	return { problems, notes };
}

function checkSmoke( dir, since ) {
	const problems = [];
	const notes = [];
	const suites = new Map();
	for ( const file of filesNamed( dir, 'commands.jsonl', since ) ) {
		// Reports are embedded (possibly multiply escaped) in command records.
		let text = readFileSync( file, 'utf8' );
		for ( let i = 0; i < 3; i++ ) {
			text = text
				.replace( /\\"/g, '"' )
				.replace( /\\n/g, '\n' )
				.replace( /\\\\/g, '\\' );
		}
		// Numbers may be "[redacted]" in wp-codebox failure diagnostics; count checks instead.
		const heads = [
			...text.matchAll( /"suite":\s*"(\w+)",\s*"passed":/g ),
		];
		heads.forEach( ( head, index ) => {
			const segment = text.slice(
				head.index,
				index + 1 < heads.length ? heads[ index + 1 ].index : undefined
			);
			const checks = [
				...segment.matchAll(
					/"name":\s*"([^"]+)",\s*"ok":\s*(true|false)/g
				),
			];
			const passed = new Set(
				checks
					.filter( ( m ) => m[ 2 ] === 'true' )
					.map( ( m ) => m[ 1 ] )
			);
			const failed = new Set(
				checks
					.filter( ( m ) => m[ 2 ] === 'false' )
					.map( ( m ) => m[ 1 ] )
			);
			const previous = suites.get( head[ 1 ] );
			if (
				! previous ||
				previous.passed + previous.names.length <
					passed.size + failed.size
			) {
				suites.set( head[ 1 ], {
					passed: passed.size,
					failed: failed.size,
					names: [ ...failed ],
				} );
			}
		} );
	}
	for ( const [ suite, result ] of suites ) {
		notes.push(
			`${ suite }: ${ result.passed } passed, ${ result.failed } failed`
		);
		if ( result.failed ) {
			problems.push(
				`${ suite } checks failed: ${ result.names.join( '; ' ) }`
			);
		}
	}
	return { problems, notes };
}

const POST_CHECKS = {
	phpunit: checkPhpunit,
	editor: checkEditor,
	smoke: checkSmoke,
};

/* ---------------------------------------------------------------- main -- */

async function main() {
	let opts;
	try {
		opts = parseArgs( process.argv.slice( 2 ) );
	} catch ( error ) {
		console.error( String( error.message || error ) );
		process.exit( 2 );
	}
	if ( opts.help ) {
		console.log(
			readFileSync( fileURLToPath( import.meta.url ), 'utf8' ).split(
				'*/'
			)[ 0 ]
		);
		return;
	}

	const cli = resolveCli();
	console.log( `wp-codebox: ${ cli.label }` );
	console.log( `plugin:     ${ PLUGIN_ROOT }` );

	if ( ! opts.validateOnly && ! opts.dryRun ) {
		if ( opts.recipes.includes( 'phpunit' ) ) {
			ensureHarness();
		}
		if ( opts.recipes.some( ( name ) => NEEDS_BUILD.has( name ) ) ) {
			checkBuild();
		}
	}

	const summary = [];
	const temporary = [];
	for ( const name of opts.recipes ) {
		let file = recipePath( name );
		if ( name === 'phpunit' && opts.filter ) {
			const recipe = JSON.parse( readFileSync( file, 'utf8' ) );
			for ( const step of recipe.workflow.steps ) {
				if ( step.command === 'wordpress.phpunit' ) {
					step.args = step.args.map( ( arg ) =>
						arg.startsWith( 'phpunit-args-json=' )
							? `phpunit-args-json=${ JSON.stringify( [ '--testsuite', 'unit', '--filter', opts.filter ] ) }`
							: arg
					);
				}
			}
			file = join( HERE, `.phpunit-filter-${ process.pid }.recipe.json` );
			writeFileSync( file, JSON.stringify( recipe, null, 2 ) );
			temporary.push( file );
		}
		const rel = relative( PLUGIN_ROOT, file );
		const started = Date.now();
		const row = {
			name,
			status: 'pass',
			seconds: 0,
			problems: [],
			notes: [],
		};
		console.log( `\n▶ ${ name } (${ rel })` );

		const validation = await runCli(
			cli,
			[ 'recipe', 'validate', '--recipe', rel, '--json' ],
			opts
		);
		const validationJson = parseJson( validation.stdout );
		if ( validation.code !== 0 || ! validationJson?.valid ) {
			row.status = 'fail';
			row.problems.push(
				`recipe validate failed: ${ JSON.stringify( validationJson?.issues || validation.stderr.slice( -800 ) ) }`
			);
		}

		if ( row.status === 'pass' && ! opts.validateOnly ) {
			const artifacts = join( opts.artifacts, name );
			const args = [
				'recipe-run',
				'--recipe',
				rel,
				'--artifacts',
				artifacts,
				'--json',
			];
			if ( opts.dryRun ) {
				args.push( '--dry-run' );
			} else if ( opts.timeout ) {
				args.push( '--timeout', opts.timeout );
			}
			const run = await runCli( cli, args, opts );
			const json = parseJson( run.stdout );
			if ( run.code !== 0 || ( json && json.success === false ) ) {
				row.status = 'fail';
				const failed = ( json?.executions || [] ).filter(
					( e ) =>
						e &&
						( e.success === false ||
							( e.exitCode && e.exitCode !== 0 ) ) &&
						! e.advisory
				);
				for ( const execution of failed.slice( 0, 8 ) ) {
					const output = String(
						execution.stdout ??
							execution.output ??
							execution.error?.message ??
							''
					).slice( -1500 );
					row.problems.push(
						`${ execution.command || execution.id || 'step' } failed${ output ? `:\n${ output }` : '' }`
					);
				}
				if ( ! failed.length ) {
					row.problems.push(
						`recipe-run exited ${ run.code }: ${ ( json?.error?.message || run.stderr || run.stdout ).toString().slice( -1500 ) }`
					);
				}
			}
			if ( json?.advisoryFailures?.length ) {
				row.notes.push(
					`advisory failures: ${ json.advisoryFailures.map( ( f ) => f.command || f.id || JSON.stringify( f ).slice( 0, 80 ) ).join( ', ' ) }`
				);
			}
			if ( ! opts.dryRun && POST_CHECKS[ name ] ) {
				const { problems, notes } = POST_CHECKS[ name ](
					artifacts,
					started - 1000
				);
				row.notes.push( ...notes );
				if ( problems.length ) {
					row.status = 'fail';
					row.problems.push( ...problems );
				}
			}
			row.artifacts = relative( PLUGIN_ROOT, artifacts );
		}

		row.seconds = Math.round( ( Date.now() - started ) / 1000 );
		summary.push( row );
		console.log(
			`${ row.status === 'pass' ? '✔' : '✘' } ${ name } — ${ row.status } in ${ row.seconds }s`
		);
		row.notes.forEach( ( note ) => console.log( `  · ${ note }` ) );
		row.problems.forEach( ( problem ) =>
			console.log( `  ✘ ${ problem }` )
		);
		if ( row.status !== 'pass' && opts.bail ) {
			break;
		}
	}
	temporary.forEach( ( file ) => rmSync( file, { force: true } ) );

	console.log( '\nSummary' );
	for ( const row of summary ) {
		console.log(
			`  ${ row.status === 'pass' ? 'PASS' : 'FAIL' }  ${ row.name.padEnd( 9 ) } ${ String( row.seconds ).padStart( 4 ) }s${ row.artifacts ? `  ${ row.artifacts }` : '' }`
		);
	}
	const failed = summary.filter( ( row ) => row.status !== 'pass' );
	process.exitCode =
		failed.length || summary.length < opts.recipes.length ? 1 : 0;
}

main().catch( ( error ) => {
	console.error( error?.stack || String( error ) );
	process.exit( 1 );
} );

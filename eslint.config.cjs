/**
 * ESLint flat config: the `@wordpress/scripts` defaults, plus knowledge that the
 * `@wordpress/*` script packages are WordPress-provided externals (wp.* globals
 * resolved by the dependency-extraction webpack plugin), so they are neither
 * installed nor listed in package.json.
 */
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

const WP_EXTERNALS = [
	'@wordpress/a11y',
	'@wordpress/api-fetch',
	'@wordpress/blob',
	'@wordpress/block-editor',
	'@wordpress/blocks',
	'@wordpress/components',
	'@wordpress/compose',
	'@wordpress/core-data',
	'@wordpress/data',
	'@wordpress/date',
	'@wordpress/dom-ready',
	'@wordpress/editor',
	'@wordpress/element',
	'@wordpress/hooks',
	'@wordpress/html-entities',
	'@wordpress/i18n',
	'@wordpress/is-shallow-equal',
	'@wordpress/keycodes',
	'@wordpress/notices',
	'@wordpress/primitives',
	'@wordpress/server-side-render',
	'@wordpress/url',
];

module.exports = [
	...defaultConfig,
	{
		files: [ 'src/**/*.js' ],
		settings: {
			'import/core-modules': WP_EXTERNALS,
		},
	},
];

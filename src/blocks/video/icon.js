/**
 * Icons used by the Cloudflare Stream video block and its controls.
 */
import { Path, SVG, Rect } from '@wordpress/components';

/**
 * Block icon: a camera body with a play triangle and a small "stream" cloud
 * arc, readable at 24px in the inserter.
 */
export const VideoBlockIcon = (
	<SVG
		width="24"
		height="24"
		viewBox="0 0 24 24"
		xmlns="http://www.w3.org/2000/svg"
	>
		<Path
			fillRule="evenodd"
			clipRule="evenodd"
			d="M4 5.5h11A2.5 2.5 0 0 1 17.5 8v1.38l3.36-2.02A.75.75 0 0 1 22 8v8a.75.75 0 0 1-1.14.64l-3.36-2.02V16a2.5 2.5 0 0 1-2.5 2.5H4A2.5 2.5 0 0 1 1.5 16V8A2.5 2.5 0 0 1 4 5.5Zm0 1.5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h11a1 1 0 0 0 1-1V8a1 1 0 0 0-1-1H4Zm13.5 4.12v1.76l3 1.8V9.32l-3 1.8Z"
		/>
		<Path d="M7.5 9.2v5.6a.4.4 0 0 0 .6.35l4.8-2.8a.4.4 0 0 0 0-.7l-4.8-2.8a.4.4 0 0 0-.6.35Z" />
	</SVG>
);

/**
 * Captions / subtitles icon (port of VideoPress `tracksIcon`).
 */
export const captionsIcon = (
	<SVG
		width="24"
		height="24"
		viewBox="0 0 24 24"
		xmlns="http://www.w3.org/2000/svg"
	>
		<Path d="M7 15.5H17V17H7V15.5Z" />
		<Path d="M17 12.5H7V14H17V12.5Z" />
		<Path
			fillRule="evenodd"
			clipRule="evenodd"
			d="M18.7 3H5.3C4 3 3 4 3 5.3V18.7C3 20 4 21 5.3 21H18.7C20 21 21 20 21 18.7V5.3C21 4 20 3 18.7 3ZM19.5 18.7C19.5 19.1 19.1 19.5 18.7 19.5H5.3C4.9 19.5 4.5 19.1 4.5 18.7V5.3C4.5 4.9 4.9 4.5 5.3 4.5H18.7C19.1 4.5 19.5 4.9 19.5 5.3V18.7Z"
		/>
	</SVG>
);

/**
 * Chapters icon: a timeline split into segments.
 */
export const chaptersIcon = (
	<SVG
		width="24"
		height="24"
		viewBox="0 0 24 24"
		xmlns="http://www.w3.org/2000/svg"
	>
		<Rect x="3" y="11" width="5" height="2" rx="1" />
		<Rect x="9.5" y="11" width="5" height="2" rx="1" />
		<Rect x="16" y="11" width="5" height="2" rx="1" />
		<Path d="M8.75 6.5v11h-1.5v-11h1.5ZM16.75 6.5v11h-1.5v-11h1.5Z" />
	</SVG>
);

/**
 * Scissors icon used by the trim control.
 */
export const trimIcon = (
	<SVG
		width="24"
		height="24"
		viewBox="0 0 24 24"
		xmlns="http://www.w3.org/2000/svg"
	>
		<Path
			fillRule="evenodd"
			clipRule="evenodd"
			d="M6.5 3.5a3 3 0 0 1 2.73 4.24L12 10.5l6.47-6.47 1.06 1.06L13.06 11.56l-.01.01 6.48 6.48-1.06 1.06L12 12.62l-2.77 2.77A3 3 0 1 1 8.17 14.33L10.94 11.56 8.17 8.8A3 3 0 1 1 6.5 3.5Zm0 1.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Zm0 10.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Z"
		/>
	</SVG>
);

/**
 * Cloud upload icon shown on the "Move to Cloudflare Stream" button.
 */
export const moveToStreamIcon = (
	<SVG
		width="24"
		height="24"
		viewBox="0 0 24 24"
		xmlns="http://www.w3.org/2000/svg"
	>
		<Path d="M17.3 10.1A5.5 5.5 0 0 0 6.7 9.06 4.25 4.25 0 0 0 7.25 17.5H10V16H7.25a2.75 2.75 0 0 1-.17-5.5l.6-.04.15-.58a4 4 0 0 1 7.84.9l.08.66.66.06A2.25 2.25 0 0 1 16.75 16H14v1.5h2.75a3.75 3.75 0 0 0 .55-7.4Z" />
		<Path d="M12 10.94 9.47 13.47l1.06 1.06.72-.72V19h1.5v-5.19l.72.72 1.06-1.06L12 10.94Z" />
	</SVG>
);

export default VideoBlockIcon;

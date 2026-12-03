<?php
/**
 * Smoke assertions on server-rendered markup (blocks, shortcodes, embeds),
 * executed inside the wp-codebox runtime after tests/codebox/seed.php.
 *
 * Prints a JSON report (VBFC_Codebox::finish) and exits 1 on any failure.
 *
 * @package VideoBlockForCloudflare\Tests
 */

defined( 'ABSPATH' ) || exit( 1 );

if ( ! class_exists( 'VBFC_Codebox' ) ) {
	echo "VBFC_Codebox helpers missing: mount tests/codebox/cf-api-mock as an mu-plugin.\n";
	exit( 1 );
}

$c = 'VBFC_Codebox';
wp_set_current_user( 0 );

/**
 * All [data-vbfc-player] configs in some HTML.
 *
 * @param string $html HTML.
 * @return array[]
 */
function vbfc_smoke_configs( $html ) {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>' );
	libxml_clear_errors();
	$out = array();
	foreach ( ( new DOMXPath( $doc ) )->query( '//*[@data-vbfc-player]' ) as $node ) {
		$out[] = json_decode( $node->getAttribute( 'data-vbfc-player' ), true );
	}
	return $out;
}

/**
 * XPath for some HTML.
 *
 * @param string $html HTML.
 * @return DOMXPath
 */
function vbfc_smoke_xpath( $html ) {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>' );
	libxml_clear_errors();
	return new DOMXPath( $doc );
}

$registry = WP_Block_Type_Registry::get_instance();
foreach ( array( 'vbfc/video', 'vbfc/playlist', 'vbfc/latest-videos' ) as $name ) {
	$c::check( "block $name registered", $registry->is_registered( $name ) );
}
$c::check( 'script vbfc-player registered', wp_script_is( 'vbfc-player', 'registered' ) );
$c::check( 'style vbfc-player registered', wp_style_is( 'vbfc-player', 'registered' ) );
$c::check( 'shortcode [vbfc]', shortcode_exists( 'vbfc' ) );
$c::check( 'shortcode [cloudflare_stream]', shortcode_exists( 'cloudflare_stream' ) );

/* ----- vbfc/video ----- */
$html    = do_blocks( '<!-- wp:vbfc/video {"uid":"' . CF_Mock::UID_READY . '","caption":"Hello","seekbarColor":"#ff5a00","align":"wide","autoplay":true} /-->' );
$x       = vbfc_smoke_xpath( $html );
$configs = vbfc_smoke_configs( $html );
$c::check( 'video: figure.wp-block-vbfc-video.vbfc-player', 1 === $x->query( '//figure[contains(concat(" ",@class," ")," wp-block-vbfc-video ") and contains(concat(" ",@class," ")," vbfc-player ")]' )->length, $html );
$c::check( 'video: alignwide', 1 === $x->query( '//figure[contains(concat(" ",@class," ")," alignwide ")]' )->length, $html );
$c::check( 'video: facade with config', 1 === count( $configs ) && CF_Mock::UID_READY === $configs[0]['uid'], $configs );
$c::check( 'video: play button', 1 === $x->query( '//button[contains(@class,"vbfc-player__play")]' )->length );
$c::check( 'video: figcaption', 1 === $x->query( '//figcaption[contains(@class,"wp-element-caption")]' )->length );
$c::check( 'video: seekbar CSS var', false !== strpos( $html, '--vbfc-seekbar' ) );
if ( $configs ) {
	$cfg = $configs[0];
	$c::check( 'video: HLS source on customer host', isset( $cfg['sources'][0]['src'] ) && false !== strpos( $cfg['sources'][0]['src'], 'customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . CF_Mock::UID_READY . '/manifest/video.m3u8' ), $cfg );
	$c::check( 'video: autoplay forces muted', ! empty( $cfg['autoplay'] ) && ! empty( $cfg['muted'] ) && ! empty( $cfg['playsinline'] ), $cfg );
	$c::check( 'video: needsToken false for public', false === $cfg['needsToken'], $cfg );
}
$c::check( 'video: player script enqueued', wp_script_is( 'vbfc-player', 'enqueued' ) );

/* ----- private ----- */
$private = do_blocks( '<!-- wp:vbfc/video {"uid":"' . CF_Mock::UID_PRIVATE . '"} /-->' );
$pcfg    = vbfc_smoke_configs( $private );
$c::check( 'private: needsToken and no sources', $pcfg && true === $pcfg[0]['needsToken'] && array() === $pcfg[0]['sources'], $pcfg );
$c::check( 'private: no manifest URL or token in HTML', false === strpos( $private, 'manifest/video.m3u8' ) && false === strpos( $private, 'eyJ' ), $private );

/* ----- invalid uid ----- */
$c::check( 'video: invalid uid renders nothing', '' === trim( do_blocks( '<!-- wp:vbfc/video {"uid":"nope"} /-->' ) ) );

/* ----- playlist + latest ----- */
$playlist_id = (string) get_option( 'vbfc_codebox_playlist_id', '' );
$playlist    = do_blocks( '<!-- wp:vbfc/playlist {"source":"index","playlistId":"' . $playlist_id . '","title":"Smoke"} /-->' );
$px          = vbfc_smoke_xpath( $playlist );
$c::check( 'playlist: root with data-vbfc-playlist', 1 === $px->query( '//div[contains(@class,"vbfc-playlist") and @data-vbfc-playlist]' )->length, $playlist );
$c::check( 'playlist: two entries', 2 === $px->query( '//li[contains(@class,"vbfc-playlist__entry")]' )->length, $playlist );
$c::check( 'playlist: first entry active', 1 === $px->query( '//li[contains(@class,"vbfc-playlist__entry") and contains(@class,"is-active")]' )->length );
$c::check( 'playlist: stage player', 1 === $px->query( '//*[contains(@class,"vbfc-playlist__stage")]//*[@data-vbfc-player]' )->length );

$latest = do_blocks( '<!-- wp:vbfc/latest-videos {"count":5} /-->' );
$lx     = vbfc_smoke_xpath( $latest );
$luids  = array();
foreach ( $lx->query( '//li[@data-vbfc-entry]' ) as $li ) {
	$entry   = json_decode( $li->getAttribute( 'data-vbfc-entry' ), true );
	$luids[] = isset( $entry['uid'] ) ? $entry['uid'] : '';
}
$c::check( 'latest-videos: includes the public ready video', in_array( CF_Mock::UID_READY, $luids, true ), $luids );
$c::check( 'latest-videos: excludes processing videos', ! in_array( CF_Mock::UID_PROCESSING, $luids, true ) || 'ready' === get_post_meta( VideoBlockForCloudflare\Attachment::find_by_uid( CF_Mock::UID_PROCESSING ), '_vbfc_status', true ), $luids );
$c::check( 'latest-videos: excludes private videos for visitors', ! in_array( CF_Mock::UID_PRIVATE, $luids, true ), $luids );

/* ----- shortcodes ----- */
$short = do_shortcode( '[vbfc ' . CF_Mock::UID_READY . ' w="640" at="5" loop="yes"]' );
$scfg  = vbfc_smoke_configs( $short );
$c::check( 'shortcode: renders player', $scfg && CF_Mock::UID_READY === $scfg[0]['uid'], $short );
$c::check( 'shortcode: at= sets startTime', $scfg && 5 == $scfg[0]['startTime'], $scfg ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
$c::check( 'shortcode: loop', $scfg && true === $scfg[0]['loop'], $scfg );
$alias = vbfc_smoke_configs( do_shortcode( '[cloudflare_stream https://watch.cloudflarestream.com/' . CF_Mock::UID_READY . ']' ) );
$c::check( 'shortcode alias with URL', $alias && CF_Mock::UID_READY === $alias[0]['uid'], $alias );

/* ----- embeds ----- */
global $wp_embed;
$embed = vbfc_smoke_configs( $wp_embed->autoembed( "\nhttps://customer-" . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . CF_Mock::UID_READY . "/watch\n" ) );
$c::check( 'embed: Stream URL on its own line', $embed && CF_Mock::UID_READY === $embed[0]['uid'], $embed );
$video_sc = vbfc_smoke_configs( do_shortcode( '[video src="https://customer-' . CF_Mock::CUSTOMER_CODE . '.cloudflarestream.com/' . CF_Mock::UID_READY . '/manifest/video.m3u8"]' ) );
$c::check( 'embed: [video] override for Stream URLs', $video_sc && CF_Mock::UID_READY === $video_sc[0]['uid'], $video_sc );

/* ----- seeded posts render through the_content ----- */
$posts = (array) get_option( 'vbfc_codebox_posts', array() );
foreach ( array( 'vbfc-smoke-block', 'vbfc-smoke-shortcode', 'vbfc-smoke-embed', 'vbfc-smoke-playlist', 'vbfc-smoke-private' ) as $slug ) {
	if ( empty( $posts[ $slug ] ) ) {
		$c::check( "post $slug seeded", false );
		continue;
	}
	$GLOBALS['post'] = get_post( $posts[ $slug ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $GLOBALS['post'] );
	$content = apply_filters( 'the_content', $GLOBALS['post']->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	wp_reset_postdata();
	$c::check( "post $slug renders a player", count( vbfc_smoke_configs( $content ) ) > 0, substr( $content, 0, 2000 ) );
}

VBFC_Codebox::finish( 'render' );

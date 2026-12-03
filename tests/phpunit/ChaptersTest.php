<?php
/**
 * Chapters (spec §5.4).
 *
 * @package VideoBlockForCloudflare\Tests
 */

use VideoBlockForCloudflare\Chapters;

/**
 * @covers \VideoBlockForCloudflare\Chapters
 */
class ChaptersTest extends VBFC_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_classes( 'Chapters' );
	}

	public function test_parse_basic() {
		$description = "Welcome to the trail.\n\n00:00 Intro\n01:05 The climb\n12:30 - Summit\n1:02:03 Descent";
		$this->assertSame(
			array(
				array(
					'start' => 0,
					'title' => 'Intro',
				),
				array(
					'start' => 65,
					'title' => 'The climb',
				),
				array(
					'start' => 750,
					'title' => 'Summit',
				),
				array(
					'start' => 3723,
					'title' => 'Descent',
				),
			),
			$this->normalize( Chapters::parse( $description, 4000 ) )
		);
	}

	public function test_parse_accepts_separators_and_whitespace() {
		$chapters = $this->normalize( Chapters::parse( "  0:00 – Start\n0:30: Middle\n1:00 — End", 120 ) );
		$this->assertSame( array( 'Start', 'Middle', 'End' ), array_column( $chapters, 'title' ) );
		$this->assertSame( array( 0, 30, 60 ), array_column( $chapters, 'start' ) );
	}

	public function test_parse_requires_first_chapter_at_zero() {
		$this->assertSame( array(), Chapters::parse( "00:10 Intro\n01:00 Next", 120 ) );
	}

	public function test_parse_requires_at_least_two_chapters() {
		$this->assertSame( array(), Chapters::parse( '00:00 Only one', 120 ) );
		$this->assertCount( 2, Chapters::parse( "00:00 One\n00:05 Two", 120 ) );
	}

	public function test_parse_requires_strictly_increasing() {
		$this->assertSame( array(), Chapters::parse( "00:00 A\n02:00 B\n01:00 C", 300 ) );
		$this->assertSame( array(), Chapters::parse( "00:00 A\n01:00 B\n01:00 C", 300 ) );
	}

	public function test_parse_without_chapters() {
		$this->assertSame( array(), Chapters::parse( '', 0 ) );
		$this->assertSame( array(), Chapters::parse( 'Just a description with 12:30 in the middle of a line.', 0 ) );
	}

	public function test_generate_vtt() {
		$vtt = Chapters::generate_vtt(
			array(
				array(
					'start' => 0,
					'title' => 'Intro',
				),
				array(
					'start' => 65,
					'title' => 'The climb',
				),
			),
			125.5
		);
		$this->assertStringStartsWith( "WEBVTT\n", $vtt );
		$this->assertStringContainsString( "00:00:00.000 --> 00:01:05.000\nIntro", $vtt );
		$this->assertStringContainsString( "00:01:05.000 --> 00:02:05.500\nThe climb", $vtt );
		$this->assertSame( 2, substr_count( $vtt, '-->' ) );
	}

	public function test_generate_vtt_unknown_duration_ends_last_cue_an_hour_later() {
		$vtt = Chapters::generate_vtt(
			array(
				array(
					'start' => 0,
					'title' => 'A',
				),
				array(
					'start' => 30,
					'title' => 'B',
				),
			),
			0
		);
		$this->assertStringContainsString( '00:00:30.000 --> 01:00:30.000', $vtt );
	}


	public function test_update_for_attachment() {
		$id = $this->create_stream_attachment();
		update_post_meta( $id, '_vbfc_duration', 125.5 );
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => "Trail video\n00:00 Intro\n01:05 Climb",
			)
		);
		Chapters::update_for_attachment( $id );
		$vtt = get_post_meta( $id, '_vbfc_chapters_vtt', true );
		$this->assertStringStartsWith( 'WEBVTT', $vtt );
		$this->assertStringContainsString( 'Climb', $vtt );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'No chapters here',
			)
		);
		Chapters::update_for_attachment( $id );
		$this->assertSame( '', get_post_meta( $id, '_vbfc_chapters_vtt', true ) );
	}

	/**
	 * Cast starts to int for comparisons (implementations may return floats).
	 *
	 * @param array $chapters Chapters.
	 * @return array
	 */
	private function normalize( array $chapters ) {
		return array_map(
			static function ( $c ) {
				return array(
					'start' => (int) round( $c['start'] ),
					'title' => $c['title'],
				);
			},
			$chapters
		);
	}
}

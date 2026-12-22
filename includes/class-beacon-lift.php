<?php
/**
 * Display-only views for Beacon lift and per-page visibility readings.
 *
 * Beacon remains the authority for measurement states and counts. This class
 * only turns admitted values into bounded WordPress display data.
 *
 * @package Beacon
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lift and visibility display helpers.
 */
class Beacon_Lift {

	const FOLLOWUP_CHECKS = 4;
	const SERVICE_TOTAL   = 11;

	/**
	 * No hooks: this service is a pure display adapter.
	 */
	public function register() {}

	/**
	 * Present a server-owned lift reading without inventing a range or verdict.
	 *
	 * @param array $lift Admitted lift reading.
	 * @return array { label, line, early }.
	 */
	public function lift_view( array $lift ) {
		$early = isset( $lift['followupChecks'] ) && is_int( $lift['followupChecks'] ) && $lift['followupChecks'] >= 0
			&& $lift['followupChecks'] < self::FOLLOWUP_CHECKS && 'stopped' !== ( $lift['state'] ?? '' );
		$label = $early ? __( 'Early read', 'mantar-beacon-answer-readiness' ) : ( isset( $lift['label'] ) && is_string( $lift['label'] ) ? $lift['label'] : '' );
		$line  = '';
		$c     = isset( $lift['counts']['treated'] ) ? $lift['counts']['treated'] : null;
		if ( isset( $lift['state'] ) && 'stopped' !== $lift['state'] && is_array( $c ) && isset( $c['before'], $c['after'], $c['pairs'] ) && is_int( $c['before'] ) && is_int( $c['after'] ) && is_int( $c['pairs'] ) && $c['pairs'] > 0 && $c['before'] >= 0 && $c['after'] >= 0 && $c['before'] <= $c['pairs'] && $c['after'] <= $c['pairs'] ) {
			/* translators: 1: citations after, 2: comparable answer pairs, 3: citations before. */
			$line = sprintf( __( 'Cited in %1$d of %2$d answers after the change, %3$d of %2$d before.', 'mantar-beacon-answer-readiness' ), $c['after'], $c['pairs'], $c['before'] );
		}
		return array(
			'label' => $label,
			'line'  => $line,
			'early' => $early,
		);
	}

	/**
	 * Count distinct services that named the page and list admitted questions.
	 *
	 * @param array|null $mentions Normalized readiness mention rows.
	 * @return array|null { named, total, label, questions } or null when unavailable.
	 */
	public function visibility_view( $mentions ) {
		if ( null === $mentions ) {
			return null;
		}
		$services = array();
		$questions = array();
		foreach ( (array) $mentions as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$engine = isset( $row['engine'] ) && is_string( $row['engine'] ) ? trim( $row['engine'] ) : '';
			$count  = isset( $row['count'] ) && is_numeric( $row['count'] ) ? (float) $row['count'] : 0;
			if ( '' !== $engine && $count > 0 ) {
				$services[ strtolower( $engine ) ] = true;
			}
			$prompt = isset( $row['prompt'] ) && is_string( $row['prompt'] ) ? trim( $row['prompt'] ) : '';
			if ( '' !== $prompt && ! in_array( $prompt, $questions, true ) && count( $questions ) < 100 ) {
				$questions[] = $prompt;
			}
		}
		$named = min( count( $services ), self::SERVICE_TOTAL );
		/* translators: 1: services that named this page, 2: all services Beacon checks. */
		$label = sprintf( __( 'Named by %1$d of %2$d', 'mantar-beacon-answer-readiness' ), $named, self::SERVICE_TOTAL );
		return array(
			'named'     => $named,
			'total'     => self::SERVICE_TOTAL,
			'label'     => $label,
			'questions' => $questions,
		);
	}
}

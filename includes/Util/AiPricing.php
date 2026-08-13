<?php
/**
 * AI pricing map for high-confidence cost estimation.
 *
 * Provides per-model input/output pricing for direct OpenAI and Anthropic
 * calls only. OpenRouter and other aggregators are tokens-only (cost = null)
 * because price depends on the upstream route and cannot be reliably
 * determined from the response body alone.
 *
 * Prices are approximate as of Aug 2026 and stored as USD per 1K tokens.
 * Only high-confidence values are included; missing models return null to
 * avoid guessing.
 *
 * @package Scrutoscope
 */

namespace Scrutoscope\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Pricing table and cost helper.
 */
class AiPricing {

	/**
	 * Pricing map: model key (lowercase) => [input per 1k, output per 1k] in USD.
	 *
	 * Sources: public provider pricing pages Aug 2026 (approximate, high-confidence).
	 * - OpenAI: gpt-4o, gpt-4o-mini, gpt-4-turbo, gpt-3.5-turbo.
	 * - Anthropic: claude-3-5-sonnet-latest, claude-3-5-haiku, claude-3-opus.
	 *
	 * @var array<string,array{input:float,output:float}>
	 */
	const PRICING = array(
		// OpenAI direct.
		'gpt-4o'                     => array(
			'input'  => 0.0025,
			'output' => 0.01,
		),
		'gpt-4o-mini'                => array(
			'input'  => 0.00015,
			'output' => 0.0006,
		),
		'gpt-4-turbo'                => array(
			'input'  => 0.01,
			'output' => 0.03,
		),
		'gpt-3.5-turbo'              => array(
			'input'  => 0.0005,
			'output' => 0.0015,
		),
		// Aliases that map to same price families (kept explicit for fast path).
		'gpt-4o-2024-08-06'           => array(
			'input'  => 0.0025,
			'output' => 0.01,
		),
		'gpt-4o-2024-11-20'           => array(
			'input'  => 0.0025,
			'output' => 0.01,
		),
		'gpt-4-turbo-2024-04-09'      => array(
			'input'  => 0.01,
			'output' => 0.03,
		),
		'gpt-3.5-turbo-0125'          => array(
			'input'  => 0.0005,
			'output' => 0.0015,
		),
		'gpt-3.5-turbo-1106'          => array(
			'input'  => 0.0005,
			'output' => 0.0015,
		),

		// Anthropic direct.
		'claude-3-5-sonnet-latest'    => array(
			'input'  => 0.003,
			'output' => 0.015,
		),
		'claude-3-5-sonnet-20241022'  => array(
			'input'  => 0.003,
			'output' => 0.015,
		),
		'claude-3-5-sonnet-20240620'  => array(
			'input'  => 0.003,
			'output' => 0.015,
		),
		'claude-3-5-sonnet'           => array(
			'input'  => 0.003,
			'output' => 0.015,
		),
		'claude-3-5-haiku-latest'     => array(
			'input'  => 0.0008,
			'output' => 0.004,
		),
		'claude-3-5-haiku-20241022'   => array(
			'input'  => 0.0008,
			'output' => 0.004,
		),
		'claude-3-5-haiku'            => array(
			'input'  => 0.0008,
			'output' => 0.004,
		),
		'claude-3-opus-latest'        => array(
			'input'  => 0.015,
			'output' => 0.075,
		),
		'claude-3-opus-20240229'      => array(
			'input'  => 0.015,
			'output' => 0.075,
		),
		'claude-3-opus'               => array(
			'input'  => 0.015,
			'output' => 0.075,
		),
		'claude-3-haiku-20240307'     => array(
			'input'  => 0.00025,
			'output' => 0.00125,
		),
	);

	/**
	 * Lookup pricing for a model name.
	 *
	 * Case-insensitive. Tries exact match first, then strips a trailing
	 * date suffix (e.g. -20241022) and retries, then falls back to base
	 * family prefix for known families.
	 *
	 * @param string|null $model Model name from response or request.
	 * @return array{input:float,output:float}|null Pricing or null when unknown.
	 */
	public static function get_price( $model ) {
		if ( ! is_string( $model ) || '' === $model ) {
			return null;
		}

		$m = strtolower( trim( $model ) );
		if ( '' === $m ) {
			return null;
		}

		// Direct hit.
		if ( isset( self::PRICING[ $m ] ) ) {
			return self::PRICING[ $m ];
		}

		// Strip trailing date like -20241022 or -2024-08-06 (two attempts).
		$stripped = preg_replace( '/-\d{8}$/', '', $m );
		if ( $stripped !== $m && isset( self::PRICING[ $stripped ] ) ) {
			return self::PRICING[ $stripped ];
		}
		$stripped2 = preg_replace( '/-\d{4}-\d{2}-\d{2}$/', '', $stripped !== $m ? $stripped : $m );
		if ( $stripped2 !== $m && isset( self::PRICING[ $stripped2 ] ) ) {
			return self::PRICING[ $stripped2 ];
		}

		// Prefix family fallback — only for high-confidence families.
		$families = array( 'gpt-4o-mini', 'gpt-4o', 'gpt-4-turbo', 'gpt-3.5-turbo', 'claude-3-5-sonnet', 'claude-3-5-haiku', 'claude-3-opus', 'claude-3-haiku' );
		foreach ( $families as $fam ) {
			if ( 0 === strpos( $m, $fam ) ) {
				if ( isset( self::PRICING[ $fam ] ) ) {
					return self::PRICING[ $fam ];
				}
				// Try longest prefix match already in map.
				foreach ( self::PRICING as $key => $price ) {
					if ( 0 === strpos( $m, $key ) ) {
						return $price;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Calculate cost in USD from token counts and model.
	 *
	 * Returns null when pricing is unknown, tokens are not numeric, or model
	 * is missing — caller should treat null as "tokens only, no cost".
	 *
	 * @param int|float|null $prompt_tokens     Prompt / input tokens.
	 * @param int|float|null $completion_tokens Completion / output tokens.
	 * @param string|null    $model             Model name.
	 * @return float|null Cost in USD or null.
	 */
	public static function calculate_cost( $prompt_tokens, $completion_tokens, $model ) {
		$price = self::get_price( $model );
		if ( null === $price ) {
			return null;
		}

		if ( null === $prompt_tokens && null === $completion_tokens ) {
			return null;
		}

		$pt = is_numeric( $prompt_tokens ) ? (float) $prompt_tokens : 0.0;
		$ct = is_numeric( $completion_tokens ) ? (float) $completion_tokens : 0.0;

		if ( $pt < 0 || $ct < 0 ) {
			return null;
		}

		if ( 0 === $pt && 0 === $ct ) {
			return null;
		}

		$cost = ( $pt / 1000.0 ) * (float) $price['input'] + ( $ct / 1000.0 ) * (float) $price['output'];

		return round( $cost, 6 );
	}
}

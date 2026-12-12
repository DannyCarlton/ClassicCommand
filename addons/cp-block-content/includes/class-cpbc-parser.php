<?php
/**
 * Block markup parser.
 *
 * ClassicPress stubs parse_blocks() to return an empty array, so the block
 * grammar has to be reimplemented here. The output deliberately mirrors the
 * shape WordPress produces - blockName, attrs, innerBlocks, innerHTML,
 * innerContent - so render callbacks written against this plugin stay portable.
 *
 * @package CP_Block_Content
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPBC_Parser {

	/**
	 * Block delimiter grammar, matching the pattern WordPress core uses.
	 *
	 * Captures:
	 *   closer    - the leading slash of a closing delimiter
	 *   namespace - "core/" style prefix, optional
	 *   name      - the block name
	 *   attrs     - the JSON attribute object, optional
	 *   void      - the trailing slash of a self-closing delimiter
	 */
	const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?!}\s+\/?-->).)*?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * Parse a document into a list of blocks.
	 *
	 * @param string $document Post content.
	 * @return array List of block arrays.
	 */
	public static function parse( $document ) {
		if ( '' === trim( (string) $document ) ) {
			return array();
		}

		// Nothing to parse. Hand the whole thing back as freeform content.
		if ( false === strpos( $document, '<!-- wp:' ) && false === strpos( $document, '<!--wp:' ) ) {
			return array( self::freeform( $document ) );
		}

		$found = preg_match_all(
			self::DELIMITER,
			$document,
			$matches,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);

		if ( ! $found ) {
			return array( self::freeform( $document ) );
		}

		$output = array();
		$stack  = array();
		$cursor = 0;

		foreach ( $matches as $match ) {
			$start  = $match[0][1];
			$length = strlen( $match[0][0] );
			$end    = $start + $length;

			$is_closer = ! empty( $match['closer'][0] );
			$is_void   = ! empty( $match['void'][0] );

			$name = ( isset( $match['namespace'][0] ) && '' !== $match['namespace'][0] )
				? $match['namespace'][0] . $match['name'][0]
				: 'core/' . $match['name'][0];

			// Text sitting between the previous delimiter and this one.
			if ( $start > $cursor ) {
				self::add_html( $output, $stack, substr( $document, $cursor, $start - $cursor ) );
			}

			$cursor = $end;

			if ( $is_void ) {
				$block = self::block( $name, self::attrs( $match ) );
				self::add_block( $output, $stack, $block );
				continue;
			}

			if ( ! $is_closer ) {
				$stack[] = self::block( $name, self::attrs( $match ) );
				continue;
			}

			// Closing delimiter. Pop the frame it belongs to.
			if ( empty( $stack ) ) {
				// Orphaned closer. Ignore it rather than corrupting the tree.
				continue;
			}

			$block = array_pop( $stack );
			self::add_block( $output, $stack, $block );
		}

		// Trailing text after the final delimiter.
		if ( $cursor < strlen( $document ) ) {
			self::add_html( $output, $stack, substr( $document, $cursor ) );
		}

		// Unclosed blocks. Flush them so their content is not lost.
		while ( ! empty( $stack ) ) {
			$block = array_pop( $stack );
			self::add_block( $output, $stack, $block );
		}

		return $output;
	}

	/**
	 * Decode a delimiter's JSON attributes.
	 *
	 * @param array $match preg match set.
	 * @return array
	 */
	private static function attrs( $match ) {
		if ( empty( $match['attrs'][0] ) ) {
			return array();
		}

		$attrs = json_decode( trim( $match['attrs'][0] ), true );

		return is_array( $attrs ) ? $attrs : array();
	}

	/**
	 * Build an empty block array.
	 *
	 * @param string $name  Block name.
	 * @param array  $attrs Block attributes.
	 * @return array
	 */
	private static function block( $name, $attrs ) {
		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * Build a freeform (non-block) chunk.
	 *
	 * @param string $html Raw HTML.
	 * @return array
	 */
	private static function freeform( $html ) {
		return array(
			'blockName'    => null,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => $html,
			'innerContent' => array( $html ),
		);
	}

	/**
	 * Append raw HTML to whichever container is currently open.
	 *
	 * @param array $output Top level block list, by reference.
	 * @param array $stack  Open block frames, by reference.
	 * @param string $html  HTML to append.
	 */
	private static function add_html( &$output, &$stack, $html ) {
		if ( '' === $html ) {
			return;
		}

		if ( empty( $stack ) ) {
			// Whitespace between top level blocks is noise, not content.
			if ( '' === trim( $html ) ) {
				return;
			}
			$output[] = self::freeform( $html );
			return;
		}

		$index = count( $stack ) - 1;

		$stack[ $index ]['innerHTML']     .= $html;
		$stack[ $index ]['innerContent'][] = $html;
	}

	/**
	 * Append a finished block to whichever container is currently open.
	 *
	 * @param array $output Top level block list, by reference.
	 * @param array $stack  Open block frames, by reference.
	 * @param array $block  Finished block.
	 */
	private static function add_block( &$output, &$stack, $block ) {
		if ( empty( $stack ) ) {
			$output[] = $block;
			return;
		}

		$index = count( $stack ) - 1;

		$stack[ $index ]['innerBlocks'][]  = $block;
		// A null marks the position an inner block occupies in the content run.
		$stack[ $index ]['innerContent'][] = null;
	}
}

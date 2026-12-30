<?php

/**
 * Setup meta boxes
 *
 * @package CardanoPress\Dependencies\ThemePlate
 * @since 0.1.0
 */

namespace CardanoPress\Dependencies\ThemePlate\Meta;

class MetaHelpers {

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function default( $value, int $object_id, string $meta_key, bool $single, string $meta_type ) {

		$schema = (array) apply_filters( "themeplate_{$meta_type}_meta_{$meta_key}_schema", array() );

		if ( empty( $schema[ $meta_key ] ) || ! is_array( $schema[ $meta_key ] ) ) {
			return $value;
		}

		return $schema[ $meta_key ]['default'] ?? $value;

	}


	/**
	 * Whether a value counts as nothing entered: zero and false are values, not empty.
	 *
	 * @internal
	 * @param mixed $value
	 */
	public static function is_empty_value( $value ): bool {

		return null === $value || '' === $value || array() === $value;

	}

}

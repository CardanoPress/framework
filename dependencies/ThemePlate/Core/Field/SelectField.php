<?php

/**
 * Setup a field type
 *
 * @package CardanoPress\Dependencies\ThemePlate
 * @since 0.1.0
 */

namespace CardanoPress\Dependencies\ThemePlate\Core\Field;

use CardanoPress\Dependencies\ThemePlate\Core\Field;
use CardanoPress\Dependencies\ThemePlate\Core\Helper\MainHelper;

class SelectField extends Field {

	public const MULTIPLE_ABLE = true;


	public function render( $value ): void {

		$config_options = $this->get_options();
		$is_sequential  = MainHelper::is_sequential( $config_options );
		$is_chosen      = $this->is_chosen( $value, $config_options, $is_sequential );

		echo '<select' . ( 'select2' === $this->get_config( 'type' ) ? ' class="themeplate-select2"' : '' ) . '
				name="' . esc_attr( $this->get_config( 'name' ) ) . ( $this->get_config( 'multiple' ) ? '[]' : '' ) . '"
				id="' . esc_attr( $this->get_config( 'id' ) ) . '"
				' . ( $this->get_config( 'multiple' ) ? ' multiple="multiple"' : '' ) .
				( $this->get_config( 'none' ) ? ' data-none="true"' : '' ) .
				$this->required_attr() . // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				'>';

		if ( 'select2' === $this->get_config( 'type' ) && ! $is_chosen ) {
			echo '<option></option>';
		} elseif (
			'select2' !== $this->get_config( 'type' ) &&
			(
				( $this->get_config( 'none' ) && $is_chosen ) ||
				( ! $this->get_config( 'multiple' ) && ! $is_chosen )
			)
		) {
			echo '<option value=""' .
				( $this->get_config( 'none' ) && $is_chosen ? '' : ' disabled hidden' ) .
				( $is_chosen ? '>' . esc_attr( __( '&mdash; None &mdash;' ) ) : ' selected>' .
				esc_attr( __( '&mdash; Select &mdash;' ) ) ) .
				'</option>';
		}

		if ( 'select2' === $this->get_config( 'type' ) && $this->get_config( 'multiple' ) && $is_chosen ) {
			$ordered = array();
			$values  = array_keys( $config_options );

			foreach ( (array) $value as $item ) {
				$item = ( $is_sequential ? (int) $item - 1 : $item );

				if ( ! in_array( (string) $item, MainHelper::values_to_string( $values ), true ) ) {
					continue;
				}

				$ordered[ $item ] = $config_options[ $item ];

				unset( $config_options[ $item ] );
			}

			$config_options = $ordered + $config_options;
		}

		foreach ( $config_options as $option_value => $option_label ) {
			$option_value = ( $is_sequential ? $option_value + 1 : $option_value );

			echo '<option value="' . esc_attr( $option_value ) . '"';

			if ( in_array( (string) $option_value, MainHelper::values_to_string( (array) $value ), true ) ) {
				echo ' selected="selected"';
			}

			echo '>' . esc_html( $option_label ) . '</option>';
		}

		echo '</select>';

	}


	/**
	 * A stored '0', 0 or 0.0 counts as chosen only when it matches a rendered option;
	 * sequential options render from 1, so a zero there means nothing chosen.
	 *
	 * @param mixed $value
	 * @param array<int|string, mixed> $config_options
	 */
	private function is_chosen( $value, array $config_options, bool $is_sequential ): bool {

		if ( ! is_scalar( $value ) || '0' !== (string) $value ) {
			return (bool) $value;
		}

		return ! $is_sequential && array_key_exists( 0, $config_options );

	}

}

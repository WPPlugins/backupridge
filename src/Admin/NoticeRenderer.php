<?php
/**
 * Shared admin-notice renderer.
 *
 * @package BackupRidge
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One frame for every BackupRidge wp-admin notice (plugin#1289): a one-line bold
 * title stating the fact, the action buttons always visible, and the explanatory
 * prose collapsed behind a native <details> element (no JS, keyboard and screen-reader
 * accessible, tolerated by wp-admin's .notice CSS).
 *
 * Callers own the *whether* (capability, screen, snooze/dismiss state) and the
 * dismiss semantics -- this class only owns the markup, so migrating a notice never
 * changes when it shows or how it is dismissed.
 *
 * Arguments to {@see NoticeRenderer::build()}:
 *  - title       (string, required) One line, plain text, states the fact.
 *  - details     (string[]|string) Plain-text paragraphs for the collapsed body.
 *  - details_list(string[])        Plain-text bullet items appended after the paragraphs.
 *  - details_html(string)          Pre-sanitised HTML paragraph (caller ran wp_kses()).
 *  - severity    (string)          info|warning|error|success. Default 'warning'.
 *  - actions     (array[])         Each: label, and either url (link) or button => true.
 *                                  Optional: primary (bool), `link` flag ("button-link"
 *                                  styling), class (string), attrs (array attr => value).
 *  - class       (string)          Extra classes on the wrapper (per-notice hook).
 *  - id          (string)          Wrapper id attribute.
 *  - attrs       (array)           Extra wrapper attributes (e.g. data-job-id).
 *  - dismissible (bool)            Adds WordPress' JS "is-dismissible" X.
 *  - recorded_at (int)             Unix time the underlying event was recorded.
 *
 * @since 1.45.3
 */
class NoticeRenderer {

	/**
	 * Severities that map onto wp-admin's notice-* modifier classes.
	 */
	private const SEVERITIES = [ 'info', 'warning', 'error', 'success' ];

	/**
	 * Echo the notice.
	 *
	 * @since 1.45.3
	 *
	 * @param array<string,mixed> $args See class docblock.
	 * @return void
	 */
	public static function render( array $args ): void {
		echo \wp_kses( self::build( $args ), self::allowed_html() );
	}

	/**
	 * Tags/attributes the notice markup may contain (belt and braces on top of the
	 * escaping done while building it).
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function allowed_html(): array {
		$common = [
			'class'  => true,
			'id'     => true,
			'data-*' => true,
		];
		return [
			'div'     => $common,
			'p'       => $common,
			'strong'  => $common,
			'span'    => $common,
			'ul'      => $common,
			'li'      => $common,
			'details' => $common,
			'summary' => $common,
			'a'       => $common + [
				'href'   => true,
				'target' => true,
				'rel'    => true,
			],
			'button'  => $common + [ 'type' => true ],
		];
	}

	/**
	 * Build the notice markup.
	 *
	 * @since 1.45.3
	 *
	 * @param array<string,mixed> $args See class docblock.
	 * @return string Escaped HTML.
	 */
	public static function build( array $args ): string {
		$severity = isset( $args['severity'] ) && \in_array( $args['severity'], self::SEVERITIES, true )
			? (string) $args['severity']
			: 'warning';

		$classes = [ 'notice', 'notice-' . $severity, 'backupridge-admin-notice' ];
		if ( ! empty( $args['dismissible'] ) ) {
			$classes[] = 'is-dismissible';
		}
		if ( ! empty( $args['class'] ) ) {
			$classes[] = (string) $args['class'];
		}

		$wrapper_attrs = ' class="' . \esc_attr( \implode( ' ', $classes ) ) . '"';
		if ( ! empty( $args['id'] ) ) {
			$wrapper_attrs .= ' id="' . \esc_attr( (string) $args['id'] ) . '"';
		}
		$wrapper_attrs .= self::attrs( isset( $args['attrs'] ) && \is_array( $args['attrs'] ) ? $args['attrs'] : [] );

		$title = '<strong class="backupridge-admin-notice__title">' . \esc_html( (string) ( $args['title'] ?? '' ) ) . '</strong>';

		$html = '<div' . $wrapper_attrs . '><p class="backupridge-admin-notice__head">' . $title . '</p>';

		$actions = self::actions( isset( $args['actions'] ) && \is_array( $args['actions'] ) ? $args['actions'] : [] );
		if ( '' !== $actions ) {
			$html .= '<p class="backupridge-admin-notice__actions">' . $actions . '</p>';
		}

		$html .= self::details( $args );

		$recorded_at = isset( $args['recorded_at'] ) ? (int) $args['recorded_at'] : 0;
		if ( $recorded_at > 0 ) {
			$html .= '<p class="backupridge-admin-notice__recorded">' . \esc_html(
				\sprintf(
					/* translators: %s: date and time the event behind this notice was recorded. */
					\__( 'Recorded %s', 'backupridge' ),
					\wp_date( 'Y-m-d H:i', $recorded_at )
				)
			) . '</p>';
		}

		return $html . '</div>';
	}

	/**
	 * Build the collapsed <details> block, or '' when there is no body.
	 *
	 * @param array<string,mixed> $args Notice arguments.
	 * @return string
	 */
	private static function details( array $args ): string {
		$body       = '';
		$paragraphs = isset( $args['details'] ) ? (array) $args['details'] : [];
		foreach ( $paragraphs as $paragraph ) {
			if ( '' !== (string) $paragraph ) {
				$body .= '<p>' . \esc_html( (string) $paragraph ) . '</p>';
			}
		}
		if ( ! empty( $args['details_html'] ) ) {
			$body .= '<p>' . (string) $args['details_html'] . '</p>';
		}
		if ( ! empty( $args['details_list'] ) && \is_array( $args['details_list'] ) ) {
			$body .= '<ul class="backupridge-admin-notice__list">';
			foreach ( $args['details_list'] as $item ) {
				$body .= '<li>' . \esc_html( (string) $item ) . '</li>';
			}
			$body .= '</ul>';
		}
		if ( '' === $body ) {
			return '';
		}

		return '<details class="backupridge-admin-notice__details"><summary>' .
			\esc_html__( 'Details', 'backupridge' ) .
			'</summary>' . $body . '</details>';
	}

	/**
	 * Build the action buttons/links.
	 *
	 * @param array<int,array<string,mixed>> $actions Action definitions.
	 * @return string
	 */
	private static function actions( array $actions ): string {
		$out = '';
		foreach ( $actions as $action ) {
			if ( ! \is_array( $action ) || empty( $action['label'] ) ) {
				continue;
			}
			$is_button = ! empty( $action['button'] );
			if ( ! $is_button && empty( $action['url'] ) ) {
				continue;
			}

			$classes = ! empty( $action['link'] )
				? 'button-link'
				: ( ! empty( $action['primary'] ) ? 'button button-primary' : 'button button-secondary' );
			if ( ! empty( $action['class'] ) ) {
				$classes .= ' ' . (string) $action['class'];
			}
			$attrs = self::attrs( isset( $action['attrs'] ) && \is_array( $action['attrs'] ) ? $action['attrs'] : [] );
			$label = \esc_html( (string) $action['label'] );

			if ( $is_button ) {
				$out .= '<button type="button" class="' . \esc_attr( $classes ) . '"' . $attrs . '>' . $label . '</button> ';
			} else {
				$out .= '<a href="' . \esc_url( (string) $action['url'] ) . '" class="' . \esc_attr( $classes ) . '"' . $attrs . '>' . $label . '</a> ';
			}
		}

		return \rtrim( $out );
	}

	/**
	 * Render an attribute map. A `true` value emits a bare boolean attribute
	 * (e.g. data-backupridge-dismiss-rescue).
	 *
	 * @param array<string,mixed> $attrs Attribute name => value.
	 * @return string Leading-space-prefixed attribute string.
	 */
	private static function attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$name = (string) $name;
			if ( ! \preg_match( '/^[a-zA-Z][a-zA-Z0-9_:-]*$/', $name ) ) {
				continue;
			}
			$out .= true === $value
				? ' ' . $name
				: ' ' . $name . '="' . \esc_attr( (string) $value ) . '"';
		}
		return $out;
	}
}

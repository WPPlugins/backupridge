<?php
/**
 * Contextual Help tab for BackupRidge admin screens.
 *
 * @package BackupRidge
 * @since 1.49.2
 */

namespace BackupRidge\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Help" tab (WordPress screen options area) and a help sidebar to every
 * BackupRidge screen: what the screen is for, a link to its docs page, and how
 * to reach support. The per-screen docs URL comes from backupridge_get_page_docs_url().
 */
class ScreenHelp {

	/**
	 * Attach to WordPress.
	 *
	 * @return void
	 */
	public function hooks(): void {
		\add_action( 'current_screen', [ $this, 'register_for_screen' ] );
	}

	/**
	 * Register the help tab and sidebar when the screen is a BackupRidge screen.
	 *
	 * @param \WP_Screen|object|null $screen Current screen (anything with add_help_tab and set_help_sidebar).
	 * @return void
	 */
	public function register_for_screen( $screen ): void {
		if (
			! is_object( $screen )
			|| ! isset( $screen->id )
			|| ! is_string( $screen->id )
			|| ! method_exists( $screen, 'add_help_tab' )
			|| ! method_exists( $screen, 'set_help_sidebar' )
		) {
			return;
		}

		$page = $this->page_for_screen_id( $screen->id );
		if ( '' === $page ) {
			return;
		}

		$copy = $this->get_copy( $page );
		if ( null === $copy ) {
			return;
		}

		$docs_url = \backupridge_get_page_docs_url( $page );

		$content = '';
		foreach ( $copy['lines'] as $line ) {
			$content .= '<p>' . \esc_html( $line ) . '</p>';
		}
		$content .= '<p><a href="' . \esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">'
			. \esc_html( $copy['link'] )
			. ' <span class="screen-reader-text">' . \esc_html__( '(opens in a new tab)', 'backupridge' ) . '</span>'
			. '</a></p>';

		$screen->add_help_tab(
			[
				'id'      => 'backupridge-help-overview',
				// WP_Screen escapes the tab title itself when it renders it.
				'title'   => \__( 'About this screen', 'backupridge' ),
				'content' => $content,
			]
		);

		$screen->set_help_sidebar( $this->get_sidebar( $docs_url ) );
	}

	/**
	 * Resolve the admin page slug from a screen id such as backupridge_page_backupridge-logs.
	 *
	 * @param string $screen_id Screen id.
	 * @return string Page slug, or '' when the screen is not a BackupRidge screen.
	 */
	private function page_for_screen_id( string $screen_id ): string {
		foreach ( array_keys( \backupridge_get_docs_page_paths() ) as $page ) {
			if ( is_string( $page ) && '' !== $page && str_ends_with( $screen_id, $page ) ) {
				return $page;
			}
		}

		return '';
	}

	/**
	 * Help sidebar: documentation and support.
	 *
	 * @param string $docs_url Docs URL for this screen.
	 * @return string HTML.
	 */
	private function get_sidebar( string $docs_url ): string {
		$logs_url = \admin_url( 'admin.php?page=backupridge-logs' );

		$html  = '<p><strong>' . \esc_html__( 'For more help', 'backupridge' ) . '</strong></p>';
		$html .= '<p><a href="' . \esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">'
			. \esc_html__( 'Documentation', 'backupridge' )
			. ' <span class="screen-reader-text">' . \esc_html__( '(opens in a new tab)', 'backupridge' ) . '</span>'
			. '</a></p>';
		$html .= '<p><a href="' . \esc_url( \backupridge_get_support_url() ) . '" target="_blank" rel="noopener noreferrer">'
			. \esc_html__( 'Support', 'backupridge' )
			. ' <span class="screen-reader-text">' . \esc_html__( '(opens in a new tab)', 'backupridge' ) . '</span>'
			. '</a></p>';
		$html .= '<p>' . \esc_html__( 'When you contact support, attach the support bundle from', 'backupridge' )
			. ' <a href="' . \esc_url( $logs_url ) . '">' . \esc_html__( 'Logs', 'backupridge' ) . '</a>.</p>';

		return $html;
	}

	/**
	 * Plain-language copy for one screen.
	 *
	 * @param string $page Admin page slug.
	 * @return array{lines: array<int, string>, link: string}|null Null when the slug has no copy.
	 */
	private function get_copy( string $page ): ?array {
		switch ( $page ) {
			case 'backupridge-dashboard':
				return [
					'lines' => [
						\__( 'Start a backup, see your newest one, and restore or download earlier backups.', 'backupridge' ),
						\__( 'Backups run on the schedule you set in Settings.', 'backupridge' ),
					],
					'link'  => \__( 'Read about backups', 'backupridge' ),
				];
			case 'backupridge-settings':
				return [
					'lines' => [
						\__( 'Choose what is backed up, when it runs, how many backups are kept and where they go.', 'backupridge' ),
						\__( 'Keeping fewer backups can remove older ones, so check Retention before you save.', 'backupridge' ),
					],
					'link'  => \__( 'Read about settings', 'backupridge' ),
				];
			case 'backupridge-migrate':
				return [
					'lines' => [
						\__( 'Move a site to this one, or this site to another server.', 'backupridge' ),
						\__( 'Receiving a site is free; pushing a site needs Pro.', 'backupridge' ),
					],
					'link'  => \__( 'Read about site migration', 'backupridge' ),
				];
			case 'backupridge-storage':
				return [
					'lines' => [
						\__( 'Send backups to a place outside this server, such as cloud storage or SFTP.', 'backupridge' ),
						\__( 'Use Test Connection after you add a provider.', 'backupridge' ),
					],
					'link'  => \__( 'Read about remote storage', 'backupridge' ),
				];
			case 'backupridge-logs':
				return [
					'lines' => [
						\__( 'Read what BackupRidge did during each backup or restore.', 'backupridge' ),
						\__( 'Copy or download the support bundle here when you contact support.', 'backupridge' ),
					],
					'link'  => \__( 'Read the troubleshooting guide', 'backupridge' ),
				];
			case 'backupridge-gopro':
				return [
					'lines' => [
						\__( 'Compare the free edition with Pro and Agency.', 'backupridge' ),
						\__( 'The free edition keeps working as it is.', 'backupridge' ),
					],
					'link'  => \__( 'Read how to install Pro', 'backupridge' ),
				];
			case 'backupridge-premium':
				return [
					'lines' => [
						\__( 'Enter your license key to turn on Pro features.', 'backupridge' ),
						\__( 'A license can be moved to this site if it is at its site limit.', 'backupridge' ),
					],
					'link'  => \__( 'Read how to install Pro', 'backupridge' ),
				];
		}

		return null;
	}
}

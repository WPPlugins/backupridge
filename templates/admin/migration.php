<?php
/**
 * Migrate tab — main template
 *
 * @package BackupRidge
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap backupridge-wrap">
	<a class="backupridge-skip-link" href="#backupridge-page-content"><?php esc_html_e( 'Skip to content', 'backupridge' ); ?></a>
	<header class="backupridge-page-header">
		<h1 class="backupridge-page-title">
			<?php backupridge_render_logo_icon(); ?>
			<?php esc_html_e( 'BackupRidge', 'backupridge' ); ?>
			<?php backupridge_render_tier_badge(); ?>
		</h1>
		<?php backupridge_render_header_cta(); ?>
	</header>
	<hr class="wp-header-end">

	<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/tab-navigation.php'; ?>

	<div class="backupridge-notices" role="alert" aria-live="polite"></div>

	<main id="backupridge-page-content" class="backupridge-page-content backupridge-migrate-page">


			<?php // Free: upsell cards (push migration + staging are Pro). ?>
			<div class="backupridge-migrate-page__offers">
				<?php
				backupridge_render_feature_offer(
					[
						'id'          => 'offer-migration-push',
						'class'       => 'backupridge-offer--migration-push',
						'icon'        => 'dashicons-migrate',
						'label'       => __( 'Direct Push Migration', 'backupridge' ),
						'description' => __( 'Push your site directly to another server — no downloading or re-uploading required. Works for any site size with built-in resumable transfers.', 'backupridge' ),
						'features'    => [
							__( 'No file size limits — transfer pauses and resumes on interruption', 'backupridge' ),
							__( 'Pre-flight compatibility check before transfer starts', 'backupridge' ),
							__( 'Automatic URL search-replace including serialized data', 'backupridge' ),
							__( 'Post-migration health check confirms the site is working', 'backupridge' ),
						],
						'campaign'    => 'offer-migration-push',
					]
				);

				backupridge_render_feature_offer(
					[
						'id'          => 'offer-migration-staging',
						'class'       => 'backupridge-offer--migration-staging',
						'icon'        => 'dashicons-randomize',
						'label'       => __( 'Staging & Cloning', 'backupridge' ),
						'description' => __( 'Clone your site to a staging environment with one click, then push changes back to production when you are ready.', 'backupridge' ),
						'features'    => [
							__( 'One-click clone to staging subdomain or subdirectory', 'backupridge' ),
							__( 'Automatically disables emails and scheduled tasks on staging', 'backupridge' ),
							__( 'Push staging to production with a safety confirmation step', 'backupridge' ),
							__( 'Selective push: sync database only or files only', 'backupridge' ),
						],
						'campaign'    => 'offer-migration-staging',
						'plan'        => 'business',
					]
				);
				?>
			</div>


		<!-- Import pointer card: package imports go via Dashboard -> Import Backup (both builds). -->
		<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/migration/import-pointer-card.php'; ?>

		<!-- Migration key panel: always visible on destination (both builds). -->
		<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/migration/migration-key-panel.php'; ?>

		<!-- Migration history: both builds. -->
		<?php require BACKUPRIDGE_PLUGIN_DIR . 'templates/admin/partials/migration/migration-history.php'; ?>

	</main>
</div>

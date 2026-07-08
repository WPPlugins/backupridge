<?php
/**
 *
 * Variables are set by {@see backupridge_render_feature_offer()} before this file is loaded.
 *
 * @package BackupRidge
 *
 * @var string               $backupridge_offer_id
 * @var string               $backupridge_offer_extra_class Modifier classes (e.g. backupridge-offer--incremental).
 * @var string               $backupridge_offer_icon      Dashicons class, e.g. dashicons-calendar-alt.
 * @var string               $backupridge_offer_label
 * @var string               $backupridge_offer_description
 * @var array<int, string>   $backupridge_offer_features
 * @var bool                 $backupridge_offer_coming_soon When true, show Coming soon pill and roadmap markers.
 * @var string               $backupridge_offer_price_line Optional pricing hint; empty hides.
 * @var string               $backupridge_offer_campaign  utm_campaign value for the CTA link.
 * @var string|null          $backupridge_offer_plan      Optional tier to deep-link on the website.
 */

defined( 'ABSPATH' ) || exit;

$backupridge_partial_icon = isset( $backupridge_offer_icon ) ? (string) $backupridge_offer_icon : 'dashicons-star-filled';
if ( ! preg_match( '/^dashicons-[a-z0-9-]+$/', $backupridge_partial_icon ) ) {
	$backupridge_partial_icon = 'dashicons-star-filled';
}

$backupridge_partial_coming_soon = ! empty( $backupridge_offer_coming_soon );

$backupridge_partial_classes = 'backupridge-offer ' . trim( (string) $backupridge_offer_extra_class );
if ( $backupridge_partial_coming_soon ) {
	$backupridge_partial_classes .= ' backupridge-offer--coming-soon';
}
$backupridge_partial_id = isset( $backupridge_offer_id ) ? (string) $backupridge_offer_id : '';
?>
<div class="<?php echo esc_attr( trim( $backupridge_partial_classes ) ); ?>"
	<?php if ( '' !== $backupridge_partial_id ) : ?>
	id="<?php echo esc_attr( $backupridge_partial_id ); ?>"
	<?php endif; ?>
>
	<header class="backupridge-offer__head">
		<span class="backupridge-offer__icon-wrap" aria-hidden="true">
			<span class="dashicons <?php echo esc_attr( $backupridge_partial_icon ); ?> backupridge-offer__icon"></span>
		</span>
		<div class="backupridge-offer__head-text">
			<span class="backupridge-offer__label"><?php echo esc_html( (string) $backupridge_offer_label ); ?></span>
			<span class="backupridge-pill backupridge-pill--tier"><?php esc_html_e( 'Pro', 'backupridge' ); ?></span>
			<?php if ( $backupridge_partial_coming_soon ) : ?>
			<span class="backupridge-pill backupridge-pill--coming-soon"><?php esc_html_e( 'Coming soon', 'backupridge' ); ?></span>
			<?php endif; ?>
		</div>
	</header>
	<p class="backupridge-offer__description"><?php echo esc_html( (string) $backupridge_offer_description ); ?></p>
	<?php if ( ! empty( $backupridge_offer_price_line ) ) : ?>
	<p class="backupridge-offer__price backupridge-muted"><?php echo esc_html( (string) $backupridge_offer_price_line ); ?></p>
	<?php endif; ?>
	<?php if ( ! empty( $backupridge_offer_features ) && is_array( $backupridge_offer_features ) ) : ?>
	<ul class="backupridge-offer__features" aria-label="<?php echo esc_attr( $backupridge_partial_coming_soon ? __( 'Planned for BackupRidge Pro', 'backupridge' ) : __( 'Included with Pro', 'backupridge' ) ); ?>">
		<?php
		$backupridge_partial_feat_icon = $backupridge_partial_coming_soon ? 'dashicons-clock' : 'dashicons-yes';
		foreach ( $backupridge_offer_features as $backupridge_feature_line ) :
			?>
		<li>
			<span class="dashicons <?php echo esc_attr( $backupridge_partial_feat_icon ); ?> backupridge-offer__check" aria-hidden="true"></span>
			<?php echo esc_html( (string) $backupridge_feature_line ); ?>
		</li>
		<?php endforeach; ?>
	</ul>
	<?php endif; ?>
	<a href="<?php echo esc_url( backupridge_get_upgrade_url( $backupridge_offer_campaign, $backupridge_offer_plan ) ); ?>" class="backupridge-offer__link backupridge-btn backupridge-btn--primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View BackupRidge Pro', 'backupridge' ); ?></a>
</div>

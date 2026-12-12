<?php
/**
 * Setup wizard: the page markup.
 *
 * Accessibility: every step is a list item with a real heading; the status is always TEXT (a coloured shape is
 * only decoration, aria-hidden); the step that needs the merchant carries aria-current="step"; results of
 * actions are announced through aria-live regions; every control is a native link, button or form field, so the
 * page works with the keyboard alone. Layout uses logical CSS properties, so it is correct in right-to-left
 * languages.
 *
 */

defined( 'ABSPATH' ) || exit;

class AICC_Setup_Wizard_View {

	public static function step_title( $key ) {
		switch ( $key ) {
			case AICC_Setup_Wizard_State::STEP_DOWNLOAD:
				return __( 'Get the plugin', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::STEP_INSTALL:
				return __( 'Install and activate', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::STEP_CONNECT:
				return __( 'Connect your store', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::STEP_SYNC:
				return __( 'Sync your products', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::STEP_ORDERS:
				return __( 'Import order history (optional)', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::STEP_WIDGET:
				return __( 'Set up the widget', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::STEP_LIVE:
				return __( 'Confirm recommendations are live', 'copilt-recommendations-for-woocommerce' );
		}
		return '';
	}

	/** The status as words. Never colour alone. */
	public static function status_label( $status ) {
		switch ( $status ) {
			case AICC_Setup_Wizard_State::ST_DONE:
				return __( 'Done', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::ST_CURRENT:
				return __( 'Your turn', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::ST_WAITING:
				return __( 'Waiting', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::ST_ATTENTION:
				return __( 'Needs attention', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::ST_SKIPPED:
				return __( 'Skipped', 'copilt-recommendations-for-woocommerce' );
			case AICC_Setup_Wizard_State::ST_OPTIONAL:
				return __( 'Optional', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'Not available yet', 'copilt-recommendations-for-woocommerce' );
	}

	/** Where a "done" comes from, in words. */
	public static function basis_label( $basis ) {
		switch ( $basis ) {
			case 'backend':
				return __( 'Confirmed by Copilt.', 'copilt-recommendations-for-woocommerce' );
			case 'local':
				return __( 'Recorded by this store.', 'copilt-recommendations-for-woocommerce' );
			case 'local_unconfirmed':
				return __( 'Recorded by this store only. Copilt could not be asked just now.', 'copilt-recommendations-for-woocommerce' );
		}
		return '';
	}

	private static function backend_note( array $backend ) {
		switch ( $backend['reason'] ) {
			case 'ok':
				return '';
			case 'not_found':
				return __( 'The Copilt service does not report setup progress yet, so this guide shows what this store has recorded itself.', 'copilt-recommendations-for-woocommerce' );
			case 'unreachable':
				return __( 'Copilt could not be reached just now, so this guide shows what this store has recorded itself. Press Check again to retry.', 'copilt-recommendations-for-woocommerce' );
			case 'malformed':
				return __( 'Copilt answered in a form this guide could not read, so it shows what this store has recorded itself.', 'copilt-recommendations-for-woocommerce' );
			case 'auth':
				return __( 'Copilt did not accept this store credential for the progress check, so this guide shows what this store has recorded itself.', 'copilt-recommendations-for-woocommerce' );
			case 'error':
			case 'not_entitled':
				return __( 'Copilt could not give a progress answer right now, so this guide shows what this store has recorded itself.', 'copilt-recommendations-for-woocommerce' );
			case 'not_configured':
				return __( 'No Copilt service address is set, so this guide shows what this store has recorded itself.', 'copilt-recommendations-for-woocommerce' );
		}
		return ''; // skipped: the store is not connected, nothing to compare against
	}

	private static function fmt_utc( $ts ) {
		return gmdate( 'Y-m-d H:i', (int) $ts ) . ' UTC';
	}

	public static function render_degraded() {
		echo '<div class="wrap aicc-wiz"><h1>' . esc_html__( 'Setup guide', 'copilt-recommendations-for-woocommerce' ) . '</h1>'
			. '<div class="notice notice-warning inline"><p>' . esc_html__( 'The setup guide could not read this store right now. Nothing was changed, and your storefront is not affected. Reload the page to try again.', 'copilt-recommendations-for-woocommerce' ) . '</p></div></div>';
	}

	/**
	 * @param array $m   AICC_Setup_Wizard::model() plus `focus`.
	 * @param array $ctx AICC_Setup_Wizard::view_context().
	 */
	public static function render( array $m, array $ctx ) {
		$keys     = AICC_Setup_Wizard_State::step_keys();
		$required = array_values( array_filter( $keys, function ( $k ) {
			return ! AICC_Setup_Wizard_State::is_optional_step( $k );
		} ) );
		$done_req = 0;
		foreach ( $required as $k ) {
			if ( AICC_Setup_Wizard_State::ST_DONE === $m['steps'][ $k ]['status'] ) {
				$done_req++;
			}
		}
		$pct   = (int) round( 100 * $done_req / count( $required ) );
		$focus = isset( $m['focus'] ) ? $m['focus'] : $m['current'];
		$note  = self::backend_note( $m['backend'] );
		?>
		<div class="wrap aicc-wiz" id="aicc-wiz" data-focus-step="<?php echo esc_attr( $focus ); ?>">
			<h1><?php esc_html_e( 'Setup guide', 'copilt-recommendations-for-woocommerce' ); ?></h1>
			<p class="aicc-wiz__lead"><?php esc_html_e( 'Each step below is checked against what this store and Copilt have actually recorded. Nothing is marked done because you pressed a button: a step turns done only when it can be verified.', 'copilt-recommendations-for-woocommerce' ); ?></p>

			<div id="aicc-wiz-live" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>

			<?php if ( ! empty( $ctx['saved'] ) ) : ?>
				<div class="notice notice-success inline" role="status"><p><?php esc_html_e( 'Widget settings saved.', 'copilt-recommendations-for-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<?php if ( '' !== $m['lifecycle'] ) : ?>
				<?php self::render_problem( AICC_Setup_Wizard_Guidance::for_code( $m['lifecycle'] ), $ctx, true ); ?>
			<?php endif; ?>

			<?php if ( '' !== $note ) : ?>
				<p class="aicc-wiz__note"><?php echo esc_html( $note ); ?></p>
			<?php endif; ?>

			<div class="aicc-wiz__progress">
				<p class="aicc-wiz__progress-text">
					<?php
					printf(
						/* translators: 1: number of required steps verified, 2: number of required steps */
						esc_html__( '%1$d of %2$d required steps verified', 'copilt-recommendations-for-woocommerce' ),
						(int) $done_req,
						(int) count( $required )
					);
					?>
				</p>
				<div class="aicc-wiz__bar" aria-hidden="true"><span style="inline-size: <?php echo (int) $pct; ?>%"></span></div>
			</div>

			<ol class="aicc-wiz__steps">
				<?php foreach ( $keys as $i => $key ) : ?>
					<?php self::render_step( $key, $i + 1, $m, $ctx, $key === $m['current'], $key === $focus ); ?>
				<?php endforeach; ?>
			</ol>

			<?php if ( '' !== $ctx['diagnostics_url'] ) : ?>
				<section class="aicc-wiz__diag" aria-labelledby="aicc-wiz-diag-title">
					<h2 id="aicc-wiz-diag-title"><?php esc_html_e( 'Need help?', 'copilt-recommendations-for-woocommerce' ); ?></h2>
					<p><?php esc_html_e( 'Download a diagnostics file to send to support. It lists versions and settings only. Credentials, license data, tokens, the store identifier and your site address are removed from it.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					<p><a class="button button-secondary" href="<?php echo esc_url( $ctx['diagnostics_url'] ); ?>"><?php esc_html_e( 'Download diagnostics', 'copilt-recommendations-for-woocommerce' ); ?></a></p>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_step( $key, $number, array $m, array $ctx, $is_current, $is_focus ) {
		$s      = $m['steps'][ $key ];
		$status = $s['status'];
		$id     = 'aicc-wiz-step-' . $key;
		$open   = $is_focus || $is_current || ! empty( $s['warnings'] ) || in_array( $status, array( AICC_Setup_Wizard_State::ST_ATTENTION, AICC_Setup_Wizard_State::ST_OPTIONAL ), true ); // a note on a finished step (another copy, an update, a page that could not be checked) is never hidden
		?>
		<li class="aicc-wiz__step aicc-wiz__step--<?php echo esc_attr( $status ); ?>" id="<?php echo esc_attr( $id ); ?>"<?php echo $is_current ? ' aria-current="step"' : ''; ?> data-step="<?php echo esc_attr( $key ); ?>" data-status="<?php echo esc_attr( $status ); ?>">
			<div class="aicc-wiz__step-head">
				<span class="aicc-wiz__num" aria-hidden="true"><?php echo (int) $number; ?></span>
				<h2 class="aicc-wiz__step-title" id="<?php echo esc_attr( $id ); ?>-title" tabindex="-1"><?php echo esc_html( self::step_title( $key ) ); ?></h2>
				<span class="aicc-wiz__badge aicc-wiz__badge--<?php echo esc_attr( $status ); ?>"><span class="aicc-wiz__icon" aria-hidden="true"></span><?php echo esc_html( self::status_label( $status ) ); ?></span>
			</div>
			<?php if ( AICC_Setup_Wizard_State::ST_UPCOMING === $status || $open ) : ?>
				<div class="aicc-wiz__body">
					<?php self::render_step_body( $key, $s, $m, $ctx ); ?>
				</div>
			<?php else : ?>
				<details class="aicc-wiz__more">
					<?php /* translators: %s: the step title, so each "show details" control has its own accessible name */ ?>
					<summary aria-label="<?php echo esc_attr( sprintf( __( 'Show details for %s', 'copilt-recommendations-for-woocommerce' ), self::step_title( $key ) ) ); ?>"><?php esc_html_e( 'Show details', 'copilt-recommendations-for-woocommerce' ); ?></summary>
					<div class="aicc-wiz__body">
						<?php self::render_step_body( $key, $s, $m, $ctx ); ?>
					</div>
				</details>
			<?php endif; ?>
		</li>
		<?php
	}

	/** The content of one step, shared by the open and the collapsed rendering. */
	private static function render_step_body( $key, array $s, array $m, array $ctx ) {
		$status = $s['status'];
		if ( AICC_Setup_Wizard_State::ST_UPCOMING === $status ) {
			echo '<p>' . esc_html__( 'This step opens once the step before it is done.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			return;
		}
		switch ( $key ) {
			case AICC_Setup_Wizard_State::STEP_DOWNLOAD:
				self::body_download( $s, $ctx );
				break;
			case AICC_Setup_Wizard_State::STEP_INSTALL:
				self::body_install( $s, $m, $ctx );
				break;
			case AICC_Setup_Wizard_State::STEP_CONNECT:
				self::body_connect( $s, $ctx );
				break;
			case AICC_Setup_Wizard_State::STEP_SYNC:
				self::body_sync( $s, $m );
				break;
			case AICC_Setup_Wizard_State::STEP_ORDERS:
				self::body_orders( $s );
				break;
			case AICC_Setup_Wizard_State::STEP_WIDGET:
				self::body_widget( $s, $m, $ctx );
				break;
			case AICC_Setup_Wizard_State::STEP_LIVE:
				self::body_live( $s, $m, $ctx );
				break;
		}
		// A lifecycle failure already has its banner at the top of the page: do not say it twice.
		if ( '' !== $s['code'] && $s['code'] !== $m['lifecycle'] ) {
			$vars = array( 'wc_version' => isset( $s['detail']['version'] ) ? $s['detail']['version'] : '', 'wc_minimum' => AICC_Setup_Wizard_State::WC_MIN, 'render_reason' => isset( $s['detail']['render_reason'] ) ? $s['detail']['render_reason'] : '' );
			self::render_problem( AICC_Setup_Wizard_Guidance::for_code( $s['code'], $vars ), $ctx, false );
		}
		foreach ( $s['warnings'] as $w ) {
			self::render_problem( AICC_Setup_Wizard_Guidance::for_code( $w, array(
				'update_version' => isset( $s['detail']['update_version'] ) ? $s['detail']['update_version'] : '',
				'render_reason'  => isset( $s['detail']['render_reason'] ) ? $s['detail']['render_reason'] : '',
			) ), $ctx, false );
		}
		if ( AICC_Setup_Wizard_State::ST_DONE === $status && '' !== self::basis_label( $s['basis'] ) ) {
			echo '<p class="aicc-wiz__basis">' . esc_html( self::basis_label( $s['basis'] ) ) . '</p>';
		}
	}

	// -------------------------------------------------------------------------
	// Troubleshooting block
	// -------------------------------------------------------------------------

	private static function sev_label( $severity ) {
		if ( AICC_Setup_Wizard_Guidance::SEV_ERROR === $severity ) {
			return __( 'Needs attention', 'copilt-recommendations-for-woocommerce' );
		}
		if ( AICC_Setup_Wizard_Guidance::SEV_WARNING === $severity ) {
			return __( 'Heads up', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'For your information', 'copilt-recommendations-for-woocommerce' );
	}

	/** One problem (or informational state) with its exact next action. */
	private static function render_problem( $g, array $ctx, $banner ) {
		if ( ! is_array( $g ) ) {
			return;
		}
		$id = 'aicc-wiz-problem-' . $g['code'] . ( $banner ? '-banner' : '' );
		?>
		<div class="aicc-wiz__problem aicc-wiz__problem--<?php echo esc_attr( $g['severity'] ); ?>" role="group" aria-labelledby="<?php echo esc_attr( $id ); ?>" data-code="<?php echo esc_attr( $g['code'] ); ?>">
			<p class="aicc-wiz__problem-sev"><?php echo esc_html( self::sev_label( $g['severity'] ) ); ?></p>
			<?php $level = $banner ? 'h2' : 'h3'; ?>
			<<?php echo $level; // phpcs:ignore WordPress.Security.EscapeOutput -- one of two literals ?> id="<?php echo esc_attr( $id ); ?>" class="aicc-wiz__problem-title"><?php echo esc_html( $g['title'] ); ?></<?php echo $level; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<p><?php echo esc_html( $g['cause'] ); ?></p>
			<p class="aicc-wiz__todo"><strong><?php esc_html_e( 'What to do:', 'copilt-recommendations-for-woocommerce' ); ?></strong> <?php echo esc_html( $g['action_label'] ); ?></p>
			<?php self::render_action( $g['action_type'], $ctx, $g['code'] ); ?>
		</div>
		<?php
	}

	private static function render_action( $type, array $ctx, $code = '' ) {
		$link = function ( $url, $label, $new_tab = false ) {
			if ( '' === (string) $url ) {
				return;
			}
			printf(
				'<a class="button button-secondary" href="%1$s"%3$s>%2$s</a> ',
				esc_url( $url ),
				esc_html( $label ),
				$new_tab ? ' target="_blank" rel="noopener noreferrer"' : ''
			);
		};
		$btn = function ( $action, $label ) {
			printf( '<button type="button" class="button button-secondary" data-aicc-wiz-action="%1$s">%2$s</button> ', esc_attr( $action ), esc_html( $label ) );
		};
		switch ( $type ) {
			case 'account':
				$link( $ctx['account_url'], __( 'Open My Account', 'copilt-recommendations-for-woocommerce' ), true );
				break;
			case 'account_recheck':
				$link( $ctx['account_url'], __( 'Open My Account', 'copilt-recommendations-for-woocommerce' ), true );
				$btn( 'recheck', __( 'Check again', 'copilt-recommendations-for-woocommerce' ) );
				// The approved attempt is only held for a few minutes: once it is gone, a fresh Connect is the way on.
				$btn( 'connect_start', __( 'Start again', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'permalinks':
				$link( $ctx['permalinks_url'], __( 'Open Permalink settings', 'copilt-recommendations-for-woocommerce' ) );
				$btn( 'site_check', __( 'Run the site check', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'install_wc':
				$link( $ctx['install_wc_url'], __( 'Install WooCommerce', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'update_core':
				$link( $ctx['update_core_url'], __( 'Open Updates', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'update_plugin':
				$link( $ctx['plugins_url'], __( 'Open Plugins', 'copilt-recommendations-for-woocommerce' ) );
				$link( $ctx['docs']['manage_plugins'], __( 'WordPress guide to managing plugins (English)', 'copilt-recommendations-for-woocommerce' ), true );
				break;
			case 'add_product':
				$link( $ctx['add_product_url'], __( 'Add a product', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'retry_connect':
				if ( '' !== (string) $ctx['pending_connect_url'] && 'connect_in_progress' === $code ) {
					// The same attempt, reopened: nothing about the connect page's address is single use.
					$link( $ctx['pending_connect_url'], __( 'Open the Copilt tab again', 'copilt-recommendations-for-woocommerce' ), true );
				}
				$btn( 'connect_start', __( 'Start connect again', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'render_check':
				$btn( 'render_check', __( 'Look for the widget on my product page', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'plan_recheck':
				$btn( 'retry_plan', __( 'Check again', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'connect_again':
				$btn( 'connect_start', __( 'Connect again', 'copilt-recommendations-for-woocommerce' ) );
				$btn( 'retry_plan', __( 'Check again', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'wp_docs_plugins':
				$link( $ctx['docs']['manage_plugins'], __( 'WordPress guide to managing plugins (English)', 'copilt-recommendations-for-woocommerce' ), true );
				$link( $ctx['plugins_url'], __( 'Open Plugins', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'recheck':
				$btn( 'recheck', __( 'Check again', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'site_check':
				$btn( 'site_check', __( 'Run the site check', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'retry_sync':
				$btn( 'sync_start', __( 'Retry sync', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'retry_import':
				$btn( 'import_start', __( 'Retry import', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'verify_widget':
				$btn( 'verify_widget', __( 'Run Copilt\'s own widget check', 'copilt-recommendations-for-woocommerce' ) );
				break;
			case 'diagnostics':
				$link( $ctx['diagnostics_url'], __( 'Download diagnostics', 'copilt-recommendations-for-woocommerce' ) );
				break;
		}
		echo '<p class="aicc-wiz__result" data-aicc-wiz-result="problem" role="status" aria-live="polite"></p>';
	}

	// -------------------------------------------------------------------------
	// Step bodies
	// -------------------------------------------------------------------------

	private static function body_download( array $s, array $ctx ) {
		$v = isset( $s['detail']['version'] ) ? $s['detail']['version'] : '';
		echo '<p>';
		if ( '' !== $v ) {
			/* translators: %s: plugin version */
			printf( esc_html__( 'Copilt Recommendations for WooCommerce %s is installed on this store.', 'copilt-recommendations-for-woocommerce' ), esc_html( $v ) );
		} else {
			esc_html_e( 'Copilt Recommendations for WooCommerce is installed on this store.', 'copilt-recommendations-for-woocommerce' );
		}
		echo '</p>';
		// P41: the merchant who already has a copy. Replacing keeps the settings and the connection; a second copy does not work.
		echo '<p>' . esc_html__( 'Already had Copilt Recommendations for WooCommerce installed? Do not add a second copy. To move to a newer version, open Plugins, Add New, Upload Plugin, choose the new ZIP file and select Replace current with uploaded. Your settings and your connection are kept.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		self::docs_link( $ctx, 'manage_plugins', __( 'WordPress guide to installing, activating and updating a plugin (English)', 'copilt-recommendations-for-woocommerce' ) );
	}

	/** A paragraph with one link to WordPress's own documentation (new tab; nothing is requested from the page). */
	private static function docs_link( array $ctx, $key, $label ) {
		if ( empty( $ctx['docs'][ $key ] ) ) {
			return;
		}
		echo '<p><a href="' . esc_url( $ctx['docs'][ $key ] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a></p>';
	}

	private static function body_install( array $s, array $m, array $ctx ) {
		$f = $m['facts'];
		if ( 'ok' === ( isset( $f['wc_status'] ) ? $f['wc_status'] : 'ok' ) && ! empty( $f['wc_version'] ) ) {
			echo '<p>' . esc_html( sprintf(
				/* translators: %s: WooCommerce version */
				__( 'WooCommerce %s is active.', 'copilt-recommendations-for-woocommerce' ),
				$f['wc_version']
			) ) . '</p>';
		}
		if ( AICC_Setup_Wizard_State::ST_DONE !== $s['status'] ) {
			self::docs_link( $ctx, 'manage_plugins', __( 'WordPress guide to installing and activating a plugin (English)', 'copilt-recommendations-for-woocommerce' ) );
		}
		if ( AICC_Setup_Wizard_State::ST_DONE === $s['status'] ) {
			if ( empty( $s['detail']['rest_checked'] ) ) {
				echo '<p data-aicc-rest-note>' . esc_html__( 'The REST API has not been checked yet. The recommendation widget needs it. This page checks it by itself when it opens; you can also check it now.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			} else {
				echo '<p data-aicc-rest-note>' . esc_html__( 'The REST API check passed.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			}
			echo '<p><button type="button" class="button button-secondary" data-aicc-wiz-action="site_check">' . esc_html__( 'Run the site check', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
			echo '<p class="aicc-wiz__result" data-aicc-wiz-result="install" role="status" aria-live="polite"></p>';
		}
	}

	private static function body_connect( array $s, array $ctx ) {
		$st = $s['status'];
		if ( AICC_Setup_Wizard_State::ST_DONE === $st ) {
			echo '<p>' . esc_html__( 'This store is connected to your Copilt plan.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			if ( '' !== $ctx['plan'] ) {
				echo '<p>' . esc_html( sprintf(
					/* translators: %s: plan name */
					__( 'Plan: %s', 'copilt-recommendations-for-woocommerce' ),
					$ctx['plan']
				) ) . '</p>';
			}
			if ( '' !== $ctx['expires_at'] ) {
				$ts = strtotime( $ctx['expires_at'] . ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/i', $ctx['expires_at'] ) ? '' : ' UTC' ) );
				if ( $ts ) {
					echo '<p>' . esc_html( sprintf(
						/* translators: %s: a date and time in UTC */
						__( 'Plan runs until %s.', 'copilt-recommendations-for-woocommerce' ),
						self::fmt_utc( $ts )
					) ) . '</p>';
				}
			}
			return;
		}
		if ( in_array( $st, array( AICC_Setup_Wizard_State::ST_CURRENT ), true ) || in_array( $s['code'], array( 'connect_in_progress' ), true ) ) {
			echo '<p>' . esc_html__( 'Connecting links this store to your Copilt account and plan. It opens Copilt in a new tab; you do not need to copy or paste a license key. Copilt never asks for your WordPress administrator password.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			if ( ! in_array( $s['code'], array( 'connect_expired', 'connection_unconfirmed' ), true ) ) {
				// WordPress.org build: the unticked acknowledgement of what AICC receives comes before the button (nothing is sent until it is ticked).
				if ( class_exists( 'AICC_Settings' ) ) {
					AICC_Settings::render_data_ack_fields( 'wizard' );
				}
				// P47: both editions point to the in-plugin explanation of what is sent, what is optional and what needs whose permission (static text, no request).
				if ( class_exists( 'AICC_Consent' ) ) {
					echo '<p class="description aicc-wiz__privacy-link"><a href="' . esc_url( AICC_Consent::privacy_panel_url() ) . '">' . esc_html__( 'What Copilt receives, and which parts are optional: Data & privacy', 'copilt-recommendations-for-woocommerce' ) . '</a></p>';
				}
				echo '<p><button type="button" class="button button-primary" data-aicc-wiz-action="connect_start">' . esc_html__( 'Connect this store', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
				echo '<p class="aicc-wiz__result" data-aicc-wiz-result="connect" role="status" aria-live="polite"></p>';
				// Launch state: a new customer cannot always create an account yet, so say where the current answer is (a link only, no request).
				$get_started = class_exists( 'AICC_License_Client' ) ? AICC_License_Client::get_started_url() : '';
				if ( '' !== $get_started ) {
					$aicc_new_text = __( 'New to Copilt? A Copilt account and an active plan are needed for recommendations to work.', 'copilt-recommendations-for-woocommerce' );
					echo '<p class="description">' . esc_html( $aicc_new_text )
						. ' <a href="' . esc_url( $get_started ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'How to get started', 'copilt-recommendations-for-woocommerce' ) . '</a></p>';
				}
			}
		}
		if ( '' !== $ctx['settings_url'] ) {
			echo '<p><a href="' . esc_url( $ctx['settings_url'] ) . '">' . esc_html__( 'Open the full connection panel', 'copilt-recommendations-for-woocommerce' ) . '</a></p>';
		}
	}

	private static function body_sync( array $s, array $m ) {
		$st = $s['status'];
		if ( AICC_Setup_Wizard_State::ST_DONE === $st ) {
			$n = isset( $s['detail']['count'] ) ? (int) $s['detail']['count'] : 0;
			if ( $n > 0 ) {
				echo '<p>' . esc_html( sprintf(
					/* translators: %s: number of products */
					_n( '%s product is synced to Copilt.', '%s products are synced to Copilt.', $n, 'copilt-recommendations-for-woocommerce' ),
					number_format_i18n( $n )
				) ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Copilt already holds the products of this store.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			}
			echo '<p><button type="button" class="button button-secondary" data-aicc-wiz-action="sync_start">' . esc_html__( 'Sync again', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
		} else {
			echo '<p>' . esc_html__( 'Copilt reads your published products so it can recommend them. Only product information is sent, never customer details.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			if ( 'sync_empty' !== $s['code'] ) {
				echo '<p><button type="button" class="button button-primary" data-aicc-wiz-action="sync_start">' . esc_html__( 'Sync products', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
			}
		}
		echo '<p class="aicc-wiz__result" data-aicc-wiz-result="sync" role="status" aria-live="polite"></p>';
	}

	private static function body_orders( array $s ) {
		$st = $s['status'];
		echo '<p>' . esc_html__( 'You can import up to 24 months of WooCommerce order history so Copilt can learn which products customers buy together. This is optional. Without it, Copilt starts from your catalog and learns from new orders.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		if ( AICC_Setup_Wizard_State::ST_DONE === $st ) {
			echo '<p>' . esc_html__( 'Your order history has been imported.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		} elseif ( AICC_Setup_Wizard_State::ST_SKIPPED === $st ) {
			echo '<p>' . esc_html__( 'You skipped this step. You can still import order history later from Store Operations.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			echo '<p><button type="button" class="button button-secondary" data-aicc-wiz-action="import_start">' . esc_html__( 'Import order history', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
		} elseif ( AICC_Setup_Wizard_State::ST_UPCOMING !== $st && 'import_running' !== $s['code'] ) {
			echo '<p><button type="button" class="button button-primary" data-aicc-wiz-action="import_start">' . esc_html__( 'Import order history', 'copilt-recommendations-for-woocommerce' ) . '</button> ';
			echo '<button type="button" class="button button-secondary" data-aicc-wiz-action="import_skip">' . esc_html__( 'Not now', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
		}
		echo '<p class="aicc-wiz__result" data-aicc-wiz-result="orders" role="status" aria-live="polite"></p>';
	}

	private static function select( $name, $label, $desc_id, array $options, $current ) {
		echo '<p><label for="' . esc_attr( 'aicc-wiz-' . $name ) . '"><strong>' . esc_html( $label ) . '</strong></label><br />';
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( 'aicc-wiz-' . $name ) . '" aria-describedby="' . esc_attr( $desc_id ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * The three honest levels of "is the widget working", each with its own evidence: technically ready (the plugin's own in-process check), rendering on
	 * the product pages (a real page of this store was opened and the widget found in it), recommendations served to a visitor (the last step). One never stands in for another.
	 */
	private static function widget_levels( array $s, array $m, array $ctx ) {
		$d       = $s['detail'];
		$render  = isset( $d['render'] ) ? $d['render'] : '';
		$tech    = ! empty( $m['facts']['widget']['verified'] ) || AICC_Setup_Wizard_State::ST_DONE === $s['status'];
		$live    = $m['steps'][ AICC_Setup_Wizard_State::STEP_LIVE ];
		$seen    = AICC_Setup_Wizard_State::ST_DONE === $live['status'];
		$at      = isset( $d['render_at'] ) ? (int) $d['render_at'] : 0;
		echo '<h3 class="aicc-wiz__sub">' . esc_html__( 'Where the widget stands', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
		echo '<ul class="aicc-wiz__levels">';
		// 1. Technically ready.
		echo '<li data-level="technical"><strong>' . esc_html__( 'Technically ready:', 'copilt-recommendations-for-woocommerce' ) . '</strong> <span class="aicc-wiz__level-text">';
		echo esc_html( $tech
			? __( 'Yes. Copilt\'s own check passed: the widget attaches to WooCommerce, builds its markup and the recommendation service answers.', 'copilt-recommendations-for-woocommerce' )
			: __( 'Not yet. Copilt checks this by itself once your settings are saved.', 'copilt-recommendations-for-woocommerce' ) );
		echo '</span></li>';
		// 2. Rendering on the product pages.
		echo '<li data-level="render" data-render="' . esc_attr( '' === $render ? 'unchecked' : $render ) . '"><strong>' . esc_html__( 'Rendering on your product pages:', 'copilt-recommendations-for-woocommerce' ) . '</strong> <span class="aicc-wiz__level-text">';
		if ( 'rendered' === $render ) {
			echo esc_html( sprintf(
				/* translators: %s: a date and time in UTC */
				__( 'Yes. The widget was found on a product page of your store (checked %s).', 'copilt-recommendations-for-woocommerce' ),
				self::fmt_utc( $at )
			) );
		} elseif ( 'not_found' === $render ) {
			echo esc_html__( 'No. A product page of your store was opened and the widget was not in it.', 'copilt-recommendations-for-woocommerce' );
		} elseif ( 'could_not_check' === $render ) {
			echo esc_html__( 'Could not check. This server could not open a product page, so this is neither a pass nor a fault.', 'copilt-recommendations-for-woocommerce' );
		} else {
			echo esc_html__( 'Not checked yet. Copilt opens a product page of your store to look for the widget; this page does it by itself once the widget is technically ready.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( '' !== $render && 'rendered' !== $render ) {
			$reason = isset( $d['render_reason'] ) ? AICC_Setup_Wizard_Guidance::render_reason_text( $d['render_reason'] ) : '';
			if ( '' !== $reason && 'could_not_check' === $render ) {
				echo ' ' . esc_html( $reason );
			}
		}
		echo '</span></li>';
		// 3. Shoppers have seen it.
		echo '<li data-level="visitors"><strong>' . esc_html__( 'Recommendations served to a visitor:', 'copilt-recommendations-for-woocommerce' ) . '</strong> <span class="aicc-wiz__level-text">';
		echo esc_html( $seen
			? __( 'Yes. See the last step.', 'copilt-recommendations-for-woocommerce' )
			: __( 'Not yet. The last step turns done when a visitor has actually been served recommendations.', 'copilt-recommendations-for-woocommerce' ) );
		echo '</span></li>';
		echo '</ul>';
		if ( $tech || '' !== $render ) {
			echo '<p><button type="button" class="button button-secondary" data-aicc-wiz-action="render_check">' . esc_html__( 'Look for the widget on my product page', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
			echo '<p class="aicc-wiz__result" data-aicc-wiz-result="render" role="status" aria-live="polite"></p>';
		}
	}

	private static function body_widget( array $s, array $m, array $ctx ) {
		$w = $ctx['widget'];
		self::widget_levels( $s, $m, $ctx );
		echo '<p>' . esc_html__( 'These are the same settings as the widget settings on the main page. Saving them here saves them there.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( $ctx['save_url'] ) . '" class="aicc-wiz__form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( AICC_Setup_Wizard::SAVE_ACTION ) . '" />';
		wp_nonce_field( AICC_Setup_Wizard::SAVE_ACTION );

		echo '<p id="aicc-wiz-layout-desc" class="description">' . esc_html__( 'Vertical list stacks products in rows. Horizontal cards shows products side by side and becomes a 2-column grid on mobile.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		self::select( 'widget_layout', __( 'Layout', 'copilt-recommendations-for-woocommerce' ), 'aicc-wiz-layout-desc', array(
			'vertical'   => __( 'Vertical list', 'copilt-recommendations-for-woocommerce' ),
			'horizontal' => __( 'Horizontal cards', 'copilt-recommendations-for-woocommerce' ),
		), $w['layout'] );

		echo '<p id="aicc-wiz-language-desc" class="description">' . esc_html__( 'The language of the text shoppers see in the widget.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		self::select( 'widget_language', __( 'Widget language', 'copilt-recommendations-for-woocommerce' ), 'aicc-wiz-language-desc', array(
			'en' => __( 'English', 'copilt-recommendations-for-woocommerce' ),
			'he' => __( 'Hebrew', 'copilt-recommendations-for-woocommerce' ),
			'es' => __( 'Spanish', 'copilt-recommendations-for-woocommerce' ),
			'ru' => __( 'Russian', 'copilt-recommendations-for-woocommerce' ),
			'fr' => __( 'French', 'copilt-recommendations-for-woocommerce' ),
			'ar' => __( 'Arabic', 'copilt-recommendations-for-woocommerce' ),
			'de' => __( 'German', 'copilt-recommendations-for-woocommerce' ),
		), $w['language'] );

		echo '<p id="aicc-wiz-display-desc" class="description">' . esc_html__( 'Choose whether WooCommerce\'s own Related Products and Cross-Sells stay visible next to the Copilt widget.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		self::select( 'recommendation_display', __( 'What shoppers see', 'copilt-recommendations-for-woocommerce' ), 'aicc-wiz-display-desc', array(
			'ai_only' => __( 'Copilt recommendations only', 'copilt-recommendations-for-woocommerce' ),
			'both'    => __( 'Both Copilt and WooCommerce recommendations', 'copilt-recommendations-for-woocommerce' ),
		), $w['display'] );

		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save widget settings', 'copilt-recommendations-for-woocommerce' ) . '</button> ';
		echo '<button type="button" class="button button-secondary" data-aicc-wiz-action="verify_widget">' . esc_html__( 'Run Copilt\'s own widget check', 'copilt-recommendations-for-woocommerce' ) . '</button> ';
		if ( '' !== $ctx['product_url'] ) {
			echo '<a class="button button-secondary" href="' . esc_url( $ctx['product_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open a product page in a new tab', 'copilt-recommendations-for-woocommerce' ) . '</a>';
		}
		echo '</p>';
		echo '</form>';
		echo '<p class="aicc-wiz__result" data-aicc-wiz-result="widget" role="status" aria-live="polite"></p>';
		if ( AICC_Setup_Wizard_State::ST_DONE === $s['status'] && empty( $s['detail']['customised'] ) ) {
			echo '<p class="aicc-wiz__basis">' . esc_html__( 'The widget is live with its default settings. Saving here records your choice.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		}
	}

	private static function body_live( array $s, array $m, array $ctx ) {
		$st = $s['status'];
		if ( AICC_Setup_Wizard_State::ST_DONE === $st ) {
			$ts = isset( $s['detail']['first_seen_at'] ) ? (int) $s['detail']['first_seen_at'] : 0;
			if ( 'backend' === $s['basis'] ) {
				echo '<p>' . esc_html__( 'Confirmed by Copilt: a shopper has been shown Copilt recommendations on your store.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			} else {
				// The store's own server-side record. It does not need analytics consent, so it works on a store without a consent plugin, where AICC's own count of shopper views can stay empty.
				echo '<p>' . esc_html__( 'Recommendations were served to a visitor of this store.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
				echo '<p>' . esc_html__( 'This store recorded that its recommendation service answered a visit from a browser that was not signed in as an administrator. It cannot tell a shopper from another kind of visitor. Copilt\'s own count of shopper views depends on visitors agreeing to analytics, so it can stay empty; this record does not depend on that.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			}
			if ( $ts > 1 ) {
				echo '<p>' . esc_html( sprintf(
					/* translators: %s: a date and time in UTC */
					__( 'First seen: %s', 'copilt-recommendations-for-woocommerce' ),
					self::fmt_utc( $ts )
				) ) . '</p>';
			}
		} elseif ( AICC_Setup_Wizard_State::ST_UPCOMING !== $st ) {
			echo '<p>' . esc_html__( 'Recommendations are confirmed as live only after a visitor has been served one, as confirmed by Copilt or recorded by this store.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		}
		if ( AICC_Setup_Wizard_State::ST_UPCOMING === $st ) {
			return;
		}
		echo '<h3 class="aicc-wiz__sub">' . esc_html__( 'What to expect at first', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
		echo '<ul class="aicc-wiz__list">';
		echo '<li>' . esc_html__( 'A new store has no purchase history yet. Copilt then recommends related products from your catalog, matched by category and similar fallbacks, and labels them as related products.', 'copilt-recommendations-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Products are described as bought together only when real orders show customers buying them together.', 'copilt-recommendations-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Importing your past orders can improve how relevant the recommendations are. It is optional and starts only when you choose it.', 'copilt-recommendations-for-woocommerce' ) . '</li>';
		echo '</ul>';

		$orders = $m['steps'][ AICC_Setup_Wizard_State::STEP_ORDERS ]['status'];
		if ( in_array( $orders, array( AICC_Setup_Wizard_State::ST_OPTIONAL, AICC_Setup_Wizard_State::ST_SKIPPED ), true ) ) {
			echo '<p><button type="button" class="button button-secondary" data-aicc-wiz-action="import_start">' . esc_html__( 'Import order history', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
			echo '<p class="aicc-wiz__result" data-aicc-wiz-result="orders-live" role="status" aria-live="polite"></p>';
		}

		echo '<h3 class="aicc-wiz__sub">' . esc_html__( 'Preview', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
		echo '<p>' . esc_html__( 'See what the widget would recommend next to your newest product, and what that recommendation is based on.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		echo '<p><button type="button" class="button button-secondary" data-aicc-wiz-action="preview">' . esc_html__( 'Preview recommendations', 'copilt-recommendations-for-woocommerce' ) . '</button></p>';
		echo '<div class="aicc-wiz__result" data-aicc-wiz-result="preview" role="status" aria-live="polite"></div>';
	}
}

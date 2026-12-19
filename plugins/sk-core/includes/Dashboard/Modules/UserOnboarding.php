<?php

namespace SK\Core\Dashboard\Modules;

use SK\Core\Wallet\Banner;
use SK\Core\Wallet\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * User Onboarding — welcome modal for first-time users. Always on —
 * used to have an on/off switch under Settings → User Onboarding; removed.
 *
 * Ported from plugin: user-onboarding
 */
class UserOnboarding {

	public function __construct() {
		add_action( 'user_register', [ $this, 'mark_for_onboarding' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'wp_footer', [ $this, 'render_modal' ] );
		add_action( 'wp_ajax_uob_complete_onboarding', [ $this, 'ajax_complete' ] );
		add_action( 'wp_ajax_sk_create_nostr_identity', [ $this, 'ajax_create_nostr_identity' ] );
		add_action( 'wp_ajax_sk_delete_nostr_identity', [ $this, 'ajax_delete_nostr_identity' ] );
		add_action( 'wp_ajax_sk_get_nostr_nsec', [ $this, 'ajax_get_nostr_nsec' ] );
		add_action( 'wp_ajax_uob_save_shop', [ $this, 'ajax_save_shop' ] );
		add_action( 'wp_ajax_uob_save_wallet', [ $this, 'ajax_save_wallet' ] );
		add_action( 'wp_ajax_uob_upload_image', [ $this, 'ajax_upload_image' ] );
		add_action( 'deleted_user', [ $this, 'cleanup' ] );

		// Dashboard banner for existing users who missed onboarding.
		// content_before fires INSIDE .sk-dashboard-wrap, right next to the
		// sidebar and content. That turned the banner into a third flex child
		// and ate into the content's width (1440px: sidebar 220 | banner 639
		// | content 476). inside_before renders it above the content instead,
		// like the contact notice from ContactDetails.
		add_action( 'sk_dashboard_content_inside_before', [ $this, 'nostr_identity_banner' ] );
	}

	// ── Helpers ────────────────────────────────────────────────────────────

	private function should_show( int $user_id ): bool {
		return get_user_meta( $user_id, 'uob_show_onboarding', true ) === 'yes';
	}

	// ── Registration Hook ──────────────────────────────────────────────────

	public function mark_for_onboarding( $user_id ): void {
		update_user_meta( $user_id, 'uob_show_onboarding', 'yes' );
	}

	// ── Assets ─────────────────────────────────────────────────────────────

	public function enqueue_assets(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		if ( ! $this->should_show( get_current_user_id() ) ) {
			return;
		}

		// Not SK_CORE_VERSION: that stays the same between releases while
		// the file itself changes — the browser would then keep the old
		// one. Like the other assets, versioned via the newest timestamp
		// in the assets folder.
		$assets_version = function_exists( 'sk_assets_version' )
			? sk_assets_version( SK_CORE_DIR . '/assets' )
			: SK_CORE_VERSION;

		wp_enqueue_style( 'sk-onboarding', plugins_url( 'assets/css/sk-onboarding.css', SK_CORE_FILE ), [], $assets_version );
		wp_enqueue_script( 'sk-onboarding', plugins_url( 'assets/js/sk-onboarding.js', SK_CORE_FILE ), [ 'jquery' ], $assets_version, true );
		wp_localize_script( 'sk-onboarding', 'uobAjax', [
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'uob_ajax_nonce' ),
		] );

		// Its own object: the Nostr banner script localizes uobAjax as well,
		// and whichever prints last would drop the other one's keys.
		// The location field rides on the geocoding proxy the settings page
		// already uses — rate limited and cached over there.
		wp_localize_script( 'sk-onboarding', 'uobShop', [
			'geoNonce' => wp_create_nonce( 'sk_geo_geocode' ),
			'hasGeo'   => has_action( 'wp_ajax_sk_geo_geocode' ) ? 1 : 0,
		] );
	}

	// ── Modal Output ───────────────────────────────────────────────────────

	public function render_modal(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		if ( ! $this->should_show( get_current_user_id() ) ) {
			return;
		}

		$user       = wp_get_current_user();
		$first_name = $user->first_name ?: $user->display_name;

		if ( $first_name && stripos( $first_name, 'satoshi-' ) === 0 ) {
			$first_name = '';
		}

		?>
		<div id="uob-modal" class="uob-modal">
			<div class="uob-modal-content">
				<div class="uob-progress">
					<span class="uob-dot active" data-slide="0"></span>
					<span class="uob-dot" data-slide="1"></span>
					<span class="uob-dot" data-slide="2"></span>
					<span class="uob-dot" data-slide="3"></span>
					<span class="uob-dot" data-slide="4"></span>
					<span class="uob-dot" data-slide="5"></span>
					<span class="uob-dot" data-slide="6"></span>
					<span class="uob-dot" data-slide="7"></span>
					<span class="uob-dot" data-slide="8"></span>
				</div>

				<button type="button" class="uob-close" aria-label="<?php esc_attr_e( 'Schließen', 'sk-core' ); ?>">
					<i class="fas fa-times"></i>
				</button>

				<!-- Slide 1: Welcome -->
				<div class="uob-slide active" data-slide="0">
					<div class="uob-slide-icon"><i class="fas fa-hand-peace"></i></div>
					<h2><?php printf( __( 'Willkommen%s!', 'sk-core' ), $first_name ? ', ' . esc_html( $first_name ) : '' ); ?></h2>
					<p><?php _e( 'Schön, dass du hier bist! Wir zeigen dir in wenigen Schritten, wie SatoshisKleinanzeigen funktioniert.', 'sk-core' ); ?></p>
					<p class="uob-subtitle"><?php _e( 'Der Bitcoin-Marktplatz für Deutschland, Österreich und die Schweiz', 'sk-core' ); ?></p>
				</div>

				<!-- Slide 2: How to Buy -->
				<div class="uob-slide" data-slide="1">
					<div class="uob-slide-icon"><i class="fas fa-shopping-cart"></i></div>
					<h2><?php _e( 'Kaufen', 'sk-core' ); ?></h2>
					<ul class="uob-feature-list">
						<li>
							<i class="fas fa-search"></i>
							<div>
								<strong><?php _e( 'Anzeigen durchsuchen', 'sk-core' ); ?></strong>
								<span><?php _e( 'Finde Produkte in verschiedenen ', 'sk-core' ); ?><a href="<?php echo esc_url( home_url( '/kategorien/' ) ); ?>" target="_blank" rel="noopener"><?php _e( 'Kategorien', 'sk-core' ); ?></a><?php _e( ' oder dem ', 'sk-core' ); ?><a href="<?php echo esc_url( home_url( '/shop/' ) ); ?>" target="_blank" rel="noopener"><?php _e( 'Marktplatz', 'sk-core' ); ?></a></span>
							</div>
						</li>
						<li>
							<i class="fas fa-comments"></i>
							<div>
								<strong><?php _e( 'Anbieter anschreiben', 'sk-core' ); ?></strong>
								<span><?php _e( 'Direkt per Chat auf dem Inserat — ohne Umweg über fremde Dienste', 'sk-core' ); ?></span>
							</div>
						</li>
						<li>
							<i class="fab fa-bitcoin"></i>
							<div>
								<strong><?php _e( 'Mit Bitcoin bezahlen', 'sk-core' ); ?></strong>
								<span><?php _e( 'Über „Sofortkauf“ am Inserat, direkt in die Wallet des Anbieters', 'sk-core' ); ?></span>
							</div>
						</li>
					</ul>
				</div>

				<!-- Slide 3: How to Sell -->
				<div class="uob-slide" data-slide="2">
					<h2><?php _e( 'Verkaufen', 'sk-core' ); ?></h2>
					<ul class="uob-feature-list">
						<li>
							<i class="fas fa-user-circle"></i>
							<div>
								<strong><?php _e( 'Shop-Profil erstellen', 'sk-core' ); ?></strong>
								<span><?php _e( 'Gleich im nächsten Schritt. Anfragen erreichen dich per Chat; eigene Kontaktwege sind freiwillig', 'sk-core' ); ?></span>
							</div>
						</li>
						<li>
							<i class="fas fa-plus-circle"></i>
							<div>
								<strong><?php _e( 'Anzeigen erstellen', 'sk-core' ); ?></strong>
								<span><?php _e( 'Dashboard → Angebote → Neues Produkt hinzufügen', 'sk-core' ); ?></span>
							</div>
						</li>
						<li>
							<i class="fas fa-check-circle"></i>
							<div>
								<strong><?php _e( 'Produkt vervollständigen', 'sk-core' ); ?></strong>
								<span><?php _e( 'Produktbild, Preis, Versand und Beschreibung hinzufügen, absenden, fertig!', 'sk-core' ); ?></span>
							</div>
						</li>
						<?php if ( sk_module_active( 'sk_payments' ) && \SK\Modules\Payments\Commission\Generator::is_enabled() ) : ?>
						<li>
							<i class="fas fa-percent"></i>
							<div>
								<strong><?php _e( 'Gebühr nur beim Verkauf', 'sk-core' ); ?></strong>
								<span>
									<?php
									printf(
										/* translators: 1: percentage, 2: sats */
										esc_html__( 'Inserieren ist gratis. Nach einem Verkauf zahlst du %1$s %%, höchstens %2$s Sats', 'sk-core' ),
										esc_html( str_replace( '.', ',', (string) \SK\Modules\Payments\Commission\Generator::get_rate() ) ),
										esc_html( number_format_i18n( \SK\Modules\Payments\Commission\Generator::get_cap() ) )
									);
									?>
								</span>
							</div>
						</li>
						<?php endif; ?>
					</ul>
				</div>

				<!-- Slide 4: Recovery code -->
				<div class="uob-slide" data-slide="3">
					<div class="uob-slide-icon"><i class="fas fa-life-ring"></i></div>
					<h2><?php _e( 'Dein Notfall-Schlüssel', 'sk-core' ); ?></h2>
					<p><?php _e( 'Du meldest dich mit deiner Wallet oder deinem Schlüssel an. Geht der verloren, kommst du nur mit einem Notfall-Schlüssel wieder in dein Konto.', 'sk-core' ); ?></p>
					<?php if ( class_exists( 'SK\Modules\Auth\RecoveryCode' ) ) : ?>
						<?php if ( \SK\Modules\Auth\RecoveryCode::has_code( get_current_user_id() ) ) : ?>
							<p style="text-align:center;color:#5cb85c;font-weight:600;"><i class="fas fa-check-circle"></i> <?php _e( 'Notfall-Schlüssel bereits vorhanden!', 'sk-core' ); ?></p>
						<?php else : ?>
							<?php \SK\Modules\Auth\RecoveryCode::render_generator( false ); ?>
						<?php endif; ?>
					<?php endif; ?>
					<p class="uob-tip"><i class="fas fa-lightbulb"></i> <?php _e( 'Später findest du ihn in den Einstellungen ganz unten.', 'sk-core' ); ?></p>
				</div>

				<!-- Slide 5: Your shop — the only slide that asks for something -->
				<?php
				$uob_info   = function_exists( 'sk_get_store_info' ) ? sk_get_store_info( get_current_user_id() ) : [];
				$uob_name   = (string) ( $uob_info['store_name'] ?? '' );
				$uob_place  = (string) ( $uob_info['find_address'] ?? '' );
				$uob_avatar = (int) ( $uob_info['gravatar'] ?? 0 );
				$uob_banner = (int) ( $uob_info['banner'] ?? 0 );
				?>
				<div class="uob-slide" data-slide="4">
					<h2><?php _e( 'Dein Auftritt', 'sk-core' ); ?></h2>
					<p><?php _e( 'Vier Angaben — alle freiwillig und später änderbar.', 'sk-core' ); ?></p>

					<div class="uob-form">
						<label class="uob-field">
							<span class="uob-field-label"><?php _e( 'Anbietername', 'sk-core' ); ?></span>
							<input type="text" id="uob-store-name" maxlength="60" value="<?php echo esc_attr( $uob_name ); ?>"
							       placeholder="<?php esc_attr_e( 'z. B. Bitcoin Werkstatt', 'sk-core' ); ?>">
							<span class="uob-field-hint"><?php _e( 'Steht über deinen Inseraten und bestimmt deine Nostr-Adresse.', 'sk-core' ); ?></span>
						</label>

						<div class="uob-images">
							<div class="uob-image" data-kind="gravatar">
								<span class="uob-field-label"><?php _e( 'Profilbild', 'sk-core' ); ?></span>
								<label class="uob-drop uob-drop--round">
									<input type="file" accept="image/*" hidden>
									<img alt="" <?php echo $uob_avatar ? 'src="' . esc_url( (string) wp_get_attachment_image_url( $uob_avatar, 'thumbnail' ) ) . '"' : 'hidden'; ?>>
									<i class="fas fa-user" <?php echo $uob_avatar ? 'hidden' : ''; ?>></i>
								</label>
							</div>

							<div class="uob-image uob-image--wide" data-kind="banner">
								<span class="uob-field-label"><?php _e( 'Banner', 'sk-core' ); ?></span>
								<label class="uob-drop">
									<input type="file" accept="image/*" hidden>
									<img alt="" <?php echo $uob_banner ? 'src="' . esc_url( (string) wp_get_attachment_image_url( $uob_banner, 'medium' ) ) . '"' : 'hidden'; ?>>
									<i class="fas fa-image" <?php echo $uob_banner ? 'hidden' : ''; ?>></i>
								</label>
							</div>
						</div>

						<label class="uob-field uob-field--place">
							<span class="uob-field-label"><?php _e( 'Ort', 'sk-core' ); ?></span>
							<input type="text" id="uob-place" autocomplete="off" value="<?php echo esc_attr( $uob_place ); ?>"
							       placeholder="<?php esc_attr_e( 'Stadt oder Region genügt', 'sk-core' ); ?>">
							<span class="uob-field-hint"><?php _e( 'Nur so genau, wie du magst — für Abholung und die Umkreissuche.', 'sk-core' ); ?></span>
							<ul class="uob-place-list" hidden></ul>
						</label>
					</div>

					<p class="uob-tip"><i class="fas fa-lightbulb"></i> <?php printf( __( 'Kontaktwege, Adresse und Öffnungszeiten folgen später in den <a href="%s" target="_blank" rel="noopener">Einstellungen</a>.', 'sk-core' ), esc_url( home_url( '/dashboard/settings/store/' ) ) ); ?></p>
					<div id="uob-shop-status" class="uob-status"></div>
				</div>

				<!-- Slide 6: Wallet -->
				<?php
				$uob_wallet  = Settings::can_receive( get_current_user_id() );
				$uob_mailbox = Settings::has_mailbox( get_current_user_id() );
				$uob_fee     = sk_module_active( 'sk_payments' ) && \SK\Modules\Payments\Commission\Generator::is_enabled();
				?>
				<div class="uob-slide" data-slide="5">
					<h2><?php _e( 'Deine Wallet', 'sk-core' ); ?></h2>
					<p><?php _e( 'Käufer bezahlen direkt in deine Wallet. Wir verwahren nichts, müssen aber prüfen können, ob eine Zahlung angekommen ist.', 'sk-core' ); ?></p>

					<div class="uob-form">
						<?php if ( $uob_wallet ) : ?>
							<p class="uob-wallet-ok"><i class="fas fa-check-circle"></i> <?php _e( 'Wallet bereits verbunden!', 'sk-core' ); ?></p>
						<?php else : ?>
							<label class="uob-field">
								<span class="uob-field-label"><?php _e( 'Lightning-Adresse, NWC oder LNDHub', 'sk-core' ); ?></span>
								<input type="text" id="uob-wallet" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="name@getalby.com">
								<span class="uob-field-hint"><?php echo wp_kses( Banner::wallet_hint(), [ 'strong' => [] ] ); ?></span>
							</label>
						<?php endif; ?>

						<?php if ( ! $uob_mailbox ) : ?>
							<label class="uob-field">
								<span class="uob-field-label"><?php _e( 'E-Mail-Adresse', 'sk-core' ); ?></span>
								<input type="email" id="uob-email" autocomplete="email">
								<span class="uob-field-hint"><?php _e( 'Für Bestellungen und Nachrichten. Wird nicht öffentlich angezeigt.', 'sk-core' ); ?></span>
							</label>
						<?php endif; ?>

						<?php if ( ! $uob_wallet || ! $uob_mailbox ) : ?>
							<button type="button" class="uob-btn uob-btn-primary" id="uob-save-wallet">
								<i class="fas fa-plug"></i> <?php _e( 'Prüfen und speichern', 'sk-core' ); ?>
							</button>
						<?php endif; ?>
					</div>
					<div id="uob-wallet-status" class="uob-status" role="status"></div>

					<p class="uob-tip"><i class="fas fa-lightbulb"></i>
						<?php
						$uob_fee
							? _e( 'Du kannst das überspringen und nachholen. Bis dahin kannst du stöbern und kaufen, aber keine Inserate veröffentlichen.', 'sk-core' )
							: _e( 'Du kannst das überspringen und nachholen. Bis dahin haben deine Inserate keinen Kaufknopf.', 'sk-core' );
						?>
					</p>
				</div>

				<!-- Slide 7: Communication -->
				<div class="uob-slide" data-slide="6">
					<div class="uob-slide-icon"><i class="fas fa-comments"></i></div>
					<h2><?php _e( 'Kommunikation', 'sk-core' ); ?></h2>
					<p><?php _e( 'Der Chat ist der direkte Weg zum Anbieter — er steht auf jedem Inserat und du brauchst dafür nichts weiter als dein Konto hier.', 'sk-core' ); ?></p>
					<div class="uob-contact-icons">
						<div class="uob-contact-method uob-contact-method--primary">
							<i class="fas fa-comments uob-icon-chat"></i>
							<span><?php _e( 'Chat', 'sk-core' ); ?></span>
						</div>
					</div>
					<p class="uob-contact-note"><?php _e( 'Manche Anbieter geben zusätzlich eigene Kontaktwege an:', 'sk-core' ); ?></p>
					<div class="uob-contact-icons uob-contact-icons--secondary">
						<div class="uob-contact-method">
							<i class="fab fa-telegram uob-icon-telegram"></i>
							<span><?php _e( 'Telegram', 'sk-core' ); ?></span>
						</div>
						<div class="uob-contact-method">
							<i class="fas fa-envelope uob-icon-email"></i>
							<span><?php _e( 'E-Mail', 'sk-core' ); ?></span>
						</div>
						<div class="uob-contact-method">
							<i class="fas fa-phone uob-icon-phone"></i>
							<span><?php _e( 'Telefon', 'sk-core' ); ?></span>
						</div>
						<div class="uob-contact-method">
							<i class="fas fa-bolt uob-icon-nostr"></i>
							<span><?php _e( 'Nostr', 'sk-core' ); ?></span>
						</div>
					</div>
					<p class="uob-tip"><i class="fas fa-lightbulb"></i> <?php _e( 'Tipp: Deine Chats findest du im Dashboard unter "Nachrichten"', 'sk-core' ); ?></p>
					<p class="uob-tip"><i class="fas fa-lightbulb"></i> <?php printf( __( 'Tipp: Folge uns auf <a href="%s" target="_blank" rel="noopener">Nostr</a> oder tritt dem offiziellen <a href="%s" target="_blank" rel="noopener">Telegram Kanal</a> bei', 'sk-core' ), 'https://nostrich.org/p/nprofile1qqsg3fglunsprjgg0z2efc0qpcshrjkvyksfk9lracjawpuzs0quy8cqxrg92', 'https://t.me/satoshiskleinanzeige' ); ?></p>
				</div>

				<!-- Slide 8: Nostr Identity -->
				<?php $has_nostr = ! empty( get_user_meta( get_current_user_id(), 'nostr_public_key', true ) ); ?>
				<div class="uob-slide" data-slide="7"<?php if ( $has_nostr ) echo 'data-skip="true"'; ?>>
					<div class="uob-slide-icon"><i class="fas fa-key"></i></div>
					<h2><?php _e( 'Nostr-Identität erstellen', 'sk-core' ); ?></h2>
					<p><?php _e( 'Wir empfehlen dir, eine Nostr-Identität zu erstellen. Damit werden deine Inserate kryptographisch signiert und deine Reputation nachweisbar.', 'sk-core' ); ?></p>
					<ul class="uob-feature-list">
						<li>
							<i class="fas fa-shield-alt"></i>
							<div>
								<strong><?php _e( 'Scam-Schutz', 'sk-core' ); ?></strong>
								<span><?php _e( 'Deine Reputation ist an deine Identität gebunden', 'sk-core' ); ?></span>
							</div>
						</li>
						<li>
							<i class="fas fa-bolt"></i>
							<div>
								<strong><?php _e( 'Lightning Zaps', 'sk-core' ); ?></strong>
								<span><?php _e( 'Erhalte Lightning-Zahlungen direkt auf dein Profil', 'sk-core' ); ?></span>
							</div>
						</li>
						<li>
							<i class="fas fa-check-double"></i>
							<div>
								<strong><?php _e( 'Verifizierbar', 'sk-core' ); ?></strong>
								<span><?php _e( 'Deine Inserate sind kryptographisch beweisbar deine', 'sk-core' ); ?></span>
							</div>
						</li>
					</ul>
					<?php if ( ! $has_nostr ) : ?>
						<div class="uob-nostr-actions" style="margin-top:16px;text-align:center;">
							<button type="button" class="uob-btn uob-btn-primary" id="uob-create-nostr">
								<i class="fas fa-key"></i> <?php _e( 'Ja, Nostr-Identität erstellen', 'sk-core' ); ?>
							</button>
							<div id="uob-nostr-status" style="margin-top:8px;font-size:13px;color:#5a6a7e;"></div>

							<?php
							/*
							 * The generated key belongs to the user, so they need to see it
							 * at least once. Without it, they can't use their identity
							 * anywhere else — it would only be worth anything here with us.
							 *
							 * It's not in the markup, but fetched only when it's actually
							 * needed: otherwise it would sit in the HTML of every page view.
							 */
							?>
							<div id="uob-nostr-key" style="display:none;margin-top:16px;text-align:left;">
								<p style="font-size:13px;color:#e06c75;margin:0 0 6px;">
									<i class="fas fa-exclamation-triangle"></i>
									<?php _e( 'Schreib diesen Schlüssel auf und bewahre ihn sicher. Er ist deine Identität. Wer ihn hat, ist du. Wir zeigen ihn dir später unter „Nostr/LN Link" wieder, aber verlass dich nicht darauf.', 'sk-core' ); ?>
								</p>
								<code id="uob-nsec-value" style="display:block;word-break:break-all;font-size:12px;padding:8px;border-radius:6px;background:rgba(0,0,0,0.25);"></code>
								<button type="button" class="uob-btn" id="uob-copy-nsec" style="margin-top:8px;">
									<i class="fas fa-copy"></i> <?php _e( 'Kopieren', 'sk-core' ); ?>
								</button>
							</div>
						</div>
					<?php else : ?>
						<p style="text-align:center;color:#5cb85c;font-weight:600;"><i class="fas fa-check-circle"></i> <?php _e( 'Nostr-Identität bereits vorhanden!', 'sk-core' ); ?></p>
					<?php endif; ?>
				</div>

				<!-- Slide 9: Get Started -->
				<div class="uob-slide" data-slide="8">
					<div class="uob-slide-icon"><i class="fas fa-rocket"></i></div>
					<h2><?php _e( 'Los geht\'s!', 'sk-core' ); ?></h2>
					<p><?php _e( 'Du bist startklar! Hier sind deine nächsten Schritte:', 'sk-core' ); ?></p>
					<div class="uob-action-cards">
						<a href="<?php echo esc_url( home_url( '/shop/' ) ); ?>" class="uob-action-card" target="_blank" rel="noopener">
							<i class="fas fa-search"></i>
							<strong><?php _e( 'Anzeigen durchstöbern', 'sk-core' ); ?></strong>
						</a>
						<a href="<?php echo esc_url( home_url( '/dashboard/' ) ); ?>" class="uob-action-card" target="_blank" rel="noopener">
							<i class="fas fa-tachometer-alt"></i>
							<strong><?php _e( 'Zum Dashboard', 'sk-core' ); ?></strong>
						</a>
						<a href="<?php echo esc_url( home_url( '/faq/' ) ); ?>" class="uob-action-card" target="_blank" rel="noopener">
							<i class="fas fa-question-circle"></i>
							<strong><?php _e( 'FAQ besuchen', 'sk-core' ); ?></strong>
						</a>
					</div>
				</div>

				<div class="uob-navigation">
					<button type="button" class="uob-btn uob-btn-skip"><?php _e( 'Überspringen', 'sk-core' ); ?></button>
					<div class="uob-nav-buttons">
						<button type="button" class="uob-btn uob-btn-prev" style="display:none;">
							<i class="fas fa-arrow-left"></i> <?php _e( 'Zurück', 'sk-core' ); ?>
						</button>
						<button type="button" class="uob-btn uob-btn-next uob-btn-primary">
							<?php _e( 'Weiter', 'sk-core' ); ?> <i class="fas fa-arrow-right"></i>
						</button>
						<button type="button" class="uob-btn uob-btn-finish uob-btn-primary" style="display:none;">
							<?php _e( 'Verstanden!', 'sk-core' ); ?> <i class="fas fa-check"></i>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	// ── AJAX ───────────────────────────────────────────────────────────────

	/**
	 * Save what the shop slide asked for.
	 *
	 * Coordinates are only taken when they came with a picked suggestion —
	 * free text alone sets the written address but never a position, so
	 * nobody lands in the middle of nowhere because of a typo.
	 */
	public function ajax_save_shop(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			wp_send_json_error( [ 'message' => __( 'Nicht angemeldet.', 'sk-core' ) ] );
		}

		$settings = (array) get_user_meta( $user_id, 'sk_profile_settings', true );

		$name = isset( $_POST['store_name'] )
			? mb_substr( sanitize_text_field( wp_unslash( $_POST['store_name'] ) ), 0, 60 )
			: '';

		// The same collision check the settings form runs — otherwise onboarding
		// would be the one door through which an established name can be taken.
		if ( '' !== $name ) {
			$check = apply_filters( 'sk_validate_store_name', null, $name, $user_id );

			if ( is_wp_error( $check ) ) {
				wp_send_json_error( [
					'field'   => 'store_name',
					'message' => $check->get_error_message(),
				] );
			}
		}

		$place = isset( $_POST['place'] )
			? mb_substr( sanitize_text_field( wp_unslash( $_POST['place'] ) ), 0, 120 )
			: '';

		$lat = isset( $_POST['lat'] ) ? (float) wp_unslash( $_POST['lat'] ) : 0.0;
		$lng = isset( $_POST['lng'] ) ? (float) wp_unslash( $_POST['lng'] ) : 0.0;

		if ( '' !== $place ) {
			$previous = (string) ( $settings['find_address'] ?? '' );

			$settings['find_address'] = $place;
			update_user_meta( $user_id, 'sk_geo_address', $place );

			if ( abs( $lat ) <= 90 && abs( $lng ) <= 180 && ( $lat || $lng ) ) {
				$settings['location'] = $lat . ',' . $lng;
				update_user_meta( $user_id, 'sk_geo_latitude', (string) $lat );
				update_user_meta( $user_id, 'sk_geo_longitude', (string) $lng );
				update_user_meta( $user_id, 'sk_geo_public', 1 );
			} elseif ( $place !== $previous ) {
				// Typed over a picked place: no pin at all beats a pin on the
				// town they just replaced.
				$settings['location'] = '';
				delete_user_meta( $user_id, 'sk_geo_latitude' );
				delete_user_meta( $user_id, 'sk_geo_longitude' );
				delete_user_meta( $user_id, 'sk_geo_public' );
			}
		}

		update_user_meta( $user_id, 'sk_profile_settings', $settings );

		// Writes the sk_store_name meta the uniqueness check reads.
		if ( '' !== $name ) {
			sk_set_store_name( $user_id, $name );
		}

		// No sk_store_profile_saved here: its listeners read the settings form
		// out of $_POST and would blank what this request does not send.
		wp_send_json_success( [ 'store_name' => $name ] );
	}

	/**
	 * Check and save what the wallet slide asked for.
	 *
	 * Both fields are optional; each is saved on its own, so a wallet that
	 * fails the check does not cost the mail address.
	 */
	public function ajax_save_wallet(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			wp_send_json_error( [ 'message' => __( 'Nicht angemeldet.', 'sk-core' ) ] );
		}

		// The check contacts a server the caller names, same limit as the
		// test buttons in the settings.
		if ( ! sk_rate_limit( 'wallet-test:' . $user_id, 10 ) ) {
			wp_send_json_error( [ 'message' => __( 'Zu viele Versuche, bitte kurz warten.', 'sk-core' ) ] );
		}

		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );

		// Only for accounts without a mailbox. Changing a real address asks
		// for the password, and that happens in the settings.
		if ( ! empty( $_POST['email'] ) && ! Settings::has_mailbox( $user_id ) ) {
			if ( ! is_email( $email ) || \SK\Core\Emails\Manager::is_placeholder_email( $email ) ) {
				wp_send_json_error( [ 'message' => __( 'Diese E-Mail-Adresse ist ungültig.', 'sk-core' ) ] );
			}

			$result = email_exists( $email )
				? new \WP_Error( 'email_taken', __( 'Diese E-Mail-Adresse gehört schon zu einem anderen Konto.', 'sk-core' ) )
				: wp_update_user( [ 'ID' => $user_id, 'user_email' => $email ] );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'message' => $result->get_error_message() ] );
			}

			$settings                  = get_user_meta( $user_id, 'sk_profile_settings', true );
			$settings                  = is_array( $settings ) ? $settings : [];
			$settings['setting_email'] = $email;
			update_user_meta( $user_id, 'sk_profile_settings', $settings );
		}

		// Not sanitize_text_field(): it drops %XX sequences, and an NWC string
		// may carry its relay URL-encoded. connect() accepts known formats only.
		$wallet = trim( wp_strip_all_tags( (string) wp_unslash( $_POST['wallet'] ?? '' ) ) );

		if ( '' !== $wallet ) {
			$result = Settings::connect( $user_id, $wallet );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'message' => $result->get_error_message() ] );
			}
		}

		wp_send_json_success( [
			'wallet'  => Settings::can_receive( $user_id ),
			'mailbox' => Settings::has_mailbox( $user_id ),
		] );
	}

	/**
	 * One picture for the profile or the banner.
	 */
	public function ajax_upload_image(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			wp_send_json_error( [ 'message' => __( 'Nicht angemeldet.', 'sk-core' ) ] );
		}

		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( [ 'message' => __( 'Keine Berechtigung zum Hochladen.', 'sk-core' ) ] );
		}

		$kind = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) );

		if ( ! in_array( $kind, [ 'gravatar', 'banner' ], true ) || empty( $_FILES['file'] ) ) {
			wp_send_json_error( [ 'message' => __( 'Kein Bild erhalten.', 'sk-core' ) ] );
		}

		$type = wp_check_filetype( $_FILES['file']['name'] ?? '' );

		if ( ! $type['type'] || ! str_starts_with( (string) $type['type'], 'image/' ) ) {
			wp_send_json_error( [ 'message' => __( 'Bitte ein Bild wählen.', 'sk-core' ) ] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_handle_upload( 'file', 0 );

		if ( is_wp_error( $attachment_id ) ) {
			wp_send_json_error( [ 'message' => $attachment_id->get_error_message() ] );
		}

		wp_update_post( [ 'ID' => $attachment_id, 'post_author' => $user_id ] );

		$settings          = (array) get_user_meta( $user_id, 'sk_profile_settings', true );
		$settings[ $kind ] = (int) $attachment_id;
		update_user_meta( $user_id, 'sk_profile_settings', $settings );

		wp_send_json_success( [
			'id'  => (int) $attachment_id,
			'url' => wp_get_attachment_image_url( $attachment_id, 'gravatar' === $kind ? 'thumbnail' : 'medium' ),
		] );
	}

	public function ajax_complete(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => 'Not logged in.' ] );
		}

		$user_id = get_current_user_id();

		// "Later" on the Nostr banner — just dismiss the banner, don't change the onboarding state.
		if ( ! empty( $_POST['dismiss_nostr'] ) ) {
			update_user_meta( $user_id, 'sk_nostr_banner_dismissed', 1 );
			wp_send_json_success( [ 'message' => 'Banner dismissed.' ] );
		}

		delete_user_meta( $user_id, 'uob_show_onboarding' );
		update_user_meta( $user_id, 'uob_onboarding_completed', 'yes' );

		wp_send_json_success( [ 'message' => 'Onboarding completed.' ] );
	}

	/**
	 * AJAX: Create Nostr identity for current user.
	 */
	public function ajax_create_nostr_identity(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => 'Not logged in.' ] );
		}

		$user_id = get_current_user_id();

		// Already has identity?
		if ( \SK\Modules\Auth\NostrIdentity::has_identity( $user_id ) ) {
			wp_send_json_success( [
				'message' => __( 'Nostr-Identität existiert bereits.', 'sk-core' ),
				'npub'    => \SK\Modules\Auth\NostrIdentity::get_npub( $user_id ),
			] );
		}

		try {
			$pubkey = \SK\Modules\Auth\NostrIdentity::create_for_user( $user_id );
			$npub   = \SK\Modules\Auth\NostrIdentity::get_npub( $user_id );

			wp_send_json_success( [
				'message' => __( 'Nostr-Identität erstellt!', 'sk-core' ),
				'npub'    => $npub,
				'pubkey'  => $pubkey,
			] );
		} catch ( \Throwable $e ) {
			wp_send_json_error( [ 'message' => $e->getMessage() ] );
		}
	}

	/**
	 * AJAX: Delete the generated Nostr identity for current user, so they
	 * can re-link with their own browser-extension key via the auth-connector.
	 */
	/**
	 * Hand the Nostr private key to its owner, on request only.
	 *
	 * The key used to be embedded in the page via wp_localize_script, which put it
	 * into the HTML of every visit to the connector page — readable by any other
	 * script on that page and by anything that caches markup. It is now fetched
	 * here, and only ever for the logged in user themselves: the id comes from the
	 * session, never from the request, so there is nothing to tamper with.
	 */
	public function ajax_get_nostr_nsec(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => __( 'Du musst angemeldet sein.', 'sk-core' ) ], 401 );
		}

		$nsec = \SK\Modules\Auth\NostrIdentity::get_nsec( get_current_user_id() );

		if ( empty( $nsec ) ) {
			wp_send_json_error( [ 'message' => __( 'Fuer diesen Account ist kein Nostr-Schluessel hinterlegt.', 'sk-core' ) ], 404 );
		}

		nocache_headers();
		wp_send_json_success( [ 'nsec' => $nsec ] );
	}

	public function ajax_delete_nostr_identity(): void {
		check_ajax_referer( 'uob_ajax_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => 'Not logged in.' ] );
		}

		$user_id = get_current_user_id();
		\SK\Modules\Auth\NostrIdentity::delete_for_user( $user_id );

		wp_send_json_success( [
			'message' => __( 'Nostr-Identität gelöscht. Du kannst jetzt einen eigenen Nostr-Account über deine Browser-Extension verknüpfen.', 'sk-core' ),
		] );
	}

	/**
	 * Script and config for creating a Nostr identity.
	 *
	 * Needed by both the banner and the Nostr/LN link page — both call the
	 * same `sk_create_nostr_identity` endpoint with the same nonce.
	 */
	public static function enqueue_nostr_script(): void {
		$js_path = SK_CORE_DIR . '/assets/js/dashboard/nostr-banner.js';

		wp_enqueue_script(
			'sk-nostr-banner',
			SK_CORE_ASSETS . '/js/dashboard/nostr-banner.js',
			[ 'jquery' ],
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : SK_CORE_VERSION,
			true
		);

		wp_localize_script(
			'sk-nostr-banner',
			'uobAjax',
			[
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'uob_ajax_nonce' ),
			]
		);
	}

	/**
	 * Dashboard banner for existing users without Nostr identity.
	 */
	public function nostr_identity_banner(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		// On the Nostr/LN link page the banner would be redundant: the
		// action itself is right there. isset() instead of get_query_var(),
		// because the rewrite rule sets the query var to '' and
		// get_query_var() can't tell that apart from "not set".
		global $wp;
		if ( isset( $wp->query_vars['auth-connector'] ) ) {
			return;
		}

		$user_id = get_current_user_id();

		// Only show if onboarding completed but no Nostr identity.
		if ( get_user_meta( $user_id, 'uob_onboarding_completed', true ) !== 'yes' ) {
			return;
		}
		if ( \SK\Modules\Auth\NostrIdentity::has_pubkey( $user_id ) ) {
			return;
		}
		// User manually entered an npub in the store settings — even without
		// a linked account that's a deliberate Nostr presence, stop nagging.
		$profile_settings = get_user_meta( $user_id, 'sk_profile_settings', true );
		if ( is_array( $profile_settings ) && ! empty( $profile_settings['nostr'] ) ) {
			return;
		}
		if ( get_user_meta( $user_id, 'sk_nostr_banner_dismissed', true ) ) {
			return;
		}
		// Only mention what actually runs on this installation. The Nostr
		// modules can be toggled individually — on live, sk_nostr_market,
		// sk_zaps, and sk_reputation are off, so a promise like "your
		// listings appear on Nostr" would simply be wrong there.
		$benefits = [];

		if ( sk_module_active( 'sk_nostr_market' ) ) {
			$benefits[] = __( 'Inserate auch auf Nostr', 'sk-core' );
		}
		if ( sk_module_active( 'sk_feed' ) ) {
			$benefits[] = __( 'Beiträge auch auf Nostr', 'sk-core' );
		}
		if ( sk_module_active( 'sk_nostr_market' ) ) {
			$benefits[] = __( 'Chat-Nachrichten auch als Nostr-DM', 'sk-core' );
		}
		if ( sk_module_active( 'sk_zaps' ) ) {
			$benefits[] = __( 'Zaps empfangen', 'sk-core' );
		}
		$benefits[] = __( 'Anmeldung mit Nostr', 'sk-core' );

		$connector_url = sk_get_navigation_url( 'auth-connector' );
		?>
		<div class="sk-alert sk-alert-info sk-nostr-banner" id="sk-nostr-banner" style="margin-bottom:16px;display:flex;align-items:center;gap:12px;">
			<div style="flex:1;">
				<strong><i class="fas fa-key"></i> <?php _e( 'Nostr-Identität empfohlen', 'sk-core' ); ?></strong>
				<p style="margin:4px 0 0;font-size:13px;">
					<?php
					printf(
						/* translators: %s: list of features a Nostr identity unlocks. */
						esc_html__( 'Damit möglich: %s.', 'sk-core' ),
						esc_html( wp_sprintf_l( '%l', $benefits ) )
					);
					?>
				</p>
				<p style="margin:4px 0 0;font-size:13px;">
					<?php
					if ( $connector_url ) {
						printf(
							/* translators: %s: link to the Nostr/LN Link page. */
							wp_kses( __( 'Du hast schon einen Nostr-Account? Dann verknüpfe diesen unter <a href="%s">Nostr/LN Link</a>, statt hier einen neuen anzulegen.', 'sk-core' ), [ 'a' => [ 'href' => [] ] ] ),
							esc_url( $connector_url )
						);
					} else {
						esc_html_e( 'Du hast schon einen Nostr-Account? Dann verknüpfe diesen unter Nostr/LN Link, statt hier einen neuen anzulegen.', 'sk-core' );
					}
					?>
					<?php esc_html_e( 'Ein hier erstellter Schlüssel gehört dir: du kannst ihn exportieren und überall im Nostr-Netz verwenden, nicht nur hier.', 'sk-core' ); ?>
				</p>
			</div>
			<button type="button" class="sk-btn sk-btn-btc sk-btn-sm" id="sk-nostr-banner-create">
				<i class="fas fa-key"></i> <?php _e( 'Erstellen', 'sk-core' ); ?>
			</button>
			<button type="button" class="sk-btn sk-btn-sm" id="sk-nostr-banner-dismiss" style="background:none;border:none;color:#8b949e;font-size:18px;" title="<?php esc_attr_e( 'Später', 'sk-core' ); ?>">
				<i class="fas fa-times"></i>
			</button>
		</div>
		<?php
		self::enqueue_nostr_script();
	}

	// ── Cleanup ────────────────────────────────────────────────────────────

	public function cleanup( $user_id ): void {
		delete_user_meta( $user_id, 'uob_show_onboarding' );
		delete_user_meta( $user_id, 'uob_onboarding_completed' );
	}
}

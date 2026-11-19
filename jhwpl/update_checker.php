<?php
namespace JHWPL;
/*** VERSION 2.2 */
/* Based on https://developer.wordpress.org/plugins/plugin-basics/self-hosted-updates/ */
defined( 'ABSPATH' ) or die( '' );

/**
 * VERSIONERAT KLASSNAMN — läs detta innan du ändrar något här.
 *
 * jhwpl kopieras in i varje plugin. På en sajt med flera Jalma-plugins laddas
 * ALLA kopior, men bara den FÖRSTA vinner class_exists-racet. Tidigare låg hela
 * filen i ett enda `if ( ! class_exists( 'JHWPL\UpdateChecker' ) )`-block, vilket
 * betydde att en gammal kopia i ett annat plugin kunde tysta ut en nyare kopia
 * helt — ny funktionalitet nådde aldrig fram.
 *
 * Därför: implementationen bor i ett VERSIONSSUFFIXAT klassnamn
 * (UpdateChecker_2_2) som aldrig krockar med en äldre kopia. Det gamla namnet
 * UpdateChecker definieras som alias enbart om ingen annan hunnit före, så att
 * befintliga plugin-bootstraps fortsätter fungera oförändrat.
 *
 * Ett plugin som MÅSTE ha 2.2-beteendet (t.ex. fas-över-notisen) ska instansiera
 * det versionerade namnet direkt:
 *
 *     new \JHWPL\UpdateChecker_2_2( [ ... ] );
 *
 * Då spelar laddningsordningen ingen roll.
 */

if ( ! class_exists( 'JHWPL\UpdateChecker_2_2' ) ) {

	class UpdateChecker_2_2 {

		const JHWPL_VERSION = '2.2';

		private $version;
		private $basename_dir;
		private $basename_file;
		private $info_url;
		private $slug;
		private $cache_key;
		private $fail_key;
		private $license_check;

		public function __construct( $args = [] ) {
			if ( $this->check_args( $args ) ) {
				$this->cache_key     = 'jhwpl_' . md5( $this->info_url );
				$this->fail_key      = $this->cache_key . '_fail';
				$this->license_check = $args['license_check'] ?? null;
				$this->init();
			}
		}

		private function check_args( $args ) {
			$required = [ 'version', 'basename_dir', 'basename_file', 'info_url', 'slug' ];
			foreach ( $required as $key ) {
				if ( empty( $args[ $key ] ) ) {
					return false;
				}
			}
			$this->version       = $args['version'];
			$this->basename_dir  = $args['basename_dir'];
			$this->basename_file = $args['basename_file'];
			$this->info_url      = $args['info_url'];
			$this->slug          = $args['slug'];
			return true;
		}

		private function init() {
			add_filter( 'plugins_api', [ $this, 'info' ], 20, 3 );
			add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'update' ] );
			add_action( 'upgrader_process_complete', [ $this, 'purge' ], 10, 2 );

			// Fas-över-notis (info.json → "moved_to"). Se moved_to() nedan.
			add_action( 'after_plugin_row_' . $this->basename_file, [ $this, 'moved_row' ], 10, 3 );
			add_action( 'admin_notices', [ $this, 'moved_notice' ] );
		}

		/**
		 * Fetch remote plugin info. Cached for 6 hours.
		 * Cache is cleared when WP runs a fresh update check.
		 *
		 * Misslyckade hämtningar cachas separat i 15 min. Utan det skulle varje
		 * laddning av plugins.php göra ett 10-sekunders wp_remote_get när servern
		 * är nere — admin blir obrukbar. Fel-cachen rensas alltid av update().
		 */
		private function fetch_remote() {
			$cached = get_transient( $this->cache_key );

			if ( false !== $cached && '' !== $cached ) {
				return json_decode( $cached );
			}

			if ( get_transient( $this->fail_key ) ) {
				return false;
			}

			$remote = wp_remote_get( $this->info_url, [
				'timeout' => 10,
				'headers' => [ 'Accept' => 'application/json' ],
			] );

			if (
				is_wp_error( $remote )
				|| 200 !== wp_remote_retrieve_response_code( $remote )
				|| empty( wp_remote_retrieve_body( $remote ) )
			) {
				set_transient( $this->fail_key, 1, 15 * MINUTE_IN_SECONDS );
				return false;
			}

			$body = wp_remote_retrieve_body( $remote );
			set_transient( $this->cache_key, $body, 6 * HOUR_IN_SECONDS );

			return json_decode( $body );
		}

		/**
		 * Fas-över: plugin-server → wordpress.org.
		 *
		 * Kanalen är info.json, inte plugin-koden — info.json ligger på servern och
		 * kan ändras när som helst, och läses av VARJE installation vid nästa check.
		 * Ett meddelande som ligger i koden når bara den som redan uppdaterat.
		 *
		 * Format (båda accepteras):
		 *
		 *   "moved_to": "https://wordpress.org/plugins/<slug>/"
		 *
		 *   "moved_to": {
		 *       "url":     "https://wordpress.org/plugins/<slug>/",
		 *       "slug":    "<wp.org-slug>",       // valfritt — skiljer sig ofta från serverns
		 *       "message": "Fritext…",            // valfritt — ersätter standardtexten
		 *       "since":   "2026-08-13"           // valfritt — bara dokumentation
		 *   }
		 *
		 * Returnerar ett objekt med minst ->url, annars null.
		 */
		private function moved_to() {
			$remote = $this->fetch_remote();

			if ( ! $remote || empty( $remote->moved_to ) ) {
				return null;
			}

			$moved = $remote->moved_to;

			if ( is_string( $moved ) ) {
				$moved = (object) [ 'url' => $moved ];
			}

			if ( ! is_object( $moved ) || empty( $moved->url ) ) {
				return null;
			}

			$moved->name = $remote->name ?? $this->slug;

			return $moved;
		}

		/**
		 * Texten i fas-över-notisen. Ren text + en länk, ingen HTML från servern.
		 */
		private function moved_message( $moved ) {
			if ( ! empty( $moved->message ) ) {
				$text = wp_strip_all_tags( $moved->message );
			} else {
				$text = sprintf(
					'%s is now on WordPress.org. This self-hosted copy will not receive any further updates.',
					$moved->name
				);

				// Byter katalognamn också? Då blir wp.org-versionen en NY installation
				// bredvid den här — det måste stå, annars kör användaren två kopior.
				if ( ! empty( $moved->slug ) && $moved->slug !== $this->basename_dir ) {
					$text .= ' It installs as a separate plugin, so deactivate and delete this one afterwards.';
				}
			}

			return sprintf(
				'%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_html( $text ),
				esc_url( $moved->url ),
				esc_html( 'Install it from WordPress.org' )
			);
		}

		/**
		 * Notis-rad direkt under pluginets rad på Plugins-skärmen.
		 * Bäst placering som finns: den syns exakt där användaren agerar,
		 * och kräver ingen dismiss-state.
		 */
		public function moved_row( $file, $plugin_data, $status ) {
			if ( ! current_user_can( 'update_plugins' ) ) {
				return;
			}

			$moved = $this->moved_to();
			if ( ! $moved ) {
				return;
			}

			$columns = 4;
			if ( isset( $GLOBALS['wp_list_table'] ) && is_object( $GLOBALS['wp_list_table'] )
				&& method_exists( $GLOBALS['wp_list_table'], 'get_column_count' ) ) {
				$columns = (int) $GLOBALS['wp_list_table']->get_column_count();
			}

			$active = ( function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) ) ? ' active' : '';

			printf(
				'<tr class="plugin-update-tr%s"><td colspan="%d" class="plugin-update colspanchange">'
					. '<div class="update-message notice inline notice-warning notice-alt"><p>%s</p></div>'
					. '</td></tr>',
				esc_attr( $active ),
				(int) $columns,
				wp_kses_post( $this->moved_message( $moved ) )
			);
		}

		/**
		 * Samma besked på Uppdateringar-skärmen — dit går man när man letar
		 * uppdateringar, och det är just uppdateringar som upphört.
		 * Plugins-skärmen hoppas över: där gör moved_row() jobbet redan.
		 */
		public function moved_notice() {
			if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'update_plugins' ) ) {
				return;
			}

			$screen = get_current_screen();
			if ( ! $screen || 'update-core' !== $screen->id ) {
				return;
			}

			$moved = $this->moved_to();
			if ( ! $moved ) {
				return;
			}

			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				wp_kses_post( $this->moved_message( $moved ) )
			);
		}

		/**
		 * Plugin information popup (View Details link).
		 */
		public function info( $res, $action, $args ) {
			if ( 'plugin_information' !== $action ) {
				return $res;
			}

			if ( $this->basename_dir !== $args->slug ) {
				return $res;
			}

			$remote = $this->fetch_remote();
			if ( ! $remote ) {
				return $res;
			}

			$res = new \stdClass();

			$res->name           = $remote->name ?? '';
			$res->slug           = $remote->slug ?? '';
			$res->version        = $remote->version ?? '';
			$res->tested         = $remote->tested ?? '';
			$res->requires       = $remote->requires ?? '';
			$res->author         = $remote->author ?? '';
			$res->author_profile = $remote->author_profile ?? '';
			$res->download_link  = $remote->download_url ?? '';
			$res->trunk          = $remote->download_url ?? '';
			$res->requires_php   = $remote->requires_php ?? '';
			$res->last_updated   = $remote->last_updated ?? '';

			if ( ! empty( $remote->sections ) ) {
				$res->sections = [
					'description'  => $remote->sections->description ?? '',
					'installation' => $remote->sections->installation ?? '',
					'changelog'    => $remote->sections->changelog ?? '',
				];
			}

			// Fas-över-beskedet först i beskrivningen — den som öppnar detaljerna
			// ska inte behöva scrolla för att få veta att pluginet flyttat.
			$moved = $this->moved_to();
			if ( $moved ) {
				$res->sections = is_array( $res->sections ?? null ) ? $res->sections : [];
				$res->sections['description'] =
					'<p><strong>' . $this->moved_message( $moved ) . '</strong></p>'
					. ( $res->sections['description'] ?? '' );
			}

			if ( ! empty( $remote->banners ) ) {
				$res->banners = [
					'low'  => $remote->banners->low ?? '',
					'high' => $remote->banners->high ?? '',
				];
			}

			return $res;
		}

		/**
		 * Check for updates. Runs when WP builds the update_plugins transient
		 * (every 12h via cron, or manually via "Check Again").
		 * Always fetches fresh data — this hook only fires on actual update checks.
		 *
		 * OBS: en fas-över stoppar INTE uppdateringar. Sista server-releasen ska
		 * fortfarande erbjudas — det är den som bär med sig jhwpl 2.2 och därmed
		 * notisen. När den är installerad är server-versionen frusen och lika med
		 * den installerade, så inget mer erbjuds.
		 */
		public function update( $transient ) {
			if ( $this->license_check && ! call_user_func( $this->license_check ) ) {
				return $transient;
			}

			// Clear our cache so we always get fresh data during an update check.
			delete_transient( $this->cache_key );
			delete_transient( $this->fail_key );

			$remote = $this->fetch_remote();

			// 2.2: installerad version läses ur WP:s egen «checked» (byggs ur filerna på disk precis före filtret),
			// inte ur versionen som pluginets bootstrap angav. Efter en uppdatering körs en ny kontroll i SAMMA
			// anrop (upgrader_process_complete → wp_update_plugins) medan den GAMLA koden fortfarande ligger i
			// minnet; med den gamla versionen som jämförelse lades en uppmaning att uppdatera till just den
			// version som nyss installerats, och den låg kvar upp till 12 h (Jonas 2026-11-19).
			$installed = $this->version;
			if ( isset( $transient->checked[ $this->basename_file ] ) && '' !== (string) $transient->checked[ $this->basename_file ] ) {
				$installed = (string) $transient->checked[ $this->basename_file ];
			}
			// En redan sparad uppmaning som inte längre är nyare än det installerade tas bort.
			if (
				isset( $transient->response[ $this->basename_file ]->new_version )
				&& version_compare( $installed, (string) $transient->response[ $this->basename_file ]->new_version, '>=' )
			) {
				unset( $transient->response[ $this->basename_file ] );
			}

			if (
				$remote
				&& ! empty( $remote->version )
				&& version_compare( $installed, $remote->version, '<' )
				&& version_compare( $remote->requires ?? '0', get_bloginfo( 'version' ), '<=' )
				&& version_compare( $remote->requires_php ?? '0', PHP_VERSION, '<=' )
			) {
				$res              = new \stdClass();
				$res->slug        = $remote->slug ?? '';
				$res->plugin      = $this->basename_file;
				$res->new_version = $remote->version;
				$res->tested      = $remote->tested ?? '';
				$res->package     = $remote->download_url ?? '';

				$transient->response[ $res->plugin ] = $res;
			} elseif ( $remote && ! empty( $remote->version ) && ! isset( $transient->response[ $this->basename_file ] ) ) {
				// Aktuell version: WP (5.5+) visar "Aktivera automatiska uppdateringar" bara
				// för plugins som finns i response ELLER no_update (class-wp-plugins-list-table:
				// update-supported). Utan denna post saknas länken för alla aktuella Jalma-plugins.
				$res              = new \stdClass();
				$res->id          = $this->basename_file;
				$res->slug        = $remote->slug ?? '';
				$res->plugin      = $this->basename_file;
				$res->new_version = $installed;
				$res->url         = '';
				$res->package     = '';

				$transient->no_update[ $this->basename_file ] = $res;
			}

			return $transient;
		}

		public function purge( $upgrader, $options ) {
			if (
				'update' === ( $options['action'] ?? '' )
				&& 'plugin' === ( $options['type'] ?? '' )
			) {
				delete_transient( $this->cache_key );
				delete_transient( $this->fail_key );
			}
		}
	}
}

/**
 * Bakåtkompatibelt alias. Befintliga plugins gör `new \JHWPL\UpdateChecker( … )`
 * och ska fortsätta göra det utan ändring. Definieras bara om ingen äldre kopia
 * hunnit före — då vinner den äldre, precis som förut.
 */
if ( ! class_exists( 'JHWPL\UpdateChecker' ) ) {

	class UpdateChecker extends UpdateChecker_2_2 {}
}

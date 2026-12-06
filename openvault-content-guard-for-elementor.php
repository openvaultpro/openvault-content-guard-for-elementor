<?php
/**
 * Plugin Name:       OpenVault Content Guard for Elementor
 * Plugin URI:        https://openvault.pro
 * Description:       Stops an Elementor save from silently breaking a page. If a save strips the code out of HTML widgets (what Elementor does when the user lacks the unfiltered_html capability) it is blocked; if a page suddenly loses most of its content, the previous version is kept so you can restore it in one click. Emails the site admin at once.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  elementor
 * Author:            OpenVault
 * Author URI:        https://openvault.pro
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openvault-content-guard-for-elementor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OPENVAULT_CG_VERSION', '1.0.0' );
define( 'OPENVAULT_CG_FILE', __FILE__ );

/** The only exception the guard lets through: it makes Elementor show the error instead of saving. */
class OpenVault_Content_Guard_Blocked extends RuntimeException {}

final class OpenVault_Content_Guard {

	const OPTION = 'openvault_cg_settings';
	const LOG    = 'openvault_cg_log';
	const ALLOW  = 'openvault_cg_allow_until';
	const PREV   = '_openvault_cg_prev';
	const SLUG   = 'openvault-content-guard';
	const META   = '_elementor_data';

	/** @var OpenVault_Content_Guard|null */
	private static $instance = null;

	/** @var array Events of this request, emailed on shutdown. */
	private $pending = array();

	/** @var bool Set while restoring, so the guard does not judge its own write. */
	private $restoring = false;

	/** @var array Writes already judged in this request (the same save can reach the filter twice). */
	private $seen = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'update_post_metadata', array( $this, 'on_meta' ), 1, 4 );
		add_filter( 'add_post_metadata', array( $this, 'on_meta' ), 1, 4 );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_openvault_cg', array( $this, 'handle_action' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( OPENVAULT_CG_FILE ), array( $this, 'action_links' ) );
	}

	/* ---------------------------------------------------------------------- */
	/* Settings                                                                */
	/* ---------------------------------------------------------------------- */

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'mode'  => isset( $s['mode'] ) && 'alert' === $s['mode'] ? 'alert' : 'block',
			'email' => isset( $s['email'] ) ? (string) $s['email'] : (string) get_option( 'admin_email' ),
		);
	}

	public static function enabled() {
		return ! ( defined( 'OPENVAULT_CONTENT_GUARD' ) && ! OPENVAULT_CONTENT_GUARD );
	}

	public static function allowed_until() {
		return (int) get_option( self::ALLOW, 0 );
	}

	/* ---------------------------------------------------------------------- */
	/* Diagnosis (pure functions)                                              */
	/* ---------------------------------------------------------------------- */

	/**
	 * Counts per element what kses removes: only elements whose settings carry code
	 * (the HTML widget, or any setting with <style>, <script> or <svg>).
	 *
	 * @return array{html:array,count:int}
	 */
	public static function scan( $elements, ?array &$acc = null ) {
		if ( null === $acc ) {
			$acc = array( 'html' => array(), 'count' => 0 );
		}
		foreach ( (array) $elements as $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			++$acc['count'];
			$s        = '';
			$settings = isset( $e['settings'] ) && is_array( $e['settings'] ) ? $e['settings'] : array();
			array_walk_recursive(
				$settings,
				function ( $v ) use ( &$s ) {
					if ( is_string( $v ) ) {
						$s .= $v;
					}
				}
			);
			if ( 'html' === ( isset( $e['widgetType'] ) ? $e['widgetType'] : '' ) || preg_match( '#<(style|script|svg)\b#i', $s ) ) {
				$acc['html'][ (string) ( isset( $e['id'] ) ? $e['id'] : '?' ) ] = array(
					'len'    => strlen( $s ),
					'style'  => preg_match_all( '#<style\b#i', $s ),
					'script' => preg_match_all( '#<script\b#i', $s ),
					'svg'    => preg_match_all( '#<svg\b#i', $s ),
					'amp'    => substr_count( $s, '&amp;&amp;' ),
				);
			}
			if ( ! empty( $e['elements'] ) ) {
				self::scan( $e['elements'], $acc );
			}
		}
		return $acc;
	}

	public static function decode( $v ) {
		if ( is_array( $v ) ) {
			return $v;
		}
		$d = json_decode( (string) $v, true );
		return is_array( $d ) ? $d : null;
	}

	/** 'total' (loses every tag of a kind, or gains `&amp;&amp;`), 'partial' (loses some) or ''. */
	public static function loss( array $before, array $after ) {
		if ( $after['amp'] > $before['amp'] ) {
			return 'total';
		}
		$loss = '';
		foreach ( array( 'style', 'script', 'svg' ) as $t ) {
			if ( $after[ $t ] >= $before[ $t ] ) {
				continue;
			}
			if ( 0 === (int) $after[ $t ] ) {
				return 'total';
			}
			$loss = 'partial';
		}
		return $loss;
	}

	/**
	 * Compares the saved data with the new data.
	 *
	 * @return array{kind:string,partial:bool,widgets:array,elements:array}|null
	 */
	public static function diagnose( $old, $new ) {
		if ( null === $old || null === $new ) {
			return null; // Unreadable JSON: not judged.
		}
		$o       = self::scan( $old );
		$n       = self::scan( $new );
		$total   = array();
		$partial = array();
		foreach ( $n['html'] as $id => $a ) {
			$b = isset( $o['html'][ $id ] ) ? $o['html'][ $id ] : null;
			// An emptied widget counts too: Elementor 4.4 saves the HTML widget as "" when the user lacks unfiltered_html.
			if ( ! $b ) {
				continue;
			}
			$loss = self::loss( $b, $a );
			if ( 'total' === $loss ) {
				$total[] = array( 'id' => (string) $id, 'before' => $b, 'after' => $a );
			} elseif ( 'partial' === $loss ) {
				$partial[] = array( 'id' => (string) $id, 'before' => $b, 'after' => $a );
			}
		}
		$elements = array( $o['count'], $n['count'] );
		if ( $total ) {
			return array( 'kind' => 'html_stripped', 'partial' => false, 'widgets' => array_slice( $total, 0, 20 ), 'elements' => $elements );
		}
		// Checked before the partial loss, which is saved: it must not hide a page being emptied.
		if ( $o['count'] >= 10 && $n['count'] < $o['count'] * 0.4 ) {
			return array( 'kind' => 'big_drop', 'partial' => false, 'widgets' => array_slice( $partial, 0, 20 ), 'elements' => $elements );
		}
		if ( $partial ) {
			return array( 'kind' => 'html_stripped', 'partial' => true, 'widgets' => array_slice( $partial, 0, 20 ), 'elements' => $elements );
		}
		return null;
	}

	/* ---------------------------------------------------------------------- */
	/* The guard                                                               */
	/* ---------------------------------------------------------------------- */

	/** Filter of update_post_metadata / add_post_metadata: every write of _elementor_data, whatever the route. */
	public function on_meta( $check, $post_id, $meta_key, $meta_value ) {
		if ( self::META !== $meta_key || null !== $check || $this->restoring || ! self::enabled() ) {
			return $check;
		}
		$block = false;
		$diag  = null;
		try {
			if ( 'revision' === get_post_type( $post_id ) ) {
				return $check;
			}
			$old_raw = get_post_meta( $post_id, self::META, true );
			if ( '' === $old_raw || null === $old_raw ) {
				return $check;
			}
			$diag = self::diagnose( self::decode( $old_raw ), self::decode( $meta_value ) /* update_metadata() already unslashed it */ );
			if ( ! $diag ) {
				return $check;
			}
			$key  = md5( $post_id . '|' . ( is_string( $meta_value ) ? $meta_value : wp_json_encode( $meta_value ) ) );
			$seen = isset( $this->seen[ $key ] );
			$this->seen[ $key ] = true;
			$allowed = self::allowed_until() > time();
			$block   = 'html_stripped' === $diag['kind'] && ! $diag['partial'] && 'block' === self::settings()['mode'] && ! $allowed;

			if ( ! $block ) {
				// It will be saved: keep the previous version to restore it by hand.
				update_post_meta( $post_id, self::PREV, wp_slash( wp_json_encode( array( 'time' => time(), 'data' => $old_raw ) ) ) );
			}
			if ( ! $seen ) {
				$this->record(
					array(
						'time'     => time(),
						'kind'     => $diag['kind'],
						'partial'  => $diag['partial'],
						'blocked'  => $block,
						'allowed'  => $allowed,
						'post_id'  => (int) $post_id,
						'title'    => wp_strip_all_tags( (string) get_the_title( $post_id ) ),
						'widgets'  => wp_list_pluck( $diag['widgets'], 'id' ),
						'elements' => $diag['elements'],
						'who'      => self::who(),
					)
				);
			}
		} catch ( Throwable $e ) {
			// A failure of the guard itself must never stop a save.
			error_log( '[openvault-content-guard] ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $check;
		}
		if ( $block ) {
			throw new OpenVault_Content_Guard_Blocked( self::block_message( get_the_title( $post_id ), $diag['widgets'], current_user_can( 'unfiltered_html' ) ) );
		}
		return $check;
	}

	/** The error the editor shows: what changes in each widget and whether it is a permission issue. */
	public static function block_message( $title, array $widgets, $unfiltered ) {
		$parts = array();
		foreach ( array_slice( $widgets, 0, 3 ) as $w ) {
			$d = array();
			foreach ( array( 'style', 'script', 'svg' ) as $t ) {
				if ( $w['after'][ $t ] < $w['before'][ $t ] ) {
					/* translators: 1: HTML tag, 2: count before, 3: count after */
					$d[] = sprintf( __( '<%1$s> from %2$d to %3$d', 'openvault-content-guard-for-elementor' ), $t, $w['before'][ $t ], $w['after'][ $t ] );
				}
			}
			if ( $w['after']['amp'] > $w['before']['amp'] ) {
				$d[] = __( '&& turned into &amp;&amp;', 'openvault-content-guard-for-elementor' );
			}
			$parts[] = $w['id'] . ' (' . implode( ', ', $d ) . ')';
		}
		if ( count( $widgets ) > 3 ) {
			/* translators: %d: number of other widgets */
			$parts[] = sprintf( __( 'and %d more', 'openvault-content-guard-for-elementor' ), count( $widgets ) - 3 );
		}
		return sprintf(
			/* translators: 1: page title, 2: list of widgets and changes */
			__( 'Content Guard: the save of "%1$s" was blocked because it would strip code from HTML widgets: %2$s.', 'openvault-content-guard-for-elementor' ),
			$title,
			implode( '; ', $parts )
		) . ' ' . ( $unfiltered
			? __( 'Your user can save unfiltered HTML, so the code is being removed by something else. If you meant to remove it, allow it for 15 minutes in Tools > Content Guard.', 'openvault-content-guard-for-elementor' )
			: __( 'Your user cannot save unfiltered HTML (unfiltered_html), so Elementor removes the code from HTML widgets when you save and the page would lose it. Ask an administrator to make this change.', 'openvault-content-guard-for-elementor' ) )
			. ' ' . __( 'Nothing was saved.', 'openvault-content-guard-for-elementor' );
	}

	/** Who and through which route. */
	public static function who() {
		$u = wp_get_current_user();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$via = 'wp-cli';
		} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$via = 'rest';
		} elseif ( wp_doing_ajax() ) {
			$via = 'ajax';
		} elseif ( wp_doing_cron() ) {
			$via = 'cron';
		} else {
			$via = 'web';
		}
		return array(
			'user'            => $u->ID ? $u->user_login : '',
			'unfiltered_html' => (bool) current_user_can( 'unfiltered_html' ),
			'via'             => $via,
		);
	}

	private function record( array $event ) {
		$log   = get_option( self::LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = $event;
		update_option( self::LOG, array_slice( $log, -30 ), false );

		$this->pending[] = $event;
		if ( ! has_action( 'shutdown', array( $this, 'send_email' ) ) ) {
			add_action( 'shutdown', array( $this, 'send_email' ) ); // Also runs after the blocking exception.
		}
	}

	/** One email per request with everything that happened. */
	public function send_email() {
		$to = array_filter( array_map( 'trim', explode( ',', self::settings()['email'] ) ), 'is_email' );
		if ( ! $to || ! $this->pending ) {
			return;
		}
		$lines = array();
		foreach ( $this->pending as $e ) {
			$lines[] = self::describe( $e );
			$lines[] = get_permalink( $e['post_id'] );
			$lines[] = '';
		}
		$lines[] = admin_url( 'tools.php?page=' . self::SLUG );
		wp_mail(
			$to,
			/* translators: %s: site name */
			sprintf( __( '[%s] Content Guard: an Elementor save needs a look', 'openvault-content-guard-for-elementor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			implode( "\n", $lines )
		);
		$this->pending = array();
	}

	public static function describe( array $e ) {
		$who = $e['who']['user'] ? $e['who']['user'] : __( 'unknown user', 'openvault-content-guard-for-elementor' );
		if ( 'big_drop' === $e['kind'] ) {
			/* translators: 1: page title, 2: elements before, 3: elements after, 4: user, 5: route */
			$text = __( '"%1$s" went from %2$d to %3$d elements in one save (%4$s, via %5$s). It was saved; the previous version can be restored.', 'openvault-content-guard-for-elementor' );
		} elseif ( $e['blocked'] ) {
			/* translators: 1: page title, 2: elements before, 3: elements after, 4: user, 5: route */
			$text = __( 'Blocked a save of "%1$s" that stripped the code of HTML widgets (%4$s, via %5$s).', 'openvault-content-guard-for-elementor' );
		} else {
			/* translators: 1: page title, 2: elements before, 3: elements after, 4: user, 5: route */
			$text = __( '"%1$s" lost code in HTML widgets (%4$s, via %5$s). It was saved; the previous version can be restored.', 'openvault-content-guard-for-elementor' );
		}
		return sprintf( $text, $e['title'], $e['elements'][0], $e['elements'][1], $who, $e['who']['via'] );
	}

	/* ---------------------------------------------------------------------- */
	/* Restore                                                                 */
	/* ---------------------------------------------------------------------- */

	public static function previous( $post_id ) {
		$p = json_decode( (string) get_post_meta( $post_id, self::PREV, true ), true );
		return is_array( $p ) && isset( $p['data'] ) ? $p : null;
	}

	private function restore( $post_id ) {
		$prev = self::previous( $post_id );
		if ( ! $prev ) {
			return false;
		}
		$this->restoring = true;
		update_post_meta( $post_id, self::META, wp_slash( $prev['data'] ) );
		$this->restoring = false;
		delete_post_meta( $post_id, self::PREV );
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		clean_post_cache( $post_id );
		return true;
	}

	/* ---------------------------------------------------------------------- */
	/* Admin screen (Tools > Content Guard)                                    */
	/* ---------------------------------------------------------------------- */

	public function menu() {
		add_management_page( __( 'Content Guard', 'openvault-content-guard-for-elementor' ), __( 'Content Guard', 'openvault-content-guard-for-elementor' ), 'manage_options', self::SLUG, array( $this, 'page' ) );
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'openvault-content-guard-for-elementor' ) . '</a>' );
		return $links;
	}

	private static function action_url( $do, $extra = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'openvault_cg', 'do' => $do ), $extra ), admin_url( 'admin-post.php' ) ), 'openvault_cg_' . $do );
	}

	public function handle_action() {
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		check_admin_referer( 'openvault_cg_' . $do );
		$back = admin_url( 'tools.php?page=' . self::SLUG );

		if ( 'restore' === $do ) {
			$post_id = isset( $_REQUEST['post'] ) ? absint( $_REQUEST['post'] ) : 0;
			if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
				wp_die( esc_html__( 'You cannot edit this page.', 'openvault-content-guard-for-elementor' ), 403 );
			}
			$ok = $this->restore( $post_id );
			wp_safe_redirect( add_query_arg( 'cg_msg', $ok ? 'restored' : 'noprev', $back ) );
			exit;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'openvault-content-guard-for-elementor' ), 403 );
		}
		if ( 'save' === $do ) {
			$email = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : '';
			$email = implode( ', ', array_filter( array_map( 'trim', explode( ',', $email ) ), 'is_email' ) );
			update_option(
				self::OPTION,
				array(
					'mode'  => isset( $_POST['mode'] ) && 'alert' === $_POST['mode'] ? 'alert' : 'block',
					'email' => $email,
				),
				false
			);
		} elseif ( 'allow' === $do ) {
			update_option( self::ALLOW, time() + 15 * MINUTE_IN_SECONDS, false );
		} elseif ( 'disallow' === $do ) {
			delete_option( self::ALLOW );
		} elseif ( 'clear' === $do ) {
			delete_option( self::LOG );
		}
		wp_safe_redirect( add_query_arg( 'cg_msg', 'saved', $back ) );
		exit;
	}

	/** Notice on the dashboard while the guard is paused, and after the last incident. */
	public function notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$until = self::allowed_until();
		if ( $until > time() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: %d: minutes left */
					__( 'Content Guard is not blocking saves for %d more minutes.', 'openvault-content-guard-for-elementor' ),
					(int) ceil( ( $until - time() ) / 60 )
				)
			) . ' <a href="' . esc_url( self::action_url( 'disallow' ) ) . '">' . esc_html__( 'Block again now', 'openvault-content-guard-for-elementor' ) . '</a></p></div>';
		}
	}

	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s   = self::settings();
		$log = array_reverse( (array) get_option( self::LOG, array() ) );
		$msg = isset( $_GET['cg_msg'] ) ? sanitize_key( wp_unslash( $_GET['cg_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = array(
			'saved'    => __( 'Saved.', 'openvault-content-guard-for-elementor' ),
			'restored' => __( 'The previous version was restored and the Elementor CSS regenerated.', 'openvault-content-guard-for-elementor' ),
			'noprev'   => __( 'There is no previous version to restore for that page.', 'openvault-content-guard-for-elementor' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Content Guard for Elementor', 'openvault-content-guard-for-elementor' ); ?></h1>
			<?php if ( isset( $msgs[ $msg ] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msgs[ $msg ] ); ?></p></div>
			<?php endif; ?>
			<p style="max-width:48rem"><?php esc_html_e( 'Every time Elementor data is written (editor, REST API, WP-CLI, AI tools or other plugins), the guard compares it with what was saved before. A save that strips the code out of HTML widgets is blocked; a save that loses part of that code, or most of the page, goes through but keeps the previous version so you can restore it here.', 'openvault-content-guard-for-elementor' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="openvault_cg">
				<input type="hidden" name="do" value="save">
				<?php wp_nonce_field( 'openvault_cg_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'When code would be stripped', 'openvault-content-guard-for-elementor' ); ?></th>
						<td>
							<label><input type="radio" name="mode" value="block" <?php checked( 'block', $s['mode'] ); ?>> <?php esc_html_e( 'Block the save and email (recommended)', 'openvault-content-guard-for-elementor' ); ?></label><br>
							<label><input type="radio" name="mode" value="alert" <?php checked( 'alert', $s['mode'] ); ?>> <?php esc_html_e( 'Save it, keep the previous version and email', 'openvault-content-guard-for-elementor' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cg-email"><?php esc_html_e( 'Email alerts to', 'openvault-content-guard-for-elementor' ); ?></label></th>
						<td>
							<input type="text" id="cg-email" name="email" class="regular-text" value="<?php echo esc_attr( $s['email'] ); ?>">
							<p class="description"><?php esc_html_e( 'Separate several addresses with commas. Leave it empty for no email.', 'openvault-content-guard-for-elementor' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Removing code on purpose', 'openvault-content-guard-for-elementor' ); ?></h2>
			<p><?php esc_html_e( 'If you really want to remove scripts, styles or SVGs from an HTML widget, stop blocking for 15 minutes and save again.', 'openvault-content-guard-for-elementor' ); ?></p>
			<p>
				<?php if ( self::allowed_until() > time() ) : ?>
					<a class="button" href="<?php echo esc_url( self::action_url( 'disallow' ) ); ?>"><?php esc_html_e( 'Block again now', 'openvault-content-guard-for-elementor' ); ?></a>
				<?php else : ?>
					<a class="button" href="<?php echo esc_url( self::action_url( 'allow' ) ); ?>"><?php esc_html_e( 'Allow for 15 minutes', 'openvault-content-guard-for-elementor' ); ?></a>
				<?php endif; ?>
			</p>

			<h2><?php esc_html_e( 'Recent incidents', 'openvault-content-guard-for-elementor' ); ?></h2>
			<?php if ( ! $log ) : ?>
				<p><?php esc_html_e( 'None so far.', 'openvault-content-guard-for-elementor' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'When', 'openvault-content-guard-for-elementor' ); ?></th>
						<th><?php esc_html_e( 'What happened', 'openvault-content-guard-for-elementor' ); ?></th>
						<th></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $log as $e ) : ?>
						<tr>
							<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' H:i', (int) $e['time'] ) ); ?></td>
							<td><?php echo esc_html( self::describe( $e ) ); ?></td>
							<td>
								<?php if ( ! $e['blocked'] && self::previous( $e['post_id'] ) && current_user_can( 'edit_post', $e['post_id'] ) ) : ?>
									<a class="button" href="<?php echo esc_url( self::action_url( 'restore', array( 'post' => (int) $e['post_id'] ) ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Replace the current content of this page with the version before the incident?', 'openvault-content-guard-for-elementor' ) ); ?>');"><?php esc_html_e( 'Restore previous version', 'openvault-content-guard-for-elementor' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><a href="<?php echo esc_url( self::action_url( 'clear' ) ); ?>"><?php esc_html_e( 'Clear the list', 'openvault-content-guard-for-elementor' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}
}

add_action( 'plugins_loaded', array( 'OpenVault_Content_Guard', 'instance' ) );

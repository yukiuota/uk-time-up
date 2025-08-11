<?php
/**
 * Plugin Name:       UK Time Up (自動非公開切替)
 * Plugin URI:        https://github.com/yukiuota/uk-time-up
 * Description:       投稿・固定ページ・カスタム投稿の記事を指定の時間で自動的に非公開（下書き）に戻すWordPressプラグインです。
 * Version:           1.0.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Yuki Uota
 * Author URI:        https://github.com/yukiuota
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       uk-time-up
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 対象投稿タイプ一覧を取得。
 * public + show_ui で attachment を除外。
 * フィルタ 'uk_time_up_post_types' で変更可能。
 * @return string[]
 */
function uk_time_up_get_post_types() : array {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	$types = get_post_types( [ 'public' => true, 'show_ui' => true ], 'names' );
	unset( $types['attachment'] );
	$cache = apply_filters( 'uk_time_up_post_types', array_values( $types ) );
	return $cache;
}

class UK_Time_Up_Plugin {
	const META_ENABLED   = '_uk_time_up_enabled';
	const META_TIMESTAMP = '_uk_time_up_timestamp'; // 保存は GMT (int)
	const CRON_HOOK      = 'uk_time_up_unpublish_post';

	public function __construct() {
		add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		add_action( 'save_post', [ $this, 'save_post' ], 10, 2 );
		add_action( self::CRON_HOOK, [ $this, 'do_unpublish' ], 10, 1 );
		add_action( 'before_delete_post', [ $this, 'unschedule_for_post' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
	}

	/**
	 * 管理画面用スクリプト読み込み
	 */
	public function enqueue_admin_assets( $hook ) {
		// post.php (編集) / post-new.php (新規) のみ
		if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && ! in_array( $screen->post_type, uk_time_up_get_post_types(), true ) ) {
			return;
		}
		$handle = 'uk-time-up-admin';
		$src    = plugins_url( 'assets/js/admin-time-validation.js', __FILE__ );
		$ver    = '1.0.0';
		wp_enqueue_script( $handle, $src, [ 'jquery' ], $ver, true );
		$now_gmt = time();
		$tz      = $this->get_wp_timezone();
		$now_dt  = new DateTime( 'now', $tz );
		wp_localize_script( $handle, 'UKTimeUpAdmin', [
			'nowISO'        => $now_dt->format( 'Y-m-d\\TH:i' ),
			'warningPast'   => __( '過去の日時が選択されています。このままでは保存時に無効化されます。', 'uk-time-up' ),
			'warnClass'     => 'uk-time-up-warning',
			'labelInvalid'  => __( '※ 過去日時', 'uk-time-up' ),
		] );
		$style = '.uk-time-up-warning{border:1px solid #d63638!important;box-shadow:0 0 0 1px #d63638} .uk-time-up-msg{margin-top:4px;font-size:11px;color:#d63638;line-height:1.3;}';
		wp_add_inline_style( 'common', $style ); // WP既存ハンドル(common)にインライン
	}

	public function add_meta_box() {
		$post_types = uk_time_up_get_post_types();
		foreach ( $post_types as $pt ) {
			add_meta_box(
				'uk_time_up_box',
				__( '自動非公開設定', 'uk-time-up' ),
				[ $this, 'render_meta_box' ],
				$pt,
				'side',
				'default'
			);
		}
	}

	private function get_wp_timezone() : DateTimeZone {
		// WordPress 5.3+ で wp_timezone() 利用可能
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}
		$tz_string = get_option( 'timezone_string' );
		if ( $tz_string ) {
			return new DateTimeZone( $tz_string );
		}
		return new DateTimeZone( 'UTC' );
	}

	public function render_meta_box( $post ) {
		$enabled   = get_post_meta( $post->ID, self::META_ENABLED, true ) === '1';
		$timestamp = (int) get_post_meta( $post->ID, self::META_TIMESTAMP, true );
		$local_dt  = '';
		if ( $timestamp ) {
			$dt = new DateTime( '@' . $timestamp );
			$dt->setTimezone( $this->get_wp_timezone() );
			$local_dt = $dt->format( 'Y-m-d\TH:i' );
		}
		wp_nonce_field( 'uk_time_up_nonce_action', 'uk_time_up_nonce' );
		?>
<p>
    <label><input type="checkbox" name="uk_time_up_enabled" value="1" <?php checked( $enabled ); ?> /> <?php _e( '指定日時で自動的に非公開(下書き)にする', 'uk-time-up' ); ?></label>
</p>
<p>
    <input type="datetime-local" name="uk_time_up_datetime" value="<?php echo esc_attr( $local_dt ); ?>" class="widefat" />
</p>
<?php if ( $timestamp ) : ?>
<p style="font-size:11px;color:#555;">現在設定: <?php echo esc_html( $local_dt ); ?> (<?php echo esc_html( get_option( 'timezone_string' ) ?: 'UTC' ); ?>)</p>
<?php endif; ?>
<p style="font-size:11px;color:#555;">公開後でも未来日時なら有効です。過去日時は保存後に無効化されます。</p>
<?php
	}

	public function save_post( $post_id, $post ) {
		// 自動保存や権限チェック
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
		if ( wp_is_post_revision( $post_id ) ) return;
		if ( ! isset( $_POST['uk_time_up_nonce'] ) || ! wp_verify_nonce( $_POST['uk_time_up_nonce'], 'uk_time_up_nonce_action' ) ) return;
		if ( ! current_user_can( 'edit_post', $post_id ) ) return;
		// 対象外の投稿タイプは処理しない (不要メタ混入防止)
		if ( ! in_array( $post->post_type, uk_time_up_get_post_types(), true ) ) return;

		$enabled = isset( $_POST['uk_time_up_enabled'] ) ? '1' : '0';
		$raw_dt  = isset( $_POST['uk_time_up_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['uk_time_up_datetime'] ) ) : '';

		// 既存スケジュール解除
		$this->unschedule_for_post( $post_id );

		if ( $enabled === '1' && $raw_dt !== '' ) {
			// フォーマット厳格チェック (HTML datetime-local 形式: YYYY-MM-DDTHH:MM)
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $raw_dt ) ) {
				// 想定外文字列は無効化扱い
				delete_post_meta( $post_id, self::META_ENABLED );
				delete_post_meta( $post_id, self::META_TIMESTAMP );
				return;
			}
			$dt = DateTime::createFromFormat( 'Y-m-d\TH:i', $raw_dt, $this->get_wp_timezone() );
			if ( $dt ) {
				$gmt_ts = $dt->getTimestamp();
				if ( $gmt_ts > time() ) {
					update_post_meta( $post_id, self::META_ENABLED, '1' );
					update_post_meta( $post_id, self::META_TIMESTAMP, $gmt_ts );
					// スケジュール登録 (gmtベース)
					wp_schedule_single_event( $gmt_ts, self::CRON_HOOK, [ $post_id ] );
				} else {
					// 過去 -> 無効化
					delete_post_meta( $post_id, self::META_ENABLED );
					delete_post_meta( $post_id, self::META_TIMESTAMP );
				}
			}
		} else {
			delete_post_meta( $post_id, self::META_ENABLED );
			delete_post_meta( $post_id, self::META_TIMESTAMP );
		}
	}

	public function unschedule_for_post( $post_id ) {
		$next = wp_next_scheduled( self::CRON_HOOK, [ $post_id ] );
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON_HOOK, [ $post_id ] );
		}
	}

	public function do_unpublish( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) return;
		$enabled   = get_post_meta( $post_id, self::META_ENABLED, true ) === '1';
		$timestamp = (int) get_post_meta( $post_id, self::META_TIMESTAMP, true );
		if ( ! $enabled ) return;
		if ( $timestamp && $timestamp <= time() ) {
			// ステータスを draft に変更
			$update = [
				'ID'          => $post_id,
				'post_status' => 'draft',
			];
			remove_action( 'save_post', [ $this, 'save_post' ], 10 ); // ループ防止
			wp_update_post( $update );
			add_action( 'save_post', [ $this, 'save_post' ], 10, 2 );
			delete_post_meta( $post_id, self::META_ENABLED );
			delete_post_meta( $post_id, self::META_TIMESTAMP );
		}
	}
}

new UK_Time_Up_Plugin();

// 翻訳ファイル読み込み
add_action( 'plugins_loaded', function() {
	load_plugin_textdomain( 'uk-time-up', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

// 有効化時: 既存メタを持つ投稿の再スケジュール (必要なら)
register_activation_hook( __FILE__, function() {
	// 大量投稿サイトでの負荷軽減: ID のみに限定
	$args = [
		'post_type'      => uk_time_up_get_post_types(),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => UK_Time_Up_Plugin::META_ENABLED,
		'meta_value'     => '1',
		'post_status'    => 'any',
		'no_found_rows'  => true,
	];
	$ids = get_posts( $args );
	foreach ( $ids as $post_id ) {
		$ts = (int) get_post_meta( $post_id, UK_Time_Up_Plugin::META_TIMESTAMP, true );
		if ( $ts > time() ) {
			if ( ! wp_next_scheduled( UK_Time_Up_Plugin::CRON_HOOK, [ $post_id ] ) ) {
				wp_schedule_single_event( $ts, UK_Time_Up_Plugin::CRON_HOOK, [ $post_id ] );
			}
		} else {
			delete_post_meta( $post_id, UK_Time_Up_Plugin::META_ENABLED );
			delete_post_meta( $post_id, UK_Time_Up_Plugin::META_TIMESTAMP );
		}
	}
} );

// 非アクティブ化: 未実行イベント解除
register_deactivation_hook( __FILE__, function() {
	$args = [
		'post_type'      => uk_time_up_get_post_types(),
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => UK_Time_Up_Plugin::META_ENABLED,
		'meta_value'     => '1',
		'post_status'    => 'any',
		'no_found_rows'  => true,
	];
	$ids = get_posts( $args );
	foreach ( $ids as $post_id ) {
		$next = wp_next_scheduled( UK_Time_Up_Plugin::CRON_HOOK, [ $post_id ] );
		if ( $next ) {
			wp_unschedule_event( $next, UK_Time_Up_Plugin::CRON_HOOK, [ $post_id ] );
		}
	}
} );

// アンインストール: メタ削除 (手動でデータを残したい場合は削除)
register_uninstall_hook( __FILE__, 'uk_time_up_uninstall' );
function uk_time_up_uninstall() {
	$args = [
		'post_type'      => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => UK_Time_Up_Plugin::META_ENABLED,
		'post_status'    => 'any',
		'no_found_rows'  => true,
	];
	$ids = get_posts( $args );
	foreach ( $ids as $post_id ) {
		delete_post_meta( $post_id, UK_Time_Up_Plugin::META_ENABLED );
		delete_post_meta( $post_id, UK_Time_Up_Plugin::META_TIMESTAMP );
		$next = wp_next_scheduled( UK_Time_Up_Plugin::CRON_HOOK, [ $post_id ] );
		if ( $next ) {
			wp_unschedule_event( $next, UK_Time_Up_Plugin::CRON_HOOK, [ $post_id ] );
		}
	}
}

// 非推奨関数使用時の静的解析回避 (WP CLI など)
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	// 追加の CLI コマンドなどをここに (将来拡張)
}
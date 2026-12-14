<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Tables, options and storage directory lifecycle. */
class Schema {
	const DB_VERSION = 2; // 2: backups.env_id

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'sitecourier_' . $name;
	}

	public static function activate() {
		if ( is_multisite() ) {
			deactivate_plugins( plugin_basename( SITECOURIER_FILE ) );
			wp_die( esc_html__( 'SiteCourier does not support multisite yet.', 'sitecourier' ) );
		}
		self::install();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'sitecourier_tick' );
		wp_clear_scheduled_hook( 'sitecourier_daily' );
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( 'sitecourier_db_version' ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * This plugin was called SiteFerry before 0.2. Carry its tables and options over once, so connections
	 * (and their encrypted secrets), jobs, backups and the storage folder survive the rename. Only data with
	 * our own table layout is touched, never a different plugin that happens to use the old name.
	 */
	private static function adopt_old_name() {
		global $wpdb;
		$old = $wpdb->prefix . 'siteferry_';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $old . 'jobs', 'job_key' ) ) ) {
			return;
		}
		$ren = array();
		foreach ( array( 'environments', 'jobs', 'log', 'backups', 'profiles', 'nonces' ) as $t ) {
			if ( Db::table_exists( $old . $t ) && ! Db::table_exists( self::table( $t ) ) ) {
				$ren[] = Db::q( $old . $t ) . ' TO ' . Db::q( self::table( $t ) );
			}
		}
		if ( $ren ) {
			$wpdb->query( 'RENAME TABLE ' . implode( ', ', $ren ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- fixed identifiers.
		}
		$wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$wpdb->options} SET option_name = CONCAT('sitecourier_', SUBSTRING(option_name, 11)) WHERE option_name LIKE %s", $wpdb->esc_like( 'siteferry_' ) . '%' ) );
		wp_cache_flush();
		wp_clear_scheduled_hook( 'siteferry_tick' );
		wp_clear_scheduled_hook( 'siteferry_daily' );
	}

	public static function install() {
		global $wpdb;
		if ( false === get_option( 'sitecourier_db_version' ) ) {
			self::adopt_old_name(); // Before dbDelta, so the old tables are renamed instead of new empty ones being created.
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			array(
				'CREATE TABLE ' . self::table( 'environments' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  env_uuid char(36) NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  url varchar(255) NOT NULL DEFAULT '',
  env_type varchar(20) NOT NULL DEFAULT 'custom',
  client varchar(190) NOT NULL DEFAULT '',
  project varchar(190) NOT NULL DEFAULT '',
  direction varchar(10) NOT NULL,
  secret_enc text NOT NULL,
  scopes varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'pending',
  info longtext NULL,
  notes text NULL,
  request_ip varchar(45) NOT NULL DEFAULT '',
  last_seen datetime NULL,
  last_migration datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY env_dir (env_uuid,direction)
) $c;",
				'CREATE TABLE ' . self::table( 'jobs' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_key char(6) NOT NULL,
  type varchar(20) NOT NULL,
  status varchar(20) NOT NULL,
  stage varchar(30) NOT NULL DEFAULT '',
  env_id bigint(20) unsigned NULL,
  profile_id bigint(20) unsigned NULL,
  dry_run tinyint(1) NOT NULL DEFAULT 0,
  params longtext NOT NULL,
  state longtext NULL,
  progress longtext NULL,
  report longtext NULL,
  error text NULL,
  lock_token char(32) NULL,
  locked_until int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $c;",
				'CREATE TABLE ' . self::table( 'log' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_id bigint(20) unsigned NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  level varchar(10) NOT NULL,
  event varchar(60) NOT NULL,
  message text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY job_id (job_id)
) $c;",
				'CREATE TABLE ' . self::table( 'backups' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  job_key char(6) NOT NULL,
  kind varchar(20) NOT NULL,
  label varchar(190) NOT NULL DEFAULT '',
  tables longtext NULL,
  files longtext NULL,
  verified tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'available',
  env_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY job_key (job_key)
) $c;",
				'CREATE TABLE ' . self::table( 'profiles' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  env_id bigint(20) unsigned NULL,
  params longtext NOT NULL,
  schedule varchar(20) NOT NULL DEFAULT '',
  last_run datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) $c;",
				'CREATE TABLE ' . self::table( 'nonces' ) . " (
  key_id char(36) NOT NULL,
  nonce char(32) NOT NULL,
  expires int(10) unsigned NOT NULL,
  PRIMARY KEY  (key_id,nonce),
  KEY expires (expires)
) $c;",
			)
		);
		if ( ! get_option( 'sitecourier_env_id' ) ) {
			add_option( 'sitecourier_env_id', wp_generate_uuid4(), '', false );
		}
		if ( ! get_option( 'sitecourier_site_key' ) ) {
			add_option( 'sitecourier_site_key', Security::token( 32 ), '', false );
		}
		Storage::ensure();
		update_option( 'sitecourier_db_version', self::DB_VERSION, false );
	}

	/** Called from uninstall.php: removes every table, option, backup table and stored file. */
	public static function uninstall() {
		global $wpdb;
		// Only this site's job keys: another install sharing the database keeps its own sf* tables.
		$keys = array_merge(
			(array) $wpdb->get_col( 'SELECT job_key FROM `' . self::table( 'backups' ) . '`' ), // phpcs:ignore WordPress.DB.PreparedSQL
			(array) $wpdb->get_col( 'SELECT job_key FROM `' . self::table( 'jobs' ) . '`' ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
		foreach ( array_unique( $keys ) as $key ) {
			if ( preg_match( '/^[a-z0-9]{6}$/', $key ) ) {
				Db::drop_key_tables( $key, 'tbo' );
			}
		}
		foreach ( array( 'environments', 'jobs', 'log', 'backups', 'profiles', 'nonces' ) as $t ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . self::table( $t ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		Storage::remove_all();
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'sitecourier\\_%' OR option_name LIKE '\\_transient%sitecourier%'" );
	}
}

<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Tables, options and storage directory lifecycle. */
class Schema {
	const DB_VERSION = 3; // 2: backups.env_id; 3: jobs.plan

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'sitecourier_' . $name;
	}

	public static function activate() {
		if ( Plugin::requirements()['hard'] ) {
			return; // Plugin::requirement_notice() explains why. Create nothing.
		}
		self::install();
		self::schedule();
	}

	/** Make sure both cron events exist. */
	public static function schedule() {
		if ( ! wp_next_scheduled( 'sitecourier_tick' ) ) {
			wp_schedule_event( time() + 60, 'sitecourier_minute', 'sitecourier_tick' );
		}
		if ( ! wp_next_scheduled( 'sitecourier_daily' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'sitecourier_daily' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'sitecourier_tick' );
		wp_clear_scheduled_hook( 'sitecourier_daily' );
	}

	public static function maybe_upgrade() {
		if ( (int) get_option( 'sitecourier_db_version' ) < self::DB_VERSION ) {
			self::install();
		} elseif ( ! isset( wp_load_alloptions()['sitecourier_db_version'] ) ) {
			// P-10, once: installs before 0.4.0 stored it with autoload off, which cost a query on every request.
			delete_option( 'sitecourier_db_version' );
			add_option( 'sitecourier_db_version', self::DB_VERSION, '', 'yes' );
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
		$has = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $old . 'jobs', 'job_key' ) );
		// Resumable: a crash after the table RENAME but before the option rename must still carry the site key over,
		// or the connection secrets it encrypts would be unreadable.
		$half = ! $has && false !== get_option( 'siteferry_site_key' ) && false === get_option( 'sitecourier_site_key' ) && Db::table_exists( self::table( 'jobs' ) );
		if ( ! $has && ! $half ) {
			return;
		}
		$ids = array(); // Old name, new name, old name, new name...
		foreach ( array( 'environments', 'jobs', 'log', 'backups', 'profiles', 'nonces' ) as $t ) {
			if ( Db::table_exists( $old . $t ) && ! Db::table_exists( self::table( $t ) ) ) {
				array_push( $ids, $old . $t, self::table( $t ) );
			}
		}
		if ( $ids ) {
			Db::rename( $ids );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE IGNORE %i SET option_name = CONCAT('sitecourier_', SUBSTRING(option_name, 11)) WHERE option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'siteferry_' ) . '%' ) );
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
  plan longtext NULL,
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
		try {
			Storage::ensure();
		} catch ( \Throwable $e ) {
			Log::add( 'warning', 'install', 'Storage folder could not be created: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) ); // Plugin::requirement_notice() tells the admin.
		}
		update_option( 'sitecourier_db_version', self::DB_VERSION, true ); // Autoloaded: read on every request by maybe_upgrade().
	}

	/** Called from uninstall.php: removes this plugin's tables, options, transients, cron events and stored files, nothing else. */
	public static function uninstall() {
		global $wpdb;
		wp_clear_scheduled_hook( 'sitecourier_tick' );
		wp_clear_scheduled_hook( 'sitecourier_daily' );
		// Only this site's job keys: another install sharing the database keeps its own sf* tables.
		$keys = array_merge(
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT job_key FROM %i', self::table( 'backups' ) ) ),
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT job_key FROM %i', self::table( 'jobs' ) ) )
		);
		foreach ( array_unique( $keys ) as $key ) {
			if ( preg_match( '/^[a-z0-9]{6}$/', $key ) ) {
				Db::drop_key_tables( $key, 'tbo' );
			}
		}
		foreach ( array( 'environments', 'jobs', 'log', 'backups', 'profiles', 'nonces' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $t ) ) );
		}
		Storage::remove_all(); // Before the options go: the folder name is stored in one.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'sitecourier_' ) . '%',
				$wpdb->esc_like( '_transient_sitecourier_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_sitecourier_' ) . '%',
				$wpdb->esc_like( '_site_transient_sitecourier_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_sitecourier_' ) . '%'
			)
		);
		wp_cache_flush();
	}
}

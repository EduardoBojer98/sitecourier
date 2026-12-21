<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Content sync for posts, pages and custom post types (ADR-013). Unlike a migration it never replaces tables:
 * posts are matched by "slug|post_type", compared against the baseline of the previous sync, and only the
 * items the administrator picks are created, updated or trashed. Unsupported: comments, users, WooCommerce
 * orders, and post/attachment IDs stored in custom fields (except the featured image, remapped by file).
 */
class Sync {
	const DENY_TYPES = array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'shop_order', 'shop_order_refund', 'shop_coupon', 'shop_subscription', 'scheduled-action' );
	const INDEX_CAP  = 5000; // Posts per type list; a list this long may be cut, so nothing is inferred from what it lacks.
	const SKIP_META  = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_thumbnail_id', '_encloseme', '_pingme' );

	private static function types( $types ) {
		$types = array_values( array_diff( array_filter( (array) $types, 'is_string' ), self::DENY_TYPES ) );
		return array_values( array_filter( $types, 'post_type_exists' ) ) ?: array();
	}

	private static function key( $p ) {
		return $p->post_name . '|' . $p->post_type;
	}

	/** Hash of what we sync, with this site's address neutralised so both sides are comparable. */
	private static function hash( \WP_Post $p ) {
		$home = home_url();
		$data = array( $p->post_title, $p->post_content, $p->post_excerpt, $p->post_status, $p->menu_order, self::meta( $p->ID ) );
		return md5( str_replace( array( $home, str_replace( '/', '\\/', $home ) ), '{home}', wp_json_encode( $data ) ) );
	}

	private static function meta( $id ) {
		$out = array();
		foreach ( get_post_meta( $id ) as $k => $vals ) {
			if ( ! in_array( $k, self::SKIP_META, true ) ) {
				$out[ $k ] = $vals; // Raw (possibly serialized) strings; never unserialized here.
			}
		}
		ksort( $out );
		return $out;
	}

	private static function find( $key ) {
		list( $name, $type ) = array_pad( explode( '|', (string) $key, 2 ), 2, '' );
		if ( '' === $name || ! in_array( $type, self::types( array( $type ) ), true ) ) {
			return null;
		}
		$q = get_posts(
			array(
				'name'             => $name,
				'post_type'        => $type,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'numberposts'      => 1,
			)
		); // get_posts() suppresses query filters by default: sync sees every post whatever other plugins (e.g. language plugins) filter.
		return $q ? $q[0] : null;
	}

	/* ---------- operations (run on either site via Ops) ---------- */

	public static function op_index( array $a ) {
		$out = array();
		foreach ( get_posts(
			array(
				'post_type'        => self::types( $a['post_types'] ?? array() ),
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'numberposts'      => self::INDEX_CAP,
			)
		) as $p ) { // get_posts() suppresses query filters by default: sync sees every post whatever other plugins (e.g. language plugins) filter.
			if ( '' !== $p->post_name ) {
				$out[ self::key( $p ) ] = array(
					'title'    => $p->post_title,
					'modified' => $p->post_modified_gmt,
					'hash'     => self::hash( $p ),
				);
			}
		}
		return $out;
	}

	public static function op_get( array $a ) {
		$out = array();
		foreach ( array_slice( (array) ( $a['keys'] ?? array() ), 0, 50 ) as $k ) {
			$p = self::find( $k );
			if ( ! $p ) {
				continue;
			}
			$terms = array();
			foreach ( get_object_taxonomies( $p->post_type ) as $tax ) {
				$terms[ $tax ] = wp_get_object_terms( $p->ID, $tax, array( 'fields' => 'slugs' ) );
			}
			$thumb     = get_post_thumbnail_id( $p );
			$out[ $k ] = array(
				'post'  => array_intersect_key( $p->to_array(), array_flip( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_type', 'menu_order', 'comment_status', 'ping_status', 'post_date_gmt', 'post_password' ) ) ),
				'meta'  => self::meta( $p->ID ),
				'terms' => $terms,
				'thumb' => $thumb ? get_post_meta( $thumb, '_wp_attached_file', true ) : '',
			);
		}
		return $out;
	}

	public static function op_put( array $a ) {
		$d    = (array) ( $a['item'] ?? array() );
		$post = (array) ( $d['post'] ?? array() );
		$key  = ( $post['post_name'] ?? '' ) . '|' . ( $post['post_type'] ?? '' );
		if ( ! self::types( array( $post['post_type'] ?? '' ) ) || '' === sanitize_title( $post['post_name'] ?? '' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Post type not allowed for sync.', 'sitecourier' ) );
		}
		$fields = array_intersect_key( $post, array_flip( array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_type', 'menu_order', 'comment_status', 'ping_status', 'post_date_gmt', 'post_password' ) ) );
		$fields = array_map( 'strval', $fields );
		if ( ! in_array( $fields['post_status'] ?? 'draft', array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
			$fields['post_status'] = 'draft';
		}
		$existing = self::find( $key );
		kses_remove_filters(); // Content comes from a paired site's administrator, same trust as a migration.
		$fields = wp_slash( $fields ); // wp_insert_post() unslashes its input: without this, every backslash (block attributes like \u003c, paths) is lost.
		$id     = $existing ? wp_update_post( $fields + array( 'ID' => $existing->ID ), true ) : wp_insert_post( $fields, true );
		kses_init_filters();
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( esc_html( $id->get_error_message() ) );
		}
		foreach ( array_keys( self::meta( $id ) ) as $k ) {
			delete_post_meta( $id, $k );
		}
		global $wpdb;
		foreach ( (array) ( $d['meta'] ?? array() ) as $k => $vals ) {
			if ( ! is_string( $k ) || in_array( $k, self::SKIP_META, true ) ) {
				continue;
			}
			foreach ( (array) $vals as $v ) { // Insert raw so serialized values are stored byte-for-byte, never unserialized.
				$wpdb->insert(
					$wpdb->postmeta,
					array(
						'post_id'    => $id,
						'meta_key'   => $k,
						'meta_value' => (string) $v,
					)
				);
			}
		}
		wp_cache_delete( $id, 'post_meta' );
		foreach ( (array) ( $d['terms'] ?? array() ) as $tax => $slugs ) {
			if ( taxonomy_exists( $tax ) && is_object_in_taxonomy( $fields['post_type'], $tax ) ) {
				$ids = array();
				foreach ( array_filter( (array) $slugs, 'is_string' ) as $slug ) {
					$t     = get_term_by( 'slug', $slug, $tax ) ?: wp_insert_term( $slug, $tax, array( 'slug' => $slug ) );
					$ids[] = is_array( $t ) ? (int) $t['term_id'] : ( is_object( $t ) ? (int) $t->term_id : 0 );
				}
				wp_set_object_terms( $id, array_filter( $ids ), $tax );
			}
		}
		$thumb = is_string( $d['thumb'] ?? null ) ? $d['thumb'] : '';
		$att   = $thumb ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM %i WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $wpdb->postmeta, $thumb ) ) : 0;
		$att ? set_post_thumbnail( $id, $att ) : delete_post_thumbnail( $id );
		clean_post_cache( $id );
		return array(
			'id'      => (int) $id,
			'hash'    => self::hash( get_post( $id ) ),
			'created' => ! $existing,
		);
	}

	public static function op_trash( array $a ) {
		$p = self::find( $a['key'] ?? '' );
		if ( $p ) {
			wp_trash_post( $p->ID ); // Trash, not delete: recoverable from the destination's Trash.
		}
		return array( 'trashed' => (bool) $p );
	}

	/* ---------- driver side ---------- */

	private static function sides( $env_id, $direction ) {
		$env = Connections::get( (int) $env_id );
		if ( ! $env || 'outgoing' !== $env['direction'] || 'active' !== $env['status'] ) {
			throw new \RuntimeException( esc_html__( 'Environment is not connected.', 'sitecourier' ) );
		}
		$r = Endpoint::remote( $env );
		$l = Endpoint::local();
		return 'pull' === $direction ? array( $r, $l, $env ) : array( $l, $r, $env );
	}

	/** Compare both sides against the previous sync baseline and propose actions. */
	public static function scan( $env_id, $direction, array $types ) {
		list( $src, $dst ) = self::sides( $env_id, $direction );
		$types             = array_values( array_filter( $types, 'is_string' ) ) ?: array( 'post', 'page' );
		$a                 = $src->call( 'sync_index', array( 'post_types' => $types ) );
		$b                 = $dst->call( 'sync_index', array( 'post_types' => $types ) );
		$base              = (array) get_option( "sitecourier_sync_{$env_id}_{$direction}", array() );
		$items             = array();
		$warnings          = array();
		$a_cut             = count( $a ) >= self::INDEX_CAP; // Older peers cut at the same size, so this works with them too.
		$b_cut             = count( $b ) >= self::INDEX_CAP;
		if ( $a_cut || $b_cut ) {
			$warnings[] = sprintf( /* translators: %d: number of posts */ __( 'One site has more than %d posts of the chosen types, so the list may be incomplete. Posts missing from it are not proposed for deletion or flagged as deleted; sync fewer post types at a time.', 'sitecourier' ), self::INDEX_CAP );
		}
		foreach ( $a as $k => $s ) {
			$d  = $b[ $k ] ?? null;
			$bl = $base[ $k ] ?? null;
			if ( ! $d && $bl && $b_cut ) {
				continue; // Possibly just cut from the destination's list: not evidence of a deletion.
			}
			if ( ! $d ) {
				$action = $bl ? 'conflict' : 'create'; // Synced before, now deleted on destination.
				$why    = $bl ? 'Deleted on destination after the last sync.' : 'New on source.';
			} elseif ( $s['hash'] === $d['hash'] ) {
				continue;
			} elseif ( $bl ) {
				$sc = $s['hash'] !== $bl[0];
				$dc = $d['hash'] !== $bl[1];
				if ( ! $sc ) {
					continue; // Only the destination changed: leave it.
				}
				$action = $dc ? 'conflict' : 'update';
				$why    = $dc ? 'Changed on both sides since the last sync.' : 'Changed on source.';
			} else {
				$action = $d['modified'] > $s['modified'] ? 'conflict' : 'update';
				$why    = 'conflict' === $action ? 'Different on both sides and newer on destination (no previous sync).' : 'Different; source is newer.';
			}
			$items[] = array(
				'key'             => $k,
				'title'           => $s['title'],
				'post_type'       => substr( strrchr( $k, '|' ), 1 ),
				'action'          => $action,
				'reason'          => $why,
				'source_modified' => $s['modified'],
				'dest_modified'   => $d['modified'] ?? null,
			);
		}
		foreach ( $b as $k => $d ) {
			if ( ! $a_cut && ! isset( $a[ $k ] ) && isset( $base[ $k ] ) ) {
				$items[] = array(
					'key'             => $k,
					'title'           => $d['title'],
					'post_type'       => substr( strrchr( $k, '|' ), 1 ),
					'action'          => 'delete',
					'reason'          => 'Deleted on source after the last sync (will be moved to Trash).',
					'source_modified' => null,
					'dest_modified'   => $d['modified'],
				);
			}
		}
		$token = Security::token( 16 );
		set_transient(
			'sitecourier_sync_' . $token,
			array(
				'env'   => (int) $env_id,
				'dir'   => $direction,
				'types' => $types,
				'items' => wp_list_pluck( $items, 'action', 'key' ),
			),
			HOUR_IN_SECONDS
		);
		return array(
			'items'        => $items,
			'token'        => $token,
			'confirm_host' => self::dest_host( $env_id, $direction ),
			'warnings'     => $warnings,
			'unsupported'  => 'Comments, users, menus, media files and WooCommerce orders are not synced; IDs inside custom fields are not remapped.',
		);
	}

	private static function dest_host( $env_id, $direction ) {
		$env = Connections::get( (int) $env_id );
		return strtolower( (string) wp_parse_url( 'pull' === $direction ? home_url() : ( $env['url'] ?? '' ), PHP_URL_HOST ) );
	}

	/** Apply chosen actions. Only keys from the scan identified by $token are accepted; $confirm must be the destination host. */
	public static function apply( $env_id, $direction, $token, array $chosen, $confirm = '' ) {
		if ( strtolower( trim( (string) $confirm ) ) !== self::dest_host( $env_id, $direction ) ) {
			/* translators: %s: domain name */
			throw new \RuntimeException( sprintf( esc_html__( 'To confirm, type the destination domain: %s', 'sitecourier' ), esc_html( self::dest_host( $env_id, $direction ) ) ) );
		}
		$scan = get_transient( 'sitecourier_sync_' . (string) $token );
		if ( ! $scan || (int) $scan['env'] !== (int) $env_id || $scan['dir'] !== $direction ) {
			throw new \RuntimeException( esc_html__( 'Scan expired. Scan again.', 'sitecourier' ) );
		}
		list( $src, $dst, $env ) = self::sides( $env_id, $direction );
		$rep                     = new Replacer( Replacer::pairs_for( $src->call( 'info' ), $dst->call( 'info' ) ) );
		$base                    = (array) get_option( "sitecourier_sync_{$env_id}_{$direction}", array() );
		$done                    = array(
			'created' => 0,
			'updated' => 0,
			'trashed' => 0,
		);
		foreach ( $chosen as $c ) {
			$k   = (string) ( $c['key'] ?? '' );
			$act = (string) ( $c['action'] ?? '' );
			if ( ! isset( $scan['items'][ $k ] ) ) {
				continue;
			}
			if ( 'delete' === $act && 'delete' === $scan['items'][ $k ] ) {
				$dst->call( 'sync_trash', array( 'key' => $k ) );
				unset( $base[ $k ] );
				++$done['trashed'];
				continue;
			}
			if ( ! in_array( $act, array( 'create', 'update' ), true ) ) {
				continue;
			}
			$item = $src->call( 'sync_get', array( 'keys' => array( $k ) ) )[ $k ] ?? null;
			if ( ! $item ) {
				continue;
			}
			array_walk_recursive(
				$item,
				static function ( &$v ) use ( $rep ) {
					$v = $rep->replace( $v );
				}
			);
			$r = $dst->call( 'sync_put', array( 'item' => $item ) );
			++$done[ $r['created'] ? 'created' : 'updated' ];
		}
		// New baseline: every post that is now identical on both sides (unresolved conflicts keep the old one).
		$types = array_values(
			array_unique(
				array_map(
					static function ( $k ) {
						return substr( strrchr( $k, '|' ), 1 );
					},
					array_keys( $scan['items'] )
				)
			)
		) ?: array( 'post', 'page' );
		$types = array_values( array_unique( array_merge( $types, (array) ( $scan['types'] ?? array() ) ) ) );
		$ia    = $src->call( 'sync_index', array( 'post_types' => $types ) );
		$ib    = $dst->call( 'sync_index', array( 'post_types' => $types ) );
		foreach ( $ia as $k => $x ) {
			if ( isset( $ib[ $k ] ) && $ib[ $k ]['hash'] === $x['hash'] ) {
				$base[ $k ] = array( $x['hash'], $ib[ $k ]['hash'] );
			}
		}
		update_option( "sitecourier_sync_{$env_id}_{$direction}", $base, false );
		delete_transient( 'sitecourier_sync_' . $token );
		Log::add( 'info', 'sync_applied', sprintf( 'Content sync (%s) with "%s": %d created, %d updated, %d trashed.', $direction, $env['name'], $done['created'], $done['updated'], $done['trashed'] ) );
		return $done;
	}

	/** Admin REST handler: POST /admin/sync/<env>/scan|apply */
	public static function api( \WP_REST_Request $r ) {
		$dir = 'pull' === $r['direction'] ? 'pull' : 'push';
		if ( 'scan' === $r['action'] ) {
			return self::scan( (int) $r['id'], $dir, (array) ( $r['post_types'] ?? array() ) );
		}
		return self::apply( (int) $r['id'], $dir, (string) $r['token'], (array) ( $r['items'] ?? array() ), (string) $r['confirm'] );
	}
}

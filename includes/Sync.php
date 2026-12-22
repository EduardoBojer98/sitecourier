<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Content sync for posts, pages and custom post types (ADR-013, ADR-014). Unlike a migration it never replaces
 * tables: posts are matched by key ("path|type" for hierarchical types, "slug|type" otherwise), compared against
 * the baseline of the previous sync, and only the items the administrator picks are created, updated or trashed.
 * IDs never travel as meaning: each side turns its IDs into reference keys ("post:<key>", "file:<attached file>")
 * and the destination turns them back into its own IDs. The destination is snapshotted before every apply.
 * IDs inside post content: core block attributes and wp-image-N classes (SyncRefs::BLOCK_IDS).
 * Unsupported: comments, users, WooCommerce orders.
 */
class Sync {
	const PROTOCOL   = 2;
	const DENY_TYPES = array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'shop_order', 'shop_order_refund', 'shop_coupon', 'shop_subscription', 'scheduled-action' );
	const INDEX_CAP  = 5000; // Posts per type list; a list this long may be cut, so nothing is inferred from what it lacks.
	const SKIP_META  = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_thumbnail_id', '_encloseme', '_pingme' );
	const STATUSES   = array( 'publish', 'draft', 'pending', 'private', 'future' );
	const FIELDS     = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_type', 'menu_order', 'comment_status', 'ping_status', 'post_date_gmt', 'post_password' );
	const ACF_TYPES  = array( 'post_object', 'relationship', 'page_link', 'image', 'file', 'gallery' );
	const SNAPSHOT   = 'sync.json';

	/** @var array per-request caches */
	private static $refs = array();
	private static $ids  = array();

	private static function types( $types ) {
		$types = array_values( array_diff( array_filter( (array) $types, 'is_string' ), self::DENY_TYPES ) );
		return array_values( array_filter( $types, 'post_type_exists' ) ) ?: array();
	}

	/** Both ends must speak sync v2; a 0.3.x driver or peer gets a clear message instead of wrong matches. */
	private static function check_v( array $a ) {
		if ( self::PROTOCOL !== (int) ( $a['v'] ?? 0 ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Content sync needs SiteCourier 0.4.0 or later on both sites. Update SiteCourier on both sites, then scan again.', 'sitecourier' ) );
		}
	}

	private static function type_of_key( $key ) {
		$p = strrpos( (string) $key, '|' );
		return false === $p ? '' : substr( $key, $p + 1 );
	}

	private static function name_of_key( $key ) {
		$p = strrpos( (string) $key, '|' );
		return false === $p ? '' : substr( $key, 0, $p );
	}

	/** Sync key of a post, or null when it cannot have a stable one (no slug, or an ancestor without slug or in Trash). */
	public static function key( \WP_Post $p ) {
		if ( '' === $p->post_name ) {
			return null;
		}
		$name = $p->post_name;
		if ( is_post_type_hierarchical( $p->post_type ) ) {
			foreach ( get_post_ancestors( $p ) as $aid ) { // Own walk instead of get_page_uri(): no filters, so both sides agree.
				$a = get_post( $aid );
				if ( ! $a || '' === $a->post_name || ! in_array( $a->post_status, self::STATUSES, true ) ) {
					return null;
				}
				$name = $a->post_name . '/' . $name;
			}
		}
		return $name . '|' . $p->post_type;
	}

	/** Posts holding $key on this site: none, one, or more than one (ambiguous). */
	private static function matches( $key ) {
		$type = self::type_of_key( $key );
		$name = self::name_of_key( $key );
		if ( '' === $name || ( 'wp_block' !== $type && ! in_array( $type, self::types( array( $type ) ), true ) ) ) { // wp_block: resolvable for references only; op_put still refuses it.
			return array();
		}
		$segs   = is_post_type_hierarchical( $type ) ? explode( '/', $name ) : array( $name );
		$parent = 0;
		$found  = array();
		foreach ( $segs as $i => $seg ) {
			$q = array(
				'name'        => $seg,
				'post_type'   => $type,
				'post_status' => self::STATUSES,
				'numberposts' => 2,
			);
			if ( is_post_type_hierarchical( $type ) ) {
				$q['post_parent'] = $parent;
			}
			$found = '' === $seg ? array() : get_posts( $q ); // get_posts() suppresses query filters: sync sees every post whatever language plugins filter.
			if ( 1 !== count( $found ) ) {
				return $found;
			}
			$parent = $found[0]->ID;
		}
		return $found;
	}

	private static function find( $key ) {
		$m = self::matches( $key );
		return 1 === count( $m ) ? $m[0] : null;
	}

	/** This site's ID -> reference key, or null when it has none another site could resolve. */
	private static function ref_of( $id ) {
		$id = (int) $id;
		if ( ! array_key_exists( $id, self::$refs ) ) {
			$p   = $id ? get_post( $id ) : null;
			$ref = null;
			if ( $p && 'attachment' === $p->post_type ) {
				$f   = (string) get_post_meta( $p->ID, '_wp_attached_file', true );
				$ref = '' !== $f ? 'file:' . $f : null;
			} elseif ( $p && in_array( $p->post_status, self::STATUSES, true ) && ( 'wp_block' === $p->post_type || self::types( array( $p->post_type ) ) ) ) { // Reusable blocks are referenced (wp:block ref), never synced.
				$k   = self::key( $p );
				$ref = $k ? 'post:' . $k : null;
			}
			self::$refs[ $id ] = $ref;
		}
		return self::$refs[ $id ];
	}

	/** Reference key -> this site's ID, or null. */
	private static function id_of( $ref ) {
		$ref = (string) $ref;
		if ( ! array_key_exists( $ref, self::$ids ) ) {
			global $wpdb;
			$id = null;
			if ( 0 === strpos( $ref, 'file:' ) && strlen( $ref ) > 5 ) {
				$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = '_wp_attached_file' AND pm.meta_value = %s AND p.post_type = 'attachment' LIMIT 1", $wpdb->postmeta, $wpdb->posts, substr( $ref, 5 ) ) ) ?: null;
			} elseif ( 0 === strpos( $ref, 'post:' ) ) {
				$p  = self::find( substr( $ref, 5 ) );
				$id = $p ? $p->ID : null;
			}
			self::$ids[ $ref ] = $id;
		}
		return self::$ids[ $ref ];
	}

	/**
	 * Which meta keys hold post IDs on this site: the `sitecourier_sync_id_meta` allow-list plus ACF fields whose
	 * definition here is a post or file type. Only the destination's spec is ever used to write.
	 */
	private static function id_spec() {
		$meta = array_values( array_filter( (array) apply_filters( 'sitecourier_sync_id_meta', array( '_product_image_gallery' ) ), 'is_string' ) );
		$acf  = array();
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			$walk = static function ( $fields ) use ( &$walk, &$acf ) {
				foreach ( (array) $fields as $f ) {
					if ( in_array( $f['type'] ?? '', self::ACF_TYPES, true ) && ! empty( $f['key'] ) ) {
						$acf[] = (string) $f['key'];
					}
					if ( ! empty( $f['sub_fields'] ) ) {
						$walk( $f['sub_fields'] );
					}
				}
			};
			foreach ( acf_get_field_groups() as $g ) {
				$walk( acf_get_fields( $g ) );
			}
		}
		return array(
			'meta' => $meta,
			'acf'  => array_values( array_unique( $acf ) ),
		);
	}

	private static function clean_spec( $s ) {
		$s   = (array) $s;
		$fix = static function ( $l ) {
			return array_slice( array_values( array_filter( (array) $l, 'is_string' ) ), 0, 2000 );
		};
		return array(
			'meta' => $fix( $s['meta'] ?? array() ),
			'acf'  => $fix( $s['acf'] ?? array() ),
		);
	}

	/** Meta keys of $meta (key => raw values) that hold IDs under $spec. */
	private static function id_keys( array $meta, array $spec ) {
		$out = array();
		foreach ( $meta as $k => $vals ) {
			$k = (string) $k;
			if ( in_array( $k, $spec['meta'], true ) || ( isset( $meta[ '_' . $k ][0] ) && in_array( (string) $meta[ '_' . $k ][0], $spec['acf'], true ) ) ) {
				$out[] = $k;
			}
		}
		return $out;
	}

	/** Raw meta minus skipped keys and values holding objects (never copied, so never compared). */
	private static function meta( $id, &$objects = null ) {
		$out     = array();
		$objects = array();
		foreach ( get_post_meta( $id ) as $k => $vals ) {
			if ( in_array( $k, self::SKIP_META, true ) ) {
				continue;
			}
			foreach ( $vals as $v ) { // Raw (possibly serialized) strings; never unserialized here.
				if ( SyncRefs::has_object( $v ) ) {
					$objects[] = (string) $k;
				} else {
					$out[ $k ][] = $v;
				}
			}
		}
		ksort( $out );
		$objects = array_values( array_unique( $objects ) );
		return $out;
	}

	/** Every ID-field value, ID in the content and the thumbnail, as reference keys ('?<id>' when this site has no reference for it). */
	private static function refs_of( \WP_Post $p, array $meta, array $spec ) {
		$out = array();
		foreach ( self::id_keys( $meta, $spec ) as $k ) {
			foreach ( $meta[ $k ] as $v ) {
				$ids = SyncRefs::ids( $v );
				foreach ( null === $ids ? array() : $ids as $id ) {
					$out[ $id ] = self::ref_of( $id );
				}
			}
		}
		foreach ( SyncRefs::content_ids( $p->post_content ) as $id ) {
			$out[ $id ] = self::ref_of( $id );
		}
		$thumb = (int) get_post_thumbnail_id( $p );
		if ( $thumb ) {
			$out[ $thumb ] = self::ref_of( $thumb );
		}
		return $out;
	}

	/** Hash of what we sync, with this site's address and IDs neutralised so both sides are comparable. */
	private static function hash( \WP_Post $p, array $spec ) {
		$meta = self::meta( $p->ID );
		foreach ( self::id_keys( $meta, $spec ) as $k ) {
			foreach ( $meta[ $k ] as $i => $v ) {
				$ids = SyncRefs::ids( $v );
				if ( null !== $ids ) {
					$meta[ $k ][ $i ] = array_map(
						static function ( $id ) {
							return self::ref_of( $id ) ?? '?' . $id;
						},
						$ids
					);
				}
			}
		}
		$thumb = (int) get_post_thumbnail_id( $p );
		$home  = home_url();
		$zero  = static function () {
			return 0;
		};
		$data  = array( $p->post_title, SyncRefs::rewrite_content( $p->post_content, $zero )[0], $p->post_excerpt, $p->post_status, $p->menu_order, $meta, $thumb ? ( self::ref_of( $thumb ) ?? '?' . $thumb ) : '' );
		$ids   = SyncRefs::content_ids( $p->post_content );
		if ( $ids ) { // Only then: posts without IDs in their content keep their 0.4.0 hash.
			$data[] = array_map(
				static function ( $id ) {
					return self::ref_of( $id ) ?? '?' . $id;
				},
				$ids
			);
		}
		return md5( str_replace( array( $home, str_replace( '/', '\\/', $home ) ), '{home}', wp_json_encode( $data ) ) );
	}

	/* ---------- operations (run on either site via Ops) ---------- */

	/** Destination's ID spec; the driver hands it to the source so both read the same fields. */
	public static function op_fields( array $a ) {
		self::check_v( $a );
		return self::id_spec();
	}

	public static function op_index( array $a ) {
		self::check_v( $a );
		$spec  = self::clean_spec( $a['spec'] ?? array() );
		$posts = get_posts(
			array(
				'post_type'   => self::types( $a['post_types'] ?? array() ),
				'post_status' => self::STATUSES,
				'numberposts' => self::INDEX_CAP,
			)
		); // get_posts() suppresses query filters by default: sync sees every post whatever other plugins (e.g. language plugins) filter.
		$out = array();
		foreach ( $posts as $p ) {
			$k = self::key( $p );
			if ( null === $k ) {
				continue;
			}
			if ( isset( $out[ $k ] ) ) {
				$out[ $k ]['ambiguous'] = true; // Two posts hold the same key: never acted on.
				continue;
			}
			$meta      = self::meta( $p->ID, $objects );
			$refs      = self::refs_of( $p, $meta, $spec );
			$out[ $k ] = array(
				'title'    => $p->post_title,
				'modified' => $p->post_modified_gmt,
				'hash'     => self::hash( $p, $spec ),
				'refs'     => array_values(
					array_map(
						static function ( $id, $ref ) {
							return $ref ?? '?' . $id;
						},
						array_keys( $refs ),
						$refs
					)
				),
				'objects'  => $objects,
			);
		}
		return $out;
	}

	/** Which reference keys this site can resolve. */
	public static function op_resolve( array $a ) {
		self::check_v( $a );
		$out = array();
		foreach ( array_slice( array_filter( (array) ( $a['refs'] ?? array() ), 'is_string' ), 0, 1000 ) as $r ) {
			$out[ $r ] = null !== self::id_of( $r );
		}
		return $out;
	}

	public static function op_get( array $a ) {
		self::check_v( $a );
		$spec = self::clean_spec( $a['spec'] ?? array() );
		$out  = array();
		foreach ( array_slice( (array) ( $a['keys'] ?? array() ), 0, 50 ) as $k ) {
			$p = self::find( $k );
			if ( ! $p ) {
				continue;
			}
			$terms = array();
			foreach ( get_object_taxonomies( $p->post_type ) as $tax ) {
				$terms[ $tax ] = wp_get_object_terms( $p->ID, $tax, array( 'fields' => 'slugs' ) );
			}
			$meta      = self::meta( $p->ID, $objects );
			$thumb     = (int) get_post_thumbnail_id( $p );
			$out[ $k ] = array(
				'post'    => array_intersect_key( $p->to_array(), array_flip( self::FIELDS ) ),
				'meta'    => $meta,
				'terms'   => $terms,
				'thumb'   => $thumb ? ( self::ref_of( $thumb ) ?? '?' . $thumb ) : '', // '?<id>': has one, but no reference the destination could resolve.
				'idmap'   => self::refs_of( $p, $meta, $spec ), // Source ID => reference key (null: none).
				'objects' => $objects,
				'cids'    => 1, // idmap covers IDs in the content (0.4.1); without it the destination leaves content IDs alone.
			);
		}
		return $out;
	}

	/**
	 * Create or update one post from a source item. Reference keys are resolved here, with this site's own ID spec.
	 * Unmapped references refuse the item unless 'ack' is set (then they are cleared), or their key is in 'defer'
	 * (created later in the same apply; cleared now, fixed by a second put).
	 */
	public static function op_put( array $a ) {
		self::check_v( $a );
		$d    = (array) ( $a['item'] ?? array() );
		$post = (array) ( $d['post'] ?? array() );
		$type = (string) ( $post['post_type'] ?? '' );
		$slug = (string) ( $post['post_name'] ?? '' );
		$key  = (string) ( $a['key'] ?? '' );
		if ( ! self::types( array( $type ) ) || '' === $slug || sanitize_title( $slug ) !== $slug || self::type_of_key( $key ) !== $type || ( is_post_type_hierarchical( $type ) ? basename( self::name_of_key( $key ) ) : self::name_of_key( $key ) ) !== $slug ) {
			throw new \InvalidArgumentException( esc_html__( 'Post type or slug not allowed for sync.', 'sitecourier' ) );
		}
		$m = self::matches( $key );
		if ( count( $m ) > 1 ) {
			throw new \RuntimeException( esc_html__( 'More than one post on the destination has this address; resolve the duplicate first.', 'sitecourier' ) );
		}
		$existing = $m[0] ?? null;
		$fields   = array_map( 'strval', array_intersect_key( $post, array_flip( self::FIELDS ) ) );
		if ( ! in_array( $fields['post_status'] ?? 'draft', self::STATUSES, true ) ) {
			$fields['post_status'] = 'draft';
		}
		$path = self::name_of_key( $key );
		if ( is_post_type_hierarchical( $type ) ) {
			$parent = 0;
			if ( false !== strpos( $path, '/' ) ) {
				$pp     = self::find( dirname( $path ) . '|' . $type );
				$parent = $pp ? $pp->ID : 0;
				if ( ! $parent ) {
					throw new \RuntimeException( esc_html( sprintf( /* translators: %s: page path */ __( 'The parent page "%s" does not exist on the destination. Include it in the sync.', 'sitecourier' ), dirname( $path ) ) ) );
				}
			}
			$fields['post_parent'] = $parent;
		}

		// Map source IDs to ours. Nothing is written until we know the item may go ahead.
		$defer = array_filter( (array) ( $a['defer'] ?? array() ), 'is_string' );
		$idmap = (array) ( $d['idmap'] ?? array() );
		$map   = array();
		$miss  = array(); // Fields cleared now (all unmatched, deferred included).
		$block = array(); // Fields with an unmatched reference that no later put will fix: need 'ack'.
		$later = array();
		foreach ( $idmap as $sid => $ref ) {
			$own = is_string( $ref ) ? self::id_of( $ref ) : null;
			if ( $own ) {
				$map[ (int) $sid ] = $own;
			}
		}
		$note = static function ( $field, array $ids ) use ( $idmap, $defer, &$miss, &$block, &$later ) {
			foreach ( $ids as $id ) {
				$ref    = $idmap[ $id ] ?? null;
				$miss[] = $field;
				if ( is_string( $ref ) && in_array( $ref, $defer, true ) ) {
					$later[] = $ref; // Created later in this apply: cleared now, set by the second put.
				} else {
					$block[] = $field;
				}
			}
		};
		$spec  = self::id_spec();
		$meta  = array();
		$skip  = array();
		$incom = array();
		foreach ( (array) ( $d['meta'] ?? array() ) as $k => $vals ) {
			if ( is_string( $k ) && ! in_array( $k, self::SKIP_META, true ) ) {
				$incom[ $k ] = array_map( 'strval', (array) $vals );
			}
		}
		$idk    = self::id_keys( $incom, $spec );
		$hit    = array();
		$lookup = static function ( $id ) use ( $map, &$hit ) {
			if ( isset( $map[ $id ] ) ) {
				return $map[ $id ];
			}
			$hit[] = $id;
			return null;
		};
		foreach ( $incom as $k => $vals ) {
			foreach ( $vals as $v ) {
				if ( SyncRefs::has_object( $v ) ) { // M-2: serialized objects are never stored from a peer.
					$skip[] = $k;
					continue;
				}
				if ( in_array( $k, $idk, true ) ) {
					$hit = array();
					$r   = SyncRefs::rewrite( $v, $lookup );
					if ( null === $r ) {
						$miss[]  = $k; // Shape we cannot rewrite: treated as unmapped, value dropped if acknowledged.
						$block[] = $k;
						continue;
					}
					$note( $k, $hit );
					$v = $r[0];
				}
				$meta[ $k ][] = $v;
			}
		}
		if ( isset( $fields['post_content'] ) && ! empty( $d['cids'] ) ) { // IDs in block attributes and wp-image-N classes (ADR-014 addendum); a 0.4.0 source sends no content refs.
			$hit                                 = array();
			list( $fields['post_content'], $odd ) = SyncRefs::rewrite_content( $fields['post_content'], $lookup );
			$note( 'post_content', $hit );
			if ( $odd ) {
				$miss[]  = 'post_content';
				$block[] = 'post_content';
			}
		}
		$thumb_ref = is_string( $d['thumb'] ?? null ) ? $d['thumb'] : ''; // '' = no thumbnail on the source; '?<id>' = one with no reference.
		$thumb     = '' !== $thumb_ref ? self::id_of( $thumb_ref ) : 0;
		if ( '' !== $thumb_ref && ! $thumb ) {
			$miss[] = '_thumbnail_id';
			if ( in_array( $thumb_ref, $defer, true ) ) {
				$later[] = $thumb_ref;
			} else {
				$block[] = '_thumbnail_id';
			}
		}
		$miss  = array_values( array_unique( $miss ) );
		$block = array_values( array_unique( $block ) );
		if ( $block && empty( $a['ack'] ) ) {
			return array(
				'skipped'  => 'unmapped',
				'unmapped' => $block,
			);
		}

		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ) {
				kses_init_filters(); // M-2: the site forbids unfiltered HTML for everyone, so peer content is filtered like any editor save.
			} else {
				kses_remove_filters(); // Content comes from a paired site's administrator, same trust as a migration.
			}
			$id = $existing ? wp_update_post( wp_slash( $fields ) + array( 'ID' => $existing->ID ), true ) : wp_insert_post( wp_slash( $fields ), true ); // wp_insert_post() unslashes its input: without wp_slash every backslash is lost.
			kses_init_filters();
			if ( is_wp_error( $id ) ) {
				throw new \RuntimeException( esc_html( $id->get_error_message() ) );
			}
			foreach ( array_keys( self::meta( $id ) ) as $k ) {
				delete_post_meta( $id, $k );
			}
			foreach ( $meta as $k => $vals ) {
				foreach ( $vals as $v ) { // Insert raw so serialized values are stored byte-for-byte, never unserialized.
					$ok = $wpdb->insert(
						$wpdb->postmeta,
						array(
							'post_id'    => $id,
							'meta_key'   => $k,
							'meta_value' => $v,
						)
					);
					if ( false === $ok ) {
						throw new \RuntimeException( esc_html( sprintf( 'Could not store custom field %s.', $k ) ) );
					}
				}
			}
			wp_cache_delete( $id, 'post_meta' );
			foreach ( (array) ( $d['terms'] ?? array() ) as $tax => $slugs ) {
				if ( taxonomy_exists( $tax ) && is_object_in_taxonomy( $type, $tax ) ) {
					$ids = array();
					foreach ( array_filter( (array) $slugs, 'is_string' ) as $s ) {
						$t     = get_term_by( 'slug', $s, $tax ) ?: wp_insert_term( $s, $tax, array( 'slug' => $s ) );
						$ids[] = is_array( $t ) ? (int) $t['term_id'] : ( is_object( $t ) ? (int) $t->term_id : 0 );
					}
					wp_set_object_terms( $id, array_filter( $ids ), $tax );
				}
			}
			$thumb ? set_post_thumbnail( $id, $thumb ) : delete_post_thumbnail( $id ); // No thumbnail on the source, or unmapped and acknowledged: cleared.
		} catch ( \Throwable $e ) {
			kses_init_filters();
			$wpdb->query( 'ROLLBACK' );
			if ( isset( $id ) && is_int( $id ) ) {
				clean_post_cache( $id ); // Caches may hold rows the rollback undid.
			}
			throw new \RuntimeException( esc_html( $e->getMessage() ) );
		}
		$wpdb->query( 'COMMIT' );
		clean_post_cache( $id );
		self::$refs = array();
		self::$ids  = array();
		$p          = get_post( $id );
		return array(
			'id'       => (int) $id,
			'key'      => self::key( $p ),
			'hash'     => self::hash( $p, $spec ),
			'created'  => ! $existing,
			'cleared'  => $miss,
			'deferred' => array_values( array_unique( $later ) ),
			'objects'  => array_values( array_unique( $skip ) ),
		);
	}

	public static function op_trash( array $a ) {
		self::check_v( $a );
		$p = self::find( $a['key'] ?? '' );
		return array(
			'trashed' => $p && wp_trash_post( $p->ID ), // Trash, not delete: recoverable from the destination's Trash.
			'absent'  => ! $p,
		);
	}

	/** S-3: snapshot the posts an apply will touch, as a "sync" backup on this (destination) site. */
	public static function op_snapshot( array $a, $env_id = null ) {
		self::check_v( $a );
		$keys = array_slice( array_values( array_filter( (array) ( $a['keys'] ?? array() ), 'is_string' ) ), 0, 5000 );
		$key  = self::snapshot( $keys );
		return array( 'backup' => Backups::record( $key, 'sync', sprintf( 'Before content sync (%d posts)', count( $keys ) ), null, true, $env_id ) );
	}

	/** Write the snapshot file for $keys and return its storage key. */
	private static function snapshot( array $keys ) {
		$snap = array(
			'v'     => 1,
			'posts' => array(),
		);
		foreach ( $keys as $k ) {
			$p = self::find( $k );
			if ( ! $p ) {
				$snap['posts'][ $k ] = null; // Absent before the sync: a restore trashes what the sync created.
				continue;
			}
			$rows = array();
			foreach ( get_post_meta( $p->ID ) as $mk => $vals ) {
				foreach ( $vals as $v ) {
					$rows[] = array( $mk, $v );
				}
			}
			$terms = array();
			foreach ( get_object_taxonomies( $p->post_type ) as $tax ) {
				$terms[ $tax ] = wp_get_object_terms( $p->ID, $tax, array( 'fields' => 'slugs' ) );
			}
			$snap['posts'][ $k ] = array(
				'post'  => array_intersect_key( $p->to_array(), array_flip( array_merge( self::FIELDS, array( 'ID', 'post_parent', 'post_date' ) ) ) ),
				'meta'  => $rows,
				'terms' => $terms,
			);
		}
		$key = strtolower( wp_generate_password( 6, false ) );
		if ( ! Files::put_contents( Storage::path( 'backup', $key ) . '/' . Files::stored( self::SNAPSHOT ), wp_json_encode( $snap ) ) ) {
			throw new \RuntimeException( esc_html__( 'Could not write the sync backup (disk full?). Nothing was changed.', 'sitecourier' ) );
		}
		return $key;
	}

	public static function has_snapshot( $key ) {
		return Security::is_job_key( $key ) && is_file( Storage::dir() . '/backup/' . $key . '/' . Files::stored( self::SNAPSHOT ) );
	}

	/**
	 * Restore a sync backup: the current state of the same posts is saved as a new snapshot first, then each post
	 * gets its old fields, meta and terms back; posts the sync created are moved to Trash.
	 *
	 * @return array 'key' of the pre-restore snapshot, 'failed' keys that could not be restored.
	 */
	public static function restore_snapshot( $key ) {
		$snap = json_decode( (string) Files::get_contents( Storage::dir() . '/backup/' . $key . '/' . Files::stored( self::SNAPSHOT ) ), true );
		if ( ! is_array( $snap ) || 1 !== ( $snap['v'] ?? 0 ) || ! is_array( $snap['posts'] ?? null ) ) {
			throw new \RuntimeException( esc_html__( 'The sync backup file is missing or damaged.', 'sitecourier' ) );
		}
		$keys = array_map( 'strval', array_keys( $snap['posts'] ) );
		$new  = self::snapshot( $keys );
		// Posts to put back go parents first; posts to trash go children first (a child is found through its parent).
		$depth = static function ( $k ) {
			return substr_count( $k, '/' );
		};
		usort(
			$keys,
			static function ( $x, $y ) use ( $snap, $depth ) {
				$tx = null === $snap['posts'][ $x ];
				$ty = null === $snap['posts'][ $y ];
				if ( $tx !== $ty ) {
					return $tx ? 1 : -1;
				}
				return $tx ? $depth( $y ) - $depth( $x ) : $depth( $x ) - $depth( $y );
			}
		);
		$failed = array();
		global $wpdb;
		foreach ( $keys as $k ) {
			$s   = $snap['posts'][ $k ];
			$now = self::find( $k );
			if ( null === $s ) {
				if ( $now && ! wp_trash_post( $now->ID ) ) {
					$failed[] = $k;
				}
				continue;
			}
			$f    = array_map( 'strval', (array) ( $s['post'] ?? array() ) );
			$old  = isset( $f['ID'] ) ? get_post( (int) $f['ID'] ) : null;
			$tid  = $old && $old->post_type === ( $f['post_type'] ?? '' ) ? $old->ID : ( $now ? $now->ID : 0 );
			$data = array_intersect_key( $f, array_flip( array_merge( self::FIELDS, array( 'post_parent', 'post_date' ) ) ) );
			if ( isset( $data['post_parent'] ) && ! get_post( (int) $data['post_parent'] ) ) {
				$data['post_parent'] = 0;
			}
			kses_remove_filters(); // This site's own earlier content.
			$id = $tid ? wp_update_post( wp_slash( $data ) + array( 'ID' => $tid ), true ) : wp_insert_post( wp_slash( $data ), true );
			kses_init_filters();
			if ( is_wp_error( $id ) ) {
				$failed[] = $k;
				continue;
			}
			$wpdb->query( 'START TRANSACTION' );
			$ok = false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', $wpdb->postmeta, $id ) );
			foreach ( (array) ( $s['meta'] ?? array() ) as $row ) {
				if ( $ok && is_array( $row ) && 2 === count( $row ) ) {
					$ok = false !== $wpdb->insert(
						$wpdb->postmeta,
						array(
							'post_id'    => $id,
							'meta_key'   => (string) $row[0],
							'meta_value' => (string) $row[1],
						)
					);
				}
			}
			$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
			if ( ! $ok ) {
				$failed[] = $k;
			}
			foreach ( (array) ( $s['terms'] ?? array() ) as $tax => $slugs ) {
				if ( taxonomy_exists( $tax ) ) {
					wp_set_object_terms( $id, array_values( array_filter( (array) $slugs, 'is_string' ) ), $tax );
				}
			}
			clean_post_cache( $id );
		}
		return array(
			'key'    => $new,
			'failed' => $failed,
		);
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

	private static function require_v2( Endpoint $e ) {
		if ( ! in_array( 'sync2', (array) ( $e->call( 'info' )['features'] ?? array() ), true ) ) {
			throw new \RuntimeException( esc_html__( 'Content sync needs SiteCourier 0.4.0 or later on both sites. Update SiteCourier on the other site, then scan again.', 'sitecourier' ) );
		}
	}

	private static function option( $env_id, $direction ) {
		return 'sitecourier_sync2_' . (int) $env_id . '_' . $direction; // v2 keys: the 0.3.x baseline is not reused.
	}

	/** Compare both sides against the previous sync baseline and propose actions. */
	public static function scan( $env_id, $direction, array $types ) {
		list( $src, $dst ) = self::sides( $env_id, $direction );
		self::require_v2( $src );
		self::require_v2( $dst );
		$types    = array_values( array_filter( $types, 'is_string' ) ) ?: array( 'post', 'page' );
		$spec     = $dst->call( 'sync_fields', array( 'v' => self::PROTOCOL ) );
		$args     = array(
			'v'          => self::PROTOCOL,
			'post_types' => $types,
			'spec'       => $spec,
		);
		$a        = $src->call( 'sync_index', $args );
		$b        = $dst->call( 'sync_index', $args );
		$base     = (array) get_option( self::option( $env_id, $direction ), array() );
		$items    = array();
		$warnings = array();
		$a_cut    = count( $a ) >= self::INDEX_CAP;
		$b_cut    = count( $b ) >= self::INDEX_CAP;
		if ( $a_cut || $b_cut ) {
			$warnings[] = sprintf( /* translators: %d: number of posts */ __( 'One site has more than %d posts of the chosen types, so the list may be incomplete. Posts missing from it are not proposed for deletion or flagged as deleted; sync fewer post types at a time.', 'sitecourier' ), self::INDEX_CAP );
		}
		foreach ( $a as $k => $s ) {
			$d  = $b[ $k ] ?? null;
			$bl = $base[ $k ] ?? null;
			if ( ! empty( $s['ambiguous'] ) || ! empty( $d['ambiguous'] ) ) {
				$action = 'ambiguous';
				$why    = 'More than one post has this address on ' . ( ! empty( $s['ambiguous'] ) ? 'the source' : 'the destination' ) . '; it is not synced until the duplicate is resolved.';
			} elseif ( ! $d && $bl && $b_cut ) {
				continue; // Possibly just cut from the destination's list: not evidence of a deletion.
			} elseif ( ! $d ) {
				$action = $bl ? 'conflict' : 'create'; // Synced before, now deleted on destination.
				$why    = $bl ? 'Deleted on destination after the last sync.' : 'New on source.';
			} elseif ( $s['hash'] === $d['hash'] ) {
				continue;
			} elseif ( $bl ) {
				if ( $s['hash'] === $bl[0] ) {
					continue; // Only the destination changed: leave it.
				}
				$action = $d['hash'] !== $bl[1] ? 'conflict' : 'update';
				$why    = 'conflict' === $action ? 'Changed on both sides since the last sync.' : 'Changed on source.';
			} else {
				$action = $d['modified'] > $s['modified'] ? 'conflict' : 'update';
				$why    = 'conflict' === $action ? 'Different on both sides and newer on destination (no previous sync).' : 'Different; source is newer.';
			}
			$items[ $k ] = array(
				'key'             => $k,
				'title'           => $s['title'],
				'post_type'       => self::type_of_key( $k ),
				'action'          => $action,
				'reason'          => $why,
				'source_modified' => $s['modified'],
				'dest_modified'   => $d['modified'] ?? null,
				'refs'            => array_values(
					array_filter(
						(array) ( $s['refs'] ?? array() ),
						static function ( $r ) {
							return is_string( $r ) && '' !== $r; // The source's list is peer data.
						}
					)
				),
				'objects'         => (array) ( $s['objects'] ?? array() ),
			);
		}
		foreach ( $b as $k => $d ) {
			if ( ! $a_cut && ! isset( $a[ $k ] ) && isset( $base[ $k ] ) && empty( $d['ambiguous'] ) ) {
				$items[ $k ] = array(
					'key'             => $k,
					'title'           => $d['title'],
					'post_type'       => self::type_of_key( $k ),
					'action'          => 'delete',
					'reason'          => 'Deleted on source after the last sync (will be moved to Trash).',
					'source_modified' => null,
					'dest_modified'   => $d['modified'],
				);
			}
		}

		// References: resolvable on the destination, or created by this same sync. Parents must exist or come along.
		$moving = array();
		foreach ( $items as $k => $it ) {
			if ( in_array( $it['action'], array( 'create', 'update', 'conflict' ), true ) ) {
				$moving[ 'post:' . $k ] = true;
			}
		}
		$ask = array();
		foreach ( $items as $it ) {
			foreach ( $it['refs'] ?? array() as $r ) {
				if ( 0 === strpos( $r, 'post:' ) && isset( $b[ substr( $r, 5 ) ] ) && empty( $b[ substr( $r, 5 ) ]['ambiguous'] ) ) {
					continue;
				}
				if ( '?' !== $r[0] && ! isset( $moving[ $r ] ) ) {
					$ask[ $r ] = true;
				}
			}
		}
		$known = array();
		foreach ( array_chunk( array_keys( $ask ), 1000 ) as $chunk ) {
			$known += (array) $dst->call(
				'sync_resolve',
				array(
					'v'    => self::PROTOCOL,
					'refs' => $chunk,
				)
			);
		}
		foreach ( $items as $k => &$it ) {
			$un = array();
			foreach ( $it['refs'] ?? array() as $r ) {
				$ok = '?' !== $r[0] && ( isset( $moving[ $r ] ) || ! empty( $known[ $r ] ) || ( 0 === strpos( $r, 'post:' ) && isset( $b[ substr( $r, 5 ) ] ) && empty( $b[ substr( $r, 5 ) ]['ambiguous'] ) ) );
				if ( ! $ok ) {
					$un[] = '?' === $r[0] ? sprintf( 'ID %d (no match possible)', (int) substr( $r, 1 ) ) : preg_replace( '/^(post|file):/', '', $r );
				}
			}
			$it['unmapped'] = $un;
			$it['blocked']  = null;
			$path           = self::name_of_key( $k );
			if ( in_array( $it['action'], array( 'create', 'update', 'conflict' ), true ) && false !== strpos( $path, '/' ) && is_post_type_hierarchical( $it['post_type'] ) ) {
				$pk = dirname( $path ) . '|' . $it['post_type'];
				if ( ! isset( $b[ $pk ] ) && ! isset( $moving[ 'post:' . $pk ] ) ) {
					$it['blocked'] = sprintf( 'Parent "%s" does not exist on the destination; include it in the sync first.', dirname( $path ) );
				}
			}
			unset( $it['refs'] );
		}
		unset( $it );
		$items = array_values( $items );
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
			'unsupported'  => 'Comments, users, menus, media files and WooCommerce orders are not synced; IDs inside post content are remapped only in core image, file, cover, video, audio, media-text, gallery and reusable blocks. Moving a page under another parent syncs as a new page.',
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
		self::require_v2( $src );
		self::require_v2( $dst );
		$v    = array( 'v' => self::PROTOCOL );
		$spec = $dst->call( 'sync_fields', $v );
		$rep  = new Replacer( Replacer::pairs_for( $src->call( 'info' ), $dst->call( 'info' ) ) );
		$opt  = self::option( $env_id, $direction );
		$base = (array) get_option( $opt, array() );
		$done = array(
			'created' => 0,
			'updated' => 0,
			'trashed' => 0,
			'skipped' => array(),
			'cleared' => array(),
			'objects' => array(),
			'backup'  => null,
		);
		$puts = array();
		$dels = array();
		foreach ( $chosen as $c ) {
			$k   = (string) ( $c['key'] ?? '' );
			$act = (string) ( $c['action'] ?? '' );
			$was = $scan['items'][ $k ] ?? null;
			if ( 'delete' === $act && 'delete' === $was ) {
				$dels[] = $k;
			} elseif ( in_array( $act, array( 'create', 'update' ), true ) && in_array( $was, array( 'create', 'update', 'conflict' ), true ) ) {
				$puts[ $k ] = ! empty( $c['ack'] );
			}
		}
		if ( $puts || $dels ) { // S-3: nothing changes before the destination holds a backup of every post this apply touches.
			$done['backup'] = (int) ( $dst->call( 'sync_snapshot', $v + array( 'keys' => array_merge( array_keys( $puts ), $dels ) ) )['backup'] ?? 0 );
		}
		uksort(
			$puts,
			static function ( $x, $y ) {
				return substr_count( $x, '/' ) - substr_count( $y, '/' ); // Parents before children.
			}
		);
		$defer = array_map(
			static function ( $k ) {
				return 'post:' . $k;
			},
			array_keys( $puts )
		);
		$pairs = array();
		$again = array();
		$put   = static function ( $k, $ack, array $defer ) use ( $src, $dst, $rep, $spec, $v, &$done, &$pairs, &$again ) {
			$item = $src->call( 'sync_get', $v + array( 'keys' => array( $k ), 'spec' => $spec ) )[ $k ] ?? null;
			if ( ! $item ) {
				return;
			}
			array_walk_recursive(
				$item,
				static function ( &$x ) use ( $rep ) {
					$x = is_string( $x ) ? $rep->replace( $x ) : $x;
				}
			);
			try {
				$r = $dst->call( 'sync_put', $v + array( 'key' => $k, 'item' => $item, 'ack' => $ack, 'defer' => $defer ) );
			} catch ( \Exception $e ) {
				$done['skipped'][ $k ] = $e->getMessage();
				return;
			}
			if ( ! empty( $r['skipped'] ) ) {
				$done['skipped'][ $k ] = sprintf( 'Unmapped references: %s', implode( ', ', (array) $r['unmapped'] ) );
				return;
			}
			$pairs[ $k ] = (string) $r['hash'];
			if ( ! empty( $r['deferred'] ) ) {
				$again[ $k ] = $ack;
			}
			if ( ! empty( $r['cleared'] ) && empty( $r['deferred'] ) ) {
				$done['cleared'][ $k ] = (array) $r['cleared'];
			}
			$objs = array_values( array_unique( array_merge( (array) ( $item['objects'] ?? array() ), (array) ( $r['objects'] ?? array() ) ) ) ); // The source leaves them out; the destination refuses any that slip through.
			if ( $objs ) {
				$done['objects'][ $k ] = $objs;
			}
			return $r;
		};
		foreach ( $puts as $k => $ack ) {
			$r = $put( $k, $ack, $defer );
			if ( $r ) {
				++$done[ $r['created'] ? 'created' : 'updated' ];
			}
		}
		foreach ( array_keys( $again ) as $k ) {
			// Second pass: references to posts created in the first pass now resolve. The post is already written, so
			// references whose target was skipped stay cleared (reported) instead of skipping it after the fact.
			if ( ! $put( $k, true, array() ) ) {
				unset( $pairs[ $k ] ); // Not in the baseline: the next scan proposes it again.
				$done['skipped'][ $k ] = 'Written with some references cleared; setting them failed: ' . ( $done['skipped'][ $k ] ?? 'the source post is gone' );
			}
		}
		usort(
			$dels,
			static function ( $x, $y ) {
				return substr_count( $y, '/' ) - substr_count( $x, '/' ); // Children first: a child is found through its parent.
			}
		);
		foreach ( $dels as $k ) {
			$t = $dst->call( 'sync_trash', $v + array( 'key' => $k ) );
			if ( ! empty( $t['trashed'] ) ) {
				++$done['trashed'];
			} elseif ( empty( $t['absent'] ) ) {
				$done['skipped'][ $k ] = 'Could not move it to Trash on the destination.';
				continue; // Keep it in the baseline so the next scan proposes the deletion again.
			}
			unset( $base[ $k ] );
		}
		// New baseline: posts identical on both sides, plus every post just written (its two hashes as they are now).
		$types = array_values( array_unique( array_merge( array_map( array( __CLASS__, 'type_of_key' ), array_keys( $scan['items'] ) ), (array) ( $scan['types'] ?? array() ) ) ) ) ?: array( 'post', 'page' );
		$iargs = $v + array(
			'post_types' => $types,
			'spec'       => $spec,
		);
		$ia    = $src->call( 'sync_index', $iargs );
		$ib    = $dst->call( 'sync_index', $iargs );
		foreach ( $ia as $k => $x ) {
			if ( isset( $ib[ $k ] ) && $ib[ $k ]['hash'] === $x['hash'] ) {
				$base[ $k ] = array( $x['hash'], $ib[ $k ]['hash'] );
			} elseif ( isset( $pairs[ $k ], $ib[ $k ] ) ) {
				$base[ $k ] = array( $x['hash'], $ib[ $k ]['hash'] ); // Differs only by what the destination filtered or cleared.
			}
		}
		update_option( $opt, $base, false );
		delete_transient( 'sitecourier_sync_' . $token );
		Log::add( 'info', 'sync_applied', sprintf( 'Content sync (%s) with "%s": %d created, %d updated, %d trashed, %d skipped; backup #%d on the destination.', $direction, $env['name'], $done['created'], $done['updated'], $done['trashed'], count( $done['skipped'] ), $done['backup'] ) );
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

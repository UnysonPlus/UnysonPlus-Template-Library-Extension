<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Starter Sites — export: this site's pages, look, header & footer, menus, forms and photos as one .zip
 * (see FW_Template_Library_Package for the format). Reads only; changes nothing on the site.
 *
 * What never leaves the site: analytics ids and scripts, form recipients and integrations, users,
 * form entries, plugin settings, and the child theme's own files.
 */
class FW_Template_Library_Export {

	/** Post types offered as "sample posts". */
	public static function post_types() {
		return array_values( array_filter( (array) apply_filters( 'fw_starter_site_post_types', array( 'post', 'fw-portfolio' ) ), 'post_type_exists' ) );
	}

	private $args;
	private $warnings = array();

	private $pages    = array(); // post id => key
	private $posts    = array(); // post id => key
	private $paths    = array(); // "/about" => key
	private $forms    = array(); // post id => key
	private $snippets = array(); // post id => key
	private $menus    = array(); // term id => key
	private $records  = array(); // post type => array( post id => key ), see FW_Template_Library_Package::record_types()
	private $rtypes   = null;
	private $media    = array(); // file name in the zip => array( path, title, alt, caption )
	private $by_path  = array(); // absolute path => file name in the zip
	private $ids      = array(); // attachment id => file name in the zip ('' = not possible)
	private $tags     = array(); // shortcode tag => true
	private $used     = array(); // extension => true
	private $re_home  = '';

	/**
	 * @param array $args { title, description, version, pages: int[], parts: string[] look|header|menus|posts }
	 */
	public function __construct( array $args ) {
		$this->args = array_merge( array( 'title' => '', 'description' => '', 'version' => '1.0.0', 'pages' => array(), 'parts' => array() ), $args );

		// Matches any of the site's own addresses, whether or not the slashes are JSON-escaped.
		$bases = array();
		foreach ( array( home_url(), site_url(), untrailingslashit( content_url() ) ) as $u ) {
			$u = preg_replace( '#^https?:#i', '', untrailingslashit( $u ) );
			$u = preg_replace( '#/wp-content$#', '', $u );
			$bases[ $u ] = strlen( $u );
		}
		arsort( $bases );
		$alts = array();
		foreach ( array_keys( $bases ) as $u ) {
			$alts[] = str_replace( '/', '\\\\*/', preg_quote( $u, '~' ) );
		}
		$this->re_home = '(?:https?:)?(?:' . implode( '|', $alts ) . ')';
	}

	/**
	 * @return array|WP_Error { id, file, size, counts, warnings }
	 */
	public function build() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'upk_zip', __( 'This server cannot make .zip files (the PHP zip extension is missing). Ask your web host to turn it on.', 'fw' ) );
		}
		if ( FW_Template_Library_Package::dir() === '' ) {
			return new WP_Error( 'upk_dir', __( 'The uploads folder is not writable.', 'fw' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		wp_raise_memory_limit( 'admin' );

		$parts = (array) $this->args['parts'];
		$has   = function ( $p ) use ( $parts ) {
			return in_array( $p, $parts, true );
		};

		// 1. Know every page's key and address first, so links between them can be recognised.
		$this->collect_pages();
		if ( $has( 'posts' ) ) {
			$this->collect_posts();
		}
		if ( $has( 'menus' ) ) {
			foreach ( wp_get_nav_menus() as $menu ) {
				$this->menus[ (int) $menu->term_id ] = $this->key( $menu->slug, $this->menus, 'menu' );
			}
		}

		// 2. Build the parts.
		$out          = array();
		$out['pages'] = array();
		foreach ( $this->pages as $id => $key ) {
			$out['pages'][] = $this->post_data( $id, $key );
		}
		$out['posts'] = array();
		foreach ( $this->posts as $id => $key ) {
			$out['posts'][] = $this->post_data( $id, $key );
		}
		$out['look'] = array();
		if ( ( $has( 'look' ) || $has( 'header' ) ) && FW_Template_Library_Package::theme_ready() ) {
			$out['look'] = $this->look_data( $has( 'look' ), $has( 'header' ) );
		} elseif ( $has( 'look' ) || $has( 'header' ) ) {
			$this->warnings[] = __( 'The look was left out: it belongs to the Unyson+ theme, which is not the active theme.', 'fw' );
		}
		$out['theme-builder'] = $has( 'header' ) ? $this->theme_builder_data() : array();
		$out['menus']         = array();
		foreach ( $this->menus as $id => $key ) {
			$out['menus'][] = $this->menu_data( $id, $key );
		}

		// Forms and snippets: the ones something above uses. A snippet can use another, so keep going.
		$out['snippets'] = array();
		$out['forms']    = array();
		do {
			$before = count( $out['snippets'] ) + count( $out['forms'] );
			foreach ( $this->snippets as $id => $key ) {
				if ( ! isset( $out['snippets'][ $key ] ) ) {
					$out['snippets'][ $key ] = array(
						'kind'  => (string) get_post_meta( $id, '_fw_global_kind', true ),
						'width' => (string) get_post_meta( $id, '_fw_global_column_width', true ),
					) + $this->post_data( $id, $key );
				}
			}
			foreach ( $this->forms as $id => $key ) {
				if ( ! isset( $out['forms'][ $key ] ) ) {
					$out['forms'][ $key ] = $this->form_data( $id, $key );
				}
			}
		} while ( count( $out['snippets'] ) + count( $out['forms'] ) !== $before );
		$out['snippets'] = array_values( $out['snippets'] );
		$out['forms']    = array_values( $out['forms'] );

		// What the pages and forms above point at by id (a booking form's rooms or courts).
		$out['records'] = array();
		foreach ( $this->records as $type => $ids ) {
			foreach ( $ids as $id => $key ) {
				$out['records'][] = $this->record_data( $type, $id, $key );
			}
		}

		// What extensions carry beside the pages (a shop's products): only with pages that can show it.
		$out['data'] = array();
		if ( $this->pages ) {
			foreach ( FW_Template_Library_Package::data_parts() as $name => $part ) {
				$ctx  = array(
					'page' => function ( $id ) {
						return (string) ( $this->pages[ (int) $id ] ?? '' );
					},
					'need' => function ( $slug ) {
						$this->used[ sanitize_key( $slug ) ] = true;
					},
				);
				$data = call_user_func( $part['export'], $ctx );
				if ( is_array( $data ) && $data ) {
					$out['data'][ $name ] = $this->clean( $data );
					if ( '' !== $part['extension'] ) {
						$this->used[ $part['extension'] ] = true;
					}
				}
			}
		}

		if ( ! array_filter( $out ) ) {
			return new WP_Error( 'upk_empty', __( 'Nothing to export: choose at least one page or part.', 'fw' ) );
		}

		$out          = array_filter( $out );
		$out['media'] = array();
		foreach ( $this->media as $file => $m ) {
			$out['media'][ $file ] = array_filter( array( 'title' => $m['title'], 'alt' => $m['alt'], 'caption' => $m['caption'] ) );
		}
		$this->warn_about( $out );

		$counts = array(
			'pages'    => count( $out['pages'] ?? array() ),
			'posts'    => count( $out['posts'] ?? array() ),
			'menus'    => count( $out['menus'] ?? array() ),
			'forms'    => count( $out['forms'] ?? array() ),
			'snippets' => count( $out['snippets'] ?? array() ),
			'records'  => count( $out['records'] ?? array() ),
			'data'     => array_keys( $out['data'] ?? array() ),
			'layouts'  => count( $out['theme-builder'] ?? array() ),
			'photos'   => count( $this->media ),
			'look'     => ! empty( $out['look']['settings'] ),
			'header'   => ! empty( $out['look']['header'] ) || ! empty( $out['theme-builder'] ),
		);
		$manifest = array(
			'_unysonplus_package' => 1,
			'format'              => FW_Template_Library_Package::FORMAT,
			'type'                => 'starter-site',
			'title'               => '' !== $this->args['title'] ? $this->args['title'] : get_bloginfo( 'name' ),
			'description'         => (string) $this->args['description'],
			'version'             => (string) $this->args['version'],
			'created'             => gmdate( 'Y-m-d' ),
			'requires'            => array(
				'unysonplus' => (string) fw()->manifest->get_version(),
				'theme'      => 'unysonplus',
				'extensions' => $this->extensions_used( $out ),
			),
			'contents'            => $counts,
		);
		$out = array( 'manifest' => $manifest ) + $out;

		// 3. Write the zip.
		$id   = FW_Template_Library_Package::new_id();
		$path = FW_Template_Library_Package::path( $id );
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'upk_write', __( 'The .zip could not be written.', 'fw' ) );
		}
		foreach ( $out as $part => $data ) {
			if ( ! $data ) {
				continue;
			}
			$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ( 'manifest' === $part ? JSON_PRETTY_PRINT : 0 ) );
			if ( ! is_string( $json ) ) {
				$zip->close();
				wp_delete_file( $path );
				return new WP_Error( 'upk_json', sprintf( __( 'The %s could not be written: the site holds text that is not valid UTF-8.', 'fw' ), $part ) );
			}
			$zip->addFromString( $part . '.json', $json );
		}
		foreach ( $this->media as $file => $m ) {
			$zip->addFile( $m['path'], 'media/' . $file );
		}
		if ( ! $zip->close() ) {
			wp_delete_file( $path );
			return new WP_Error( 'upk_write', __( 'The .zip could not be written (is the disk full?).', 'fw' ) );
		}

		// What was made must open again here: never hand over a file that will not import.
		$check = FW_Template_Library_Package::open( $path );
		if ( is_wp_error( $check ) ) {
			wp_delete_file( $path );
			return $check;
		}
		$check->close();

		return array(
			'id'       => $id,
			'file'     => sanitize_title( $manifest['title'] ) . '-starter-site.zip',
			'size'     => filesize( $path ),
			'counts'   => $counts,
			'warnings' => array_values( array_unique( $this->warnings ) ),
		);
	}

	/* ------------------------------------------------------------------ *
	 * Collecting
	 * ------------------------------------------------------------------ */

	private function key( $slug, array $taken, $fallback ) {
		$base = trim( preg_replace( '/[^a-z0-9-]+/', '-', strtolower( remove_accents( rawurldecode( (string) $slug ) ) ) ), '-' );
		$base = '' !== $base ? substr( $base, 0, 60 ) : $fallback;
		$key  = $base;
		for ( $i = 2; in_array( $key, $taken, true ); $i++ ) {
			$key = $base . '-' . $i;
		}
		return $key;
	}

	private function remember_path( $id, $key ) {
		$p    = get_post( $id );
		$type = $p->post_type;
		if ( 'publish' !== $p->post_status ) {
			$p              = clone $p;
			$p->post_status = 'publish';
			$p->filter      = 'sample';
		}
		$path = self::rel_path( (string) get_permalink( $p ) );
		if ( null !== $path ) {
			$this->paths[ $path ] = $key;
		}
		$this->paths[ '?' . ( 'page' === $type ? 'page_id' : 'p' ) . '=' . $id ] = $key;
	}

	/** A site address as "/about" ("" = the home page), or null when it is another site's. */
	private static function rel_path( $url ) {
		$home = preg_replace( '#^https?:#i', '', untrailingslashit( home_url() ) );
		$url  = preg_replace( '#^https?:#i', '', $url );
		return 0 === strpos( $url, $home ) ? untrailingslashit( substr( $url, strlen( $home ) ) ) : null;
	}

	private function collect_pages() {
		foreach ( array_map( 'intval', (array) $this->args['pages'] ) as $id ) {
			$p = get_post( $id );
			if ( $p && 'page' === $p->post_type && ! in_array( $p->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
				$this->pages[ $id ] = $this->key( '' !== $p->post_name ? $p->post_name : $p->post_title, $this->pages, 'page' );
			}
		}
		foreach ( $this->pages as $id => $key ) {
			$this->remember_path( $id, $key );
		}
	}

	private function collect_posts() {
		foreach ( self::post_types() as $type ) {
			foreach ( get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 50 ) ) as $p ) {
				$this->posts[ $p->ID ] = $this->key( $p->post_name, array_merge( $this->pages, $this->posts ), 'post' );
			}
		}
		foreach ( $this->posts as $id => $key ) {
			$this->remember_path( $id, $key );
		}
	}

	private function post_data( $id, $key ) {
		$p    = get_post( $id );
		$tree = json_decode( (string) fw_get_db_post_option( $id, 'page-builder/json' ), true );
		$tree = is_array( $tree ) ? $tree : array();
		$this->note_shortcodes( $tree );
		if ( ! $tree && preg_match_all( '/\[([a-z][a-z0-9_-]*)/', $p->post_content, $m ) ) {
			$this->tags += array_fill_keys( $m[1], true );
		}

		// The page's own settings (hide title, transparent header…), minus what cannot travel.
		$opts = get_post_meta( $id, 'fw_options', true );
		$keep = array();
		foreach ( is_array( $opts ) ? array_keys( $opts ) : array() as $k ) {
			if ( ! is_string( $k ) || in_array( $k, array( 'page-builder', 'header_preset', 'footer_preset' ), true ) ) {
				continue;
			}
			$keep[ $k ] = $this->clean( fw_get_db_post_option( $id, $k ), $k );
		}

		$out = array(
			'slug'    => $p->post_name,
			'excerpt' => $p->post_excerpt,
			'content' => $tree ? '' : $this->clean( $p->post_content ),
			'builder' => $tree ? $this->clean( $tree ) : null,
			'options' => $keep,
		);
		if ( 'page' === $p->post_type ) {
			$out['template'] = (string) get_post_meta( $id, '_wp_page_template', true );
			$out['order']    = (int) $p->menu_order;
			$out['parent']   = $this->pages[ (int) $p->post_parent ] ?? '';
			if ( 'page' === get_option( 'show_on_front' ) ) {
				$out['front'] = (int) get_option( 'page_on_front' ) === $id;
				$out['blog']  = (int) get_option( 'page_for_posts' ) === $id;
			}
		} elseif ( isset( $this->posts[ $id ] ) ) {
			$out['type']  = $p->post_type;
			$out['date']  = $p->post_date;
			$out['terms'] = array();
			foreach ( get_object_taxonomies( $p->post_type, 'objects' ) as $tax ) {
				if ( ! $tax->public || 'post_format' === $tax->name ) {
					continue;
				}
				$terms = wp_get_object_terms( $id, $tax->name );
				foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
					$out['terms'][ $tax->name ][] = array( 'name' => $t->name, 'slug' => $t->slug );
				}
			}
		}
		$thumb = (int) get_post_thumbnail_id( $id );
		if ( $thumb ) {
			$out['featured'] = $this->attachment( $thumb );
		}
		return array( 'key' => $key, 'title' => $p->post_title ) + array_filter( $out, function ( $v ) {
			return null !== $v && '' !== $v && array() !== $v && false !== $v;
		} );
	}

	private function look_data( $look, $header ) {
		$out = array( 'settings' => array(), 'header' => array() );
		$all = fw_get_db_settings_option();
		$all = is_array( $all ) ? $all : array();
		foreach ( $all as $k => $v ) {
			if ( FW_Template_Library_Package::setting_stays( $k, $v ) ) {
				continue;
			}
			$chrome = FW_Template_Library_Package::setting_is_chrome( $k );
			if ( $chrome ? ! $header : ! $look ) {
				continue;
			}
			$out[ $chrome ? 'header' : 'settings' ][ $k ] = $this->clean( $v, $k );
		}
		if ( $look && ! empty( $all['custom_fonts'] ) ) {
			$this->warnings[] = __( 'Uploaded fonts are not included. Add them to the new site under Theme Settings → Typography.', 'fw' );
		}
		return array_filter( $out );
	}

	private function theme_builder_data() {
		if ( ! class_exists( 'FW_Theme_Builder_Seeder' ) || ! post_type_exists( 'up_template' ) ) {
			return array();
		}
		$out = array();
		foreach ( get_posts( array( 'post_type' => 'up_template', 'post_status' => 'publish', 'numberposts' => 100 ) ) as $t ) {
			$d = FW_Theme_Builder_Seeder::export_template( $t->ID );
			if ( ! $d || ! array_filter( array( $d['header'], $d['body'], $d['footer'] ) ) ) {
				continue; // nothing in it
			}
			foreach ( array( 'header', 'body', 'footer' ) as $part ) {
				if ( is_array( $d[ $part ] ) ) {
					$this->note_shortcodes( $d[ $part ] );
				}
			}
			// Conditions that name pages: keep the ones in the package.
			$conditions = $d['conditions'];
			unset( $d['conditions'] );
			foreach ( array( 'use_on', 'exclude_from' ) as $list ) {
				foreach ( $conditions[ $list ] as $i => $rule ) {
					if ( ! $rule['ids'] ) {
						continue;
					}
					$conditions[ $list ][ $i ]['ids']   = array();
					$conditions[ $list ][ $i ]['pages'] = array_values( array_intersect_key( $this->pages, array_flip( $rule['ids'] ) ) );
				}
			}
			$out[] = array( 'conditions' => $conditions ) + $this->clean( $d );
			$this->used['theme-builder'] = true;
		}
		return $out;
	}

	private function menu_data( $id, $key ) {
		$menu  = wp_get_nav_menu_object( $id );
		$items = array();
		$index = array();
		$mm    = 'fw:ext:mm:io:' . basename( get_template() ); // the Mega Menu's per-item settings
		foreach ( (array) wp_get_nav_menu_items( $id, array( 'post_status' => 'publish' ) ) as $it ) {
			$index[ $it->ID ] = count( $items );
			$row = array(
				'title'   => $it->title,
				'url'     => $this->clean( (string) $it->url ),
				'parent'  => $index[ (int) $it->menu_item_parent ] ?? -1,
				'target'  => $it->target,
				'classes' => implode( ' ', array_filter( (array) $it->classes ) ),
				'desc'    => $it->description,
				'attr'    => $it->attr_title,
				'xfn'     => $it->xfn,
			);
			$obj = 'post_type' === $it->type ? ( $this->pages[ (int) $it->object_id ] ?? ( $this->posts[ (int) $it->object_id ] ?? '' ) ) : '';
			if ( '' !== $obj ) {
				$row['page'] = $obj;
				unset( $row['url'] );
			}
			$mega = get_post_meta( $it->ID, 'mega-menu', true );
			if ( is_array( $mega ) && array_filter( $mega ) ) {
				$row['mega'] = $this->clean( array_filter( $mega ) );
				$this->used['megamenu'] = true;
			}
			$mega_options = get_post_meta( $it->ID, $mm, true );
			if ( is_array( $mega_options ) && $mega_options ) {
				$row['mega_options'] = $this->clean( $mega_options );
			}
			$items[] = array_filter( $row, function ( $v ) {
				return '' !== $v && null !== $v && -1 !== $v;
			} );
		}
		$locations = array_keys( get_nav_menu_locations(), $id, false );
		return array( 'key' => $key, 'name' => $menu->name, 'locations' => $locations, 'items' => $items );
	}

	private function form_data( $id, $key ) {
		$this->used['forms'] = true;
		$def  = FW_Forms_Library::definition( $id );
		$data = $def ? FW_Forms_Library::export_shape( $def ) : array( 'fields' => array(), 'settings' => array() );
		// Where entries go, and what they are sent to, belongs to the site.
		foreach ( array_keys( $data['settings'] ) as $k ) {
			if ( self::form_private( (string) $k ) ) {
				unset( $data['settings'][ $k ] );
			}
		}
		return array( 'key' => $key, 'title' => get_the_title( $id ) ) + $this->clean( $data );
	}

	/** One thing of a record type, with the meta that travels. */
	private function record_data( $type, $id, $key ) {
		$t = $this->record_types()[ $type ];
		$p = get_post( $id );
		if ( '' !== $t['extension'] ) {
			$this->used[ $t['extension'] ] = true;
		}
		$meta = array();
		foreach ( $t['meta'] as $mk ) {
			$mv = get_post_meta( $id, $mk, true );
			if ( '' === $mv || null === $mv || false === $mv ) {
				continue;
			}
			if ( is_array( $mv ) ) {
				foreach ( $t['private'] as $pk ) {
					unset( $mv[ $pk ] );
				}
			}
			$meta[ $mk ] = $this->clean( $mv );
		}
		return array_filter( array(
			'type'    => $type,
			'key'     => $key,
			'title'   => $p->post_title,
			'slug'    => $p->post_name,
			'content' => (string) $this->clean( $p->post_content ),
			'excerpt' => (string) $this->clean( $p->post_excerpt ),
			'order'   => (int) $p->menu_order,
			'meta'    => $meta,
		), function ( $v ) {
			return '' !== $v && array() !== $v && 0 !== $v;
		} ) + array( 'type' => $type, 'key' => $key );
	}

	private function record_types() {
		if ( null === $this->rtypes ) {
			$this->rtypes = FW_Template_Library_Package::record_types();
		}
		return $this->rtypes;
	}

	/** The type a setting under this key points at (by one id, or by its keys), if it is one of those. */
	private function record_type_for( $key, $how, $id = 0 ) {
		foreach ( $this->record_types() as $type => $t ) {
			if ( in_array( $key, $t[ $how ], true ) && ( ! $id || $this->is_record( $type, $id ) ) ) {
				return $type;
			}
		}
		return '';
	}

	private function is_record( $type, $id ) {
		$p = get_post( (int) $id );
		return $p && $type === $p->post_type && 'publish' === $p->post_status;
	}

	/** The token for one record, giving it a key the first time. */
	private function record( $type, $id ) {
		$taken = $this->records[ $type ] ?? array();
		if ( ! isset( $taken[ $id ] ) ) {
			$p                               = get_post( $id );
			$this->records[ $type ][ $id ] = $this->key( '' !== $p->post_name ? $p->post_name : $p->post_title, $taken, 'item' );
		}
		return FW_Template_Library_Package::token( 'rec', $type . '.' . $this->records[ $type ][ $id ] );
	}

	/** Every element a builder tree uses. */
	private function note_shortcodes( array $tree ) {
		foreach ( $tree as $k => $v ) {
			if ( is_array( $v ) ) {
				if ( 'atts' === $k && empty( $this->used['animation-engine'] ) && self::has_effect( $v ) ) {
					$this->used['animation-engine'] = true;
				}
				$this->note_shortcodes( $v );
			} elseif ( ( 'shortcode' === $k || 'type' === $k ) && is_string( $v ) && preg_match( '/^[a-z][a-z0-9_-]*$/', $v ) ) {
				$this->tags[ $v ] = true;
			}
		}
	}

	/**
	 * The options the Animation Engine adds to ordinary elements, so a page can need it without using any
	 * of its own elements.
	 *
	 * @return array option id => option type
	 */
	private static function effect_options() {
		static $found = null;
		if ( null === $found ) {
			$found   = array();
			$section = apply_filters( 'fw_shortcode_get_options', array( 'tab_animation' => array( 'options' => array( 'animation_stack' => array( 'options' => array() ) ) ) ), 'section' );
			$collect = function ( $options ) use ( &$collect, &$found ) {
				foreach ( (array) $options as $id => $o ) {
					$type = is_array( $o ) && isset( $o['type'] ) ? $o['type'] : '';
					if ( in_array( $type, array( 'group', 'tab', 'box' ), true ) ) {
						$collect( $o['options'] ?? array() );
					} elseif ( 'multi-picker' === $type || 'switch' === $type ) {
						$found[ $id ] = $type;
					}
				}
			};
			$collect( apply_filters( 'sc_animation_fields', array() ) );
			$collect( $section['tab_animation']['options']['animation_stack']['options'] ?? array() );
		}
		return $found;
	}

	/** Whether an element's saved values turn one of those effects on. */
	private static function has_effect( array $atts ) {
		foreach ( array_intersect_key( $atts, self::effect_options() ) as $v ) {
			$v = is_array( $v ) ? reset( $v ) : $v;
			if ( is_string( $v ) && ! in_array( $v, array( '', 'none', 'off', 'no' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private function extensions_used( array $out ) {
		$sc = fw_ext( 'shortcodes' );
		foreach ( array_keys( $this->tags ) as $tag ) {
			$s = $sc ? $sc->get_shortcode( str_replace( '-', '_', $tag ) ) : null;
			if ( $s && preg_match_all( '#/extensions/([a-z0-9-]+)(?=/)#', wp_normalize_path( $s->get_declared_path() ) . '/', $m ) ) {
				$this->used[ end( $m[1] ) ] = true;
			}
			// A download from the Shortcodes Library lives among the shortcodes, but may belong to another extension.
			if ( $s && class_exists( 'FW_Shortcodes_Addons' ) && method_exists( 'FW_Shortcodes_Addons', 'needs' ) && FW_Shortcodes_Addons::is_addon( $s->get_declared_path() ) ) {
				$this->used += array_fill_keys( array_keys( FW_Shortcodes_Addons::needs( $s->get_declared_path() )['extensions'] ), true );
			}
		}
		if ( ! empty( $out['snippets'] ) ) {
			$this->used['snippets'] = true;
		}
		$this->used['shortcodes']   = true;
		$this->used['page-builder'] = true;
		$names = array_keys( array_intersect_key( $this->used, fw()->extensions->get_all() ) );
		sort( $names );
		return $names;
	}

	private function warn_about( array $out ) {
		$all = (string) wp_json_encode( $out, JSON_UNESCAPED_SLASHES );
		if ( preg_match( '#uploads/(?:sites/\d+/)?unysonplus(?:-|/)(?:scenes|lottie|rive)#', str_replace( '\\', '', $all ) ) ) {
			$this->warnings[] = __( 'Some pages show a Kinetic Scene, Lottie or Rive animation. Those files are not included: upload them again on the new site.', 'fw' );
		}
		if ( is_child_theme() ) {
			$this->warnings[] = __( 'This site uses a child theme. Its own CSS and code are not included, so anything styled there will look plain on another site.', 'fw' );
		}
		if ( $this->pages && empty( $out['look']['settings'] ) ) {
			$this->warnings[] = __( 'The look (colours, fonts, presets) is not included: the pages will take on the look of the site they are imported into.', 'fw' );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Making values portable
	 * ------------------------------------------------------------------ */

	/**
	 * @param mixed      $v
	 * @param string|int $key the array key $v sits under
	 */
	private function clean( $v, $key = '' ) {
		if ( is_array( $v ) ) {
			foreach ( array( 'attachment_id', 'attachment-id' ) as $ak ) {
				if ( isset( $v[ $ak ] ) && is_scalar( $v[ $ak ] ) && (int) $v[ $ak ] > 0 ) {
					$url  = isset( $v['url'] ) && is_string( $v['url'] ) ? $v['url'] : '';
					$mine = '' === $url || preg_match( '~^' . $this->re_home . '~i', $url ) || preg_match( '~^/[^/]~', $url );
					$file = $mine || $this->moved( (int) $v[ $ak ], $url ) ? $this->attachment( (int) $v[ $ak ] ) : '';
					if ( ! $mine && '' !== $file ) {
						$v['url'] = FW_Template_Library_Package::token( 'media', $file );
					}
					$v[ $ak ] = '' !== $file ? FW_Template_Library_Package::token( 'att', $file ) : '';
				}
			}
			if ( isset( $v['shortcode'], $v['atts'] ) && is_array( $v['atts'] ) ) {
				$v['atts'] = $this->element( (string) $v['shortcode'], $v['atts'] );
			}
			// A setting keyed by ids ({ "17": true, "18": true }): the keys become tokens; ids of anything else go.
			$type = is_string( $key ) && '' !== $key ? $this->record_type_for( $key, 'keyed' ) : '';
			if ( '' !== $type ) {
				$keyed = array();
				foreach ( $v as $k => $x ) {
					if ( ! ctype_digit( (string) $k ) ) {
						$keyed[ $k ] = $x;
					} elseif ( $this->is_record( $type, (int) $k ) ) {
						$keyed[ $this->record( $type, (int) $k ) ] = $x;
					}
				}
				$v = $keyed;
			}
			foreach ( $v as $k => $x ) {
				$v[ $k ] = $this->clean( $x, $k );
			}
			return $v;
		}

		$key = (string) $key;

		// Ids of things that travel with the package.
		if ( is_scalar( $v ) && ! is_bool( $v ) && ctype_digit( (string) $v ) && (int) $v > 0 ) {
			$id = (int) $v;
			if ( 'library_form' === $key && 'fw_form' === get_post_type( $id ) && class_exists( 'FW_Forms_Library' ) ) {
				if ( ! isset( $this->forms[ $id ] ) ) {
					$this->forms[ $id ] = $this->key( get_the_title( $id ), $this->forms, 'form' );
				}
				return FW_Template_Library_Package::token( 'form', $this->forms[ $id ] );
			}
			if ( 'snippet_id' === $key && 'snippet' === get_post_type( $id ) ) {
				return FW_Template_Library_Package::token( 'snippet', $this->snippet( $id ) );
			}
			if ( 'menu_id' === $key && is_nav_menu( $id ) ) {
				return isset( $this->menus[ $id ] ) ? FW_Template_Library_Package::token( 'menu', $this->menus[ $id ] ) : '';
			}
			if ( 'builder_post_id' === $key ) {
				return '';
			}
			$type = '' !== $key ? $this->record_type_for( $key, 'ids', $id ) : '';
			if ( '' !== $type ) {
				return $this->record( $type, $id );
			}
		}
		if ( ! is_string( $v ) || '' === $v ) {
			return $v;
		}
		// A form set up on a page keeps its fields as JSON text: read it when it holds a record's id.
		if ( 'json' === $key && $this->mentions_records( $v ) ) {
			$data = json_decode( $v, true );
			if ( is_array( $data ) ) {
				$json = wp_json_encode( $this->clean( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( is_string( $json ) ) {
					return $json;
				}
			}
		}
		// Form recipients stay home: on the new site the form goes to that site's admin address.
		if ( in_array( $key, array( 'email_to', 'email_cc', 'email_bcc' ), true ) ) {
			return '';
		}
		return $this->clean_string( $v );
	}

	private function mentions_records( $s ) {
		foreach ( $this->record_types() as $t ) {
			foreach ( array_merge( $t['ids'], $t['keyed'] ) as $k ) {
				if ( false !== strpos( $s, '"' . $k . '":' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** What only a certain element's settings hold. */
	private function element( $shortcode, array $atts ) {
		$shortcode = str_replace( '-', '_', $shortcode );

		// The Snippet and Component elements: { <picker>: { <field>: "12", "12": { that snippet's own fields } } },
		// or, in older pages, a plain id.
		if ( 'snippet' === $shortcode || 'component' === $shortcode ) {
			if ( isset( $atts['id'] ) && 'snippet' === get_post_type( (int) $atts['id'] ) ) {
				$atts['id'] = FW_Template_Library_Package::token( 'snippet', $this->snippet( (int) $atts['id'] ) );
			}
			foreach ( $atts as $name => $pick ) {
				foreach ( is_array( $pick ) ? $pick : array() as $field => $id ) {
					if ( is_scalar( $id ) && ctype_digit( (string) $id ) && in_array( $field, array( 'snippet', 'component', 'id' ), true ) && 'snippet' === get_post_type( (int) $id ) ) {
						$token            = FW_Template_Library_Package::token( 'snippet', $this->snippet( (int) $id ) );
						$own              = isset( $pick[ $id ] ) ? $pick[ $id ] : null;
						$atts[ $name ]    = array( $field => $token ) + ( null !== $own ? array( $token => $own ) : array() );
						break;
					}
				}
			}
		}

		// Category ids an extension's element keeps (Products: "these categories") travel by their slug.
		foreach ( FW_Template_Library_Package::data_parts() as $part ) {
			foreach ( (array) ( $part['terms'][ $shortcode ] ?? array() ) as $att => $tax ) {
				if ( ! isset( $atts[ $att ] ) || ! is_string( $tax ) ) {
					continue;
				}
				$list  = is_array( $atts[ $att ] ) ? $atts[ $att ] : explode( ',', (string) $atts[ $att ] );
				$token = array();
				foreach ( $list as $tid ) {
					$t = is_scalar( $tid ) && ctype_digit( trim( (string) $tid ) ) ? get_term( (int) $tid, $tax ) : null;
					if ( $t && ! is_wp_error( $t ) && preg_match( '/^[A-Za-z0-9._-]+$/', $t->slug ) ) {
						$token[] = FW_Template_Library_Package::token( 'term', $tax . '.' . $t->slug );
					}
				}
				$atts[ $att ] = is_array( $atts[ $att ] ) ? $token : implode( ',', $token );
			}
		}

		// Post ids an extension's element keeps (Product Form: "these products") travel by type and slug.
		foreach ( FW_Template_Library_Package::data_parts() as $part ) {
			foreach ( (array) ( $part['posts'][ $shortcode ] ?? array() ) as $att => $type ) {
				if ( ! isset( $atts[ $att ] ) || ! is_string( $type ) ) {
					continue;
				}
				$list  = is_array( $atts[ $att ] ) ? $atts[ $att ] : explode( ',', (string) $atts[ $att ] );
				$token = array();
				foreach ( $list as $pid ) {
					$p = is_scalar( $pid ) && ctype_digit( trim( (string) $pid ) ) ? get_post( (int) $pid ) : null;
					if ( $p && $type === $p->post_type && preg_match( '/^[A-Za-z0-9._-]+$/', $p->post_name ) ) {
						$token[] = FW_Template_Library_Package::token( 'post', $type . '.' . $p->post_name );
					}
				}
				$atts[ $att ] = is_array( $atts[ $att ] ) ? $token : implode( ',', $token );
			}
		}

		// A form set up on the page itself: who gets the entries, and the services they go to, stay home.
		if ( 'contact_form' === $shortcode ) {
			foreach ( array_keys( $atts ) as $k ) {
				if ( self::form_private( (string) $k ) ) {
					unset( $atts[ $k ] );
				}
			}
		}
		return $atts;
	}

	/** Form settings that belong to the site: recipients, integrations and their keys, its own pages. */
	private static function form_private( $key ) {
		return 0 === strpos( $key, 'action_' ) || in_array( $key, array( 'email_to', 'email_cc', 'email_bcc', 'email_routes', 'extra_notifications', 'confirmation_page', 'confirmation_routes', 'views_approvers' ), true );
	}

	/** Is this one of our photos, saved under an address the site has since moved from? */
	private function moved( $id, $url ) {
		return 'attachment' === get_post_type( $id ) && wp_basename( (string) wp_get_attachment_url( $id ) ) === wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	}

	private function snippet( $id ) {
		if ( ! isset( $this->snippets[ $id ] ) ) {
			$this->snippets[ $id ] = $this->key( get_the_title( $id ), $this->snippets, 'snippet' );
		}
		return $this->snippets[ $id ];
	}

	private function clean_string( $s ) {
		// Text that is JSON itself (a form's fields, a nested builder) also holds ids.
		if ( false !== strpos( $s, 'attachment' ) && ( '{' === $s[0] || '[' === $s[0] ) ) {
			$s = preg_replace_callback( '~("attachment[_-]id"\s*:\s*)"?(\d+)"?~', function ( $m ) {
				$file = $this->attachment( (int) $m[2] );
				return $m[1] . '"' . ( '' !== $file ? FW_Template_Library_Package::token( 'att', $file ) : '' ) . '"';
			}, $s );
		}
		if ( false !== strpos( $s, '[snippet' ) ) {
			$s = preg_replace_callback( '~(\[snippet\b[^\]]*?\bid=\\\\*["\']?)(\d+)~', function ( $m ) {
				return 'snippet' === get_post_type( (int) $m[2] ) ? $m[1] . FW_Template_Library_Package::token( 'snippet', $this->snippet( (int) $m[2] ) ) : $m[0];
			}, $s );
		}

		// Nothing that could be an address: done.
		if ( false === strpos( $s, '/' ) ) {
			return $s;
		}

		$ext = implode( '|', FW_Template_Library_Package::MEDIA_EXT ) . '|' . FW_Template_Library_Package::FRAMES_EXT;
		$seg = '(?:\\\\*/[^\s"\'()<>,;|?#&\\\\/]+)+';

		// 1. Files of this site, with their full address.
		$s = preg_replace_callback( '~' . $this->re_home . '(' . $seg . '\.(?:' . $ext . '))(?![A-Za-z0-9._/-])~i', function ( $m ) {
			return $this->file_token( $m[1], $m[0] );
		}, $s );

		// 2. The same, from the site's root ("/wp-content/uploads/…").
		$root = str_replace( '/', '\\\\*/', preg_quote( untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ), '~' ) );
		$s    = preg_replace_callback( '~(^|["\'(=\s])' . $root . '(\\\\*/wp-content' . $seg . '\.(?:' . $ext . '))(?![A-Za-z0-9._/-])~i', function ( $m ) {
			return $m[1] . $this->file_token( $m[2], substr( $m[0], strlen( $m[1] ) ) );
		}, $s );

		// 3. Links to pages of this site, and any other address on it.
		$s = preg_replace_callback( '~' . $this->re_home . '(?![A-Za-z0-9._:@-])((?:\\\\*/[^\s"\'<>()\\\\/?#]*)*)(\?[^\s"\'<>()#\\\\]*)?~i', function ( $m ) {
			$n    = preg_match( '~(\\\\*)/~', $m[0], $sl ) ? strlen( $sl[1] ) : 0;
			$path = untrailingslashit( str_replace( '\\', '', $m[1] ) );
			$q    = $m[2] ?? '';
			if ( preg_match( '~/uploads/(?:sites/\d+/)?(?!sites/|unysonplus[/-]).*\.[a-z0-9]{2,5}$~i', $path ) ) {
				$this->left_out( rawurldecode( $path ) );
			}
			if ( '' === $path && isset( $this->paths[ $q ] ) && '' !== $q ) {
				return FW_Template_Library_Package::token( 'page', $this->paths[ $q ], $n );
			}
			if ( isset( $this->paths[ $path ] ) && '' !== $m[1] ) {
				return FW_Template_Library_Package::token( 'page', $this->paths[ $path ], $n ) . $q;
			}
			return FW_Template_Library_Package::token( 'home', '', $n ) . $m[1] . $q;
		}, $s );

		// 4. Links written from the root: "/about/" as a whole value, or href="/about/" inside text. (On a site in a
		// folder, also without the folder: such a link was meant for this site.)
		return preg_replace_callback( '~(^|\bhref=\\\\*["\'])(?:' . $root . ')?((?:\\\\*/[A-Za-z0-9_%.-]+)+(?:\\\\*/)?)(?=$|[#?"\'\\\\])~', function ( $m ) {
			$path = untrailingslashit( str_replace( '\\', '', $m[2] ) );
			if ( ! isset( $this->paths[ $path ] ) ) {
				return $m[0];
			}
			$n = preg_match( '~(\\\\*)/~', $m[2], $sl ) ? strlen( $sl[1] ) : 0;
			return $m[1] . FW_Template_Library_Package::token( 'page', $this->paths[ $path ], $n );
		}, $s );
	}

	/** The token for a file of this site, or its address made portable when the file cannot travel. */
	private function file_token( $path, $whole ) {
		$n   = preg_match( '~(\\\\*)/~', $whole, $sl ) ? strlen( $sl[1] ) : 0;
		$rel = rawurldecode( str_replace( '\\', '', $path ) );
		list( $file, $size ) = $this->file_for( $rel );
		return '' !== $file
			? FW_Template_Library_Package::token( 'media', $file, $n, $size )
			: FW_Template_Library_Package::token( 'home', '', $n ) . $path;
	}

	/** @return array( file name in the zip | '', size ) */
	private function file_for( $rel ) {
		$up    = wp_upload_dir();
		$base  = (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH );
		$home  = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$ubase = '' !== $home && 0 === strpos( $base, $home ) ? substr( $base, strlen( $home ) ) : $base;

		if ( false !== strpos( $rel, '..' ) ) {
			return array( '', '' );
		}
		if ( 0 === strpos( $rel, $ubase . '/' ) ) {
			$sub = substr( $rel, strlen( $ubase ) + 1 );
			if ( preg_match( '#^unysonplus(/|-)#', $sub ) ) {
				return array( '', '' ); // generated files
			}
			$size = '';
			$id   = $this->attachment_by_file( $sub );
			if ( ! $id && preg_match( '#^(.*)-(\d+x\d+)(\.[a-z0-9]+)$#i', $sub, $m ) ) {
				$id   = $this->attachment_by_file( $m[1] . $m[3] );
				$id   = $id ? $id : $this->attachment_by_file( $m[1] . '-scaled' . $m[3] );
				$size = $m[2];
			}
			if ( ! $id && preg_match( '#^(.*)(\.[a-z0-9]+)$#i', $sub, $m ) ) {
				$id   = $this->attachment_by_file( $m[1] . '-scaled' . $m[2] ); // the original of a scaled photo
				$size = '';
			}
			if ( $id ) {
				return array( $this->attachment( $id ), $size );
			}
			return array( $this->add_file( $up['basedir'] . '/' . $sub ), '' );
		}

		// Pictures the child theme ships (the parent theme's are on every site already).
		if ( is_child_theme() ) {
			$tbase = substr( (string) wp_parse_url( get_stylesheet_directory_uri(), PHP_URL_PATH ), strlen( $home ) );
			if ( 0 === strpos( $rel, $tbase . '/' ) ) {
				return array( $this->add_file( get_stylesheet_directory() . substr( $rel, strlen( $tbase ) ) ), '' );
			}
		}
		return array( '', '' );
	}

	private function attachment_by_file( $sub ) {
		global $wpdb;
		static $cache = array();
		if ( ! isset( $cache[ $sub ] ) ) {
			$cache[ $sub ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' WHERE m.meta_key = '_wp_attached_file' AND m.meta_value = %s LIMIT 1", $sub ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $cache[ $sub ];
	}

	/** Put a Media Library file in the package. @return string its name there ('' = it cannot travel) */
	private function attachment( $id ) {
		if ( ! isset( $this->ids[ $id ] ) ) {
			$path = 'attachment' === get_post_type( $id ) ? (string) get_attached_file( $id ) : '';
			$file = '' !== $path ? $this->add_file( $path ) : '';
			if ( '' !== $file ) {
				$p = get_post( $id );
				$this->media[ $file ]['title']   = $p->post_title;
				$this->media[ $file ]['alt']     = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
				$this->media[ $file ]['caption'] = $p->post_excerpt;
			}
			$this->ids[ $id ] = $file;
		}
		return $this->ids[ $id ];
	}

	/** Say that a file stays behind because of its type. */
	private function left_out( $path ) {
		$this->warnings[] = sprintf( __( '%s was left out: a Starter Site carries pictures, videos, sounds and .zip files of animation frames only. Upload it again on the new site.', 'fw' ), wp_basename( $path ) );
	}

	private function add_file( $path ) {
		$path = wp_normalize_path( $path );
		if ( isset( $this->by_path[ $path ] ) ) {
			return $this->by_path[ $path ];
		}
		$this->by_path[ $path ] = '';
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$zips = FW_Template_Library_Package::FRAMES_EXT === $ext;
		if ( ! $zips && ! in_array( $ext, FW_Template_Library_Package::MEDIA_EXT, true ) ) {
			$this->left_out( $path );
			return '';
		}
		if ( ! is_file( $path ) || filesize( $path ) > FW_Template_Library_Package::MAX_MEDIA ) {
			$this->warnings[] = sprintf( __( 'A file is missing or too large, so it was left out: %s', 'fw' ), wp_basename( $path ) );
			return '';
		}
		$why = $zips ? FW_Template_Library_Package::frames_error( $path ) : '';
		if ( '' !== $why ) {
			$this->warnings[] = sprintf( __( '%1$s was left out: %2$s A .zip travels only when everything in it is a picture (frames of an animation).', 'fw' ), wp_basename( $path ), $why );
			return '';
		}
		$stem = trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', remove_accents( pathinfo( $path, PATHINFO_FILENAME ) ) ), '-' );
		$stem = '' !== $stem ? substr( $stem, 0, 80 ) : 'file';
		$name = $stem . '.' . $ext;
		for ( $i = 2; isset( $this->media[ $name ] ); $i++ ) {
			$name = $stem . '-' . $i . '.' . $ext;
		}
		$this->media[ $name ]   = array( 'path' => $path, 'title' => '', 'alt' => '', 'caption' => '' );
		$this->by_path[ $path ] = $name;
		return $name;
	}
}

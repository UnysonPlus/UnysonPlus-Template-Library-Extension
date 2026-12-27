<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Starter Sites — import: puts a package (FW_Template_Library_Package) on this site, and undo.
 *
 * Nothing on the site is ever overwritten: pages, posts, forms, snippets, menus and photos are always
 * added as new ones (a page whose address is taken gets WordPress's own "-2"). The one thing an import
 * replaces is Theme Settings, and only when the person ticks the look or the header & footer; what was
 * there before is kept in the undo record.
 *
 * "Start fresh" is for a new site: pages go live, the package's home page becomes the home page, its
 * menus take their places, its Theme Builder layouts are switched on, and WordPress's untouched sample
 * content goes to the Trash.
 *
 * The work is a JOB run in short steps (one AJAX request each), so a slow host never times out. Its state
 * is saved after every item, so a step that dies half way can be run again, or undone.
 */
class FW_Template_Library_Import {

	const RECORDS     = 'fw_starter_site_imports'; // the undo records
	const JOB         = 'fw_starter_job_';
	const KEEP        = 10;
	const SOURCE_META = '_fw_starter_site';

	/* ------------------------------------------------------------------ *
	 * Looking at a package
	 * ------------------------------------------------------------------ */

	/**
	 * What a waiting package holds, for the preview. Changes nothing.
	 *
	 * @param string $id
	 * @return array|WP_Error
	 */
	public static function inspect( $id ) {
		$path = FW_Template_Library_Package::path( $id );
		if ( '' === $path || ! is_file( $path ) ) {
			return new WP_Error( 'upk_gone', __( 'That upload is no longer on the server. Upload the .zip again.', 'fw' ) );
		}
		$pk = FW_Template_Library_Package::open( $path );
		if ( is_wp_error( $pk ) ) {
			return $pk;
		}
		$m    = $pk->json( 'manifest' );
		$look = $pk->json( 'look' );

		$pages = array();
		foreach ( $pk->json( 'pages' ) as $p ) {
			if ( is_array( $p ) && ! empty( $p['key'] ) ) {
				$pages[] = array(
					'key'   => (string) $p['key'],
					'title' => html_entity_decode( sanitize_text_field( (string) ( $p['title'] ?? $p['key'] ) ), ENT_QUOTES, 'UTF-8' ),
					'front' => ! empty( $p['front'] ),
					'taken' => ! empty( $p['slug'] ) && null !== get_page_by_path( sanitize_title( $p['slug'] ) ),
				);
			}
		}

		// Custom code in the package: worth saying before it goes on a site.
		$code = '';
		foreach ( FW_Template_Library_Package::PARTS as $part ) {
			$code .= $pk->raw( $part );
		}
		$has_code = (bool) preg_match( '#<script\b|<\\\\?/script|"(?:page_)?custom_js"\s*:\s*"[^"]|javascript:#i', $code );

		// Extensions it uses that are not on here.
		$need    = array();
		$active  = fw()->extensions->get_all();
		$manager = fw()->extensions->manager;
		$here    = $manager->get_installed_extensions();
		foreach ( (array) ( $m['requires']['extensions'] ?? array() ) as $slug ) {
			$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';
			if ( '' === $slug || isset( $active[ $slug ] ) ) {
				continue;
			}
			$need[] = array(
				'slug'      => $slug,
				'name'      => (string) $manager->get_extension_title( $slug ),
				'installed' => isset( $here[ $slug ] ),
			);
		}

		// Elements it uses that are downloads from the Shortcodes Library and are not here: the import fetches them.
		$elements = array();
		foreach ( self::missing_elements( $pk ) as $slug => $e ) {
			$elements[] = array( 'slug' => $slug, 'name' => $e['title'], 'size' => $e['size'] );
		}

		$notes = array();
		$made  = (string) ( $m['requires']['unysonplus'] ?? '' );
		if ( '' !== $made && version_compare( fw()->manifest->get_version(), $made, '<' ) ) {
			$notes[] = sprintf( __( 'It was made with Unyson+ %1$s; this site has %2$s. Update Unyson+ first if something looks wrong.', 'fw' ), sanitize_text_field( $made ), fw()->manifest->get_version() );
		}
		if ( $look && ! FW_Template_Library_Package::theme_ready() ) {
			$notes[] = __( 'Its look needs the Unyson+ theme, which is not the active theme here. Activate the theme first to import the look and the header & footer.', 'fw' );
		}
		$parts = FW_Template_Library_Package::data_parts();
		foreach ( $pk->json( 'data' ) as $name => $data ) {
			if ( ! is_string( $name ) || ! is_array( $data ) ) {
				continue;
			}
			if ( isset( $parts[ $name ] ) ) {
				$what    = is_callable( $parts[ $name ]['describe'] ) ? (string) call_user_func( $parts[ $name ]['describe'], $data ) : $parts[ $name ]['label'];
				$notes[] = sprintf( __( 'It also brings %s, added with the pages.', 'fw' ), $what );
			} else {
				$notes[] = sprintf( __( 'It also brings content for an extension that is not active here (%s). Switch on the extensions it needs to bring it too.', 'fw' ), sanitize_text_field( $name ) );
			}
		}
		if ( $has_code ) {
			$notes[] = __( 'It contains custom code (JavaScript). Import it only if you trust where it came from.', 'fw' );
		}

		$ready = FW_Template_Library_Package::theme_ready();
		$out   = array(
			'job'         => $id,
			'title'       => sanitize_text_field( (string) ( $m['title'] ?? '' ) ),
			'description' => sanitize_textarea_field( (string) ( $m['description'] ?? '' ) ),
			'version'     => sanitize_text_field( (string) ( $m['version'] ?? '' ) ),
			'created'     => sanitize_text_field( (string) ( $m['created'] ?? '' ) ),
			'pages'       => $pages,
			'has'         => array(
				'look'     => $ready && ! empty( $look['settings'] ),
				'header'   => ( $ready && ! empty( $look['header'] ) ) || ( $pk->json( 'theme-builder' ) && class_exists( 'FW_Theme_Builder_Seeder' ) ),
				'menus'    => count( $pk->json( 'menus' ) ),
				'forms'    => class_exists( 'FW_Forms_Library' ) ? count( $pk->json( 'forms' ) ) : 0,
				'snippets' => post_type_exists( 'snippet' ) ? count( $pk->json( 'snippets' ) ) : 0,
				'posts'    => count( $pk->json( 'posts' ) ),
				'photos'   => count( $pk->media() ),
			),
			'extensions'  => $need,
			'elements'    => $elements,
			'notes'       => $notes,
		);
		$pk->close();
		return $out;
	}

	/**
	 * The Shortcodes Library elements a package uses and this site does not have. Read from the pages and the
	 * other parts themselves, so it works for every package, however old.
	 *
	 * @param FW_Template_Library_Package $pk
	 * @return array slug => array( title, size )
	 */
	private static function missing_elements( $pk ) {
		if ( ! function_exists( 'upw_sc_lib_missing' ) ) {
			// Loaded only in wp-admin otherwise; an AI app imports through the REST API.
			$file = fw_ext( 'shortcodes' )->get_path( '/includes/library/installer.php' );
			if ( is_file( $file ) ) {
				require_once $file;
			}
			if ( ! function_exists( 'upw_sc_lib_missing' ) ) {
				return array();
			}
		}
		$tags = array();
		foreach ( FW_Template_Library_Package::PARTS as $part ) {
			if ( preg_match_all( '/\\\\*"shortcode\\\\*"\s*:\s*\\\\*"([a-z][a-z0-9_-]*)/', $pk->raw( $part ), $m ) ) {
				$tags = array_merge( $tags, $m[1] );
			}
		}
		return upw_sc_lib_missing( $tags );
	}

	/* ------------------------------------------------------------------ *
	 * The job
	 * ------------------------------------------------------------------ */

	/**
	 * Start (or continue) a job; runs for about $seconds and returns where it is.
	 *
	 * @param string     $id
	 * @param array|null $choices first call: { fresh, pages: string[], parts: string[] look|header|menus|forms|posts, status, extensions: string[] }
	 * @param int        $seconds
	 * @return array|WP_Error { done, label, percent, … }
	 */
	public static function run( $id, $choices = null, $seconds = 12 ) {
		$path = FW_Template_Library_Package::path( $id );
		if ( '' === $path || ! is_file( $path ) ) {
			return new WP_Error( 'upk_gone', __( 'That upload is no longer on the server. Upload the .zip again.', 'fw' ) );
		}
		// One request at a time: a step the browser gave up on may still be running here.
		$lock = 'fw_starter_lock_' . $id;
		if ( get_transient( $lock ) ) {
			return array( 'done' => false, 'wait' => true, 'label' => __( 'Still working…', 'fw' ) );
		}
		set_transient( $lock, 1, 3 * MINUTE_IN_SECONDS );
		// A step that dies (out of memory, out of time) must not leave the job locked.
		register_shutdown_function( function () use ( $lock ) {
			delete_transient( $lock );
		} );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		wp_raise_memory_limit( 'admin' );

		try {
			$out = self::work( $id, $path, $choices, $seconds );
		} catch ( \Throwable $e ) {
			$out = new WP_Error( 'upk_error', $e->getMessage() );
		}
		delete_transient( $lock );
		return $out;
	}

	private static function work( $id, $path, $choices, $seconds ) {
		$stop = microtime( true ) + $seconds;
		$pk   = FW_Template_Library_Package::open( $path );
		if ( is_wp_error( $pk ) ) {
			return $pk;
		}
		try {
			$out = self::advance( $id, $pk, $choices, $stop );
		} finally {
			$pk->close();
		}
		if ( ! is_wp_error( $out ) && $out['done'] ) {
			delete_option( self::JOB . $id );
			wp_delete_file( $path ); // after close(): Windows cannot delete an open file
		}
		return $out;
	}

	/** Run steps until $stop. The package stays open throughout: the closing summary reads it too. */
	private static function advance( $id, $pk, $choices, $stop ) {
		$job = get_option( self::JOB . $id );
		if ( ! is_array( $job ) ) {
			if ( null === $choices ) {
				return new WP_Error( 'upk_job', __( 'That import is already finished.', 'fw' ) );
			}
			$job = self::start( $id, $pk, $choices );
			if ( is_wp_error( $job ) ) {
				return $job;
			}
		}

		$self = new self( $id, $job, $pk );
		$done = false;
		try {
			while ( microtime( true ) < $stop ) {
				$step = $self->job['steps'][ $self->job['at'] ] ?? '';
				if ( '' === $step ) {
					$done = true;
					break;
				}
				$result = $self->{ 'step_' . $step }( $stop );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( $result ) {
					$self->job['at']++;
					$self->save();
					if ( in_array( $step, array( 'prepare', 'elements' ), true ) && $self->job['reload'] ) {
						$self->job['reload'] = false;
						break; // extensions and elements just added load with the next request
					}
				}
			}
		} finally {
			$self->save();
		}

		$out = array(
			'done'    => $done,
			'label'   => $self->label(),
			'percent' => $done ? 100 : $self->percent(),
		);
		if ( $done ) {
			$out['result'] = $self->result();
		}
		return $out;
	}

	/** @return array|WP_Error the new job */
	private static function start( $id, $pk, $choices ) {
		$pages = array_column( $pk->json( 'pages' ), 'key' );
		$parts = array_values( array_intersect( array( 'look', 'header', 'menus', 'forms', 'posts' ), (array) ( $choices['parts'] ?? array() ) ) );
		if ( ! FW_Template_Library_Package::theme_ready() ) {
			$parts = array_values( array_diff( $parts, array( 'look' ) ) );
		}
		$want = array_values( array_intersect( $pages, array_map( 'strval', (array) ( $choices['pages'] ?? array() ) ) ) );
		if ( ! $want && ! $parts ) {
			return new WP_Error( 'upk_choice', __( 'Choose at least one thing to import.', 'fw' ) );
		}
		$fresh = ! empty( $choices['fresh'] );
		$m     = $pk->json( 'manifest' );
		$exts  = array();
		foreach ( (array) ( $choices['extensions'] ?? array() ) as $slug ) {
			$exts[] = sanitize_key( $slug );
		}

		return array(
			'title'      => sanitize_text_field( (string) ( $m['title'] ?? '' ) ),
			'fresh'      => $fresh,
			'status'     => $fresh || 'publish' === ( $choices['status'] ?? '' ) ? 'publish' : 'draft',
			'pages'      => $want,
			'parts'      => $parts,
			'extensions' => array_values( array_intersect( $exts, (array) ( $m['requires']['extensions'] ?? array() ) ) ),
			'reload'     => false,
			'steps'      => array( 'prepare', 'elements', 'media', 'create', 'data', 'content', 'menus', 'look', 'layouts', 'finish' ),
			'at'         => 0,
			'cursor'     => 0,
			'total'      => 0,
			'map'        => array( 'media' => array(), 'page' => array(), 'form' => array(), 'snippet' => array(), 'menu' => array(), 'rec' => array() ),
			'warnings'   => array(),
			// Everything undo needs.
			'record'     => array(
				'id'       => $id,
				'title'    => sanitize_text_field( (string) ( $m['title'] ?? '' ) ),
				'date'     => time(),
				'user'     => get_current_user_id(),
				'fresh'    => $fresh,
				'finished' => false,
				'posts'    => array(), // id => post_modified_gmt when the import was done with it
				'media'    => array(), // ids
				'menus'    => array(), // term ids
				'terms'    => array(), // term id => taxonomy
				'settings' => array(), // key => array( before, hash of what the import wrote )
				'options'  => array(), // option => array( before, after )
				'places'   => array(), // menu location => array( before, after )
				'trashed'  => array(), // sample posts sent to the Trash
				'data'     => array(), // option => array( before, after ), written by an extension's data part
			),
		);
	}

	private $id;
	private $job;
	private $pk;
	private $cache = array();

	private function __construct( $id, array $job, $pk ) {
		$this->id  = $id;
		$this->job = $job;
		$this->pk  = $pk;
	}

	/** Save the job and, beside it, its undo record: an import that dies half way can still be undone. */
	private function save() {
		update_option( self::JOB . $this->id, $this->job, false );
		$all = get_option( self::RECORDS );
		$all = is_array( $all ) ? $all : array();
		unset( $all[ $this->id ] );
		$all = array( $this->id => $this->job['record'] ) + $all;
		update_option( self::RECORDS, array_slice( $all, 0, self::KEEP, true ), false );
	}

	private function has( $part ) {
		return in_array( $part, $this->job['parts'], true );
	}

	private function json( $part ) {
		if ( ! isset( $this->cache[ $part ] ) ) {
			$this->cache[ $part ] = $this->pk->json( $part );
		}
		return $this->cache[ $part ];
	}

	private function resolve( $v ) {
		return self::safe( FW_Template_Library_Package::resolve( $v, $this->job['map'] ) );
	}

	/** A person who may not post raw HTML does not get to import it either. */
	private static function safe( $v ) {
		static $raw = null;
		if ( null === $raw ) {
			$raw = current_user_can( 'unfiltered_html' );
		}
		if ( $raw ) {
			return $v;
		}
		return FW_Template_Library_Package::walk( $v, function ( $s ) {
			return false !== strpos( $s, '<' ) ? wp_kses_post( $s ) : preg_replace( '/^\s*javascript:/i', '', $s );
		} );
	}

	private function label() {
		$labels = array(
			'prepare' => __( 'Getting ready…', 'fw' ),
			'elements' => __( 'Downloading the elements it uses…', 'fw' ),
			'media'   => __( 'Adding the photos…', 'fw' ),
			'create'  => __( 'Adding the pages…', 'fw' ),
			'data'    => __( 'Adding the products and other data…', 'fw' ),
			'content' => __( 'Filling in the pages…', 'fw' ),
			'menus'   => __( 'Building the menus…', 'fw' ),
			'look'    => __( 'Applying the look…', 'fw' ),
			'layouts' => __( 'Adding the headers and footers…', 'fw' ),
			'finish'  => __( 'Finishing…', 'fw' ),
		);
		return $labels[ $this->job['steps'][ $this->job['at'] ] ?? 'finish' ] ?? '';
	}

	private function percent() {
		// The photos are most of the work.
		$from = array( 'prepare' => 0, 'elements' => 1, 'media' => 4, 'create' => 55, 'data' => 58, 'content' => 62, 'menus' => 88, 'look' => 91, 'layouts' => 95, 'finish' => 98 );
		$keys = array_keys( $from );
		$step = $this->job['steps'][ $this->job['at'] ] ?? 'finish';
		$i    = array_search( $step, $keys, true );
		$to   = $from[ $keys[ $i + 1 ] ?? '' ] ?? 100;
		$part = $this->job['total'] > 0 ? min( 1, $this->job['cursor'] / $this->job['total'] ) : 0;
		return (int) round( $from[ $step ] + ( $to - $from[ $step ] ) * $part );
	}

	/* ------------------------------------------------------------------ *
	 * Steps. Each returns true when it is finished, false to be called again, or a WP_Error.
	 * ------------------------------------------------------------------ */

	private function step_prepare() {
		if ( $this->job['extensions'] && ! $this->job['reload'] ) {
			$here = fw()->extensions->manager->get_installed_extensions();
			$on   = array_fill_keys( array_filter( $this->job['extensions'], function ( $slug ) use ( $here ) {
				return isset( $here[ $slug ] );
			} ), array() );
			if ( $on ) {
				$r = fw()->extensions->manager->activate_extensions( $on );
				if ( is_wp_error( $r ) ) {
					$this->job['warnings'][] = $r->get_error_message();
				}
				$this->job['reload'] = true;
			}
		}
		$this->job['cursor'] = 0;
		return true;
	}

	/** The elements it uses that this site does not have, from the Shortcodes Library. */
	private function step_elements( $stop ) {
		if ( ! isset( $this->job['elements'] ) ) {
			$this->job['elements'] = self::missing_elements( $this->pk );
			$this->job['total']    = count( $this->job['elements'] );
			$this->job['fetched']  = false;
		}
		while ( $this->job['elements'] ) {
			$slug = key( $this->job['elements'] );
			$e    = array_shift( $this->job['elements'] );
			$this->job['cursor']++;
			$this->save(); // before the download: if it dies here, the next request goes on with the rest
			$r = upw_sc_lib_install( $slug );
			if ( is_wp_error( $r ) ) {
				/* translators: 1: element name, 2: reason */
				$this->job['warnings'][] = sprintf( __( 'The element %1$s could not be downloaded (%2$s). Its place on the pages stays empty until you install it under Unyson+ › Shortcodes › Library.', 'fw' ), $e['title'], $r->get_error_message() );
			} else {
				$this->job['fetched'] = true;
			}
			if ( microtime( true ) > $stop ) {
				return false;
			}
		}
		$this->job['reload'] = $this->job['fetched'];
		$this->job['cursor'] = 0;
		$this->job['total']  = 0;
		return true;
	}

	/** The photos the chosen parts use. */
	private function step_media( $stop ) {
		$need = array();
		$take = function ( $data ) use ( &$need ) {
			$need += FW_Template_Library_Package::media_in( wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		};
		foreach ( $this->chosen_pages() as $p ) {
			$take( $p );
			if ( ! empty( $p['featured'] ) ) {
				$need[ $p['featured'] ] = true;
			}
		}
		if ( $this->has( 'posts' ) ) {
			foreach ( $this->json( 'posts' ) as $p ) {
				$take( $p );
				if ( ! empty( $p['featured'] ) ) {
					$need[ $p['featured'] ] = true;
				}
			}
		}
		$look = $this->json( 'look' );
		if ( $this->has( 'look' ) ) {
			$take( $look['settings'] ?? array() );
		}
		if ( $this->has( 'header' ) ) {
			$take( $look['header'] ?? array() );
			$take( $this->json( 'theme-builder' ) );
		}
		if ( $this->has( 'menus' ) ) {
			$take( $this->json( 'menus' ) );
		}
		if ( $this->wants_snippets() ) {
			$take( $this->json( 'snippets' ) );
		}
		if ( $this->has( 'forms' ) ) {
			$take( $this->json( 'forms' ) );
		}
		if ( $this->wants_records() ) {
			$take( $this->json( 'records' ) );
		}
		if ( $this->wants_data() ) {
			$take( $this->json( 'data' ) );
		}

		$files = array_keys( array_intersect_key( $this->pk->media(), $need ) );
		$this->job['total'] = count( $files );
		$info = $this->json( 'media' );

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		foreach ( $files as $file ) {
			if ( array_key_exists( $file, $this->job['map']['media'] ) ) {
				continue;
			}
			if ( microtime( true ) >= $stop ) {
				return false;
			}
			$id = $this->add_media( $file, is_array( $info[ $file ] ?? null ) ? $info[ $file ] : array() );
			if ( is_wp_error( $id ) ) {
				// A photo that will not go in leaves a gap; it does not stop the import.
				$this->job['warnings'][] = sprintf( __( '%1$s was left out: %2$s', 'fw' ), $file, $id->get_error_message() );
				$id = 0;
			} else {
				$this->job['record']['media'][] = $id;
			}
			$this->job['map']['media'][ $file ] = (int) $id;
			$this->job['cursor'] = count( $this->job['map']['media'] );
			$this->save();
		}
		$this->job['cursor'] = 0;
		$this->job['total']  = 0;
		return true;
	}

	private function add_media( $file, array $info ) {
		$tmp = $this->pk->extract_media( $file );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		$svg = (bool) preg_match( '/\.svg$/i', $file );
		$zip = (bool) preg_match( '/\.' . FW_Template_Library_Package::FRAMES_EXT . '$/i', $file );
		$why = $zip ? FW_Template_Library_Package::frames_error( $tmp ) : '';
		if ( '' !== $why ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'upk_frames', $why );
		}
		$mimes = function ( $m ) use ( $svg, $zip ) {
			$m['webp'] = 'image/webp';
			$m['avif'] = 'image/avif';
			if ( $svg ) {
				$m['svg'] = 'image/svg+xml';
			}
			if ( $zip ) {
				$m['zip'] = 'application/zip'; // a network may not list it among its upload types
			}
			return $m;
		};
		$check = function ( $data, $path, $name ) use ( $svg, $zip ) {
			if ( $svg && preg_match( '/\.svg$/i', $name ) ) {
				$data['ext']  = 'svg';
				$data['type'] = 'image/svg+xml';
			}
			if ( $zip && preg_match( '/\.zip$/i', $name ) ) {
				$data['ext']  = 'zip';
				$data['type'] = 'application/zip';
			}
			return $data;
		};
		if ( $svg ) {
			$clean = function_exists( 'fw_upw_sanitize_svg' ) ? fw_upw_sanitize_svg( (string) file_get_contents( $tmp ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( '' === $clean ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'upk_svg', __( 'this SVG could not be cleaned of scripts.', 'fw' ) );
			}
			file_put_contents( $tmp, ( false === stripos( $clean, '<?xml' ) ? "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" : '' ) . $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$title = isset( $info['title'] ) ? sanitize_text_field( (string) $info['title'] ) : '';
		if ( '' === $title ) {
			$title = ucfirst( trim( preg_replace( '/[-_]+/', ' ', preg_replace( '/\.[^.]+$/', '', $file ) ) ) );
		}
		add_filter( 'upload_mimes', $mimes );
		add_filter( 'wp_check_filetype_and_ext', $check, 99, 3 );
		$id = media_handle_sideload( array( 'name' => $file, 'tmp_name' => $tmp ), 0, null, wp_slash( array(
			'post_title'   => $title,
			'post_excerpt' => isset( $info['caption'] ) ? wp_kses_post( (string) $info['caption'] ) : '',
		) ) );
		remove_filter( 'upload_mimes', $mimes );
		remove_filter( 'wp_check_filetype_and_ext', $check, 99 );

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		if ( ! empty( $info['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $info['alt'] ) ) );
		}
		update_post_meta( $id, self::SOURCE_META, $this->id );
		return (int) $id;
	}

	private function chosen_pages() {
		$out = array();
		foreach ( $this->json( 'pages' ) as $p ) {
			if ( is_array( $p ) && in_array( (string) ( $p['key'] ?? '' ), $this->job['pages'], true ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/** Records (a booking form's rooms or courts) come along with whatever can point at them. */
	private function wants_records() {
		return ( $this->job['pages'] || $this->has( 'forms' ) || $this->has( 'header' ) ) && $this->json( 'records' );
	}

	/** @return true|WP_Error */
	private function create_records() {
		$types = FW_Template_Library_Package::record_types();
		foreach ( $this->json( 'records' ) as $r ) {
			$type = is_array( $r ) ? (string) ( $r['type'] ?? '' ) : '';
			$key  = $type . '.' . (string) ( $r['key'] ?? '' );
			if ( '' === $type || empty( $r['key'] ) || isset( $this->job['map']['rec'][ $key ] ) ) {
				continue;
			}
			if ( ! isset( $types[ $type ] ) ) {
				$this->job['warnings'][ 'rec-' . $type ] = sprintf( __( 'Some %s were left out: the extension they belong to is not active on this site.', 'fw' ), sanitize_text_field( $type ) );
				continue;
			}
			$t  = $types[ $type ];
			$id = $this->insert( $type, $r, 'publish' );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			if ( ! empty( $r['content'] ) && is_string( $r['content'] ) ) {
				wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => wp_kses_post( $this->resolve( $r['content'] ) ) ) ) );
			}
			foreach ( is_array( $r['meta'] ?? null ) ? $r['meta'] : array() as $mk => $mv ) {
				if ( ! in_array( (string) $mk, $t['meta'], true ) ) {
					continue; // only the meta its extension said travels
				}
				$mv = $this->resolve( $mv );
				if ( is_array( $mv ) && is_callable( $t['sanitize'] ) ) {
					$mv = call_user_func( $t['sanitize'], $mv );
				}
				update_post_meta( $id, (string) $mk, wp_slash( $mv ) );
			}
			$this->job['map']['rec'][ $key ] = $id;
			$this->save();
		}
		return true;
	}

	/** What extensions carry (a shop's products) comes with the pages that show it. */
	private function wants_data() {
		return ( $this->job['pages'] || $this->has( 'header' ) ) && $this->json( 'data' );
	}

	/** An extension's data, after the pages exist (it may point at them) and before they are filled. */
	private function step_data() {
		if ( ! $this->wants_data() ) {
			return true;
		}
		$parts = FW_Template_Library_Package::data_parts();
		$done  = (array) ( $this->job['data_done'] ?? array() );
		foreach ( $this->json( 'data' ) as $name => $data ) {
			if ( ! is_string( $name ) || ! is_array( $data ) || in_array( $name, $done, true ) ) {
				continue;
			}
			// Marked first: a part that dies half way is not run twice.
			$done[]                  = $name;
			$this->job['data_done'] = $done;
			$this->save();
			if ( ! isset( $parts[ $name ] ) ) {
				$this->job['warnings'][ 'data-' . $name ] = sprintf( __( 'Some content was left out (%s): the extension it belongs to is not active on this site.', 'fw' ), sanitize_text_field( $name ) );
				continue;
			}
			$map = $this->job['map']['page'];
			$r   = call_user_func( $parts[ $name ]['import'], $this->resolve( $data ), array(
				'page_id' => function ( $key ) use ( $map ) {
					return (int) ( $map[ (string) $key ] ?? 0 );
				},
				'status'  => $this->job['status'],
			) );
			if ( is_wp_error( $r ) ) {
				$this->job['warnings'][ 'data-' . $name ] = sprintf( __( '%1$s could not be added: %2$s', 'fw' ), $parts[ $name ]['label'], $r->get_error_message() );
				continue;
			}
			$r = is_array( $r ) ? $r : array();
			foreach ( (array) ( $r['posts'] ?? array() ) as $pid ) {
				if ( get_post( (int) $pid ) ) {
					update_post_meta( (int) $pid, self::SOURCE_META, $this->id );
					$this->job['record']['posts'][ (int) $pid ] = '';
				}
			}
			foreach ( (array) ( $r['terms'] ?? array() ) as $tid => $tax ) {
				$this->job['record']['terms'][ (int) $tid ] = (string) $tax;
			}
			// "type.slug" => id of what it brought in (a renamed product too), for the pages' post tokens.
			foreach ( (array) ( $r['map'] ?? array() ) as $ref => $pid ) {
				$this->job['map']['post'][ (string) $ref ] = (int) $pid;
			}
			foreach ( (array) ( $r['options'] ?? array() ) as $opt => $before ) {
				if ( ! isset( $this->job['record']['data'][ $opt ] ) ) {
					$this->job['record']['data'][ (string) $opt ] = array( $before, get_option( (string) $opt ) );
				}
			}
			foreach ( (array) ( $r['warnings'] ?? array() ) as $w ) {
				$this->job['warnings'][] = sanitize_text_field( (string) $w );
			}
			$this->save();
		}
		return true;
	}

	private function wants_snippets() {
		return post_type_exists( 'snippet' ) && ( $this->job['pages'] || $this->has( 'header' ) || $this->has( 'posts' ) );
	}

	/** Empty pages, posts, snippets and menus first, so every link between them has an address to go to. */
	private function step_create() {
		// Records first: the forms below, and the pages filled later, point at them.
		if ( $this->wants_records() ) {
			$r = $this->create_records();
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}

		// Pages: parents before their children.
		$pages = $this->chosen_pages();
		$keys  = array_column( $pages, 'key' );
		$depth = 0;
		while ( $pages && $depth++ < 12 ) {
			foreach ( $pages as $i => $p ) {
				$parent = (string) ( $p['parent'] ?? '' );
				if ( '' !== $parent && in_array( $parent, $keys, true ) && ! isset( $this->job['map']['page'][ $parent ] ) && $depth < 12 ) {
					continue;
				}
				unset( $pages[ $i ] );
				$r = $this->shell( 'page', $p, $this->job['status'], (int) ( $this->job['map']['page'][ $parent ] ?? 0 ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
		}

		if ( $this->has( 'posts' ) ) {
			foreach ( $this->json( 'posts' ) as $p ) {
				$type = (string) ( $p['type'] ?? 'post' );
				if ( ! in_array( $type, FW_Template_Library_Export::post_types(), true ) ) {
					$this->job['warnings']['type'] = __( 'Some sample posts were left out: their content type does not exist on this site.', 'fw' );
					continue;
				}
				$r = $this->shell( $type, $p, $this->job['status'] );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
		}

		if ( $this->wants_snippets() ) {
			foreach ( $this->json( 'snippets' ) as $p ) {
				if ( isset( $this->job['map']['snippet'][ $p['key'] ?? '' ] ) ) {
					continue;
				}
				$id = $this->insert( 'snippet', $p, 'publish' );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$this->job['map']['snippet'][ $p['key'] ] = $id;
				foreach ( array( 'kind' => '_fw_global_kind', 'width' => '_fw_global_column_width' ) as $from => $meta ) {
					if ( ! empty( $p[ $from ] ) ) {
						update_post_meta( $id, $meta, sanitize_text_field( (string) $p[ $from ] ) );
					}
				}
				$this->save();
			}
		}

		if ( $this->has( 'forms' ) && class_exists( 'FW_Forms_Library' ) ) {
			foreach ( $this->json( 'forms' ) as $f ) {
				if ( empty( $f['key'] ) || isset( $this->job['map']['form'][ $f['key'] ] ) ) {
					continue;
				}
				$id = FW_Forms_Library::create( (string) ( $f['title'] ?? $f['key'] ), $this->resolve( array(
					'fields'   => is_array( $f['fields'] ?? null ) ? $f['fields'] : array(),
					'settings' => is_array( $f['settings'] ?? null ) ? $f['settings'] : array(),
				) ) );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				update_post_meta( $id, self::SOURCE_META, $this->id );
				$this->job['map']['form'][ $f['key'] ] = (int) $id;
				$this->job['record']['posts'][ $id ]   = '';
				$this->save();
			}
		}

		if ( $this->has( 'menus' ) ) {
			foreach ( $this->json( 'menus' ) as $m ) {
				if ( empty( $m['key'] ) || isset( $this->job['map']['menu'][ $m['key'] ] ) ) {
					continue;
				}
				$base = sanitize_text_field( (string) ( $m['name'] ?? $m['key'] ) );
				$base = '' !== $base ? $base : 'Menu';
				$name = $base;
				for ( $i = 2; wp_get_nav_menu_object( $name ) || term_exists( $name, 'nav_menu' ); $i++ ) {
					$name = $base . ' ' . $i;
				}
				$id = wp_create_nav_menu( wp_slash( $name ) );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
				$this->job['map']['menu'][ $m['key'] ] = (int) $id;
				$this->job['record']['menus'][]        = (int) $id;
				$this->save();
			}
		}

		// The home page is known now, so links to it can be the site's plain address.
		if ( $this->job['fresh'] ) {
			foreach ( $this->chosen_pages() as $p ) {
				$id = (int) ( $this->job['map']['page'][ $p['key'] ] ?? 0 );
				if ( ! $id ) {
					continue;
				}
				if ( ! empty( $p['front'] ) ) {
					$this->set_option( 'show_on_front', 'page' );
					$this->set_option( 'page_on_front', $id );
				} elseif ( ! empty( $p['blog'] ) ) {
					$this->set_option( 'page_for_posts', $id );
				}
			}
		}
		return true;
	}

	private function set_option( $name, $value ) {
		$before = get_option( $name );
		if ( isset( $this->job['record']['options'][ $name ] ) ) {
			$before = $this->job['record']['options'][ $name ][0];
		}
		update_option( $name, $value );
		$this->job['record']['options'][ $name ] = array( $before, $value );
	}

	/** Create a page or post once and remember it. @return true|WP_Error */
	private function shell( $type, array $p, $status, $parent = 0 ) {
		$key = (string) ( $p['key'] ?? '' );
		if ( '' === $key || isset( $this->job['map']['page'][ $key ] ) ) {
			return true;
		}
		$id = $this->insert( $type, $p, $status, $parent );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$this->job['map']['page'][ $key ] = $id;
		$this->save();
		return true;
	}

	private function insert( $type, array $p, $status, $parent = 0 ) {
		$title = sanitize_text_field( (string) ( $p['title'] ?? '' ) );
		$slug  = sanitize_title( (string) ( $p['slug'] ?? '' ) );
		$slug  = '' !== $slug ? $slug : sanitize_title( $title );
		// A draft's address is not checked by WordPress, so take a free one now.
		$slug = '' !== $slug ? wp_unique_post_slug( $slug, 0, 'publish', $type, $parent ) : '';
		$data = array(
			'post_type'    => $type,
			'post_status'  => $status,
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_parent'  => $parent,
			'post_excerpt' => wp_kses_post( (string) ( $p['excerpt'] ?? '' ) ),
			'menu_order'   => (int) ( $p['order'] ?? 0 ),
		);
		if ( 'page' !== $type && ! empty( $p['date'] ) && strtotime( $p['date'] ) && strtotime( $p['date'] ) < time() ) {
			$data['post_date'] = gmdate( 'Y-m-d H:i:s', strtotime( $p['date'] ) );
		}
		$id = wp_insert_post( wp_slash( $data ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::SOURCE_META, $this->id );
		$this->job['record']['posts'][ $id ] = '';
		return (int) $id;
	}

	private function step_content( $stop ) {
		$list = array();
		foreach ( $this->json( 'snippets' ) as $p ) {
			$list[] = array( (int) ( $this->job['map']['snippet'][ $p['key'] ?? '' ] ?? 0 ), $p );
		}
		foreach ( array_merge( $this->chosen_pages(), $this->has( 'posts' ) ? $this->json( 'posts' ) : array() ) as $p ) {
			$list[] = array( (int) ( $this->job['map']['page'][ $p['key'] ?? '' ] ?? 0 ), $p );
		}
		$this->job['total'] = count( $list );
		while ( $this->job['cursor'] < count( $list ) ) {
			if ( microtime( true ) >= $stop ) {
				return false;
			}
			list( $id, $p ) = $list[ $this->job['cursor'] ];
			if ( $id ) {
				$this->fill( $id, $p );
			}
			$this->job['cursor']++;
			$this->save();
		}
		$this->job['cursor'] = 0;
		$this->job['total']  = 0;
		return true;
	}

	private function fill( $id, array $p ) {
		$type = get_post_type( $id );
		if ( ! empty( $p['template'] ) && 'page' === $type && ( 'default' === $p['template'] || isset( wp_get_theme()->get_page_templates( get_post( $id ) )[ $p['template'] ] ) ) ) {
			update_post_meta( $id, '_wp_page_template', $p['template'] );
		}
		if ( ! empty( $p['featured'] ) && ! empty( $this->job['map']['media'][ $p['featured'] ] ) ) {
			set_post_thumbnail( $id, (int) $this->job['map']['media'][ $p['featured'] ] );
		}
		foreach ( (array) ( $p['terms'] ?? array() ) as $tax => $terms ) {
			if ( ! taxonomy_exists( $tax ) || ! is_object_in_taxonomy( $type, $tax ) ) {
				continue;
			}
			$ids = array();
			foreach ( (array) $terms as $t ) {
				$slug  = sanitize_title( (string) ( $t['slug'] ?? '' ) );
				$found = get_term_by( 'slug', $slug, $tax );
				if ( ! $found ) {
					$new = wp_insert_term( wp_slash( sanitize_text_field( (string) ( $t['name'] ?? $slug ) ) ), $tax, array( 'slug' => $slug ) );
					if ( is_wp_error( $new ) ) {
						continue;
					}
					$this->job['record']['terms'][ (int) $new['term_id'] ] = $tax;
					$ids[] = (int) $new['term_id'];
				} else {
					$ids[] = (int) $found->term_id;
				}
			}
			if ( $ids ) {
				wp_set_object_terms( $id, $ids, $tax );
			}
		}

		$raw = current_user_can( 'unfiltered_html' );
		foreach ( (array) ( $p['options'] ?? array() ) as $k => $v ) {
			if ( ! is_string( $k ) || ! preg_match( '/^[A-Za-z0-9_-]+$/', $k ) || 'page-builder' === $k || ( ! $raw && preg_match( '/custom_js/', $k ) ) ) {
				continue;
			}
			fw_set_db_post_option( $id, $k, $this->resolve( $v ) );
		}

		if ( ! empty( $p['builder'] ) && is_array( $p['builder'] ) ) {
			// Last: saving the builder writes the page's content.
			fw_set_db_post_option( $id, 'page-builder', array(
				'json'           => wp_json_encode( $this->resolve( $p['builder'] ) ),
				'builder_active' => true,
			) );
		} elseif ( isset( $p['content'] ) && '' !== $p['content'] ) {
			wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $this->resolve( (string) $p['content'] ) ) ) );
		}
	}

	private function step_menus() {
		if ( ! $this->has( 'menus' ) ) {
			return true;
		}
		$places = get_nav_menu_locations();
		$known  = get_registered_nav_menus();
		$mm     = 'fw:ext:mm:io:' . basename( get_template() );
		foreach ( $this->json( 'menus' ) as $m ) {
			$menu = (int) ( $this->job['map']['menu'][ $m['key'] ?? '' ] ?? 0 );
			if ( ! $menu || wp_get_nav_menu_items( $menu, array( 'post_status' => 'any' ) ) ) {
				continue;
			}
			$ids = array();
			foreach ( array_values( (array) ( $m['items'] ?? array() ) ) as $i => $it ) {
				$args = array(
					'menu-item-title'       => wp_kses_post( (string) ( $it['title'] ?? '' ) ),
					'menu-item-status'      => 'publish',
					'menu-item-position'    => $i + 1,
					'menu-item-parent-id'   => $ids[ (int) ( $it['parent'] ?? -1 ) ] ?? 0,
					'menu-item-target'      => '_blank' === ( $it['target'] ?? '' ) ? '_blank' : '',
					'menu-item-classes'     => sanitize_text_field( (string) ( $it['classes'] ?? '' ) ),
					'menu-item-description' => wp_kses_post( (string) ( $it['desc'] ?? '' ) ),
					'menu-item-attr-title'  => sanitize_text_field( (string) ( $it['attr'] ?? '' ) ),
					'menu-item-xfn'         => sanitize_text_field( (string) ( $it['xfn'] ?? '' ) ),
				);
				$page = isset( $it['page'] ) ? (int) ( $this->job['map']['page'][ $it['page'] ] ?? 0 ) : 0;
				if ( isset( $it['page'] ) && ! $page ) {
					$ids[ $i ] = 0; // its page was not imported
					continue;
				}
				if ( $page ) {
					$args['menu-item-type']      = 'post_type';
					$args['menu-item-object']    = get_post_type( $page );
					$args['menu-item-object-id'] = $page;
				} else {
					$args['menu-item-type'] = 'custom';
					$args['menu-item-url']  = esc_url_raw( (string) $this->resolve( (string) ( $it['url'] ?? '' ) ) );
				}
				// A draft page's menu item is "invalid" until the page is published, which is right.
				$id = wp_update_nav_menu_item( $menu, 0, wp_slash( $args ) );
				if ( is_wp_error( $id ) ) {
					continue;
				}
				$ids[ $i ] = (int) $id;
				if ( ! empty( $it['mega'] ) && is_array( $it['mega'] ) ) {
					update_post_meta( $id, 'mega-menu', wp_slash( $this->resolve( $it['mega'] ) ) );
				}
				if ( ! empty( $it['mega_options'] ) && is_array( $it['mega_options'] ) ) {
					update_post_meta( $id, $mm, wp_slash( $this->resolve( $it['mega_options'] ) ) );
				}
			}
			foreach ( (array) ( $m['locations'] ?? array() ) as $loc ) {
				if ( isset( $known[ $loc ] ) && ( $this->job['fresh'] || empty( $places[ $loc ] ) || ! wp_get_nav_menu_object( $places[ $loc ] ) ) ) {
					$this->job['record']['places'][ $loc ] = array( (int) ( $places[ $loc ] ?? 0 ), $menu );
					$places[ $loc ] = $menu;
				}
			}
		}
		set_theme_mod( 'nav_menu_locations', $places );
		return true;
	}

	private function step_look() {
		if ( ! FW_Template_Library_Package::theme_ready() ) {
			return true;
		}
		$look = $this->json( 'look' );
		$in   = array_merge(
			$this->has( 'look' ) && is_array( $look['settings'] ?? null ) ? $look['settings'] : array(),
			$this->has( 'header' ) && is_array( $look['header'] ?? null ) ? $look['header'] : array()
		);
		$now = (array) fw_get_db_settings_option();
		foreach ( $in as $k => $v ) {
			// The exporter leaves these out, a hand-made package may not; and a setting this theme
			// does not have would have nothing to go back to.
			if ( FW_Template_Library_Package::setting_stays( $k, $v ) || ! array_key_exists( $k, $now ) ) {
				continue;
			}
			$done = $this->job['record']['settings'][ $k ] ?? null;
			// One key at a time: writing the whole map at once runs every option's storage again.
			fw_set_db_settings_option( $k, $this->resolve( $v ) );
			$this->job['record']['settings'][ $k ] = array( $done ? $done[0] : $now[ $k ], '' );
		}
		if ( $in ) {
			self::refresh_look(); // first: it can fill in the logo / site icon, and undo compares against the result
			foreach ( array_keys( $this->job['record']['settings'] ) as $k ) {
				$this->job['record']['settings'][ $k ][1] = self::hash( fw_get_db_settings_option( $k ) );
			}
		}
		return true;
	}

	private static function hash( $v ) {
		return md5( (string) wp_json_encode( $v ) );
	}

	/**
	 * Settings written here skip the Theme Settings form, and with it the theme's sync of the logo and favicon into
	 * WordPress's own Custom Logo and Site Icon (which only loads in wp-admin). Without this an imported favicon never
	 * becomes the browser-tab icon. An id that no longer exists (after an undo) is cleared rather than left dangling.
	 */
	private static function sync_identity() {
		$hl  = (array) fw_get_db_settings_option( 'header_logo' );
		$id  = function ( $v ) {
			$v = is_array( $v ) ? (int) ( $v['attachment_id'] ?? ( $v['id'] ?? 0 ) ) : 0;
			return ( $v && wp_get_attachment_url( $v ) ) ? $v : 0;
		};
		$fav  = $id( $hl['favicon'] ?? null );
		$logo = 'simple' === ( $hl['logo_type']['logo_type'] ?? '' ) ? $id( $hl['logo_type']['simple']['image'] ?? null ) : 0;
		if ( $fav ) {
			update_option( 'site_icon', $fav );
		} elseif ( get_option( 'site_icon' ) && ! wp_get_attachment_url( (int) get_option( 'site_icon' ) ) ) {
			update_option( 'site_icon', 0 );
		}
		if ( $logo ) {
			set_theme_mod( 'custom_logo', $logo );
		} elseif ( get_theme_mod( 'custom_logo' ) && ! wp_get_attachment_url( (int) get_theme_mod( 'custom_logo' ) ) ) {
			remove_theme_mod( 'custom_logo' );
		}
	}

	/** Rebuild what is made from Theme Settings. */
	private static function refresh_look() {
		self::sync_identity();
		if ( function_exists( '_action_theme_process_google_fonts' ) ) {
			_action_theme_process_google_fonts();
		}
		if ( function_exists( 'unysonplus_hf_regenerate_css' ) ) {
			unysonplus_hf_regenerate_css();
		}
		wp_cache_flush();
	}

	private function step_layouts() {
		if ( ! $this->has( 'header' ) || ! class_exists( 'FW_Theme_Builder_Seeder' ) || ! post_type_exists( 'up_template' ) ) {
			return true;
		}
		foreach ( $this->json( 'theme-builder' ) as $i => $d ) {
			if ( $i < $this->job['cursor'] || ! is_array( $d ) ) {
				continue;
			}
			$conditions = is_array( $d['conditions'] ?? null ) ? $d['conditions'] : array();
			unset( $d['conditions'] );
			$d = $this->resolve( $d );
			foreach ( array( 'use_on', 'exclude_from' ) as $list ) {
				$rules = array();
				foreach ( (array) ( $conditions[ $list ] ?? array() ) as $rule ) {
					if ( isset( $rule['pages'] ) ) {
						$rule['ids'] = array_values( array_filter( array_map( function ( $key ) {
							return (int) ( $this->job['map']['page'][ $key ] ?? 0 );
						}, (array) $rule['pages'] ) ) );
						unset( $rule['pages'] );
						if ( ! $rule['ids'] ) {
							continue; // a rule about pages that did not come would otherwise mean "all pages"
						}
					}
					$rules[] = $rule;
				}
				$conditions[ $list ] = $rules;
			}
			$d['conditions'] = $conditions;
			// Off until the person switches it on, unless this site is being started from the package.
			$d['disabled'] = ! $this->job['fresh'] || ! empty( $d['disabled'] ) || ! $conditions['use_on'];

			$tid = FW_Theme_Builder_Seeder::import_bundle( $d );
			if ( is_wp_error( $tid ) ) {
				$this->job['warnings'][] = $tid->get_error_message();
			} else {
				$made = array( $tid );
				foreach ( array( 'tb_header_id', 'tb_body_id', 'tb_footer_id' ) as $k ) {
					$made[] = (int) fw_get_db_post_option( $tid, $k );
				}
				foreach ( array_filter( $made ) as $pid ) {
					$this->job['record']['posts'][ $pid ] = '';
					update_post_meta( $pid, self::SOURCE_META, $this->id );
				}
			}
			$this->job['cursor'] = $i + 1;
			$this->save();
		}
		$this->job['cursor'] = 0;
		return true;
	}

	private function step_finish() {
		// A new site's own samples, if nobody has touched them.
		if ( $this->job['fresh'] ) {
			foreach ( array( 'post' => array( 'hello-world' ), 'page' => array( 'sample-page' ) ) as $type => $slugs ) {
				foreach ( get_posts( array( 'post_type' => $type, 'post_name__in' => $slugs, 'post_status' => 'publish', 'numberposts' => 2 ) ) as $p ) {
					if ( $p->post_date === $p->post_modified && ! isset( $this->job['record']['posts'][ $p->ID ] ) && wp_trash_post( $p->ID ) ) {
						$this->job['record']['trashed'][] = $p->ID;
					}
				}
			}
		}
		wp_cache_flush();
		foreach ( array_keys( $this->job['record']['posts'] ) as $id ) {
			$p = get_post( $id );
			$this->job['record']['posts'][ $id ] = $p ? $p->post_modified_gmt . '|' . $p->post_status : '';
		}
		$this->job['record']['finished'] = true;
		/**
		 * A Starter Site was imported.
		 *
		 * @param array $record What the import added and changed (the undo record).
		 */
		do_action( 'fw_starter_site_imported', $this->job['record'] );
		return true;
	}

	private function result() {
		$pages = array();
		$front = '';
		foreach ( $this->chosen_pages() as $p ) {
			$id = (int) ( $this->job['map']['page'][ $p['key'] ] ?? 0 );
			if ( $id ) {
				$pages[] = array(
					'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
					'view'  => 'publish' === get_post_status( $id ) ? get_permalink( $id ) : get_preview_post_link( $id ),
					'edit'  => get_edit_post_link( $id, 'raw' ),
				);
			}
		}
		return array(
			'id'       => $this->id,
			'pages'    => $pages,
			'status'   => $this->job['status'],
			'photos'   => count( $this->job['record']['media'] ),
			'look'     => (bool) $this->job['record']['settings'],
			'layouts'  => ! $this->job['fresh'] && $this->has( 'header' ) && $this->json( 'theme-builder' ),
			'warnings' => array_values( array_unique( $this->job['warnings'] ) ),
			'home'     => home_url( '/' ),
		);
	}

	/* ------------------------------------------------------------------ *
	 * Undo
	 * ------------------------------------------------------------------ */

	/** Past imports, newest first. */
	public static function records() {
		$all = get_option( self::RECORDS );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Undo an import: what it added goes, what it replaced comes back. Anything changed since is kept.
	 *
	 * @param string $id
	 * @return array|WP_Error { removed, kept: string[] }
	 */
	public static function undo( $id ) {
		$all = self::records();
		if ( ! isset( $all[ $id ] ) ) {
			return new WP_Error( 'upk_undo', __( 'There is nothing to undo.', 'fw' ) );
		}
		if ( get_transient( 'fw_starter_lock_' . $id ) ) {
			return new WP_Error( 'upk_busy', __( 'The import is still working. Try again in a minute.', 'fw' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		$r       = $all[ $id ];
		$removed = 0;
		$kept    = array();

		// Reading settings and menu places first, so nothing points at what is about to go.
		foreach ( $r['options'] as $name => $v ) {
			// phpcs:ignore Universal.Operators.StrictComparisons -- ids come back from the database as strings
			if ( in_array( $name, array( 'show_on_front', 'page_on_front', 'page_for_posts' ), true ) && get_option( $name ) == $v[1] ) {
				update_option( $name, $v[0] );
			}
		}
		// What an extension's data part set (a shop's settings), unless it has been changed since.
		foreach ( (array) ( $r['data'] ?? array() ) as $name => $v ) {
			if ( maybe_serialize( get_option( $name ) ) === maybe_serialize( $v[1] ) ) {
				false === $v[0] ? delete_option( $name ) : update_option( $name, $v[0] );
			}
		}
		$places = get_nav_menu_locations();
		foreach ( $r['places'] as $loc => $v ) {
			if ( (int) ( $places[ $loc ] ?? 0 ) === (int) $v[1] ) {
				if ( $v[0] ) {
					$places[ $loc ] = $v[0];
				} else {
					unset( $places[ $loc ] );
				}
			}
		}
		set_theme_mod( 'nav_menu_locations', $places );

		// Theme Settings: the ones still as the import left them.
		$changed = 0;
		foreach ( $r['settings'] as $k => $v ) {
			if ( '' !== $v[1] && self::hash( fw_get_db_settings_option( $k ) ) !== $v[1] ) {
				$changed++;
				continue;
			}
			fw_set_db_settings_option( $k, $v[0] );
		}
		if ( $changed ) {
			$kept[] = sprintf( _n( '%d Theme Settings value you changed since', '%d Theme Settings values you changed since', $changed, 'fw' ), $changed );
		}

		foreach ( $r['menus'] as $menu ) {
			if ( wp_get_nav_menu_object( $menu ) && true === wp_delete_nav_menu( $menu ) ) {
				$removed++;
			}
		}

		// Pages nobody edited are deleted; an edited one goes to the Trash, where it can be got back.
		$trashed = array();
		foreach ( $r['posts'] as $pid => $stamp ) {
			$p = get_post( $pid );
			if ( ! $p || get_post_meta( $pid, self::SOURCE_META, true ) !== $id || 'trash' === $p->post_status ) {
				continue;
			}
			if ( '' === $stamp || $stamp === $p->post_modified_gmt . '|' . $p->post_status ) {
				wp_delete_post( $pid, true );
			} else {
				wp_trash_post( $pid );
				$trashed[] = $p->post_title;
			}
			$removed++;
		}
		if ( $trashed ) {
			$kept[] = sprintf( __( 'In the Trash, because you had edited them: %s', 'fw' ), implode( ', ', array_slice( $trashed, 0, 8 ) ) . ( count( $trashed ) > 8 ? '…' : '' ) );
		}

		foreach ( $r['terms'] as $tid => $tax ) {
			$t = get_term( (int) $tid, $tax );
			if ( $t && ! is_wp_error( $t ) && 0 === (int) $t->count && ! get_term_children( $tid, $tax ) ) {
				wp_delete_term( (int) $tid, $tax );
			}
		}

		// Photos: only those nothing on the site uses now (an edited page in the Trash still counts).
		$used = 0;
		foreach ( $r['media'] as $aid ) {
			if ( 'attachment' !== get_post_type( $aid ) || get_post_meta( $aid, self::SOURCE_META, true ) !== $id ) {
				continue;
			}
			if ( self::media_used( $aid ) ) {
				$used++;
				continue;
			}
			if ( wp_delete_attachment( $aid, true ) ) {
				$removed++;
			}
		}
		if ( $used ) {
			$kept[] = sprintf( _n( '%d photo that is now used elsewhere on the site', '%d photos that are now used elsewhere on the site', $used, 'fw' ), $used );
		}

		foreach ( $r['trashed'] as $pid ) {
			if ( 'trash' === get_post_status( $pid ) ) {
				wp_untrash_post( $pid );
				wp_update_post( array( 'ID' => $pid, 'post_status' => 'publish' ) );
			}
		}

		if ( $r['settings'] ) {
			self::refresh_look();
		}
		unset( $all[ $id ] );
		update_option( self::RECORDS, $all, false );
		delete_option( self::JOB . $id );
		$path = FW_Template_Library_Package::path( $id );
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
		wp_cache_flush();
		return array( 'removed' => $removed, 'kept' => $kept );
	}

	/** Does anything on the site use this photo? */
	private static function media_used( $aid ) {
		global $wpdb;
		$file = (string) get_post_meta( $aid, '_wp_attached_file', true );
		if ( '' === $file ) {
			return false;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1", (string) $aid ) ) ) {
			return true;
		}
		// In the builder's JSON the slashes are escaped, so look for the name without its folder or ending.
		$stem = '%' . $wpdb->esc_like( pathinfo( $file, PATHINFO_FILENAME ) ) . '%';
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE ID <> %d AND post_type NOT IN ('attachment','revision') AND post_content LIKE %s LIMIT 1", $aid, $stem ) )
			|| (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.post_id <> %d AND p.post_type NOT IN ('attachment','revision') AND m.meta_value LIKE %s LIMIT 1", $aid, $stem ) )
			|| (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_value LIKE %s LIMIT 1", 'fw\_theme\_settings\_options%', 'theme\_mods\_%', $stem ) );
		// phpcs:enable
	}
}

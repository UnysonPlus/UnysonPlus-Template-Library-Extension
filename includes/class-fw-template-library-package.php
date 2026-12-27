<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Starter Site package: the .zip a Starter Site travels in.
 *
 * A package is DATA ONLY: a handful of known .json files plus a flat media/ folder of photos, videos
 * and sounds (and .zip files of animation frames, when every file inside is a picture). No PHP, no CSS file, no JavaScript file is ever read from one, and nothing is unpacked:
 * entries are read one by one after the whole list has been checked.
 *
 * Anything that differs from site to site (addresses, Media Library ids, page links, form / snippet /
 * menu ids) is stored as a TOKEN, so the same JSON works on every site:
 *
 *   {{upk:media:photo.jpg}}          address of a bundled file ( |300x200 = that image size if it exists )
 *   {{upk:att:photo.jpg}}            its Media Library id
 *   {{upk:page:about}}               address of a page (or post) in the package
 *   {{upk:home}}                     the site's home address, no trailing slash
 *   {{upk:form:x}} {{upk:snippet:x}} {{upk:menu:x}}   ids
 *   {{upk:term:taxonomy.slug}}   a category's id, found by its slug (data parts make the categories first)
 *
 * Tokens hold no quotes or slashes, so they are safe at any depth of JSON inside JSON. {{upk1:…}} is the
 * same token found where "/" was written "\/" (the digit counts the backslashes).
 */
class FW_Template_Library_Package {

	const FORMAT = 1;

	/** Files a package may hold beside media/. */
	const PARTS = array( 'manifest', 'pages', 'look', 'theme-builder', 'menus', 'forms', 'snippets', 'posts', 'records', 'data', 'media' );

	const MEDIA_EXT = array( 'jpg', 'jpeg', 'png', 'webp', 'gif', 'avif', 'svg', 'mp4', 'webm', 'mp3' );

	/** An Image Sequence keeps its frames in one .zip; it travels only after frames_error() has looked inside. */
	const FRAMES_EXT  = 'zip';
	const MAX_FRAMES  = 600;
	const MAX_FRAME   = 8388608;    // 8 MB a frame
	const MAX_UNPACK  = 262144000;  // 250 MB of frames, unpacked

	const MAX_ENTRIES = 1500;
	const MAX_JSON    = 33554432;   // 32 MB a JSON file
	const MAX_MEDIA   = 134217728;  // 128 MB a media file
	const MAX_TOTAL   = 1073741824; // 1 GB unpacked

	const TOKEN = '~\{\{upk(\d?):(media|att|page|home|form|snippet|menu|rec|term|post)(?::([A-Za-z0-9._-]+))?(?:\|(\d+x\d+))?\}\}~';

	/** @var ZipArchive */
	private $zip;

	/** @var string folder inside the zip ("" or "name/") */
	private $prefix = '';

	/** @var array media file name => entry size */
	private $media = array();

	private function __construct() {}

	/* ------------------------------------------------------------------ *
	 * Reading
	 * ------------------------------------------------------------------ */

	/**
	 * Open and check a package.
	 *
	 * @param string $path
	 * @return FW_Template_Library_Package|WP_Error
	 */
	public static function open( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'upk_zip', __( 'This server cannot read .zip files (the PHP zip extension is missing). Ask your web host to turn it on.', 'fw' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'upk_zip', __( 'That file is not a readable .zip.', 'fw' ) );
		}

		$self      = new self();
		$self->zip = $zip;
		$bad       = $self->scan();
		if ( is_wp_error( $bad ) ) {
			$zip->close();
			return $bad;
		}

		$m = $self->json( 'manifest' );
		if ( empty( $m['_unysonplus_package'] ) ) {
			$zip->close();
			return new WP_Error( 'upk_manifest', __( 'That .zip is not a Starter Site. A Starter Site is the file this screen\'s Export makes.', 'fw' ) );
		}
		if ( (int) ( $m['format'] ?? 0 ) > self::FORMAT ) {
			$zip->close();
			return new WP_Error( 'upk_format', __( 'This Starter Site was made with a newer Unyson+. Update Unyson+ and try again.', 'fw' ) );
		}
		return $self;
	}

	/** @return true|WP_Error */
	private function scan() {
		$n = $this->zip->numFiles; // phpcs:ignore WordPress.NamingConventions
		if ( $n < 1 || $n > self::MAX_ENTRIES ) {
			return new WP_Error( 'upk_entries', __( 'That .zip is empty, or holds too many files.', 'fw' ) );
		}

		// Re-zipping an unpacked package wraps it in a folder; accept that.
		if ( false === $this->zip->locateName( 'manifest.json' ) ) {
			for ( $i = 0; $i < $n; $i++ ) {
				if ( preg_match( '#^([^/\\\\]+/)manifest\.json$#', (string) $this->zip->getNameIndex( $i ), $mm ) && 0 !== strpos( $mm[1], '.' ) && '__MACOSX/' !== $mm[1] ) {
					$this->prefix = $mm[1];
					break;
				}
			}
		}

		$json  = implode( '|', array_map( 'preg_quote', self::PARTS ) );
		$ext   = implode( '|', self::MEDIA_EXT ) . '|' . self::FRAMES_EXT;
		$total = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$st   = $this->zip->statIndex( $i );
			$name = (string) ( $st['name'] ?? '' );
			$size = (int) ( $st['size'] ?? 0 );

			// Left behind by macOS / Windows, or a plain text note: never read, harmless.
			if ( preg_match( '#(^__MACOSX/|(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini|readme\.txt|license\.txt)$)#i', $name ) ) {
				continue;
			}
			$rel = $name;
			if ( '' !== $this->prefix ) {
				if ( 0 !== strpos( $name, $this->prefix ) ) {
					return self::bad_entry( $name );
				}
				$rel = substr( $name, strlen( $this->prefix ) );
			}
			if ( '' === $rel || 'media/' === $rel ) {
				continue;
			}

			if ( preg_match( '#^(' . $json . ')\.json$#', $rel ) ) {
				$max = self::MAX_JSON;
			} elseif ( preg_match( '#^media/([A-Za-z0-9_-][A-Za-z0-9._-]*\.(?:' . $ext . '))$#i', $rel, $mm ) && ! preg_match( '#\.(php\d?|phtml|phar|pht|cgi|pl|exe|js|html?)(\.|$)#i', $rel ) ) {
				$max                    = self::MAX_MEDIA;
				$this->media[ $mm[1] ] = $size;
			} else {
				return self::bad_entry( $name );
			}
			if ( $size > $max ) {
				return new WP_Error( 'upk_size', sprintf( __( 'A file in that .zip is too large: %s', 'fw' ), $rel ) );
			}
			// A small entry that unpacks to something enormous is a zip bomb.
			if ( $size > 10485760 && $size > 300 * max( 1, (int) ( $st['comp_size'] ?? 1 ) ) ) {
				return new WP_Error( 'upk_size', sprintf( __( 'A file in that .zip is not what it seems: %s', 'fw' ), $rel ) );
			}
			$total += $size;
		}
		if ( $total > self::MAX_TOTAL ) {
			return new WP_Error( 'upk_size', __( 'That Starter Site is too large.', 'fw' ) );
		}
		return true;
	}

	private static function bad_entry( $name ) {
		return new WP_Error( 'upk_entry', sprintf( __( 'That .zip holds a file a Starter Site never has (%s), so it was refused.', 'fw' ), sanitize_text_field( $name ) ) );
	}

	/** A part as an array ([] when the package has none). */
	public function json( $part ) {
		$data = json_decode( $this->raw( $part ), true );
		return is_array( $data ) ? $data : array();
	}

	/** A part's JSON text. */
	public function raw( $part ) {
		if ( ! in_array( $part, self::PARTS, true ) ) {
			return '';
		}
		$s = $this->zip->getFromName( $this->prefix . $part . '.json' );
		return is_string( $s ) ? preg_replace( '/^\xEF\xBB\xBF/', '', $s ) : '';
	}

	/** @return array file name => bytes */
	public function media() {
		return $this->media;
	}

	/**
	 * Copy one media file to a temporary file.
	 *
	 * @return string|WP_Error path (the caller deletes it)
	 */
	public function extract_media( $file ) {
		if ( ! isset( $this->media[ $file ] ) ) {
			return new WP_Error( 'upk_media', sprintf( __( '%s is not in the package.', 'fw' ), $file ) );
		}
		$in = $this->zip->getStream( $this->prefix . 'media/' . $file );
		if ( ! $in ) {
			return new WP_Error( 'upk_media', sprintf( __( '%s could not be read.', 'fw' ), $file ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( $file );
		$out = fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $out ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'upk_media', __( 'The server could not write a temporary file.', 'fw' ) );
		}
		stream_copy_to_stream( $in, $out, self::MAX_MEDIA );
		fclose( $in );  // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $tmp;
	}

	/**
	 * Why a .zip is not a set of animation frames ('' = it is one, and may travel).
	 *
	 * Every file inside must be a picture, by name and by its first bytes.
	 *
	 * @param string $path
	 * @return string
	 */
	public static function frames_error( $path ) {
		$zip = class_exists( 'ZipArchive' ) ? new ZipArchive() : null;
		if ( ! $zip || true !== $zip->open( $path ) ) {
			return __( 'it is not a readable .zip.', 'fw' );
		}
		$why = self::frames_look( $zip );
		$zip->close();
		return $why;
	}

	private static function frames_look( ZipArchive $zip ) {
		$large = __( 'its pictures are too many or too large.', 'fw' );
		$count = 0;
		$total = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions
			$st   = $zip->statIndex( $i );
			$name = str_replace( '\\', '/', (string) ( $st['name'] ?? '' ) );
			$size = (int) ( $st['size'] ?? 0 );
			if ( $i >= 3 * self::MAX_FRAMES ) {
				return $large;
			}
			if ( '/' === substr( $name, -1 ) || preg_match( '#(^__MACOSX/|(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini)$)#i', $name ) ) {
				continue; // a folder, or what macOS / Windows leave behind
			}
			$odd = sprintf( __( 'it holds a file that is not a picture (%s).', 'fw' ), sanitize_text_field( wp_basename( $name ) ) );
			if ( ! preg_match( '/\.(webp|jpe?g|png|avif)$/i', $name )
				|| preg_match( '#(^/|^[a-z]:|(^|/)\.\.?(/|$)|\.(php\d?|phtml|phar|pht|cgi|pl|exe|js|html?)\.)#i', $name ) ) {
				return $odd;
			}
			$count++;
			$total += $size;
			if ( $count > self::MAX_FRAMES || $size > self::MAX_FRAME || $total > self::MAX_UNPACK ) {
				return $large;
			}
			$in   = $zip->getStream( $st['name'] );
			$head = $in ? (string) fread( $in, 12 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( $in ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			if ( ! preg_match( '/^(\xFF\xD8\xFF|\x89PNG\r\n\x1A\n|RIFF.{4}WEBP|.{4}ftyp(avif|avis|mif1))/s', $head ) ) {
				return $odd;
			}
		}
		return $count ? '' : __( 'it holds no pictures.', 'fw' );
	}

	public function close() {
		$this->zip->close();
	}

	/* ------------------------------------------------------------------ *
	 * Files waiting on the server
	 * ------------------------------------------------------------------ */

	/** The private folder packages sit in while they are used ('' when it cannot be made). */
	public static function dir() {
		$dir = function_exists( 'fw_upw_uploads_dir' ) ? fw_upw_uploads_dir( 'packages' )['path'] : trailingslashit( wp_upload_dir()['basedir'] ) . 'unysonplus/packages';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore
			@file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore
		}
		return $dir;
	}

	/** A new random id; its files are <dir>/<id>.zip. */
	public static function new_id() {
		return strtolower( wp_generate_password( 24, false ) );
	}

	/** @return string path, or '' for anything that is not an id we made */
	public static function path( $id, $suffix = '.zip' ) {
		return preg_match( '/^[a-z0-9]{24}$/', (string) $id ) && self::dir() !== '' ? self::dir() . '/' . $id . $suffix : '';
	}

	/** Remove leftovers older than a day. */
	public static function sweep() {
		$dir = self::dir();
		foreach ( '' === $dir ? array() : (array) glob( $dir . '/*.{zip,part}', GLOB_BRACE ) as $f ) {
			if ( filemtime( $f ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $f );
			}
		}
	}

	/**
	 * Other things a Starter Site carries because its pages or forms point at them by id: the Bookings
	 * extension's bookables, for one. An extension adds its post type through the filter:
	 *
	 *   'fw_bookable' => array(
	 *       'extension' => 'bookings',              // switched on by the import
	 *       'meta'      => array( '_fw_bookable' ), // post meta that travels
	 *       'private'   => array( 'notify_email' ), // keys inside that meta that stay home
	 *       'ids'       => array( 'bookable' ),     // settings holding one id of this type
	 *       'keyed'     => array( 'choose' ),       // settings keyed by ids of this type
	 *       'sanitize'  => callable,                // run over each meta array on import
	 *   )
	 *
	 * Only the ones something exported points at go in the package (records.json).
	 *
	 * @return array post type => settings
	 */
	public static function record_types() {
		$out = array();
		foreach ( (array) apply_filters( 'fw_starter_site_records', array() ) as $type => $t ) {
			if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_-]{1,20}$/', $type ) || ! is_array( $t ) || ! post_type_exists( $type ) ) {
				continue;
			}
			$t = array_merge( array( 'extension' => '', 'meta' => array(), 'private' => array(), 'ids' => array(), 'keyed' => array(), 'sanitize' => null ), $t );
			foreach ( array( 'meta', 'private', 'ids', 'keyed' ) as $k ) {
				$t[ $k ] = array_values( array_filter( (array) $t[ $k ], 'is_string' ) );
			}
			$out[ $type ] = $t;
		}
		return $out;
	}

	/**
	 * What extensions add to a package beside pages (data.json): a shop's products, for instance.
	 *
	 *   add_filter( 'fw_starter_site_parts', function ( $parts ) {
	 *       $parts['shop'] = array(
	 *           'extension' => 'shop',                // marked as needed when the part has data
	 *           'label'     => 'Shop products',
	 *           'export'    => function ( array $ctx ) { … return $data; },   // [] = nothing to carry
	 *           'import'    => function ( array $data, array $ctx ) { … },   // see below
	 *           'describe'  => function ( array $data ) { return '6 products'; },  // optional
	 *           'terms'     => array( 'shop_products' => array( 'categories' => 'fw_product_cat' ) ), // element settings that hold category ids
	 *       );
	 *       return $parts;
	 *   } );
	 *
	 * export $ctx: { page: fn( $post_id ) => the page's key in this package, or '' ; need: fn( $slug ) marks
	 * another extension as needed }. What it returns is made portable like any page (addresses and pictures
	 * of the site become tokens; the pictures travel in media/).
	 *
	 * import gets the data with every token turned into this site's addresses, after the pages exist and
	 * before they are filled. $ctx: { page_id: fn( $key ) => the new page's id, status: 'publish'|'draft' }.
	 * It returns WP_Error, or what undo needs: { posts: [ ids it made ], terms: { id: taxonomy },
	 * options: { name: value before }, warnings: [ text ] }.
	 *
	 * @return array name => settings
	 */
	public static function data_parts() {
		$out = array();
		foreach ( (array) apply_filters( 'fw_starter_site_parts', array() ) as $name => $p ) {
			if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9_-]{1,30}$/', $name ) || ! is_array( $p ) || ! isset( $p['export'], $p['import'] ) || ! is_callable( $p['export'] ) || ! is_callable( $p['import'] ) ) {
				continue;
			}
			$out[ $name ] = array_merge( array( 'extension' => '', 'label' => $name, 'describe' => null, 'terms' => array() ), $p );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Tokens
	 * ------------------------------------------------------------------ */

	public static function token( $kind, $key = '', $slashes = 0, $size = '' ) {
		return '{{upk' . ( $slashes ? min( 9, (int) $slashes ) : '' ) . ':' . $kind . ( '' !== (string) $key ? ':' . $key : '' ) . ( '' !== $size ? '|' . $size : '' ) . '}}';
	}

	/**
	 * Names of the media files some JSON text points at.
	 *
	 * @return array file name => true
	 */
	public static function media_in( $json ) {
		$out = array();
		if ( preg_match_all( self::TOKEN, (string) $json, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $t ) {
				if ( 'media' === $t[2] || 'att' === $t[2] ) {
					$out[ $t[3] ?? '' ] = true;
				}
			}
		}
		unset( $out[''] );
		return $out;
	}

	/**
	 * Run a callback over every string of a nested value.
	 *
	 * @param mixed    $v
	 * @param callable $fn ( string $s ) => mixed
	 */
	public static function walk( $v, $fn ) {
		if ( is_string( $v ) ) {
			return $fn( $v );
		}
		if ( is_array( $v ) ) {
			$out = array();
			foreach ( $v as $k => $x ) {
				// A few settings are keyed by an id, which is then a token too.
				$k         = is_string( $k ) && false !== strpos( $k, '{{upk' ) ? (string) $fn( $k ) : $k;
				$out[ $k ] = self::walk( $x, $fn );
			}
			return $out;
		}
		return $v;
	}

	/**
	 * Turn tokens into this site's own addresses and ids.
	 *
	 * @param mixed $v
	 * @param array $map { media: file=>attachment id, page: key=>post id, form, snippet, menu: key=>id }
	 */
	public static function resolve( $v, array $map ) {
		static $urls = array(); // address lookups repeat a lot within one request
		return self::walk( $v, function ( $s ) use ( $map, &$urls ) {
			if ( false === strpos( $s, '{{upk' ) ) {
				return $s;
			}
			return preg_replace_callback( self::TOKEN, function ( $t ) use ( $map, &$urls ) {
				$kind = $t[2];
				$key  = $t[3] ?? '';
				$size = $t[4] ?? '';
				switch ( $kind ) {
					case 'home':
						$out = untrailingslashit( home_url() );
						break;
					case 'page':
						$id  = (int) ( $map['page'][ $key ] ?? 0 );
						$out = $id ? self::address( $id ) : home_url( '/' );
						break;
					case 'att':
						$id = (int) ( $map['media'][ $key ] ?? 0 );
						return $id ? (string) $id : '';
					case 'media':
						$id = (int) ( $map['media'][ $key ] ?? 0 );
						$ck = $id . '|' . $size;
						if ( ! isset( $urls[ $ck ] ) ) {
							$urls[ $ck ] = $id ? self::media_url( $id, $size ) : '';
						}
						$out = $urls[ $ck ];
						break;
					case 'term':
						$dot = strpos( $key, '.' );
						$t   = false !== $dot ? get_term_by( 'slug', substr( $key, $dot + 1 ), substr( $key, 0, $dot ) ) : null;
						return $t && ! is_wp_error( $t ) ? (string) $t->term_id : '';
					case 'post':
						// "type.slug": the id the part that brought it in reported, else the post with that slug here.
						$id = (int) ( $map['post'][ $key ] ?? 0 );
						$dot = strpos( $key, '.' );
						if ( ! $id && false !== $dot ) {
							$p  = get_page_by_path( substr( $key, $dot + 1 ), OBJECT, substr( $key, 0, $dot ) );
							$id = $p ? (int) $p->ID : 0;
						}
						return $id ? (string) $id : '';
					default:
						$id = (int) ( $map[ $kind ][ $key ] ?? 0 );
						return $id ? (string) $id : '';
				}
				$n = (int) $t[1];
				return $n ? str_replace( '/', str_repeat( '\\', $n ) . '/', $out ) : $out;
			}, $s );
		} );
	}

	/** A page's final address, also while it is still a draft. */
	private static function address( $id ) {
		$p = get_post( $id );
		if ( ! $p ) {
			return home_url( '/' );
		}
		if ( 'publish' !== $p->post_status ) {
			$p              = clone $p;
			$p->post_status = 'publish';
			$p->filter      = 'sample';
		}
		return (string) get_permalink( $p );
	}

	private static function media_url( $id, $size ) {
		$url = (string) wp_get_attachment_url( $id );
		if ( '' !== $size ) {
			list( $w, $h ) = array_map( 'intval', explode( 'x', $size ) );
			$meta          = wp_get_attachment_metadata( $id );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
				if ( (int) ( $s['width'] ?? 0 ) === $w && (int) ( $s['height'] ?? 0 ) === $h && ! empty( $s['file'] ) ) {
					return str_replace( wp_basename( $url ), $s['file'], $url );
				}
			}
		}
		return $url;
	}

	/* ------------------------------------------------------------------ *
	 * What the parts of Theme Settings are
	 * ------------------------------------------------------------------ */

	/** Settings that stay on their own site: analytics ids, scripts, maintenance, tools. */
	public static function setting_stays( $key, $value = null ) {
		$stays = function_exists( 'unysonplus_settings_io_exclude_keys' )
			? unysonplus_settings_io_exclude_keys()
			: (array) apply_filters( 'unysonplus_settings_io_exclude_keys', array( 'misc_analytics', 'misc_performance', 'misc_maintenance', 'misc_404', 'misc_custom_scripts' ) );
		$stays = array_merge( $stays, array( 'misc_dev_tools', 'misc_reset_settings', 'misc_export_import', 'theme_image_sizes', 'woo_pointer', 'ix_sitewide_list', 'icon_pack_library', 'icon_pack_browse', 'icon_pack_upload', 'sc_eldesigns_manager', 'custom_fonts' ) );
		if ( in_array( $key, $stays, true ) || ! preg_match( '/^[A-Za-z0-9_-]+$/', (string) $key ) || preg_match( '/^demo_|_note$/', $key ) ) {
			return true;
		}
		// The preset pickers are buttons, not values; the real preset lists are arrays.
		return ( '_presets' === substr( $key, -8 ) || '_presets_list' === substr( $key, -13 ) ) && ! is_array( $value );
	}

	/** Does this setting belong to the header or footer (a separate choice), rather than the look? */
	public static function setting_is_chrome( $key ) {
		return (bool) preg_match( '/^(header|mobile|drawer|nav|offcanvas|menu|topbar|main|bottombar|footer|pre_footer|main_footer|post_footer|copyright)_/', $key );
	}

	/** Is the Unyson+ theme (or a child of it) running here? */
	public static function theme_ready() {
		return function_exists( 'unysonplus_hf_regenerate_css' );
	}
}

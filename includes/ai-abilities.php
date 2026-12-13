<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * AI Assistant abilities for Starter Sites (a whole site as one .zip; see FW_Template_Library_Package).
 *
 *   starter-site-export   make the .zip of this site
 *   starter-site-import   look inside a .zip, then import it (two steps)
 *   starter-site-undo     list past imports, or undo one
 */

if ( ! function_exists( 'fw_ext_template_library_ai_register' ) ) :

	function fw_ext_template_library_ai_register() {
		if ( ! function_exists( 'fw_ai_register_ability' ) ) {
			return;
		}

		fw_ai_register_ability( 'starter-site-export', array(
			'label'       => __( 'Export this site as a Starter Site', 'fw' ),
			'description' => 'Makes a Starter Site: one .zip with this site\'s pages, look (Theme Settings), header & footer, menus, forms and photos, ready to import on another Unyson+ site. Changes nothing here. pages: page ids (default: every published page). parts: look, header, menus, posts (default: look, header, menus; posts adds the newest 50 posts of each kind). Never included: analytics ids and scripts, form entries and recipients, users, and a child theme\'s own CSS and files. Returns screen (the Import / Export screen), download (a link for the person, who must be signed in as an administrator; the file is kept a day), what it holds, and warnings to pass on.',
			'input'       => array(
				'title'       => array( 'type' => 'string', 'description' => 'Its name (default: the site\'s name).' ),
				'description' => array( 'type' => 'string' ),
				'pages'       => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
				'parts'       => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'look', 'header', 'menus', 'posts' ) ) ),
			),
			'permission'  => 'manage_options',
			'readonly'    => true,
			'execute'     => function ( $in = array() ) {
				$in    = (array) $in;
				$pages = isset( $in['pages'] ) ? array_map( 'intval', (array) $in['pages'] ) : get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 200, 'fields' => 'ids' ) );
				FW_Template_Library_Package::sweep();
				$export = new FW_Template_Library_Export( array(
					'title'       => sanitize_text_field( (string) ( $in['title'] ?? '' ) ),
					'description' => sanitize_textarea_field( (string) ( $in['description'] ?? '' ) ),
					'pages'       => $pages,
					'parts'       => isset( $in['parts'] ) ? (array) $in['parts'] : array( 'look', 'header', 'menus' ),
				) );
				$r = $export->build();
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				return array(
					'file'     => $r['file'],
					'size'     => size_format( $r['size'], 1 ),
					'download' => add_query_arg( array( 'page' => 'fw-template-library', 'tab' => 'starter-sites', 'get' => $r['id'], 'file' => $r['file'] ), admin_url( 'admin.php' ) ),
					'screen'   => admin_url( 'admin.php?page=fw-template-library&tab=starter-sites' ),
					'contents' => $r['counts'],
					'warnings' => $r['warnings'],
				);
			},
		) );

		fw_ai_register_ability( 'starter-site-import', array(
			'label'       => __( 'Import a Starter Site', 'fw' ),
			'description' => 'Adds a Starter Site .zip (made by starter_site_export or the Template Library) to this site. TWO STEPS. 1) url only: downloads it, changes nothing, returns job and what is inside (pages, parts, extensions it needs, notes) — tell the person, including any note about custom code. 2) job + confirm: true, after they agree. mode "add" (default): pages come in as drafts (publish: true to publish them) and the site\'s home page, menus and look stay; "fresh" (new sites only): pages go live, its home page, menus, look, header and footer take over. pages: page keys (default all). parts: look, header, menus, forms, posts (default for add: menus, forms; for fresh: everything). look and header replace Theme Settings for the WHOLE site: say so first. Existing pages are never overwritten. If it returns done: false, call again with just the job. starter_site_undo reverts all of it.',
			'input'       => array(
				'url'        => array( 'type' => 'string', 'description' => 'A public http(s) address of the .zip.' ),
				'job'        => array( 'type' => 'string', 'description' => 'From step 1.' ),
				'confirm'    => array( 'type' => 'boolean', 'default' => false ),
				'mode'       => array( 'type' => 'string', 'enum' => array( 'add', 'fresh' ), 'default' => 'add' ),
				'publish'    => array( 'type' => 'boolean', 'default' => false ),
				'pages'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'parts'      => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'look', 'header', 'menus', 'forms', 'posts' ) ) ),
				'extensions' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Installed extensions from step 1 to turn on first.' ),
			),
			'permission'  => 'manage_options',
			'destructive' => true,
			'execute'     => 'fw_ext_template_library_ai_import',
		) );

		fw_ai_register_ability( 'starter-site-undo', array(
			'label'       => __( 'Undo a Starter Site import', 'fw' ),
			'description' => 'With no id: lists past Starter Site imports. With id and confirm: true: undoes that import — removes the pages, menus, forms and photos it added and puts Theme Settings, the home page and menu places back. Pages edited since go to the Trash; settings changed since and photos now used elsewhere are kept (reported in kept). Ask the person first.',
			'input'       => array(
				'id'      => array( 'type' => 'string' ),
				'confirm' => array( 'type' => 'boolean', 'default' => false ),
			),
			'permission'  => 'manage_options',
			'destructive' => true,
			'execute'     => function ( $in = array() ) {
				$id = (string) ( $in['id'] ?? '' );
				if ( '' === $id || empty( $in['confirm'] ) ) {
					$out = array();
					foreach ( FW_Template_Library_Import::records() as $k => $r ) {
						if ( '' === $id || $id === $k ) {
							$out[] = array( 'id' => $k, 'title' => $r['title'], 'date' => wp_date( 'Y-m-d H:i', (int) $r['date'] ), 'added' => count( $r['posts'] ), 'photos' => count( $r['media'] ), 'settings_changed' => count( $r['settings'] ), 'finished' => ! empty( $r['finished'] ) );
						}
					}
					return array( 'imports' => $out, 'next' => $out ? 'To undo one, tell the person what goes and call again with its id and confirm: true.' : 'There are no imports to undo.' );
				}
				return FW_Template_Library_Import::undo( $id );
			},
		) );
	}

	function fw_ext_template_library_ai_import( $in = array() ) {
		$in  = (array) $in;
		$job = (string) ( $in['job'] ?? '' );

		if ( '' === $job ) {
			$url = trim( (string) ( $in['url'] ?? '' ) );
			if ( ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'upk_url', 'Give url: a public http(s) address of a Starter Site .zip.' );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			FW_Template_Library_Package::sweep();
			$tmp = download_url( $url, 120 ); // refuses local and private addresses
			if ( is_wp_error( $tmp ) ) {
				return new WP_Error( 'upk_url', 'Could not download it: ' . $tmp->get_error_message() );
			}
			$job  = FW_Template_Library_Package::new_id();
			$path = FW_Template_Library_Package::path( $job );
			if ( '' === $path || ! copy( $tmp, $path ) ) {
				wp_delete_file( $tmp );
				return new WP_Error( 'upk_dir', 'The uploads folder is not writable.' );
			}
			wp_delete_file( $tmp );
			$r = FW_Template_Library_Import::inspect( $job );
			if ( is_wp_error( $r ) ) {
				wp_delete_file( $path );
				return $r;
			}
			$r['next'] = 'Nothing has changed yet. Tell the person what is inside, then call again with job and confirm: true after they agree.';
			return $r;
		}

		if ( get_option( FW_Template_Library_Import::JOB . $job ) ) {
			$choices = null; // under way
		} else {
			$look = FW_Template_Library_Import::inspect( $job );
			if ( is_wp_error( $look ) ) {
				return $look;
			}
			if ( empty( $in['confirm'] ) ) {
				$look['next'] = 'Nothing has changed yet. Call again with job and confirm: true after the person agrees.';
				return $look;
			}
			$fresh   = 'fresh' === ( $in['mode'] ?? 'add' );
			$choices = array(
				'fresh'      => $fresh,
				'status'     => ! empty( $in['publish'] ) ? 'publish' : 'draft',
				'pages'      => isset( $in['pages'] ) ? (array) $in['pages'] : array_column( $look['pages'], 'key' ),
				'parts'      => isset( $in['parts'] ) ? (array) $in['parts'] : ( $fresh ? array( 'look', 'header', 'menus', 'forms', 'posts' ) : array( 'menus', 'forms' ) ),
				'extensions' => (array) ( $in['extensions'] ?? array() ),
			);
		}
		$r = FW_Template_Library_Import::run( $job, $choices, 40 );
		if ( ! is_wp_error( $r ) && empty( $r['done'] ) ) {
			$r['job']  = $job;
			$r['next'] = 'Not finished: call again with just the job.';
		}
		return $r;
	}

	add_action( 'fw_ai_assistant_register_abilities', 'fw_ext_template_library_ai_register' );
endif;

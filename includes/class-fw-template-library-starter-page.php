<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Template Library → "Starter Sites: Import / Export": the screen and the requests behind it.
 * The work itself is FW_Template_Library_Export and FW_Template_Library_Import.
 */
class FW_Template_Library_Starter_Page {

	const CAPABILITY = 'manage_options';
	const NONCE      = 'fw_starter_sites';

	/** Most a single upload may be (512 MB). */
	const MAX_UPLOAD = 536870912;

	/** @var FW_Extension_Template_Library */
	private $extension;

	public function __construct( FW_Extension_Template_Library $extension ) {
		$this->extension = $extension;
		foreach ( array( 'export', 'upload', 'run', 'cancel', 'undo' ) as $do ) {
			add_action( 'wp_ajax_fw_starter_' . $do, array( $this, 'ajax_' . $do ) );
		}
		add_action( 'admin_post_fw_starter_download', array( $this, 'download' ) );
	}

	public static function url() {
		return admin_url( 'admin.php?page=fw-template-library&tab=starter-sites' );
	}

	/** Address a finished export is downloaded from (signed-in administrators only). */
	public static function download_url( $id, $file ) {
		return add_query_arg( array(
			'action'   => 'fw_starter_download',
			'id'       => $id,
			'file'     => $file,
			'_wpnonce' => wp_create_nonce( self::NONCE ),
		), admin_url( 'admin-post.php' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Requests
	 * ------------------------------------------------------------------ */

	private function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'fw' ) ), 403 );
		}
	}

	private function reply( $r ) {
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( $r );
	}

	private static function in( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- guard() ran first
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : '';
	}

	private static function in_list( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- guard() ran first
		return isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? array_map( 'sanitize_text_field', array_filter( wp_unslash( $_POST[ $key ] ), 'is_string' ) ) : array();
	}

	/** @internal */
	public function ajax_export() {
		$this->guard();
		$export = new FW_Template_Library_Export( array(
			'title'       => sanitize_text_field( self::in( 'title' ) ),
			'description' => sanitize_textarea_field( self::in( 'description' ) ),
			'pages'       => array_map( 'intval', self::in_list( 'pages' ) ),
			'parts'       => self::in_list( 'parts' ),
		) );
		$r = $export->build();
		if ( ! is_wp_error( $r ) ) {
			$r['url']  = self::download_url( $r['id'], $r['file'] );
			$r['size'] = size_format( $r['size'], 1 );
		}
		$this->reply( $r );
	}

	/** @internal */
	public function download() {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fw' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- checked above
		$path = FW_Template_Library_Package::path( isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '' );
		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'That file is no longer on the server. Export it again.', 'fw' ), 404 );
		}
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : ''; // phpcs:ignore WordPress.Security
		$name = preg_match( '/\.zip$/', $name ) ? $name : 'starter-site.zip';
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * @internal One piece of an upload. Files come in small pieces, so the host's upload limit does not matter.
	 */
	public function ajax_upload() {
		$this->guard();
		FW_Template_Library_Package::sweep();
		$index = (int) self::in( 'index' );
		$count = (int) self::in( 'count' );
		$id    = 0 === $index ? FW_Template_Library_Package::new_id() : self::in( 'job' );
		$part  = FW_Template_Library_Package::path( $id, '.part' );
		$bytes = isset( $_FILES['piece']['tmp_name'] ) && empty( $_FILES['piece']['error'] ) && is_uploaded_file( $_FILES['piece']['tmp_name'] ) // phpcs:ignore WordPress.Security
			? file_get_contents( $_FILES['piece']['tmp_name'] ) : false; // phpcs:ignore WordPress
		if ( '' === $part || false === $bytes || ( $index > 0 && ! is_file( $part ) ) || $count < 1 || $index >= $count ) {
			$this->reply( new WP_Error( 'upk_upload', __( 'The upload did not go through. Try again.', 'fw' ) ) );
		}
		// Pieces arrive in order; a file that has grown past the limit is refused.
		if ( $index > 0 && filesize( $part ) + strlen( $bytes ) > self::MAX_UPLOAD ) {
			wp_delete_file( $part );
			$this->reply( new WP_Error( 'upk_upload', __( 'That file is too large.', 'fw' ) ) );
		}
		if ( strlen( $bytes ) !== file_put_contents( $part, $bytes, $index > 0 ? FILE_APPEND : 0 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->reply( new WP_Error( 'upk_upload', __( 'The server could not save the upload (is the disk full?).', 'fw' ) ) );
		}
		if ( $index + 1 < $count ) {
			wp_send_json_success( array( 'job' => $id ) );
		}
		$zip = FW_Template_Library_Package::path( $id );
		rename( $part, $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$r = FW_Template_Library_Import::inspect( $id );
		if ( is_wp_error( $r ) ) {
			wp_delete_file( $zip );
		}
		$this->reply( $r );
	}

	/** @internal */
	public function ajax_run() {
		$this->guard();
		$choices = null;
		if ( '1' === self::in( 'start' ) ) {
			$choices = array(
				'fresh'      => '1' === self::in( 'fresh' ),
				'status'     => self::in( 'status' ),
				'pages'      => self::in_list( 'pages' ),
				'parts'      => self::in_list( 'parts' ),
				'extensions' => self::in_list( 'extensions' ),
			);
		}
		$this->reply( FW_Template_Library_Import::run( self::in( 'job' ), $choices ) );
	}

	/** @internal Throw a waiting upload away. */
	public function ajax_cancel() {
		$this->guard();
		$path = FW_Template_Library_Package::path( self::in( 'job' ) );
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
		wp_send_json_success();
	}

	/** @internal */
	public function ajax_undo() {
		$this->guard();
		$this->reply( FW_Template_Library_Import::undo( self::in( 'job' ) ) );
	}

	/* ------------------------------------------------------------------ *
	 * The screen
	 * ------------------------------------------------------------------ */

	public function enqueue() {
		$v = $this->extension->manifest->get( 'version' );
		wp_enqueue_style( 'fw-ext-starter-sites', $this->extension->get_uri( '/static/css/starter-sites.css' ), array(), $v );
		wp_enqueue_script( 'fw-ext-starter-sites', $this->extension->get_uri( '/static/js/starter-sites.js' ), array(), $v, true );
		wp_localize_script( 'fw-ext-starter-sites', 'upwStarter', array(
			'ajax'       => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( self::NONCE ),
			'extensions' => admin_url( 'admin.php?page=fw-extensions' ),
			'piece'      => (int) max( 262144, min( 2097152, wp_max_upload_size() ? floor( wp_max_upload_size() * 0.8 ) : 1048576 ) ),
			'i18n'       => array(
				'uploading'   => __( 'Uploading…', 'fw' ),
				'checking'    => __( 'Checking the file…', 'fw' ),
				'notZip'      => __( 'Choose a Starter Site .zip file.', 'fw' ),
				'failed'      => __( 'Something went wrong. Try again.', 'fw' ),
				'exporting'   => __( 'Making the .zip…', 'fw' ),
				'exported'    => __( 'Your Starter Site is ready: %1$s (%2$s). The download starts by itself.', 'fw' ),
				'download'    => __( 'Download it again', 'fw' ),
				'know'        => __( 'Good to know', 'fw' ),
				'version'     => __( 'Version %s', 'fw' ),
				'pages'       => __( 'Pages', 'fw' ),
				'home'        => __( 'Home page', 'fw' ),
				'taken'       => __( 'a page with this address exists; the new one gets its own', 'fw' ),
				'look'        => __( 'The look: colours, fonts, buttons and styles', 'fw' ),
				'header'      => __( 'The header and footer', 'fw' ),
				'menus'       => __( 'Menus (%d)', 'fw' ),
				'forms'       => __( 'Forms (%d)', 'fw' ),
				'posts'       => __( 'Sample posts (%d)', 'fw' ),
				'photos'      => __( 'Photos in this file: %d. The ones your choices use are added to the Media Library.', 'fw' ),
				'wholeSite'   => __( 'Changes your whole site, not only the new pages.', 'fw' ),
				'needs'       => __( 'It uses these extensions', 'fw' ),
				'turnOn'      => __( 'Turn on %s', 'fw' ),
				'notHere'     => __( '%s is not installed. Install it under Unyson+ → Extensions, or import without it.', 'fw' ),
				/* translators: %s: element names */
				'elements'    => __( 'It also downloads these elements from the Shortcodes Library: %s.', 'fw' ),
				'also'        => __( 'Also import', 'fw' ),
				'openExt'     => __( 'Open Extensions', 'fw' ),
				'modeAdd'     => __( 'Add to this site', 'fw' ),
				'modeAddText' => __( 'New pages come in as drafts. Your home page, menus and look stay as they are.', 'fw' ),
				'modeFresh'   => __( 'Start fresh', 'fw' ),
				'modeFreshText' => __( 'For a new site. Pages go live, with the Starter Site\'s home page, menus and look.', 'fw' ),
				'import'      => __( 'Import', 'fw' ),
				'cancel'      => __( 'Cancel', 'fw' ),
				'keepOpen'    => __( 'Keep this page open.', 'fw' ),
				'done'        => __( 'Your Starter Site is in.', 'fw' ),
				'doneDraft'   => __( 'Your Starter Site is in. Its pages are drafts: look them over, then publish the ones you want.', 'fw' ),
				'layoutsOff'  => __( 'Its header and footer layouts are in Theme Builder, switched off. Turn on the ones you want there.', 'fw' ),
				'viewSite'    => __( 'View your site', 'fw' ),
				'view'        => __( 'View', 'fw' ),
				'edit'        => __( 'Edit', 'fw' ),
				'again'       => __( 'Try again', 'fw' ),
				'undo'        => __( 'Undo this import', 'fw' ),
				'undoPart'    => __( 'Undo what was added', 'fw' ),
				'undoSure'    => __( 'Undo this import? Its pages, menus and photos are removed, and your settings go back to what they were. Anything you changed since is kept.', 'fw' ),
				'undoing'     => __( 'Undoing…', 'fw' ),
				'undone'      => __( 'Undone. Your site is back as it was.', 'fw' ),
				'kept'        => __( 'Kept:', 'fw' ),
				'freshSure'   => __( 'Start fresh changes your home page, menus and look. Use it on a new site. Continue?', 'fw' ),
			),
		) );
	}

	private static function pages_for_export() {
		$skip = array_filter( array_map( 'intval', array(
			get_option( 'wp_page_for_privacy_policy' ),
			get_option( 'woocommerce_shop_page_id' ),
			get_option( 'woocommerce_cart_page_id' ),
			get_option( 'woocommerce_checkout_page_id' ),
			get_option( 'woocommerce_myaccount_page_id' ),
			get_option( 'woocommerce_refund_returns_page_id' ),
		) ) );
		$out = array();
		foreach ( get_pages( array( 'post_status' => array( 'publish', 'draft', 'private' ), 'sort_column' => 'menu_order,post_title' ) ) as $p ) {
			$out[] = array(
				'id'    => $p->ID,
				'title' => '' !== $p->post_title ? $p->post_title : __( '(no title)', 'fw' ),
				'draft' => 'publish' !== $p->post_status,
				'on'    => 'publish' === $p->post_status && ! in_array( $p->ID, $skip, true ),
				'front' => (int) get_option( 'page_on_front' ) === $p->ID,
			);
		}
		return $out;
	}

	public function render() {
		$theme   = FW_Template_Library_Package::theme_ready();
		$pages   = self::pages_for_export();
		$records = FW_Template_Library_Import::records();
		// An export made by the AI Assistant: its link opens this screen, which hands over the file.
		$get = isset( $_GET['get'], $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['get'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$get = '' !== $get && is_file( (string) FW_Template_Library_Package::path( $get ) ) ? self::download_url( $get, sanitize_file_name( wp_unslash( $_GET['file'] ) ) ) : ''; // phpcs:ignore WordPress.Security
		?>
		<div class="upw-ss" id="upw-ss">
			<p class="description">
				<?php esc_html_e( 'A Starter Site is a whole website in one .zip: its pages, look, header and footer, menus, forms and photos. Import one to start a site from it, or export this site to use it somewhere else.', 'fw' ); ?>
			</p>

			<?php if ( ! class_exists( 'ZipArchive' ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'This server cannot read .zip files (the PHP zip extension is missing). Ask your web host to turn it on.', 'fw' ); ?></p></div>
			<?php endif; ?>

			<?php if ( '' !== $get ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'Your Starter Site is ready.', 'fw' ); ?> <a class="button button-primary" href="<?php echo esc_url( $get ); ?>"><?php esc_html_e( 'Download it', 'fw' ); ?></a></p></div>
			<?php endif; ?>

			<section class="upw-ss__card" aria-labelledby="upw-ss-import-h">
				<h2 id="upw-ss-import-h"><?php esc_html_e( 'Import', 'fw' ); ?></h2>
				<div id="upw-ss-import">
					<p><?php esc_html_e( 'Choose a Starter Site .zip. You will see what is inside and choose what to add before anything changes. Nothing you already have is overwritten, and you can undo the whole import.', 'fw' ); ?></p>
					<label class="upw-ss__drop" id="upw-ss-drop">
						<input type="file" id="upw-ss-file" accept=".zip,application/zip">
						<span class="dashicons dashicons-upload" aria-hidden="true"></span>
						<span><strong><?php esc_html_e( 'Choose a .zip file', 'fw' ); ?></strong> <?php esc_html_e( 'or drop it here', 'fw' ); ?></span>
					</label>
				</div>
				<div id="upw-ss-preview" hidden></div>
				<div id="upw-ss-status" class="upw-ss__status" role="status" aria-live="polite"></div>
			</section>

			<section class="upw-ss__card" aria-labelledby="upw-ss-export-h">
				<h2 id="upw-ss-export-h"><?php esc_html_e( 'Export', 'fw' ); ?></h2>
				<form id="upw-ss-export">
					<p><?php esc_html_e( 'Choose what goes in the .zip. Photos, forms and snippets the pages use come along by themselves.', 'fw' ); ?></p>
					<div class="upw-ss__cols">
						<div>
							<p>
								<label for="upw-ss-title"><strong><?php esc_html_e( 'Name', 'fw' ); ?></strong></label><br>
								<input type="text" id="upw-ss-title" name="title" class="regular-text" value="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
							</p>
							<p>
								<label for="upw-ss-desc"><strong><?php esc_html_e( 'Description', 'fw' ); ?></strong></label><br>
								<textarea id="upw-ss-desc" name="description" class="regular-text" rows="3"></textarea>
							</p>
							<fieldset>
								<legend><strong><?php esc_html_e( 'Also include', 'fw' ); ?></strong></legend>
								<label><input type="checkbox" name="parts[]" value="look" <?php checked( $theme ); ?> <?php disabled( ! $theme ); ?>> <?php esc_html_e( 'The look: colours, fonts, buttons and styles', 'fw' ); ?></label>
								<label><input type="checkbox" name="parts[]" value="header" <?php checked( $theme ); ?> <?php disabled( ! $theme ); ?>> <?php esc_html_e( 'The header and footer', 'fw' ); ?></label>
								<label><input type="checkbox" name="parts[]" value="menus" checked> <?php esc_html_e( 'Menus', 'fw' ); ?></label>
								<label><input type="checkbox" name="parts[]" value="posts"> <?php esc_html_e( 'Sample posts (the newest 50 of each kind)', 'fw' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Never included: analytics and scripts, form entries and who receives them, users, and a child theme\'s own files.', 'fw' ); ?></p>
						</div>
						<fieldset>
							<legend><strong><?php esc_html_e( 'Pages', 'fw' ); ?></strong></legend>
							<p class="upw-ss__all"><button type="button" class="button-link" data-all="1"><?php esc_html_e( 'Select all', 'fw' ); ?></button> · <button type="button" class="button-link" data-all="0"><?php esc_html_e( 'Select none', 'fw' ); ?></button></p>
							<div class="upw-ss__list">
								<?php foreach ( $pages as $p ) : ?>
									<label><input type="checkbox" name="pages[]" value="<?php echo (int) $p['id']; ?>" <?php checked( $p['on'] ); ?>> <?php echo esc_html( $p['title'] ); ?>
										<?php if ( $p['front'] ) : ?><em><?php esc_html_e( 'Home page', 'fw' ); ?></em><?php endif; ?>
										<?php if ( $p['draft'] ) : ?><em><?php esc_html_e( 'Draft', 'fw' ); ?></em><?php endif; ?>
									</label>
								<?php endforeach; ?>
								<?php if ( ! $pages ) : ?><p><?php esc_html_e( 'This site has no pages yet.', 'fw' ); ?></p><?php endif; ?>
							</div>
						</fieldset>
					</div>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Export', 'fw' ); ?></button></p>
					<div class="upw-ss__status" role="status" aria-live="polite" id="upw-ss-export-status"></div>
				</form>
			</section>

			<?php if ( $records ) : ?>
				<section class="upw-ss__card" aria-labelledby="upw-ss-past-h">
					<h2 id="upw-ss-past-h"><?php esc_html_e( 'Past imports', 'fw' ); ?></h2>
					<ul class="upw-ss__past">
						<?php foreach ( $records as $id => $r ) : ?>
							<li>
								<span>
									<strong><?php echo esc_html( '' !== $r['title'] ? $r['title'] : __( 'Starter Site', 'fw' ) ); ?></strong>
									<?php
									echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r['date'] ) );
									if ( empty( $r['finished'] ) ) {
										echo ' · ' . esc_html__( 'not finished', 'fw' );
									}
									?>
								</span>
								<button type="button" class="button" data-undo="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Undo', 'fw' ); ?></button>
							</li>
						<?php endforeach; ?>
					</ul>
					<div class="upw-ss__status" role="status" aria-live="polite" id="upw-ss-undo-status"></div>
				</section>
			<?php endif; ?>
		</div>
		<?php
	}
}

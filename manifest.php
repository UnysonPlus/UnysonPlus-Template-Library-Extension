<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Changelog
 * ----
 * 1.1.14 - Global Templates in the Templates tab. My Templates now lists the site's
 *         Global Templates too (sections and columns saved with "Save as Global
 *         Template"), marked Global. Insert places a synced reference, Edit opens the
 *         template, and Delete moves it to Trash. Before, this panel replaced the
 *         builder's own Templates menu but left them out, so they could not be
 *         inserted while this extension was active.
 *
 * 1.1.13 - In the page builder, templates are a tab of the Library window; My Templates is a filter
 *         in it. With a Page Builder older than 1.7.31 the panel keeps its own window.
 *
 * 1.1.9 - Starter Sites: Import / Export. A whole site (pages, look, header and footer,
 *         menus, forms, photos) as one data-only .zip, under Template Library. Import
 *         previews the package, never overwrites a page, can start a new site from it,
 *         and can be undone. AI abilities: starter-site-export, -import, -undo.
 */

$manifest = [];

$manifest['name']        = __( 'Template Library', 'fw' );
$manifest['slug']        = 'unysonplus-template-library';
$manifest['description'] = __(
	'A browsable library of premade page-builder templates — sections, columns and whole pages. Install one from the catalog and it appears, ready to drop in, under the builder\'s Templates menu. Downloaded templates live in your uploads folder, so the plugin stays lean.',
	'fw'
);

$manifest['version']    = '1.1.16';
$manifest['display']     = true;
$manifest['standalone']  = true;
$manifest['thumbnail']   = 'thumbnail.svg';

// This extension only makes sense alongside the page builder (it feeds premade
// layouts into the builder's Templates menu), so pull in the shortcodes +
// page-builder extensions when it is activated.
$manifest['requirements'] = [
	'extensions' => [
		'shortcodes'   => [],
		'page-builder' => [],
	],
];

// Repository Info
$manifest['github_update'] = 'UnysonPlus/UnysonPlus-Template-Library-Extension';
$manifest['github_repo']   = 'https://github.com/UnysonPlus/UnysonPlus-Template-Library-Extension';
$manifest['github_branch'] = 'master';

// Author Info
$manifest['author']     = 'UnysonPlus';
$manifest['author_uri'] = 'https://www.lastimosa.com.ph/unysonplus';

// Meta
$manifest['license']      = 'GPL-2.0-or-later';
$manifest['text_domain']  = 'fw';
$manifest['requires_php'] = '7.4';
$manifest['requires_wp']  = '5.8';

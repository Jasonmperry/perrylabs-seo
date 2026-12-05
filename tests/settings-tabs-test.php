<?php
/**
 * Regression test: saving one settings tab must never change settings on
 * another tab, every tab that has settings must have a Save button, and
 * unchecking a box (or every box in a group) on the tab you're on must stick.
 *
 * Sandbox only. It logs in as an admin and rewrites plseo_options.
 *
 *   php tests/settings-tabs-test.php /path/to/wp http://127.0.0.1:8089 admin password
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

[ , $wp_root, $base, $user, $pass_word ] = $argv + array( null, null, 'http://127.0.0.1:8089', 'admin', '' );
$_SERVER['HTTP_HOST']   = (string) parse_url( $base, PHP_URL_HOST ) . ':' . (string) parse_url( $base, PHP_URL_PORT );
$_SERVER['REQUEST_URI'] = '/';
require rtrim( (string) $wp_root, '/' ) . '/wp-load.php';

$passed = 0;
$failed = array();
function check( string $name, bool $ok, string $detail = '' ): void {
	global $passed, $failed;
	if ( $ok ) {
		$passed++;
		echo "  ok   $name\n";
	} else {
		$failed[] = $name;
		echo "  FAIL $name" . ( '' !== $detail ? " ($detail)" : '' ) . "\n";
	}
}

/** Fresh read of the stored option, bypassing every cache. */
function stored(): array {
	global $wpdb;
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", PLSEO_Options::OPTION_NAME ) );
	$val = maybe_unserialize( (string) $raw );
	return is_array( $val ) ? array_merge( PLSEO_Options::defaults(), $val ) : PLSEO_Options::defaults();
}

$jar = tempnam( sys_get_temp_dir(), 'plseo' );
function http( string $path, ?array $post = null ): string {
	global $base, $jar;
	$ch = curl_init( $base . $path );
	curl_setopt_array( $ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_COOKIEJAR      => $jar,
		CURLOPT_COOKIEFILE     => $jar,
		CURLOPT_TIMEOUT        => 30,
	) );
	if ( null !== $post ) {
		curl_setopt( $ch, CURLOPT_POST, true );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, http_build_query( $post ) );
	}
	$body = (string) curl_exec( $ch );
	curl_close( $ch );
	return $body;
}

/**
 * Read the settings form on a tab and return what a browser would submit,
 * after $edit has changed some fields. $edit maps a field name to
 * true/false (tick or untick a checkbox) or a string (set a value).
 *
 * @return array{fields: array<int,array{0:string,1:string}>, has_submit: bool, found: bool}
 */
function form_for( string $html, array $edit = array() ): array {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( $html );
	libxml_clear_errors();
	$xp   = new DOMXPath( $doc );
	$form = $xp->query( '//form[@action="options.php"]' )->item( 0 );
	if ( ! $form ) {
		return array( 'fields' => array(), 'has_submit' => false, 'found' => false );
	}
	$fields = array();
	foreach ( $xp->query( './/input|.//select|.//textarea', $form ) as $el ) {
		$name = $el->getAttribute( 'name' );
		if ( '' === $name || $el->hasAttribute( 'disabled' ) ) {
			continue;
		}
		$tag  = strtolower( $el->nodeName );
		$type = strtolower( $el->getAttribute( 'type' ) );
		if ( 'input' === $tag && in_array( $type, array( 'checkbox', 'radio' ), true ) ) {
			$key     = $name . '=' . $el->getAttribute( 'value' );
			$checked = array_key_exists( $key, $edit ) ? (bool) $edit[ $key ] : ( array_key_exists( $name, $edit ) && is_bool( $edit[ $name ] ) ? $edit[ $name ] : $el->hasAttribute( 'checked' ) );
			if ( $checked ) {
				$fields[] = array( $name, $el->getAttribute( 'value' ) ?: 'on' );
			}
			continue;
		}
		if ( 'input' === $tag && in_array( $type, array( 'submit', 'button', 'file' ), true ) ) {
			continue;
		}
		if ( 'select' === $tag ) {
			$value = '';
			$first = null;
			foreach ( $xp->query( './/option', $el ) as $opt ) {
				$first = $first ?? $opt->getAttribute( 'value' );
				if ( $opt->hasAttribute( 'selected' ) ) {
					$value = $opt->getAttribute( 'value' );
				}
			}
			$value = '' !== $value ? $value : (string) $first;
		} elseif ( 'textarea' === $tag ) {
			$value = $el->textContent;
		} else {
			$value = $el->getAttribute( 'value' );
		}
		if ( array_key_exists( $name, $edit ) && is_string( $edit[ $name ] ) ) {
			$value = $edit[ $name ];
		}
		$fields[] = array( $name, $value );
	}
	$has_submit = $xp->query( './/input[@type="submit"]|.//button[@type="submit"]', $form )->length > 0;
	return array( 'fields' => $fields, 'has_submit' => $has_submit, 'found' => true );
}

/** Turn [[name, value], ...] into a POST body that keeps repeated name[] keys. */
function post_body( array $fields ): array {
	$out = array();
	foreach ( $fields as [ $name, $value ] ) {
		$out[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
	}
	return array( implode( '&', $out ) );
}

function submit_tab( string $tab, array $edit = array() ): array {
	global $base, $jar;
	$html = http( '/wp-admin/admin.php?page=' . PLSEO_Admin::MENU_SLUG . '&tab=' . $tab );
	$form = form_for( $html, $edit );
	if ( $form['found'] ) {
		$ch = curl_init( $base . '/wp-admin/options.php' );
		curl_setopt_array( $ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_COOKIEJAR      => $jar,
			CURLOPT_COOKIEFILE     => $jar,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => post_body( $form['fields'] )[0],
		) );
		curl_exec( $ch );
		curl_close( $ch );
	}
	return $form;
}

// Register the settings fields in this process too, so we know each tab's keys.
require_once ABSPATH . 'wp-admin/includes/template.php';
PLSEO_Tabs::register_all();

$all_bools = array_keys( array_filter( PLSEO_Options::defaults(), 'is_bool' ) );
$seed      = array_fill_keys( $all_bools, true );
$seed['sitemap_post_types'] = array( 'post', 'page' );
$seed['ai_crawlers']        = array( 'gptbot' => 'allow' );
$seed['canon_force_https']  = false; // a 301 to https would break the http sandbox.
$all_bools = array_values( array_diff( $all_bools, array( 'canon_force_https' ) ) );

echo "PerryLabs SEO " . PL_SEO_VERSION . " settings tab test\n";

// Log in.
http( '/wp-login.php' );
http( '/wp-login.php', array( 'log' => $user, 'pwd' => $pass_word, 'wp-submit' => 'Log In', 'testcookie' => '1', 'redirect_to' => $base . '/wp-admin/' ) );
$probe = http( '/wp-admin/admin.php?page=' . PLSEO_Admin::MENU_SLUG );
check( 'logged in and settings page loads', false !== strpos( $probe, 'options.php' ) );

// 1. Saving any tab, unchanged, leaves every on-switch on, on every tab.
foreach ( PLSEO_Tabs::tabs() as $tab => $label ) {
	PLSEO_Options::update( $seed );
	$form = submit_tab( $tab );
	check( "$tab: settings form and Save button present", $form['found'] && $form['has_submit'] );
	$now    = stored();
	$turned = array_values( array_filter( $all_bools, static fn( $k ) => true !== (bool) $now[ $k ] ) );
	check( "$tab: saving switched nothing off", array() === $turned, 'switched off: ' . implode( ', ', $turned ) );
}

// 2. Tools tab: IndexNow can be switched on and off, and nothing else moves.
PLSEO_Options::update( array_merge( $seed, array( 'indexnow_enabled' => false ) ) );
submit_tab( 'tools', array( 'plseo_options[indexnow_enabled]' => true ) );
$now = stored();
check( 'tools: IndexNow switched on and saved', true === (bool) $now['indexnow_enabled'] );
submit_tab( 'tools', array( 'plseo_options[indexnow_enabled]' => false ) );
$now = stored();
check( 'tools: IndexNow switched off and saved', false === (bool) $now['indexnow_enabled'] );
check( 'tools: sitemap and llms.txt still on', $now['sitemap_enabled'] && $now['llms_txt_enabled'] && $now['aeo_log_ai_visits'] && $now['noindex_tags'] );

// 3. Unticking a box on the current tab still sticks.
PLSEO_Options::update( $seed );
submit_tab( 'advanced', array( 'plseo_options[noindex_tags]' => false ) );
$now = stored();
check( 'advanced: unticked noindex tags saved as off', false === (bool) $now['noindex_tags'] );
check( 'advanced: other advanced boxes untouched', $now['noindex_authors'] && $now['noindex_search'] );
check( 'advanced: other tabs untouched', $now['sitemap_enabled'] && $now['indexnow_enabled'] && $now['perf_lazy_load'] );

// 4. Unticking every post type on the sitemap tab clears the list.
PLSEO_Options::update( $seed );
submit_tab( 'sitemap', array( 'plseo_options[sitemap_post_types][]=post' => false, 'plseo_options[sitemap_post_types][]=page' => false ) );
$now = stored();
check( 'sitemap: unticking every post type clears the list', array() === array_values( (array) $now['sitemap_post_types'] ), wp_json_encode( $now['sitemap_post_types'] ) );
check( 'sitemap: llms.txt post types untouched', ! empty( $now['llms_txt_include_post_types'] ) );

// 5. AEO tab: the AI crawler matrix saves.
PLSEO_Options::update( $seed );
submit_tab( 'aeo', array( 'plseo_options[ai_crawlers][gptbot]' => 'block' ) );
$now = stored();
check( 'aeo: AI crawler choice saved', 'block' === ( $now['ai_crawlers']['gptbot'] ?? '' ), wp_json_encode( $now['ai_crawlers'] ?? null ) );

// 6. Saves that don't come from a settings tab (REST, CLI, a second
//    sanitize pass) don't wipe anything either.
PLSEO_Options::update( $seed );
$out = PLSEO_Options::sanitize( array( 'twitter_handle' => '@sandbox' ) );
$off = array_values( array_filter( $all_bools, static fn( $k ) => true !== (bool) $out[ $k ] ) );
check( 'partial input with no tab switches nothing off', array() === $off, implode( ', ', $off ) );
check( 'partial input with no tab still saves its value', '@sandbox' === $out['twitter_handle'] );

PLSEO_Options::update( $seed );
@unlink( $jar );
echo "\n$passed passed, " . count( $failed ) . " failed\n";
exit( $failed ? 1 : 0 );

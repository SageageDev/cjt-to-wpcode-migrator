<?php
/**
 * Plugin Name: CJT to WPCode Migrator
 * Description: Review CSS &amp; JavaScript Toolbox blocks and convert selected ones into WPCode code snippets. Tools -&gt; CJT to WPCode.
 * Version: 1.0.0
 * Author: Sage Age Strategies
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CJT_WPCode_Migrator {

	const CAPABILITY = 'manage_options';
	const NONCE_ACTION = 'cjt_wpcode_migrate';
	const TRANSIENT_KEY = 'cjt_wpcode_migration_results';

	/**
	 * CJT's pinPoint column is a bitmask (see CJTBlockModel in
	 * css-javascript-toolbox/models/block.php). Mirrored here so this plugin
	 * doesn't depend on CJT being loaded to decode a value already in the DB.
	 */
	const PIN_FRONTEND              = 0x01;
	const PIN_BACKEND               = 0x02;
	const PIN_PAGES_ALL             = 0x10;
	const PIN_PAGES_CUSTOM          = 0x20;
	const PIN_PAGES_FRONT           = 0x40;
	const PIN_POSTS_ALL             = 0x100;
	const PIN_POSTS_CUSTOM          = 0x200;
	const PIN_POSTS_RECENT          = 0x400;
	const PIN_POSTS_BLOG_INDEX      = 0x800;
	const PIN_CATEGORIES_ALL        = 0x1000;
	const PIN_CATEGORIES_CUSTOM     = 0x2000;
	const PIN_SEARCH                = 0x10000;
	const PIN_ARCHIVE               = 0x20000;
	const PIN_TAG                   = 0x40000;
	const PIN_AUTHOR                = 0x80000;
	const PIN_ATTACHMENT            = 0x100000;
	const PIN_404                   = 0x200000;
	const PIN_EXPRESSIONS           = 0x2000000;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_cjt_wpcode_migrate', array( __CLASS__, 'handle_migrate' ) );
	}

	public static function add_menu() {
		add_management_page(
			'CJT to WPCode Migrator',
			'CJT to WPCode',
			self::CAPABILITY,
			'cjt-wpcode-migrator',
			array( __CLASS__, 'render_page' )
		);
	}

	// =========================================================================
	// Data access
	// =========================================================================

	protected static function tables_exist() {
		global $wpdb;
		$blocks = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}cjtoolbox_blocks'" );
		$files  = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}cjtoolbox_block_files'" );
		return $blocks && $files;
	}

	protected static function wpcode_active() {
		return function_exists( 'wpcode' ) && taxonomy_exists( 'wpcode_location' ) && taxonomy_exists( 'wpcode_type' );
	}

	/**
	 * Every real (non-revision, non-metabox) CJT block, joined to its code file.
	 * A block with more than one file (order > 0) would only return its first
	 * file here -- none of the standard agency blocks have more than one, but
	 * flagging it in the UI (see render_page) rather than silently dropping data.
	 */
	protected static function get_blocks() {
		global $wpdb;
		$blocks_table = $wpdb->prefix . 'cjtoolbox_blocks';
		$files_table  = $wpdb->prefix . 'cjtoolbox_block_files';

		$rows = $wpdb->get_results(
			"SELECT b.id, b.name, b.location, b.state, b.pinPoint,
			        (SELECT COUNT(*) FROM {$files_table} f2 WHERE f2.blockId = b.id) AS file_count,
			        (SELECT f1.code FROM {$files_table} f1 WHERE f1.blockId = b.id ORDER BY f1.`order` ASC LIMIT 1) AS code
			 FROM {$blocks_table} b
			 WHERE b.type = 'block'
			 ORDER BY b.id"
		);

		return $rows ? $rows : array();
	}

	/**
	 * Known, validated transforms for the standard agency block set. These were
	 * reverse-engineered from a site where this exact block set had already been
	 * migrated to WPCode by hand, so the type/location/title choices here are
	 * confirmed correct, not guessed -- WPCode's css/js/html/universal types each
	 * render differently, and getting one wrong means a silently broken snippet.
	 */
	protected static function known_block_map() {
		return array(
			'New Master CSS'                    => array( 'title' => 'Master Styles', 'type' => 'html', 'location' => 'site_wide_header', 'priority' => 10 ),
			'Google Tag Manager Header Snippet'  => array( 'title' => null, 'type' => 'universal', 'location' => 'site_wide_header', 'priority' => 10 ),
			'Google Tag Manager Body Snippet'    => array( 'title' => null, 'type' => 'universal', 'location' => 'site_wide_body', 'priority' => 10 ),
			'Slide In CSS'                       => array( 'title' => 'Slide-in CSS', 'type' => 'css', 'location' => 'site_wide_header', 'priority' => 10 ),
			'Further Script'                     => array( 'title' => 'Further script', 'type' => 'js', 'location' => 'site_wide_header', 'priority' => 2 ),
			'LP formatting'                      => array( 'title' => null, 'type' => 'js', 'location' => 'site_wide_header', 'priority' => 10 ),
			'ACF shortcode'                      => array( 'title' => null, 'type' => 'php', 'location' => 'everywhere', 'priority' => 10 ),
		);
	}

	/**
	 * Distinct values CJT has pinned for a given block + pin type
	 * (wp_cjtoolbox_block_pins: one row per blockId/pin/value, e.g.
	 * pin='pages' value=124 for "restrict to page ID 124").
	 */
	protected static function get_block_pin_values( $block_id, $pin ) {
		global $wpdb;
		$pins_table = $wpdb->prefix . 'cjtoolbox_block_pins';
		return $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT value FROM {$pins_table} WHERE blockId = %d AND pin = %s", $block_id, $pin )
		);
	}

	/**
	 * Translate CJT's pinPoint bitmask + block_pins rows into a WPCode
	 * conditional-logic ruleset.
	 *
	 * Important: WPCode's own "pick a specific Post/Page" rule (type=page,
	 * option=post_id) is a Pro-only feature -- its callback is null in the
	 * Lite version installed on these sites, so selecting it would silently
	 * never restrict anything. The portable free-tier equivalent is the
	 * "Page URL" rule with a "contains" match on the target page's path,
	 * which is what's built here instead.
	 *
	 * WPCode groups are OR'd together; rows within a group are AND'd. Each
	 * CJT-pinned target becomes its own single-row group, so multiple pins
	 * on one block are treated as "any of these".
	 */
	protected static function resolve_conditional_logic( $block_id, $pin_point ) {
		$pin_point      = (int) $pin_point;
		$groups         = array();
		$summary_parts  = array();
		$manual_review  = null;

		// CJT shows a block when ANY of its flags matches the request, and "Entire Website"
		// matches every front-end request -- so with that flag set, other pins restrict nothing.
		if ( $pin_point & self::PIN_FRONTEND ) {
			return array(
				'enabled'       => false,
				'rules'         => array(),
				'summary'       => 'Everywhere',
				'manual_review' => null,
			);
		}

		if ( $pin_point & self::PIN_EXPRESSIONS ) {
			$manual_review = 'This block also has a custom PHP conditional expression in CJT (Pin -> Expressions). That logic can\'t be auto-converted -- verify page targeting manually.';
		}

		// A handful of CJT's special "pin points" map directly onto WPCode's
		// built-in "Type of page" rule, which is fully supported for free.
		$type_of_page_map = array(
			self::PIN_PAGES_FRONT      => array( 'is_front_page', 'Homepage' ),
			self::PIN_POSTS_BLOG_INDEX => array( 'is_home', 'Blog index' ),
			self::PIN_SEARCH           => array( 'is_search', 'Search page' ),
			self::PIN_ARCHIVE          => array( 'is_archive', 'Archive page' ),
			self::PIN_AUTHOR           => array( 'is_author', 'Author page' ),
			self::PIN_404              => array( 'is_404', '404 page' ),
		);

		foreach ( $type_of_page_map as $bit => $pair ) {
			list( $value, $label ) = $pair;
			// If the matching "all" bit is also set for that content family,
			// this specific case is already covered -- skip the redundant rule.
			if ( self::PIN_PAGES_FRONT === $bit && ( $pin_point & self::PIN_PAGES_ALL ) ) {
				continue;
			}
			if ( $pin_point & $bit ) {
				$groups[]        = array( array( 'type' => 'page', 'option' => 'type_of_page', 'relation' => '=', 'value' => $value ) );
				$summary_parts[] = $label;
			}
		}

		// "All Pages" is is_page() in CJT: pages only, not the whole site.
		if ( $pin_point & self::PIN_PAGES_ALL ) {
			$groups[]        = array( array( 'type' => 'page', 'option' => 'post_type', 'relation' => '=', 'value' => 'page' ) );
			$summary_parts[] = 'All pages';
		}

		// "All Posts" and "All Categories" both match is_single() in CJT: any single post that
		// is not a page or an attachment. Rows within a group are AND'd.
		if ( $pin_point & ( self::PIN_POSTS_ALL | self::PIN_CATEGORIES_ALL ) ) {
			$groups[]        = array(
				array( 'type' => 'page', 'option' => 'type_of_page', 'relation' => '=', 'value' => 'is_single' ),
				array( 'type' => 'page', 'option' => 'post_type', 'relation' => '!=', 'value' => 'page' ),
				array( 'type' => 'page', 'option' => 'post_type', 'relation' => '!=', 'value' => 'attachment' ),
			);
			$summary_parts[] = 'All posts';
		}

		// "All Categories" also matches category archives.
		if ( $pin_point & self::PIN_CATEGORIES_ALL ) {
			$groups[]        = array( array( 'type' => 'page', 'option' => 'taxonomy_page', 'relation' => '=', 'value' => 'category' ) );
			$summary_parts[] = 'Category archives';
		}

		if ( $pin_point & self::PIN_ATTACHMENT ) {
			$groups[]        = array( array( 'type' => 'page', 'option' => 'post_type', 'relation' => '=', 'value' => 'attachment' ) );
			$summary_parts[] = 'Attachment pages';
		}

		if ( ( $pin_point & self::PIN_TAG ) && ! ( $pin_point & self::PIN_ARCHIVE ) ) {
			$groups[]        = array( array( 'type' => 'page', 'option' => 'taxonomy_page', 'relation' => '=', 'value' => 'post_tag' ) );
			$summary_parts[] = 'Tag archives (approximate)';
		}

		// Specific pages / posts: CJT stores the target post ID; WPCode Lite
		// has no ID-based rule, so match on the page's own URL path instead.
		foreach ( array( 'pages' => self::PIN_PAGES_CUSTOM, 'posts' => self::PIN_POSTS_CUSTOM ) as $pin_name => $custom_bit ) {
			$all_bit = ( 'pages' === $pin_name ) ? self::PIN_PAGES_ALL : self::PIN_POSTS_ALL;
			if ( ! ( $pin_point & $custom_bit ) || ( $pin_point & $all_bit ) ) {
				continue;
			}
			foreach ( self::get_block_pin_values( $block_id, $pin_name ) as $post_id ) {
				$url = get_permalink( (int) $post_id );
				if ( ! $url ) {
					$manual_review = ( $manual_review ? $manual_review . ' ' : '' ) . "Pinned {$pin_name} post ID {$post_id} no longer exists -- couldn't resolve its URL.";
					continue;
				}
				$path = wp_parse_url( $url, PHP_URL_PATH );
				$groups[]        = array( array( 'type' => 'page', 'option' => 'page_url', 'relation' => 'contains', 'value' => $path ) );
				$title           = get_the_title( $post_id );
				$summary_parts[] = ( $title ? $title : $pin_name . ' #' . $post_id ) . ' (' . $path . ')';
			}
		}

		// Specific categories: WPCode's taxonomy_term rule supports this
		// natively and for free, and a single row already OR's multiple ids.
		if ( ( $pin_point & self::PIN_CATEGORIES_CUSTOM ) && ! ( $pin_point & self::PIN_CATEGORIES_ALL ) ) {
			$term_ids = array_map( 'intval', self::get_block_pin_values( $block_id, 'categories' ) );
			if ( $term_ids ) {
				$groups[] = array( array( 'type' => 'page', 'option' => 'taxonomy_term', 'relation' => '=', 'value' => $term_ids ) );
				$labels   = array();
				foreach ( $term_ids as $term_id ) {
					$term     = get_term( $term_id );
					$labels[] = ( $term && ! is_wp_error( $term ) ) ? $term->name : ( '#' . $term_id );
				}
				$summary_parts[] = 'Category: ' . implode( ', ', $labels );
			}
		}

		if ( empty( $groups ) ) {
			return array(
				'enabled'       => false,
				'rules'         => array(),
				'summary'       => 'Everywhere',
				'manual_review' => $manual_review,
			);
		}

		return array(
			'enabled'       => true,
			'rules'         => array( 'show' => 'show', 'groups' => $groups ),
			'summary'       => implode( ' OR ', $summary_parts ),
			'manual_review' => $manual_review,
		);
	}

	/**
	 * Work out the target title/type/location/content/priority for one block.
	 * Known block names use the validated map above; anything else falls back
	 * to content-sniffing (flagged via $result['auto']) so the review screen
	 * can call it out for a human to double-check before migrating.
	 */
	public static function resolve_block( $block_id, $name, $cjt_location, $code, $pin_point = 0 ) {
		$known   = self::known_block_map();
		$content = trim( (string) $code );
		$auto    = false;

		if ( isset( $known[ $name ] ) ) {
			$rule            = $known[ $name ];
			$title           = $rule['title'] ? $rule['title'] : $name;
			$type            = $rule['type'];
			$target_location = $rule['location'];
			$priority        = $rule['priority'];
		} else {
			$auto     = true;
			$title    = $name;
			$priority = 10;

			switch ( $cjt_location ) {
				case 'header':
					$target_location = 'site_wide_header';
					break;
				case 'footer':
					$target_location = 'site_wide_footer';
					break;
				case 'wp_body_open':
				case 'body':
					$target_location = 'site_wide_body';
					break;
				default:
					$target_location = 'site_wide_header';
			}

			if ( stripos( $content, '<?php' ) === 0 ) {
				$type            = 'php';
				$target_location = 'everywhere';
			} elseif ( preg_match( '/^<style>[\s\S]*<\/style>$/i', $content )
				&& substr_count( strtolower( $content ), '<style' ) === 1 ) {
				$type = 'css';
			} elseif ( preg_match( '/^<script\b[^>]*>[\s\S]*<\/script>$/i', $content )
				&& substr_count( strtolower( $content ), '<script' ) === 1 ) {
				$type = 'js';
			} else {
				$type = 'universal';
			}
		}

		// Strip a wrapper the target type will re-add on output, so it isn't doubled.
		if ( 'css' === $type ) {
			$content = preg_replace( '/^<style>\s*/i', '', $content );
			$content = preg_replace( '/\s*<\/style>$/i', '', $content );
		} elseif ( 'js' === $type && preg_match( '/^<script\b([^>]*)>/i', $content, $open )
			&& '' !== trim( preg_replace( '/\btype\s*=\s*([\'"]?)(text|application)\/javascript\1/i', '', $open[1] ) ) ) {
			// The opening tag carries attributes (src, async, type="module", ...): they are part
			// of the code. A js snippet would drop them -- and leave <script src="..."></script>
			// empty -- so keep the whole tag as a universal snippet instead.
			$type = 'universal';
		} elseif ( 'js' === $type ) {
			$content = preg_replace( '/^<script\b[^>]*>\s*/i', '', $content );
			$content = preg_replace( '/\s*<\/script>$/i', '', $content );
		} elseif ( 'php' === $type ) {
			$content = preg_replace( '/^<\?php\s*/i', '', $content );
			$content = preg_replace( '/\s*\?>$/', '', $content );
		}
		$content = trim( $content, "\n" );

		return array(
			'title'       => $title,
			'type'        => $type,
			'location'    => $target_location,
			'content'     => $content,
			'priority'    => $priority,
			'auto'        => $auto,
			'conditional' => self::resolve_conditional_logic( $block_id, $pin_point ),
		);
	}

	protected static function wpcode_post_exists( $title ) {
		$existing = get_posts(
			array(
				'post_type'      => 'wpcode',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'title'          => $title,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		return ! empty( $existing );
	}

	/**
	 * Create the WPCode snippet post for one resolved block. Uses core WP APIs
	 * throughout (wp_insert_post / wp_set_object_terms / update_post_meta)
	 * rather than direct SQL, so charset/collation handling, term creation and
	 * cache invalidation all go through WordPress's own code instead of being
	 * reimplemented here.
	 */
	public static function migrate_block( $block, $resolved ) {
		$status = ( 'active' === $block->state ) ? 'publish' : 'draft';

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'wpcode',
				'post_title'   => $resolved['title'],
				// wp_insert_post() unslashes what it is given; without this, backslashes in the
				// code (regexes, escaped quotes, PHP namespaces) would be lost.
				'post_content' => wp_slash( $resolved['content'] ),
				'post_status'  => $status,
				'post_author'  => get_current_user_id() ? get_current_user_id() : 1,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		wp_set_object_terms( $post_id, $resolved['location'], 'wpcode_location', false );
		wp_set_object_terms( $post_id, $resolved['type'], 'wpcode_type', false );

		$conditional = isset( $resolved['conditional'] ) ? $resolved['conditional'] : array( 'enabled' => false, 'rules' => array() );

		update_post_meta( $post_id, '_wpcode_auto_insert', '1' );
		update_post_meta( $post_id, '_wpcode_auto_insert_number', '1' );
		update_post_meta( $post_id, '_wpcode_conditional_logic_enabled', $conditional['enabled'] ? '1' : '' );
		update_post_meta( $post_id, '_wpcode_conditional_logic', $conditional['enabled'] ? $conditional['rules'] : array() );
		update_post_meta( $post_id, '_wpcode_priority', $resolved['priority'] );
		update_post_meta( $post_id, '_wpcode_note', isset( $conditional['manual_review'] ) ? (string) $conditional['manual_review'] : '' );
		update_post_meta( $post_id, '_wpcode_location_extra', '' );
		update_post_meta( $post_id, '_wpcode_cloud_id', array() );
		update_post_meta( $post_id, '_wpcode_shortcode_attributes', array() );
		update_post_meta( $post_id, '_wpcode_compiled_code', '' );
		update_post_meta( $post_id, '_cjtoolbox_migrated_from_block_id', $block->id );

		return $post_id;
	}

	/**
	 * WPCode caches its active-snippet list and does not rebuild it on a plain
	 * front-end request -- only via its own admin-side hooks. Since we're
	 * running inside WordPress already (unlike a raw SQL migration), we can
	 * just call that rebuild directly instead of asking a human to visit
	 * wp-admin -> Code Snippets afterward.
	 */
	protected static function rebuild_wpcode_cache() {
		if ( function_exists( 'wpcode' ) && isset( wpcode()->cache ) ) {
			wpcode()->cache->cache_all_loaded_snippets();
			return true;
		}
		return false;
	}

	// =========================================================================
	// Admin UI
	// =========================================================================

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Not allowed.' );
		}

		echo '<div class="wrap"><h1>CJT to WPCode Migrator</h1>';

		if ( ! self::tables_exist() ) {
			echo '<p>CSS &amp; JavaScript Toolbox tables were not found on this site — nothing to migrate.</p></div>';
			return;
		}

		if ( ! self::wpcode_active() ) {
			echo '<div class="notice notice-error"><p>WPCode does not appear to be active on this site (its taxonomies aren\'t registered). Activate WPCode before migrating.</p></div>';
		}

		if ( isset( $_GET['migrated'] ) ) {
			$results = get_transient( self::TRANSIENT_KEY );
			if ( $results ) {
				echo '<div class="notice notice-success is-dismissible"><p>Migration finished.</p></div>';
				echo '<table class="widefat" style="margin-bottom:20px;"><thead><tr><th>Block</th><th>Result</th></tr></thead><tbody>';
				foreach ( $results as $r ) {
					echo '<tr><td>' . esc_html( $r['name'] ) . '</td><td>' . esc_html( $r['message'] ) . '</td></tr>';
				}
				echo '</tbody></table>';
				delete_transient( self::TRANSIENT_KEY );
			}
		}

		$blocks = self::get_blocks();

		if ( empty( $blocks ) ) {
			echo '<p>No CSS &amp; JavaScript Toolbox blocks found.</p></div>';
			return;
		}

		echo '<p>Select which blocks to convert into WPCode snippets, then click Migrate. Blocks that already have a matching WPCode snippet are pre-unchecked and disabled below.</p>';
		echo '<p class="description">Page-specific blocks are converted into WPCode conditional logic (Tools &rarr; Code Snippets &rarr; edit a snippet &rarr; Smart Conditional Logic) using a "Page URL contains" rule, since WPCode Lite\'s direct page-picker rule is a Pro-only feature.</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE_ACTION );
		echo '<input type="hidden" name="action" value="cjt_wpcode_migrate">';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<td class="check-column"><input type="checkbox" id="cjt-select-all"></td>';
		echo '<th>Block</th><th>CJT Location / State</th><th>Target Type</th><th>Target Location</th><th>Page Assignment</th><th>Code Preview</th>';
		echo '</tr></thead><tbody>';

		foreach ( $blocks as $block ) {
			$resolved = self::resolve_block( $block->id, $block->name, $block->location, $block->code, $block->pinPoint );
			$already  = self::wpcode_post_exists( $resolved['title'] );
			$disabled = $already ? 'disabled' : '';
			$checked  = $already ? '' : 'checked';

			echo '<tr>';
			echo '<th class="check-column"><input type="checkbox" class="cjt-block-checkbox" name="blocks[]" value="' . esc_attr( $block->id ) . '" ' . $checked . ' ' . $disabled . '></th>';

			echo '<td><strong>' . esc_html( $block->name ) . '</strong>';
			if ( $resolved['title'] !== $block->name ) {
				echo '<br><span class="description">&rarr; ' . esc_html( $resolved['title'] ) . '</span>';
			}
			if ( $already ) {
				echo '<br><em>Skipped — a WPCode snippet titled "' . esc_html( $resolved['title'] ) . '" already exists.</em>';
			}
			if ( (int) $block->file_count > 1 ) {
				echo '<br><span style="color:#b32d2e;">This block has ' . intval( $block->file_count ) . ' code files — only the first is shown/migrated. Review manually.</span>';
			}
			echo '</td>';

			echo '<td>' . esc_html( $block->location ) . ' / ' . esc_html( $block->state ) . '</td>';
			echo '<td>' . esc_html( $resolved['type'] ) . ( $resolved['auto'] ? ' <span style="color:#996800;" title="Unrecognized block name — type/location detected automatically, please double-check">(auto-detected)</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( $resolved['location'] ) . '</td>';

			$conditional = $resolved['conditional'];
			echo '<td>' . esc_html( $conditional['summary'] );
			if ( ! empty( $conditional['manual_review'] ) ) {
				echo '<br><span style="color:#b32d2e;" title="' . esc_attr( $conditional['manual_review'] ) . '">⚠ needs manual review</span>';
			}
			echo '</td>';

			echo '<td><code style="display:block;max-width:360px;max-height:80px;overflow:auto;white-space:pre-wrap;">' . esc_html( mb_strimwidth( $resolved['content'], 0, 300, '…' ) ) . '</code></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="submit"><button type="submit" class="button button-primary">Migrate Selected Blocks</button></p>';
		echo '</form>';

		echo '<script>
		document.getElementById("cjt-select-all").addEventListener("change", function (e) {
			document.querySelectorAll(".cjt-block-checkbox:not([disabled])").forEach(function (cb) {
				cb.checked = e.target.checked;
			});
		});
		</script>';

		echo '</div>';
	}

	public static function handle_migrate() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( self::NONCE_ACTION );

		$selected_ids = isset( $_POST['blocks'] ) ? array_map( 'intval', (array) $_POST['blocks'] ) : array();
		$blocks       = self::get_blocks();
		$results      = array();

		foreach ( $blocks as $block ) {
			if ( ! in_array( (int) $block->id, $selected_ids, true ) ) {
				continue;
			}

			$resolved = self::resolve_block( $block->id, $block->name, $block->location, $block->code, $block->pinPoint );

			if ( self::wpcode_post_exists( $resolved['title'] ) ) {
				$results[] = array(
					'name'    => $block->name,
					'message' => 'Skipped — already exists as "' . $resolved['title'] . '"',
				);
				continue;
			}

			$post_id = self::migrate_block( $block, $resolved );

			if ( is_wp_error( $post_id ) ) {
				$results[] = array(
					'name'    => $block->name,
					'message' => 'Error: ' . $post_id->get_error_message(),
				);
			} else {
				$results[] = array(
					'name'    => $block->name,
					'message' => 'Migrated as "' . $resolved['title'] . '" (post #' . $post_id . ', ' . $resolved['type'] . ' / ' . $resolved['location'] . ')',
				);
			}
		}

		self::rebuild_wpcode_cache();

		set_transient( self::TRANSIENT_KEY, $results, 60 );

		wp_safe_redirect( admin_url( 'tools.php?page=cjt-wpcode-migrator&migrated=1' ) );
		exit;
	}
}

CJT_WPCode_Migrator::init();

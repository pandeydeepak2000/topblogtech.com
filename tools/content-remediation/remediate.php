<?php
/**
 * TopBlogTech database remediation runner (CLI only, idempotent).
 *
 *   php tools/content-remediation/remediate.php                 # DRY RUN (default) — shows what would change
 *   php tools/content-remediation/remediate.php --apply         # writes changes (after a JSON backup)
 *   php tools/content-remediation/remediate.php --apply --only=14,16
 *   php tools/content-remediation/remediate.php --rollback=/path/to/backup.json [--apply]
 *
 * Options:
 *   --backup-dir=PATH   where backups are written (default: $HOME/tbt-remediation-backups — outside webroot)
 *   --skip-site         only process posts/pages, skip site options / category cleanup
 *   --flush-caches      only flush object cache, SiteSEO sitemap cache and SpeedyCache, then exit
 *
 *   Category clean-up: deletes listed legacy categories with no published posts
 *   (incl. online-money, superseded by make-money-online) and recounts stale category counts.
 *
 * What it does:
 *   Posts & pages: Stage 1 (unescape literal \n \' \", remove 78 broken placeholder images,
 *   fix 7 wrong internal slugs) + Stage 2 reviewed editorial edits from edits/<ID>.json,
 *   optional title/excerpt fixes, closes comments/pings. Post IDs, slugs, dates published,
 *   authors, featured images and categories are never changed. post_modified is set to now.
 *   Site: closes default comments, SiteSEO homepage title/description, noindex thin tag archives,
 *   large Twitter cards, default category -> Blogging, deletes empty legacy categories that
 *   already 301-redirect (removes 11 redirecting URLs from the category sitemap).
 */
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}

$opts = getopt( '', array( 'apply', 'only:', 'backup-dir:', 'rollback:', 'skip-site', 'wp-root:', 'flush-caches' ) );
$apply = isset( $opts['apply'] );

$wp_root = isset( $opts['wp-root'] ) ? rtrim( $opts['wp-root'], '/\\' ) : dirname( __DIR__, 2 );
if ( ! is_file( $wp_root . '/wp-load.php' ) ) {
	fwrite( STDERR, "wp-load.php not found in $wp_root (use --wp-root=PATH)\n" );
	exit( 2 );
}
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'topblogtech.com';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
require $wp_root . '/wp-load.php';
require __DIR__ . '/lib.php';

global $wpdb;

$home       = getenv( 'HOME' ) ? getenv( 'HOME' ) : ( getenv( 'USERPROFILE' ) ? getenv( 'USERPROFILE' ) : sys_get_temp_dir() );
$backup_dir = isset( $opts['backup-dir'] ) ? rtrim( $opts['backup-dir'], '/\\' ) : $home . '/tbt-remediation-backups';

function tbt_out( $s ) {
	echo $s . "\n";
}

/**
 * Flush object cache, SiteSEO's sitemap transients (cached 12 h and not invalidated
 * by direct DB writes or term deletion) and the SpeedyCache page cache.
 */
function tbt_flush_caches() {
	global $wpdb;
	wp_cache_flush();
	$n = $wpdb->query(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_siteseo\\_%sitemap%' OR option_name LIKE '\\_transient\\_timeout\\_siteseo\\_%sitemap%'"
	);
	tbt_out( 'SiteSEO sitemap cache entries removed: ' . (int) $n );
	if ( class_exists( '\SpeedyCache\Delete' ) && method_exists( '\SpeedyCache\Delete', 'all_cache' ) ) {
		\SpeedyCache\Delete::all_cache();
		tbt_out( 'SpeedyCache page cache purged.' );
	} else {
		tbt_out( 'NOTE: purge SpeedyCache manually (wp-admin > SpeedyCache > Delete Cache).' );
	}
	tbt_out( 'Also purge Cloudflare: dashboard > Caching > Configuration > Purge Everything.' );
}

if ( isset( $opts['flush-caches'] ) ) {
	tbt_flush_caches();
	exit( 0 );
}

tbt_out( '== TopBlogTech remediation — ' . ( $apply ? 'APPLY MODE' : 'DRY RUN (no changes written; add --apply)' ) );
tbt_out( 'Site: ' . home_url() . ' | DB: ' . DB_NAME . ' | prefix: ' . $wpdb->prefix );

/* --------------------------------------------------------------------------
 * Rollback
 * ----------------------------------------------------------------------- */
if ( isset( $opts['rollback'] ) ) {
	$b = json_decode( (string) file_get_contents( $opts['rollback'] ), true );
	if ( ! is_array( $b ) || ( empty( $b['posts'] ) && empty( $b['created_posts'] ) && empty( $b['options'] ) ) ) {
		fwrite( STDERR, "Invalid backup file\n" );
		exit( 2 );
	}
	foreach ( ( $b['created_posts'] ?? array() ) as $c ) {
		tbt_out( "delete created post {$c['post']}" . ( $c['attachment'] ? " and its featured image {$c['attachment']} (image file kept)" : '' ) );
		if ( $apply ) {
			if ( $c['attachment'] ) {
				// Delete the attachment row/metadata but keep the image file, which is tracked in Git.
				delete_post_thumbnail( $c['post'] );
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => (int) $c['attachment'] ) );
				$wpdb->delete( $wpdb->posts, array( 'ID' => (int) $c['attachment'] ) );
			}
			wp_delete_post( (int) $c['post'], true );
		}
	}
	$b['posts'] = $b['posts'] ?? array();
	foreach ( $b['posts'] as $p ) {
		tbt_out( "rollback post {$p['ID']}" );
		if ( $apply ) {
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_content'      => $p['post_content'],
					'post_title'        => $p['post_title'],
					'post_excerpt'      => $p['post_excerpt'],
					'post_modified'     => $p['post_modified'],
					'post_modified_gmt' => $p['post_modified_gmt'],
					'comment_status'    => $p['comment_status'],
					'ping_status'       => $p['ping_status'],
				),
				array( 'ID' => (int) $p['ID'] )
			);
			foreach ( ( $p['meta'] ?? array() ) as $k => $v ) {
				null === $v ? delete_post_meta( $p['ID'], $k ) : update_post_meta( $p['ID'], $k, $v );
			}
			clean_post_cache( (int) $p['ID'] );
		}
	}
	foreach ( ( $b['options'] ?? array() ) as $k => $v ) {
		tbt_out( "rollback option $k" );
		if ( $apply ) {
			update_option( $k, $v );
		}
	}
	foreach ( ( $b['deleted_terms'] ?? array() ) as $t ) {
		tbt_out( "re-create category {$t['slug']}" );
		if ( $apply && ! term_exists( $t['slug'], 'category' ) ) {
			wp_insert_term( $t['name'], 'category', array( 'slug' => $t['slug'], 'description' => $t['description'] ) );
		}
	}
	tbt_out( $apply ? 'Rollback applied.' : 'Dry run — add --apply to restore.' );
	exit( 0 );
}

/* --------------------------------------------------------------------------
 * Posts & pages
 * ----------------------------------------------------------------------- */
$only = isset( $opts['only'] ) ? array_map( 'intval', explode( ',', $opts['only'] ) ) : array();
$ids  = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND post_type IN ('post','page') ORDER BY ID" );
if ( $only ) {
	$ids = array_values( array_intersect( $ids, $only ) );
}

$backup  = array(
	'created' => gmdate( 'c' ),
	'site'    => home_url(),
	'posts'   => array(),
	'options' => array(),
	'deleted_terms' => array(),
);
$changes = array();
$blocked = array();

foreach ( $ids as $id ) {
	$p = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID=%d", $id ), ARRAY_A );

	$spec = array();
	$ef   = __DIR__ . "/edits/$id.json";
	if ( is_file( $ef ) ) {
		$spec = json_decode( file_get_contents( $ef ), true );
		if ( ! is_array( $spec ) ) {
			$blocked[] = "$id (invalid JSON)";
			continue;
		}
	}

	$content           = tbt_stage1( $p['post_content'] );
	list( $content, $rep_full, $failed ) = tbt_apply_spec( $content, $spec );
	$rep = tbt_flatten_report( $rep_full );
	if ( $failed ) {
		$blocked[] = "$id (" . json_encode( array_count_values( $rep ) ) . ')';
		tbt_out( sprintf( '  [%d] BLOCKED — editorial edits do not match current content: %s', $id, json_encode( $rep_full ) ) );
		continue;
	}

	$title   = ! empty( $spec['title'] ) ? $spec['title'] : $p['post_title'];
	$excerpt = isset( $spec['excerpt'] ) && null !== $spec['excerpt'] ? $spec['excerpt'] : tbt_unescape( $p['post_excerpt'] );

	$row = array();
	if ( $content !== $p['post_content'] ) {
		$row['post_content'] = $content;
	}
	if ( $title !== $p['post_title'] ) {
		$row['post_title'] = $title;
	}
	if ( $excerpt !== $p['post_excerpt'] ) {
		$row['post_excerpt'] = $excerpt;
	}
	if ( 'closed' !== $p['comment_status'] ) {
		$row['comment_status'] = 'closed';
	}
	if ( 'closed' !== $p['ping_status'] ) {
		$row['ping_status'] = 'closed';
	}

	// SiteSEO per-post description: keep in sync with the corrected excerpt where one exists.
	$meta_changes = array();
	$seo_desc     = get_post_meta( $id, '_siteseo_titles_desc', true );
	if ( '' !== $seo_desc && isset( $spec['excerpt'] ) && $spec['excerpt'] && $seo_desc !== $spec['excerpt'] ) {
		$meta_changes['_siteseo_titles_desc'] = array( $seo_desc, $spec['excerpt'] );
	}

	if ( ! $row && ! $meta_changes ) {
		tbt_out( sprintf( '  [%d] up to date', $id ) );
		continue;
	}

	$applied_edits = count( array_keys( $rep, 'applied', true ) );
	tbt_out(
		sprintf(
			'  [%d] %-58s fields: %s; editorial edits: %d applied, %d already; words %d -> %d',
			$id,
			mb_substr( $p['post_name'], 0, 58 ),
			implode( ',', array_merge( array_keys( $row ), array_keys( $meta_changes ) ) ),
			$applied_edits,
			count( array_keys( $rep, 'already-applied', true ) ),
			str_word_count( wp_strip_all_tags( tbt_unescape( $p['post_content'] ) ) ),
			str_word_count( wp_strip_all_tags( $content ) )
		)
	);

	$backup['posts'][] = array(
		'ID'                => (int) $id,
		'post_content'      => $p['post_content'],
		'post_title'        => $p['post_title'],
		'post_excerpt'      => $p['post_excerpt'],
		'post_modified'     => $p['post_modified'],
		'post_modified_gmt' => $p['post_modified_gmt'],
		'comment_status'    => $p['comment_status'],
		'ping_status'       => $p['ping_status'],
		'meta'              => array_map( static function ( $c ) { return $c[0]; }, $meta_changes ),
	);
	$changes[ $id ] = array( $row, $meta_changes );
}

/* --------------------------------------------------------------------------
 * Site options & taxonomy cleanup
 * ----------------------------------------------------------------------- */
$opt_changes  = array();
$terms_to_del = array();
$count_fix    = array();

if ( ! isset( $opts['skip-site'] ) && ! $only ) {
	foreach ( array( 'default_comment_status' => 'closed', 'default_ping_status' => 'closed' ) as $k => $v ) {
		if ( get_option( $k ) !== $v ) {
			$opt_changes[ $k ] = $v;
		}
	}

	$titles = get_option( 'siteseo_titles_option_name', array() );
	if ( is_array( $titles ) ) {
		$new                              = $titles;
		$new['titles_home_site_title']    = 'TopBlogTech – Practical Guides to Blogging, SEO, Online Income & Tech Tools';
		$new['titles_home_site_desc']     = 'Research-based guides on blogging, SEO, Google AdSense, creator tools, online income and personal finance basics — written for beginners and updated when things change.';
		$new['titles_tax_titles']['post_tag']['noindex'] = 1; // 28 tags with 1–2 posts each = thin archives.
		if ( $new !== $titles ) {
			$opt_changes['siteseo_titles_option_name'] = $new;
		}
	}

	$social = get_option( 'siteseo_social_option_name', array() );
	if ( is_array( $social ) ) {
		$new                                 = $social;
		$new['social_twitter_card_img_size'] = 'Large';
		$new['social_knowledge_type']        = 'Organization';
		$new['social_knowledge_name']        = 'TopBlogTech';
		$new['social_knowledge_img']         = home_url( '/wp-content/uploads/topblogtech-nav-logo.png' );
		if ( $new !== $social ) {
			$opt_changes['siteseo_social_option_name'] = $new;
		}
	}

	$blogging = get_term_by( 'slug', 'blogging', 'category' );
	if ( $blogging && (int) get_option( 'default_category' ) !== (int) $blogging->term_id ) {
		$opt_changes['default_category'] = (int) $blogging->term_id;
	}

	// Published posts in a category (what visitors see on its archive page).
	$published_in = static function ( $tt_id ) use ( $wpdb ) {
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->term_relationships} tr JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				 WHERE tr.term_taxonomy_id = %d AND p.post_type = 'post' AND p.post_status = 'publish'",
				$tt_id
			)
		);
	};

	// Legacy categories that .htaccess already 301-redirects. Deleted only when no published
	// post uses them (online-money: menu pointed at it, but all money posts are in make-money-online).
	$legacy = array( 'linkedin-growth', 'self-growth', 'instagram', 'uncategorized', 'affiliate-marketing', 'x-twitter', 'passive-income', 'tech-reviews', 'ai-tools', 'technology', 'finance-wealth', 'online-money' );
	foreach ( $legacy as $slug ) {
		$t = get_term_by( 'slug', $slug, 'category' );
		if ( $t ) {
			$real = $published_in( $t->term_taxonomy_id );
			if ( 0 === $real ) {
				$terms_to_del[] = $t;
			} else {
				tbt_out( "  category $slug has $real published posts — NOT deleting" );
			}
		}
	}

	// Stored category counts that no longer match the published posts (stale after direct DB edits).
	$del_ids = wp_list_pluck( $terms_to_del, 'term_id' );
	foreach ( get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) ) as $t ) {
		if ( in_array( $t->term_id, $del_ids, true ) ) {
			continue;
		}
		$real = $published_in( $t->term_taxonomy_id );
		if ( (int) $t->count !== $real ) {
			$count_fix[ (int) $t->term_taxonomy_id ] = array( $t->slug, (int) $t->count, $real );
			tbt_out( "  category {$t->slug}: stored count {$t->count}, published posts $real — recount" );
		}
	}

	foreach ( $opt_changes as $k => $v ) {
		$backup['options'][ $k ] = get_option( $k );
		tbt_out( "  option $k -> " . ( is_scalar( $v ) ? $v : 'updated array' ) );
	}
	foreach ( $terms_to_del as $t ) {
		$backup['deleted_terms'][] = array( 'name' => $t->name, 'slug' => $t->slug, 'description' => $t->description );
		tbt_out( "  delete empty category {$t->slug} (id {$t->term_id})" );
	}
}

/* --------------------------------------------------------------------------
 * New posts (new-posts/*.json) — created once, matched by slug (idempotent)
 * ----------------------------------------------------------------------- */
$new_posts = array();
if ( ! isset( $opts['skip-site'] ) && ! $only ) {
	foreach ( glob( __DIR__ . '/new-posts/*.json' ) as $nf ) {
		$np = json_decode( file_get_contents( $nf ), true );
		if ( ! is_array( $np ) || empty( $np['slug'] ) || empty( $np['content_file'] ) ) {
			$blocked[] = basename( $nf ) . ' (invalid new-post JSON)';
			continue;
		}
		$cf = __DIR__ . '/new-posts/' . $np['content_file'];
		if ( ! is_file( $cf ) ) {
			$blocked[] = basename( $nf ) . ' (content file missing)';
			continue;
		}
		$existing = get_page_by_path( $np['slug'], OBJECT, 'post' );
		if ( $existing ) {
			tbt_out( "  new post {$np['slug']}: already exists (ID {$existing->ID}) — skipped" );
			continue;
		}
		if ( ! get_term_by( 'slug', $np['category'], 'category' ) ) {
			$blocked[] = $np['slug'] . " (category {$np['category']} missing)";
			continue;
		}
		$np['content'] = file_get_contents( $cf );
		$new_posts[]   = $np;
		tbt_out( sprintf( '  new post %s — "%s" (%d words, category %s)', $np['slug'], $np['title'], str_word_count( wp_strip_all_tags( $np['content'] ) ), $np['category'] ) );
	}
}

tbt_out( sprintf( '== Summary: %d posts/pages to update, %d options, %d empty categories, %d category counts, %d new posts, %d blocked', count( $changes ), count( $opt_changes ), count( $terms_to_del ), count( $count_fix ), count( $new_posts ), count( $blocked ) ) );
if ( $blocked ) {
	tbt_out( '   BLOCKED (not written): ' . implode( '; ', $blocked ) );
}

if ( ! $apply ) {
	tbt_out( 'Dry run complete. Nothing was written.' );
	exit( $blocked ? 1 : 0 );
}
if ( ! $changes && ! $opt_changes && ! $terms_to_del && ! $count_fix && ! $new_posts ) {
	tbt_out( 'Nothing to do.' );
	exit( 0 );
}

/* --------------------------------------------------------------------------
 * Backup, then write
 * ----------------------------------------------------------------------- */
if ( ! is_dir( $backup_dir ) && ! wp_mkdir_p( $backup_dir ) ) {
	fwrite( STDERR, "Cannot create backup dir $backup_dir — aborting, nothing written.\n" );
	exit( 3 );
}
$bf = $backup_dir . '/tbt-remediation-' . gmdate( 'Ymd-His' ) . '.json';
if ( false === file_put_contents( $bf, wp_json_encode( $backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ) {
	fwrite( STDERR, "Cannot write backup $bf — aborting, nothing written.\n" );
	exit( 3 );
}
@chmod( $bf, 0600 );
tbt_out( "Backup written: $bf" );

$now     = current_time( 'mysql' );
$now_gmt = current_time( 'mysql', true );
foreach ( $changes as $id => $c ) {
	list( $row, $meta ) = $c;
	if ( $row ) {
		$row['post_modified']     = $now;
		$row['post_modified_gmt'] = $now_gmt;
		$ok = $wpdb->update( $wpdb->posts, $row, array( 'ID' => (int) $id ) );
		tbt_out( "  [$id] " . ( false === $ok ? 'FAILED: ' . $wpdb->last_error : 'updated' ) );
	}
	foreach ( $meta as $k => $pair ) {
		update_post_meta( $id, $k, $pair[1] );
	}
	clean_post_cache( (int) $id );
}
foreach ( $opt_changes as $k => $v ) {
	update_option( $k, $v );
}
foreach ( $terms_to_del as $t ) {
	$r = wp_delete_term( $t->term_id, 'category' );
	tbt_out( "  deleted category {$t->slug}: " . ( true === $r ? 'ok' : 'FAILED' ) );
}
if ( $count_fix ) {
	wp_update_term_count_now( array_keys( $count_fix ), 'category' ); // also clears the term cache
	tbt_out( '  recounted categories: ' . implode( ', ', wp_list_pluck( $count_fix, 0 ) ) );
}

if ( $new_posts ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$admins = get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ) );
	$author = $admins ? (int) $admins[0] : 1;
	wp_set_current_user( $author );
	kses_remove_filters(); // keep reviewed HTML (tables, code, rel attributes) exactly as written
	$created = array();
	foreach ( $new_posts as $np ) {
		$cat = get_term_by( 'slug', $np['category'], 'category' );
		$pid = wp_insert_post(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'post_author'    => $author,
				'post_name'      => $np['slug'],
				'post_title'     => $np['title'],
				'post_excerpt'   => $np['excerpt'],
				'post_content'   => $np['content'],
				'post_category'  => array( (int) $cat->term_id ),
				'tags_input'     => $np['tags'] ?? array(),
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
				'meta_input'     => array( '_tbt_created_by_remediation' => basename( __FILE__ ) ),
			),
			true
		);
		if ( is_wp_error( $pid ) ) {
			tbt_out( "  new post {$np['slug']}: FAILED — " . $pid->get_error_message() );
			continue;
		}
		$att_id = 0;
		if ( ! empty( $np['image'] ) && is_file( ABSPATH . 'wp-content/uploads/' . $np['image'] ) ) {
			$file   = ABSPATH . 'wp-content/uploads/' . $np['image'];
			$type   = wp_check_filetype( $file );
			$att_id = wp_insert_attachment(
				array(
					'post_mime_type' => $type['type'],
					'post_title'     => $np['title'],
					'post_status'    => 'inherit',
				),
				$file,
				$pid
			);
			if ( $att_id && ! is_wp_error( $att_id ) ) {
				wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, $file ) );
				update_post_meta( $att_id, '_wp_attachment_image_alt', $np['image_alt'] ?? $np['title'] );
				set_post_thumbnail( $pid, $att_id );
			}
		}
		$created[] = array( 'post' => (int) $pid, 'attachment' => (int) $att_id );
		tbt_out( "  new post {$np['slug']}: created ID $pid" . ( $att_id ? " (featured image ID $att_id)" : ' (no featured image)' ) );
	}
	// Record created IDs in the backup so --rollback can delete them.
	$backup['created_posts'] = $created;
	file_put_contents( $bf, wp_json_encode( $backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
}

tbt_flush_caches();
tbt_out( 'Done. Rollback: php ' . __FILE__ . " --rollback=$bf --apply" );

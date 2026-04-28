<?php
/**
 * Plugin Name: WoodMart Fuzzy Search
 * Description: Fuzzy search with typo tolerance & phonetic matching. Covers WoodMart AJAX flyout + standard search.
 * Version: 13.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ═════════════════════════════════════════════════════════════════════════════
// FUZZY SEARCH ENGINE
// ═════════════════════════════════════════════════════════════════════════════

class Fuzzy_Search_Engine {

    // ── Fallback defaults (overridden by wizard settings in wp_options) ───────

    private $word_aliases = [];

    private $searchable_meta_keys = [
        'rank_math_focus_keyword',
    ];

    // ── Hooks ─────────────────────────────────────────────────────────────────

    public function __construct() {
        add_filter( 'request',                   [ $this, 'preprocess_main_query' ],    1     );
        add_filter( 'woodmart_ajax_search_args', [ $this, 'preprocess_woodmart_args' ]        );
        add_filter( 'posts_search',              [ $this, 'apply_fuzzy_search' ],       5,  2 );
        add_filter( 'posts_join',                [ $this, 'join_sku_meta' ],            10, 2 );
        add_filter( 'posts_orderby',             [ $this, 'apply_relevance_weights' ],  10, 2 );
    }

    // ── Alias preprocessing (sets first target for WoodMart AJAX compatibility) ─

    public function preprocess_main_query( $query_vars ) {
        if ( isset( $query_vars['s'] ) ) {
            $targets = fuzzy_get_alias_targets( $query_vars['s'] );
            if ( ! empty( $targets ) ) $query_vars['s'] = $targets[0];
        }
        return $query_vars;
    }

    public function preprocess_woodmart_args( $args ) {
        $term = $args['s'] ?? ( isset( $_GET['query'] ) ? sanitize_text_field( $_GET['query'] ) : '' );
        if ( $term !== '' ) {
            $targets = fuzzy_get_alias_targets( $term );
            if ( ! empty( $targets ) ) $args['s'] = $targets[0];
        }
        return $args;
    }

    // ── Core fuzzy SQL ────────────────────────────────────────────────────────

    public function apply_fuzzy_search( $search, $wp_query ) {
        // Allow AJAX (WoodMart flyout) through; only skip true admin page loads.
        if ( is_admin() && ! wp_doing_ajax() ) return $search;

        $original = trim( $wp_query->get( 's' ) );
        if ( $original === '' || strlen( $original ) < 2 ) return $search;

        // All terms to search: original + every alias target
        $all_terms = array_unique( array_filter(
            array_merge( [ $original ], fuzzy_get_alias_targets( $original ) )
        ) );

        // Build one clause-set per term (AND within a term's words)
        // then OR the sets together so any alias match counts
        $sets = [];
        foreach ( $all_terms as $term ) {
            $words = array_values( array_filter(
                preg_split( '/\s+/', $term ),
                fn( $w ) => strlen( $w ) >= 2
            ) );
            if ( empty( $words ) ) continue;
            $sets[] = implode( ' AND ', array_map( [ $this, 'build_word_clause' ], $words ) );
        }

        if ( empty( $sets ) ) return $search;

        return count( $sets ) === 1
            ? ' AND ' . $sets[0]
            : ' AND ((' . implode( ') OR (', $sets ) . '))';
    }

    private function build_word_clause( $word ) {
        global $wpdb;

        $word = strtolower( $word );
        $safe = esc_sql( addcslashes( $word, '%_\\' ) );

        $conditions = [
            "{$wpdb->posts}.post_title   LIKE '%{$safe}%'",
            "{$wpdb->posts}.post_excerpt LIKE '%{$safe}%'",
            "{$wpdb->posts}.post_content LIKE '%{$safe}%'",
            "{$wpdb->posts}.post_title SOUNDS LIKE '{$safe}'",
            "sku_meta.meta_value LIKE '%{$safe}%'",
            $this->build_meta_keywords_condition( $safe ),
            $this->build_product_tags_condition( $safe ),
        ];

        foreach ( $this->generate_typo_variants( $word ) as $variant ) {
            $v            = esc_sql( addcslashes( $variant, '%_\\' ) );
            $conditions[] = "{$wpdb->posts}.post_title LIKE '%{$v}%'";
        }

        return '(' . implode( ' OR ', $conditions ) . ')';
    }

    private function generate_typo_variants( $term ) {
        $len      = strlen( $term );
        $variants = [];

        if ( $len < 3 ) return [];

        // 1. Adjacent-character transpositions — "teh" → "the"
        for ( $i = 0; $i < $len - 1; $i++ ) {
            $v = $term; $tmp = $v[$i]; $v[$i] = $v[$i+1]; $v[$i+1] = $tmp;
            $variants[] = $v;
        }

        // 2. Single-character deletions — "condtioner" → "conditioner" variant
        if ( $len >= 5 ) {
            for ( $i = 1; $i < $len - 1; $i++ ) {
                $variants[] = substr( $term, 0, $i ) . substr( $term, $i + 1 );
            }
        }

        // 3. Repeated-character collapse — "shaammpoo" → "shampoo"
        $collapsed = preg_replace( '/(.)\1+/u', '$1', $term );
        if ( $collapsed !== $term ) $variants[] = $collapsed;

        // 4. Phonetic substitutions — swap each character with others in the
        //    same SOUNDEX group so "shamfoo" generates "shampoo" (f → p),
        //    "teh" variants via d/t group, etc.
        //    Groups mirror MySQL SOUNDEX: B/F/P/V=1, C/G/J/K/Q/S/X/Z=2,
        //    D/T=3, M/N=5. (L and R skipped — too noisy.)
        $phonetic_groups = [
            [ 'b', 'f', 'p', 'v' ],
            [ 'c', 'g', 'j', 'k', 'q', 's', 'x', 'z' ],
            [ 'd', 't' ],
            [ 'm', 'n' ],
        ];

        for ( $i = 0; $i < $len; $i++ ) {
            $char = $term[ $i ];
            foreach ( $phonetic_groups as $group ) {
                if ( in_array( $char, $group, true ) ) {
                    foreach ( $group as $sub ) {
                        if ( $sub !== $char ) {
                            $v      = $term;
                            $v[$i]  = $sub;
                            $variants[] = $v;
                        }
                    }
                    break;
                }
            }
        }

        return array_values( array_unique( array_filter(
            $variants, fn( $v ) => strlen( $v ) >= 3 && $v !== $term
        ) ) );
    }

    // ── SKU join ──────────────────────────────────────────────────────────────

    public function join_sku_meta( $join, $wp_query ) {
        global $wpdb;
        if ( ! $wp_query->get( 's' ) ) return $join;
        if ( strpos( $join, 'sku_meta' ) !== false ) return $join;
        $join .= " LEFT JOIN {$wpdb->postmeta} AS sku_meta ON ( {$wpdb->posts}.ID = sku_meta.post_id AND sku_meta.meta_key = '_sku' ) ";
        return $join;
    }

    // ── Relevance ordering ────────────────────────────────────────────────────

    public function apply_relevance_weights( $orderby, $wp_query ) {
        global $wpdb;
        if ( ! $wp_query->is_search() ) return $orderby;
        $s = esc_sql( $wp_query->get( 's' ) );
        $score = "
            CASE WHEN LOWER({$wpdb->posts}.post_title) = LOWER('{$s}') THEN 20 ELSE 0 END +
            CASE WHEN {$wpdb->posts}.post_title   LIKE '%{$s}%'        THEN 15 ELSE 0 END +
            CASE WHEN sku_meta.meta_value         LIKE '%{$s}%'        THEN 10 ELSE 0 END +
            CASE WHEN {$wpdb->posts}.post_content LIKE '%{$s}%'        THEN  5 ELSE 0 END
        ";
        return "({$score}) DESC, {$wpdb->posts}.post_title ASC";
    }

    // ── Subquery helpers ──────────────────────────────────────────────────────

    private function build_product_tags_condition( $safe_term ) {
        global $wpdb;
        return "EXISTS (
            SELECT 1 FROM {$wpdb->term_relationships} AS tag_tr
            INNER JOIN {$wpdb->term_taxonomy} AS tag_tt ON tag_tr.term_taxonomy_id = tag_tt.term_taxonomy_id
            INNER JOIN {$wpdb->terms}          AS tag_t  ON tag_tt.term_id = tag_t.term_id
            WHERE tag_tr.object_id = {$wpdb->posts}.ID
              AND tag_tt.taxonomy  = 'product_tag'
              AND tag_t.name       LIKE '%{$safe_term}%'
        )";
    }

    private function build_meta_keywords_condition( $safe_term ) {
        global $wpdb;
        $raw       = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'fuzzy_search_meta_keys' LIMIT 1" );
        $decoded   = json_decode( $raw, true );
        $meta_keys = is_array( $decoded ) ? $decoded : $this->searchable_meta_keys;
        if ( empty( $meta_keys ) ) return '0';
        $keys_in = implode( ',', array_map( fn( $k ) => "'" . esc_sql( $k ) . "'", $meta_keys ) );
        return "EXISTS (
            SELECT 1 FROM {$wpdb->postmeta} AS kw_meta
            WHERE kw_meta.post_id  = {$wpdb->posts}.ID
              AND kw_meta.meta_key IN ({$keys_in})
              AND kw_meta.meta_value LIKE '%{$safe_term}%'
        )";
    }
}

new Fuzzy_Search_Engine();


// ═════════════════════════════════════════════════════════════════════════════
// PRODUCT TAG MANAGER
// ═════════════════════════════════════════════════════════════════════════════

class Fuzzy_Tag_Manager {

    public function __construct() {
        add_action( 'admin_menu',                    [ $this, 'add_admin_page' ] );
        add_action( 'admin_post_fuzzy_export_tags',  [ $this, 'handle_export' ]  );
        add_action( 'admin_post_fuzzy_import_tags',  [ $this, 'handle_import' ]  );
        add_action( 'admin_notices',                 [ $this, 'show_notices' ]   );
    }

    public function add_admin_page() {
        add_submenu_page( 'woocommerce', 'Product Tag Manager', 'Product Tag Manager',
            'manage_woocommerce', 'fuzzy-tag-manager', [ $this, 'render_page' ] );
    }

    public function render_page() {
        fuzzy_admin_styles();
        $post_url = esc_url( admin_url( 'admin-post.php' ) );
        ?>
        <div class="wrap lfs-wrap">
            <?php fuzzy_page_header( 'Product Tag Manager', 'Bulk-manage product tags via CSV — export, edit in Excel, import back.' ); ?>

            <div class="lfs-two-col">
                <div class="lfs-card">
                    <div class="lfs-card-icon" style="background:#e0f2fe;">⬇</div>
                    <h2>Export Products &amp; Tags</h2>
                    <p>Downloads every product with its current tags as a CSV file. Open directly in Excel to edit.</p>
                    <form method="post" action="<?php echo $post_url; ?>">
                        <?php wp_nonce_field( 'fuzzy_export_tags' ); ?>
                        <input type="hidden" name="action" value="fuzzy_export_tags">
                        <button type="submit" class="lfs-btn lfs-btn-primary">Download CSV</button>
                    </form>
                </div>

                <div class="lfs-card">
                    <div class="lfs-card-icon" style="background:#dcfce7;">⬆</div>
                    <h2>Import Tags from CSV</h2>
                    <p>Upload your edited file. Tags are matched by <strong>Product ID</strong> — don't change that column.</p>
                    <form method="post" action="<?php echo $post_url; ?>" enctype="multipart/form-data">
                        <?php wp_nonce_field( 'fuzzy_import_tags' ); ?>
                        <input type="hidden" name="action" value="fuzzy_import_tags">
                        <div class="lfs-file-row">
                            <input type="file" name="tags_csv" accept=".csv" required class="lfs-file-input">
                            <button type="submit" class="lfs-btn lfs-btn-primary">Import Tags</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="lfs-info-box">
                <strong>How to use:</strong>
                <ol>
                    <li>Click <em>Download CSV</em> and open the file in Excel.</li>
                    <li>Edit the <strong>Tags</strong> column — separate multiple tags with a comma, e.g. <code>argan oil, dry hair, sulphate free</code></li>
                    <li>Save as <strong>CSV UTF-8</strong> (File → Save As → CSV UTF-8).</li>
                    <li>Upload using <em>Import Tags</em> above.</li>
                </ol>
                <p style="margin:8px 0 0;"><strong>Note:</strong> Importing replaces existing tags for every product row in the file. Products not in the file are untouched.</p>
            </div>
        </div>
        <?php
    }

    public function handle_export() {
        check_admin_referer( 'fuzzy_export_tags' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        global $wpdb;

        // Give large exports enough room to run
        @set_time_limit( 300 );
        @ini_set( 'memory_limit', '256M' );

        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="product-tags-' . date( 'Y-m-d' ) . '.csv"' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );

        // Disable output buffering so we can stream rows to the browser
        while ( ob_get_level() > 0 ) ob_end_flush();

        $out = fopen( 'php://output', 'w' );
        fputs( $out, "\xEF\xBB\xBF" );
        fputcsv( $out, [ 'Product ID', 'SKU', 'Product Name', 'Tags' ] );

        $batch  = 200;
        $offset = 0;

        do {
            // Fetch one batch: ID + title + SKU in a single lightweight query
            $products = $wpdb->get_results( $wpdb->prepare(
                "SELECT p.ID,
                        p.post_title AS name,
                        COALESCE( MAX( CASE WHEN pm.meta_key = '_sku' THEN pm.meta_value END ), '' ) AS sku
                 FROM   {$wpdb->posts} p
                 LEFT   JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sku'
                 WHERE  p.post_type   = 'product'
                 AND    p.post_status IN ('publish','draft')
                 GROUP  BY p.ID
                 ORDER  BY p.post_title ASC
                 LIMIT  %d OFFSET %d",
                $batch, $offset
            ) );

            if ( empty( $products ) ) break;

            // Fetch tags for every product in this batch — one query, not N queries
            $ids          = array_column( $products, 'ID' );
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

            $tag_rows = $wpdb->get_results( $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                "SELECT tr.object_id, t.name
                 FROM   {$wpdb->term_relationships} tr
                 JOIN   {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 JOIN   {$wpdb->terms}          t  ON t.term_id          = tt.term_id
                 WHERE  tr.object_id IN ($placeholders)
                 AND    tt.taxonomy  = 'product_tag'
                 ORDER  BY tr.object_id, t.name",
                ...$ids
            ) );

            // Group tag names by product ID
            $tags_map = [];
            foreach ( $tag_rows as $row ) {
                $tags_map[ $row->object_id ][] = $row->name;
            }

            // Write CSV rows and flush to browser
            foreach ( $products as $p ) {
                $tags = isset( $tags_map[ $p->ID ] ) ? implode( ', ', $tags_map[ $p->ID ] ) : '';
                fputcsv( $out, [ $p->ID, $p->sku, $p->name, $tags ] );
            }

            flush();

            $offset += $batch;
            unset( $products, $tag_rows, $tags_map );

        } while ( true );

        fclose( $out );
        exit;
    }

    public function handle_import() {
        check_admin_referer( 'fuzzy_import_tags' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $base = admin_url( 'admin.php' ) . '?page=fuzzy-tag-manager';

        if ( empty( $_FILES['tags_csv']['tmp_name'] ) ) {
            wp_redirect( $base . '&fuzzy_error=no_file' ); exit;
        }

        $file = fopen( $_FILES['tags_csv']['tmp_name'], 'r' );
        $hdr  = fgetcsv( $file );
        if ( $hdr ) $hdr[0] = ltrim( $hdr[0], "\xEF\xBB\xBF" );

        if ( ! $hdr || trim( $hdr[0] ) !== 'Product ID' ) {
            fclose( $file ); wp_redirect( $base . '&fuzzy_error=invalid_format' ); exit;
        }

        $updated = $skipped = 0;
        while ( ( $row = fgetcsv( $file ) ) !== false ) {
            if ( empty( $row[0] ) ) continue;
            $id = intval( $row[0] );
            if ( get_post_type( $id ) !== 'product' ) { $skipped++; continue; }
            $tags   = array_values( array_filter( array_map( 'trim', explode( ',', $row[3] ?? '' ) ) ) );
            $result = wp_set_object_terms( $id, $tags, 'product_tag' );
            is_wp_error( $result ) ? $skipped++ : $updated++;
        }

        fclose( $file );
        wp_redirect( $base . '&fuzzy_updated=' . $updated . '&fuzzy_skipped=' . $skipped );
        exit;
    }

    public function show_notices() {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'woocommerce_page_fuzzy-tag-manager' ) return;

        if ( isset( $_GET['fuzzy_updated'] ) ) {
            $u = intval( $_GET['fuzzy_updated'] );
            $s = intval( $_GET['fuzzy_skipped'] );
            $m = "Tags updated for <strong>{$u}</strong> product(s)." . ( $s ? " <strong>{$s}</strong> row(s) skipped." : '' );
            echo "<div class='notice notice-success is-dismissible'><p>{$m}</p></div>";
        }
        if ( isset( $_GET['fuzzy_error'] ) ) {
            $msgs = [ 'no_file' => 'No file uploaded.', 'invalid_format' => 'Invalid format — use the exported CSV as your template.' ];
            echo "<div class='notice notice-error is-dismissible'><p>" . ( $msgs[ sanitize_key( $_GET['fuzzy_error'] ) ] ?? 'Unknown error.' ) . "</p></div>";
        }
    }
}

new Fuzzy_Tag_Manager();


// ═════════════════════════════════════════════════════════════════════════════
// SETUP WIZARD
// ═════════════════════════════════════════════════════════════════════════════

class Fuzzy_Setup_Wizard {

    private $total_steps = 6;

    private $steps = [
        1 => [ 'label' => 'Welcome',      'icon' => '👋' ],
        2 => [ 'label' => 'Fuzzy Search', 'icon' => '🔍' ],
        3 => [ 'label' => 'Aliases',      'icon' => '🔀' ],
        4 => [ 'label' => 'Meta Keys',    'icon' => '🏷️'  ],
        5 => [ 'label' => 'Product Tags', 'icon' => '🗂️'  ],
        6 => [ 'label' => 'All Done',     'icon' => '✅' ],
    ];

    public function __construct() {
        add_action( 'admin_menu',                           [ $this, 'add_wizard_page' ]        );
        add_action( 'admin_post_fuzzy_save_alias',          [ $this, 'handle_save_alias' ]      );
        add_action( 'admin_post_fuzzy_delete_alias',        [ $this, 'handle_delete_alias' ]    );
        add_action( 'admin_post_fuzzy_export_aliases',      [ $this, 'handle_export_aliases' ]  );
        add_action( 'admin_post_fuzzy_import_aliases',      [ $this, 'handle_import_aliases' ]  );
        add_action( 'admin_post_fuzzy_save_meta_key',       [ $this, 'handle_save_meta_key' ]   );
        add_action( 'admin_post_fuzzy_delete_meta_key',     [ $this, 'handle_delete_meta_key' ] );
    }

    public function add_wizard_page() {
        add_submenu_page( 'woocommerce', 'Search Setup Wizard', 'Search Setup Wizard',
            'manage_woocommerce', 'fuzzy-wizard', [ $this, 'render' ] );
    }

    // ── Main renderer ─────────────────────────────────────────────────────────

    public function render() {
        $step = isset( $_GET['step'] )
            ? max( 1, min( intval( $_GET['step'] ), $this->total_steps ) ) : 1;

        fuzzy_admin_styles();
        echo '<div class="wrap lfs-wrap lfs-wizard">';
        $this->render_progress( $step );

        switch ( $step ) {
            case 1: $this->step_welcome();   break;
            case 2: $this->step_fuzzy();     break;
            case 3: $this->step_aliases();   break;
            case 4: $this->step_meta_keys(); break;
            case 5: $this->step_tags();      break;
            case 6: $this->step_done();      break;
        }

        echo '</div>';
    }

    // ── Progress bar ──────────────────────────────────────────────────────────

    private function render_progress( $current ) {
        echo '<div class="lfs-progress">';
        foreach ( $this->steps as $n => $info ) {
            $state = $n === $current ? 'active' : ( $n < $current ? 'done' : 'pending' );
            $url   = esc_url( add_query_arg( [ 'page' => 'fuzzy-wizard', 'step' => $n ], admin_url( 'admin.php' ) ) );
            $dot   = $state === 'done' ? '✓' : $n;
            echo "<a href='{$url}' class='lfs-step lfs-step--{$state}'>";
            echo "  <span class='lfs-step__dot'>{$dot}</span>";
            echo "  <span class='lfs-step__label'>{$info['label']}</span>";
            echo '</a>';
        }
        echo '</div>';
    }

    // ── Navigation ────────────────────────────────────────────────────────────

    private function nav( $step ) {
        $prev = $step > 1
            ? esc_url( add_query_arg( [ 'page' => 'fuzzy-wizard', 'step' => $step - 1 ], admin_url( 'admin.php' ) ) ) : null;
        $next = $step < $this->total_steps
            ? esc_url( add_query_arg( [ 'page' => 'fuzzy-wizard', 'step' => $step + 1 ], admin_url( 'admin.php' ) ) ) : null;

        echo '<div class="lfs-nav">';
        echo $prev ? "<a href='{$prev}' class='lfs-btn lfs-btn-ghost'>← Back</a>" : '<span></span>';
        echo $next ? "<a href='{$next}' class='lfs-btn lfs-btn-primary'>Continue →</a>"
                   : "<a href='" . esc_url( admin_url( 'admin.php?page=fuzzy-wizard&step=1' ) ) . "' class='lfs-btn lfs-btn-ghost'>↺ Start Over</a>";
        echo '</div>';
    }

    // ── Step 1: Welcome ───────────────────────────────────────────────────────

    private function step_welcome() {
        ?>
        <div class="lfs-hero">
            <div class="lfs-hero__emoji">🔍</div>
            <h1>Welcome to Fuzzy Search</h1>
            <p>Your WooCommerce / WoodMart search just got a serious upgrade. Here's everything this plugin does — automatically, in the background.</p>
        </div>

        <div class="lfs-feature-grid">
            <?php
            $features = [
                [ '🔍', 'Fuzzy Matching',    'Catches typos, swapped characters, and repeated letters automatically.' ],
                [ '🔊', 'Phonetic Search',   'Finds products even when customers spell them differently but sound the same.' ],
                [ '🔀', 'Word Aliases',      'Redirect synonyms — customers who search "SPF" find your sunscreen products.' ],
                [ '🏷️', 'Meta Keywords',     'Searches RankMath focus keywords and any other product meta field you choose.' ],
                [ '🗂️', 'Product Tags',      'WooCommerce product tags are fully searched — great for extra keywords.' ],
                [ '📊', 'Relevance Scoring', 'Exact matches rank first. Results are always sorted by how well they match.' ],
            ];
            foreach ( $features as [ $icon, $title, $desc ] ) : ?>
                <div class="lfs-feature-card">
                    <div class="lfs-feature-card__icon"><?php echo $icon; ?></div>
                    <h3><?php echo esc_html( $title ); ?></h3>
                    <p><?php echo esc_html( $desc ); ?></p>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
        $this->nav( 1 );
    }

    // ── Step 2: Fuzzy Search ──────────────────────────────────────────────────

    private function step_fuzzy() {
        ?>
        <div class="lfs-card">
            <h2>🔍 How Fuzzy Search Works</h2>
            <p>Fuzzy search is <strong>fully automatic</strong> — nothing to configure here. It runs on every search across your products and handles four types of input errors:</p>

            <div class="lfs-match-grid">
                <?php
                $matches = [
                    [ 'Transpositions',  'Adjacent characters swapped',           'shmapo',     'Shampoo'     ],
                    [ 'Missing letters', 'A character was dropped',               'condtioner', 'Conditioner' ],
                    [ 'Extra repeats',   'Letters typed twice or more',           'shaammpoo',  'Shampoo'     ],
                    [ 'Phonetic',        'Sounds the same, spelled differently',  'serrum',     'Serum'       ],
                ];
                foreach ( $matches as [ $type, $desc, $bad, $good ] ) : ?>
                    <div class="lfs-match-card">
                        <div class="lfs-match-card__type"><?php echo esc_html( $type ); ?></div>
                        <div class="lfs-match-card__desc"><?php echo esc_html( $desc ); ?></div>
                        <div class="lfs-match-card__example">
                            <span class="lfs-badge lfs-badge--red"><?php echo esc_html( $bad ); ?></span>
                            <span class="lfs-match-arrow">→</span>
                            <span class="lfs-badge lfs-badge--green"><?php echo esc_html( $good ); ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="lfs-tip">
                <strong>Multi-word searches:</strong> For queries like <em>"blue shampoo"</em>, every word must match — but each word can match through any of the methods above.
            </div>
        </div>
        <?php
        $this->nav( 2 );
    }

    // ── Step 3: Aliases ───────────────────────────────────────────────────────

    private function step_aliases() {
        $aliases  = $this->get_aliases();
        $post_url = esc_url( admin_url( 'admin-post.php' ) );
        $back_url = esc_url( add_query_arg( [ 'page' => 'fuzzy-wizard', 'step' => 3 ], admin_url( 'admin.php' ) ) );
        ?>
        <div class="lfs-card">
            <h2>🔀 Word Aliases</h2>
            <p>Use aliases for <strong>true synonyms only</strong> — completely different words that mean the same thing. Fuzzy search already handles misspellings automatically.</p>

            <div class="lfs-tip lfs-tip--amber">
                <strong>Good alias examples:</strong> &nbsp;
                <code>spf</code> → <code>sunscreen</code> &nbsp;·&nbsp;
                <code>hair dye</code> → <code>hair colour</code> &nbsp;·&nbsp;
                <code>tinted moisturiser</code> → <code>bb cream</code>
            </div>

            <?php if ( ! empty( $aliases ) ) : ?>
                <table class="lfs-table">
                    <thead>
                        <tr><th>Customer searches…</th><th>Plugin searches for…</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $aliases as $from => $targets ) :
                        $targets = (array) $targets; // handle legacy single-string values
                    ?>
                        <tr>
                            <td><code><?php echo esc_html( $from ); ?></code></td>
                            <td>
                                <?php foreach ( $targets as $t ) : ?>
                                    <span class="lfs-target-pill"><?php echo esc_html( $t ); ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td class="lfs-table__action">
                                <form method="post" action="<?php echo $post_url; ?>">
                                    <?php wp_nonce_field( 'fuzzy_delete_alias' ); ?>
                                    <input type="hidden" name="action" value="fuzzy_delete_alias">
                                    <input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
                                    <button type="submit" class="lfs-btn-icon lfs-btn-icon--red" title="Remove" onclick="return confirm('Remove this alias?')">✕</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else : ?>
                <div class="lfs-empty">No aliases configured yet — add one below or import from a CSV.</div>
            <?php endif; ?>

            <div class="lfs-section-label">Add or update an alias</div>
            <form method="post" action="<?php echo $post_url; ?>" class="lfs-inline-form">
                <?php wp_nonce_field( 'fuzzy_save_alias' ); ?>
                <input type="hidden" name="action" value="fuzzy_save_alias">
                <input type="hidden" name="_redirect" value="<?php echo $back_url; ?>">
                <div class="lfs-inline-form__row">
                    <span class="lfs-inline-form__label">When they search</span>
                    <input type="text" name="from" placeholder="e.g. hair dye" required class="lfs-input">
                    <span class="lfs-inline-form__arrow">→</span>
                    <span class="lfs-inline-form__label">search for</span>
                    <input type="text" name="to" placeholder="e.g. hair colour, hair colouring" required class="lfs-input lfs-input--wide">
                    <button type="submit" class="lfs-btn lfs-btn-primary">Save</button>
                </div>
                <p style="margin:6px 0 0;font-size:12px;color:#94a3b8;">Separate multiple targets with a comma. Saving the same source term again updates it.</p>
            </form>

            <hr class="lfs-divider">

            <div class="lfs-section-label">Import &amp; Export</div>
            <div class="lfs-two-col lfs-two-col--compact">
                <div class="lfs-mini-card">
                    <div class="lfs-mini-card__icon">⬇</div>
                    <div>
                        <strong>Export Aliases</strong>
                        <p>Download your aliases as a CSV to back them up or edit in bulk.</p>
                        <form method="post" action="<?php echo $post_url; ?>">
                            <?php wp_nonce_field( 'fuzzy_export_aliases' ); ?>
                            <input type="hidden" name="action" value="fuzzy_export_aliases">
                            <button type="submit" class="lfs-btn lfs-btn-secondary">Download CSV</button>
                        </form>
                    </div>
                </div>
                <div class="lfs-mini-card">
                    <div class="lfs-mini-card__icon">⬆</div>
                    <div>
                        <strong>Import Aliases</strong>
                        <p>Upload a CSV with columns <code>Search Term</code> and <code>Replace With</code>.</p>
                        <form method="post" action="<?php echo $post_url; ?>" enctype="multipart/form-data">
                            <?php wp_nonce_field( 'fuzzy_import_aliases' ); ?>
                            <input type="hidden" name="action" value="fuzzy_import_aliases">
                            <input type="hidden" name="_redirect" value="<?php echo $back_url; ?>">
                            <div class="lfs-file-row">
                                <input type="file" name="aliases_csv" accept=".csv" required class="lfs-file-input">
                                <button type="submit" class="lfs-btn lfs-btn-secondary">Import</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <?php
        $this->nav( 3 );
    }

    // ── Step 4: Meta Keys ─────────────────────────────────────────────────────

    private function step_meta_keys() {
        global $wpdb;

        $meta_keys = $this->get_meta_keys();
        $post_url  = esc_url( admin_url( 'admin-post.php' ) );
        $back_url  = esc_url( add_query_arg( [ 'page' => 'fuzzy-wizard', 'step' => 4 ], admin_url( 'admin.php' ) ) );

        // All distinct meta keys that exist on products — used to populate the dropdown
        $available = $wpdb->get_col(
            "SELECT DISTINCT pm.meta_key
             FROM   {$wpdb->postmeta} pm
             INNER  JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE  p.post_type = 'product'
             ORDER  BY pm.meta_key ASC
             LIMIT  500"
        );
        ?>
        <div class="lfs-card">
            <h2>🏷️ Meta Keywords</h2>
            <p>These are WordPress postmeta field names searched alongside product titles. <strong>RankMath's focus keyword field</strong> is included by default.</p>

            <div class="lfs-tip">
                The dropdown below lists every meta key that exists on your products. Start typing to filter — or type a key name manually if it's not listed yet.
            </div>

            <?php if ( ! empty( $meta_keys ) ) : ?>
                <table class="lfs-table">
                    <thead><tr><th>Meta Field Name</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ( $meta_keys as $key ) : ?>
                        <tr>
                            <td><code><?php echo esc_html( $key ); ?></code></td>
                            <td class="lfs-table__action">
                                <form method="post" action="<?php echo $post_url; ?>">
                                    <?php wp_nonce_field( 'fuzzy_delete_meta_key' ); ?>
                                    <input type="hidden" name="action" value="fuzzy_delete_meta_key">
                                    <input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
                                    <button type="submit" class="lfs-btn-icon lfs-btn-icon--red" title="Remove" onclick="return confirm('Remove this key?')">✕</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else : ?>
                <div class="lfs-empty">No meta keys configured. Search uses title, content, SKU, and product tags only.</div>
            <?php endif; ?>

            <div class="lfs-section-label">Add a meta field</div>
            <form method="post" action="<?php echo $post_url; ?>" class="lfs-inline-form">
                <?php wp_nonce_field( 'fuzzy_save_meta_key' ); ?>
                <input type="hidden" name="action" value="fuzzy_save_meta_key">
                <input type="hidden" name="_redirect" value="<?php echo $back_url; ?>">
                <div class="lfs-inline-form__row">
                    <input type="text"
                           name="key"
                           list="fuzzy-meta-key-options"
                           placeholder="Type or pick a field name…"
                           required
                           autocomplete="off"
                           class="lfs-input lfs-input--wide">
                    <button type="submit" class="lfs-btn lfs-btn-primary">Add Key</button>
                </div>
                <!-- Datalist: browser renders this as a filterable dropdown -->
                <datalist id="fuzzy-meta-key-options">
                    <?php foreach ( $available as $k ) : ?>
                        <option value="<?php echo esc_attr( $k ); ?>">
                    <?php endforeach; ?>
                </datalist>
                <?php if ( ! empty( $available ) ) : ?>
                    <p style="margin:8px 0 0; font-size:12px; color:#94a3b8;">
                        <?php echo count( $available ); ?> meta field(s) found on your products.
                    </p>
                <?php endif; ?>
            </form>
        </div>
        <?php
        $this->nav( 4 );
    }

    // ── Step 5: Product Tags ──────────────────────────────────────────────────

    private function step_tags() {
        $tag_url = esc_url( admin_url( 'admin.php?page=fuzzy-tag-manager' ) );
        ?>
        <div class="lfs-card">
            <h2>🗂️ Product Tags</h2>
            <p>WooCommerce product tags are automatically included in every search query — no configuration needed. Tags are the easiest way to add extra searchable keywords to any product.</p>

            <div class="lfs-tag-example">
                <div class="lfs-tag-example__title">Example — <em>Argan Oil Moisturising Shampoo</em></div>
                <div class="lfs-tag-example__tags">
                    <?php
                    foreach ( [ 'argan oil', 'sulphate free', 'dry hair', 'paraben free', 'moisturising', 'keratin', 'repair', 'colour safe' ] as $t ) {
                        echo "<span class='lfs-tag'>" . esc_html( $t ) . "</span>";
                    }
                    ?>
                </div>
                <div class="lfs-tag-example__note">A customer searching <em>"sulphate free"</em> or <em>"keratin"</em> will now find this product — even though those words aren't in the title.</div>
            </div>

            <p>Use the <strong>Tag Manager</strong> to export all your products as a spreadsheet, add tags in bulk, and import them back — no need to edit products one by one.</p>

            <a href="<?php echo $tag_url; ?>" class="lfs-btn lfs-btn-primary lfs-btn--large" target="_blank">Open Tag Manager →</a>
        </div>
        <?php
        $this->nav( 5 );
    }

    // ── Step 6: Done ──────────────────────────────────────────────────────────

    private function step_done() {
        $alias_count = count( $this->get_aliases() );
        $meta_count  = count( $this->get_meta_keys() );
        $tag_url     = esc_url( admin_url( 'admin.php?page=fuzzy-tag-manager' ) );
        $wizard_url  = esc_url( admin_url( 'admin.php?page=fuzzy-wizard&step=1' ) );
        ?>
        <div class="lfs-done">
            <div class="lfs-done__badge">✅</div>
            <h1>You're all set!</h1>
            <p>Fuzzy search is active across your store. Here's a summary of what's running:</p>

            <div class="lfs-summary-grid">
                <?php
                $summary = [
                    [ '🔍', 'Fuzzy Matching',   'Typos & phonetic — automatic'              ],
                    [ '🔀', 'Word Aliases',      "{$alias_count} synonym(s) configured"      ],
                    [ '🏷️', 'Meta Keywords',     "{$meta_count} field(s) searched"           ],
                    [ '🗂️', 'Product Tags',      'All tags searched on every query'          ],
                    [ '📦', 'SKU Search',         'Search by product code directly'           ],
                    [ '📊', 'Relevance Scoring', 'Best matches always ranked first'           ],
                ];
                foreach ( $summary as [ $icon, $title, $desc ] ) : ?>
                    <div class="lfs-summary-item">
                        <span class="lfs-summary-item__icon"><?php echo $icon; ?></span>
                        <div>
                            <strong><?php echo esc_html( $title ); ?></strong>
                            <div class="lfs-summary-item__desc"><?php echo esc_html( $desc ); ?></div>
                        </div>
                        <span class="lfs-summary-item__check">✓</span>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="lfs-done__actions">
                <a href="<?php echo $tag_url; ?>" class="lfs-btn lfs-btn-primary lfs-btn--large">Open Tag Manager</a>
                <a href="<?php echo $wizard_url; ?>" class="lfs-btn lfs-btn-ghost">↺ Review Setup</a>
            </div>
        </div>
        <?php
    }

    // ── Alias handlers ────────────────────────────────────────────────────────

    public function handle_save_alias() {
        check_admin_referer( 'fuzzy_save_alias' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $from    = strtolower( sanitize_text_field( trim( $_POST['from'] ?? '' ) ) );
        $to_raw  = sanitize_text_field( trim( $_POST['to'] ?? '' ) );

        if ( $from !== '' && $to_raw !== '' ) {
            // Support comma-separated targets: "hair colour, hair colouring"
            $targets = array_values( array_filter( array_map( 'trim', explode( ',', $to_raw ) ) ) );
            if ( ! empty( $targets ) ) {
                $aliases          = $this->get_aliases();
                $aliases[ $from ] = $targets;
                $this->save_aliases( $aliases );
            }
        }

        wp_redirect( sanitize_url( $_POST['_redirect'] ?? admin_url( 'admin.php?page=fuzzy-wizard&step=3' ) ) );
        exit;
    }

    public function handle_delete_alias() {
        check_admin_referer( 'fuzzy_delete_alias' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $from    = strtolower( sanitize_text_field( $_POST['from'] ?? '' ) );
        $aliases = $this->get_aliases();
        unset( $aliases[ $from ] );
        $this->save_aliases( $aliases );

        wp_redirect( admin_url( 'admin.php?page=fuzzy-wizard&step=3' ) );
        exit;
    }

    public function handle_export_aliases() {
        check_admin_referer( 'fuzzy_export_aliases' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $aliases = $this->get_aliases();

        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="search-aliases-' . date( 'Y-m-d' ) . '.csv"' );
        header( 'Pragma: no-cache' );

        $out = fopen( 'php://output', 'w' );
        fputs( $out, "\xEF\xBB\xBF" );
        fputcsv( $out, [ 'Search Term', 'Replace With' ] );

        foreach ( $aliases as $from => $to ) {
            fputcsv( $out, [ $from, $to ] );
        }

        fclose( $out );
        exit;
    }

    public function handle_import_aliases() {
        check_admin_referer( 'fuzzy_import_aliases' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $redirect = sanitize_url( $_POST['_redirect'] ?? admin_url( 'admin.php?page=fuzzy-wizard&step=3' ) );

        if ( empty( $_FILES['aliases_csv']['tmp_name'] ) ) {
            wp_redirect( $redirect ); exit;
        }

        $file = fopen( $_FILES['aliases_csv']['tmp_name'], 'r' );
        $hdr  = fgetcsv( $file );
        if ( $hdr ) $hdr[0] = ltrim( $hdr[0], "\xEF\xBB\xBF" );

        if ( ! $hdr || trim( $hdr[0] ) !== 'Search Term' ) {
            fclose( $file ); wp_redirect( $redirect ); exit;
        }

        $aliases = $this->get_aliases();

        while ( ( $row = fgetcsv( $file ) ) !== false ) {
            $from = strtolower( sanitize_text_field( $row[0] ?? '' ) );
            $to   = sanitize_text_field( $row[1] ?? '' );
            if ( $from && $to ) $aliases[ $from ] = $to;
        }

        fclose( $file );
        $this->save_aliases( $aliases );

        wp_redirect( $redirect );
        exit;
    }

    // ── Meta key handlers ─────────────────────────────────────────────────────

    public function handle_save_meta_key() {
        check_admin_referer( 'fuzzy_save_meta_key' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $key = sanitize_key( $_POST['key'] ?? '' );
        if ( $key ) {
            $keys = $this->get_meta_keys();
            if ( ! in_array( $key, $keys, true ) ) {
                $keys[] = $key;
                $this->save_meta_keys( $keys );
            }
        }

        wp_redirect( sanitize_url( $_POST['_redirect'] ?? admin_url( 'admin.php?page=fuzzy-wizard&step=4' ) ) );
        exit;
    }

    public function handle_delete_meta_key() {
        check_admin_referer( 'fuzzy_delete_meta_key' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Unauthorised' );

        $key  = sanitize_key( $_POST['key'] ?? '' );
        $keys = array_values( array_filter( $this->get_meta_keys(), fn( $k ) => $k !== $key ) );
        $this->save_meta_keys( $keys );

        wp_redirect( admin_url( 'admin.php?page=fuzzy-wizard&step=4' ) );
        exit;
    }

    // ── Reliable read/write helpers ───────────────────────────────────────────
    // Stored as JSON. Written with raw UPDATE + INSERT so no WP caching layer
    // can intercept or silently skip the write.

    private function get_aliases() {
        return fuzzy_db_read_json( 'fuzzy_search_aliases', [] );
    }

    private function save_aliases( array $aliases ) {
        fuzzy_db_write_json( 'fuzzy_search_aliases', $aliases );
    }

    private function get_meta_keys() {
        return fuzzy_db_read_json( 'fuzzy_search_meta_keys', [ 'rank_math_focus_keyword' ] );
    }

    private function save_meta_keys( array $keys ) {
        fuzzy_db_write_json( 'fuzzy_search_meta_keys', $keys );
    }
}

new Fuzzy_Setup_Wizard();


// ═════════════════════════════════════════════════════════════════════════════
// SHARED UI — styles & helpers
// ═════════════════════════════════════════════════════════════════════════════

// ─────────────────────────────────────────────────────────────────────────────
// SHARED DB HELPERS — used by both engine and wizard
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Read a JSON-encoded option directly from the database.
 * Bypasses WordPress's option cache entirely so reads are always fresh.
 */
function fuzzy_db_read_json( string $name, $default ) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $raw = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = '" . esc_sql( $name ) . "' LIMIT 1" );
    if ( $raw === null ) return $default;
    $decoded = json_decode( $raw, true );
    return is_array( $decoded ) ? $decoded : $default;
}

/**
 * Write a JSON-encoded option directly to the database.
 * Uses UPDATE then INSERT so the write always goes through regardless of cache state.
 */
function fuzzy_db_write_json( string $name, array $value ) {
    global $wpdb;
    $json = wp_json_encode( $value );
    $safe = esc_sql( $name );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $updated = $wpdb->query( $wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = '" . $safe . "'",
        $json
    ) );

    if ( $updated === 0 ) {
        // No row existed — insert fresh
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('" . $safe . "', %s, 'yes')",
            $json
        ) );
    }

    // Clear WP's in-memory cache so get_option() reflects the new value in the same request
    wp_cache_delete( $name, 'options' );
    wp_cache_delete( 'alloptions', 'options' );
}

/**
 * Returns the alias target(s) for a given search term, or [] if none configured.
 * Aliases are stored as { "from": ["to1", "to2", ...] }.
 */
function fuzzy_get_alias_targets( string $term ): array {
    $lower   = strtolower( trim( $term ) );
    $aliases = fuzzy_db_read_json( 'fuzzy_search_aliases', [] );
    if ( ! isset( $aliases[ $lower ] ) ) return [];
    return array_values( array_filter( (array) $aliases[ $lower ] ) );
}

function fuzzy_admin_styles() {
    static $printed = false;
    if ( $printed ) return;
    $printed = true;
    ?>
    <style>
    /* ── Reset & layout ─────────────────────────────────────────────── */
    .lfs-wrap { max-width: 860px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
    .lfs-wrap h1.wp-heading-inline { display: none; }

    /* ── Page header ────────────────────────────────────────────────── */
    .lfs-page-header { margin: 20px 0 28px; }
    .lfs-page-header h1 { font-size: 26px; font-weight: 700; color: #1e1b4b; margin: 0 0 6px; }
    .lfs-page-header p  { color: #64748b; margin: 0; font-size: 14px; }

    /* ── Cards ──────────────────────────────────────────────────────── */
    .lfs-card {
        background: #fff;
        border-radius: 12px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08), 0 1px 2px rgba(0,0,0,.05);
        padding: 28px 32px;
        margin-bottom: 20px;
    }
    .lfs-card h2 { font-size: 20px; margin: 0 0 12px; color: #1e1b4b; }
    .lfs-card p  { color: #475569; line-height: 1.7; margin: 0 0 12px; }
    .lfs-card-icon {
        width: 48px; height: 48px; border-radius: 12px;
        display: flex; align-items: center; justify-content: center;
        font-size: 22px; margin-bottom: 14px;
    }

    /* ── Two-column layout ──────────────────────────────────────────── */
    .lfs-two-col { display: flex; gap: 20px; margin-bottom: 20px; }
    .lfs-two-col > * { flex: 1; }
    .lfs-two-col--compact { gap: 14px; margin-bottom: 0; }

    /* ── Mini cards ─────────────────────────────────────────────────── */
    .lfs-mini-card {
        background: #f8fafc; border: 1px solid #e2e8f0;
        border-radius: 10px; padding: 18px 20px;
        display: flex; gap: 14px; align-items: flex-start;
    }
    .lfs-mini-card__icon { font-size: 22px; margin-top: 2px; }
    .lfs-mini-card strong { display: block; font-size: 14px; color: #1e1b4b; margin-bottom: 4px; }
    .lfs-mini-card p { font-size: 13px; color: #64748b; margin: 0 0 10px; }

    /* ── Buttons ────────────────────────────────────────────────────── */
    .lfs-btn {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 9px 18px; border-radius: 8px; font-size: 14px;
        font-weight: 500; cursor: pointer; text-decoration: none;
        border: none; transition: all .15s ease; line-height: 1;
    }
    .lfs-btn-primary   { background: #4f46e5; color: #fff; }
    .lfs-btn-primary:hover, .lfs-btn-primary:focus { background: #4338ca; color: #fff; }
    .lfs-btn-secondary { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }
    .lfs-btn-secondary:hover { background: #e2e8f0; color: #1e293b; }
    .lfs-btn-ghost     { background: transparent; color: #64748b; border: 1px solid #e2e8f0; }
    .lfs-btn-ghost:hover { background: #f8fafc; color: #1e293b; }
    .lfs-btn--large    { padding: 12px 24px; font-size: 15px; border-radius: 10px; }
    .lfs-btn-icon {
        width: 28px; height: 28px; border-radius: 6px; border: none;
        cursor: pointer; font-size: 13px; display: inline-flex;
        align-items: center; justify-content: center; transition: all .15s;
    }
    .lfs-btn-icon--red { background: #fee2e2; color: #dc2626; }
    .lfs-btn-icon--red:hover { background: #fca5a5; }

    /* ── Tables ─────────────────────────────────────────────────────── */
    .lfs-table { width: 100%; border-collapse: collapse; margin: 14px 0 22px; }
    .lfs-table th {
        text-align: left; padding: 10px 14px;
        background: #f8fafc; font-size: 12px; font-weight: 600;
        text-transform: uppercase; letter-spacing: .05em; color: #64748b;
        border-bottom: 1px solid #e2e8f0;
    }
    .lfs-table td { padding: 10px 14px; border-bottom: 1px solid #f1f5f9; font-size: 13px; vertical-align: middle; }
    .lfs-table tr:last-child td { border-bottom: none; }
    .lfs-table tbody tr:hover td { background: #f8fafc; }
    .lfs-table code { background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-size: 12px; }
    .lfs-table__action { width: 40px; text-align: right; }

    /* ── Forms ──────────────────────────────────────────────────────── */
    .lfs-input {
        padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px;
        font-size: 14px; color: #1e293b; outline: none; transition: border .15s;
    }
    .lfs-input:focus { border-color: #4f46e5; box-shadow: 0 0 0 3px rgba(79,70,229,.12); }
    .lfs-input--wide  { min-width: 280px; }
    .lfs-inline-form { margin-top: 8px; }
    .lfs-inline-form__row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .lfs-inline-form__label { font-size: 13px; color: #64748b; white-space: nowrap; }
    .lfs-inline-form__arrow { font-size: 16px; color: #94a3b8; }
    .lfs-file-row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 4px; }
    .lfs-file-input { font-size: 13px; }

    /* ── Misc components ────────────────────────────────────────────── */
    .lfs-tip {
        background: #eff6ff; border-left: 3px solid #4f46e5;
        padding: 12px 16px; border-radius: 0 8px 8px 0;
        font-size: 13px; color: #1e3a8a; margin: 14px 0; line-height: 1.6;
    }
    .lfs-tip--amber { background: #fffbeb; border-color: #f59e0b; color: #78350f; }
    .lfs-info-box {
        background: #f0fdf4; border: 1px solid #bbf7d0;
        border-radius: 10px; padding: 18px 22px; margin-top: 6px; font-size: 13px;
    }
    .lfs-info-box ol { margin: 8px 0 0 18px; }
    .lfs-info-box li { margin-bottom: 5px; line-height: 1.6; }
    .lfs-divider { border: none; border-top: 1px solid #f1f5f9; margin: 22px 0; }
    .lfs-section-label { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; color: #94a3b8; margin-bottom: 8px; margin-top: 4px; }
    .lfs-empty { color: #94a3b8; font-style: italic; font-size: 13px; padding: 10px 0; }
    .lfs-target-pill {
        display: inline-block; background: #e0e7ff; color: #3730a3;
        border-radius: 20px; padding: 2px 10px; font-size: 12px;
        font-weight: 500; margin: 2px 3px 2px 0;
    }
    code { background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-size: 12px; }

    /* ── Progress bar ───────────────────────────────────────────────── */
    .lfs-progress {
        display: flex; align-items: center; margin: 16px 0 28px;
        background: #fff; border-radius: 12px; padding: 16px 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08); gap: 0;
    }
    .lfs-step {
        display: flex; flex-direction: column; align-items: center; gap: 4px;
        flex: 1; text-decoration: none; position: relative; padding: 4px 6px;
    }
    .lfs-step:not(:last-child)::after {
        content: ''; position: absolute; top: 16px;
        left: calc(50% + 16px); right: calc(-50% + 16px);
        height: 2px; background: #e2e8f0;
    }
    .lfs-step--done:not(:last-child)::after,
    .lfs-step--active:not(:last-child)::after { background: #4f46e5; }
    .lfs-step__dot {
        width: 32px; height: 32px; border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        font-size: 13px; font-weight: 700; z-index: 1;
        border: 2px solid #e2e8f0; background: #fff; color: #94a3b8; transition: all .2s;
    }
    .lfs-step--active .lfs-step__dot { background: #4f46e5; border-color: #4f46e5; color: #fff; box-shadow: 0 0 0 4px rgba(79,70,229,.15); }
    .lfs-step--done   .lfs-step__dot { background: #10b981; border-color: #10b981; color: #fff; }
    .lfs-step__label  { font-size: 11px; font-weight: 500; color: #94a3b8; white-space: nowrap; }
    .lfs-step--active .lfs-step__label { color: #4f46e5; font-weight: 700; }
    .lfs-step--done   .lfs-step__label { color: #10b981; }

    /* ── Welcome hero ───────────────────────────────────────────────── */
    .lfs-hero {
        background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);
        border-radius: 16px; padding: 40px 36px; margin-bottom: 20px; text-align: center; color: #fff;
    }
    .lfs-hero__emoji { font-size: 48px; margin-bottom: 12px; }
    .lfs-hero h1 { font-size: 28px; font-weight: 700; color: #fff; margin: 0 0 10px; }
    .lfs-hero p  { color: rgba(255,255,255,.85); font-size: 15px; margin: 0; max-width: 520px; display: inline-block; }

    /* ── Feature grid ───────────────────────────────────────────────── */
    .lfs-feature-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 14px; margin-bottom: 20px; }
    .lfs-feature-card {
        background: #fff; border-radius: 12px; padding: 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,.07); text-align: center;
    }
    .lfs-feature-card__icon { font-size: 28px; margin-bottom: 10px; }
    .lfs-feature-card h3 { font-size: 14px; font-weight: 600; color: #1e1b4b; margin: 0 0 6px; }
    .lfs-feature-card p  { font-size: 13px; color: #64748b; margin: 0; line-height: 1.5; }

    /* ── Match grid ─────────────────────────────────────────────────── */
    .lfs-match-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin: 18px 0; }
    .lfs-match-card { background: #f8fafc; border-radius: 10px; padding: 16px 18px; }
    .lfs-match-card__type { font-size: 13px; font-weight: 700; color: #1e1b4b; margin-bottom: 3px; }
    .lfs-match-card__desc { font-size: 12px; color: #64748b; margin-bottom: 10px; }
    .lfs-match-card__example { display: flex; align-items: center; gap: 8px; }
    .lfs-badge { padding: 3px 10px; border-radius: 20px; font-size: 12px; font-weight: 600; font-family: monospace; }
    .lfs-badge--red   { background: #fee2e2; color: #991b1b; }
    .lfs-badge--green { background: #dcfce7; color: #166534; }
    .lfs-match-arrow  { color: #94a3b8; font-size: 14px; }

    /* ── Tag example ────────────────────────────────────────────────── */
    .lfs-tag-example { background: #f8fafc; border-radius: 10px; padding: 18px 20px; margin: 16px 0; }
    .lfs-tag-example__title { font-size: 13px; font-weight: 600; color: #1e1b4b; margin-bottom: 10px; }
    .lfs-tag-example__tags  { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
    .lfs-tag-example__note  { font-size: 13px; color: #64748b; line-height: 1.5; }
    .lfs-tag {
        background: #e0e7ff; color: #3730a3; border-radius: 20px;
        padding: 4px 12px; font-size: 12px; font-weight: 500;
    }

    /* ── Done step ──────────────────────────────────────────────────── */
    .lfs-done { text-align: center; padding: 10px 0 20px; }
    .lfs-done__badge { font-size: 64px; margin-bottom: 12px; }
    .lfs-done h1 { font-size: 28px; font-weight: 700; color: #1e1b4b; margin: 0 0 8px; }
    .lfs-done > p { color: #64748b; margin-bottom: 24px; }
    .lfs-done__actions { display: flex; gap: 12px; justify-content: center; margin-top: 28px; }
    .lfs-summary-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; text-align: left; }
    .lfs-summary-item {
        background: #f8fafc; border-radius: 10px; padding: 14px 16px;
        display: flex; gap: 12px; align-items: center;
    }
    .lfs-summary-item__icon  { font-size: 22px; }
    .lfs-summary-item strong { font-size: 13px; font-weight: 600; color: #1e1b4b; display: block; }
    .lfs-summary-item__desc  { font-size: 12px; color: #64748b; }
    .lfs-summary-item__check { margin-left: auto; color: #10b981; font-weight: 700; font-size: 16px; }

    /* ── Wizard nav ─────────────────────────────────────────────────── */
    .lfs-nav { display: flex; justify-content: space-between; align-items: center; margin-top: 4px; padding-top: 4px; }
    </style>
    <?php
}

function fuzzy_page_header( $title, $subtitle = '' ) {
    echo '<div class="lfs-page-header">';
    echo '<h1>' . esc_html( $title ) . '</h1>';
    if ( $subtitle ) echo '<p>' . esc_html( $subtitle ) . '</p>';
    echo '</div>';
}

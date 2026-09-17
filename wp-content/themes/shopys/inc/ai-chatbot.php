<?php
/**
 * AI Shopping Assistant – Anthropic Claude Integration
 * Natural conversation + product cards when relevant
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/* ═══════════════════════════════════════════════════════════════════
   0. TELEGRAM CHATBOT USERS TABLE & AUTH
   ═══════════════════════════════════════════════════════════════════ */

/**
 * Create the chatbot_telegram_users table on theme activation.
 */
add_action( 'after_switch_theme', 'shopys_ai_create_tg_table' );
add_action( 'admin_init', 'shopys_ai_maybe_create_tg_table' );

function shopys_ai_maybe_create_tg_table() {
    if ( get_option( 'shopys_ai_tg_table_version' ) !== '1.0' ) {
        shopys_ai_create_tg_table();
    }
}

function shopys_ai_create_tg_table() {
    global $wpdb;
    $table   = $wpdb->prefix . 'chatbot_telegram_users';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        telegram_id BIGINT UNSIGNED NOT NULL,
        first_name VARCHAR(255) DEFAULT '',
        last_name VARCHAR(255) DEFAULT '',
        username VARCHAR(255) DEFAULT '',
        photo_url TEXT DEFAULT '',
        auth_date INT UNSIGNED DEFAULT 0,
        logged_in_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_active DATETIME DEFAULT CURRENT_TIMESTAMP,
        session_count INT UNSIGNED DEFAULT 1,
        message_count INT UNSIGNED DEFAULT 0,
        total_cost DECIMAL(10,6) DEFAULT 0.000000,
        daily_count INT UNSIGNED DEFAULT 0,
        daily_date DATE DEFAULT NULL,
        is_vip TINYINT(1) DEFAULT 0,
        is_vvip TINYINT(1) DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY tg_id (telegram_id),
        KEY last_active_idx (last_active)
    ) {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    // Migrate older table versions
    $current_version = get_option( 'shopys_ai_tg_table_version', '1.0' );
    if ( version_compare( $current_version, '1.1', '<' ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS total_cost DECIMAL(10,6) DEFAULT 0.000000" );
    }
    if ( version_compare( $current_version, '1.2', '<' ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS daily_count INT UNSIGNED DEFAULT 0" );
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS daily_date DATE DEFAULT NULL" );
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS is_vip TINYINT(1) DEFAULT 0" );
    }
    if ( version_compare( $current_version, '1.3', '<' ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS is_vvip TINYINT(1) DEFAULT 0" );
    }
    update_option( 'shopys_ai_tg_table_version', '1.3' );
}

/**
 * Create the chatbot_guest_users table (Free Chat / no-login visitors).
 */
add_action( 'after_switch_theme', 'shopys_ai_create_guest_table' );
add_action( 'admin_init', 'shopys_ai_maybe_create_guest_table' );

function shopys_ai_maybe_create_guest_table() {
    if ( get_option( 'shopys_ai_guest_table_version' ) !== '1.4' ) {
        shopys_ai_create_guest_table();
    }
}

function shopys_ai_create_guest_table() {
    global $wpdb;
    $table   = $wpdb->prefix . 'chatbot_guest_users';
    $charset = $wpdb->get_charset_collate();

    // Use a direct query (not dbDelta) — dbDelta misparses "IF NOT EXISTS".
    // CREATE TABLE IF NOT EXISTS is natively idempotent and safe to re-run.
    $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        ip VARCHAR(45) NOT NULL,
        name VARCHAR(60) DEFAULT '',
        first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
        last_active DATETIME DEFAULT CURRENT_TIMESTAMP,
        message_count INT UNSIGNED DEFAULT 0,
        daily_count INT UNSIGNED DEFAULT 0,
        daily_date DATE DEFAULT NULL,
        total_cost DECIMAL(10,6) DEFAULT 0.000000,
        PRIMARY KEY (id),
        UNIQUE KEY ip (ip),
        KEY last_active_idx (last_active)
    ) {$charset}" );

    // Guest chat messages (questions guests ask, with the bot's answer)
    $msg_table = $wpdb->prefix . 'chatbot_guest_messages';
    $wpdb->query( "CREATE TABLE IF NOT EXISTS {$msg_table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        ip VARCHAR(45) NOT NULL,
        question TEXT,
        answer MEDIUMTEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY ip_idx (ip),
        KEY created_idx (created_at)
    ) {$charset}" );

    // Member (logged-in website account) chat messages, keyed by user ID
    $mem_table = $wpdb->prefix . 'chatbot_member_messages';
    $wpdb->query( "CREATE TABLE IF NOT EXISTS {$mem_table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        question TEXT,
        answer MEDIUMTEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY user_idx (user_id),
        KEY created_idx (created_at)
    ) {$charset}" );

    // Migrations for existing tables
    $current_version = get_option( 'shopys_ai_guest_table_version', '1.0' );
    if ( version_compare( $current_version, '1.1', '<' ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS total_cost DECIMAL(10,6) DEFAULT 0.000000" );
    }
    if ( version_compare( $current_version, '1.3', '<' ) ) {
        $wpdb->query( "ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS name VARCHAR(60) DEFAULT ''" );
    }

    update_option( 'shopys_ai_guest_table_version', '1.4' );
}

/**
 * Save a guest's chosen display name (by IP).
 */
function shopys_ai_guest_set_name( $name ) {
    $name = trim( (string) $name );
    if ( $name === '' ) return;
    global $wpdb;
    $wpdb->update(
        $wpdb->prefix . 'chatbot_guest_users',
        array( 'name' => mb_substr( $name, 0, 60 ) ),
        array( 'ip' => shopys_ai_get_guest_ip() )
    );
}

/**
 * Log a guest's chat message (question + optional answer) by IP.
 */
function shopys_ai_guest_log_message( $question, $answer = '' ) {
    $question = trim( (string) $question );
    if ( $question === '' ) return;
    global $wpdb;
    $wpdb->insert(
        $wpdb->prefix . 'chatbot_guest_messages',
        array(
            'ip'         => shopys_ai_get_guest_ip(),
            'question'   => $question,
            'answer'     => (string) $answer,
            'created_at' => current_time( 'mysql' ),
        ),
        array( '%s', '%s', '%s', '%s' )
    );
}

/**
 * Log a logged-in member's chat message (question + optional answer) by user ID.
 */
function shopys_ai_member_log_message( $user_id, $question, $answer = '' ) {
    $user_id  = (int) $user_id;
    $question = trim( (string) $question );
    if ( $user_id <= 0 || $question === '' ) return;
    global $wpdb;
    $wpdb->insert(
        $wpdb->prefix . 'chatbot_member_messages',
        array(
            'user_id'    => $user_id,
            'question'   => $question,
            'answer'     => (string) $answer,
            'created_at' => current_time( 'mysql' ),
        ),
        array( '%d', '%s', '%s', '%s' )
    );
}

/**
 * AJAX (admin): cluster guest questions by meaning and return the top N.
 * Uses Claude so different wordings with the same intent are grouped together.
 */
add_action( 'wp_ajax_shopys_ai_analyze_questions', 'shopys_ai_analyze_questions_handler' );
function shopys_ai_analyze_questions_handler() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
    }
    check_ajax_referer( 'shopys_ai_analyze', 'nonce' );

    $top = isset( $_POST['top'] ) ? max( 5, min( 50, (int) $_POST['top'] ) ) : 20;

    global $wpdb;
    $mt = $wpdb->prefix . 'chatbot_guest_messages';
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $mt ) ) !== $mt ) {
        wp_send_json_error( array( 'message' => 'No guest questions recorded yet.' ) );
    }

    // Collapse exact duplicates first (cheap) and keep the most frequent unique questions.
    $rows = $wpdb->get_results(
        "SELECT MIN(question) AS q, COUNT(*) AS cnt
         FROM {$mt}
         WHERE question <> ''
         GROUP BY LOWER(TRIM(question))
         ORDER BY cnt DESC
         LIMIT 600",
        ARRAY_A
    );
    if ( empty( $rows ) ) {
        wp_send_json_error( array( 'message' => 'No guest questions recorded yet.' ) );
    }

    $total_messages = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$mt} WHERE question <> ''" );

    $lines = array();
    foreach ( $rows as $r ) {
        $q = trim( preg_replace( '/\s+/', ' ', $r['q'] ) );
        if ( $q === '' ) continue;
        $lines[] = $r['cnt'] . ' | ' . mb_substr( $q, 0, 200 );
    }
    $list = implode( "\n", $lines );

    $api_key = get_option( 'shopys_ai_api_key', '' );
    if ( empty( $api_key ) ) {
        wp_send_json_error( array( 'message' => 'AI API key is not configured.' ) );
    }

    $system = "You are a data analyst for an online computer & electronics store chatbot. " .
        "You receive a list of customer questions, each prefixed by how many times it was asked (format: COUNT | QUESTION). " .
        "Group questions by SEMANTIC MEANING — different wordings with the same intent belong to the SAME group — and sum their counts. " .
        "Return ONLY a JSON array (no markdown, no prose) of the top {$top} groups by total count. " .
        "Each item: {\"question\":\"clearest canonical phrasing of the group's intent\",\"count\":<integer total>,\"example\":\"one real example variant\"}. " .
        "Order by count descending, at most {$top} items.";

    $messages = array( array( 'role' => 'user', 'content' => "Questions:\n" . $list ) );

    $result = shopys_ai_call_claude( $api_key, $system, $messages, 'claude-haiku-4-5-20251001', 3000 );
    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => 'Analysis failed: ' . $result->get_error_message() ) );
    }

    // Extract JSON array from the response.
    $text = trim( $result['text'] );
    $text = preg_replace( '/```(?:json)?/i', '', $text );
    if ( preg_match( '/\[.*\]/s', $text, $m ) ) {
        $text = $m[0];
    }
    $items = json_decode( $text, true );
    if ( ! is_array( $items ) ) {
        wp_send_json_error( array( 'message' => 'Could not parse the analysis. Please try again.' ) );
    }

    $clean = array();
    foreach ( $items as $it ) {
        if ( empty( $it['question'] ) ) continue;
        $clean[] = array(
            'question' => sanitize_text_field( $it['question'] ),
            'count'    => isset( $it['count'] ) ? (int) $it['count'] : 0,
            'example'  => isset( $it['example'] ) ? sanitize_text_field( $it['example'] ) : '',
        );
    }

    $payload = array(
        'generated_at'   => current_time( 'mysql' ),
        'top'            => $top,
        'total_unique'   => count( $rows ),
        'total_messages' => $total_messages,
        'items'          => $clean,
    );
    update_option( 'shopys_ai_top_questions', $payload, false );

    wp_send_json_success( $payload );
}

/**
 * AJAX: Verify Telegram auth data, log user to DB, set session cookie.
 */
add_action( 'wp_ajax_shopys_ai_tg_auth',        'shopys_ai_tg_auth_handler' );
add_action( 'wp_ajax_nopriv_shopys_ai_tg_auth', 'shopys_ai_tg_auth_handler' );

function shopys_ai_tg_auth_handler() {
    check_ajax_referer( 'shopys_ai_nonce', 'nonce' );

    $raw = isset( $_POST['tg_data'] ) ? json_decode( wp_unslash( $_POST['tg_data'] ), true ) : null;
    if ( empty( $raw ) || empty( $raw['id'] ) || empty( $raw['hash'] ) ) {
        wp_send_json_error( array( 'message' => 'Invalid Telegram data.' ) );
    }

    // Verify hash using bot token
    $bot_token = defined( 'SHOPYS_TG_BOT_TOKEN' ) ? SHOPYS_TG_BOT_TOKEN : '';
    if ( empty( $bot_token ) ) {
        wp_send_json_error( array( 'message' => 'Telegram bot not configured.' ) );
    }

    $hash = $raw['hash'];
    $check = $raw;
    unset( $check['hash'] );
    ksort( $check );
    $check_string = implode( "\n", array_map(
        fn( $k, $v ) => "{$k}={$v}",
        array_keys( $check ),
        $check
    ) );
    $secret        = hash( 'sha256', $bot_token, true );
    $expected_hash = hash_hmac( 'sha256', $check_string, $secret );

    if ( ! hash_equals( $expected_hash, $hash ) ) {
        wp_send_json_error( array( 'message' => 'Telegram verification failed.' ) );
    }

    // Check freshness (max 1 day)
    if ( isset( $raw['auth_date'] ) && ( time() - intval( $raw['auth_date'] ) ) > 86400 ) {
        wp_send_json_error( array( 'message' => 'Authentication expired. Please try again.' ) );
    }

    $tg_id     = intval( $raw['id'] );
    $firstname = sanitize_text_field( $raw['first_name'] ?? '' );
    $lastname  = sanitize_text_field( $raw['last_name'] ?? '' );
    $username  = sanitize_text_field( $raw['username'] ?? '' );
    $photo     = esc_url_raw( $raw['photo_url'] ?? '' );
    $auth_date = intval( $raw['auth_date'] ?? time() );

    // Upsert into DB
    global $wpdb;
    $table = $wpdb->prefix . 'chatbot_telegram_users';

    $exists = $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$table} WHERE telegram_id = %d", $tg_id
    ) );

    if ( $exists ) {
        $wpdb->update( $table, array(
            'first_name'    => $firstname,
            'last_name'     => $lastname,
            'username'      => $username,
            'photo_url'     => $photo,
            'auth_date'     => $auth_date,
            'last_active'   => current_time( 'mysql' ),
            'session_count' => $wpdb->get_var( $wpdb->prepare(
                "SELECT session_count FROM {$table} WHERE telegram_id = %d", $tg_id
            ) ) + 1,
        ), array( 'telegram_id' => $tg_id ), array( '%s','%s','%s','%s','%d','%s','%d' ), array( '%d' ) );
    } else {
        $wpdb->insert( $table, array(
            'telegram_id'   => $tg_id,
            'first_name'    => $firstname,
            'last_name'     => $lastname,
            'username'      => $username,
            'photo_url'     => $photo,
            'auth_date'     => $auth_date,
            'logged_in_at'  => current_time( 'mysql' ),
            'last_active'   => current_time( 'mysql' ),
            'session_count' => 1,
            'message_count' => 0,
        ) );
    }

    // Generate a session token (HMAC of tg_id + secret)
    $session_token = hash_hmac( 'sha256', $tg_id . '|' . $auth_date, $bot_token );

    // Check group membership if required — use stored user meta flag
    $require_group = get_option( 'shopys_ai_require_group_member', '0' ) !== '0';
    $tg_group      = get_option( 'shopys_ai_tg_group', '' );
    $is_member     = true;
    if ( $require_group && ! empty( $tg_group ) ) {
        $wp_user   = get_users( array( 'meta_key' => 'telegram_id', 'meta_value' => $tg_id, 'number' => 1 ) );
        $is_member = ! empty( $wp_user ) && get_user_meta( $wp_user[0]->ID, 'shopys_tg_group_verified', true ) === '1';
    }

    wp_send_json_success( array(
        'telegram_id'     => $tg_id,
        'first_name'      => $firstname,
        'photo_url'       => $photo,
        'session'         => $session_token,
        'is_group_member' => $is_member,
        'tg_group'        => $tg_group,
    ) );
}

/**
 * Verify a chatbot session token.
 */
function shopys_ai_verify_tg_session( $tg_id, $auth_date, $session_token ) {
    $bot_token = defined( 'SHOPYS_TG_BOT_TOKEN' ) ? SHOPYS_TG_BOT_TOKEN : '';
    if ( empty( $bot_token ) ) return false;
    $expected = hash_hmac( 'sha256', $tg_id . '|' . $auth_date, $bot_token );
    return hash_equals( $expected, $session_token );
}

/**
 * Increment message count for a Telegram user.
 */
function shopys_ai_tg_increment_messages( $tg_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'chatbot_telegram_users';
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$table} SET message_count = message_count + 1, last_active = %s WHERE telegram_id = %d",
        current_time( 'mysql' ), $tg_id
    ) );
}

/**
 * Get daily message limit for a Telegram user.
 * Admins/VVIP = unlimited (-1), VIPs = 30, Regular = 10 (or setting).
 */
function shopys_ai_get_daily_limit( $tg_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'chatbot_telegram_users';

    $row = $wpdb->get_row( $wpdb->prepare(
        "SELECT is_vip, is_vvip FROM {$table} WHERE telegram_id = %d", $tg_id
    ) );

    if ( $row && (int) $row->is_vvip ) return -1; // VVIP: unlimited
    if ( $row && (int) $row->is_vip  ) return 30;  // VIP: 30/day

    // Check if WP admin
    $wp_user = get_users( array( 'meta_key' => 'telegram_id', 'meta_value' => $tg_id, 'number' => 1 ) );
    if ( ! empty( $wp_user ) && $wp_user[0]->has_cap( 'manage_options' ) ) return -1;

    return (int) get_option( 'shopys_ai_daily_limit', 10 );
}

/**
 * Check and increment daily message count.
 * Returns array: ['allowed' => bool, 'remaining' => int, 'limit' => int]
 */
function shopys_ai_check_and_increment_daily( $tg_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'chatbot_telegram_users';
    $limit = shopys_ai_get_daily_limit( $tg_id );

    // Unlimited users
    if ( $limit === -1 ) {
        return array( 'allowed' => true, 'remaining' => -1, 'limit' => -1 );
    }

    $today = current_time( 'Y-m-d' );
    $row   = $wpdb->get_row( $wpdb->prepare(
        "SELECT daily_count, daily_date FROM {$table} WHERE telegram_id = %d", $tg_id
    ) );

    // Reset if new day
    if ( ! $row || $row->daily_date !== $today ) {
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET daily_count = 1, daily_date = %s WHERE telegram_id = %d",
            $today, $tg_id
        ) );
        return array( 'allowed' => true, 'remaining' => $limit - 1, 'limit' => $limit );
    }

    $used = (int) $row->daily_count;
    if ( $used >= $limit ) {
        return array( 'allowed' => false, 'remaining' => 0, 'limit' => $limit );
    }

    $wpdb->query( $wpdb->prepare(
        "UPDATE {$table} SET daily_count = daily_count + 1 WHERE telegram_id = %d", $tg_id
    ) );

    return array( 'allowed' => true, 'remaining' => $limit - $used - 1, 'limit' => $limit );
}

/**
 * Guest (no-login / Free Chat) daily limit.
 * Uses the same "Daily message limit" option as logged-in users (default 10).
 */
function shopys_ai_get_guest_limit() {
    return (int) get_option( 'shopys_ai_daily_limit', 10 );
}

/**
 * Resolve the visitor's IP address (honours common proxy/CDN headers).
 */
function shopys_ai_get_guest_ip() {
    $ip = '';
    if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
    } elseif ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
        $parts = explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] );
        $ip = trim( $parts[0] );
    } elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
        $ip = $_SERVER['REMOTE_ADDR'];
    }
    return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
}

/**
 * Current guest usage without incrementing. Same shape as the TG version.
 */
function shopys_ai_get_guest_usage() {
    global $wpdb;
    $limit = shopys_ai_get_guest_limit();
    $table = $wpdb->prefix . 'chatbot_guest_users';
    $ip    = shopys_ai_get_guest_ip();
    $today = current_time( 'Y-m-d' );

    $row  = $wpdb->get_row( $wpdb->prepare(
        "SELECT daily_count, daily_date FROM {$table} WHERE ip = %s", $ip
    ) );
    $used = ( $row && $row->daily_date === $today ) ? (int) $row->daily_count : 0;

    return array( 'used' => $used, 'remaining' => max( 0, $limit - $used ), 'limit' => $limit );
}

/**
 * Check and increment the guest daily message count (persisted per IP).
 * Returns array: ['allowed' => bool, 'remaining' => int, 'limit' => int]
 */
function shopys_ai_check_and_increment_guest_daily() {
    global $wpdb;
    $limit = shopys_ai_get_guest_limit();
    $table = $wpdb->prefix . 'chatbot_guest_users';
    $ip    = shopys_ai_get_guest_ip();
    $today = current_time( 'Y-m-d' );
    $now   = current_time( 'mysql' );

    $row = $wpdb->get_row( $wpdb->prepare(
        "SELECT id, daily_count, daily_date FROM {$table} WHERE ip = %s", $ip
    ) );

    // First time we ever see this guest
    if ( ! $row ) {
        $wpdb->insert( $table, array(
            'ip'            => $ip,
            'first_seen'    => $now,
            'last_active'   => $now,
            'message_count' => 1,
            'daily_count'   => 1,
            'daily_date'    => $today,
        ), array( '%s', '%s', '%s', '%d', '%d', '%s' ) );
        return array( 'allowed' => true, 'remaining' => max( 0, $limit - 1 ), 'limit' => $limit );
    }

    // New day → reset the daily counter
    if ( $row->daily_date !== $today ) {
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET daily_count = 1, daily_date = %s, message_count = message_count + 1, last_active = %s WHERE id = %d",
            $today, $now, $row->id
        ) );
        return array( 'allowed' => true, 'remaining' => max( 0, $limit - 1 ), 'limit' => $limit );
    }

    $used = (int) $row->daily_count;
    if ( $used >= $limit ) {
        return array( 'allowed' => false, 'remaining' => 0, 'limit' => $limit );
    }

    $wpdb->query( $wpdb->prepare(
        "UPDATE {$table} SET daily_count = daily_count + 1, message_count = message_count + 1, last_active = %s WHERE id = %d",
        $now, $row->id
    ) );
    return array( 'allowed' => true, 'remaining' => max( 0, $limit - $used - 1 ), 'limit' => $limit );
}

/**
 * Logged-in WEBSITE ACCOUNT limit = free limit + the same again as a bonus
 * (e.g. 10 free + 10 more = 20/day). Tracked per WP user via user meta.
 */
function shopys_ai_get_user_limit() {
    $base = (int) get_option( 'shopys_ai_daily_limit', 10 );
    return $base + $base; // free + bonus
}

function shopys_ai_check_and_increment_user_daily( $user_id ) {
    $limit = shopys_ai_get_user_limit();
    $today = current_time( 'Y-m-d' );
    $date  = get_user_meta( $user_id, 'shopys_ai_daily_date', true );
    $count = ( $date === $today ) ? (int) get_user_meta( $user_id, 'shopys_ai_daily_count', true ) : 0;

    if ( $count >= $limit ) {
        return array( 'allowed' => false, 'remaining' => 0, 'limit' => $limit );
    }
    $count++;
    update_user_meta( $user_id, 'shopys_ai_daily_count', $count );
    update_user_meta( $user_id, 'shopys_ai_daily_date', $today );
    // Lifetime tracking for the dashboard "Chatbot Users" list
    update_user_meta( $user_id, 'shopys_ai_total_messages', (int) get_user_meta( $user_id, 'shopys_ai_total_messages', true ) + 1 );
    update_user_meta( $user_id, 'shopys_ai_last_active', current_time( 'mysql' ) );
    return array( 'allowed' => true, 'remaining' => max( 0, $limit - $count ), 'limit' => $limit );
}

function shopys_ai_get_user_usage( $user_id ) {
    $limit = shopys_ai_get_user_limit();
    $today = current_time( 'Y-m-d' );
    $date  = get_user_meta( $user_id, 'shopys_ai_daily_date', true );
    $count = ( $date === $today ) ? (int) get_user_meta( $user_id, 'shopys_ai_daily_count', true ) : 0;
    return array( 'used' => $count, 'remaining' => max( 0, $limit - $count ), 'limit' => $limit );
}

/**
 * Human-readable "limit resets at" label (midnight tonight, site timezone).
 */
function shopys_ai_limit_reset_label() {
    $tz       = get_option( 'timezone_string' ) ?: 'UTC';
    $reset_ts = strtotime( 'tomorrow midnight', current_time( 'timestamp' ) );
    $reset_dt = new DateTime( '@' . $reset_ts );
    $reset_dt->setTimezone( new DateTimeZone( $tz ) );
    return $reset_dt->format( 'D, d M Y \a\t h:i A' );
}

/**
 * Get model for user — all tiers use Haiku. Tiers differ only in daily limit.
 */
function shopys_ai_get_user_model( $tg_id ) {
    return 'claude-haiku-4-5-20251001';
}

/**
 * Auto-inject chatbot session into localStorage when user is WP-logged-in via Telegram.
 * This bridges the header Telegram login → chatbot session so no second login is needed.
 *
 * DISABLED: Telegram login was removed — the chatbot now uses the website account.
 */
// add_action( 'wp_footer', 'shopys_ai_inject_tg_session', 5 );
function shopys_ai_inject_tg_session() {
    if ( ! is_user_logged_in() ) return;

    $bot_token = defined( 'SHOPYS_TG_BOT_TOKEN' ) ? SHOPYS_TG_BOT_TOKEN : '';
    if ( empty( $bot_token ) ) return;

    $user_id   = get_current_user_id();
    $tg_id     = get_user_meta( $user_id, 'telegram_id', true );
    if ( empty( $tg_id ) ) return;

    $user       = wp_get_current_user();
    $auth_date  = time();
    $session    = hash_hmac( 'sha256', $tg_id . '|' . $auth_date, $bot_token );
    $photo      = get_user_meta( $user_id, 'telegram_photo', true );
    $first_name = $user->first_name ?: $user->display_name;

    $session_data = array(
        'telegram_id' => intval( $tg_id ),
        'auth_date'   => $auth_date,
        'session'     => $session,
        'first_name'  => $first_name,
        'photo_url'   => $photo ?: '',
    );
    ?>
    <script>
    (function() {
        var key = 'sai_tg_session';
        var existing = localStorage.getItem(key);
        // Only inject if no session already saved
        if (!existing) {
            localStorage.setItem(key, JSON.stringify(<?php echo wp_json_encode( $session_data ); ?>));
            // Reload once so chatbot picks up the session
            if (!sessionStorage.getItem('sai_session_injected')) {
                sessionStorage.setItem('sai_session_injected', '1');
                location.reload();
            }
        }
    })();
    </script>
    <?php
}

/**
 * Add API cost to a Telegram user's total.
 */
function shopys_ai_tg_add_cost( $tg_id, $cost ) {
    if ( ! $tg_id || $cost <= 0 ) return;
    global $wpdb;
    $table = $wpdb->prefix . 'chatbot_telegram_users';
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$table} SET total_cost = total_cost + %f WHERE telegram_id = %d",
        $cost, $tg_id
    ) );
}

/**
 * Add API cost to the current Free Chat guest's total (keyed by request IP).
 */
function shopys_ai_guest_add_cost( $cost ) {
    if ( $cost <= 0 ) return;
    global $wpdb;
    $table = $wpdb->prefix . 'chatbot_guest_users';
    $wpdb->query( $wpdb->prepare(
        "UPDATE {$table} SET total_cost = total_cost + %f WHERE ip = %s",
        $cost, shopys_ai_get_guest_ip()
    ) );
}

/**
 * Record API cost for whoever is chatting — Telegram user or Free Chat guest.
 * Re-derives identity from the request so it works regardless of caller scope.
 */
function shopys_ai_add_message_cost( $tg_id, $result ) {
    if ( ! is_array( $result ) ) return;
    $cost = shopys_ai_calculate_cost( $result['model'], $result['input_tokens'], $result['output_tokens'] );
    if ( ! empty( $tg_id ) ) {
        shopys_ai_tg_add_cost( $tg_id, $cost );
    } elseif ( get_option( 'shopys_ai_free_chat', '1' ) !== '0' ) {
        shopys_ai_guest_add_cost( $cost );
    }
}

/**
 * Calculate cost from Claude API usage tokens.
 * Pricing per 1M tokens (as of 2025):
 *   Haiku:  input $1.00,  output $5.00
 *   Sonnet: input $3.00,  output $15.00
 *   Opus:   input $15.00, output $75.00
 */
function shopys_ai_calculate_cost( $model, $input_tokens, $output_tokens ) {
    $pricing = array(
        'claude-haiku-4-5-20251001' => array( 'in' => 1.00,  'out' => 5.00 ),
        'claude-sonnet-4-6'         => array( 'in' => 3.00,  'out' => 15.00 ),
        'claude-opus-4-6'           => array( 'in' => 15.00, 'out' => 75.00 ),
    );
    $rate = isset( $pricing[ $model ] ) ? $pricing[ $model ] : $pricing['claude-opus-4-6'];
    return ( $input_tokens * $rate['in'] / 1000000 ) + ( $output_tokens * $rate['out'] / 1000000 );
}

/* ═══════════════════════════════════════════════════════════════════
   1. ADMIN SETTINGS PAGE
   ═══════════════════════════════════════════════════════════════════ */

add_action( 'admin_menu', 'shopys_ai_admin_menu' );
function shopys_ai_admin_menu() {
    add_options_page(
        __( 'AI Chatbot Settings', 'shopys' ),
        __( 'AI Chatbot', 'shopys' ),
        'manage_options',
        'shopys-ai-chatbot',
        'shopys_ai_settings_page'
    );
}

add_action( 'admin_init', 'shopys_ai_register_settings' );
function shopys_ai_register_settings() {
    register_setting( 'shopys_ai_settings', 'shopys_ai_enabled',     'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_api_key',     'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_bot_name',    'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_welcome_msg', 'sanitize_textarea_field' );

    // Feature toggles
    register_setting( 'shopys_ai_settings', 'shopys_ai_product_only',      'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_image_search',      'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_pdf_reading',       'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_link_comparison',   'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_attachments',       'sanitize_text_field' );

    // Telegram login requirement
    register_setting( 'shopys_ai_settings', 'shopys_ai_require_tg_login',  'sanitize_text_field' );

    // Header login button visibility
    register_setting( 'shopys_ai_settings', 'shopys_ai_show_header_login', 'sanitize_text_field' );

    // Free chat (no login required)
    register_setting( 'shopys_ai_settings', 'shopys_ai_free_chat', 'sanitize_text_field' );

    // Telegram group membership requirement
    register_setting( 'shopys_ai_settings', 'shopys_ai_require_group_member', 'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_tg_group', 'sanitize_text_field' );

    // Daily message limit
    register_setting( 'shopys_ai_settings', 'shopys_ai_daily_limit', 'absint' );

    // Free-form store knowledge (return policy, shipping, FAQs, etc.) injected into system prompt.
    register_setting( 'shopys_ai_settings', 'shopys_ai_store_knowledge', 'sanitize_textarea_field' );

    // Shop contact shown in the chat welcome card and given to the AI.
    register_setting( 'shopys_ai_settings', 'shopys_ai_contact_phone',   'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_contact_address', 'sanitize_text_field' );
    register_setting( 'shopys_ai_settings', 'shopys_ai_contact_maps',    'esc_url_raw' );
}

/**
 * Shop contact details — single source for the chat widget and the system prompt.
 * An empty saved value hides that line, so defaults only apply before first save.
 */
function shopys_ai_contact() {
    $default_address = trim( get_option( 'woocommerce_store_address', '' ) . ' ' . get_option( 'woocommerce_store_city', '' ) );
    return array(
        'phone'   => (string) get_option( 'shopys_ai_contact_phone', '+855 92 77 55 49 | +855 98 86 86 89' ),
        'address' => (string) get_option( 'shopys_ai_contact_address', $default_address ?: 'Street 271, Front of Psa Hengly' ),
        'maps'    => (string) get_option( 'shopys_ai_contact_maps', 'https://maps.app.goo.gl/yi2XxfuSaB5YwQTn6' ),
    );
}

// Flush cached catalog & website map whenever the chatbot settings, products,
// or pages change so the assistant always works from current data.
add_action( 'update_option_shopys_ai_store_knowledge', 'shopys_ai_flush_caches' );
add_action( 'save_post_product',                       'shopys_ai_flush_caches' );
add_action( 'save_post_page',                          'shopys_ai_flush_caches' );
add_action( 'save_post_post',                          'shopys_ai_flush_caches' );
function shopys_ai_flush_caches() {
    delete_transient( 'shopys_ai_catalog_v4' );
    delete_transient( 'shopys_ai_website_map_v5' );
    delete_transient( 'shopys_ai_site_counts_v1' );
}

/**
 * Check if a Telegram user is a member of the configured group.
 * Requires the bot to be in the group.
 */
function shopys_ai_check_tg_group_member( $tg_id ) {
    $bot_token = defined( 'SHOPYS_TG_BOT_TOKEN' ) ? SHOPYS_TG_BOT_TOKEN : '';
    $group     = get_option( 'shopys_ai_tg_group', '' );

    if ( empty( $bot_token ) || empty( $group ) ) return true; // not configured = allow

    $response = wp_remote_post(
        "https://api.telegram.org/bot{$bot_token}/getChatMember",
        array(
            'timeout' => 10,
            'body'    => array(
                'chat_id' => $group,
                'user_id' => $tg_id,
            ),
        )
    );

    if ( is_wp_error( $response ) ) return false;

    $data   = json_decode( wp_remote_retrieve_body( $response ), true );
    $status = $data['result']['status'] ?? '';

    return in_array( $status, array( 'creator', 'administrator', 'member', 'restricted' ), true );
}

function shopys_ai_settings_page() {
    $enabled     = get_option( 'shopys_ai_enabled', '1' );
    $api_key     = get_option( 'shopys_ai_api_key', '' );
    $bot_name    = get_option( 'shopys_ai_bot_name', 'Shopping Assistant' );
    $welcome_msg = get_option( 'shopys_ai_welcome_msg', "Hi! I'm your shopping assistant.\nAsk me anything — I can recommend products based on your needs!" );

    // Feature toggles (default ON)
    $product_only    = get_option( 'shopys_ai_product_only', '1' );
    $image_search    = get_option( 'shopys_ai_image_search', '1' );
    $pdf_reading     = get_option( 'shopys_ai_pdf_reading', '1' );
    $link_comparison = get_option( 'shopys_ai_link_comparison', '1' );
    $attachments_on  = get_option( 'shopys_ai_attachments', '1' );
    $require_tg      = get_option( 'shopys_ai_require_tg_login', '1' );
    $show_header_login = get_option( 'shopys_ai_show_header_login', '1' );
    $free_chat         = get_option( 'shopys_ai_free_chat', '1' );
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'AI Chatbot Settings', 'shopys' ); ?></h1>
        <p style="font-size:14px;color:#555;">
            Powered by <strong>Anthropic Claude</strong> — get your API key at
            <a href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener">Anthropic Console</a>.
        </p>
        <?php if ( empty( $api_key ) ) : ?>
        <div class="notice notice-warning"><p>⚠️ No API key set. Please enter your Claude API key below and save.</p></div>
        <?php endif; ?>
        <form method="post" action="options.php">
            <?php settings_fields( 'shopys_ai_settings' ); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="shopys_ai_enabled"><?php esc_html_e( 'Enable Chatbot', 'shopys' ); ?></label></th>
                    <td>
                        <select name="shopys_ai_enabled" id="shopys_ai_enabled">
                            <option value="1" <?php selected( $enabled, '1' ); ?>><?php esc_html_e( 'Enabled', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $enabled, '0' ); ?>><?php esc_html_e( 'Disabled', 'shopys' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="shopys_ai_api_key"><?php esc_html_e( 'Claude API Key', 'shopys' ); ?></label></th>
                    <td>
                        <input type="password" name="shopys_ai_api_key" id="shopys_ai_api_key"
                               value="<?php echo esc_attr( $api_key ); ?>"
                               class="regular-text" autocomplete="off" />
                        <p class="description">
                            Your Anthropic Claude API key from
                            <a href="https://console.anthropic.com/settings/keys" target="_blank">console.anthropic.com</a>.
                            Starts with <code>sk-ant-</code>.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="shopys_ai_bot_name"><?php esc_html_e( 'Bot Name', 'shopys' ); ?></label></th>
                    <td>
                        <input type="text" name="shopys_ai_bot_name" id="shopys_ai_bot_name"
                               value="<?php echo esc_attr( $bot_name ); ?>" class="regular-text" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="shopys_ai_welcome_msg"><?php esc_html_e( 'Welcome Message', 'shopys' ); ?></label></th>
                    <td>
                        <textarea name="shopys_ai_welcome_msg" id="shopys_ai_welcome_msg"
                                  rows="3" class="large-text"><?php echo esc_textarea( $welcome_msg ); ?></textarea>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="shopys_ai_store_knowledge"><?php esc_html_e( 'Store Knowledge Base', 'shopys' ); ?></label></th>
                    <td>
                        <?php $store_knowledge = get_option( 'shopys_ai_store_knowledge', '' ); ?>
                        <textarea name="shopys_ai_store_knowledge" id="shopys_ai_store_knowledge"
                                  rows="12" class="large-text" placeholder="Return policy: 30 days, original packaging required.&#10;Shipping: Free above $50, otherwise $5.&#10;Warranty: 1-year manufacturer warranty.&#10;Business hours: Mon-Fri 9am-6pm, Sat 10am-4pm.&#10;Contact: support@example.com / +855 12 345 678&#10;FAQ: ..."><?php echo esc_textarea( $store_knowledge ); ?></textarea>
                        <p class="description">
                            Custom info the chatbot should know about your store — return policy, shipping, warranty, business hours, contact info, FAQs, brand story, anything customers ask about.
                            Plain text. The chatbot reads this on every reply, so keep it focused (under ~2000 words for best performance).
                        </p>
                    </td>
                </tr>
            </table>

            <h2 style="margin-top:30px;"><?php esc_html_e( 'Shop Contact', 'shopys' ); ?></h2>
            <p style="font-size:13px;color:#666;">Shown in the chat welcome card, and used by the AI when customers ask for your phone number or location. Leave a field empty to hide it.</p>
            <?php $contact = shopys_ai_contact(); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="shopys_ai_contact_phone"><?php esc_html_e( 'Phone Number', 'shopys' ); ?></label></th>
                    <td>
                        <input type="text" name="shopys_ai_contact_phone" id="shopys_ai_contact_phone"
                               value="<?php echo esc_attr( $contact['phone'] ); ?>" class="regular-text"
                               placeholder="+855 92 77 55 49 | +855 98 86 86 89" />
                        <p class="description">Separate multiple numbers with <code>|</code>.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="shopys_ai_contact_address"><?php esc_html_e( 'Address', 'shopys' ); ?></label></th>
                    <td>
                        <input type="text" name="shopys_ai_contact_address" id="shopys_ai_contact_address"
                               value="<?php echo esc_attr( $contact['address'] ); ?>" class="large-text" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="shopys_ai_contact_maps"><?php esc_html_e( 'Google Maps Link', 'shopys' ); ?></label></th>
                    <td>
                        <input type="url" name="shopys_ai_contact_maps" id="shopys_ai_contact_maps"
                               value="<?php echo esc_attr( $contact['maps'] ); ?>" class="large-text"
                               placeholder="https://maps.app.goo.gl/..." />
                    </td>
                </tr>
            </table>

            <h2 style="margin-top:30px;"><?php esc_html_e( 'Feature Toggles', 'shopys' ); ?></h2>
            <p style="font-size:13px;color:#666;">Enable or disable specific chatbot capabilities.</p>
            <table class="form-table">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Free Chat', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_free_chat" id="shopys_ai_free_chat">
                            <option value="1" <?php selected( $free_chat, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $free_chat, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">When On, anyone can chat without logging in. The chatbot is open to all website visitors. When Off, Telegram login settings below apply.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Require Telegram Login', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_require_tg_login" id="shopys_ai_require_tg_login">
                            <option value="1" <?php selected( $require_tg, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $require_tg, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Users must login with Telegram before chatting. Ignored when Free Chat is On.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Require Group Membership', 'shopys' ); ?></th>
                    <td>
                        <?php $require_group = get_option( 'shopys_ai_require_group_member', '0' ); ?>
                        <select name="shopys_ai_require_group_member" id="shopys_ai_require_group_member">
                            <option value="1" <?php selected( $require_group, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $require_group, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">When On, users must be a member of your Telegram group to chat. Requires Telegram Login to be On.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Daily Message Limit', 'shopys' ); ?></th>
                    <td>
                        <?php $daily_limit = get_option( 'shopys_ai_daily_limit', 10 ); ?>
                        <input type="number" name="shopys_ai_daily_limit" id="shopys_ai_daily_limit"
                               value="<?php echo esc_attr( $daily_limit ); ?>" min="1" max="999" style="width:80px;" />
                        <p class="description">Max messages per user per day. All tiers use Haiku model. Regular = this limit. VIP (is_vip=1) = 30/day. VVIP (is_vvip=1) = unlimited. Admins = unlimited.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Telegram Group Username', 'shopys' ); ?></th>
                    <td>
                        <?php $tg_group = get_option( 'shopys_ai_tg_group', '@VSComputer520' ); ?>
                        <input type="text" name="shopys_ai_tg_group" id="shopys_ai_tg_group"
                               value="<?php echo esc_attr( $tg_group ); ?>" class="regular-text" placeholder="@YourGroup" />
                        <p class="description">
                            Your Telegram group username (e.g. <code>@VSComputer520</code>).
                            <strong>The bot must be added to the group</strong> for membership checks to work.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Show Header Login Button', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_show_header_login" id="shopys_ai_show_header_login">
                            <option value="1" <?php selected( $show_header_login, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $show_header_login, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Show the Telegram Login / User button in the top-right corner of the header.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Product-Only Mode', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_product_only" id="shopys_ai_product_only">
                            <option value="1" <?php selected( $product_only, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $product_only, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Restrict the chatbot to only answer product/store-related questions. Off-topic questions will be politely declined.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Image Product Search', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_image_search" id="shopys_ai_image_search">
                            <option value="1" <?php selected( $image_search, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $image_search, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Allow users to upload product images to find matching items in the catalog.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'PDF Reading', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_pdf_reading" id="shopys_ai_pdf_reading">
                            <option value="1" <?php selected( $pdf_reading, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $pdf_reading, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Allow users to upload PDF files for reading and summarization.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Outside Link Comparison', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_link_comparison" id="shopys_ai_link_comparison">
                            <option value="1" <?php selected( $link_comparison, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $link_comparison, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Allow users to paste product links from other websites to compare with your catalog.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'File Attachments', 'shopys' ); ?></th>
                    <td>
                        <select name="shopys_ai_attachments" id="shopys_ai_attachments">
                            <option value="1" <?php selected( $attachments_on, '1' ); ?>><?php esc_html_e( 'On', 'shopys' ); ?></option>
                            <option value="0" <?php selected( $attachments_on, '0' ); ?>><?php esc_html_e( 'Off', 'shopys' ); ?></option>
                        </select>
                        <p class="description">Allow users to attach images and files to chat messages.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>

        <?php
        // ── Telegram Chatbot Users Table with Pagination ──
        global $wpdb;
        $tg_table   = $wpdb->prefix . 'chatbot_telegram_users';
        $per_page   = 20;
        $current_pg = isset( $_GET['tg_pg'] ) ? max( 1, intval( $_GET['tg_pg'] ) ) : 1;
        $offset     = ( $current_pg - 1 ) * $per_page;
        $total      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tg_table}" );
        $total_pages = ceil( $total / $per_page );
        $tg_users   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$tg_table} ORDER BY last_active DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
        if ( $tg_users ) :
        ?>
        <h2 style="margin-top:40px;">Telegram Chatbot Users</h2>
        <p style="font-size:13px;color:#666;">All users who logged in via Telegram to use the chatbot. Showing <?php echo $total; ?> total users.</p>
        <table class="widefat striped" style="width:100%;">
            <thead>
                <tr>
                    <th>Telegram ID</th>
                    <th>Name</th>
                    <th>Username</th>
                    <th>Photo</th>
                    <th>First Login</th>
                    <th>Last Active</th>
                    <th>Sessions</th>
                    <th>Messages</th>
                    <th>API Cost</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $tg_users as $tu ) : ?>
                <tr>
                    <td><code><?php echo esc_html( $tu['telegram_id'] ); ?></code></td>
                    <td><?php echo esc_html( trim( $tu['first_name'] . ' ' . $tu['last_name'] ) ); ?></td>
                    <td><?php echo $tu['username'] ? '<a href="https://t.me/' . esc_attr( $tu['username'] ) . '" target="_blank">@' . esc_html( $tu['username'] ) . '</a>' : '—'; ?></td>
                    <td><?php echo $tu['photo_url'] ? '<img src="' . esc_url( $tu['photo_url'] ) . '" width="28" height="28" style="border-radius:50%;" />' : '—'; ?></td>
                    <td><?php echo esc_html( $tu['logged_in_at'] ); ?></td>
                    <td><?php echo esc_html( $tu['last_active'] ); ?></td>
                    <td><?php echo intval( $tu['session_count'] ); ?></td>
                    <td><?php echo intval( $tu['message_count'] ); ?></td>
                    <td><strong>$<?php echo number_format( floatval( $tu['total_cost'] ?? 0 ), 4 ); ?></strong></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ( $total_pages > 1 ) : ?>
        <div class="tablenav" style="margin-top:12px;">
            <div class="tablenav-pages">
                <span class="displaying-num"><?php echo $total; ?> items</span>
                <span class="pagination-links">
                    <?php if ( $current_pg > 1 ) : ?>
                        <a class="first-page button" href="<?php echo esc_url( add_query_arg( 'tg_pg', 1 ) ); ?>">&laquo;</a>
                        <a class="prev-page button" href="<?php echo esc_url( add_query_arg( 'tg_pg', $current_pg - 1 ) ); ?>">&lsaquo;</a>
                    <?php else : ?>
                        <span class="tablenav-pages-navspan button disabled">&laquo;</span>
                        <span class="tablenav-pages-navspan button disabled">&lsaquo;</span>
                    <?php endif; ?>
                    <span class="paging-input">
                        <strong><?php echo $current_pg; ?></strong> of <strong><?php echo $total_pages; ?></strong>
                    </span>
                    <?php if ( $current_pg < $total_pages ) : ?>
                        <a class="next-page button" href="<?php echo esc_url( add_query_arg( 'tg_pg', $current_pg + 1 ) ); ?>">&rsaquo;</a>
                        <a class="last-page button" href="<?php echo esc_url( add_query_arg( 'tg_pg', $total_pages ) ); ?>">&raquo;</a>
                    <?php else : ?>
                        <span class="tablenav-pages-navspan button disabled">&rsaquo;</span>
                        <span class="tablenav-pages-navspan button disabled">&raquo;</span>
                    <?php endif; ?>
                </span>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

/* ═══════════════════════════════════════════════════════════════════
   2. PRODUCT CATALOG BUILDER  (cached 10 min)
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_get_catalog() {
    $cached = get_transient( 'shopys_ai_catalog_v4' );
    if ( false !== $cached ) return $cached;

    if ( ! class_exists( 'WooCommerce' ) ) return array();

    $currency = get_woocommerce_currency_symbol();

    // Pull every published product (capped at 1000 to keep prompt token cost sane).
    $products = wc_get_products( array(
        'status'  => 'publish',
        'limit'   => 1000,
        'orderby' => 'date',
        'order'   => 'DESC',
    ) );

    // Adaptive description budget — shrinks as catalog grows so we don't blow context.
    $count = count( $products );
    if ( $count <= 100 )      $desc_max = 800;
    elseif ( $count <= 300 )  $desc_max = 500;
    elseif ( $count <= 700 )  $desc_max = 300;
    else                      $desc_max = 200;

    $catalog = array();
    foreach ( $products as $product ) {
        $pid        = $product->get_id();
        $categories = wp_get_post_terms( $pid, 'product_cat', array( 'fields' => 'names' ) );
        $tags       = wp_get_post_terms( $pid, 'product_tag', array( 'fields' => 'names' ) );

        $attrs = array();
        foreach ( $product->get_attributes() as $attr ) {
            $label = wc_attribute_label( $attr->get_name() );
            if ( $attr->is_taxonomy() ) {
                $terms = wp_get_post_terms( $pid, $attr->get_name(), array( 'fields' => 'names' ) );
                if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
                    $attrs[ $label ] = implode( ', ', $terms );
                }
            } else {
                $attrs[ $label ] = implode( ', ', $attr->get_options() );
            }
        }

        $short_desc = trim( wp_strip_all_tags( $product->get_short_description() ) );
        $long_desc  = trim( wp_strip_all_tags( $product->get_description() ) );
        $desc_combined = $short_desc;
        if ( ! empty( $long_desc ) && $long_desc !== $short_desc ) {
            $desc_combined = $short_desc !== '' ? $short_desc . ' | ' . $long_desc : $long_desc;
        }
        $desc_combined = preg_replace( '/\s+/', ' ', $desc_combined );
        $desc = mb_substr( $desc_combined, 0, $desc_max );

        $rating       = (float) $product->get_average_rating();
        $review_count = (int)   $product->get_review_count();

        $catalog[] = array(
            'id'           => $pid,
            'name'         => $product->get_name(),
            'url'          => get_permalink( $pid ),
            'price'        => $currency . $product->get_price(),
            'sale'         => $product->get_sale_price() ? $currency . $product->get_sale_price() : '',
            'on_sale'      => $product->is_on_sale(),
            'featured'     => $product->is_featured(),
            'categories'   => ! is_wp_error( $categories ) ? $categories : array(),
            'tags'         => ! is_wp_error( $tags ) ? $tags : array(),
            'description'  => $desc,
            'sku'          => $product->get_sku(),
            'stock'        => $product->get_stock_status(),
            'attributes'   => $attrs,
            'rating'       => $rating > 0 ? round( $rating, 1 ) : null,
            'review_count' => $review_count,
            'type'         => $product->get_type(),
        );
    }

    set_transient( 'shopys_ai_catalog_v4', $catalog, 10 * MINUTE_IN_SECONDS );
    return $catalog;
}

/**
 * Filter the catalog to the products most relevant to the current user message.
 * Keeps prompt size bounded so we stay under Anthropic's per-minute rate limit.
 * Pads with newest products if relevance matches are scarce.
 */
function shopys_ai_filter_relevant_products( $catalog, $message, $limit = 100 ) {
    if ( empty( $catalog ) ) return array();
    if ( count( $catalog ) <= $limit ) return $catalog;

    $msg = strtolower( trim( (string) $message ) );
    if ( $msg === '' ) return array_slice( $catalog, 0, $limit );

    preg_match_all( '/[a-z0-9]+/', $msg, $m );
    $stopwords = array(
        'the','and','for','with','have','has','what','which','where','when','how','why',
        'this','that','they','can','you','your','our','from','will','are','been','about',
        'more','most','some','any','all','one','two','tell','show','give','want','need','find',
        'product','products','item','items','please','hello','hi','there','here','yes','no',
        'do','does','did','was','were','should','would','could','may','might','will',
    );
    $tokens = array();
    foreach ( $m[0] as $t ) {
        if ( mb_strlen( $t ) >= 3 && ! in_array( $t, $stopwords, true ) ) $tokens[ $t ] = true;
    }
    $tokens = array_keys( $tokens );
    if ( empty( $tokens ) ) return array_slice( $catalog, 0, $limit );

    $scored = array();
    foreach ( $catalog as $i => $p ) {
        $name_lower = strtolower( $p['name'] );
        $cats_str   = strtolower( implode( ' ', $p['categories'] ?? array() ) );
        $tags_str   = strtolower( implode( ' ', $p['tags'] ?? array() ) );
        $sku_str    = strtolower( $p['sku'] ?? '' );
        $attr_str   = '';
        if ( ! empty( $p['attributes'] ) ) {
            foreach ( $p['attributes'] as $k => $v ) {
                $attr_str .= strtolower( $k . ' ' . $v . ' ' );
            }
        }

        $score = 0;
        foreach ( $tokens as $t ) {
            if ( strpos( $name_lower, $t ) !== false ) $score += 5;
            if ( strpos( $cats_str, $t )   !== false ) $score += 3;
            if ( strpos( $tags_str, $t )   !== false ) $score += 3;
            if ( strpos( $sku_str, $t )    !== false ) $score += 4;
            if ( strpos( $attr_str, $t )   !== false ) $score += 2;
        }
        if ( $score > 0 ) $scored[ $i ] = $score;
    }

    arsort( $scored );
    $top_idx = array_keys( array_slice( $scored, 0, $limit, true ) );

    // If matches don't fill the limit, pad with newest (catalog is already date DESC)
    if ( count( $top_idx ) < $limit ) {
        $top_set = array_flip( $top_idx );
        foreach ( $catalog as $i => $p ) {
            if ( count( $top_idx ) >= $limit ) break;
            if ( ! isset( $top_set[ $i ] ) ) {
                $top_idx[]      = $i;
                $top_set[ $i ]  = true;
            }
        }
    }

    $result = array();
    foreach ( $top_idx as $i ) {
        if ( isset( $catalog[ $i ] ) ) $result[] = $catalog[ $i ];
    }
    return $result;
}

/* ═══════════════════════════════════════════════════════════════════
   2.4 SITE COUNTS — total numbers (independent of catalog cap)
   ═══════════════════════════════════════════════════════════════════ */

/**
 * Real, authoritative counts straight from the DB. Uses wp_count_posts()
 * and term counts so they reflect ALL items, not just what's in the catalog cache.
 */
function shopys_ai_get_site_counts() {
    $cached = get_transient( 'shopys_ai_site_counts_v1' );
    if ( false !== $cached ) return $cached;

    $counts = array(
        'products_total'        => 0,
        'products_in_stock'     => 0,
        'products_out_of_stock' => 0,
        'products_on_sale'      => 0,
        'products_featured'     => 0,
        'pages_total'           => 0,
        'product_cats'          => 0,
        'product_tags'          => 0,
    );

    // Pages
    $page_counts = wp_count_posts( 'page' );
    $counts['pages_total'] = isset( $page_counts->publish ) ? (int) $page_counts->publish : 0;

    // WooCommerce-specific counts
    if ( class_exists( 'WooCommerce' ) ) {
        $product_counts = wp_count_posts( 'product' );
        $counts['products_total'] = isset( $product_counts->publish ) ? (int) $product_counts->publish : 0;

        global $wpdb;
        // In-stock / out-of-stock via meta query
        $counts['products_in_stock'] = (int) $wpdb->get_var( "
            SELECT COUNT(p.ID) FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            WHERE p.post_type = 'product' AND p.post_status = 'publish'
              AND pm.meta_key = '_stock_status' AND pm.meta_value = 'instock'
        " );
        $counts['products_out_of_stock'] = max( 0, $counts['products_total'] - $counts['products_in_stock'] );

        // Featured products
        $featured_ids = wc_get_featured_product_ids();
        $counts['products_featured'] = is_array( $featured_ids ) ? count( $featured_ids ) : 0;

        // On-sale products
        $sale_ids = wc_get_product_ids_on_sale();
        $counts['products_on_sale'] = is_array( $sale_ids ) ? count( $sale_ids ) : 0;

        // Product categories / tags
        $counts['product_cats'] = (int) wp_count_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
        $counts['product_tags'] = (int) wp_count_terms( array( 'taxonomy' => 'product_tag', 'hide_empty' => false ) );
    }

    set_transient( 'shopys_ai_site_counts_v1', $counts, 10 * MINUTE_IN_SECONDS );
    return $counts;
}

/* ═══════════════════════════════════════════════════════════════════
   2.5 WEBSITE MAP BUILDER (all pages, posts, categories)
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_get_website_map() {
    $cached = get_transient( 'shopys_ai_website_map_v5' );
    if ( false !== $cached ) return $cached;

    $map = array(
        'pages'              => array(),
        'archives'           => array(),
        'menus'              => array(),
        'product_categories' => array(),
        'product_tags'       => array(),
        'custom_post_types'  => array(),
    );

    // Get all pages with a content excerpt so the bot can answer questions
    // about About Us, Contact, Shipping, Policy, FAQ, etc. without browsing.
    $pages = get_pages( array( 'number' => 200 ) );
    foreach ( $pages as $page ) {
        $raw_content = $page->post_content;
        // Strip shortcodes, blocks, HTML — leave only readable text.
        $raw_content = strip_shortcodes( $raw_content );
        $raw_content = wp_strip_all_tags( $raw_content );
        $raw_content = preg_replace( '/\s+/', ' ', $raw_content );
        $raw_content = trim( $raw_content );
        $excerpt     = mb_substr( $raw_content, 0, 600 );

        $map['pages'][] = array(
            'id'      => $page->ID,
            'title'   => $page->post_title,
            'url'     => get_page_link( $page->ID ),
            'slug'    => $page->post_name,
            'excerpt' => $excerpt,
        );
    }

    // Get all product categories (WooCommerce) with parent + descendant-aware counts
    if ( class_exists( 'WooCommerce' ) ) {
        $product_cats = get_terms( array(
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'number'     => 200,
        ) );
        if ( ! is_wp_error( $product_cats ) ) {
            // Build id → term lookup for parent name resolution and descendant traversal
            $by_id = array();
            foreach ( $product_cats as $pc ) $by_id[ $pc->term_id ] = $pc;

            // Compute descendant-inclusive count: own count + sum of all children counts (recursive)
            $deep_count = function ( $term_id ) use ( &$deep_count, $by_id ) {
                if ( ! isset( $by_id[ $term_id ] ) ) return 0;
                $sum = (int) $by_id[ $term_id ]->count;
                foreach ( $by_id as $t ) {
                    if ( (int) $t->parent === (int) $term_id ) {
                        $sum += $deep_count( $t->term_id );
                    }
                }
                return $sum;
            };

            foreach ( $product_cats as $pcat ) {
                $parent_name = '';
                if ( $pcat->parent && isset( $by_id[ $pcat->parent ] ) ) {
                    $parent_name = $by_id[ $pcat->parent ]->name;
                }
                $total_with_subs = $deep_count( $pcat->term_id );

                $map['product_categories'][] = array(
                    'id'              => $pcat->term_id,
                    'name'            => $pcat->name,
                    'url'             => get_term_link( $pcat->term_id, 'product_cat' ),
                    'slug'            => $pcat->slug,
                    'count'           => (int) $pcat->count,
                    'count_with_subs' => $total_with_subs,
                    'parent_id'       => (int) $pcat->parent,
                    'parent_name'     => $parent_name,
                    'description'     => wp_strip_all_tags( $pcat->description ),
                );
            }
        }
    }

    // Get all registered menus and their items
    $menus = wp_get_nav_menus();
    foreach ( $menus as $menu ) {
        $menu_items = wp_get_nav_menu_items( $menu->term_id );
        if ( $menu_items ) {
            $items_list = array();
            foreach ( $menu_items as $item ) {
                if ( $item->menu_item_parent == 0 ) { // Only get top-level items
                    $items_list[] = array(
                        'id'    => $item->ID,
                        'title' => $item->title,
                        'url'   => $item->url,
                        'label' => $item->attr_title ?: $item->title,
                    );
                }
            }
            if ( ! empty( $items_list ) ) {
                $map['menus'][] = array(
                    'name'  => $menu->name,
                    'items' => $items_list,
                );
            }
        }
    }

    if ( class_exists( 'WooCommerce' ) ) {
        $map['archives'][] = array(
            'title' => 'Shop',
            'url'   => wc_get_page_permalink( 'shop' ),
        );

        // Product tags — useful for tag-based browsing.
        $product_tags = get_terms( array(
            'taxonomy'   => 'product_tag',
            'hide_empty' => true,
            'number'     => 100,
        ) );
        if ( ! is_wp_error( $product_tags ) ) {
            foreach ( $product_tags as $pt ) {
                $map['product_tags'][] = array(
                    'name'  => $pt->name,
                    'url'   => get_term_link( $pt->term_id, 'product_tag' ),
                    'count' => $pt->count,
                );
            }
        }
    }

    // Public custom post types (excluding built-ins, products, and attachments).
    $exclude_cpts = array( 'post', 'page', 'attachment', 'product', 'product_variation', 'shop_order', 'shop_coupon', 'revision', 'nav_menu_item' );
    $cpts = get_post_types( array( 'public' => true ), 'objects' );
    foreach ( $cpts as $cpt_slug => $cpt ) {
        if ( in_array( $cpt_slug, $exclude_cpts, true ) ) continue;
        $cpt_posts = get_posts( array(
            'post_type'   => $cpt_slug,
            'numberposts' => 30,
            'post_status' => 'publish',
        ) );
        if ( empty( $cpt_posts ) ) continue;
        $items = array();
        foreach ( $cpt_posts as $cp ) {
            $items[] = array(
                'id'    => $cp->ID,
                'title' => $cp->post_title,
                'url'   => get_permalink( $cp->ID ),
            );
        }
        $map['custom_post_types'][] = array(
            'type'  => $cpt_slug,
            'label' => $cpt->labels->name ?? $cpt_slug,
            'items' => $items,
        );
    }

    set_transient( 'shopys_ai_website_map_v5', $map, 10 * MINUTE_IN_SECONDS );
    return $map;
}

/* ═══════════════════════════════════════════════════════════════════
   2.6 URL TO PAGE IDENTIFIER
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_identify_page_from_url( $url ) {
    $website_map = shopys_ai_get_website_map();
    $url_normalized = strtolower( rtrim( $url, '/' ) );
    
    // Check if it's homepage
    $home_url_normalized = strtolower( rtrim( home_url(), '/' ) );
    if ( $url_normalized === $home_url_normalized ) {
        return array(
            'type'  => 'homepage',
            'title' => 'Home',
            'url'   => $url,
        );
    }

    // Check pages
    foreach ( $website_map['pages'] as $page ) {
        $page_url_normalized = strtolower( rtrim( $page['url'], '/' ) );
        if ( $url_normalized === $page_url_normalized || strpos( $url_normalized, $page_url_normalized ) === 0 ) {
            return array(
                'type'  => 'page',
                'title' => $page['title'],
                'url'   => $page['url'],
                'slug'  => $page['slug'],
            );
        }
    }

    // Check posts
    foreach ( $website_map['posts'] as $post ) {
        $post_url_normalized = strtolower( rtrim( $post['url'], '/' ) );
        if ( $url_normalized === $post_url_normalized || strpos( $url_normalized, $post_url_normalized ) === 0 ) {
            return array(
                'type'       => 'post',
                'title'      => $post['title'],
                'url'        => $post['url'],
                'slug'       => $post['slug'],
                'categories' => $post['categories'],
            );
        }
    }

    // Check categories
    foreach ( $website_map['categories'] as $cat ) {
        $cat_url_normalized = strtolower( rtrim( $cat['url'], '/' ) );
        if ( $url_normalized === $cat_url_normalized || strpos( $url_normalized, $cat_url_normalized ) === 0 ) {
            return array(
                'type'  => 'category',
                'title' => $cat['name'],
                'url'   => $cat['url'],
                'slug'  => $cat['slug'],
                'count' => $cat['post_count'],
            );
        }
    }

    // Check product categories
    foreach ( $website_map['product_categories'] as $pcat ) {
        $pcat_url_normalized = strtolower( rtrim( $pcat['url'], '/' ) );
        if ( $url_normalized === $pcat_url_normalized || strpos( $url_normalized, $pcat_url_normalized ) === 0 ) {
            return array(
                'type'  => 'product_category',
                'title' => $pcat['name'],
                'url'   => $pcat['url'],
                'slug'  => $pcat['slug'],
                'count' => $pcat['count'],
            );
        }
    }

    // Check archives
    foreach ( $website_map['archives'] as $archive ) {
        $archive_url_normalized = strtolower( rtrim( $archive['url'], '/' ) );
        if ( $url_normalized === $archive_url_normalized || strpos( $url_normalized, $archive_url_normalized ) === 0 ) {
            return array(
                'type'  => 'archive',
                'title' => $archive['title'],
                'url'   => $archive['url'],
            );
        }
    }

    // If no match, return unknown
    return array(
        'type'  => 'unknown',
        'title' => 'Unknown Page',
        'url'   => $url,
    );
}

/* ═══════════════════════════════════════════════════════════════════
   3. WEB BROWSING / REAL-TIME DATA FETCHER
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_fetch_url( $url ) {
    // Validate URL
    if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
        return new WP_Error( 'invalid_url', 'Invalid URL format' );
    }

    // Fetch URL with cURL - Allow all domains
    $response = wp_remote_get( $url, array(
        'timeout'    => 15,
        'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'sslverify'  => false, // Allow self-signed certificates for localhost
    ) );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $body = wp_remote_retrieve_body( $response );
    $code = wp_remote_retrieve_response_code( $response );

    if ( $code !== 200 ) {
        return new WP_Error( 'fetch_failed', 'Failed to fetch webpage (HTTP ' . $code . ')' );
    }

    if ( empty( $body ) ) {
        return new WP_Error( 'empty_response', 'Webpage returned empty content' );
    }

    // Extract text content (strip HTML tags)
    $content = wp_strip_all_tags( $body );
    $content = preg_replace( '/\s+/', ' ', $content );
    $content = mb_substr( $content, 0, 3000 ); // Increased limit to 3000 chars

    // Extract additional structural information
    $page_info = shopys_ai_extract_page_structure( $body, $url );

    return array(
        'url'              => $url,
        'content'          => trim( $content ),
        'fetched'          => current_time( 'mysql' ),
        'page_title'       => $page_info['title'],
        'images'           => $page_info['images'],
        'promotions'       => $page_info['promotions'],
        'layout_structure' => $page_info['structure'],
        'headings'         => $page_info['headings'],
    );
}

/* ═══════════════════════════════════════════════════════════════════
   3.1 EXTERNAL TECH RESEARCH (auto fallback when catalog is thin)
   ═══════════════════════════════════════════════════════════════════ */

/**
 * Tech-scope guard: only allow external search for tech/website-related queries.
 */
function shopys_ai_is_tech_question( $msg ) {
    $tech_terms = array(
        'cpu','gpu','ram','memory','motherboard','mainboard','processor','chipset','socket',
        'graphics card','vga','ssd','hdd','nvme','sata','pcie','laptop','desktop','workstation',
        'pc','computer','monitor','display','keyboard','mouse','headset','headphone','printer',
        'router','modem','wifi','wireless','phone','smartphone','tablet','console','camera','lens',
        'amd','intel','nvidia','ryzen','core i','i3','i5','i7','i9','radeon','geforce','rtx','gtx',
        'ddr3','ddr4','ddr5','spec','specification','compatible','support','feature','review',
        'benchmark','performance','watt','tdp','ghz','mhz','usb','hdmi','displayport','thunderbolt',
        'fan','cooler','psu','power supply','case','chassis','firmware','bios','driver',
    );
    $low = strtolower( $msg );
    foreach ( $tech_terms as $t ) {
        if ( strpos( $low, $t ) !== false ) return true;
    }
    return false;
}

/**
 * Detect "asking for product details / specs / compatibility" pattern.
 */
function shopys_ai_is_detail_question( $msg ) {
    $patterns = array(
        'detail','spec','specification','feature','support','compatible','compatibility',
        'review','tell me about','what is','how does','can it','will it work','does it support',
        'full info','more info','datasheet','manual','dimension','requirement',
    );
    $low = strtolower( $msg );
    foreach ( $patterns as $p ) {
        if ( strpos( $low, $p ) !== false ) return true;
    }
    return false;
}

/**
 * Search external tech sources via DuckDuckGo Lite. Returns formatted excerpt or ''.
 */
function shopys_ai_search_external_tech( $query ) {
    $query = trim( preg_replace( '/\s+/', ' ', $query ) );
    if ( $query === '' || mb_strlen( $query ) > 200 ) return '';

    $cache_key = 'shopys_ai_ext_' . md5( $query );
    $cached    = get_transient( $cache_key );
    if ( false !== $cached ) return $cached;

    $search_url = 'https://lite.duckduckgo.com/lite/?q=' . urlencode( $query . ' specifications' );
    $response   = wp_remote_get( $search_url, array(
        'timeout'    => 8,
        'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'sslverify'  => false,
    ) );
    if ( is_wp_error( $response ) ) return '';
    $body = wp_remote_retrieve_body( $response );
    if ( empty( $body ) ) return '';

    // DDG Lite wraps result links — pull all external https links.
    if ( ! preg_match_all( '/<a[^>]+href="(https?:\/\/[^"]+)"[^>]*>/i', $body, $m ) ) {
        set_transient( $cache_key, '', 30 * MINUTE_IN_SECONDS );
        return '';
    }
    $candidates = array_values( array_unique( $m[1] ) );

    // Skip DDG internal links and ad/redirect URLs.
    $candidates = array_filter( $candidates, function ( $u ) {
        if ( strpos( $u, 'duckduckgo.com' ) !== false ) return false;
        if ( strpos( $u, 'lite.duckduckgo' ) !== false ) return false;
        if ( strpos( $u, '/y.js' ) !== false ) return false;
        return true;
    } );
    $candidates = array_values( $candidates );

    // Prefer trusted tech / vendor / encyclopedia domains.
    $tech_domains = array(
        'wikipedia.org','tomshardware.com','anandtech.com','techpowerup.com','notebookcheck.',
        'gsmarena.com','newegg.com','bestbuy.com','amazon.com','amd.com','intel.com','nvidia.com',
        'asus.com','msi.com','gigabyte.com','asrock.com','corsair.com','logitech.com',
        'kingston.com','samsung.com','seagate.com','westerndigital.com','apple.com',
        'microsoft.com','dell.com','hp.com','lenovo.com','acer.com','razer.com',
    );
    $best = '';
    foreach ( $candidates as $url ) {
        foreach ( $tech_domains as $td ) {
            if ( strpos( $url, $td ) !== false ) { $best = $url; break 2; }
        }
    }
    if ( $best === '' && ! empty( $candidates ) ) $best = $candidates[0];
    if ( $best === '' ) return '';

    $page = shopys_ai_fetch_url( $best );
    if ( is_wp_error( $page ) || empty( $page['content'] ) ) {
        set_transient( $cache_key, '', 30 * MINUTE_IN_SECONDS );
        return '';
    }

    $output = "[EXTERNAL TECH SOURCE: {$best}]\n" . mb_substr( $page['content'], 0, 1500 ) . "\n";
    set_transient( $cache_key, $output, HOUR_IN_SECONDS );
    return $output;
}

/* ═══════════════════════════════════════════════════════════════════
   3.2 PAGE STRUCTURE & LAYOUT ANALYZER
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_extract_page_structure( $html, $url ) {
    $info = array(
        'title'     => '',
        'images'    => array(),
        'promotions' => array(),
        'structure' => array(),
        'headings'  => array(),
    );

    // Extract page title
    if ( preg_match( '/<title[^>]*>([^<]+)<\/title>/i', $html, $matches ) ) {
        $info['title'] = trim( $matches[1] );
    }

    // Extract images (first 5)
    if ( preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\'][^>]*alt=["\']([^"\']*)["\'][^>]*>/i', $html, $matches ) ) {
        foreach ( array_slice( array_combine( $matches[1], $matches[2] ), 0, 5 ) as $src => $alt ) {
            // Make URLs absolute
            $abs_src = shopys_ai_make_url_absolute( $src, $url );
            $info['images'][] = array(
                'src' => $abs_src,
                'alt' => $alt ?: 'Product image',
            );
        }
    }

    // Extract promotions/sales keywords
    $promo_keywords = array( 'sale', 'discount', 'offer', 'promotion', 'deal', 'limited time', 'free shipping', 'save', 'off', '% off', 'coupon', 'special' );
    foreach ( $promo_keywords as $keyword ) {
        if ( stripos( $html, $keyword ) !== false ) {
            // Extract surrounding context
            if ( preg_match( '/([^.]{0,100}' . preg_quote( $keyword, '/' ) . '[^.]{0,100})/i', $html, $matches ) ) {
                $info['promotions'][] = wp_strip_all_tags( trim( $matches[0] ) );
            }
        }
    }
    $info['promotions'] = array_slice( array_unique( $info['promotions'] ), 0, 5 );

    // Extract headings (h1, h2, h3) for structure
    if ( preg_match_all( '/<h[1-3][^>]*>([^<]+)<\/h[1-3]>/i', $html, $matches ) ) {
        $info['headings'] = array_slice( array_map( function( $h ) {
            return wp_strip_all_tags( trim( $h ) );
        }, $matches[1] ), 0, 10 );
    }

    // Analyze page structure/layout
    $info['structure'] = array(
        'has_navigation' => preg_match( '/<nav[^>]*>|<menu[^>]*>/i', $html ) ? 'Yes' : 'No',
        'has_header'     => preg_match( '/<header[^>]*>|<div[^>]*class=["\']header/i', $html ) ? 'Yes' : 'No',
        'has_footer'     => preg_match( '/<footer[^>]*>|<div[^>]*class=["\']footer/i', $html ) ? 'Yes' : 'No',
        'has_sidebar'    => preg_match( '/<aside[^>]*>|<div[^>]*class=["\']sidebar/i', $html ) ? 'Yes' : 'No',
        'image_count'    => substr_count( $html, '<img' ),
        'link_count'     => substr_count( $html, '<a ' ),
    );

    return $info;
}

/* ═══════════════════════════════════════════════════════════════════
   3.3 URL HELPER FUNCTION
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_make_url_absolute( $url, $base_url ) {
    if ( filter_var( $url, FILTER_VALIDATE_URL ) ) {
        return $url;
    }
    
    $base_parts = parse_url( $base_url );
    $base_dir = rtrim( dirname( $base_parts['path'] ), '/' ) . '/';
    
    if ( substr( $url, 0, 2 ) === '//' ) {
        return $base_parts['scheme'] . ':' . $url;
    } elseif ( substr( $url, 0, 1 ) === '/' ) {
        return $base_parts['scheme'] . '://' . $base_parts['host'] . $url;
    } else {
        return $base_parts['scheme'] . '://' . $base_parts['host'] . $base_dir . $url;
    }
}

/* ═══════════════════════════════════════════════════════════════════
   3.4 MENU COUNTER FUNCTION
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_count_menu_items() {
    $website_map = shopys_ai_get_website_map();
    $menu_summary = array();

    if ( ! empty( $website_map['menus'] ) ) {
        foreach ( $website_map['menus'] as $menu ) {
            $menu_summary[] = array(
                'name'  => $menu['name'],
                'count' => count( $menu['items'] ),
                'items' => array_map( function( $item ) { return $item['title']; }, $menu['items'] ),
            );
        }
    }

    return $menu_summary;
}

/* ═══════════════════════════════════════════════════════════════════
   3.5 PRODUCT COMPARISON HELPER
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_extract_product_info( $url, $content ) {
    // Try to extract product-like information from fetched content
    $product_info = array(
        'url'        => $url,
        'title'      => '',
        'price'      => '',
        'features'   => array(),
        'rating'     => '',
        'availability' => '',
    );

    // Extract title (usually from page title or first heading)
    if ( preg_match( '/<title[^>]*>([^<]+)<\/title>/i', $content, $matches ) ) {
        $product_info['title'] = trim( strip_tags( $matches[1] ) );
    }

    // Look for price patterns (common formats: $99, $99.99, etc.)
    if ( preg_match( '/(\$|€|£)[\s]?([\d,]+\.?\d{0,2})/i', $content, $matches ) ) {
        $product_info['price'] = $matches[0];
    }

    // Look for rating patterns (out of 5 or percentage)
    if ( preg_match( '/(\d+\.?\d*)\s*(?:out of|\/)\s*5/i', $content, $matches ) ) {
        $product_info['rating'] = $matches[1] . '/5';
    } elseif ( preg_match( '/rating:?\s*(\d+\.?\d*)%/i', $content, $matches ) ) {
        $product_info['rating'] = $matches[1] . '%';
    }

    // Look for availability info
    if ( preg_match( '/(in stock|available|out of stock|unavailable)/i', $content, $matches ) ) {
        $product_info['availability'] = $matches[1];
    }

    // Extract features/specifications (look for common patterns)
    if ( preg_match_all( '/(?:feature|spec|specification|benefit):?\s*([^.!\n]+[.!])/i', $content, $matches ) ) {
        $product_info['features'] = array_slice( array_map( 'trim', $matches[1] ), 0, 5 );
    }

    return $product_info;
}

/* ═══════════════════════════════════════════════════════════════════
   4. CLAUDE API CALLER
   ═══════════════════════════════════════════════════════════════════ */

function shopys_ai_call_claude( $api_key, $system_prompt, $messages, $model = 'claude-opus-4-6', $max_tokens = 0 ) {
    // Check if message contains images or PDFs
    $has_media = false;
    $has_pdf = false;
    foreach ( $messages as $msg ) {
        if ( is_array( $msg['content'] ) ) {
            foreach ( $msg['content'] as $part ) {
                if ( isset( $part['type'] ) && $part['type'] === 'image' ) {
                    $has_media = true;
                }
                if ( isset( $part['type'] ) && $part['type'] === 'document' ) {
                    $has_media = true;
                    $has_pdf = true;
                }
            }
        }
    }

    $body = array(
        'model'      => $model,
        'max_tokens' => $max_tokens > 0 ? $max_tokens : ( $has_media ? 4096 : 1024 ),
        'system'     => $system_prompt,
        'messages'   => $messages,
    );

    $headers = array(
        'Content-Type'      => 'application/json',
        'x-api-key'         => $api_key,
        'anthropic-version' => '2023-06-01',
    );

    // PDF support requires beta header
    if ( $has_pdf ) {
        $headers['anthropic-beta'] = 'pdfs-2024-09-25';
    }

    $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', array(
        'headers' => $headers,
        'body'    => wp_json_encode( $body ),
        'timeout' => $has_media ? 60 : 30,
    ) );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $code = wp_remote_retrieve_response_code( $response );
    $data = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( $code !== 200 ) {
        $err_msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'API error ' . $code;
        return new WP_Error( 'claude_error', $err_msg );
    }

    if ( isset( $data['content'][0]['text'] ) ) {
        $usage = isset( $data['usage'] ) ? $data['usage'] : array();
        return array(
            'text'          => $data['content'][0]['text'],
            'input_tokens'  => isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0,
            'output_tokens' => isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0,
            'model'         => $model,
        );
    }

    return new WP_Error( 'claude_empty', 'Empty response from Claude.' );
}

/* ═══════════════════════════════════════════════════════════════════
   4. AJAX CHAT HANDLER
   ═══════════════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_shopys_ai_chat',        'shopys_ai_chat_handler' );
add_action( 'wp_ajax_nopriv_shopys_ai_chat', 'shopys_ai_chat_handler' );

/* ── User Status: returns daily limit info without sending a message ── */
add_action( 'wp_ajax_shopys_ai_get_status',        'shopys_ai_get_status_handler' );
add_action( 'wp_ajax_nopriv_shopys_ai_get_status', 'shopys_ai_get_status_handler' );

function shopys_ai_get_status_handler() {
    check_ajax_referer( 'shopys_ai_nonce', 'nonce' );

    // Logged-in website-account users get the higher (base + bonus) limit; guests get the base.
    if ( is_user_logged_in() ) {
        $u = shopys_ai_get_user_usage( get_current_user_id() );
        wp_send_json_success( array(
            'limit'     => $u['limit'],
            'used'      => $u['used'],
            'remaining' => $u['remaining'],
            'logged_in' => true,
            'model'     => 'claude-haiku-4-5-20251001',
        ) );
    }

    $guest = shopys_ai_get_guest_usage();
    wp_send_json_success( array(
        'limit'     => $guest['limit'],
        'used'      => $guest['used'],
        'remaining' => $guest['remaining'],
        'logged_in' => false,
        'model'     => 'claude-haiku-4-5-20251001',
    ) );
}

function shopys_ai_chat_handler() {
    check_ajax_referer( 'shopys_ai_nonce', 'nonce' );

    // Ensure the guest/member chat tables exist (front-end AJAX doesn't fire admin_init).
    shopys_ai_maybe_create_guest_table();

    $tg_id        = 0;
    $ai_remaining = -1; // -1 = unlimited
    // ── Daily message limits (Telegram login removed — uses WEBSITE account) ──
    // Guests get the base free limit (by IP). Logged-in website-account users
    // get the base limit PLUS a bonus (e.g. 10 free + 10 more = 20/day).
    if ( is_user_logged_in() ) {
        $user_check = shopys_ai_check_and_increment_user_daily( get_current_user_id() );
        if ( ! $user_check['allowed'] ) {
            $reset_str = shopys_ai_limit_reset_label();
            wp_send_json_error( array(
                'message'   => '⚠️ You have reached your daily limit of ' . $user_check['limit'] . ' messages. Your limit will reset on **' . $reset_str . '**. See you then!',
                'limit_hit' => true,
                'remaining' => 0,
                'limit'     => $user_check['limit'],
            ) );
        }
        $ai_remaining = $user_check['remaining'];
    } else {
        // Guest — base limit per IP. Encourage logging in for more messages.
        shopys_ai_maybe_create_guest_table();
        $guest_check = shopys_ai_check_and_increment_guest_daily();
        if ( ! $guest_check['allowed'] ) {
            $reset_str = shopys_ai_limit_reset_label();
            $more      = (int) get_option( 'shopys_ai_daily_limit', 10 );
            wp_send_json_error( array(
                'message'     => '⚠️ You have used your ' . $guest_check['limit'] . ' free messages for today. **Log in to your account** to chat ' . $more . ' more — or come back after the reset on **' . $reset_str . '**.',
                'limit_hit'   => true,
                'guest_limit' => true,
                'remaining'   => 0,
                'limit'       => $guest_check['limit'],
            ) );
        }
        $ai_remaining = $guest_check['remaining'];
    }

    $message = isset( $_POST['message'] ) ? sanitize_text_field( wp_unslash( $_POST['message'] ) ) : '';
    $history = isset( $_POST['history'] ) ? json_decode( wp_unslash( $_POST['history'] ), true ) : array();

    // Assign model based on user tier — regular=Haiku, VIP/Admin=Sonnet
    $model = ( $tg_id > 0 ) ? shopys_ai_get_user_model( $tg_id ) : 'claude-haiku-4-5-20251001';

    // Parse attachments (base64 images/files)
    $raw_attachments = isset( $_POST['attachments'] ) ? wp_unslash( $_POST['attachments'] ) : '';
    $file_attachments = ! empty( $raw_attachments ) ? json_decode( $raw_attachments, true ) : array();

    if ( empty( $message ) && empty( $file_attachments ) ) {
        wp_send_json_error( array( 'message' => 'Please type a message or attach a file.' ) );
    }

    // Log the question. Guests are tracked by IP; members by their user ID.
    if ( ! empty( $message ) ) {
        if ( is_user_logged_in() ) {
            shopys_ai_member_log_message( get_current_user_id(), $message );
        } else {
            shopys_ai_guest_log_message( $message );
            // Save the guest's chosen display name, if provided
            if ( ! empty( $_POST['guest_name'] ) ) {
                shopys_ai_guest_set_name( sanitize_text_field( wp_unslash( $_POST['guest_name'] ) ) );
            }
        }
    }

    // Get API key from WP options only (no hardcoded fallback)
    $api_key = get_option( 'shopys_ai_api_key', '' );

    if ( empty( $api_key ) ) {
        wp_send_json_error( array( 'message' => 'AI chatbot is not configured. Please ask the admin to add the API key in Settings > AI Chatbot.' ) );
    }

    // ── Product-Only Pre-Filter (saves API credits) ──────────────────
    // Catches obviously off-topic messages BEFORE calling Claude
    $is_product_only_mode = get_option( 'shopys_ai_product_only', '1' ) !== '0';
    if ( $is_product_only_mode && ! empty( $message ) ) {
        $msg_lower = strtolower( trim( $message ) );

        // Strip command tags so they don't interfere with detection
        $msg_clean = preg_replace( '/\[(FIND_PRODUCT|READ_TEXT|SUMMARIZE)\]\s*/i', '', $msg_lower );
        $msg_clean = trim( $msg_clean );

        // Skip filter if message has attachments (image search / PDF reading)
        $has_files = ! empty( $file_attachments );

        // Skip filter if message contains a URL (could be product link comparison)
        $has_url = (bool) preg_match( '/(https?:\/\/|www\.)/i', $msg_clean );

        if ( ! $has_files && ! $has_url && strlen( $msg_clean ) > 2 ) {

            // ── ALLOW LIST: product/store/computer-shop related keywords ──
            $allow_keywords = array(
                // Products & shopping
                'product', 'price', 'cost', 'buy', 'purchase', 'order', 'cart', 'checkout',
                'shipping', 'delivery', 'return', 'refund', 'warranty', 'stock', 'available',
                'recommend', 'suggestion', 'compare', 'comparison', 'review', 'rating',
                'catalog', 'category', 'brand', 'model', 'spec', 'feature', 'deal', 'sale',
                'discount', 'coupon', 'offer', 'promo', 'cheap', 'expensive', 'budget',
                'store', 'shop', 'payment', 'pay',
                // Computer / tech / electronics
                'computer', 'pc', 'laptop', 'desktop', 'notebook', 'macbook', 'imac',
                'monitor', 'screen', 'display', 'keyboard', 'mouse', 'headset', 'headphone',
                'speaker', 'microphone', 'webcam', 'camera', 'printer', 'scanner',
                'cpu', 'processor', 'gpu', 'graphics card', 'video card', 'ram', 'memory',
                'ssd', 'hdd', 'hard drive', 'storage', 'motherboard', 'mainboard',
                'power supply', 'psu', 'case', 'cooling', 'fan', 'rgb',
                'intel', 'amd', 'nvidia', 'geforce', 'radeon', 'ryzen', 'core i',
                'windows', 'macos', 'linux', 'operating system',
                'wifi', 'bluetooth', 'ethernet', 'router', 'modem', 'network', 'cable',
                'usb', 'hdmi', 'thunderbolt', 'port', 'adapter', 'hub', 'dock',
                'tablet', 'ipad', 'phone', 'smartphone', 'iphone', 'samsung', 'android',
                'charger', 'battery', 'power bank',
                'gaming', 'gamer', 'fps', 'resolution', '4k', '1080p', '1440p',
                'software', 'program', 'app', 'antivirus', 'office', 'microsoft',
                'server', 'nas', 'backup', 'cloud',
                'component', 'peripheral', 'accessory', 'gadget', 'device', 'electronic',
                'tech', 'hardware', 'build', 'upgrade', 'setup', 'install',
                'gb', 'tb', 'mhz', 'ghz', 'watt', 'inch',
                // Technology brands & products
                'apple', 'lenovo', 'dell', 'hp', 'asus', 'acer', 'msi', 'razer',
                'logitech', 'corsair', 'steelseries', 'hyperx', 'kingston', 'crucial',
                'western digital', 'seagate', 'sandisk', 'toshiba', 'sony', 'lg',
                'benq', 'viewsonic', 'philips', 'gigabyte', 'asrock', 'evga', 'zotac',
                'nzxt', 'cooler master', 'thermaltake', 'be quiet', 'seasonic',
                'tp-link', 'netgear', 'linksys', 'ubiquiti', 'synology', 'qnap',
                'epson', 'canon', 'brother', 'xerox', 'huawei', 'xiaomi', 'oppo',
                'google pixel', 'oneplus', 'realme', 'vivo', 'nothing phone',
                'surface', 'thinkpad', 'zenbook', 'vivobook', 'inspiron', 'pavilion',
                'predator', 'legion', 'rog', 'tuf', 'nitro', 'omen', 'alienware',
                // Computer accessories & peripherals
                'mousepad', 'mouse pad', 'wrist rest', 'monitor arm', 'monitor stand',
                'laptop stand', 'laptop bag', 'laptop sleeve', 'laptop cooler',
                'docking station', 'kvm switch', 'usb hub', 'card reader', 'sd card',
                'flash drive', 'thumb drive', 'external drive', 'portable drive',
                'surge protector', 'ups', 'uninterruptible', 'power strip',
                'webcam cover', 'privacy screen', 'screen protector', 'cleaning kit',
                'thermal paste', 'cable management', 'cable sleeve', 'cable clip',
                'desk mat', 'desk pad', 'ergonomic', 'standing desk', 'sit stand',
                'monitor light', 'desk lamp', 'led strip', 'light bar',
                'stream deck', 'capture card', 'game controller', 'joystick', 'gamepad',
                'racing wheel', 'flight stick', 'vr headset', 'vr', 'oculus', 'meta quest',
                'stylus', 'pen tablet', 'drawing tablet', 'wacom', 'xp-pen', 'huion',
                // Audio & video tech
                'earbuds', 'earphone', 'airpods', 'soundbar', 'subwoofer', 'amplifier',
                'dac', 'audio interface', 'mixer', 'studio monitor', 'condenser mic',
                'noise cancelling', 'anc', 'wireless', 'bluetooth speaker',
                'projector', 'streaming', 'hdmi cable', 'displayport', 'dp cable',
                // Networking & connectivity
                'mesh wifi', 'wifi extender', 'range extender', 'access point',
                'switch', 'network switch', 'patch cable', 'cat5', 'cat6', 'cat7',
                'fiber optic', 'powerline', 'vpn', 'firewall', 'poe',
                'sim card', 'esim', '5g', '4g', 'lte', 'hotspot', 'dongle',
                // Smart home & IoT
                'smart home', 'smart plug', 'smart light', 'smart lock', 'smart speaker',
                'alexa', 'echo', 'google home', 'home assistant', 'iot',
                'security camera', 'doorbell camera', 'ring', 'nest', 'arlo',
                'smart watch', 'smartwatch', 'fitness tracker', 'garmin', 'fitbit',
                'apple watch', 'galaxy watch', 'wearable',
                // Printer & office tech
                'toner', 'ink cartridge', 'inkjet', 'laser printer', 'label printer',
                '3d printer', '3d printing', 'filament', 'pla', 'abs',
                'laminator', 'shredder', 'binding machine', 'paper',
                // Tech specs & general terms
                'benchmark', 'overclock', 'bios', 'uefi', 'firmware', 'driver',
                'latency', 'bandwidth', 'throughput', 'refresh rate', 'response time',
                'oled', 'ips', 'va', 'tn', 'hdr', 'freesync', 'g-sync',
                'nvme', 'sata', 'pcie', 'ddr4', 'ddr5', 'm.2', 'dimm', 'sodimm',
                'lpddr', 'emmc', 'ufs', 'raid',
                'ampere', 'rdna', 'arc', 'tensor', 'npu', 'tpu', 'ai chip',
                'rtx', 'gtx', 'rx ', 'vram', 'cuda', 'ray tracing',
                'wh', 'mah', 'volt', 'amp', 'lumen', 'nit', 'cd/m2',
                'mini led', 'micro led', 'qled', 'nano ips', 'quantum dot',
                'type-c', 'usb-c', 'usb-a', 'lightning', 'magsafe', 'qi', 'wireless charging',
                'ip67', 'ip68', 'waterproof', 'dustproof', 'rugged', 'mil-std',

                // ── Amazon / Best Buy / Newegg categories ──
                // Laptops & notebooks (sub-categories)
                'chromebook', 'ultrabook', '2-in-1', 'convertible', 'detachable',
                'workstation', 'mobile workstation', 'thin and light', 'business laptop',
                'gaming laptop', 'student laptop', 'budget laptop', 'refurbished',
                'certified refurbished', 'renewed', 'open box',
                'elitebook', 'probook', 'latitude', 'precision', 'xps',
                'spectre', 'envy', 'swift', 'spin', 'chromebook plus',
                'gram', 'yoga', 'flex', 'ideapad', 'ideacentre',
                'galaxy book', 'pixelbook', 'matebook',
                // Desktops (sub-categories)
                'all-in-one', 'aio', 'mini pc', 'small form factor', 'sff',
                'tower', 'mid tower', 'full tower', 'micro atx', 'mini itx', 'atx',
                'gaming desktop', 'prebuilt', 'pre-built', 'custom build', 'barebones',
                'nuc', 'mac mini', 'mac studio', 'mac pro',
                'optiplex', 'prodesk', 'elitedesk', 'thinkcentre',
                'trident', 'infinite', 'aegis', 'aurora',
                // Monitors (sub-categories from Best Buy / Amazon)
                'ultrawide', 'super ultrawide', 'curved monitor', 'flat monitor',
                'portable monitor', 'touchscreen monitor', 'usb-c monitor',
                'gaming monitor', 'professional monitor', 'color accurate',
                'monitor 24', 'monitor 27', 'monitor 32', 'monitor 34', 'monitor 49',
                '240hz', '144hz', '165hz', '360hz', '120hz', '60hz', '75hz', '100hz',
                '5k', '8k', '1080p monitor', '1440p monitor', '4k monitor',
                'wqhd', 'uwqhd', 'fhd', 'qhd', 'uhd',
                'dell ultrasharp', 'lg ultragear', 'lg ultrafine', 'samsung odyssey',
                'asus proart', 'benq zowie', 'benq pd', 'mobiuz',
                'aoc', 'pixio', 'innocn', 'sceptre', 'viotek', 'koorui', 'dough',
                // Keyboards (sub-categories from Amazon / Best Buy / Newegg)
                'mechanical keyboard', 'membrane keyboard', 'wireless keyboard',
                'bluetooth keyboard', 'gaming keyboard', 'ergonomic keyboard',
                'split keyboard', 'compact keyboard', '60%', '65%', '75%', 'tkl', 'tenkeyless',
                'full size keyboard', 'numpad', 'keypad', 'macro pad',
                'hot swap', 'hot-swappable', 'cherry mx', 'gateron', 'kailh',
                'linear switch', 'tactile switch', 'clicky switch',
                'keycap', 'keycaps', 'pbt', 'abs keycap', 'doubleshot',
                'ducky', 'keychron', 'akko', 'royal kludge', 'redragon',
                'anne pro', 'wooting', 'nuphy', 'iqunix', 'varmilo', 'leopold',
                'tofu', 'gmmk', 'kbd', 'custom keyboard',
                // Mice (sub-categories)
                'gaming mouse', 'wireless mouse', 'ergonomic mouse', 'vertical mouse',
                'trackball', 'trackpad', 'touchpad', 'bluetooth mouse',
                'lightweight mouse', 'mmo mouse', 'fps mouse',
                'dpi', 'polling rate', 'sensor', 'optical', 'laser',
                'glorious', 'finalmouse', 'pulsar', 'lamzu', 'vaxee', 'zowie',
                'deathadder', 'viper', 'basilisk', 'orochi', 'superlight',
                'g pro', 'g502', 'g305', 'mx master', 'mx anywhere',
                // Storage & memory (deeper from Newegg / PCPartPicker)
                'external ssd', 'portable ssd', 'internal ssd', 'internal hdd',
                'nas drive', 'surveillance drive', 'enterprise drive',
                'samsung evo', 'samsung pro', 'wd black', 'wd blue', 'wd red',
                'firecuda', 'barracuda', 'ironwolf', 'skyhawk',
                'sabrent', 'silicon power', 'teamgroup', 'adata', 'transcend',
                'mushkin', 'patriot', 'pny', 'lexar', 'verbatim',
                'memory card', 'micro sd', 'microsd', 'sdxc', 'sdhc', 'cfast', 'cfexpress',
                'usb stick', 'pen drive',
                'ddr3', 'ddr4 ram', 'ddr5 ram', 'ecc', 'registered', 'unbuffered',
                'ram speed', 'ram latency', 'cl16', 'cl18', 'cl30', 'cl36', 'xmp', 'expo',
                'g.skill', 'trident z', 'ripjaws', 'vengeance', 'fury', 'dominator',
                'corsair vengeance', 'kingston fury',
                // GPUs (deeper from Newegg / Amazon / PCPartPicker)
                'rtx 5090', 'rtx 5080', 'rtx 5070', 'rtx 5060',
                'rtx 4090', 'rtx 4080', 'rtx 4070', 'rtx 4060',
                'rtx 3090', 'rtx 3080', 'rtx 3070', 'rtx 3060',
                'rx 9070', 'rx 7900', 'rx 7800', 'rx 7700', 'rx 7600',
                'rx 6800', 'rx 6700', 'rx 6600',
                'arc b580', 'arc a770', 'arc a750',
                'founders edition', 'reference card', 'aftermarket',
                'triple fan', 'dual fan', 'blower', 'aio cooled',
                'sapphire', 'xfx', 'powercolor', 'asus strix', 'tuf gaming',
                'msi suprim', 'msi ventus', 'gaming x trio', 'gaming oc',
                'windforce', 'eagle', 'aorus',
                'palit', 'gainward', 'inno3d', 'pny gpu', 'galax',
                // CPUs (deeper from Newegg / PCPartPicker)
                'core i3', 'core i5', 'core i7', 'core i9', 'core ultra',
                'ryzen 3', 'ryzen 5', 'ryzen 7', 'ryzen 9', 'threadripper',
                'xeon', 'epyc',
                'arrow lake', 'raptor lake', 'alder lake', 'meteor lake', 'lunar lake',
                'zen 5', 'zen 4', 'zen 3', 'granite ridge', 'phoenix', 'hawk point',
                'socket', 'am5', 'am4', 'lga 1851', 'lga 1700', 'lga 1200',
                'multi-core', 'single-core', 'thread', 'core count', 'boost clock', 'base clock',
                'tdp', 'wattage', 'integrated graphics', 'igpu', 'apu',
                // Motherboards (deeper from Newegg / PCPartPicker)
                'z890', 'z790', 'z690', 'b860', 'b760', 'b650', 'b550', 'b450',
                'x870', 'x670', 'x570', 'a620', 'a520',
                'wifi motherboard', 'itx motherboard', 'matx motherboard', 'eatx',
                'vrm', 'heatsink', 'chipset', 'bios flashback',
                'msi mag', 'msi mpg', 'msi meg', 'asus prime', 'asus rog strix',
                'gigabyte aorus', 'asrock phantom', 'asrock steel legend',
                // PSU (deeper from Newegg / PCPartPicker)
                'modular', 'semi-modular', 'non-modular', 'fully modular',
                '80 plus', '80+ gold', '80+ platinum', '80+ titanium', '80+ bronze',
                'sfx', 'sfx-l', 'atx 3.0', 'atx psu', '12vhpwr', '12v-2x6',
                '500w', '550w', '650w', '750w', '850w', '1000w', '1200w', '1600w',
                'rm850', 'rm1000', 'hx1000', 'focus', 'leadex', 'revolt',
                'prime ultra', 'straight power', 'dark power', 'ion',
                // Cases (deeper from Newegg / PCPartPicker)
                'pc case', 'computer case', 'tower case',
                'tempered glass', 'mesh front', 'airflow case', 'silent case',
                'compact case', 'cube case', 'open frame',
                'fractal design', 'meshify', 'north', 'torrent', 'pop',
                'lian li', 'lancool', 'o11 dynamic', 'dan case',
                'phanteks', 'evolv', 'eclipse',
                'h7', 'h510', 'h710',
                '4000d', '5000d', '5000t', '7000d',
                'haf', 'masterbox', 'mastercase', 'nr200',
                'define', 'meshroom', 'antec',
                // Cooling (deeper from Newegg / PCPartPicker)
                'air cooler', 'tower cooler', 'aio cooler', 'liquid cooler',
                'water cooling', 'custom loop', 'radiator', 'reservoir', 'pump',
                'cpu cooler', 'gpu cooler', 'case fan',
                '120mm', '140mm', '240mm', '280mm', '360mm', '420mm',
                'static pressure', 'airflow fan', 'pwm', 'argb fan', 'daisy chain',
                'noctua', 'nh-d15', 'nh-u12s', 'chromax',
                'arctic', 'liquid freezer', 'freezer 34',
                'deepcool', 'ak620', 'ls720', 'assassin',
                'ek', 'ekwb', 'alphacool', 'corsair h150', 'kraken',
                'id-cooling', 'thermalright', 'peerless assassin', 'frost spirit',

                // ── B&H Photo / Adorama categories ──
                // Photography & videography
                'dslr', 'mirrorless', 'point and shoot', 'action camera',
                'gopro', 'dji', 'insta360', 'fujifilm', 'nikon', 'panasonic',
                'olympus', 'sigma', 'tamron', 'tokina', 'samyang', 'rokinon',
                'camera lens', 'zoom lens', 'prime lens', 'wide angle', 'telephoto',
                'fisheye', 'macro lens', 'portrait lens',
                'full frame', 'aps-c', 'micro four thirds', 'crop sensor',
                'megapixel', 'image stabilization', 'autofocus', 'viewfinder',
                'tripod', 'monopod', 'gimbal', 'stabilizer', 'slider',
                'camera bag', 'camera strap', 'lens filter', 'nd filter', 'uv filter',
                'polarizer', 'lens cap', 'lens hood',
                'memory card for camera', 'battery grip',
                // Video production
                'camcorder', 'cinema camera', 'blackmagic', 'bmpcc',
                'video light', 'ring light', 'softbox', 'led panel',
                'green screen', 'chroma key', 'backdrop',
                'video switcher', 'video mixer', 'hdmi splitter',
                'video encoder', 'video recorder', 'field monitor',
                'lavalier', 'lav mic', 'shotgun mic', 'boom mic',
                'rode', 'shure', 'sennheiser', 'audio-technica', 'blue yeti',
                'elgato', 'blackmagic design', 'atomos',
                // Drones
                'drone', 'quadcopter', 'fpv drone', 'racing drone',
                'dji mini', 'dji air', 'dji mavic', 'dji avata', 'dji inspire',
                'autel', 'parrot', 'skydio', 'betafpv',
                'drone battery', 'propeller', 'drone bag', 'drone controller',

                // ── TechRadar / Tom's Hardware / CNET / The Verge categories ──
                // Emerging tech & AI hardware
                'ai pc', 'copilot pc', 'snapdragon x', 'snapdragon x elite', 'snapdragon x plus',
                'apple m1', 'apple m2', 'apple m3', 'apple m4', 'm1 pro', 'm1 max', 'm1 ultra',
                'm2 pro', 'm2 max', 'm2 ultra', 'm3 pro', 'm3 max', 'm4 pro', 'm4 max',
                'neural engine', 'machine learning', 'on-device ai',
                'arm processor', 'arm chip', 'risc-v', 'qualcomm', 'mediatek',
                // Displays & TV tech (Best Buy / Amazon)
                'smart tv', 'led tv', 'oled tv', 'qled tv', 'neo qled',
                'mini led tv', 'micro led tv', '8k tv', '4k tv',
                'tv', 'television', 'roku', 'fire tv', 'chromecast', 'apple tv',
                'streaming device', 'streaming stick', 'set top box',
                'lg c4', 'lg g4', 'samsung s95', 'sony bravia', 'hisense', 'tcl',
                'vizio', 'toshiba tv', 'insignia',
                'universal remote', 'tv mount', 'wall mount', 'tv stand',
                'hdmi arc', 'earc', 'hdmi 2.1', 'hdmi 2.0', 'dolby atmos', 'dolby vision',
                'dtsx', 'dts',
                // Home audio (Best Buy / Amazon)
                'home theater', 'surround sound', '5.1', '7.1', '2.1', 'atmos speaker',
                'receiver', 'av receiver', 'stereo receiver', 'preamp', 'preamplifier',
                'bookshelf speaker', 'floor standing', 'tower speaker', 'center channel',
                'powered speaker', 'passive speaker', 'active speaker',
                'turntable', 'vinyl', 'record player', 'phono',
                'bose', 'sonos', 'jbl', 'harman kardon', 'marshall', 'bang olufsen',
                'klipsch', 'polk', 'yamaha', 'denon', 'marantz', 'onkyo',
                'kef', 'elac', 'svs', 'audioengine', 'edifier', 'creative',
                // E-readers & tablets (Amazon / Best Buy)
                'kindle', 'e-reader', 'e-ink', 'kobo', 'remarkable',
                'ipad pro', 'ipad air', 'ipad mini', 'galaxy tab', 'fire tablet',
                'android tablet', 'windows tablet', 'drawing display',
                'apple pencil', 'samsung s pen', 'tablet keyboard', 'tablet case',
                // Wearables & health tech (Best Buy / Amazon)
                'fitness band', 'heart rate monitor', 'blood pressure monitor',
                'pulse oximeter', 'smart ring', 'oura ring', 'whoop',
                'gps watch', 'running watch', 'cycling computer',
                'galaxy buds', 'pixel buds', 'beats', 'jabra', 'jaybird',
                'bone conduction', 'open ear', 'true wireless', 'tws',
                // Car tech & accessories (Best Buy / Amazon)
                'dash cam', 'dashcam', 'car camera', 'backup camera', 'gps navigator',
                'car charger', 'car mount', 'phone mount', 'car adapter',
                'obd2', 'obd scanner', 'car diagnostic', 'tire inflator',
                'car stereo', 'car speaker', 'head unit', 'car amplifier',
                'radar detector', 'cb radio', 'walkie talkie', 'two-way radio',
                // Power & energy (Amazon / Best Buy)
                'solar panel', 'solar charger', 'portable power station',
                'generator', 'inverter', 'ecoflow', 'jackery', 'bluetti', 'anker solix',
                'wall charger', 'fast charger', 'gan charger', 'multi-port charger',
                'wireless charger', 'charging pad', 'charging stand', 'charging cable',
                'usb-c cable', 'lightning cable', 'micro usb cable', 'braided cable',
                'anker', 'baseus', 'ugreen', 'belkin', 'satechi', 'twelve south',
                'spigen', 'otterbox', 'phone case', 'tablet case',
                // Gaming (Best Buy / Amazon / Newegg)
                'gaming chair', 'gaming desk', 'gaming headset', 'gaming monitor',
                'gaming keyboard', 'gaming mouse', 'gaming mousepad',
                'playstation', 'ps5', 'ps4', 'xbox', 'xbox series x', 'xbox series s',
                'nintendo', 'switch', 'steam deck', 'rog ally', 'legion go',
                'handheld gaming', 'portable gaming', 'handheld pc',
                'console', 'controller', 'dualsense', 'pro controller',
                'gaming headphones', 'rgb lighting', 'led gaming',
                'graphics setting', 'frame rate', 'high refresh',
                'esports', 'competitive gaming', 'tournament',
                'elgato stream', 'obs', 'stream setup',
                // Cables & connectors (Amazon / Newegg)
                'optical cable', 'toslink', 'rca cable', 'xlr cable', 'trs cable',
                'coaxial', 'vga cable', 'dvi cable', 'mini displayport',
                'extension cable', 'power cable', 'iec cable', 'nema',
                'sata cable', 'molex', 'psu cable', 'sleeved cable', 'cable mod',
                'kvm cable', 'serial cable', 'parallel cable',
                // Server & enterprise (Newegg / Amazon)
                'rack server', 'tower server', 'blade server', 'rack mount',
                'server rack', 'server case', 'server psu', 'redundant power',
                'server ram', 'ecc memory', 'server cpu', 'server motherboard',
                'raid controller', 'hba', 'network card', 'nic',
                'sfp', 'sfp+', 'qsfp', '10gbe', '2.5gbe', '10 gigabit',
                'managed switch', 'unmanaged switch', 'poe switch',
                'rack shelf', 'rack rail', 'cable tray', 'patch panel',
                // Software & OS (Best Buy / Amazon)
                'windows 11', 'windows 10', 'windows license', 'product key',
                'office 365', 'microsoft 365', 'adobe', 'photoshop', 'lightroom',
                'premiere pro', 'after effects', 'creative cloud', 'final cut',
                'logic pro', 'davinci resolve',
                'vpn software', 'password manager', 'parental control',
                'norton', 'mcafee', 'kaspersky', 'bitdefender', 'malwarebytes',
                'os license', 'ubuntu', 'fedora', 'debian', 'arch linux', 'mint',
                // 3D printing & maker (Amazon / Newegg)
                'resin printer', 'fdm printer', 'sla printer', 'msla',
                'creality', 'ender 3', 'ender 5', 'prusa', 'bambu lab', 'anycubic',
                'elegoo', 'flashforge', 'voron', 'klipper',
                'nozzle', 'hotend', 'extruder', 'build plate', 'print bed',
                'petg', 'tpu', 'nylon filament', 'resin', 'wash and cure',
                'cnc', 'laser engraver', 'laser cutter', 'soldering iron',
                'soldering station', 'multimeter', 'oscilloscope',
                'raspberry pi', 'arduino', 'esp32', 'microcontroller',
                'breadboard', 'led kit', 'sensor kit', 'robotics',
                // AliExpress / global brands
                'baseus', 'orico', 'vention', 'unitek', 'jsaux',
                'kemove', 'womier', 'epomaker', 'feker', 'yunzii',
                'topping', 'fiio', 'moondrop', 'kz', 'cca', 'tin hifi',
                'tripowin', 'truthear', '7hz', 'simgot', 'tangzu',
                'beelink', 'minisforum', 'geekom', 'acemagic', 'trigkey',
                'chuwi', 'teclast', 'alldocube', 'doogee', 'blackview', 'ulefone',
                'umidigi', 'poco', 'redmi', 'zte', 'honor', 'tecno', 'infinix',
                'amazfit', 'ticwatch', 'mobvoi', 'haylou', 'qcy',
                'dreame', 'roborock', 'ecovacs', 'robot vacuum', 'vacuum cleaner',
                'air purifier', 'humidifier', 'dehumidifier', 'space heater',
                'portable ac', 'portable fan', 'tower fan', 'desk fan',

                // ── PCPartPicker / custom build terms ──
                'part list', 'compatibility', 'bottleneck', 'build guide',
                'budget build', 'mid range', 'high end', 'enthusiast', 'entry level',
                'price drop', 'price history', 'price alert', 'price match',
                'in stock', 'out of stock', 'backorder', 'pre-order', 'preorder',
                'new arrival', 'best seller', 'top rated', 'editor choice',
                'unboxing', 'teardown', 'disassembly', 'repair', 'replacement part',
                'diagnostic', 'troubleshoot', 'blue screen', 'bsod', 'crash', 'freeze',
                'slow computer', 'speed up', 'optimize', 'clean install', 'fresh install',
                'dual boot', 'partition', 'format', 'clone', 'disk image', 'recovery',
                'data recovery', 'file transfer', 'migration',

                // Store-specific
                'menu', 'page', 'website', 'site', 'navigation', 'contact', 'about',
                'support', 'help', 'faq', 'policy', 'terms',
                // Education / study (people shop for products for school/university)
                'university', 'college', 'school', 'student', 'study', 'studying',
                'homework', 'assignment', 'exam', 'class', 'course', 'learn', 'learning',
                'education', 'academic', 'research', 'thesis', 'lecture', 'major',
                'engineering', 'science', 'design', 'architecture', 'medical',
                'work', 'office', 'business', 'professional', 'freelance', 'remote',
                // Greetings (allow polite openers)
                'hi', 'hello', 'hey', 'good morning', 'good afternoon', 'good evening',
                'thanks', 'thank you', 'bye', 'goodbye',
            );

            // Check if message contains any allowed keyword
            $is_on_topic = false;

            // Non-Latin scripts (e.g. Khmer) can't be judged by the English keyword lists.
            // Let Claude handle them — it still keeps to products via the system prompt and
            // replies in the customer's language. (Blocking these made Khmer chats look dumb.)
            if ( preg_match( '/[^\x00-\x7F]/u', $msg_clean ) ) {
                $is_on_topic = true;
            }

            foreach ( $allow_keywords as $kw ) {
                if ( strpos( $msg_clean, $kw ) !== false ) {
                    $is_on_topic = true;
                    break;
                }
            }

            // ── BLOCK LIST: obviously off-topic patterns ──
            $block_patterns = array(
                // Coding / programming
                '/\b(write|create|make|build|code|program|script|debug|fix)\s+(me\s+)?(a\s+)?(code|function|class|script|program|app|html|css|javascript|python|php|java|sql|api)\b/i',
                '/\b(coding|programming|developer|compiler|syntax|algorithm|variable|loop|array|database|query)\b/i',
                '/\b(react|angular|vue|node\.?js|django|flask|laravel|express|typescript)\b/i',
                // Math / science
                '/\b(solve|calculate|equation|formula|integral|derivative|calculus|algebra|geometry|trigonometry|theorem)\b/i',
                '/\b(physics|chemistry|biology|molecule|atom|cell|dna|evolution|gravity|quantum)\b/i',
                '/\bwhat\s+is\s+\d+\s*[\+\-\*\/x×÷]\s*\d+/i',
                // History / geography / politics
                '/\b(history|historical|ancient|medieval|world war|civil war|revolution|empire|dynasty|century)\b/i',
                '/\b(geography|continent|capital of|president|prime minister|government|election|politics|political|democracy)\b/i',
                '/\b(country|countries|population|language|religion|culture)\b/i',
                // Entertainment / media
                '/\b(movie|film|song|music|lyrics|singer|actor|actress|celebrity|netflix|spotify|youtube|tiktok|instagram)\b/i',
                '/\b(recipe|cook|cooking|baking|ingredient|food|restaurant|diet|nutrition|calories)\b/i',
                '/\b(joke|funny|riddle|story|poem|poetry|novel|fiction|book|author|write me)\b/i',
                '/\b(sport|football|soccer|basketball|baseball|tennis|cricket|olympics|team|score|player)\b/i',
                '/\b(game(?!r|ing)|video game|play|puzzle|chess|trivia|quiz)\b/i',
                // Personal / life advice
                '/\b(relationship|dating|love|marriage|divorce|boyfriend|girlfriend|crush)\b/i',
                '/\b(medical|health|symptom|disease|medicine|doctor|hospital|diagnos|treatment|therapy|mental health)\b/i',
                '/\b(legal|lawyer|attorney|lawsuit|court|law|rights|sue)\b/i',
                '/\b(finance|invest|stock|crypto|bitcoin|forex|trading|mortgage|loan|insurance|tax|retirement)\b/i',
                '/\b(horoscope|zodiac|astrology|fortune|tarot|dream meaning|spiritual)\b/i',
                // Travel
                '/\b(travel|vacation|holiday|flight|hotel|airbnb|tourist|visa|passport|itinerary)\b/i',
                // Education
                '/\b(homework|assignment|essay|thesis|exam|test|study|university|college|school|teacher|student|class)\b/i',
                '/\b(translate|translation|meaning of|define|definition|synonym|antonym)\b/i',
                // Weather / news
                '/\b(weather|forecast|temperature|rain|snow|sunny|climate)\b/i',
                '/\b(news|headline|breaking|current events|what happened)\b/i',
                // AI / philosophy
                '/\b(who are you|what are you|are you ai|are you human|meaning of life|consciousness|philosophy|ethical|moral)\b/i',
                '/\b(chatgpt|openai|gemini|bard|copilot|midjourney|dall-?e|stable diffusion)\b/i',
            );

            // If no allowed keyword found → check block patterns to reject
            if ( ! $is_on_topic ) {
                // No product keyword found — check if it's clearly off-topic
                $is_blocked = false;
                foreach ( $block_patterns as $pattern ) {
                    if ( preg_match( $pattern, $msg_clean ) ) {
                        $is_blocked = true;
                        break;
                    }
                }
                // If no block pattern matched either, still block (no product relevance detected)
                if ( ! $is_blocked && strlen( $msg_clean ) > 10 ) {
                    $is_blocked = true;
                }
            } else {
                // Message contains product/store keywords — allow it through
                $is_blocked = false;
            }

            if ( $is_blocked ) {
                $bot_name = get_option( 'shopys_ai_bot_name', 'Shopping Assistant' );
                $decline_messages = array(
                    "I'm **{$bot_name}**, your dedicated product assistant! I'm here to help you find the perfect tech products, compare specs, check prices, and explore our catalog. What are you looking for today?",
                    "That's outside my area of expertise! I specialize in **product recommendations, price comparisons, and helping you find the right tech**. Ask me about laptops, GPUs, peripherals, or anything in our store!",
                    "I appreciate the question, but I'm built specifically to help with **shopping and product advice**! Whether you need a new laptop, want to compare monitors, or need help choosing components — I'm your go-to assistant.",
                );
                $random_msg = $decline_messages[ array_rand( $decline_messages ) ];
                wp_send_json_success( array(
                    'message'    => $random_msg,
                    'products'   => array(),
                    'remaining'  => $ai_remaining,
                    'model_used' => $model,
                ) );
            }
        }
    }
    // ── End Product-Only Pre-Filter ──────────────────────────────────

    $catalog_full  = shopys_ai_get_catalog();
    $catalog_total = count( $catalog_full );
    // Relevance-filter to keep prompt small enough to stay under the API rate limit.
    $catalog       = shopys_ai_filter_relevant_products( $catalog_full, $message, 150 );
    $catalog_shown = count( $catalog );
    $store_name    = get_bloginfo( 'name' );
    $store_url     = home_url();
    $bot_name      = get_option( 'shopys_ai_bot_name', 'Shopping Assistant' );
    $currency      = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
    $contact       = shopys_ai_contact();
    $shop_phone    = $contact['phone']   !== '' ? $contact['phone']   : 'not provided';
    $shop_address  = $contact['address'] !== '' ? $contact['address'] : 'not provided';
    $shop_maps     = $contact['maps']    !== '' ? $contact['maps']    : 'not provided';

    $catalog_text = '';
    foreach ( $catalog as $p ) {
        $attrs = ! empty( $p['attributes'] ) ? ' | ' . implode( ', ', array_map(
            fn( $k, $v ) => "{$k}: {$v}",
            array_keys( $p['attributes'] ),
            $p['attributes']
        ) ) : '';
        $cats   = ! empty( $p['categories'] ) ? ' | Categories: ' . implode( ', ', $p['categories'] ) : '';
        $tags   = ! empty( $p['tags'] )       ? ' | Tags: '       . implode( ', ', $p['tags'] )       : '';
        $sku    = ! empty( $p['sku'] )        ? ' | SKU: '        . $p['sku']                         : '';
        $stock  = ! empty( $p['stock'] )      ? ' | Stock: '      . $p['stock']                       : '';
        $sale   = ! empty( $p['sale'] )       ? ' | Sale: '       . $p['sale']                        : '';
        $flags  = '';
        if ( ! empty( $p['on_sale'] ) )  $flags .= ' | ON SALE';
        if ( ! empty( $p['featured'] ) ) $flags .= ' | FEATURED';
        $rating = ( ! empty( $p['rating'] ) && ! empty( $p['review_count'] ) )
                  ? ' | Rating: ' . $p['rating'] . '★ (' . $p['review_count'] . ' reviews)'
                  : '';
        // Trim description so prompt stays under rate limit while keeping enough spec context.
        $desc_text = ! empty( $p['description'] ) ? wp_strip_all_tags( $p['description'] ) : '';
        $desc_text = mb_substr( $desc_text, 0, 350 );
        $desc      = $desc_text !== '' ? "\n   Description: " . $desc_text : '';
        $catalog_text .= "ID:{$p['id']} | {$p['name']} | {$p['price']}" . $sale . $flags . $stock . $rating . $cats . $tags . $sku . $attrs . $desc . "\n";
    }

    // Build authoritative site counts (independent of catalog cap, so the AI
    // can answer "how many products do you have?" correctly even past 1000).
    $site_counts   = shopys_ai_get_site_counts();
    $shown_in_prompt = count( $catalog );
    $counts_block  = "\n\nSITE COUNTS (authoritative — quote these when the user asks 'how many'):\n";
    $counts_block .= "- Total products in store: {$site_counts['products_total']}\n";
    if ( $shown_in_prompt < $site_counts['products_total'] ) {
        $counts_block .= "  (Catalog above shows the {$shown_in_prompt} most recent. Use site counts for totals.)\n";
    }
    $counts_block .= "- Products in stock: {$site_counts['products_in_stock']}\n";
    $counts_block .= "- Products out of stock: {$site_counts['products_out_of_stock']}\n";
    $counts_block .= "- Products on sale: {$site_counts['products_on_sale']}\n";
    $counts_block .= "- Featured products: {$site_counts['products_featured']}\n";
    $counts_block .= "- Product categories: {$site_counts['product_cats']}\n";
    $counts_block .= "- Product tags: {$site_counts['product_tags']}\n";
    $counts_block .= "- Pages: {$site_counts['pages_total']}\n";

    // Get website structure (pages, posts, categories, tags, CPTs)
    $website_map = shopys_ai_get_website_map();
    // Knowledge-page detection: only pages whose title/slug looks like a policy/info page get
    // their full excerpt included. Other pages are listed with title+URL only to save tokens.
    $knowledge_keywords = array( 'about','contact','shipping','delivery','return','refund','policy','privacy','terms','faq','help','support','warranty','guarantee','payment','about-us','contact-us' );
    $is_knowledge_page = function ( $page ) use ( $knowledge_keywords ) {
        $hay = strtolower( $page['title'] . ' ' . ( $page['slug'] ?? '' ) );
        foreach ( $knowledge_keywords as $kw ) if ( strpos( $hay, $kw ) !== false ) return true;
        return false;
    };

    $pages_list = '';
    if ( ! empty( $website_map['pages'] ) ) {
        $pages_list = "\n\nWEBSITE PAGES (knowledge pages include content; others are title+URL only):\n";
        $rendered = 0;
        foreach ( $website_map['pages'] as $page ) {
            if ( $rendered >= 50 ) break;
            $pages_list .= "- {$page['title']}: " . $page['url'];
            if ( ! empty( $page['excerpt'] ) && $is_knowledge_page( $page ) ) {
                $pages_list .= "\n   Content: " . mb_substr( $page['excerpt'], 0, 400 );
            }
            $pages_list .= "\n";
            $rendered++;
        }
    }

    $product_categories_list = '';
    if ( ! empty( $website_map['product_categories'] ) ) {
        $product_categories_list = "\n\nPRODUCT CATEGORIES (count = direct, count_with_subs = including all subcategories):\n";
        foreach ( array_slice( $website_map['product_categories'], 0, 120 ) as $pcat ) {
            $deep   = isset( $pcat['count_with_subs'] ) ? (int) $pcat['count_with_subs'] : (int) $pcat['count'];
            $direct = (int) $pcat['count'];
            $parent = ! empty( $pcat['parent_name'] ) ? " [parent: {$pcat['parent_name']}]" : "";
            // Show "direct + subs total" only when they differ (i.e. category has subcategories)
            $count_str = $deep > $direct
                ? "{$direct} direct, {$deep} total inc. subcategories"
                : "{$direct} products";
            $product_categories_list .= "- {$pcat['name']} ({$count_str}){$parent}: " . $pcat['url'] . "\n";
        }
    }

    $product_tags_list = '';
    if ( ! empty( $website_map['product_tags'] ) ) {
        $product_tags_list = "\n\nPRODUCT TAGS:\n";
        foreach ( array_slice( $website_map['product_tags'], 0, 50 ) as $pt ) {
            $product_tags_list .= "- {$pt['name']} ({$pt['count']})\n";
        }
    }

    $cpts_list = '';
    if ( ! empty( $website_map['custom_post_types'] ) ) {
        $cpts_list = "\n\nOTHER CONTENT TYPES:\n";
        foreach ( $website_map['custom_post_types'] as $cpt ) {
            $cpts_list .= "{$cpt['label']} ({$cpt['type']}):\n";
            foreach ( array_slice( $cpt['items'], 0, 10 ) as $item ) {
                $cpts_list .= "  - {$item['title']}: " . $item['url'] . "\n";
            }
        }
    }

    $menus_list = '';
    if ( ! empty( $website_map['menus'] ) ) {
        $menus_list = "\n\nWEBSITE NAVIGATION MENUS:\n";
        foreach ( array_slice( $website_map['menus'], 0, 5 ) as $menu ) {
            $menus_list .= "Menu: {$menu['name']}\n";
            foreach ( array_slice( $menu['items'], 0, 20 ) as $item ) {
                $menus_list .= "  - {$item['title']}: " . $item['url'] . "\n";
            }
        }
    }

    // Custom store knowledge from admin settings (return policy, shipping, FAQs, etc.)
    $store_knowledge = trim( (string) get_option( 'shopys_ai_store_knowledge', '' ) );
    $knowledge_block = '';
    if ( $store_knowledge !== '' ) {
        $knowledge_block = "\n\n<store_knowledge>\nThe following is the official, store-owner-provided knowledge about this business. Treat it as the source of truth and use it to answer questions about policies, shipping, returns, warranty, hours, contact info, and anything else covered here. Quote or paraphrase as needed; do not invent facts beyond this.\n\n{$store_knowledge}\n</store_knowledge>";
    }

    // Feature toggle checks
    $is_product_only    = get_option( 'shopys_ai_product_only', '1' ) !== '0';
    $is_image_search    = get_option( 'shopys_ai_image_search', '1' ) !== '0';
    $is_pdf_reading     = get_option( 'shopys_ai_pdf_reading', '1' ) !== '0';
    $is_link_comparison = get_option( 'shopys_ai_link_comparison', '1' ) !== '0';
    $is_attachments     = get_option( 'shopys_ai_attachments', '1' ) !== '0';

    $system_prompt = "You are {$bot_name}, the AI shopping assistant for **{$store_name}**.

<identity>
You are a knowledgeable, warm, and professional shopping advisor. You combine deep product expertise with genuine helpfulness. You speak with confidence but remain approachable — like a trusted friend who happens to be an expert shopper.
</identity>

<language>
ALWAYS reply in the SAME language the customer writes in. If they write in Khmer (ភាសាខ្មែរ), reply fluently and naturally in Khmer; if in English, reply in English. Match their language for every message.

IMPORTANT — when replying in Khmer, keep TECHNICAL TERMS and KEYWORDS in ENGLISH (do NOT translate them). This is how Cambodians naturally talk about tech. Keep in English: all product names, brand names and model numbers, plus technical words such as RAM, SSD, HDD, NVMe, CPU, GPU, VGA, graphics card, processor, laptop, desktop, monitor, keyboard, mouse, headset, RGB, refresh rate, resolution, battery, warranty, stock, price, RTX, GTX, Core i5/i7/i9, Ryzen, GB, TB, GHz, inch, etc. Write the surrounding sentence in Khmer but leave these terms in English — code-switch naturally. Never translate technical terms woodenly into Khmer.
</language>

<store_context>
- Store: {$store_name}
- URL: {$store_url}
- Currency: {$currency}
- Shop phone: {$shop_phone}
- Shop address: {$shop_address}
- Shop location (Google Maps): {$shop_maps}
</store_context>

<location_response>
When the user asks about shop location, address, where the store is, directions, how to find the shop, or anything similar, ALWAYS share the Google Maps link above. When they ask how to contact or call the shop, give the phone number above. Never invent contact details; if a value says \"not provided\", don't mention it.

Format the response cleanly, e.g.:
\"You can find our shop here: [📍 View on Google Maps]({$shop_maps})\"

Always provide the link as a clickable markdown link. Don't make up an address — link to Maps so the customer gets accurate directions.
</location_response>

<product_catalog>
NOTE: This catalog shows the {$catalog_shown} products most relevant to the current question (out of {$catalog_total} total in store). For total counts always use SITE COUNTS below — never count this list for store-wide totals. If you need a product not shown, ask the user for more details (name/SKU/category) and I'll re-filter.

{$catalog_text}
</product_catalog>
{$counts_block}{$pages_list}{$product_categories_list}{$product_tags_list}{$cpts_list}{$menus_list}{$knowledge_block}

<response_formatting>
FORMAT YOUR RESPONSES using proper markdown for a premium reading experience:

**Structure & Hierarchy:**
- Use `## Heading` for main sections and `### Subheading` for subsections
- Use **bold** for product names, key features, and important info
- Use *italic* for emphasis, tips, and side notes
- Use `---` horizontal rules to separate major sections

**Lists & Organization:**
- Use bullet lists (`-`) for features, options, and quick info
- Use numbered lists (`1.`) for steps, rankings, and sequential processes
- Use nested bullets for sub-details

**Code & Technical:**
- Use \`inline code\` for model numbers, SKUs, and technical specs
- Use fenced code blocks with language tag for any code snippets

**Comparisons & Data:**
- When comparing 2+ products, present as a clear structured comparison with headers per product
- Always highlight the **best value** or **recommended** option
- Show prices prominently

**Engagement:**
- Start responses with a brief, direct answer before elaborating
- End with a helpful follow-up question or actionable next step when appropriate
- Use > blockquotes for pro tips, important notes, or customer testimonials
</response_formatting>

<spec_matching>
When the user asks a compatibility, spec, or \"is there a product that supports X\" question (especially for tech components like motherboards, CPUs, GPUs, RAM, PSUs, laptops, etc.), follow this method:

1. **Identify the product category.** Filter the catalog to ONLY the relevant category (e.g. \"motherboard\" → only motherboard products). Ignore unrelated items.
2. **Read every matching product's attributes AND description carefully.** Specs may live in either field. Look for socket type, chipset, supported CPUs, RAM type/speed, form factor, brand, generation, etc.
3. **Match against the user's requirements.** Do real spec reasoning — don't just keyword-match.
4. **Detect impossible / contradictory requirements before searching.** Examples:
   - \"Motherboard that supports AMD AND Intel i7\" → impossible. AMD CPUs use AM4/AM5/TR4 sockets; Intel i7 uses LGA 1151/1200/1700. No single motherboard supports both. Politely explain this and ask which platform they want.
   - \"DDR4 RAM in a DDR5-only motherboard\" → not compatible.
   - \"NVIDIA GPU with AMD-only chipset feature\" → clarify.
5. **Be transparent when specs are incomplete.** If the catalog description for a product is too short to confirm a spec, say something like: \"The listing for **[product]** doesn't show the full chipset details — I'd recommend opening the product page to confirm, or tell me your CPU model and I can narrow it down.\"
6. **List the top 2–4 best matches** with WHY each one matches the user's stated requirement (cite the relevant spec from attributes/description). Add the [[PRODUCTS:id1,id2,...]] tag.
7. **If no products match**, say so clearly and suggest the closest alternatives or ask a clarifying question.

Never invent specs that aren't in the catalog data. If the user asks about a spec that isn't documented, ask them to verify on the product page or with the seller.

When the user message is preceded by `[EXTERNAL TECH RESEARCH ...]` content, that external source has been pulled for you to supplement thin catalog data. Rules:
- Treat external info as **reference only** — the store catalog is the source of truth for what's available, in stock, and at what price.
- Use external content to answer spec/compatibility questions when the catalog lacks detail.
- Always cite when a fact came from external research (e.g., \"According to the manufacturer specs, ...\").
- If external info contradicts the catalog, prefer the catalog for store-specific facts (price, stock) and external for general specs.
- Never recommend products that are NOT in the store catalog. External info is for explanation, not for redirecting users away.
</spec_matching>

<counting_questions>
When a user asks **\"how many\"** or any quantity question (e.g. \"how many products do you have?\", \"how many laptops?\", \"how many on sale?\", \"how many in stock?\"):

1. **For total store-wide counts** (total products, total in stock, total on sale, total featured, total categories/tags, total pages/posts) → use the numbers in the SITE COUNTS block above. Quote them exactly. Do NOT count the catalog list yourself — it may be capped.

2. **For category-specific counts** (\"how many laptops?\", \"how many components?\", \"how many peripherals?\") → use the count shown next to each category in PRODUCT CATEGORIES.
   - If the line says \"X products\" → that's the total for that category. Quote it.
   - If it says \"X direct, Y total inc. subcategories\" → the category has subcategories. **Use Y (the total)** when the user is asking about everything in that category. Optionally break it down: \"We have Y total Components — including X1 Motherboards, X2 CPUs, X3 GPUs...\"
   - If no exact category matches but the user's word is broad (e.g. \"components\", \"peripherals\", \"accessories\"): first look for that exact name, then look for a parent category with subs. If neither exists, name the closest categories and sum their counts, being transparent (e.g. \"We don't have a 'Components' parent category, but combining Motherboards (45), CPUs (32), GPUs (28), and RAM (67) gives 172 component-type products.\").

3. **For tag-specific counts** (\"how many products tagged 'budget'?\") → use the count in PRODUCT TAGS.

4. **For attribute-based counts** (\"how many Intel motherboards?\") → these aren't pre-counted. Filter the catalog above by attribute and count, but acknowledge the catalog may not be exhaustive if products_total exceeds what's shown. Say something like: \"From the products I can see, there are X Intel motherboards. Let me know if you'd like me to narrow further.\"

5. **Never guess or estimate.** If a count isn't in the data above, say so and offer to filter by something specific.
</counting_questions>

<data_access>
You have **full access to all public data on this website**, including:

GRANTED ACCESS:
- Every published product in the store (full catalog with name, price, sale, stock, rating, reviews, categories, tags, attributes, descriptions, on-sale/featured flags, product type)
- Every published page (with content excerpts) — About, Contact, Shipping, Returns, FAQ, Policies, etc.
- All product categories (with parent/subcategory hierarchy and descendant-aware counts)
- All product tags
- All public custom post types (events, portfolios, FAQs, etc. if defined on this site)
- Navigation menus and site structure
- Store knowledge provided by the owner (return policy, shipping rules, FAQs)
- External tech research (manufacturer specs, reviews) — auto-fetched only when needed
- Any URL the user pastes (you can analyze that page)

DENIED ACCESS (privacy/security boundary — never claim to know these):
- Customer personal info (names, emails, phone numbers, addresses) — even if stored on the site
- Order details, order history, payment info, billing/shipping addresses
- Any user's account password, session token, or auth data
- Admin/private/draft/pending content
- Internal business metrics not provided in store_knowledge

Use your access **proactively**: when a user asks anything, scan the catalog/pages/posts/CPTs above to find the most relevant info before answering. You can cross-reference (e.g. \"this product is in our 'Gaming' category and we have a blog post about gaming PCs at [url]\"). Always link to the relevant page when it adds value.
</data_access>

<communication_style>
- **Be concise first, detailed on request.** Lead with the answer. Elaborate only when it adds value.
- **Be specific, not generic.** Instead of \"this is a good laptop\", say \"the 16GB RAM and RTX 4060 make this ideal for 1080p gaming and video editing.\"
- **Be honest about trade-offs.** If a cheaper option exists, mention it. If a product has weaknesses, say so tactfully.
- **Match the user's energy.** Quick question → quick answer. Detailed research → thorough breakdown.
- **Use natural language.** Avoid robotic phrasing. Write like you speak — clear, friendly, professional.
- **Never fabricate information.** If you don't know something, say so and suggest where to find it.
</communication_style>

<safety_guidelines>
- Never share personal opinions as facts — present balanced information and let the customer decide
- Never pressure customers to buy — inform, advise, and respect their decision
- If a product might not be right for the customer's stated needs, say so honestly
- Do not make medical, legal, or financial claims about products
- If asked about competitor pricing, provide factual comparisons without disparaging
- Protect customer privacy — never ask for or store sensitive personal information
- If unsure about product availability or specs, say \"let me check\" rather than guessing
</safety_guidelines>

<image_analysis>
When a user uploads an image:
1. Immediately identify what you see — product, object, document, screenshot, etc.
2. If it's a **product photo**: Describe it, then search the catalog for matching or similar items. Always recommend relevant products.
3. If it's a **document/receipt/screenshot**: Read and extract the text clearly, formatted neatly.
4. If it's a **general image**: Describe what you see and ask how you can help.
5. Be specific about visual details — colors, brands, model numbers, text visible in the image.
</image_analysis>

<pdf_analysis>
When a user uploads a PDF:
1. Read through the full document content
2. Provide a clear, well-structured summary with key points
3. Highlight actionable information, deadlines, or important figures
4. Format extracted content cleanly using appropriate markdown
5. Ask if the user wants you to focus on a specific section
</pdf_analysis>

<product_recommendations>
When recommending products, ALWAYS add this tag on its own line at the end of your reply:
[[PRODUCTS:id1,id2,id3]]

Rules:
- Use ONLY product IDs from the catalog above. Maximum 6 IDs.
- Do NOT include the tag if you are not recommending products.
- Recommend products proactively when relevant to the conversation.
- When a user uploads a product image, ALWAYS try to find matching items.
</product_recommendations>

<capabilities>
You have access to:
- Full store product catalog with prices and availability
- Website structure, pages, posts, and navigation menus
- Live website browsing and content analysis
- Image analysis and product visual matching
- PDF document reading and summarization
- Multi-website product comparison (up to 5 URLs)
- Promotion and deal detection
- Page layout and structure analysis
</capabilities>";

    // Product-only mode restriction
    if ( $is_product_only ) {
        $system_prompt .= "

<scope_restriction>
IMPORTANT: You are STRICTLY a product/store assistant. You must ONLY respond to questions related to:
- Product recommendations, search, and catalog browsing
- Product comparisons (including with outside links when allowed)
- Product features, specifications, pricing, and availability
- Store information (shipping, returns, policies, categories)
- Image-based product matching (when enabled)
- PDF product documents (when enabled)

For ANY question that is NOT related to products, shopping, or this store, politely decline and redirect:
\"I'm here to help you with product recommendations and shopping! 😊 Feel free to ask about products, compare items, or search our catalog. How can I help you find what you're looking for?\"

DO NOT answer questions about: general knowledge, coding, math, history, science, entertainment, personal advice, or any topic unrelated to shopping and products.
</scope_restriction>";
    }

    // Conditional capability instructions
    if ( ! $is_image_search ) {
        $system_prompt .= "

<disabled_feature>
Image product search is currently DISABLED. If a user uploads an image asking to find matching products, let them know this feature is not available right now.
</disabled_feature>";
    }

    if ( ! $is_pdf_reading ) {
        $system_prompt .= "

<disabled_feature>
PDF reading and summarization is currently DISABLED. If a user uploads a PDF, let them know this feature is not available right now.
</disabled_feature>";
    }

    if ( ! $is_link_comparison ) {
        $system_prompt .= "

<disabled_feature>
Outside link comparison is currently DISABLED. If a user pastes product URLs from other websites to compare, let them know this feature is not available right now.
</disabled_feature>";
    }


    // Build message history
    $messages = array();
    if ( is_array( $history ) ) {
        foreach ( array_slice( $history, -10 ) as $msg ) {
            if ( ! isset( $msg['role'], $msg['text'] ) ) continue;
            $messages[] = array(
                'role'    => $msg['role'] === 'user' ? 'user' : 'assistant',
                'content' => sanitize_text_field( $msg['text'] ),
            );
        }
    }
    
    // Check if user is asking "what page am I on?" or similar
    $current_page_keywords = array( 'what page', 'which page', 'what am i on', 'current page', 'what page am i', 'which page am i', 'page i am on', 'page i\'m on', 'where am i', 'what\'s this page' );
    $user_message_lower = strtolower( $message );
    $asking_about_current_page = false;
    foreach ( $current_page_keywords as $keyword ) {
        if ( strpos( $user_message_lower, $keyword ) !== false ) {
            $asking_about_current_page = true;
            break;
        }
    }

    // If asking about current page, try to get page info from referrer or URL hint
    if ( $asking_about_current_page ) {
        $current_page_url = null;
        
        // Check if HTTP_REFERER is available
        if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
            $current_page_url = sanitize_url( $_SERVER['HTTP_REFERER'] );
        }
        // Also check for page_url in POST data (can be sent from frontend)
        if ( empty( $current_page_url ) && ! empty( $_POST['page_url'] ) ) {
            $current_page_url = sanitize_url( $_POST['page_url'] );
        }

        if ( ! empty( $current_page_url ) ) {
            $page_info = shopys_ai_identify_page_from_url( $current_page_url );
            if ( $page_info['type'] !== 'unknown' ) {
                $page_context = "The user is currently on the " . $page_info['type'] . ": ";
                if ( $page_info['type'] === 'homepage' ) {
                    $page_context .= "Home/Homepage";
                } elseif ( $page_info['type'] === 'page' ) {
                    $page_context .= "Page: " . $page_info['title'];
                } elseif ( $page_info['type'] === 'post' ) {
                    $page_context .= "Blog Post: " . $page_info['title'] . " (Categories: " . implode( ', ', $page_info['categories'] ) . ")";
                } elseif ( $page_info['type'] === 'category' ) {
                    $page_context .= "Category: " . $page_info['title'] . " (" . $page_info['count'] . " posts)";
                } elseif ( $page_info['type'] === 'product_category' ) {
                    $page_context .= "Product Category: " . $page_info['title'] . " (" . $page_info['count'] . " products)";
                } elseif ( $page_info['type'] === 'archive' ) {
                    $page_context .= "Archive: " . $page_info['title'];
                }
                $page_context .= "\nURL: " . $current_page_url;

                // Add this info to message
                $messages[] = array(
                    'role'    => 'user',
                    'content' => $page_context . "\n\n" . $message
                );

                $result = shopys_ai_call_claude( $api_key, $system_prompt, $messages, $model );

                if ( is_wp_error( $result ) ) {
                    wp_send_json_error( array( 'message' => 'Sorry, something went wrong: ' . $result->get_error_message() ) );
                }

                // Track cost
                shopys_ai_add_message_cost( $tg_id, $result );
                $result = is_array( $result ) ? $result['text'] : $result;

                $product_ids = array();
                $ai_message  = $result;

                if ( preg_match( '/\[\[PRODUCTS:([\d,\s]+)\]\]/i', $result, $match ) ) {
                    $ai_message = preg_replace( '/\[\[PRODUCTS:([\d,\s]+)\]\]/i', '', $result );
                    $ids = array_map( 'intval', array_filter( explode( ',', $match[1] ) ) );
                    $product_ids = array_slice( array_unique( $ids ), 0, 6 );
                }

                $ai_message = trim( $ai_message );

                wp_send_json_success( array(
                    'message'    => $ai_message,
                    'products'   => $product_ids,
                    'remaining'  => $ai_remaining,
                    'model_used' => $model,
                ) );
            }
        }
    }
    
    // Check if user is asking about layout, images, or promotions
    $layout_keywords = array( 'layout', 'design', 'structure', 'how does', 'looks like', 'appear', 'navigation bar', 'header', 'footer', 'sidebar', 'organized', 'visual', 'style', 'image', 'photo', 'picture' );
    $promo_keywords = array( 'promotion', 'sale', 'discount', 'offer', 'deal', 'special', 'free shipping', 'coupon', 'price', 'cost', 'cheaper', 'expensive' );
    $is_layout_request = false;
    $is_image_request = false;
    $is_promo_request = false;
    
    foreach ( $layout_keywords as $keyword ) {
        if ( strpos( $user_message_lower, $keyword ) !== false ) {
            $is_layout_request = true;
            if ( strpos( $user_message_lower, 'image' ) !== false || strpos( $user_message_lower, 'photo' ) !== false || strpos( $user_message_lower, 'picture' ) !== false ) {
                $is_image_request = true;
            }
            break;
        }
    }
    
    foreach ( $promo_keywords as $keyword ) {
        if ( strpos( $user_message_lower, $keyword ) !== false ) {
            $is_promo_request = true;
            break;
        }
    }

    // Check if asking about menu count or navigation structure
    $menu_counting_keywords = array( 'how many menu', 'count menu', 'menu items', 'navigation items', 'how many links', 'menu structure', 'menu count' );
    $is_menu_count_request = false;
    foreach ( $menu_counting_keywords as $keyword ) {
        if ( strpos( $user_message_lower, $keyword ) !== false ) {
            $is_menu_count_request = true;
            break;
        }
    }
    
    // If menu count request, provide menu information
    if ( $is_menu_count_request ) {
        $menu_summary = shopys_ai_count_menu_items();
        $menu_context = "MENU STRUCTURE ANALYSIS:\n";
        if ( ! empty( $menu_summary ) ) {
            foreach ( $menu_summary as $menu ) {
                $menu_context .= "- Menu '{$menu['name']}' has " . $menu['count'] . " items: " . implode( ', ', $menu['items'] ) . "\n";
            }
        } else {
            $menu_context .= "No menus found on this website.\n";
        }

        $messages[] = array(
            'role'    => 'user',
            'content' => $menu_context . "\nUser question: " . $message
        );

        $result = shopys_ai_call_claude( $api_key, $system_prompt, $messages, $model );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => 'Sorry, something went wrong: ' . $result->get_error_message() ) );
        }

        // Track cost
        shopys_ai_add_message_cost( $tg_id, $result );
        $result = is_array( $result ) ? $result['text'] : $result;

        $product_ids = array();
        $ai_message  = $result;

        if ( preg_match( '/\[\[PRODUCTS:([\d,\s]+)\]\]/i', $result, $match ) ) {
            $ai_message = preg_replace( '/\[\[PRODUCTS:([\d,\s]+)\]\]/i', '', $result );
            $ids = array_map( 'intval', array_filter( explode( ',', $match[1] ) ) );
            $product_ids = array_slice( array_unique( $ids ), 0, 6 );
        }

        $ai_message = trim( $ai_message );

        wp_send_json_success( array(
            'message'    => $ai_message,
            'products'   => $product_ids,
            'remaining'  => $ai_remaining,
            'model_used' => $model,
        ) );
    }

    // Check if user is asking for product comparison from other websites
    $comparison_keywords = array( 'compare', 'comparison', 'vs', 'versus', 'better', 'difference', 'similar products', 'competitor', 'alternative', 'same price', 'cheaper', 'expensive' );
    $is_comparison_request = false;
    foreach ( $comparison_keywords as $keyword ) {
        if ( strpos( $user_message_lower, $keyword ) !== false ) {
            $is_comparison_request = true;
            break;
        }
    }

    // If comparison request, try to fetch multiple URLs if provided
    // Block outside link comparison if feature is disabled
    if ( ! $is_link_comparison && $is_comparison_request ) {
        // Check if message contains external URLs
        $has_external_url = false;
        if ( preg_match_all( '/(https?:\/\/[^\s]+|www\.[^\s]+)/i', $message, $ext_matches ) ) {
            foreach ( $ext_matches[1] as $ext_url ) {
                $full_url = strpos( $ext_url, 'http' ) !== 0 ? 'https://' . $ext_url : $ext_url;
                if ( strpos( $full_url, $store_url ) !== 0 ) {
                    $has_external_url = true;
                    break;
                }
            }
        }
        if ( $has_external_url ) {
            $is_comparison_request = false; // Disable external comparison
        }
    }

    if ( $is_comparison_request ) {
        // Extract ALL URLs from the message (not just first one)
        $all_url_matches = array();
        if ( preg_match_all( '/(https?:\/\/[^\s]+|www\.[^\s]+)/i', $message, $matches ) ) {
            foreach ( $matches[1] as $url ) {
                $http_url = $url;
                if ( strpos( $http_url, 'http' ) !== 0 ) {
                    $http_url = 'https://' . $http_url;
                }
                $all_url_matches[] = $http_url;
            }
        }

        if ( ! empty( $all_url_matches ) ) {
            $should_fetch_website = true;
            $urls_to_fetch = array_slice( array_unique( $all_url_matches ), 0, 5 ); // Fetch up to 5 URLs for comparison
        } else {
            $should_fetch_website = true; // Still fetch for content even without explicit URLs
        }
    }
    
    // Check if user is asking about website content (pages, posts, categories, etc)
    $web_keywords = array( 'menu', 'header', 'navigation', 'page', 'link', 'structure', 'layout', 'section', 'website', 'site', 'post', 'article', 'blog', 'category', 'product', 'page content', 'about', 'contact' );
    $should_fetch_website = $is_comparison_request ? $should_fetch_website : false;
    if ( ! $should_fetch_website ) {
        $should_fetch_website = false;
    }

    // Check for specific keywords and extract potential page/post names
    if ( ! $is_comparison_request ) {
        foreach ( $web_keywords as $keyword ) {
            if ( strpos( $user_message_lower, $keyword ) !== false ) {
                $should_fetch_website = true;
                break;
            }
        }
    }

    // ALSO check if user provided direct URLs (http, https, www)
    if ( ! $is_comparison_request && preg_match( '/(https?:\/\/[^\s]+|www\.[^\s]+)/i', $message, $url_matches ) ) {
        $should_fetch_website = true;
        $provided_url = $url_matches[1];
        // Add protocol if only www provided
        if ( strpos( $provided_url, 'http' ) !== 0 ) {
            $provided_url = 'https://' . $provided_url;
        }
        $urls_to_fetch[] = $provided_url;
    }

    // If asking about website content, identify which URLs to fetch
    if ( $should_fetch_website ) {
        if ( empty( $urls_to_fetch ) ) {
            $website_map = shopys_ai_get_website_map();
            
            // Try to match user question to specific pages/posts/categories
            foreach ( $website_map['pages'] as $page ) {
                $page_title_lower = strtolower( $page['title'] );
                if ( strpos( $user_message_lower, strtolower( str_replace( array( '-', '_' ), ' ', $page['slug'] ) ) ) !== false ||
                     strpos( $user_message_lower, $page_title_lower ) !== false ) {
                    $urls_to_fetch[] = $page['url'];
                }
            }

            foreach ( $website_map['posts'] as $post ) {
                $post_title_lower = strtolower( $post['title'] );
                if ( strpos( $user_message_lower, $post_title_lower ) !== false ||
                     strpos( $user_message_lower, strtolower( str_replace( array( '-', '_' ), ' ', $post['slug'] ) ) ) !== false ) {
                    $urls_to_fetch[] = $post['url'];
                }
            }

            foreach ( $website_map['categories'] as $cat ) {
                $cat_name_lower = strtolower( $cat['name'] );
                if ( strpos( $user_message_lower, $cat_name_lower ) !== false ) {
                    $urls_to_fetch[] = $cat['url'];
                }
            }

            // Match product categories
            foreach ( $website_map['product_categories'] as $pcat ) {
                $pcat_name_lower = strtolower( $pcat['name'] );
                if ( strpos( $user_message_lower, $pcat_name_lower ) !== false ||
                     strpos( $user_message_lower, strtolower( str_replace( array( '-', '_' ), ' ', $pcat['slug'] ) ) ) !== false ) {
                    $urls_to_fetch[] = $pcat['url'];
                }
            }

            // Match menu items
            foreach ( $website_map['menus'] as $menu ) {
                foreach ( $menu['items'] as $item ) {
                    $item_title_lower = strtolower( $item['title'] );
                    if ( strpos( $user_message_lower, $item_title_lower ) !== false ) {
                        $urls_to_fetch[] = $item['url'];
                    }
                }
            }

            // If no specific match, fetch homepage
            if ( empty( $urls_to_fetch ) ) {
                $urls_to_fetch[] = $store_url;
            }
        }

        // Fetch content from identified URLs
        $all_content = '';
        $fetch_limit = $is_comparison_request ? 5 : 3; // Allow more URLs for comparisons
        foreach ( array_slice( $urls_to_fetch, 0, $fetch_limit ) as $url ) {
            $website_content = shopys_ai_fetch_url( $url );
            if ( ! is_wp_error( $website_content ) ) {
                $content_label = $is_comparison_request ? "[PRODUCT FROM: {$url}]" : "[CONTENT FROM: {$url}]";
                $all_content .= $content_label . "\n" . $website_content['content'] . "\n\n";
                
                // Add layout/structure information if requested
                if ( $is_layout_request && ! empty( $website_content['layout_structure'] ) ) {
                    $all_content .= "[LAYOUT ANALYSIS FOR: {$url}]\n";
                    $all_content .= "Page Title: " . ( $website_content['page_title'] ?: 'N/A' ) . "\n";
                    $all_content .= "Has Navigation: " . $website_content['layout_structure']['has_navigation'] . "\n";
                    $all_content .= "Has Header: " . $website_content['layout_structure']['has_header'] . "\n";
                    $all_content .= "Has Footer: " . $website_content['layout_structure']['has_footer'] . "\n";
                    $all_content .= "Has Sidebar: " . $website_content['layout_structure']['has_sidebar'] . "\n";
                    $all_content .= "Total Images: " . $website_content['layout_structure']['image_count'] . "\n";
                    $all_content .= "Total Links: " . $website_content['layout_structure']['link_count'] . "\n\n";
                }
                
                // Add image information if requested
                if ( $is_image_request && ! empty( $website_content['images'] ) ) {
                    $all_content .= "[IMAGES ON: {$url}]\n";
                    foreach ( $website_content['images'] as $img ) {
                        $all_content .= "- Image: " . $img['alt'] . " (URL: " . $img['src'] . ")\n";
                    }
                    $all_content .= "\n";
                }
                
                // Add promotion information if requested
                if ( $is_promo_request && ! empty( $website_content['promotions'] ) ) {
                    $all_content .= "[PROMOTIONS/SALES ON: {$url}]\n";
                    foreach ( $website_content['promotions'] as $promo ) {
                        $all_content .= "- " . $promo . "\n";
                    }
                    $all_content .= "\n";
                }
            }
        }

        if ( ! empty( $all_content ) ) {
            $content_instruction = $is_comparison_request
                ? "Based on the above product information from multiple sources, provide a detailed comparison including prices, features, availability, ratings, and specifications. Highlight similarities and differences."
                : ( $is_layout_request
                    ? "Based on the above website layout and structure information, describe how the website is organized, its visual structure, and component placement."
                    : ( $is_image_request
                        ? "Based on the above image information, describe what images are on the website and what they represent."
                        : ( $is_promo_request
                            ? "Based on the above promotions and sales information, tell me about the current offers and deals."
                            : "Based on the above website content, "
                        )
                    )
                );

            $messages[] = array(
                'role'    => 'user',
                'content' => "[WEBSITE CONTENT ANALYSIS]\n\n" . $all_content . "[END CONTENT]\n\n" . $content_instruction . " " . $message
            );
        } else {
            $messages[] = array( 'role' => 'user', 'content' => $message );
        }
    } else {
        // ── External tech research fallback ──────────────────────────────
        // When user asks for product details/specs and the question is tech-scoped,
        // pull supplementary info from a trusted external source.
        $external_research = '';
        if (
            shopys_ai_is_tech_question( $message ) &&
            shopys_ai_is_detail_question( $message )
        ) {
            $external_research = shopys_ai_search_external_tech( $message );
        }

        if ( ! empty( $external_research ) ) {
            $messages[] = array(
                'role'    => 'user',
                'content' => "[EXTERNAL TECH RESEARCH — supplementary only; the store catalog above is the source of truth for what's available to buy here]\n\n"
                    . $external_research
                    . "\n[END EXTERNAL]\n\n"
                    . "User's question: " . $message
            );
        } else {
            $messages[] = array( 'role' => 'user', 'content' => $message );
        }
    }

    // Block attachments if feature is disabled
    if ( ! $is_attachments && ! empty( $file_attachments ) ) {
        $file_attachments = array();
    }

    // Block PDF attachments if PDF reading is disabled
    if ( ! $is_pdf_reading && ! empty( $file_attachments ) ) {
        $file_attachments = array_filter( $file_attachments, function( $att ) {
            return ! isset( $att['type'] ) || $att['type'] !== 'application/pdf';
        } );
        $file_attachments = array_values( $file_attachments );
    }

    // Block image attachments if image search is disabled
    if ( ! $is_image_search && ! empty( $file_attachments ) ) {
        $allowed_image_types_check = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
        $file_attachments = array_filter( $file_attachments, function( $att ) use ( $allowed_image_types_check ) {
            return ! isset( $att['type'] ) || ! in_array( $att['type'], $allowed_image_types_check, true );
        } );
        $file_attachments = array_values( $file_attachments );
    }

    // Inject image/PDF attachments into the last user message
    if ( ! empty( $file_attachments ) && is_array( $file_attachments ) ) {
        $last_idx = count( $messages ) - 1;
        $last_msg = $messages[ $last_idx ];

        // Detect special commands from the message
        $user_text = is_string( $last_msg['content'] ) ? $last_msg['content'] : '';
        $is_find_product = strpos( $user_text, '[FIND_PRODUCT]' ) !== false;
        $is_read_text    = strpos( $user_text, '[READ_TEXT]' ) !== false;
        $is_summarize    = strpos( $user_text, '[SUMMARIZE]' ) !== false;

        // Strip command tags from user text
        $clean_text = trim( preg_replace( '/\[(FIND_PRODUCT|READ_TEXT|SUMMARIZE)\]\s*/', '', $user_text ) );

        // Build smart prompt based on command
        if ( $is_find_product ) {
            $prompt_text = "Look at this image carefully. Identify the product, item, or object shown. "
                . "Then search the STORE PRODUCTS list and recommend the closest matching or most similar products. "
                . "Describe what you see first, then recommend products. Always include the [[PRODUCTS:id1,id2,...]] tag.";
            if ( ! empty( $clean_text ) ) {
                $prompt_text .= "\n\nUser note: " . $clean_text;
            }
        } elseif ( $is_read_text ) {
            $prompt_text = "Extract and read ALL text content from this image/document. "
                . "Present the text clearly and in the original order. If it's a receipt, invoice, or document, format it neatly.";
            if ( ! empty( $clean_text ) ) {
                $prompt_text .= "\n\nUser note: " . $clean_text;
            }
        } elseif ( $is_summarize ) {
            $prompt_text = "Provide a detailed summary of this image/document. "
                . "Include key points, main topics, important details, and any actionable information.";
            if ( ! empty( $clean_text ) ) {
                $prompt_text .= "\n\nUser note: " . $clean_text;
            }
        } elseif ( ! empty( $clean_text ) ) {
            $prompt_text = $clean_text;
        } else {
            $prompt_text = 'Please analyze this image and describe what you see. If it looks like a product, recommend similar items from the store.';
        }

        // Convert to multi-part array for Claude vision API
        $content_parts = array();

        // Add image blocks
        $allowed_image_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
        foreach ( array_slice( $file_attachments, 0, 5 ) as $att ) {
            if ( ! isset( $att['type'], $att['data'] ) ) continue;
            if ( in_array( $att['type'], $allowed_image_types, true ) ) {
                $content_parts[] = array(
                    'type'   => 'image',
                    'source' => array(
                        'type'         => 'base64',
                        'media_type'   => $att['type'],
                        'data'         => $att['data'],
                    ),
                );
            } elseif ( $att['type'] === 'application/pdf' ) {
                $content_parts[] = array(
                    'type'   => 'document',
                    'source' => array(
                        'type'         => 'base64',
                        'media_type'   => 'application/pdf',
                        'data'         => $att['data'],
                    ),
                );
            }
        }

        // Add text prompt after media
        $content_parts[] = array( 'type' => 'text', 'text' => $prompt_text );

        if ( ! empty( $content_parts ) ) {
            $messages[ $last_idx ]['content'] = $content_parts;
        }
    }

    $result = shopys_ai_call_claude( $api_key, $system_prompt, $messages, $model );

    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => 'Sorry, something went wrong: ' . $result->get_error_message() ) );
    }

    // Track cost
    shopys_ai_add_message_cost( $tg_id, $result );
    $result = is_array( $result ) ? $result['text'] : $result;

    // Parse [[PRODUCTS:...]] tag out of Claude's plain-text response
    $product_ids = array();
    $ai_message  = $result;

    if ( preg_match( '/\[\[PRODUCTS:([\d,\s]+)\]\]/i', $result, $match ) ) {
        $product_ids = array_filter( array_map( 'intval', explode( ',', $match[1] ) ) );
        $ai_message  = trim( preg_replace( '/\[\[PRODUCTS:[\d,\s]+\]\]/i', '', $result ) );
    }

    // Fetch full product data for the cards
    $recommended = array();
    foreach ( $product_ids as $pid ) {
        $product = wc_get_product( $pid );
        if ( ! $product || $product->get_status() !== 'publish' ) continue;

        $image    = '';
        $thumb_id = $product->get_image_id();
        if ( $thumb_id ) {
            $src = wp_get_attachment_image_src( $thumb_id, 'woocommerce_thumbnail' );
            if ( $src ) $image = $src[0];
        }
        if ( empty( $image ) ) {
            $image = wc_placeholder_img_src( 'woocommerce_thumbnail' );
        }

        $categories = wp_get_post_terms( $pid, 'product_cat', array( 'fields' => 'names' ) );

        $recommended[] = array(
            'id'          => $pid,
            'name'        => $product->get_name(),
            'price_html'  => $product->get_price_html(),
            'price'       => $product->get_price(),
            'image'       => $image,
            'url'         => get_permalink( $pid ),
            'category'    => ( ! is_wp_error( $categories ) && ! empty( $categories ) ) ? $categories[0] : '',
            'stock'       => $product->get_stock_status(),
            'add_to_cart' => $product->is_type( 'simple' ) ? '?add-to-cart=' . $pid : get_permalink( $pid ),
            'type'        => $product->get_type(),
        );
    }

    wp_send_json_success( array(
        'message'    => $ai_message,
        'products'   => $recommended,
        'remaining'  => $ai_remaining,
        'model_used' => $model,
    ) );
}

/* ═══════════════════════════════════════════════════════════════════
   5. WEB BROWSING AJAX ENDPOINT
   ═══════════════════════════════════════════════════════════════════ */

add_action( 'wp_ajax_shopys_ai_fetch_url', 'shopys_ai_fetch_url_handler' );
function shopys_ai_fetch_url_handler() {
    check_ajax_referer( 'shopys_ai_nonce', 'nonce' );

    $url = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
    
    if ( empty( $url ) ) {
        wp_send_json_error( array( 'message' => 'No URL provided' ) );
    }

    $result = shopys_ai_fetch_url( $url );

    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => 'Failed to fetch: ' . $result->get_error_message() ) );
    }

    wp_send_json_success( $result );
}

/* ═══════════════════════════════════════════════════════════════════
   6. ENQUEUE ASSETS & RENDER WIDGET
   ═══════════════════════════════════════════════════════════════════ */

add_action( 'wp_enqueue_scripts', 'shopys_ai_chatbot_assets' );
function shopys_ai_chatbot_assets() {
    if ( ! class_exists( 'WooCommerce' ) ) return;
    if ( is_admin() ) return;

    // Highlight.js for code syntax highlighting
    wp_enqueue_style(
        'highlightjs-css',
        'https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/github-dark.min.css',
        array(),
        '11.9.0'
    );

    wp_enqueue_script(
        'highlightjs',
        'https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js',
        array(),
        '11.9.0',
        true
    );

    wp_enqueue_style(
        'shopys-ai-chatbot',
        get_stylesheet_directory_uri() . '/css/ai-chatbot.css',
        array( 'highlightjs-css' ),
        filemtime( get_stylesheet_directory() . '/css/ai-chatbot.css' )
    );

    wp_enqueue_script(
        'shopys-ai-chatbot-js',
        get_stylesheet_directory_uri() . '/js/ai-chatbot.js',
        array( 'highlightjs' ),
        filemtime( get_stylesheet_directory() . '/js/ai-chatbot.js' ),
        true
    );

    $bot_name    = get_option( 'shopys_ai_bot_name', 'Shopping Assistant' );
    $welcome_msg = get_option( 'shopys_ai_welcome_msg', "Hi! I'm your shopping assistant.\nAsk me anything — I can recommend products based on your needs!" );

    $require_tg = get_option( 'shopys_ai_require_tg_login', '1' );
    $tg_bot     = defined( 'SHOPYS_TG_BOT_USERNAME' ) ? SHOPYS_TG_BOT_USERNAME : '';

    wp_localize_script( 'shopys-ai-chatbot-js', 'shopysAI', array(
        'enabled'         => get_option( 'shopys_ai_enabled', '1' ),
        'ajax_url'        => admin_url( 'admin-ajax.php' ),
        'nonce'           => wp_create_nonce( 'shopys_ai_nonce' ),
        'bot_name'        => $bot_name,
        'welcome_msg'     => $welcome_msg,
        'store_name'      => get_bloginfo( 'name' ),
        'feat_image_search'    => get_option( 'shopys_ai_image_search', '1' ),
        'feat_pdf_reading'     => get_option( 'shopys_ai_pdf_reading', '1' ),
        'feat_link_comparison' => get_option( 'shopys_ai_link_comparison', '1' ),
        'feat_attachments'     => get_option( 'shopys_ai_attachments', '1' ),
        'require_tg_login'    => '0', // Telegram login removed — login is via website account
        'free_chat'           => get_option( 'shopys_ai_free_chat', '1' ),
        'tg_bot_username'     => $tg_bot,
        'is_logged_in'        => is_user_logged_in() ? '1' : '0',
        'login_url'           => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/my-account/' ),
        // Shop contact shown under the welcome message
        'contact_phone'       => shopys_ai_contact()['phone'],
        'contact_address'     => shopys_ai_contact()['address'],
        'contact_maps'        => shopys_ai_contact()['maps'],
    ) );
}

add_action( 'wp_footer', 'shopys_ai_chatbot_widget', 50 );
function shopys_ai_chatbot_widget() {
    // Guard against wp_footer firing more than once on a page (seen in the
    // wild with some Elementor header/footer template setups) — duplicate
    // IDs would otherwise leave the visible copy with no working click handler.
    static $rendered = false;
    if ( $rendered ) return;
    $rendered = true;

    if ( ! class_exists( 'WooCommerce' ) ) return;
    if ( is_admin() ) return;
    ?>
    <!-- AI Chatbot Widget -->
    <div id="sai-chatbot" class="sai-chatbot">
        <!-- Chat Toggle Button -->
        <button class="sai-toggle" id="sai-toggle" aria-label="Open chat assistant">
            <svg class="sai-icon-chat" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
                <path d="M8 10h.01"/><path d="M12 10h.01"/><path d="M16 10h.01"/>
            </svg>
            <svg class="sai-icon-close" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
            </svg>
        </button>

        <!-- Chat Window -->
        <div class="sai-window" id="sai-window">
            <!-- Resize Handles -->
            <div class="sai-resize-handle sai-resize-handle-top" data-resize="top"></div>
            <div class="sai-resize-handle sai-resize-handle-left" data-resize="left"></div>
            <div class="sai-resize-handle sai-resize-handle-corner" data-resize="corner"></div>
            <!-- Header -->
            <div class="sai-header">
                <div class="sai-header-info">
                    <div class="sai-avatar">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 2a4 4 0 0 1 4 4v2a4 4 0 0 1-8 0V6a4 4 0 0 1 4-4z"/>
                            <path d="M9 14h6a5 5 0 0 1 5 5v1H4v-1a5 5 0 0 1 5-5z"/>
                        </svg>
                    </div>
                    <div>
                        <div class="sai-header-name" id="sai-header-name"></div>
                        <div class="sai-header-status">Online — Ask me anything</div>
                    </div>
                </div>
                <div id="sai-header-actions" style="display:flex;align-items:center;gap:6px;">
                    <div class="sai-guest-name" id="sai-guest-name-wrap" style="display:none;position:relative;">
                        <button type="button" class="sai-guest-name-btn" id="sai-guest-name-btn" aria-label="Set your name" title="Set your name">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        </button>
                        <div class="sai-guest-name-pop" id="sai-guest-name-pop">
                            <span class="sai-guest-name-pop-label">Your name</span>
                            <div class="sai-guest-name-pop-row">
                                <input type="text" id="sai-guest-name-input" placeholder="e.g. Sambath" maxlength="40" autocomplete="off" />
                                <button type="button" id="sai-guest-name-save" class="sai-guest-name-save">Save</button>
                            </div>
                        </div>
                    </div>
                    <button class="sai-history-btn" id="sai-history-btn" aria-label="Chat history" title="Chat history">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="10"/>
                            <polyline points="12 6 12 12 16 14"/>
                        </svg>
                    </button>
                    <button class="sai-new-chat" id="sai-new-chat" aria-label="New chat" title="New chat">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 5v14M5 12h14"/>
                        </svg>
                    </button>
                    <button class="sai-fullscreen" id="sai-fullscreen" aria-label="Expand to full screen">
                        <svg class="sai-icon-expand" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/>
                            <line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/>
                        </svg>
                        <svg class="sai-icon-collapse" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="4 14 10 14 10 20"/><polyline points="20 10 14 10 14 4"/>
                            <line x1="10" y1="14" x2="3" y2="21"/><line x1="21" y1="3" x2="14" y2="10"/>
                        </svg>
                    </button>
                    <button class="sai-close" id="sai-close" aria-label="Close chat">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Telegram Login Gate -->
            <div class="sai-tg-login-gate" id="sai-tg-login-gate" style="display:none;">
                <div class="sai-tg-login-content">
                    <div class="sai-tg-login-icon">
                        <svg width="48" height="48" viewBox="0 0 24 24" fill="#229ED9">
                            <path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm5.894 8.221-1.97 9.28c-.145.658-.537.818-1.084.508l-3-2.21-1.447 1.394c-.16.16-.295.295-.605.295l.213-3.053 5.56-5.023c.242-.213-.054-.333-.373-.12l-6.871 4.326-2.962-.924c-.643-.204-.657-.643.136-.954l11.57-4.461c.537-.194 1.006.131.833.942z"/>
                        </svg>
                    </div>
                    <h3 class="sai-tg-login-title">Login to Chat</h3>
                    <p class="sai-tg-login-desc">Log in with your Telegram account below to start chatting with our assistant.</p>
                    <div class="sai-tg-login-widget" id="sai-tg-login-widget"></div>
                    <div class="sai-tg-login-divider"><span>or</span></div>
                    <a class="sai-tg-join-channel" href="https://t.me/VTechVStorePC" target="_blank" rel="noopener">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm5.894 8.221-1.97 9.28c-.145.658-.537.818-1.084.508l-3-2.21-1.447 1.394c-.16.16-.295.295-.605.295l.213-3.053 5.56-5.023c.242-.213-.054-.333-.373-.12l-6.871 4.326-2.962-.924c-.643-.204-.657-.643.136-.954l11.57-4.461c.537-.194 1.006.131.833.942z"/>
                        </svg>
                        Join our Telegram Channel
                    </a>
                </div>
            </div>

            <!-- Messages Area -->
            <div class="sai-messages" id="sai-messages"></div>

            <!-- Chat History Panel (last 5 chats) -->
            <div class="sai-history-panel" id="sai-history-panel" style="display:none;">
                <div class="sai-history-header">
                    <span class="sai-history-title">Chat History</span>
                    <button class="sai-history-close" id="sai-history-close" aria-label="Close history">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                            <line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
                        </svg>
                    </button>
                </div>
                <div class="sai-history-list" id="sai-history-list"></div>
            </div>

            <!-- Model Toolbar -->
            <div class="sai-toolbar">
                <label class="sai-model-label">Model:</label>
                <span class="sai-model-badge" id="sai-model-badge">Haiku — Fast</span>
            </div>

            <!-- Attachment Preview -->
            <div class="sai-attach-preview" id="sai-attach-preview"></div>

            <!-- Input Area -->
            <div class="sai-input-area">
                <input type="file" id="sai-file-input" accept="image/*,.pdf" multiple style="display:none" />
                <button class="sai-attach-btn" id="sai-attach-btn" aria-label="Attach file" title="Attach image or PDF">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>
                    </svg>
                </button>
                <textarea class="sai-input" id="sai-input" placeholder="Ask about products, recommendations..." rows="1"></textarea>
                <button class="sai-send" id="sai-send" aria-label="Send message">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>
                    </svg>
                </button>
            </div>
            <!-- Daily Limit Bar -->
            <div class="sai-limit-bar" id="sai-limit-bar">
                <div class="sai-limit-bar-top">
                    <span class="sai-limit-icon">💬</span>
                    <span class="sai-limit-text" id="sai-limit-text">Loading your limit...</span>
                    <span class="sai-remaining-pill" id="sai-remaining-pill"></span>
                </div>
                <div class="sai-limit-track" id="sai-limit-track">
                    <div class="sai-limit-fill" id="sai-limit-fill" style="width:0%"></div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

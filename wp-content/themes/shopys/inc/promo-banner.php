<?php
/**
 * Home-page promotion banner + highlighted "Promotion" menu item.
 *
 * Banner content still comes from Dashboard → Promotion → "Home Discount
 * Banner" (option `shopys_discount_banner`: enabled, text, link, btn, color,
 * bgc, acc). On top of that it shows, automatically:
 *  - a discount badge ("20%" read from the text, else the best active promo),
 *  - a countdown when an active promotion has an end date,
 *  - up to SHOPYS_PB_MAX products from the categories ticked under "Products to
 *    show" in the banner settings; if none are ticked, from the active
 *    promotions' categories/products (none when no promotion is active).
 *
 * Styles: css/promo.css. Both the banner and the menu pill opt out of the
 * WP Dark Mode plugin, which would otherwise recolour them.
 */

defined( 'ABSPATH' ) || exit;

/** How many deal products the banner can show (the row scrolls). */
if ( ! defined( 'SHOPYS_PB_MAX' ) ) define( 'SHOPYS_PB_MAX', 10 );

/* ───────────── Assets ───────────── */

add_action( 'wp_enqueue_scripts', 'shopys_promo_assets', 20 );
function shopys_promo_assets() {
    $file = get_stylesheet_directory() . '/css/promo.css';
    wp_enqueue_style( 'shopys-promo', get_stylesheet_directory_uri() . '/css/promo.css', array(), filemtime( $file ) );
}

/** Keep WP Dark Mode from rewriting this stylesheet into a dark copy. */
add_filter( 'style_loader_tag', function ( $tag, $handle ) {
    if ( 'shopys-promo' === $handle && false === strpos( $tag, 'wp-dark-mode-ignore' ) ) {
        $tag = str_replace( '<link ', '<link class="wp-dark-mode-ignore" ', $tag );
    }
    return $tag;
}, 10, 2 );

/* ───────────── Promotion menu item ───────────── */

/** Is this menu item the Promotion page? */
function shopys_is_promo_menu_item( $item ) {
    $url = isset( $item->url ) ? (string) $item->url : '';
    static $pid = null;
    if ( null === $pid ) {
        $page = get_page_by_path( 'promotion' );
        $pid  = $page ? (int) $page->ID : 0;
    }
    if ( $pid > 0 && 'page' === ( $item->object ?? '' ) && (int) ( $item->object_id ?? 0 ) === $pid ) {
        return true;
    }
    return (bool) preg_match( '#/promotions?/?(\?|$)#i', $url );
}

add_filter( 'nav_menu_css_class', function ( $classes, $item ) {
    if ( shopys_is_promo_menu_item( $item ) ) {
        $classes[] = 'menu-item-promo';
        $classes[] = 'wp-dark-mode-ignore';
    }
    return $classes;
}, 10, 2 );

add_filter( 'nav_menu_item_title', function ( $title, $item ) {
    if ( ! shopys_is_promo_menu_item( $item ) || false !== strpos( $title, 'mp-flame' ) ) {
        return $title;
    }
    $flame = '<span class="mp-flame" aria-hidden="true"><svg viewBox="0 0 24 24"><path fill="currentColor" d="M13.5 1.5s.9 3-1.1 5.6C10.6 9.4 8 10.7 8 14.4A4.6 4.6 0 0 0 12.6 19c2.7 0 4.6-2 4.6-4.7 0-1.6-.6-2.8-1.4-3.9.1 1.4-.5 2.6-1.6 2.9.4-2.9-.6-5.6-3-7.3 2.8-.1 4.8-1.5 2.3-4.5ZM6.2 11.3C5.4 12.6 5 14 5 15.4 5 19.6 8.4 23 12.6 23c-3.7-.5-6.1-3.3-6.1-6.6 0-1.8.5-3.4-.3-5.1Z"/></svg></span>';
    return $flame . '<span class="mp-label">' . $title . '</span><span class="mp-hot" aria-hidden="true">HOT</span>';
}, 10, 2 );

/* ───────────── Banner data ───────────── */

/** Colours as CSS variables, from the dashboard scheme. */
function shopys_promo_banner_vars( $o ) {
    $c     = shopys_disc_banner_scheme( $o );
    $light = false;
    if ( ( $o['color'] ?? '' ) === 'custom' && ! empty( $o['bgc'] ) ) {
        $hex = ltrim( (string) $o['bgc'], '#' );
        if ( strlen( $hex ) === 3 ) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        if ( ctype_xdigit( $hex ) && strlen( $hex ) === 6 ) {
            $lum   = ( 0.299 * hexdec( substr( $hex, 0, 2 ) ) + 0.587 * hexdec( substr( $hex, 2, 2 ) ) + 0.114 * hexdec( substr( $hex, 4, 2 ) ) ) / 255;
            $light = $lum > 0.6;
        }
    }
    $vars = array(
        '--pb-bg'    => $c['bg'],
        '--pb-a1'    => $c['a1'],
        '--pb-a2'    => $c['a2'],
        '--pb-btn'   => $c['btn_text'],
        '--pb-glow'  => $c['glow'],
        '--pb-text'  => $light ? '#0b1f12' : $c['text'],
    );
    $css = '';
    foreach ( $vars as $k => $v ) {
        // Values come from presets or sanitized hex colours; strip anything that could end the attribute.
        $css .= $k . ':' . preg_replace( '/[^#a-zA-Z0-9(),.% \-]/', '', (string) $v ) . ';';
    }
    return array( $css, $light );
}

/** Soonest-ending active promotion, or null. */
function shopys_promo_banner_ending() {
    $best = null;
    foreach ( shopys_promos_active() as $p ) {
        if ( empty( $p['end'] ) ) continue;
        try {
            $ts = ( new DateTime( $p['end'] . ' 23:59:59', wp_timezone() ) )->getTimestamp();
        } catch ( Exception $e ) {
            continue;
        }
        if ( $ts > time() && ( null === $best || $ts < $best['ts'] ) ) {
            $best = array( 'ts' => $ts, 'name' => (string) ( $p['name'] ?? '' ) );
        }
    }
    return $best;
}

/** Badge percent: from the banner text ("20%"), else the best active percent promo. */
function shopys_promo_banner_percent( $text ) {
    if ( preg_match( '/(\d{1,2})\s*%/', (string) $text, $m ) ) {
        return (int) $m[1];
    }
    $best = 0;
    foreach ( shopys_promos_active() as $p ) {
        if ( ( $p['dtype'] ?? 'percent' ) === 'percent' ) {
            $best = max( $best, (int) round( (float) $p['value'] ) );
        }
    }
    return $best;
}

/** Up to SHOPYS_PB_MAX product ids to feature. Cached for an hour. */
function shopys_promo_banner_product_ids() {
    $active = shopys_promos_active();
    $banner = get_option( 'shopys_discount_banner' );
    $chosen = array_filter( array_map( 'intval', (array) ( is_array( $banner ) ? ( $banner['cats'] ?? array() ) : array() ) ) );
    $key    = 'shopys_pb_promo_ids_' . SHOPYS_PB_MAX . '_' . md5( wp_json_encode( array( wp_list_pluck( $active, 'id' ), $chosen ) ) . gmdate( 'Ymd' ) );
    $ids    = get_transient( $key );
    if ( is_array( $ids ) ) {
        return $ids;
    }

    $ids = array();
    $ok  = function ( $p ) {
        return $p && 'publish' === $p->get_status() && $p->is_in_stock() && $p->get_image_id() && '' !== (string) $p->get_price();
    };

    // Categories ticked in Dashboard → Home Discount Banner win. Otherwise the
    // active promotions' categories / picked products. Best sellers first.
    $pids = array();
    $cats = $chosen;
    if ( ! $cats ) {
        foreach ( $active as $p ) {
            $pids = array_merge( $pids, array_map( 'intval', (array) ( $p['products'] ?? array() ) ) );
            $cats = array_merge( $cats, array_map( 'intval', (array) ( $p['cats'] ?? array() ) ) );
        }
    }
    if ( $cats ) {
        $slugs = array();
        foreach ( array_unique( $cats ) as $tid ) {
            $t = get_term( $tid, 'product_cat' );
            if ( $t && ! is_wp_error( $t ) ) $slugs[] = $t->slug;
        }
        if ( $slugs ) {
            $pids = array_merge( $pids, wc_get_products( array( 'category' => $slugs, 'status' => 'publish', 'stock_status' => 'instock', 'orderby' => 'popularity', 'limit' => 30, 'return' => 'ids' ) ) );
        }
    }
    foreach ( array_unique( $pids ) as $id ) {
        if ( $ok( wc_get_product( $id ) ) ) $ids[] = (int) $id;
        if ( count( $ids ) >= SHOPYS_PB_MAX ) break;
    }

    set_transient( $key, $ids, HOUR_IN_SECONDS );
    return $ids;
}

/** URL of the Promotion page, or ''. */
function shopys_promo_page_url() {
    $page = get_page_by_path( 'promotion' );
    return $page ? get_permalink( $page ) : '';
}

/* ───────────── Banner ───────────── */

add_action( 'open_shop_after_header', 'shopys_discount_banner', 7 );
function shopys_discount_banner() {
    if ( ! is_front_page() ) return;
    $o = get_option( 'shopys_discount_banner' );
    if ( ! is_array( $o ) || empty( $o['enabled'] ) || empty( $o['text'] ) ) return;

    $link     = ! empty( $o['link'] ) ? $o['link'] : '';
    $btn      = ! empty( $o['btn'] ) ? $o['btn'] : __( 'Shop Now', 'shopys' );
    $all_url  = shopys_promo_page_url();
    $percent  = shopys_promo_banner_percent( $o['text'] );
    $ending   = shopys_promo_banner_ending();
    $products = array_filter( array_map( 'wc_get_product', shopys_promo_banner_product_ids() ) );
    list( $vars, $light ) = shopys_promo_banner_vars( $o );
    if ( '' === $link ) $link = $all_url;

    $sub = $ending
        ? sprintf( /* translators: %s: end date */ __( 'Ends %s — don’t miss out', 'shopys' ), wp_date( 'j M', $ending['ts'] ) )
        : __( 'Limited time only · While stocks last', 'shopys' );
    ?>
    <section class="spb wp-dark-mode-ignore<?php echo $light ? ' spb--light' : ''; ?><?php echo $products ? '' : ' spb--noprod'; ?>" style="<?php echo esc_attr( $vars ); ?>" aria-label="<?php esc_attr_e( 'Special offer', 'shopys' ); ?>">
        <div class="spb-card">
            <span class="spb-bg" aria-hidden="true"><i class="spb-orb spb-orb-1"></i><i class="spb-orb spb-orb-2"></i><i class="spb-stripes"></i><i class="spb-shine"></i></span>

            <div class="spb-main">
                <div class="spb-tags">
                    <span class="spb-tag spb-tag--hot"><span class="spb-pulse" aria-hidden="true"></span><?php esc_html_e( 'Hot deal', 'shopys' ); ?></span>
                    <span class="spb-tag"><?php esc_html_e( 'Special offer', 'shopys' ); ?></span>
                </div>
                <h2 class="spb-title"><?php echo esc_html( $o['text'] ); ?></h2>
                <p class="spb-sub"><?php echo esc_html( $sub ); ?></p>

                <?php if ( $ending ) : ?>
                <div class="spb-count" data-end="<?php echo esc_attr( $ending['ts'] ); ?>" role="timer" aria-label="<?php esc_attr_e( 'Time left', 'shopys' ); ?>">
                    <span><b data-u="d">00</b><small><?php esc_html_e( 'Days', 'shopys' ); ?></small></span>
                    <span><b data-u="h">00</b><small><?php esc_html_e( 'Hrs', 'shopys' ); ?></small></span>
                    <span><b data-u="m">00</b><small><?php esc_html_e( 'Min', 'shopys' ); ?></small></span>
                    <span><b data-u="s">00</b><small><?php esc_html_e( 'Sec', 'shopys' ); ?></small></span>
                </div>
                <?php endif; ?>

                <div class="spb-actions">
                    <?php if ( $link ) : ?>
                    <a class="spb-btn spb-btn--main" href="<?php echo esc_url( $link ); ?>">
                        <?php echo esc_html( $btn ); ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                    </a>
                    <?php endif; ?>
                    <?php if ( $all_url && untrailingslashit( $all_url ) !== untrailingslashit( $link ) ) : ?>
                    <a class="spb-btn spb-btn--ghost" href="<?php echo esc_url( $all_url ); ?>"><?php esc_html_e( 'All promotions', 'shopys' ); ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="spb-side">
                <?php if ( $percent > 0 ) : ?>
                <div class="spb-badge" aria-label="<?php echo esc_attr( sprintf( __( 'Up to %d%% off', 'shopys' ), $percent ) ); ?>">
                    <span class="spb-badge-up"><?php esc_html_e( 'Up to', 'shopys' ); ?></span>
                    <span class="spb-badge-num"><?php echo (int) $percent; ?><sup>%</sup></span>
                    <span class="spb-badge-off"><?php esc_html_e( 'OFF', 'shopys' ); ?></span>
                </div>
                <?php endif; ?>

                <?php if ( $products ) : ?>
                <div class="spb-rail">
                <button type="button" class="spb-nav spb-nav--prev" aria-label="<?php esc_attr_e( 'Previous deals', 'shopys' ); ?>" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></button>
                <div class="spb-prods">
                    <?php foreach ( $products as $p ) :
                        $reg  = (float) $p->get_regular_price();
                        $now  = (float) $p->get_price();
                        $save = ( $reg > 0 && $now > 0 && $now < $reg ) ? (int) round( ( 1 - $now / $reg ) * 100 ) : 0;
                        ?>
                    <a class="spb-prod" href="<?php echo esc_url( $p->get_permalink() ); ?>">
                        <?php if ( $save > 0 ) : ?><span class="spb-prod-off">-<?php echo (int) $save; ?>%</span><?php endif; ?>
                        <span class="spb-prod-img"><?php echo wp_get_attachment_image( $p->get_image_id(), 'woocommerce_thumbnail', false, array( 'loading' => 'lazy', 'alt' => esc_attr( $p->get_name() ) ) ); ?></span>
                        <span class="spb-prod-name"><?php echo esc_html( $p->get_name() ); ?></span>
                        <span class="spb-prod-price">
                            <?php if ( $save > 0 ) : ?><del><?php echo wp_kses_post( wc_price( $reg ) ); ?></del><?php endif; ?>
                            <ins><?php echo wp_kses_post( $p->is_type( 'simple' ) ? wc_price( $now ) : $p->get_price_html() ); ?></ins>
                        </span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="spb-nav spb-nav--next" aria-label="<?php esc_attr_e( 'More deals', 'shopys' ); ?>" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></button>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
    <script>
    (function(){
        var root=document.querySelector('.spb'); if(!root) return;
        /* Deal row: arrows appear only when there is more to scroll. */
        var row=root.querySelector('.spb-prods'), prev=root.querySelector('.spb-nav--prev'), next=root.querySelector('.spb-nav--next');
        if(row&&prev&&next){
            var step=function(){ var c=row.querySelector('.spb-prod'); return c?(c.getBoundingClientRect().width+12)*Math.max(1,Math.floor(row.clientWidth/(c.getBoundingClientRect().width+12))-1):300; };
            var sync=function(){ var max=row.scrollWidth-row.clientWidth; prev.hidden=row.scrollLeft<=12; next.hidden=row.scrollLeft>=max-10; };
            prev.addEventListener('click',function(){ row.scrollBy({left:-step(),behavior:'smooth'}); });
            next.addEventListener('click',function(){ row.scrollBy({left:step(),behavior:'smooth'}); });
            row.addEventListener('scroll',sync,{passive:true}); window.addEventListener('resize',sync); sync();
        }
        /* Countdown. */
        var el=root.querySelector('.spb-count'); if(!el) return;
        var end=parseInt(el.getAttribute('data-end'),10)*1000, u={};
        ['d','h','m','s'].forEach(function(k){ u[k]=el.querySelector('[data-u="'+k+'"]'); });
        function pad(n){ return (n<10?'0':'')+n; }
        function tick(){
            var t=Math.max(0,Math.floor((end-Date.now())/1000));
            u.d.textContent=pad(Math.floor(t/86400)); u.h.textContent=pad(Math.floor(t%86400/3600));
            u.m.textContent=pad(Math.floor(t%3600/60)); u.s.textContent=pad(t%60);
            if(t===0) clearInterval(timer);
        }
        tick(); var timer=setInterval(tick,1000);
    })();
    </script>
    <?php
}

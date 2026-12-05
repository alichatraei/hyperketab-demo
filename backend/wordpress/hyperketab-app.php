<?php
/**
 * Plugin Name: Hyper Ketab app
 * Description: Keeps the Hyper Ketab app's catalogue in step with the shop, and opens BookFix's «ادامه و خرید در اپلیکیشن» on the same book in the app.
 * Version: 1.0.0
 *
 * Must-use plugin (wp-content/mu-plugins/hyperketab-app.php), kept in the app repository under backend/wordpress/.
 *
 * 1. Products whose content, price, stock, status or BookFix editions change are reported once per request to the
 *    app's API, without waiting for an answer: POST {HYPERKETAB_API_HOOK} {"ids": [...]}. The API re-reads those
 *    products from this database (hk:import-woo --product=…); nothing else is sent. A 10-minute import on the API
 *    host catches anything missed.
 * 2. BookFix's app links (BookFix → settings: audio / PDF / summary app URL): while one is empty the web app is used,
 *    and a redirect to the web app gets ?wc=<product id>&edition=<audio|pdf|summary> so it opens that book.
 *    A URL set in BookFix's settings is used as it is.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

const HYPERKETAB_API_HOOK = 'https://api.hyperketab.com/api/v1/hooks/products';
const HYPERKETAB_APP_URL  = 'https://alichatraei.github.io/hyperketab-demo/';

final class HyperKetab_App {
    /** @var array<int, true> product ids changed in this request */
    private static $changed = array();

    /** product meta the app imports (BookFix click counters and other meta are ignored) */
    const META = array( '_price', '_regular_price', '_sale_price', '_stock', '_stock_status', '_manage_stock', '_thumbnail_id' );
    const BOOKFIX_META = '/^_(bookfix_app_(audio|pdf|summary)_(price|enabled)|bookmulti_(audio|pdf|summary)_price)$/';

    public static function init() {
        add_action( 'save_post_product', array( __CLASS__, 'product' ) );
        add_action( 'woocommerce_new_product', array( __CLASS__, 'product' ) );
        add_action( 'woocommerce_update_product', array( __CLASS__, 'product' ) );
        add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'product_object' ) );
        add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'product' ) );
        foreach ( array( 'trashed_post', 'untrashed_post', 'before_delete_post' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'post' ) );
        }
        foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
            add_action( $hook, array( __CLASS__, 'meta' ), 10, 3 );
        }
        add_action( 'shutdown', array( __CLASS__, 'send' ) );

        foreach ( array( 'audio', 'pdf', 'summary' ) as $edition ) {
            add_filter( "option_bookfix_{$edition}_app_url", array( __CLASS__, 'app_url' ) );
            add_filter( "default_option_bookfix_{$edition}_app_url", array( __CLASS__, 'app_url' ) );
        }
        add_filter( 'wp_redirect', array( __CLASS__, 'redirect' ) );
    }

    public static function product( $product_id ) {
        $id = absint( $product_id );
        if ( $id ) self::$changed[ $id ] = true;
    }

    public static function product_object( $product ) {
        if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
            self::product( method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
        }
    }

    public static function post( $post_id ) {
        if ( 'product' === get_post_type( $post_id ) ) self::product( $post_id );
    }

    public static function meta( $meta_id, $object_id, $meta_key ) {
        if ( ( in_array( $meta_key, self::META, true ) || preg_match( self::BOOKFIX_META, (string) $meta_key ) ) && 'product' === get_post_type( $object_id ) ) {
            self::product( $object_id );
        }
    }

    public static function send() {
        if ( ! self::$changed ) return;
        $ids           = array_slice( array_keys( self::$changed ), 0, 200 );
        self::$changed = array();
        // WordPress's cURL transport still waits for the answer (about half a second) up to the timeout, so keep it
        // at cURL's 1-second minimum: a slow API never holds up a checkout for long, and the API finishes the import anyway
        wp_remote_post( HYPERKETAB_API_HOOK, array(
            'blocking' => false,
            'timeout'  => 1,
            'headers'  => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
            'body'     => wp_json_encode( array( 'ids' => $ids ) ),
        ) );
    }

    /** BookFix app URL: the web app while BookFix's own setting is empty */
    public static function app_url( $value ) {
        return is_string( $value ) && '' !== trim( $value ) ? $value : HYPERKETAB_APP_URL;
    }

    /** BookFix's app redirect to the web app carries the book and edition */
    public static function redirect( $location ) {
        if ( ! isset( $_GET['action'] ) || 'bookfix_app_redirect' !== $_GET['action'] || 0 !== strpos( (string) $location, HYPERKETAB_APP_URL ) ) {
            return $location;
        }
        return add_query_arg( array(
            'wc'      => isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0,
            'edition' => isset( $_GET['edition'] ) ? sanitize_key( wp_unslash( $_GET['edition'] ) ) : '',
        ), $location );
    }
}

HyperKetab_App::init();

<?php
/**
 * WooCommerce Restrict switch
 *
 * @package   woocommerce-restrict-switch
 * @author    LibreCode <contact@librecode.coop>
 * @license   GPL-2.0+
 * @link      http://github.com/libresign/woocommerce-restrict-switch
 * @copyright 2024 LibreCode
 *
 * @wordpress-plugin
 * Plugin Name:       WooCommerce Restrict switch
 * Plugin URI:        https://github.com/LibreSign/woocommerce-restrict-switch
 * Description:       Restrict switch to products that isn't upsell of a produdct.
 * Version:           0.0.1
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Author:            LibreCode
 * Author URI:        https://github.com/LibreSign
 * Text Domain:       woocommerce-restrict-switch
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * GitHub Plugin URI: https://github.com/LibreSign/woocommerce-restrict-switch
 */

use LibreSign\WooRestrictSwitch\SwitchRestriction;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/src/SwitchRestriction.php';

// Filter related products
add_filter( 'woocommerce_related_products', 'restrict_switch_exclude_specific_products_from_related', 10, 3 );

function restrict_switch_exclude_specific_products_from_related( $related_products, $product_id, $args ) {
    $excluded_ids = restrict_switch_disallow_switch_to();

    $related_products = array_diff( $related_products, $excluded_ids );

    return $related_products;
}

// Filter children products
add_filter('woocommerce_product_get_children', 'restrict_switch_product_get_children', 10, 2);

function restrict_switch_product_get_children($children, $product) {
    if (restrict_switch_allow_switching() === 'no' || !is_user_logged_in() || is_admin() || ! $product instanceof WC_Product_Grouped) {
        return $children;
    }
    return SwitchRestriction::offered_in_group($children, restrict_switch_restricted_plans());
}

// Filter post list
add_action( 'pre_get_posts', 'restrict_switch_hide_products_for_authenticated_users' );

function restrict_switch_hide_products_for_authenticated_users( $q ) {
    if ( !is_user_logged_in() || is_admin() || !$q->is_main_query() || restrict_switch_allow_switching() === 'no' ) {
        return;
    }
    $restricted_switch = restrict_switch_disallow_switch_to();
    if (!$restricted_switch) {
        return;
    }
    $not_in = array_merge(
        $q->get('post__not_in'),
        $restricted_switch,
    );
    $q->set( 'post__not_in', $not_in );
}

add_filter( 'woocommerce_subscriptions_is_switch_valid', 'restrict_switch_validate_switch_target', 10, 6 );

function restrict_switch_validate_switch_target( $is_valid, $product_id, $quantity, $variation_id, $subscription, $item ) {
    if ( ! $is_valid || ! $item instanceof WC_Order_Item_Product ) {
        return $is_valid;
    }
    $current_plan = wc_get_product( $item->get_product_id() );
    if ( ! $current_plan || get_post_meta( $current_plan->get_id(), 'restrict_herself_upsells_switch', true ) !== 'yes' ) {
        return $is_valid;
    }
    $target_id   = absint( $variation_id ? $variation_id : $product_id );
    $target_plan = wp_get_post_parent_id( $target_id ) ?: $target_id;
    if ( SwitchRestriction::allows_switch_to( $target_plan, $current_plan->get_id(), $current_plan->get_upsell_ids() ) ) {
        return $is_valid;
    }
    wc_add_notice( __( 'Your subscription can not be switched to this product.', 'woocommerce-restrict-switch' ), 'error' );
    return false;
}

add_action( 'template_redirect', 'restrict_switch_start_switch_on_plan_page', 5 );

/**
 * A subscriber who opens another plan is changing plans, not buying a second one.
 */
function restrict_switch_start_switch_on_plan_page() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    if ( ! is_product() || isset( $_GET['switch-subscription'] ) ) {
        return;
    }
    $url = restrict_switch_url_to_change_to( get_queried_object_id() );
    if ( $url ) {
        wp_safe_redirect( $url ) && exit;
    }
}

add_action( 'template_redirect', 'restrict_switch_start_switch_on_checkout', 5 );

/**
 * A subscriber who chose the plan before logging in reaches the checkout with a new purchase.
 */
function restrict_switch_start_switch_on_checkout() {
    if ( ! is_checkout() || is_wc_endpoint_url() ) {
        return;
    }
    $cart_item = restrict_switch_second_plan_in_cart();
    $url       = $cart_item ? restrict_switch_url_to_change_to( $cart_item['product_id'] ) : '';
    if ( $url ) {
        // The plan page does not accept a plan that is already in the cart.
        WC()->cart->remove_cart_item( $cart_item['key'] );
        wp_safe_redirect( add_query_arg( array_map( 'rawurlencode', $cart_item['variation'] ), $url ) ) && exit;
    }
}

add_action( 'woocommerce_check_cart_items', 'restrict_switch_refuse_second_plan' );

function restrict_switch_refuse_second_plan() {
    if ( restrict_switch_second_plan_in_cart() ) {
        wc_add_notice( __( 'You already have an active plan. To change it, open your subscription in your account.', 'woocommerce-restrict-switch' ), 'error' );
    }
}

/**
 * @return array<string, mixed>|null
 */
function restrict_switch_second_plan_in_cart(): ?array {
    $continues_a_subscription = array_flip( array( 'subscription_switch', 'subscription_renewal', 'subscription_resubscribe', 'subscription_initial_payment' ) );
    foreach ( WC()->cart->get_cart() as $cart_item ) {
        if ( ! array_intersect_key( $cart_item, $continues_a_subscription ) && restrict_switch_active_plan_replaced_by( $cart_item['product_id'] ) ) {
            return $cart_item;
        }
    }
    return null;
}

function restrict_switch_url_to_change_to( int $product_id ): string {
    $current = restrict_switch_active_plan_replaced_by( $product_id );
    if (
        ! $current
        || ! in_array( $product_id, $current['plan']->get_upsell_ids(), true )
        || ! WC_Subscriptions_Switcher::can_item_be_switched_by_user( $current['item'], $current['subscription'] )
    ) {
        return '';
    }
    return add_query_arg(
        array(
            'switch-subscription' => $current['subscription']->get_id(),
            'item'                => $current['item']->get_id(),
            '_wcsnonce'           => wp_create_nonce( 'wcs_switch_request' ),
        ),
        get_permalink( $product_id )
    );
}

/**
 * Active subscription of the current user to a restricted plan sold as an alternative to the product.
 *
 * @return array{subscription: WC_Subscription, item: WC_Order_Item_Product, plan: WC_Product}|null
 */
function restrict_switch_active_plan_replaced_by( int $product_id ): ?array {
    if ( ! is_user_logged_in() || restrict_switch_allow_switching() === 'no' ) {
        return null;
    }
    foreach ( wcs_get_users_subscriptions( get_current_user_id() ) as $subscription ) {
        if ( ! $subscription->has_status( 'active' ) ) {
            continue;
        }
        foreach ( $subscription->get_items() as $item ) {
            $plan = $item instanceof WC_Order_Item_Product ? wc_get_product( $item->get_product_id() ) : false;
            if ( ! $plan || $plan->get_id() === $product_id || get_post_meta( $plan->get_id(), 'restrict_herself_upsells_switch', true ) !== 'yes' ) {
                continue;
            }
            $alternatives = array_merge( $plan->get_upsell_ids(), restrict_switch_get_grouped_products_containing_product( $plan->get_id() ) );
            if ( in_array( $product_id, $alternatives, true ) ) {
                return array(
                    'subscription' => $subscription,
                    'item'         => $item,
                    'plan'         => $plan,
                );
            }
        }
    }
    return null;
}

function restrict_switch_disallow_switch_to(): array {
    $restricted_plans = restrict_switch_restricted_plans();
    $grouped_with = [];
    foreach (array_keys($restricted_plans) as $plan) {
        $grouped_with[$plan] = restrict_switch_get_grouped_products_containing_product($plan);
    }
    return SwitchRestriction::hidden($restricted_plans, $grouped_with);
}

function restrict_switch_restricted_plans(): array {
    $restricted_plans = [];
    foreach (wcs_get_users_subscriptions(get_current_user_id()) as $subscription) {
        foreach ($subscription->get_items() as $item) {
            $current_product = $item instanceof WC_Order_Item_Product ? $item->get_product() : false;
            if ($current_product instanceof WC_Product_Subscription_Variation) {
                $current_product = wc_get_product($current_product->get_parent_id());
            }
            if (!$current_product) {
                continue;
            }
            if (get_post_meta($current_product->get_id(), 'restrict_herself_upsells_switch', true) !== 'yes') {
                continue;
            }
            $restricted_plans[$current_product->get_id()] = $current_product->get_upsell_ids();
        }
    }
    return $restricted_plans;
}

function restrict_switch_get_grouped_products_containing_product( $product_id ) {
    global $wpdb;

    $product_id = (int) $product_id;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $results = $wpdb->get_results( $wpdb->prepare(<<<SQL
        SELECT post_id, meta_value
          FROM $wpdb->postmeta
         WHERE meta_key = '_children'
           AND meta_value LIKE %s
        SQL,
        '%' . $wpdb->esc_like( 'i:' . $product_id . ';' ) . '%'
    ) );
    $return = [];
    foreach ($results as $row) {
        $return = array_merge($return, unserialize($row->meta_value, ['allowed_classes' => false]));
    }
    return $return;
}

add_action('woocommerce_product_options_related', 'restrict_switch_add_restrict_herself_upsells_switch');

function restrict_switch_add_restrict_herself_upsells_switch() {
    if (restrict_switch_allow_switching() === 'no') {
        return;
    }
    woocommerce_wp_checkbox(array(
        'id'            => 'restrict_herself_upsells_switch',
        'label'         => __('Restrict switch', 'woocommerce'),
        'description'   => __('Check this box to switch only between herself and upcells.', 'woocommerce')
    ));
}

add_action('woocommerce_process_product_meta', 'restrict_switch_save_restrict_herself_upsells_switch');

function restrict_switch_save_restrict_herself_upsells_switch($post_id) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $restrict_herself_upsells_switch = isset($_POST['restrict_herself_upsells_switch']) ? 'yes' : 'no';
    update_post_meta($post_id, 'restrict_herself_upsells_switch', $restrict_herself_upsells_switch);
}

function restrict_switch_allow_switching(): string {
    $allow_switching = get_option( 'woocommerce_subscriptions_allow_switching', 'no' );
    if ( ! in_array( $allow_switching, array( 'no', 'variable', 'grouped', 'variable_grouped' ) ) ) {
        return 'no';
    }
    return $allow_switching;
}

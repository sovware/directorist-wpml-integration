<?php
/** Run with DIRECTORIST_WPML_PRICING_TESTS=1 wp eval-file on a disposable multilingual site. */

use Directorist_WPML_Integration\Helper\WPML_Helper;
use DirectoristPricingPlan\App\Providers\CheckoutServiceProvider;
use DirectoristPricingPlan\App\Providers\ListingFormManager;
use DirectoristPricingPlan\App\Repositories\Admin\PlanFeatureRepository;
use DirectoristPricingPlan\App\Repositories\UserPackageRepository;
use DirectoristPricingPlan\App\Utils\View;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'DIRECTORIST_WPML_PRICING_TESTS' ) ) {
    throw new RuntimeException( 'Run on a disposable WordPress site with the integration plugins active.' );
}

global $wpdb, $sitepress;

$checks = 0;
$assert = static function ( bool $passed, string $message ) use ( &$checks ): void {
    if ( ! $passed ) {
        throw new RuntimeException( $message );
    }
    ++$checks;
};

$languages = array_keys( $sitepress->get_active_languages() );
$assert( count( $languages ) >= 2 && function_exists( 'icl_add_string_translation' ), 'Enable multiple WPML languages and String Translation.' );
$assert( has_filter( 'directorist_pricing_plans_listing_group' ), 'The WPML integration is connected to Pricing Plans.' );
$original_language = $sitepress->get_current_language();
$source_language = reset( $languages );
$plan_language = end( $languages );
$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Start fixture transaction.' );

try {
    $admin = (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0];
    wp_set_current_user( $admin );
    $owner = wp_insert_user( [ 'user_login' => 'wpml-pricing-' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
    $assert( ! is_wp_error( $owner ), 'Create the listing owner.' );

    $directory_ids = [];
    $directory_slugs = [];
    $trid = false;
    foreach ( $languages as $language ) {
        $sitepress->switch_lang( $language );
        $slug = 'pricing-qa-' . wp_generate_uuid4();
        $term = wp_insert_term( $slug, ATBDP_DIRECTORY_TYPE, [ 'slug' => $slug ] );
        $assert( ! is_wp_error( $term ), 'Create a directory type for each configured language.' );
        $directory_id = (int) $term['term_id'];
        WPML_Helper::assign_language( $directory_id, ATBDP_DIRECTORY_TYPE, $language, $trid, $trid ? $source_language : null );
        $trid = WPML_Helper::get_element_trid( $directory_id, ATBDP_DIRECTORY_TYPE );
        $assert( $trid > 0, 'WPML assigns the directory type to a translation group.' );
        $directory_ids[ $language ] = $directory_id;
        $directory_slugs[ $language ] = $slug;
    }

    $unrelated = wp_insert_term( 'Unrelated directory ' . wp_generate_uuid4(), ATBDP_DIRECTORY_TYPE );
    $assert( ! is_wp_error( $unrelated ), 'Create an unrelated directory.' );
    $assert( [ (int) $unrelated['term_id'] ] === directorist_pricing_plans_directory_ids( (int) $unrelated['term_id'] ), 'An unrelated directory falls back to its own ID.' );

    $directory_id = $directory_ids[ $plan_language ];
    $assert( 1 === $wpdb->insert( $wpdb->prefix . 'directorist_plans', [
        'title'                     => 'Saved plan title',
        'description'               => 'Saved plan description',
        'directory_type_id'         => $directory_id,
        'is_published'              => 1,
        'allowed_listings'          => 1,
        'allowed_featured_listings' => 1,
        'fee_type'                  => 'paid',
        'price'                     => '14.25',
    ] ), 'Create a plan in one language.' );
    $plan_id = (int) $wpdb->insert_id;
    $assert( 1 === $wpdb->insert( $wpdb->prefix . 'directorist_user_packages', [
        'user_id'                  => $owner,
        'directory_type_id'        => $directory_id,
        'plan_id'                  => $plan_id,
        'listing_display_priority' => 1,
        'last_order_id'            => 0,
        'status'                   => 'active',
        'current_period_end'       => directorist_now()->modify( '+1 day' )->format( 'Y-m-d H:i:s' ),
    ] ), 'Assign an eligible package to the plan.' );
    $package_id = (int) $wpdb->insert_id;
    $package_repo = directorist_user_package_repository();
    foreach ( $directory_ids as $language => $id ) {
        $sitepress->switch_lang( $language );
        $assert( $package_id === (int) $package_repo->get_current_package( $owner, $id )->id, 'Every translated directory resolves to the same package.' );
        $assert( $id === directorist_pricing_plans_display_directory_id( $directory_id ), 'Directory links use the active language term.' );
    }
    $assert( null === $package_repo->get_current_package( $owner, (int) $unrelated['term_id'] ), 'An unrelated directory does not receive the package.' );
    $assert( null === $package_repo->get_current_package( $admin, $directory_id ), 'The package stays scoped to its owner.' );

    $sitepress->switch_lang( $plan_language );
    wp_set_current_user( $owner );
    $source = wp_insert_post( [ 'post_type' => ATBDP_POST_TYPE, 'post_title' => 'Source listing', 'post_status' => 'draft', 'post_author' => $owner ], true );
    $assert( ! is_wp_error( $source ), 'Create the original listing.' );
    WPML_Helper::assign_language( $source, ATBDP_POST_TYPE, $plan_language );
    wp_set_object_terms( $source, [ $directory_id ], ATBDP_DIRECTORY_TYPE );
    update_post_meta( $source, '_directory_type', $directory_id );
    update_post_meta( $source, '_featured', '1' );
    update_post_meta( $source, directorist_plan_key(), $plan_id );
    update_post_meta( $source, UserPackageRepository::LISTING_PACKAGE_META_KEY, $package_id );
    $wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $source ] );
    clean_post_cache( $source );

    $plan = directorist_get_pricing_plan_by_id( $plan_id );
    $package = $package_repo->get_active_packages_for_directory( $owner, $directory_id )[0];
    $translations = [];
    $provider = new CheckoutServiceProvider();
    foreach ( array_diff( $languages, [ $plan_language ] ) as $language ) {
        $sitepress->switch_lang( $plan_language );
        $translation = apply_filters( 'wpml_copy_post_to_language', $source, $language, true );
        $assert( is_int( $translation ) && $translation > 0 && $source !== $translation, 'Create a real WPML listing translation.' );
        $translations[] = $translation;
        $assert( $plan_id === (int) get_post_meta( $translation, directorist_plan_key(), true ), 'WPML copies the plan assignment.' );
        $assert( $package_id === (int) get_post_meta( $translation, UserPackageRepository::LISTING_PACKAGE_META_KEY, true ), 'WPML copies the package assignment.' );
        $sitepress->switch_lang( $language );
        $assert( $package_id === (int) directorist_get_listing_package( $translation )->id, 'The translated listing resolves the same eligible package.' );
        $assert( directorist_pricing_plans_listing_group( $source ) === directorist_pricing_plans_listing_group( $translation ), 'WPML supplies one quota identity for every translation.' );
        $assert( $translation === $provider->handle_listing_submission_response_data( [ 'id' => $translation ], [ 'plan_id' => $plan_id ] )['id'], 'Saving a translation at capacity passes native Pricing Plans validation.' );
        $wpdb->update( $wpdb->posts, [ 'post_status' => 'publish' ], [ 'ID' => $translation ] );
        clean_post_cache( $translation );
    }

    $sitepress->switch_lang( $source_language );
    $usage = $package_repo->get_listing_usage_for_package( $package, $plan );
    $assert( 1 === $usage['listings']['used'] && 1 === $usage['featured_listings']['used'], 'Published translations use one listing slot and one featured slot.' );
    $separate = wp_insert_post( [ 'post_type' => ATBDP_POST_TYPE, 'post_title' => 'Independent listing', 'post_status' => 'draft', 'post_author' => $owner ], true );
    $assert( ! is_wp_error( $separate ), 'Create a separate listing.' );
    wp_set_object_terms( $separate, [ $directory_ids[ $source_language ] ], ATBDP_DIRECTORY_TYPE );
    update_post_meta( $separate, '_directory_type', $directory_ids[ $source_language ] );
    $blocked = false;
    try {
        $provider->handle_listing_submission_response_data( [ 'id' => $separate ], [ 'plan_id' => $plan_id ] );
    } catch ( Exception $exception ) {
        $blocked = str_contains( $exception->getMessage(), 'maximum number' );
    }
    $assert( $blocked, 'The one-slot limit still blocks a separate listing.' );

    wp_set_current_user( $admin );
    $sitepress->switch_lang( $plan_language );
    $features = directorist_pricing_plans_singleton( PlanFeatureRepository::class );
    $features->update_features( [ [ 'key' => 'review', 'is_enabled' => true, 'is_show_in_pricing_table' => true ] ], $plan_id );
    $plan->features = $features->get( $plan );
    directorist_pricing_plans_register_plan_strings( $plan );
    $strings = [
        'title' => 'Translated plan title',
        'price_format' => 'Translated price {price}',
        'billing_interval' => 'Translated billing interval',
        'feature.review.name' => 'Translated feature label',
    ];
    foreach ( $strings as $field => $value ) {
        $string_id = icl_st_is_registered_string( 'Directorist Pricing Plans', "plan.{$plan_id}.{$field}" );
        $assert( (int) $string_id > 0, 'WPML String Translation registered ' . $field . '.' );
        $assert( (bool) icl_add_string_translation( $string_id, $source_language, $value, ICL_TM_COMPLETE ), 'Save the WPML string translation.' );
    }
    // The normal admin save request generates the translation files at shutdown.
    do_action( 'wpml_st_translation_files_process_queue' );

    $sitepress->switch_lang( $source_language );
    $_GET['directory_type'] = $directory_slugs[ $source_language ];
    $shortcode = do_shortcode( '[directorist_pricing_plans]' );
    $term = get_term( $directory_ids[ $source_language ], ATBDP_DIRECTORY_TYPE );
    $selector = ( new ListingFormManager() )->plans_page( 'FORM', [ 'is_edit_mode' => false, 'listing_types' => [ [ 'term' => $term ] ] ] );
    $checkout = View::get( 'order-payment-summary', [ 'plan' => directorist_pricing_plan_repository()->to_dto( $plan ), 'expiry' => null ] );
    foreach ( [ 'Pricing shortcode' => $shortcode, 'Add Listing' => $selector ] as $screen => $display ) {
        foreach ( [ 'Translated plan title', 'Translated price', 'Translated billing interval', 'Translated feature label', 'Saved plan description', '14.25' ] as $value ) {
            $assert( str_contains( $display, $value ), $screen . ' displays ' . $value . '.' );
        }
    }
    $assert( str_contains( $checkout, 'Translated plan title' ) && str_contains( $checkout, 'Translated price' ) && str_contains( $checkout, '14.25' ), 'Checkout uses localized presentation and the configured amount.' );

    $sitepress->switch_lang( $plan_language );
    $source_page = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Checkout QA', 'post_status' => 'publish' ], true );
    $assert( ! is_wp_error( $source_page ), 'Create the checkout page fixture.' );
    WPML_Helper::assign_language( $source_page, 'page', $plan_language );
    $target_page = apply_filters( 'wpml_copy_post_to_language', $source_page, $source_language, false );
    $assert( is_int( $target_page ) && $target_page > 0 && $source_page !== $target_page, 'Translate the checkout page.' );
    $options = get_option( 'atbdp_option', [] );
    $options['checkout_page'] = $source_page;
    add_filter( 'pre_option_atbdp_option', static function () use ( $options ): array { return $options; } );

    $sitepress->switch_lang( $source_language );
    $actions = [ 'plan_id' => $plan_id, 'directory_type' => $directory_slugs[ $source_language ] ];
    $checkout_link = directorist_get_checkout_page_url( 'plan', $actions );
    parse_str( wp_parse_url( $checkout_link, PHP_URL_QUERY ) ?: '', $checkout_query );
    $assert( (string) $plan_id === ( $checkout_query['plan_id'] ?? '' ) && 'plan' === ( $checkout_query['checkout_type'] ?? '' ), 'The translated checkout link preserves the plan and checkout type.' );
    $assert( $actions['directory_type'] === ( $checkout_query['directory_type'] ?? '' ), 'The translated checkout link preserves the chosen directory.' );
    $expected_checkout_link = add_query_arg( $actions + [ 'checkout_type' => 'plan' ], get_permalink( $target_page ) );
    $assert( $expected_checkout_link === $checkout_link, 'The checkout action points to the translated page, including with plain permalinks.' );
    $add_listing_link = apply_filters( 'atbdp_add_listing_page_url', add_query_arg( $actions, get_permalink( $source_page ) ), $source_page, $plan_id );
    $assert( add_query_arg( $actions, get_permalink( $target_page ) ) === $add_listing_link, 'Add Listing still maps to the translated page and preserves its parameters.' );

    $wpdb->update( $wpdb->posts, [ 'post_status' => 'trash' ], [ 'ID' => $source ] );
    $assert( 1 === $package_repo->get_listing_usage_for_package( $package, $plan )['listings']['used'], 'The slot remains in use after removing the source version.' );
    foreach ( $translations as $id ) {
        $wpdb->update( $wpdb->posts, [ 'post_status' => 'trash' ], [ 'ID' => $id ] );
    }
    $assert( 0 === $package_repo->get_listing_usage_for_package( $package, $plan )['listings']['used'], 'The slot is released when the last translation no longer qualifies.' );
} finally {
    $sitepress->switch_lang( $original_language );
    $wpdb->query( 'ROLLBACK' );
}

WP_CLI::success( "Pricing Plans WPML integration checks passed ({$checks} assertions)." );

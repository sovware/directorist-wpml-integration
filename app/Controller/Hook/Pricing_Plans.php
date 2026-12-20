<?php

namespace Directorist_WPML_Integration\Controller\Hook;

use Directorist_WPML_Integration\Helper\WPML_Helper;

/** Resolve Pricing Plans translations using WPML's taxonomy, post, and string APIs. */
class Pricing_Plans {
    private const STRING_CONTEXT = 'Directorist Pricing Plans';

    public function __construct() {
        if ( ! defined( 'ICL_SITEPRESS_VERSION' ) || ! function_exists( 'directorist_pricing_plans_directory_ids' ) ) {
            return;
        }

        add_filter( 'directorist_pricing_plans_equivalent_directory_ids', [ $this, 'directory_ids' ], 10, 2 );
        add_filter( 'directorist_pricing_plans_display_directory_id', [ $this, 'display_directory_id' ] );
        add_filter( 'directorist_pricing_plans_listing_group', [ $this, 'listing_group' ], 10, 2 );
        add_action( 'directorist_pricing_plans_register_plan_strings', [ $this, 'register_plan_strings' ], 10, 3 );
        add_filter( 'directorist_pricing_plans_plan_text', [ $this, 'translate_plan_text' ], 10, 3 );
    }

    public function directory_ids( array $ids, int $directory_id ): array {
        if ( $directory_id <= 0 ) {
            return $ids;
        }

        $translations = WPML_Helper::get_element_translations( $directory_id, ATBDP_DIRECTORY_TYPE );

        return array_values( array_unique( array_merge( $ids, array_map( 'intval', array_column( $translations, 'term_id' ) ) ) ) );
    }

    public function display_directory_id( int $directory_id ): int {
        if ( $directory_id <= 0 ) {
            return $directory_id;
        }

        return (int) apply_filters( 'wpml_object_id', $directory_id, ATBDP_DIRECTORY_TYPE, true ) ?: $directory_id;
    }

    public function listing_group( string $group, int $listing_id ): string {
        $translation_id = WPML_Helper::get_element_trid( $listing_id, ATBDP_POST_TYPE );

        return $translation_id > 0 ? 'wpml:' . $translation_id : $group;
    }

    public function register_plan_strings( array $fields, int $plan_id, int $directory_id ): void {
        if ( ! has_action( 'wpml_register_single_string' ) ) {
            return;
        }

        $language_info = WPML_Helper::get_element_language_info( $directory_id, ATBDP_DIRECTORY_TYPE );
        $language = $language_info->language_code ?? apply_filters( 'wpml_default_language', null );

        foreach ( $fields as $field => $value ) {
            if ( '' !== $value ) {
                do_action( 'wpml_register_single_string', self::STRING_CONTEXT, $this->string_name( $plan_id, $field ), $value, false, $language );
            }
        }
    }

    public function translate_plan_text( string $value, int $plan_id, string $field ): string {
        if ( '' === $value || ! has_filter( 'wpml_translate_single_string' ) ) {
            return $value;
        }

        $translation = apply_filters( 'wpml_translate_single_string', $value, self::STRING_CONTEXT, $this->string_name( $plan_id, $field ) );

        return is_string( $translation ) && '' !== $translation ? $translation : $value;
    }

    private function string_name( int $plan_id, string $field ): string {
        return 'plan.' . $plan_id . '.' . $field;
    }
}

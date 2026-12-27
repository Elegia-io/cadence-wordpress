<?php
/**
 * Polylang's read functions, loaded only inside a test's own process: the
 * plugin detects Polylang by their existence, so they cannot be suite-wide.
 * Every post is stored in `$GLOBALS['pll_held']`, as Polylang files a new one
 * under the site default whatever the request named.
 */
declare(strict_types=1);

function pll_default_language() {
    return 'it';
}

function pll_is_translated_post_type(string $post_type) {
    return $GLOBALS['pll_translated'] ?? true;
}

function pll_get_post_language(int $post_id) {
    return $GLOBALS['pll_held'];
}

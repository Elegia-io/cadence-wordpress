<?php
/**
 * WHICH TRANSLATION PLUGIN THIS SITE RUNS, AND WHAT IT SAYS ABOUT A POST.
 *
 * WPML answers through hooks, Polylang through functions, and every request
 * asks the same three things: which languages are active, which one a post
 * holds, and which posts are its translations. This class asks whichever plugin
 * is there. It only reads: the two writes live with the requests that make them.
 *
 * SILENCE IS NEVER AN ANSWER. An answer that cannot be used comes back as null
 * or false, apart from "in no group", so a caller refuses instead of taking a
 * silent plugin for a post with no translations.
 *
 * BOTH PLUGINS AT ONCE IS NEITHER. Each keeps its own record of a post's
 * language, and nothing says which one the site's pages follow.
 *
 * A LIMIT ON POLYLANG: a translation whose language was since removed from the
 * site is not in Polylang's answer, so it is not reported here either.
 *
 * @package cadence-connector
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceLanguages {

    public const WPML     = 'wpml';
    public const POLYLANG = 'polylang';
    public const BOTH     = 'both';

    /**
     * The plugin that answers for languages here, `both`, or null for neither.
     *
     * A site with no WPML still runs `apply_filters` and `do_action` agreeably,
     * so its presence is only answerable by asking whether anything LISTENS.
     */
    public static function backend(): ?string {
        $wpml = has_filter('wpml_element_language_details')
             && has_action('wpml_set_element_language_details');
        $polylang = CadenceLanguageDeclaration::polylang();
        if ($wpml && $polylang) {
            return self::BOTH;
        }
        return $wpml ? self::WPML : ($polylang ? self::POLYLANG : null);
    }

    /**
     * The language codes the site can place a piece in. An unusable answer is
     * an empty list: "nothing" is not "all of them".
     *
     * @return list<string>
     */
    public static function active(): array {
        switch (self::backend()) {
            case self::WPML:
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
                $active = apply_filters('wpml_active_languages', null);
                return is_array($active) ? array_map('strval', array_keys($active)) : [];
            case self::POLYLANG:
                $slugs = pll_languages_list();
                return is_array($slugs) ? array_values(array_filter($slugs, 'is_string')) : [];
            default:
                return [];
        }
    }

    /** The language the site holds for one post, or null when it will not say. */
    public static function language_of(int $post_id, string $element_type): ?string {
        switch (self::backend()) {
            case self::WPML:
                return CadenceLinkRequest::current_language($post_id, $element_type);
            case self::POLYLANG:
                $code = pll_get_post_language($post_id);
                return is_string($code) && $code !== '' ? $code : null;
            default:
                return null;
        }
    }

    /**
     * The other posts of one post's translation group: `[]` when it has none,
     * false when the site gives no usable answer.
     *
     * @return list<int>|false
     */
    public static function siblings(int $post_id, string $element_type) {
        switch (self::backend()) {
            case self::WPML:
                $trid = CadenceLinkRequest::current_trid($post_id, $element_type);
                if ($trid === null) {
                    return [];
                }
                return $trid === false ? false : CadenceLinkRequest::members_outside_plan(
                    $trid, $element_type, [['post_id' => $post_id]]);
            case self::POLYLANG:
                // Polylang answers `[]` for a post with no language, which would
                // read as "no translations". An ungrouped post answers itself.
                if (self::language_of($post_id, $element_type) === null) {
                    return false;
                }
                $group = pll_get_post_translations($post_id);
                if (!is_array($group)) {
                    return false;
                }
                $ids = [];
                foreach ($group as $id) {
                    if (!is_int($id) && !ctype_digit((string) $id)) {
                        return false;
                    }
                    if ((int) $id !== $post_id) {
                        $ids[] = (int) $id;
                    }
                }
                return array_values(array_unique($ids));
            default:
                return false;
        }
    }
}

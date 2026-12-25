<?php
/**
 * WPML DECLARED, NEVER DETECTED.
 *
 * The failure this exists to make impossible: Cadence probes the site, finds no
 * WPML, quietly publishes one language and REPORTS SUCCESS. A multilingual
 * site's translation run then ships a single language and nothing anywhere
 * says so -- an absence that reads as the reassuring answer, which is the most
 * expensive shape a check can have.
 *
 * So the request declares whether the site is multilingual and which
 * languages the run covers; this class reports what the site actually has; and
 * a disagreement REFUSES. The refusal names which side disagreed: WPML may
 * have been removed from the site, or the declaration may simply be wrong --
 * and those need different fixes.
 *
 * One plugin serves both kinds of site. There is no monolingual build: with
 * two artifacts, "does this install have WPML" is answered by whichever zip
 * somebody happened to upload, which is not a property anything verifies.
 *
 * @package cadence-connector
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceLanguageDeclaration {

    /** A bare lowercase WPML language code: `de`, `pt-br`, `zh-hant-hk`. */
    private const LANGUAGE = '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/';

    /** Every code `verify` can refuse with. Published so the REST layer can be
     *  tested for covering all of them rather than the ones its tests named. */
    public const REFUSAL_CODES = ['bad_request', 'capability_mismatch', 'unsupported_language'];

    /** Polylang files a new post under the site default, and nothing here sets another. */
    public const POLYLANG_REFUSAL = 'polylang_language_not_default';

    /**
     * CHECK THE DECLARATION AGAINST THE SITE.
     *
     * @param mixed  $declared The request's `declared` object.
     * @param string $language The language of the piece in this request.
     * @return array{ok: true, unsupported: list<string>}|array{ok: false, code: string, reason: string, unsupported: list<string>}
     */
    public static function verify($declared, string $language): array {
        if (!is_array($declared) || !array_key_exists('multilingual', $declared)
            || !is_bool($declared['multilingual'])) {
            return self::no('bad_request',
                'declared.multilingual must be present and a boolean; this connector does not '
                . 'infer it from the site, because an inferred "no" delivers one language and calls it success');
        }
        $languages = $declared['languages'] ?? null;
        if (!is_array($languages) || !array_is_list($languages) || $languages === []) {
            return self::no('bad_request', 'declared.languages must be a non-empty list of language codes');
        }
        foreach ($languages as $code) {
            if (!is_string($code) || preg_match(self::LANGUAGE, $code) !== 1) {
                return self::no('bad_request', 'declared.languages holds something that is not a language code');
            }
        }
        if (preg_match(self::LANGUAGE, $language) !== 1) {
            return self::no('bad_request', 'language must be a language code');
        }
        if (!in_array($language, $languages, true)) {
            return self::no('bad_request',
                'this piece names a language the declaration does not cover, so the two disagree about '
                . 'what the run is for');
        }

        // WHAT THE SITE ACTUALLY HAS. The same two hooks the linker needs: a
        // site with no WPML still runs `apply_filters` and `do_action`
        // agreeably, so presence is only answerable by asking whether anything
        // is LISTENING.
        $site_is_multilingual = has_filter('wpml_element_language_details')
                             && has_action('wpml_set_element_language_details');

        if ($declared['multilingual'] && !$site_is_multilingual) {
            return self::no('capability_mismatch',
                'the request declares this site multilingual; this site implements no WPML '
                . 'translation-group hooks. Either WPML was removed or disabled here, or the record is wrong',
                $languages);
        }
        if (!$declared['multilingual'] && $site_is_multilingual) {
            return self::no('capability_mismatch',
                'the request declares this site monolingual; this site implements the WPML '
                . 'translation-group hooks. Either the record has not caught up with the site, or a '
                . 'multilingual site is being written to as if it had one language');
        }

        if (!$declared['multilingual']) {
            // A monolingual declaration naming two languages is not a partial
            // outcome to report -- it is a contradiction inside one request,
            // and reporting it as an unsupported language would suggest the
            // site is what is lacking.
            if (count(array_unique($languages)) !== 1) {
                return self::no('bad_request',
                    'a monolingual declaration names more than one language');
            }
            // Another multilingual plugin, or none: nothing reads a post's
            // language back, so the site's locale is all there is. Polylang has
            // its own refusal, `polylang_refusal`.
            if (!self::polylang() && !self::site_locale_is($language)) {
                return self::no('unsupported_language', sprintf(
                    'this site\'s locale is %s and nothing here can place a piece as %s, so nothing was created',
                    get_locale(), $language));
            }
            return ['ok' => true, 'unsupported' => [], 'multilingual' => false];
        }

        // WHICH LANGUAGES THIS SITE CAN SERVE. `wpml_active_languages` is a
        // map keyed by code; a site whose hooks are present but whose answer is
        // not a map has told us nothing, and "nothing" is not "all of them".
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        $active = apply_filters('wpml_active_languages', null);
        $codes  = is_array($active) ? array_map('strval', array_keys($active)) : [];

        $unsupported = array_values(array_filter(
            array_unique($languages),
            static fn (string $code): bool => !in_array($code, $codes, true)
        ));

        if (in_array($language, $unsupported, true)) {
            // Nothing to place, so there is no post to report against. This is
            // the whole point of the class: it is a refusal the operator sees,
            // not a post that quietly appears in the wrong language.
            return self::no('unsupported_language', sprintf(
                'this site has no active WPML language %s, so the piece cannot be placed in it',
                $language
            ), $unsupported);
        }
        return ['ok' => true, 'unsupported' => $unsupported, 'multilingual' => true];
    }

    /**
     * RECORD THE PIECE'S LANGUAGE WITH WPML, AND READ BACK WHAT WPML KEPT.
     *
     * Placing a post is not telling WPML what language it is in. Nothing did,
     * so every post `/content` created took the site's DEFAULT language while
     * the reply named the language that was asked for: a piece sent as `de` was
     * stored as `en` under a `201` saying `placed: ["de"]`.
     *
     * `trid` is null, which has WPML invent a new group. That is the only safe
     * value here and only because the post is NEW: WPML's own documentation for
     * this action warns that an unestablished group *"will create a new trid for
     * the element causing any potential translation relations to/from it to
     * disappear"*. Associating translations is `/translation-group`'s write, and
     * this must never be called for a post that already existed.
     *
     * THE RETURN IS THE SITE'S ANSWER, NOT THE ARGUMENT. It is read back
     * through the same filter `/translation-group` reads, with `false` as the
     * default for the same reason: `apply_filters` hands the default straight
     * back when nothing answers, so a silent site must not be readable as
     * agreement. A caller gets `placed: []` and a reason rather than a success
     * naming a language the site did not keep.
     *
     * @param int $post_id The post just created.
     * @param string $element_type WPML's element type, e.g. `post_post`.
     * @param string $language The language the piece was published in.
     * @return string|null The language WPML now holds, or null if it could not
     *         be read at all.
     */
    public static function record(int $post_id, string $element_type, string $language): ?string {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        do_action('wpml_set_element_language_details', [
            'element_id'           => $post_id,
            'element_type'         => $element_type,
            'trid'                 => null,
            'language_code'        => $language,
            'source_language_code' => null,
        ]);
        return self::stored_language($post_id, $element_type);
    }

    /**
     * WHAT LANGUAGE WPML HOLDS FOR ONE ELEMENT, or null when it will not say.
     *
     * Separate from `record` so the repeat path can ask without writing: a post
     * that already exists must be reported on, never re-grouped.
     *
     * @return string|null
     */
    public static function stored_language(int $post_id, string $element_type): ?string {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        $details = apply_filters('wpml_element_language_details', false, [
            'element_id'   => $post_id,
            'element_type' => $element_type,
        ]);
        if (!is_object($details) || !isset($details->language_code)) {
            return null;
        }
        $code = $details->language_code;
        return is_string($code) && $code !== '' ? $code : null;
    }

    /** `de` on `de_DE`, or `pt-br` on `pt_BR`; never another region or script. */
    private static function site_locale_is(string $language): bool {
        // Two subtags at most: `_formal` and `_informal` name no language.
        $parts = explode('-', strtolower(str_replace('_', '-', get_locale())));
        return $language === $parts[0] || $language === implode('-', array_slice($parts, 0, 2));
    }

    /** Whether Polylang is here: it implements none of the WPML hooks `verify` asks about. */
    public static function polylang(): bool {
        return function_exists('pll_default_language') && function_exists('pll_get_post_language');
    }

    /**
     * Whether WPML or Polylang SAYS it does not translate this post type. No
     * answer (WPML's filter handing back the null default) is not a "no".
     */
    public static function untranslated(string $post_type, bool $multilingual): bool {
        if ($multilingual) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
            return apply_filters('wpml_is_translated_post_type', null, $post_type) === false;
        }
        return self::polylang() && pll_is_translated_post_type($post_type) === false;
    }

    /**
     * On a Polylang site, only the default language may be placed. A site that
     * names no default is refused too.
     *
     * @return array{ok: false, code: string, reason: string}|null
     */
    public static function polylang_refusal(string $language): ?array {
        if (!self::polylang() || pll_default_language() === $language) {
            return null;
        }
        return ['ok' => false, 'code' => self::POLYLANG_REFUSAL, 'reason' => sprintf(
            'this site runs Polylang and %s is not its default language; the connector can only '
            . 'place a piece in the default language, so nothing was created', $language)];
    }

    /**
     * @param list<string> $unsupported
     * @return array{ok: false, code: string, reason: string, unsupported: list<string>}
     */
    private static function no(string $code, string $reason, array $unsupported = []): array {
        return ['ok' => false, 'code' => $code, 'reason' => $reason,
                'unsupported' => array_values(array_unique($unsupported))];
    }
}

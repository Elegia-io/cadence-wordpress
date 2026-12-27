<?php
/**
 * MULTILINGUAL IS DECLARED, NEVER DETECTED.
 *
 * The failure this exists to make impossible: Cadence probes the site, finds no
 * translation plugin, quietly publishes one language and REPORTS SUCCESS. A multilingual
 * site's translation run then ships a single language and nothing anywhere
 * says so -- an absence that reads as the reassuring answer, which is the most
 * expensive shape a check can have.
 *
 * So the request declares whether the site is multilingual and which
 * languages the run covers; this class reports what the site actually has; and
 * a disagreement REFUSES. Multilingual means the site runs WPML or Polylang.
 * The refusal names which side disagreed: the plugin may have been removed
 * from the site, or the declaration may simply be wrong -- and those need
 * different fixes.
 *
 * One plugin serves both kinds of site. There is no monolingual build: with
 * two artifacts, "is this site multilingual" is answered by whichever zip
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

    /** A bare lowercase language code: `de`, `pt-br`, `zh-hant-hk`. */
    private const LANGUAGE = '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/';

    /** Every code `verify` can refuse with. Published so the REST layer can be
     *  tested for covering all of them rather than the ones its tests named. */
    public const REFUSAL_CODES = ['bad_request', 'capability_mismatch', 'unsupported_language'];

    /** A site declared monolingual takes Polylang's default language and no other. */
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

        // WHAT THE SITE ACTUALLY HAS.
        $backend = CadenceLanguages::backend();

        // EITHER WAY IT IS DECLARED: with two plugins keeping a language for
        // each post, a read-back from one says nothing about the other.
        if ($backend === CadenceLanguages::BOTH) {
            return self::no('capability_mismatch',
                'this site runs WPML and Polylang at the same time, so which of them says what language '
                . 'a post is in cannot be told. Disable one of the two; nothing was created');
        }
        if ($declared['multilingual'] && $backend === null) {
            return self::no('capability_mismatch',
                'the request declares this site multilingual; this site answers for neither WPML nor '
                . 'Polylang. Either the translation plugin was removed or disabled here, or the record is wrong',
                $languages);
        }
        if (!$declared['multilingual'] && $backend === CadenceLanguages::WPML) {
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
            if ($backend === null && !self::site_locale_is($language)) {
                return self::no('unsupported_language', sprintf(
                    'this site\'s locale is %s and nothing here can place a piece as %s, so nothing was created',
                    get_locale(), $language));
            }
            return ['ok' => true, 'unsupported' => [], 'multilingual' => false];
        }

        // WHICH LANGUAGES THIS SITE CAN SERVE.
        $codes = CadenceLanguages::active();

        $unsupported = array_values(array_filter(
            array_unique($languages),
            static fn (string $code): bool => !in_array($code, $codes, true)
        ));

        if (in_array($language, $unsupported, true)) {
            // Nothing to place, so there is no post to report against. This is
            // the whole point of the class: it is a refusal the operator sees,
            // not a post that quietly appears in the wrong language.
            return self::no('unsupported_language', sprintf(
                'the language %s is not active on this site, so the piece cannot be placed in it',
                $language
            ), $unsupported);
        }
        return ['ok' => true, 'unsupported' => $unsupported, 'multilingual' => true];
    }

    /**
     * RECORD THE PIECE'S LANGUAGE, AND READ BACK WHAT THE SITE KEPT.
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
     * POLYLANG FILES A NEW POST BY ITSELF, under its default language, so there
     * the post is moved, and only when it has to be. The same rule holds for a
     * different reason: setting the language of a post that already has
     * translations rewrites its group. A type Polylang does not translate is
     * left alone, because it would store a language the site never shows.
     *
     * THE RETURN IS THE SITE'S ANSWER, NOT THE ARGUMENT. It is read back
     * through what `/translation-group` reads. Polylang's own return is not it:
     * it says false for a failure and for a language that was already right. A
     * caller gets `placed: []` and a reason rather than a success naming a
     * language the site did not keep.
     *
     * @param int $post_id The post just created.
     * @param string $element_type WPML's element type, e.g. `post_post`.
     * @param string $language The language the piece was published in.
     * @return string|null The language the site now holds, or null if it could
     *         not be read at all.
     */
    public static function record(int $post_id, string $element_type, string $language): ?string {
        if (CadenceLanguages::backend() === CadenceLanguages::POLYLANG) {
            if (!self::untranslated((string) get_post_type($post_id))
                    && CadenceLanguages::language_of($post_id, $element_type) !== $language) {
                pll_set_post_language($post_id, $language);
                if (CadenceLanguages::language_of($post_id, $element_type) === $language) {
                    self::translate_default_category($post_id, $language);
                }
            }
            return CadenceLanguages::language_of($post_id, $element_type);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        do_action('wpml_set_element_language_details', [
            'element_id'           => $post_id,
            'element_type'         => $element_type,
            'trid'                 => null,
            'language_code'        => $language,
            'source_language_code' => null,
        ]);
        return CadenceLanguages::language_of($post_id, $element_type);
    }

    /**
     * WordPress gave the new post the site's default category before the post
     * had its language, so a moved post still sits in the default language's
     * one. Swapped for its translation where the site has one; no term is made.
     */
    private static function translate_default_category(int $post_id, string $language): void {
        $default = (int) get_option('default_category');
        $held = wp_get_object_terms($post_id, 'category', ['fields' => 'ids']);
        if (!is_array($held) || array_map('intval', $held) !== [$default]) {
            return;
        }
        $translated = (int) pll_get_term($default, $language);
        if ($translated > 0 && $translated !== $default) {
            wp_set_object_terms($post_id, [$translated], 'category');
        }
    }

    /** `de` on `de_DE`, or `pt-br` on `pt_BR`; never another region or script. */
    private static function site_locale_is(string $language): bool {
        // Two subtags at most: `_formal` and `_informal` name no language.
        $parts = explode('-', strtolower(str_replace('_', '-', get_locale())));
        return $language === $parts[0] || $language === implode('-', array_slice($parts, 0, 2));
    }

    /** Whether Polylang is here: it implements neither WPML hook `CadenceLanguages::backend` asks about. */
    public static function polylang(): bool {
        return function_exists('pll_default_language') && function_exists('pll_get_post_language');
    }

    /**
     * Whether WPML or Polylang SAYS it does not translate this post type. No
     * answer (WPML's filter handing back the null default) is not a "no".
     */
    public static function untranslated(string $post_type): bool {
        switch (CadenceLanguages::backend()) {
            case CadenceLanguages::WPML:
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
                return apply_filters('wpml_is_translated_post_type', null, $post_type) === false;
            case CadenceLanguages::POLYLANG:
                return pll_is_translated_post_type($post_type) === false;
            default:
                return false;
        }
    }

    /**
     * On a Polylang site declared monolingual, only the default language may be
     * placed. A site that names no default is refused too.
     *
     * @return array{ok: false, code: string, reason: string}|null
     */
    public static function polylang_refusal(string $language): ?array {
        if (!self::polylang() || pll_default_language() === $language) {
            return null;
        }
        return ['ok' => false, 'code' => self::POLYLANG_REFUSAL, 'reason' => sprintf(
            'this site runs Polylang, %s is not its default language and the request declares the site '
            . 'monolingual, so nothing was created; declare the site multilingual to place a piece in '
            . 'another of its languages', $language)];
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

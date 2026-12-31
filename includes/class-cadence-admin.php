<?php
/**
 * How a human issues and withdraws a key.
 *
 * A THIN VIEW OVER `CadenceKey`, on purpose. Every decision -- what a key may
 * grant, what is stored, what revocation does -- lives in that class, where the
 * test suite can reach it without a WordPress. What is here is the screen: read
 * the form, call the model, print the answer. Anything this file decided by
 * itself would be a decision nothing runs a test against.
 *
 * Settings -> Cadence Connector. `manage_options` and a nonce, because a screen
 * that mints a publishing credential is worth exactly as much as the weakest
 * way of reaching it.
 *
 * @package cadence-connector
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceAdmin {

    public const PAGE   = 'cadence-connector';
    public const ACTION = 'cadence_connector_keys';

    /**
     * WHERE A JUST-ISSUED SECRET WAITS FOR THE REDIRECT TO LAND, per user.
     *
     * IT USED TO TRAVEL AS `?issued=<the key>`. A secret in a query string is
     * in the web server's access log, in the browser's history, and in the
     * `Referer` of whatever the next click asks for -- all of it written down
     * by parties this plugin does not control, and none of it undone by the
     * screen showing the key only once. Brevity is not confidentiality.
     *
     * KEYED BY THE USER AND NOT BY A HANDLE IN THE URL. A handle would be a
     * bearer token for the secret, which is the same leak one indirection out;
     * whoever issued the key is the one who reads it back, and reading takes
     * the `manage_options` session that issued it. Deleted on the first read
     * and expiring on its own, so a secret nobody collected does not sit in
     * the options table until someone does.
     */
    private const STASH  = 'cadence_connector_issued_';

    /** How long an uncollected secret waits. One redirect, not one session. */
    private const STASH_TTL = 60;

    /** The "Release from Cadence" row action's admin-post action, and its nonce's prefix. */
    public const RELEASE_ACTION = 'cadence_connector_release';

    /** The bulk actions on the list screen of a type whose posts are adopted only once offered. */
    public const OFFER = 'cadence_offer';
    public const WITHDRAW = 'cadence_withdraw_offer';

    /** Where the outcome of a release, or of an offer, waits for the redirect to land, per user. */
    private const RELEASE_NOTICE = 'cadence_connector_released_';

    public static function boot(): void {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
        add_filter('post_row_actions', [self::class, 'row_actions'], 10, 2);
        add_filter('page_row_actions', [self::class, 'row_actions'], 10, 2);
        add_action('admin_post_' . self::RELEASE_ACTION, [self::class, 'handle_release']);
        add_action('admin_notices', [self::class, 'release_notice']);
        add_action('add_meta_boxes', [self::class, 'history_box'], 10, 2);
        add_action('admin_init', [self::class, 'offer_hooks']);
        add_filter('display_post_states', [self::class, 'offer_state'], 10, 2);
    }

    /** The bulk actions, on each list screen that needs them. On `admin_init`, once every type is registered. */
    public static function offer_hooks(): void {
        foreach (get_post_types() as $type) {
            if (CadenceAdoptRequest::needs_offer($type)) {
                add_filter('bulk_actions-edit-' . $type, [self::class, 'offer_actions']);
                add_filter('handle_bulk_actions-edit-' . $type, [self::class, 'handle_offer'], 10, 3);
            }
        }
    }

    public static function offer_actions(array $actions): array {
        if (current_user_can('manage_options')) {
            $actions[self::OFFER]    = __('Offer to Cadence', 'cadence-connector');
            $actions[self::WITHDRAW] = __('Withdraw offer to Cadence', 'cadence-connector');
        }
        return $actions;
    }

    /**
     * WordPress has checked the list screen's nonce before it asks this filter,
     * and asks it of any user who may edit posts of the type: `manage_options`
     * is asked here, whatever the menu showed.
     */
    public static function handle_offer($redirect, $action, $post_ids) {
        if ($action !== self::OFFER && $action !== self::WITHDRAW) {
            return $redirect;
        }
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to offer posts to Cadence.', '', ['response' => 403]);
        }
        $offer = $action === self::OFFER;
        $done = 0;
        foreach ((array) $post_ids as $post_id) {
            $done += CadenceAdoptRequest::set_offer((int) $post_id, $offer) ? 1 : 0;
        }
        $message = $offer
            /* translators: 1: how many posts were offered, 2: how many were selected. */
            ? __('Offered to Cadence: %1$d of %2$d selected.', 'cadence-connector')
            /* translators: 1: how many posts are no longer offered, 2: how many were selected. */
            : __('No longer offered to Cadence: %1$d of %2$d selected. A post Cadence has already adopted stays adopted until you release it.', 'cadence-connector');
        $selected = count((array) $post_ids);
        set_transient(self::RELEASE_NOTICE . get_current_user_id(),
                      ['ok' => $done === $selected, 'message' => sprintf($message, $done, $selected)],
                      self::STASH_TTL);
        return $redirect;
    }

    /** "Offered to Cadence", beside the title on the list screen. */
    public static function offer_state($states, $post) {
        if ($post instanceof WP_Post && CadenceAdoptRequest::needs_offer($post->post_type)
                && CadenceAdoptRequest::offered($post->ID)) {
            $states['cadence_offered'] = __('Offered to Cadence', 'cadence-connector');
        }
        return $states;
    }

    /**
     * THE CONFIRMED-REWRITE HISTORY, on the edit screen of a post that has
     * one and for a user who may edit that post. A post with no confirmation
     * gets no box, so it does not sit empty on every post of the site. No
     * screen is named, so it appears on whichever post type is being edited.
     */
    public static function history_box(string $post_type, $post): void {
        if (!$post instanceof WP_Post || !current_user_can('edit_post', $post->ID)
                || CadenceReplaceRequest::confirmations($post->ID) === []) {
            return;
        }
        add_meta_box('cadence_rewrite_history', __('Confirmed rewrites', 'cadence-connector'),
                     [self::class, 'history_render'], null, 'side');
    }

    /**
     * Read-only: the record's wording, newest first, and no field a browser
     * could submit with the post. The record holds no time, and the rows are
     * stored in the order they were spent, so that order reversed is newest
     * first.
     */
    public static function history_render($post): void {
        if (!$post instanceof WP_Post || !current_user_can('edit_post', $post->ID)) {
            return;
        }
        $rows = CadenceReplaceRequest::confirmations($post->ID);
        if ($rows === []) {
            return;
        }
        echo '<p>' . esc_html(__('Newest first.', 'cadence-connector')) . '</p><ol reversed>';
        foreach (array_reverse($rows) as $row) {
            echo '<li>' . esc_html(self::history_label($row['kind'])) . '</li>';
        }
        echo '</ol>';
    }

    /**
     * `CadenceReplaceRequest::KIND_NOTES`, translatable. Spelled out here
     * because a translation tool reads only literal strings.
     */
    public static function history_label(string $kind): string {
        switch ($kind) {
            case 'text':
                return __('client confirmed this text', 'cadence-connector');
            case 'retranslate':
                return __('client asked for a new translation', 'cadence-connector');
            case 'slug':
                return __('client confirmed this slug change', 'cadence-connector');
            default:
                return __('the kind of confirmation could not be read', 'cadence-connector');
        }
    }

    /**
     * "RELEASE FROM CADENCE", on a post carrying the adoption record and for a
     * user holding `manage_options`, the authority that issues keys. The link
     * carries a nonce bound to this post: a GET that changes the site with no
     * nonce is a request any page the administrator visits can make.
     */
    public static function row_actions(array $actions, $post): array {
        if (!$post instanceof WP_Post || !current_user_can('manage_options')
                || get_post_meta($post->ID, CadenceAdoptRequest::ADOPTED_META, true) === '') {
            return $actions;
        }
        $url = wp_nonce_url(add_query_arg(['action' => self::RELEASE_ACTION, 'post' => $post->ID],
                                          admin_url('admin-post.php')),
                            self::RELEASE_ACTION . '_' . $post->ID);
        $actions['cadence_release'] = '<a href="' . esc_url($url) . '">' . esc_html('Release from Cadence') . '</a>';
        return $actions;
    }

    /**
     * The row action's request: `manage_options`, then this post's nonce, then
     * the release rows with no key and no signature. Every decision about the
     * post is `CadenceAdoptRequest::release_by_admin`'s.
     */
    public static function handle_release(): void {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to release posts from Cadence.', '', ['response' => 403]);
        }
        $raw = (string) (wp_unslash($_GET)['post'] ?? '');
        $post_id = ctype_digit($raw) ? (int) $raw : 0;
        check_admin_referer(self::RELEASE_ACTION . '_' . $post_id);
        $result = CadenceAdoptRequest::release_by_admin($post_id);
        set_transient(self::RELEASE_NOTICE . get_current_user_id(),
                      ['ok' => ($result['ok'] ?? false) === true, 'message' => self::release_message($post_id, $result)],
                      self::STASH_TTL);
        $type = $post_id > 0 ? get_post_type($post_id) : false;
        wp_safe_redirect(add_query_arg(['post_type' => is_string($type) ? $type : 'post'],
                                       admin_url('edit.php')));
        exit;
    }

    /** The outcome of the last release or offer, once, as an admin notice. */
    public static function release_notice(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $key = self::RELEASE_NOTICE . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice) || !is_string($notice['message'] ?? null)) {
            return;
        }
        delete_transient($key);
        echo '<div class="notice ' . (($notice['ok'] ?? false) === true ? 'notice-success' : 'notice-error')
            . ' is-dismissible"><p>' . esc_html($notice['message']) . '</p></div>';
    }

    /** What happened, in plain words. */
    public static function release_message(int $post_id, array $result): string {
        if (($result['ok'] ?? false) === true) {
            return sprintf('Post %d was released from Cadence. Its text, status and translations are unchanged, '
                . 'and Cadence can no longer link it.', $post_id);
        }
        $why = [
            'wpml_unavailable' => 'this site does not run exactly one translation plugin, WPML or Polylang, so its '
                . 'translation group cannot be checked.',
            'post_missing'     => 'it could not be found.',
            'not_adopted'      => 'Cadence did not adopt it, so there is nothing to release.',
            'group_unknown'    => 'the site\'s translation plugin could not say which posts translate it. Try '
                . 'again later.',
            'already_grouped'  => 'it has translations. Remove it from its translation group in the site\'s '
                . 'translation plugin first, '
                . 'then release it.',
        ];
        if (($result['code'] ?? null) === 'adopt_failed') {
            return sprintf('Post %d was only partly released. Release it again to finish.', $post_id);
        }
        return sprintf('Post %d was not released: %s', $post_id,
                       $why[$result['code'] ?? ''] ?? 'the site refused the change.');
    }

    public static function menu(): void {
        add_options_page('Cadence Connector', 'Cadence Connector', 'manage_options',
                         self::PAGE, [self::class, 'screen']);
    }

    /** The form post: issue one, or revoke one. Nothing else. */
    public static function handle(): void {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to manage Cadence connector keys.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $error  = '';
        $post   = wp_unslash($_POST);
        $do = (string) ($post['do'] ?? '');
        $id = sanitize_text_field((string) ($post['id'] ?? ''));
        if ($do === 'revoke') {
            CadenceKey::revoke($id);
        } elseif ($do === 'category') {
            $category = absint($post['category'] ?? 0);
            if ($category > 0) {
                update_option(CadenceContentRequest::CATEGORY_OPTION, $category, false);
            } else {
                delete_option(CadenceContentRequest::CATEGORY_OPTION);
            }
        } elseif ($do === 'attest') {
            // THE ONLY WAY A VERIFYING KEY EVER GETS ONTO THIS SITE, and it is
            // a human pasting it behind `manage_options`. There is no upload
            // route and no API write channel, and adding one would be the end
            // of the property: whoever can set the verifying key can sign
            // anything as this tenant, so a grant that could set it would BE
            // the boundary this whole feature draws. The cost is an operator
            // typing 44 characters during a rotation, once.
            //
            // The value goes over UNJUDGED, exactly as the publish scope does.
            // Whether it is base64, 32 bytes, a name already taken or a third
            // entry is `CadenceKey`'s question; deciding it here would be a
            // decision nothing runs a test against, and a wrong paste stored
            // silently surfaces as `mismatch` on a client's site -- a refusal
            // that says the body was tampered with, over a typo.
            $result = CadenceKey::add_verify_key(
                $id,
                sanitize_text_field((string) ($post['kid'] ?? '')),
                sanitize_text_field((string) ($post['public_key'] ?? ''))
            );
            if (is_string($result)) {
                $error = $result;
            }
        } elseif ($do === 'attest_remove') {
            CadenceKey::remove_verify_key($id, sanitize_text_field((string) ($post['kid'] ?? '')));
        } elseif ($do === 'unsigned_on' || $do === 'unsigned_off') {
            // WHO SET IT AND WHEN, recorded at the one moment there is a human
            // to record. `get_current_user_id` and not a value the form
            // posted: a provenance field a form can choose is a provenance
            // field an operator can disown.
            CadenceKey::set_unsigned_ok($id, $do === 'unsigned_on', get_current_user_id());
        } else {
            $capabilities = array_values(array_intersect(
                CadenceKey::CAPABILITIES,
                array_map('sanitize_text_field', (array) ($post['caps'] ?? []))
            ));
            // THE PUBLISH SCOPE, SPLIT AND HANDED OVER UNJUDGED. Blank is
            // null -- "any registered type", the key this plugin issued before
            // the field existed -- and anything else is the list as typed.
            // Whether a name in it is a post type this site registers is
            // `CadenceKey`'s question, asked of the site with
            // `post_type_exists`; deciding it here would be a decision nothing
            // runs a test against, and dropping an unknown name silently would
            // issue a key narrower than the operator asked for without saying
            // so. A typo comes back as the error this screen prints.
            $typed = sanitize_text_field((string) ($post['post_types'] ?? ''));
            $post_types = trim($typed) === ''
                ? null
                : array_values(array_filter(array_map('trim', explode(',', $typed)),
                                            static fn (string $t): bool => $t !== ''));
            // The author goes through as it was posted. Whether it names a
            // user this site has is `CadenceKey`'s question, not this file's.
            $result = CadenceKey::issue(sanitize_text_field((string) ($post['label'] ?? '')), $capabilities,
                                        sanitize_text_field((string) ($post['author'] ?? '')),
                                        $post_types);
            if (is_string($result)) {
                $error = $result;
            } else {
                // SHOWN ONCE, ON THE NEXT RENDER, AND NOWHERE AFTER -- and
                // NOT in the URL that gets there. Not mailed, not logged:
                // what the site keeps is a hash, and a key nobody wrote down
                // is a key that gets revoked and reissued, which is the
                // outcome this screen wants anyway.
                set_transient(self::STASH . get_current_user_id(), $result['secret'],
                              self::STASH_TTL);
            }
        }
        // NO `issued` ARGUMENT AT ALL, not even a flag: the screen asks the
        // stash whether there is a secret to show, so there is nothing here for
        // a log or a `Referer` to carry. `error` is a code from
        // `CadenceKey::ERRORS`, never the sentence.
        wp_safe_redirect(add_query_arg(array_filter([
            'page'   => self::PAGE,
            'error'  => array_search($error, CadenceKey::ERRORS, true),
        ]), admin_url('options-general.php')));
        exit;
    }

    public static function screen(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        echo '<div class="wrap"><h1>Cadence Connector</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a code this screen's own redirect set, only looked up in a fixed list; it changes no state.
        $code = $_GET['error'] ?? null;
        if (is_string($code) && isset(CadenceKey::ERRORS[$code])) {
            echo '<div class="notice notice-error"><p>' . esc_html(CadenceKey::ERRORS[$code]) . '</p></div>';
        }
        // TAKEN, NOT READ: the stash is deleted in the same call that answers
        // it, so a reload of this screen shows the key once and never again --
        // which is what the old `?issued=` could not promise, since the URL a
        // reload re-sends still had the key in it.
        $issued = self::take_issued();
        if ($issued !== '') {
            echo '<div class="notice notice-warning"><p>Copy this key now; it is not shown again.</p><p><code>'
                . esc_html($issued) . '</code></p></div>';
        }
        // EVERY KEY PUBLISHING UNSIGNED, NAMED, AT THE TOP OF THE SCREEN.
        //
        // One notice per key and never a single "some keys are exempt": an
        // operator with four tenants has to know WHICH one is unattested, and
        // a notice that made them go and check each row is a notice that gets
        // dismissed. Nothing at all is printed when no key carries it, so the
        // warning stays a warning rather than furniture.
        foreach (CadenceKey::all() as $warn_id => $warn_record) {
            // PHP casts an all-digit id to an int array key on the way out of
            // `CadenceKey::all()`; cast it back before it reaches a function
            // typed `string $id`, or a key like `1234567890123456` fatals here.
            $warn_id = (string) $warn_id;
            // A malformed record authorises nothing, signed or not.
            $flag = isset($warn_record['malformed']) ? null : CadenceKey::unsigned_ok($warn_id);
            if ($flag === null) {
                continue;
            }
            echo '<div class="notice notice-warning"><p>'
                . 'Key <strong>' . esc_html((string) $warn_record['label']) . '</strong> '
                . '(<code>' . esc_html($warn_id) . '</code>) sends requests WITHOUT a signature: '
                . 'a request that carries no attestation header is accepted. '
                . 'Set ' . esc_html(date_i18n('Y-m-d H:i', $flag['set_at']))
                . ($flag['by_user'] !== null
                    ? ' by ' . esc_html(get_the_author_meta('display_name', $flag['by_user'])
                                        ?: '#' . $flag['by_user'])
                    : '')
                . (time() >= $flag['expires_at']
                    ? '; it EXPIRED ' . esc_html(date_i18n('Y-m-d H:i', $flag['expires_at']))
                      . ' and an unsigned request is now refused'
                    : '; it expires ' . esc_html(date_i18n('Y-m-d H:i', $flag['expires_at'])))
                . '. A request that carries a BAD signature is still refused.'
                . '</p></div>';
        }
        echo '<table class="widefat"><thead><tr><th>Label</th><th>Id</th><th>Grants</th><th>Creates in</th><th>Byline</th><th>Attestation</th><th>State</th><th></th></tr></thead><tbody>';
        foreach (CadenceKey::all() as $id => $record) {
            // Same all-digit-id cast as above.
            $id = (string) $id;
            // A RECORD THIS SITE CANNOT READ is refused at every use. It is
            // listed so that a human can see it and revoke it.
            if (isset($record['malformed'])) {
                echo '<tr><td>' . esc_html($record['label']) . '</td><td><code>' . esc_html($id) . '</code></td>'
                    . '<td colspan="4"><em>malformed: its stored ' . esc_html($record['malformed'])
                    . ' cannot be read, so every request with this key is refused. Revoke it and issue a new one.</em></td>'
                    . '<td>' . ($record['revoked_at'] === null ? 'malformed' : 'revoked') . '</td><td>';
                if ($record['revoked_at'] === null) {
                    self::form(['do' => 'revoke', 'id' => $id], 'Revoke');
                }
                echo '</td></tr>';
                continue;
            }
            echo '<tr><td>' . esc_html((string) $record['label']) . '</td>'
                . '<td><code>' . esc_html($id) . '</code></td>'
                . '<td>' . esc_html(implode(', ', $record['caps'])) . '</td>'
                // A KEY THAT NAMES NO POST TYPE says so here, and the row reads
                // as what it is: a key that may create in any type this site
                // registers. Keys issued before the field existed are all of
                // them, and re-issuing is the fix -- the same shape as the
                // byline below.
                . '<td>' . (isset($record['post_types'])
                    ? esc_html(implode(', ', (array) $record['post_types']))
                    : 'any type (re-issue to scope)') . '</td>'
                // A KEY ISSUED BEFORE KEYS CARRIED A BYLINE says so here.
                // Posts it creates have no author, as they always have; this
                // is the only place that fact is visible, and re-issuing the
                // key is the fix.
                . '<td>' . (isset($record['author'])
                    // Empty for a user deleted since: the id is then what
                    // there is to show, and blank would read as no byline.
                    ? esc_html(get_the_author_meta('display_name', (int) $record['author'])
                               ?: '#' . (int) $record['author'])
                    : 'none (re-issue to set one)') . '</td>'
                . '<td>' . wp_kses(self::attestation_cell($id),
                    ['code' => [], 'br' => [], 'em' => []]) . '</td>'
                . '<td>' . ($record['revoked_at'] === null ? 'active' : 'revoked') . '</td><td>';
            if ($record['revoked_at'] === null) {
                self::form(['do' => 'revoke', 'id' => $id], 'Revoke');
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        self::category_form();
        self::attestation_forms();
        echo '<h2>Issue a key</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<p><label>Tenant label <input name="label" required></label></p>';
        // The byline posts made with this key will carry. Defaulted to whoever
        // is on this screen, who holds `manage_options` -- that is what reached
        // it -- and so is a real user of this site by construction. It grants
        // the key nothing; it is a name on a post.
        echo '<p>Byline author ';
        wp_dropdown_users(['name' => 'author', 'selected' => get_current_user_id()]);
        echo '</p>';
        // THE POST TYPES `content.publish` MAY CREATE IN. Free text and not a
        // list of checkboxes: a site's post types are registered by its own
        // plugins and a type this screen did not know to offer is exactly the
        // custom type a tenant's pipeline publishes into. What a checkbox list
        // buys -- no typos -- `CadenceKey::issue` buys instead by asking the
        // site, at the one moment a human is here to read the answer.
        echo '<p><label>Creates in <input name="post_types" placeholder="post, page">'
            . '</label><br><em>Comma-separated post types. Leave blank for any type '
            . 'this site registers.</em></p>';
        foreach (CadenceKey::CAPABILITIES as $capability) {
            echo '<p><label><input type="checkbox" name="caps[]" value="' . esc_attr($capability) . '"> '
                . esc_html($capability) . '</label></p>';
        }
        echo '<p><button class="button button-primary">Issue</button></p></form></div>';
    }

    /** The one site-wide setting: the category new posts go into. */
    private static function category_form(): void {
        echo '<h2>Category for new posts</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<input type="hidden" name="do" value="category">';
        echo '<p>';
        // ALWAYS THE DEFAULT LANGUAGE'S CATEGORIES, whatever the admin bar says:
        // in another language's list the saved one is missing, the select shows
        // "default", and Save would clear the choice.
        $args = ['name' => 'category', 'taxonomy' => 'category', 'hide_empty' => false,
            'hierarchical' => true, 'show_option_none' => 'WordPress default category', 'option_none_value' => '0',
            'selected' => (int) get_option(CadenceContentRequest::CATEGORY_OPTION)];
        $backend = CadenceLanguages::backend();
        if ($backend === CadenceLanguages::POLYLANG) {
            $args['lang'] = pll_default_language();
        } elseif ($backend === CadenceLanguages::WPML) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
            do_action('wpml_switch_language', apply_filters('wpml_default_language', null));
        }
        wp_dropdown_categories($args);
        if ($backend === CadenceLanguages::WPML) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook; null restores the request's language.
            do_action('wpml_switch_language', null);
        }
        echo ' <button class="button">Save</button></p>';
        echo '<p><em>Posts Cadence creates from now on go into this category. On a WPML or Polylang site, into '
            . 'its translation in the post\'s language; where it has none, WordPress\'s default applies. '
            . 'Existing posts are not changed.</em></p></form>';
    }

    /**
     * WHICH PUBLIC KEYS THIS CONNECTOR KEY HOLDS, in its own row.
     *
     * The kid and never the key: the bytes are public and printing them would
     * still fill a column with 44 characters nobody reads, and the kid is what
     * a reply names and therefore what an operator compares against.
     */
    private static function attestation_cell(string $id): string {
        $keys = CadenceKey::verify_keys($id);
        if ($keys === []) {
            // NOT BLANK, because blank reads as "fine". A key with no public
            // key refuses every signed publish it is ever presented for.
            return '<em>none: every signed request is refused</em>';
        }
        $out = [];
        foreach ($keys as $record) {
            $out[] = '<code>' . esc_html((string) $record['kid']) . '</code>';
        }
        return implode('<br>', $out);
    }

    /**
     * THE PASTE, THE REMOVAL AND THE EXEMPTION, one form set per key.
     *
     * Below the table rather than inside it, because a 44-character field in a
     * table cell is unusable and because these are the three acts an operator
     * performs during a rotation: paste the arriving key, watch the replies
     * name it, remove the retiring one.
     */
    private static function attestation_forms(): void {
        $keys = array_filter(CadenceKey::all(), static fn (array $record): bool => !isset($record['malformed']));
        if ($keys === []) {
            return;
        }
        echo '<h2>Attestation keys</h2>';
        echo '<p>The public half of the key the pipeline signs with. Paste it here by hand: '
            . 'there is no upload route and no API that can write it, deliberately: whoever can '
            . 'set this key can sign anything as this tenant. A key may hold '
            . esc_html((string) CadenceKey::MAX_VERIFY_KEYS)
            . ' at once, so a rotation has an overlap window; remove the retired one to make room '
            . 'for the next.</p>';
        foreach ($keys as $id => $record) {
            // Same all-digit-id cast as above.
            $id = (string) $id;
            echo '<h3>' . esc_html((string) $record['label'])
                . ' <code>' . esc_html($id) . '</code></h3>';
            foreach (CadenceKey::verify_keys($id) as $stored) {
                echo '<p><code>' . esc_html((string) $stored['kid']) . '</code> ';
                self::form(['do' => 'attest_remove', 'id' => $id, 'kid' => (string) $stored['kid']],
                           'Remove');
                echo '</p>';
            }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field(self::ACTION);
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
            echo '<input type="hidden" name="do" value="attest">';
            echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
            echo '<p><label>Key id <input name="kid" placeholder="16 lowercase hex" required>'
                . '</label> <label>Public key '
                . '<input name="public_key" size="50" placeholder="base64, 32 bytes" required>'
                . '</label> <button class="button">Add</button></p></form>';
            // THE EXEMPTION, BESIDE THE KEY IT APPLIES TO and never a global
            // switch: it is a per-tenant migration state, and a site-wide one
            // would be turned on for the tenant that needed it and left on for
            // the three that did not.
            if (CadenceKey::unsigned_ok($id) === null) {
                self::form(['do' => 'unsigned_on', 'id' => $id],
                           'Allow unsigned requests from this key');
            } else {
                self::form(['do' => 'unsigned_off', 'id' => $id],
                           'Require a signature from this key');
            }
        }
    }

    /**
     * THE JUST-ISSUED SECRET, ONCE. Empty when there is none waiting, which is
     * every render but the one after an issue.
     *
     * The delete is unconditional and comes before the return: a secret this
     * read cannot show -- something else stored a non-string under the key, a
     * second tab got here first -- must not be left behind for a later render
     * either.
     */
    private static function take_issued(): string {
        $slot   = self::STASH . get_current_user_id();
        $issued = get_transient($slot);
        delete_transient($slot);
        return is_string($issued) ? $issued : '';
    }

    /** @param array<string, string> $fields */
    private static function form(array $fields, string $label): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        foreach ($fields as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        echo '<button class="button">' . esc_html($label) . '</button></form>';
    }
}

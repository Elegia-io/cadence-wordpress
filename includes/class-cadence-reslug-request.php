<?php
/**
 * Change the slug of a post this key reaches, or refuse.
 *
 * A SLUG IS AN ADDRESS OTHER PEOPLE HOLD. Changing it breaks every link to the
 * old one, so it is never part of a rewrite: it is its own route, it always
 * takes the client's signed confirmation (the same trio `/content/replace`
 * takes for an adopted post), and that confirmation is spent once, in the same
 * meta `/content/replace` spends its own in.
 *
 * AND IT IS BOUND TO THE SLUG THE CALLER SAW. `old_slug` must be the slug the
 * post holds now, read under the row lock; a slug changed by hand since is
 * refused, as a text edited by hand since is refused by `revision`.
 *
 * THE ANSWER IS THE SLUG WORDPRESS STORED, read back: core suffixes a slug
 * another post holds (`-2`), and the caller must learn the one it got.
 *
 * AND THE SLUG IS ALL IT WRITES. The confirmation names a slug, not a text, so
 * `post_name` is written alone with `$wpdb->update`, never `wp_update_post`:
 * that re-saves the whole row through core's save filters, and for a REST
 * request (no `unfiltered_html`) kses strips an `<iframe>` or a `<form>` the
 * client never confirmed losing (issue 45). Core's own slug rules still apply:
 * `sanitize_title` and `wp_unique_post_slug`. `post_updated` fires once the
 * change is committed, so SEO and redirect plugins learn the new address and
 * core keeps the old one redirecting; `save_post` does not fire: no text
 * changed (issue 53).
 *
 * NOTHING READ INSIDE THE TRANSACTION STAYS CACHED. A rolled-back slug left in
 * a persistent object cache would be served as the post's address.
 *
 * DIRECTION OF ERROR, as `/content/replace`: every refusal writes nothing, and
 * every precondition is checked before the single write.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceReslugRequest {

    public const REFUSAL_CODES = [
        'bad_reslug',
        CadenceAttestation::CODE,
        'post_out_of_scope',
        'identifier_mismatch',
        'existing_post_type_out_of_scope',
        'post_adopted',
        'confirmation_wrong_site',
        'confirmation_expired',
        'confirmation_spent',
        'slug_mismatch',
        'no_row_lock',
        'update_failed',
    ];

    /** Every name the reply carries beside the envelope. */
    public const REPLY_FIELDS = ['post_id', 'slug'];

    /**
     * @param array       $body        `piece_id`, `post_id`, `old_slug`, `slug`, `overwrite_adopted`, `site`, `issued_at`.
     * @param array|null  $post_types  the types this key reaches, or null for any.
     * @param string|null $key_id      the asking key's public id.
     * @param string|null $attestation the signature header.
     */
    public static function run(array $body, ?array $post_types, ?string $key_id, ?string $attestation): array {
        $fields = self::validate($body);
        if (is_string($fields)) {
            return self::refuse('bad_reslug', $fields);
        }
        $signable = ['overwrite_adopted' => $fields['overwrite_adopted'] ? 'true' : 'false'] + $fields;
        $attested = CadenceAttestation::verify($attestation, '/content/reslug', $signable, $key_id);
        if ($attested['ok'] !== true) {
            return ['ok' => false, 'code' => $attested['code'], 'reason' => $attested['reason'],
                    'attestation_branch' => $attested['branch']];
        }
        // THE BOUNDARY is `NO_EXEMPTION`, which refuses first and names the
        // branch; this is the tripwire behind it.
        if (($attested['attestation'] ?? null) !== 'verified' || !isset($attested['kid'])) {
            return ['ok' => false, 'code' => CadenceAttestation::CODE, 'attestation_branch' => 'exempt_refused',
                    'reason' => 'this route takes no exemption; nothing was written'];
        }
        $post_id = $fields['post_id'];
        // ONE CODE AND ONE SENTENCE for a post that is not there, not a
        // connector piece, or another key's:
        // the same gate `/content/replace` asks. Only the refusals below it,
        // over a post this key reaches, may say anything finer.
        if (!CadenceReplaceRequest::admits($post_id, $post_types, $key_id)) {
            return CadenceReplaceRequest::out_of_scope();
        }
        if (get_post_meta($post_id, CadenceContentRequest::META, true) !== $fields['piece_id']) {
            return self::refuse('identifier_mismatch', sprintf(
                'post %d is not `%s` on this site; nothing was written', $post_id, $fields['piece_id']));
        }
        // The key's explicit type list, after ownership and the identifier,
        // as on `/content/replace`; it prints the key's own scope, never the
        // post's type.
        if ($post_types !== null && !in_array(get_post_type($post_id), $post_types, true)) {
            return self::refuse('existing_post_type_out_of_scope', sprintf(
                'the piece %s is on a post of a type this key does not publish into; '
                . 'this key publishes into %s, and nothing was written',
                $fields['piece_id'], implode(', ', $post_types)));
        }
        if ($fields['overwrite_adopted'] !== true) {
            return self::refuse('post_adopted', sprintf(
                'changing the slug of post %d needs the client\'s confirmation, and this one says no; '
                . 'nothing was written', $post_id));
        }
        if ($fields['site'] !== CadenceAttestation::site()) {
            return self::refuse('confirmation_wrong_site',
                'the confirmation was signed for another site; nothing was written');
        }
        $at = CadenceAdoptRequest::issued_at($fields['issued_at']);
        if ($at === null || abs(time() - $at) > CadenceAdoptRequest::WINDOW) {
            return self::refuse('confirmation_expired', sprintf(
                'the confirmation is more than %d seconds from this site\'s clock; nothing was written',
                CadenceAdoptRequest::WINDOW));
        }
        $spent = hash('sha256', CadenceAttestation::material('/content/reslug', $signable));

        global $wpdb;
        if ($wpdb->query('START TRANSACTION') === false) {
            return self::refuse('no_row_lock', 'this site would not open a transaction, so the slug '
                . 'cannot be checked and written as one act; nothing was attempted');
        }
        try {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT post_name, post_status, post_type, post_parent FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE",
                $post_id));
            if ($row === null) {
                return self::release($wpdb, $post_id, CadenceReplaceRequest::out_of_scope());
            }
            self::forget($post_id);
            // SPENT BEFORE THE SLUG: a replay after the slug was put back by
            // hand must still be refused as the replay it is.
            if (in_array($spent, (array) get_post_meta($post_id, CadenceReplaceRequest::SPENT_META, false), true)) {
                return self::release($wpdb, $post_id, self::refuse('confirmation_spent', sprintf(
                    'this confirmation already changed the slug of post %d; a new change needs a new '
                    . 'confirmation, and nothing was written', $post_id)));
            }
            if ((string) $row->post_name !== $fields['old_slug']) {
                return self::release($wpdb, $post_id, self::refuse('slug_mismatch', sprintf(
                    'post %d no longer has the slug `%s`; refusing to change an address the caller has '
                    . 'not seen, and nothing was written', $post_id, $fields['old_slug'])));
            }
            $before = get_post($post_id);
            $slug = wp_unique_post_slug(sanitize_title($fields['slug']), $post_id, (string) $row->post_status,
                                        (string) $row->post_type, (int) $row->post_parent);
            if (!$before instanceof WP_Post
                    || $wpdb->update($wpdb->posts, ['post_name' => $slug], ['ID' => $post_id], ['%s'], ['%d']) === false) {
                return self::release($wpdb, $post_id, self::refuse('update_failed', 'WordPress refused the update'));
            }
            // Kind row first, for the reason `CadenceReplaceRequest::write` gives.
            if (!CadenceReplaceRequest::record_kind($post_id, $spent, 'slug')
                    || add_post_meta($post_id, CadenceReplaceRequest::SPENT_META, $spent) === false) {
                return self::release($wpdb, $post_id, self::refuse('update_failed',
                    'the confirmation could not be recorded as spent, so the slug was not kept'));
            }
            // `forget` and not `clean_post_cache`: that one does nothing while
            // invalidation is suspended, and this read would answer the old row.
            self::forget($post_id);
            $after = get_post($post_id);
            if (!$after instanceof WP_Post || $after->post_name === '') {
                return self::release($wpdb, $post_id, self::refuse('update_failed',
                    'the post could not be read back after the change, so the slug was not kept'));
            }
            $wpdb->query('COMMIT');
            // Again after the commit: a request running meanwhile can have
            // cached the old row.
            self::forget($post_id);
            self::announce($post_id, $after, $before);
            // Read after the hooks: a listener may have changed the slug again.
            $post = get_post($post_id);
            return ['ok' => true, 'created' => false, 'attestation' => 'verified',
                    'attestation_kid' => $attested['kid'],
                    'report' => ['post_id' => $post_id,
                                 'slug' => ($post instanceof WP_Post ? $post : $after)->post_name]];
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            self::forget($post_id);
            throw $e;
        }
    }

    private static function release(object $wpdb, int $post_id, array $refusal): array {
        $wpdb->query('ROLLBACK');
        self::forget($post_id);
        return $refusal;
    }

    private static function forget(int $post_id): void {
        clean_post_cache($post_id);
        wp_cache_delete($post_id, 'posts');
        wp_cache_delete($post_id, 'post_meta');
    }

    /**
     * `post_updated`, WITHOUT CORE'S REVISION: it hangs `wp_save_post_revision`
     * on the same action, and for a REST request the copy it would save of this
     * unchanged text goes through kses, a revision that loses markup if anyone
     * restores it.
     */
    private static function announce(int $post_id, WP_Post $after, WP_Post $before): void {
        $revision = has_action('post_updated', 'wp_save_post_revision');
        if ($revision !== false) {
            remove_action('post_updated', 'wp_save_post_revision', $revision);
        }
        try {
            do_action('post_updated', $post_id, $after, $before);
        } finally {
            if ($revision !== false) {
                add_action('post_updated', 'wp_save_post_revision', $revision, 1);
            }
        }
    }

    private static function validate(array $body) {
        foreach (['piece_id', 'old_slug', 'slug', 'site', 'issued_at'] as $name) {
            if (!is_string($body[$name] ?? null) || trim($body[$name]) === '') {
                return sprintf('%s must be present and a non-blank string', $name);
            }
        }
        if (!is_int($body['post_id'] ?? null) || $body['post_id'] < 1) {
            return 'post_id must be a positive integer, and is never read from a string';
        }
        if (!is_bool($body['overwrite_adopted'] ?? null)) {
            return 'overwrite_adopted must be present and a JSON boolean';
        }
        if (CadenceAdoptRequest::issued_at($body['issued_at']) === null) {
            return 'issued_at must be a UTC ISO-8601 time';
        }
        if (sanitize_title($body['slug']) === '') {
            return 'slug must keep at least one character once WordPress sanitizes it';
        }
        return ['piece_id' => $body['piece_id'], 'post_id' => $body['post_id'],
                'old_slug' => $body['old_slug'], 'slug' => $body['slug'],
                'overwrite_adopted' => $body['overwrite_adopted'],
                'site' => $body['site'], 'issued_at' => $body['issued_at']];
    }

    private static function refuse(string $code, string $reason): array {
        return ['ok' => false, 'code' => $code, 'reason' => $reason];
    }
}

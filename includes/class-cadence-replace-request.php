<?php
/**
 * Replace the text of a post this connector published, or refuse.
 *
 * THE FAILURE THIS IS SHAPED AROUND IS THE OVERWRITE. Somebody opened the
 * article in wp-admin and fixed a sentence. The pipeline, holding a copy it
 * read before that, sends the rewrite it had queued. Applied, the hand edit is
 * gone, no revision of it is offered anywhere the caller can see, and the
 * answer says the request succeeded -- because it did. That is the same class
 * of failure as a wrong translation link: it destroys work somebody did by
 * hand, and nothing reports it.
 *
 * SO INTENT IS STATED, NEVER INFERRED. `/content` refuses to update, and that
 * refusal is right for a retry and wrong for a rewrite; the two are separated
 * here by the caller saying which it means, at its own endpoint, rather than
 * by this code guessing from a body that differs. A caller asking to replace
 * names the post AND the revision it believes that post holds, and this runs
 * where the truth is: it re-reads the post and refuses when the two disagree.
 *
 * AND WHOSE POST IT IS IS A SEPARATE QUESTION FROM WHICH POST IT IS. The
 * identifier answers the second; it is not a secret -- it travels wherever the
 * caller already shows its own work -- so a key holding
 * `content.replace` on a site that holds two keys can name another tenant's
 * piece and have every other check agree. The creating key's public id is
 * stamped on the post by `/content`, and `CadenceKey::created_by` is asked
 * here before anything is decided about the text.
 *
 * DIRECTION OF ERROR. A refused rewrite costs the caller one re-read. An
 * applied one costs a human work they cannot get back from here. Every refusal
 * below therefore writes nothing, and every precondition is checked before the
 * single write happens.
 *
 * AND THE CHECK IS MADE WHERE THE WRITE IS MADE. A check that merely happens
 * earlier in the same function is not a guard against a concurrent writer: the
 * edit that matters is the one that lands between the two. `get_post` answers
 * from WordPress's object cache, which the process doing the editing
 * invalidates in ITS process, so this one can hold a WP_Post whose text the
 * database no longer has -- and every check made against that copy passes
 * while the write destroys something else. So the text is read from the row
 * itself, `FOR UPDATE`, inside a transaction the write then happens in.
 *
 * WHAT THAT DOES AND DOES NOT CLOSE. A second `/content/replace` arriving
 * while this one runs waits on the row and then reads what this one wrote, so
 * it refuses instead of clobbering: two overlapping rewrites can no longer
 * both pass their check. A human's wp-admin save is not co-operating -- it
 * takes no lock of ours -- but it takes the row's, so it either commits before
 * the read here (and is seen, and refuses this) or blocks until this commits
 * and then lands ON TOP of the rewrite. Either way the hand edit survives; the
 * case it does not cover is a site whose `wp_posts` is MyISAM, where the
 * transaction is accepted and does nothing, so a `retranslate` is refused there
 * (`retranslate_not_transactional`). Nor does the spent record survive a
 * database restore: restoring a backup taken within the last 300 seconds drops
 * `_cadence_rewrite_spent` rows, so a captured confirmation could land once more.
 *
 * @package cadence-connector
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceReplaceRequest {

    /**
     * Every code `run` can refuse with. Published for the same reason the
     * other two writers publish theirs: so the REST layer can be tested for
     * covering all of them rather than the ones its own tests happened to name.
     */
    public const REFUSAL_CODES = [
        'bad_replacement',
        'post_out_of_scope',
        'identifier_mismatch',
        'existing_post_type_out_of_scope',
        'revision_mismatch',
        'update_failed',
        'no_row_lock',
        CadenceAttestation::CODE,
        'post_adopted',
        'rewrite_unconfirmed',
        'confirmation_unsigned',
        'confirmation_wrong_site',
        'confirmation_expired',
        'confirmation_spent',
        'retranslate_live',
        'retranslate_not_transactional',
        CadenceWpmlMode::ON,
        CadenceWpmlMode::UNKNOWN,
    ];

    /**
     * THE SPENT CONFIRMATIONS. One row per confirmed rewrite this post took,
     * each the sha256 of its verified material, written under the row lock in
     * the same transaction as the text.
     */
    public const SPENT_META = '_cadence_rewrite_spent';

    /**
     * WHAT EACH SPENT CONFIRMATION CONFIRMED. One row per spent digest
     * written since the kind existed, a JSON object `{spent, kind}`, written
     * in the same transaction as its `SPENT_META` row. A spent digest with no
     * row here predates the field and reads as `text`, unless some row here
     * cannot be parsed: that row may have been its own, so while one exists
     * every digest without a row reads as `unreadable` instead.
     */
    public const KIND_META = '_cadence_rewrite_kind';

    /**
     * The three fields every confirmed rewrite carries, all or none.
     * `overwrite_adopted` confirms EVERY rewrite, of a post this connector
     * delivered as well as an adopted one; the name is kept because it is the
     * wire contract.
     */
    public const CONFIRMATION = ['overwrite_adopted', 'site', 'issued_at'];

    /**
     * WHAT THE CLIENT CONFIRMED, sent as the optional `confirmation_kind`:
     * the exact new text (`text`, and the reading of an absent field), or a
     * fresh translation they asked for and never saw (`retranslate`).
     */
    public const CONFIRMATION_KINDS = ['text', 'retranslate'];

    /**
     * The statuses a `retranslate` may replace the text of. Any other status
     * is live, or set to go live, and a retranslate is text nobody saw.
     */
    public const RETRANSLATE_STATUSES = ['draft', 'pending'];

    /**
     * How the site's record states each kind. `slug` is a confirmed address
     * change, recorded by `/content/reslug` under the same spent list.
     */
    public const KIND_NOTES = [
        'text'        => 'client confirmed this text',
        'retranslate' => 'client asked for a new translation',
        'slug'        => 'client confirmed this slug change',
        // A kind row this site wrote and cannot read back. Never `text`: that
        // would state a confirmation the record does not show.
        'unreadable'  => 'the kind of confirmation could not be read',
    ];

    /**
     * OPTIONAL TEXT, written only when the body carries it and signed when it
     * does. `revision` stays over title and content: these are not what a
     * hand edit the caller must have seen is measured by.
     */
    public const OPTIONAL_TEXT = ['excerpt', 'seo_title', 'seo_description'];

    /**
     * A REFUSAL CARRIES A CODE AS WELL AS A REASON. The reason is prose for a
     * human reading a log and is free to change. The code is the API, and it
     * tells the caller which of two things to do: re-read this site and try
     * again (`identifier_mismatch`, `revision_mismatch` -- the
     * site disagrees with what the caller believed) or stop and fix the
     * request (`bad_replacement` -- no re-read can help). `no_row_lock` is
     * neither: the site cannot serialise this at all, and nothing about the
     * request is wrong.
     *
     * @param array $body the JSON body, already decoded
     * @param list<string>|null $post_types the post types the presenting key
     *                    names, or null for a key that names none -- which is
     *                    ANY registered type, the compatibility value a key
     *                    issued before the field existed carries. Required
     *                    rather than defaulted for the reason `/content` makes
     *                    it required: null is the WIDE case, so a default
     *                    would let a call site's omission read as a key that
     *                    deliberately named no type.
     * @param string|null $key_id the public id of the presenting key. Null is
     *                    a caller this route cannot name, and it reaches only
     *                    the posts that carry no key stamp -- every post that
     *                    names a key is refused. Required for the same reason,
     *                    from the other direction: a call site that forgot it
     *                    would be refusing writes rather than admitting them,
     *                    but it would be doing so silently.
     * @return array{ok: bool, created?: bool, post_id?: int, revision?: string, code?: string, reason?: string}
     */
    public static function run(array $body, ?array $post_types, ?string $key_id,
                               ?string $attestation): array {
        $fields = self::validate($body);
        if (is_string($fields)) {
            return ['ok' => false, 'code' => 'bad_replacement', 'reason' => $fields];
        }

        // THE ATTESTATION, BEFORE THIS SITE IS ASKED ANYTHING AT ALL.
        //
        // The same placement as `/content`'s and for the same reasons, and one
        // more that is this route's own: every refusal below reads the post
        // being replaced. Verified first, a caller holding a leaked connector
        // key and no signing key learns nothing about any post.
        //
        // `validate` has already refused a `post_id` that is not an integer, so
        // the material's decimal-ASCII rendering of it is never a coercion.
        $signable = self::signable($fields);
        $attested = CadenceAttestation::verify($attestation, '/content/replace', $signable, $key_id);
        if ($attested['ok'] !== true) {
            return ['ok' => false, 'code' => $attested['code'],
                    'reason' => $attested['reason'],
                    'attestation_branch' => $attested['branch']];
        }

        // ONE GATE, ONE CODE, ONE SENTENCE, BEFORE ANYTHING ELSE ABOUT THE POST.
        //
        // A post that is not there, one this connector never published or
        // adopted, one another key made, and one whose type is not content
        // all answer `post_out_of_scope` with the same fixed sentence,
        // which names no id. Separate answers here were an oracle: any holder
        // of a replace key could sort post ids into "absent" and "someone
        // else's". Every refusal below this line is only ever shown for a
        // post this key already reaches, so its finer answer discloses
        // nothing the caller does not own. `/content/read` asks the same
        // conjunction and answers the same code.
        //
        // A post carrying NO key stamp takes the null-identity path in
        // `CadenceKey::created_by` and is admitted, as on the other routes:
        // pieces on a site predate the stamp.
        if (!self::admits($fields['post_id'], $post_types, $key_id)) {
            return self::out_of_scope();
        }

        // EVERY POST IS REWRITTEN ONLY OVER THE CLIENT'S CONFIRMATION.
        //
        // A rewrite replaces the text of a live post with no copy kept here,
        // whether a person wrote that text (an adopted post) or this connector
        // delivered it. So the rewrite must carry a confirmation, and each of
        // five conjuncts has its own code: the confirmation is there and says
        // yes; it was signed, because an exempt key sends no header and its
        // fields would then be nobody's statement (unreachable while
        // `/content/replace` is in `NO_EXEMPTION`, and kept so that dropping it
        // from there cannot admit one); it names this site, because a staging
        // clone verifies the same public key; it is fresh; and it has not
        // already been spent on this post, because the revision is only a
        // hash of the text and a restore from WordPress Revisions puts a post
        // back on the revision a captured confirmation names.
        //
        // AFTER the identity check, so none of the five answers anything about
        // a post this key does not reach.
        $adopted = get_post_meta($fields['post_id'], CadenceAdoptRequest::ADOPTED_META, true) !== '';
        $confirmed = self::confirmed($fields, $attested, $adopted);
        if (isset($confirmed['code'])) {
            return $confirmed;
        }
        $spent = $confirmed['spent'];

        // THE POST AND THE PIECE HAVE TO BE THE SAME THING. The caller holds a
        // map from its own identifier to a WordPress post id; that map lives on
        // another machine and goes stale -- a restore from backup, a migration,
        // a post deleted and re-created -- and post 41 is then somebody else's
        // article, which this would rewrite while every other check agreed.
        $stored = get_post_meta($fields['post_id'], CadenceContentRequest::META, true);
        if ($stored !== $fields['piece_id']) {
            // WITHOUT NAMING WHAT THE SITE HOLDS. The stored identifier is
            // protected meta, which the REST API does not expose. The gate
            // above has proven this is one of this key's pieces, so saying
            // that much tells the caller nothing it does not own.
            return ['ok' => false, 'code' => 'identifier_mismatch', 'reason' => sprintf(
                'post %d is not `%s` on this site; it is a different piece this key created',
                $fields['post_id'], $fields['piece_id'])];
        }

        // AND THE PIECE IS IN A TYPE THIS KEY STILL REACHES.
        //
        // WHAT IT PROTECTS, which is the only reason it is here: the
        // null-identity path above admits every post that predates the stamp,
        // and over that set two keys on one site do not separate at all. The
        // type scope is the one narrowing still available there -- a key that
        // names `post` cannot rewrite an unstamped `page`, so a tenant that
        // publishes posts does not reach the pre-stamp pages of a tenant that
        // publishes pages. It also makes an operator's narrowing of a live key
        // effective over the pieces that key already has: `/content` refuses
        // to hand out the id and the revision of such a piece
        // (`existing_post_type_out_of_scope`), but a caller that recorded the
        // pair before the scope was narrowed keeps it forever, so withholding
        // it is a disclosure control and not a door.
        //
        // THE SAME CODE AS `/content`'s, deliberately: it is the same fact --
        // this key's own piece sits in a type the key does not publish into --
        // and the operator's fix is the same one, re-issue the key wider. The
        // sentence differs because the act does; the code is the API and the
        // reason is prose.
        //
        // `CadenceKey::is_content_type` IS NOT ASKED HERE: it is in the scope
        // gate, so a revision, an attachment, or (for a null scope) a type
        // that is not publicly viewable answers `post_out_of_scope` like any
        // post this key does not reach. Only the key's explicit list is asked
        // here.
        //
        // AFTER the scope gate and after `identifier_mismatch`, so it only
        // ever fires over a post this key reaches that IS the piece named:
        // the hint never answers about somebody else's post, and a guessed
        // identifier on an owned post answers `identifier_mismatch` whatever
        // its type.
        if ($post_types !== null && !in_array(get_post_type($fields['post_id']), $post_types, true)) {
            // `/content`'s shape: the key's own scope list, never the type
            // the post is in.
            return ['ok' => false, 'code' => 'existing_post_type_out_of_scope', 'reason' => sprintf(
                'the piece %s is on a post of a type this key does not create in; '
                . 'this key creates in %s, and nothing was written',
                $fields['piece_id'], implode(', ', $post_types))];
        }

        // AND NOT WHILE WPML WOULD TRANSLATE THE REWRITE BY ITSELF, asked
        // before the row is locked: it is a fact about the site, not the post.
        // Placed after the refusals above, which do not ask WPML anything, so
        // they answer the same with or without it.
        $mode = CadenceWpmlMode::refusal('written');
        if ($mode !== null) {
            return $mode;
        }

        // AND NO RETRANSLATE WHERE THE ROW CANNOT BE HELD. The lock below is
        // what keeps a publish from landing between the status check and the
        // write; a table without transactions accepts it and does nothing. A
        // text confirmation keeps the narrower gap the file header states.
        if (($fields['confirmation_kind'] ?? 'text') === 'retranslate') {
            $unsafe = self::not_transactional();
            if ($unsafe !== null) {
                return $unsafe;
            }
        }

        // FROM HERE THE ROW IS HELD. Everything above is decided from copies
        // -- the cache, the meta table -- and none of it is what a rewrite
        // overwrites; the title and the content are, and those are read below
        // from the row, locked, with the write inside the same transaction.
        // A refusal taken from here on releases the row before it returns:
        // holding it to the end of the request would make every other writer
        // of that post wait on a request that already decided to do nothing.
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WordPress API, and must not be cached.
        if ($wpdb->query('START TRANSACTION') === false) {
            return ['ok' => false, 'code' => 'no_row_lock', 'reason' =>
                'this site would not open a transaction, so the text cannot be '
                . 'checked and written as one act; nothing was attempted'];
        }

        try {
            // The whole row: the refusals below read only the two fields a
            // replacement overwrites and the status a retranslate is refused
            // over (a refusal over anything else would refuse work that is
            // safe), and `write` puts every column the request did not send
            // back to what this read holds.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a prepared SELECT ... FOR UPDATE row lock; no API takes one, and a cached read would defeat the lock.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE",
                $fields['post_id']));
            // Null for a row that is not there and for a read that failed
            // alike, and the answer is the same either way: this connector
            // replaces, and a caller that wanted a post to exist has an
            // endpoint for that.
            if ($row === null) {
                return self::release($wpdb, $fields['post_id'], self::out_of_scope());
            }

            // AND THE CACHE IS DROPPED THE MOMENT THE ROW IS LOCKED. The read
            // at the top of `run` may have filled it, and `wp_update_post`
            // below fills in any field this request does not name -- status,
            // password -- from that same cache rather than from the row this
            // code just locked. Left standing, a status change or a password
            // set that landed between the two reads is merged straight back
            // out by the write meant only to replace text, which is the same
            // failure this file exists to close one field over. Cleared here,
            // `wp_update_post`'s own read sees what the lock just read.
            //
            // BOTH CALLS, NOT EITHER ALONE. `clean_post_cache` is itself a
            // no-op while `wp_suspend_cache_invalidation()` is set -- WordPress
            // sets it during an import, and a client's own plugin can set it
            // around any bulk operation -- so the direct `wp_cache_delete`
            // is what still empties the object-cache group `clean_post_cache`
            // would otherwise have cleared, over exactly the site condition
            // this file's own header names as the one case a request-scoped
            // transaction cannot see coming.
            //
            // `wp_cache_delete` CLEARS ONLY THE POST ROW -- the `posts` cache
            // group `clean_post_cache` would also have dropped the post's
            // meta and term-relationship caches, and this fallback does not.
            // That is enough here: `status` and `password` are fields of the
            // row itself, read back through `get_post`, so the one cache this
            // write's own merge can be fed a stale copy of is the one this
            // clears. A future field read from meta or terms would need its
            // own cache dropped the same deliberate way, not assumed covered.
            clean_post_cache($fields['post_id']);
            wp_cache_delete($fields['post_id'], 'posts');

            // A RETRANSLATE NEVER LANDS ON A LIVE POST. The client asked for a
            // new translation and never saw it, so it may replace only a
            // draft or a pending post. Read from the locked row, so a post
            // published since the read at the top of `run` is refused too.
            if (($fields['confirmation_kind'] ?? 'text') === 'retranslate'
                    && !in_array((string) $row->post_status, self::RETRANSLATE_STATUSES, true)) {
                return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'retranslate_live',
                    'reason' => sprintf('post %d is %s on this site, and a retranslate nobody saw '
                        . 'replaces only a draft or a pending post; nothing was written',
                        $fields['post_id'], (string) $row->post_status)]);
            }

            // THE FIFTH CONJUNCT, IN THE SAME CRITICAL SECTION AS ITS WRITE.
            // Asked before the lock, two copies of one confirmed body could
            // both pass it and then both write, the second over the same text
            // when the rewrite leaves the text as it was. Here the second
            // waits on the row, and reads the first one's record. EVERY spent
            // digest is kept, one row each: a post restored twice sits on the
            // captured revision again, and only the full list still names the
            // older confirmation. The meta cache is dropped first for the
            // reason the post cache is dropped above; the read that follows is
            // the transaction's first consistent read, taken after the lock.
            wp_cache_delete($fields['post_id'], 'post_meta');
            if (in_array($spent, (array) get_post_meta($fields['post_id'], self::SPENT_META, false), true)) {
                return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'confirmation_spent',
                    'reason' => sprintf('this confirmation already rewrote post %d; a new rewrite '
                        . 'needs a new confirmation, and nothing was written', $fields['post_id'])]);
            }

            // AND THE TEXT HAS TO BE THE TEXT THE CALLER SAW. Read from the
            // locked row, not from the request and not from the cached copy: a
            // revision the request carried on both sides would be the caller's
            // claim checked against the caller's claim, and one taken from the
            // cache would be checked against text this site may no longer hold.
            $actual = CadenceRevision::of((string) $row->post_title, (string) $row->post_content);
            if ($actual !== $fields['revision']) {
                return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'revision_mismatch',
                    'reason' => sprintf(
                        'post %d holds revision %s on this site, but this replacement is for %s; refusing to overwrite text the caller has not seen',
                        $fields['post_id'], $actual, $fields['revision'])]);
            }

            return self::write($wpdb, $fields, $attested, $spent, $row);
        } catch (Throwable $e) {
            // Any plugin on the site can hang code on `save_post`, and code
            // that throws inside an open transaction would otherwise leave the
            // row locked for the rest of the process. The exception is the
            // caller's to see, so it is re-thrown rather than turned into a
            // refusal this code cannot honestly describe.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WordPress API, and must not be cached.
            $wpdb->query('ROLLBACK');
            CadenceReslugRequest::forget($fields['post_id']);
            throw $e;
        }
    }

    /**
     * The refusal of a retranslate on a posts table that is not InnoDB, or
     * null. A table whose engine the database will not name is refused too.
     * The reason is read by the site's owner, so it is translatable, unlike
     * the reasons only a pipeline's operator reads.
     */
    private static function not_transactional(): ?array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for a table's engine, and a cached answer would outlive the repair.
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($wpdb->posts)));
        $engine = (string) ($status->Engine ?? '');
        if (strcasecmp($engine, 'InnoDB') === 0) {
            return null;
        }
        // THE CONVERSION IS THE FIX ONLY FOR AN ENGINE THE DATABASE NAMED: a
        // table whose engine it did not report may be InnoDB already.
        if ($engine === '') {
            /* translators: %s: the name of the database table that holds posts. */
            $why = sprintf(__('The new translation was not saved, and nothing on your site was changed. Your database did not say which storage engine the table that holds your posts (%s) uses, so this site cannot be sure it can lock a post while updating it. Without that lock, a post published at that very moment could show your visitors a translation nobody has read.', 'cadence-connector'),
                $wpdb->posts);
            /* translators: %s: the name of the database table that holds posts. */
            $fix = sprintf(__('Please ask your hosting provider or your developers to check which storage engine the table %s uses and why the database does not report it. Once it reports InnoDB, ask for the new translation again.', 'cadence-connector'),
                $wpdb->posts);
        } else {
            /* translators: 1: the name of the database table that holds posts, 2: the name of its storage engine, for example MyISAM. */
            $why = sprintf(__('The new translation was not saved, and nothing on your site was changed. The database table that holds your posts (%1$s) uses the %2$s storage engine, which cannot lock a post while it is being updated. Without that lock, a post published at that very moment could show your visitors a translation nobody has read.', 'cadence-connector'),
                $wpdb->posts, $engine);
            /* translators: %s: the name of the database table that holds posts. */
            $fix = sprintf(__('To fix this, move the table to the InnoDB storage engine. First make a full backup of the database and check that it can be restored. Then, at a quiet time, run this database command: ALTER TABLE `%s` ENGINE=InnoDB; and ask for the new translation again. Warning: this changes your database, and a mistake can lose content or take your site offline. We strongly recommend leaving it to your developers or your hosting provider.', 'cadence-connector'),
                $wpdb->posts);
        }
        return ['ok' => false, 'code' => 'retranslate_not_transactional', 'reason' => $why . ' ' . $fix];
    }

    /**
     * Roll the held row back, drop what was cached from it, and hand the
     * refusal on unchanged: a read after the write cached text never kept.
     */
    private static function release(object $wpdb, int $post_id, array $refusal): array {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WordPress API, and must not be cached.
        $wpdb->query('ROLLBACK');
        CadenceReslugRequest::forget($post_id);
        return $refusal;
    }

    /**
     * The single write, inside the transaction its precondition was checked in.
     *
     * @param array{piece_id: string, post_id: int, revision: string, title: string, content: string} $fields
     */
    private static function write(object $wpdb, array $fields, array $attested, string $spent,
                                  object $row): array {
        // ONLY THE COLUMNS THE REQUEST SENT ARE WRITTEN (issue 45). Core's
        // `wp_update_post` merges the stored row and passes all of it through
        // the save filters -- kses, for a REST request -- so an excerpt the
        // rewrite never sent came back without its `<iframe>`. The sent title,
        // content and excerpt still go through them: that is core's check on
        // new text. Every other column is put back to the bytes the locked
        // read holds, after the filters and before the row is written; the
        // modified time is core's to set. SLASHED, because core unslashes
        // `$data` after this filter: raw bytes would lose every backslash.
        // HELD FOR THE WHOLE CALL, so a `save_post` hook re-saving this post
        // is restored too; it touches no other post. What still moves (a hook
        // writing the row directly) is refused under the lock below.
        $sent = array_merge(['post_title', 'post_content', 'post_modified', 'post_modified_gmt'],
                            isset($fields['excerpt']) ? ['post_excerpt'] : []);
        $restore = static function (array $data, array $postarr) use ($fields, $row, $sent): array {
            if ((int) ($postarr['ID'] ?? 0) !== $fields['post_id']) {
                return $data;
            }
            foreach (array_keys($data) as $column) {
                if (!in_array($column, $sent, true) && property_exists($row, $column)) {
                    $data[$column] = wp_slash($row->$column);
                }
            }
            return $data;
        };
        add_filter('wp_insert_post_data', $restore, PHP_INT_MAX, 2);
        // SLASHED, because core unslashes every field it is handed: text
        // passed as it is loses each backslash (`1\95` is stored as `195`).
        try {
            $id = wp_update_post(wp_slash([
                'ID'           => $fields['post_id'],
                'post_title'   => $fields['title'],
                'post_content' => $fields['content'],
                // NO `post_status`, AND NO IDENTIFIER. Whether the piece is in
                // front of the public is not a rewrite's decision: republishing
                // something a human took down is the same destruction one field
                // across, and it would be reported as a successful rewrite. The
                // identifier already on the post is what this request matched
                // against, so writing it again could only change it.
            ] + (isset($fields['excerpt']) ? ['post_excerpt' => $fields['excerpt']] : [])), true);
        } finally {
            // Gone even when core stopped before the row was written, or threw.
            remove_filter('wp_insert_post_data', $restore, PHP_INT_MAX);
        }

        // WP_Error, or 0, and neither is an exception -- exactly as on the
        // insert path. Read as an id, `0` is falsy, which is what "no post"
        // looks like everywhere else.
        if (is_wp_error($id)) {
            return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'update_failed',
                'reason' => 'WordPress refused the update: ' . $id->get_error_message()]);
        }
        if (!is_int($id) || $id < 1) {
            return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'update_failed',
                'reason' => 'WordPress returned no post id and no error']);
        }

        // THE ROW, READ BACK UNDER THE SAME LOCK, MAY DIFFER FROM THE LOCKED
        // READ ONLY IN THE COLUMNS THIS REQUEST SENT. Anything else that moved
        // -- a hook on `save_post` writing the row, a filter that ran after
        // the restoring one -- is text or state nobody confirmed, so the
        // rewrite is rolled back and the columns are named.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row as this transaction wrote it; a cached read could not show it.
        $after = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id));
        if ($after === null) {
            return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'update_failed',
                'reason' => 'the post could not be read back after the rewrite, so the rewrite was not kept']);
        }
        $moved = [];
        foreach (get_object_vars($row) as $column => $value) {
            if (!in_array($column, $sent, true) && property_exists($after, $column)
                    && (string) $after->$column !== (string) $value) {
                $moved[] = $column;
            }
        }
        if ($moved !== []) {
            return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'update_failed',
                'reason' => sprintf('saving the rewrite also changed %s, which this request did not send; '
                    . 'the rewrite was not kept', implode(', ', $moved))]);
        }

        // THE CONFIRMATION IS SPENT IN THE SAME TRANSACTION AS THE TEXT, so a
        // rewrite that commits has always recorded it and one that rolls back
        // never has.
        // THE SEO TEXT, read back rather than trusted: `update_post_meta`
        // answers false for a value that is already stored, so its return
        // cannot tell a failure from a no-op.
        foreach (CadenceReadRequest::SEO_META as $name => $meta) {
            if (!isset($fields[$name])) {
                continue;
            }
            update_post_meta($id, $meta, wp_slash($fields[$name]));
            wp_cache_delete($id, 'post_meta');
            if (get_post_meta($id, $meta, true) !== $fields[$name]) {
                return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'update_failed',
                    'reason' => sprintf('%s could not be stored, so the rewrite was not kept', $name)]);
            }
        }
        // THE KIND ROW FIRST, THEN THE SPENT ROW. On a table where the
        // transaction does nothing, a failure between the two must leave a
        // kind row with no spent row, which reads as nothing; the other order
        // would leave a spent row with no kind, which reads as `text`.
        $kind = $fields['confirmation_kind'] ?? 'text';
        if (!self::record_kind($id, $spent, $kind)
                || add_post_meta($id, self::SPENT_META, $spent) === false) {
            return self::release($wpdb, $fields['post_id'], ['ok' => false, 'code' => 'update_failed',
                'reason' => 'the confirmation could not be recorded as spent, so the rewrite was not kept']);
        }

        // `created` is false and says so, rather than being left out: the two
        // endpoints answer in one vocabulary, and a caller reading `created`
        // never has to know which one it called.
        // Read back before the row is released, so the revision answered is
        // the one this site holds under the same lock the write was made in.
        $answer = array_merge(
            ['ok' => true, 'created' => false, 'post_id' => $id,
             // WHAT THE ATTESTATION SAID, carried down from `run` rather than
             // re-derived: one verification per request, and a second here
             // would be a second chance to disagree with the first.
             'attestation' => $attested['attestation']]
            + (isset($attested['kid']) ? ['attestation_kid' => $attested['kid']] : [])
            + ['confirmation_kind' => $kind],
            CadenceRevision::answer($id)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WordPress API, and must not be cached.
        $wpdb->query('COMMIT');
        // Again after the commit: a request running meanwhile can have cached
        // the old row.
        CadenceReslugRequest::forget($id);
        return $answer;
    }

    /**
     * Four of the five conjuncts over any rewrite. A refusal, or the digest
     * the fifth, `confirmation_spent`, is asked about under the row lock.
     * An absent confirmation names which post it was: `post_adopted` for a
     * post a person wrote, `rewrite_unconfirmed` for one this connector
     * delivered, so the refusal states the branch that fired.
     *
     * ASKED BEFORE `identifier_mismatch`: a wrong `piece_id` sent without a
     * confirmation answers `post_adopted` or `rewrite_unconfirmed`. Only on a
     * post the key already owns, so nothing new is disclosed.
     *
     * @return array{spent: string}|array{ok: false, code: string, reason: string}
     */
    private static function confirmed(array $fields, array $attested, bool $adopted): array {
        if (($fields['overwrite_adopted'] ?? null) !== true) {
            return $adopted
                ? ['ok' => false, 'code' => 'post_adopted', 'reason' => sprintf(
                    'post %d was adopted, not made by this connector; a rewrite needs the client\'s '
                    . 'confirmation, and nothing was written', $fields['post_id'])]
                : ['ok' => false, 'code' => 'rewrite_unconfirmed', 'reason' => sprintf(
                    'post %d is live on this site; a rewrite of it needs the client\'s signed '
                    . 'confirmation, and this request carried none, so nothing was written', $fields['post_id'])];
        }
        if (($attested['attestation'] ?? null) !== 'verified') {
            return ['ok' => false, 'code' => 'confirmation_unsigned', 'reason' =>
                'a confirmation to rewrite a post is honoured only when signed, and this '
                . 'request carried no signature; nothing was written'];
        }
        if ($fields['site'] !== CadenceAttestation::site()) {
            return ['ok' => false, 'code' => 'confirmation_wrong_site', 'reason' =>
                'the confirmation was signed for another site; nothing was written'];
        }
        $at = CadenceAdoptRequest::issued_at($fields['issued_at']);
        if ($at === null || abs(time() - $at) > CadenceAdoptRequest::WINDOW) {
            return ['ok' => false, 'code' => 'confirmation_expired', 'reason' => sprintf(
                'the confirmation is more than %d seconds from this site\'s clock; nothing was written',
                CadenceAdoptRequest::WINDOW)];
        }
        // THE DIGEST OF THE VERIFIED MATERIAL, so the record names exactly the
        // bytes that were signed and nothing a caller can vary without a new
        // signature. Whether it is already spent is asked under the row lock,
        // in `run`, where the record is also written.
        return ['spent' => hash('sha256',
            CadenceAttestation::material('/content/replace', self::signable($fields)))];
    }

    /**
     * Record what a spent confirmation confirmed, beside its digest. Called
     * inside the transaction that spends it; false fails the write.
     */
    public static function record_kind(int $post_id, string $spent, string $kind): bool {
        return add_post_meta($post_id, self::KIND_META,
            wp_json_encode(['spent' => $spent, 'kind' => $kind])) !== false;
    }

    /**
     * THE SITE'S RECORD OF THE CONFIRMATIONS THIS POST SPENT, oldest first:
     * each digest, what it confirmed, and that stated in words. Only a
     * digest with no kind row at all, spent before the kind was recorded,
     * reads as `text`. A kind row naming no known kind reads as
     * `unreadable`, and so does every digest without its own row once any
     * row cannot be parsed, since that row may have been its.
     *
     * @return list<array{spent: string, kind: string, note: string}>
     */
    public static function confirmations(int $post_id): array {
        $kinds = [];
        $orphan = false;
        foreach ((array) get_post_meta($post_id, self::KIND_META, false) as $row) {
            $row = is_string($row) ? json_decode($row, true) : null;
            if (!is_array($row) || !is_string($row['spent'] ?? null)) {
                $orphan = true;
                continue;
            }
            $kind = $row['kind'] ?? null;
            $kinds[$row['spent']] = is_string($kind) && isset(self::KIND_NOTES[$kind]) ? $kind : 'unreadable';
        }
        $out = [];
        foreach ((array) get_post_meta($post_id, self::SPENT_META, false) as $spent) {
            $kind = $kinds[$spent] ?? ($orphan ? 'unreadable' : 'text');
            $out[] = ['spent' => (string) $spent, 'kind' => $kind, 'note' => self::KIND_NOTES[$kind]];
        }
        return $out;
    }

    /**
     * The validated fields as the material signs them: the confirmation's
     * boolean rendered `true` or `false`, as `create_group` is. The decision
     * reads the raw boolean from `$fields`, never this rendering.
     */
    public static function signable(array $fields): array {
        if (array_key_exists('overwrite_adopted', $fields) && is_bool($fields['overwrite_adopted'])) {
            $fields['overwrite_adopted'] = $fields['overwrite_adopted'] ? 'true' : 'false';
        }
        return $fields;
    }

    /**
     * The body's own shape, checked without coercion.
     *
     * @return array{piece_id: string, post_id: int, revision: string, title: string, content: string}|string
     */
    private static function validate(array $body) {
        // ONE NAME FOR ONE VALUE ACROSS THE WIRE, and it is `/content`'s.
        // The wire settled on one spelling for this value, `piece_id`. This
        // route was written before that was settled and asked for
        // `external_id`, so a caller sending the same value to the two routes
        // had to spell it two ways -- reintroducing, on a route that had not
        // shipped yet, the exact mismatch a shared spelling exists to prevent.
        // Aligned here, at the cheapest moment there will ever be.
        //
        // The alias is the same one `/content` accepts and for the same reason: a
        // released connector answered to it, and a 0.1.0 caller must not break.
        // The reply says `piece_id` either way.
        if (!isset($body['piece_id']) && isset($body['external_id'])) {
            $body['piece_id'] = $body['external_id'];
        }
        foreach (['piece_id', 'revision', 'title', 'content'] as $key) {
            if (!isset($body[$key]) || !is_string($body[$key])) {
                return sprintf('%s must be present and a string', $key);
            }
        }
        if (trim($body['piece_id']) === '') {
            return 'piece_id must not be blank; it is what says which piece this replaces';
        }
        if (trim($body['revision']) === '') {
            return 'revision must not be blank; it is what says which text this replaces';
        }
        // Never coerced. `'41 OR 1'` is an integer to a loose check and a
        // different post to this site, and `true` is post 1.
        if (!is_int($body['post_id'] ?? null) || $body['post_id'] < 1) {
            return 'post_id must be a positive integer, and is never read from a string';
        }
        // THE CONFIRMATION: all three or none, tested by presence, so a
        // `null` is present and refused rather than read as absent.
        $present = array_values(array_filter(self::CONFIRMATION,
            static fn (string $name): bool => array_key_exists($name, $body)));
        if ($present !== [] && $present !== self::CONFIRMATION) {
            return 'overwrite_adopted, site and issued_at travel together: all three or none';
        }
        $confirmation = [];
        if ($present !== []) {
            if (!is_bool($body['overwrite_adopted'])) {
                return 'overwrite_adopted must be a JSON boolean';
            }
            if (!is_string($body['site']) || trim($body['site']) === '') {
                return 'site must be a non-blank string';
            }
            if (!is_string($body['issued_at']) || CadenceAdoptRequest::issued_at($body['issued_at']) === null) {
                return 'issued_at must be a UTC ISO-8601 time';
            }
            foreach (self::CONFIRMATION as $name) {
                $confirmation[$name] = $body[$name];
            }
        }
        // WHAT WAS CONFIRMED, optional and only inside a confirmation: alone it
        // confirms nothing, and is refused rather than ignored.
        if (array_key_exists('confirmation_kind', $body)) {
            if ($present === []) {
                return 'confirmation_kind travels only with overwrite_adopted, site and issued_at';
            }
            if (!in_array($body['confirmation_kind'], self::CONFIRMATION_KINDS, true)) {
                return 'confirmation_kind, when present, must be text or retranslate';
            }
            $confirmation['confirmation_kind'] = $body['confirmation_kind'];
        }
        $optional = [];
        foreach (self::OPTIONAL_TEXT as $name) {
            if (array_key_exists($name, $body)) {
                if (!is_string($body[$name])) {
                    return sprintf('%s, when present, must be a string', $name);
                }
                $optional[$name] = $body[$name];
            }
        }
        return [
            'piece_id'    => $body['piece_id'],
            'post_id'     => $body['post_id'],
            'revision'    => $body['revision'],
            'title'       => $body['title'],
            'content'     => $body['content'],
        ] + $confirmation + $optional;
    }

    /** The one sentence every post this key does not reach answers, on this route and on reslug. */
    public const OUT_OF_SCOPE_REASON =
        'the post_id does not name a post this key created or adopted; nothing was written';

    /**
     * WHETHER THIS KEY REACHES THE POST, as one predicate: it exists, this
     * connector published or adopted it, this key made it, and its type is
     * content at all (`CadenceKey::is_content_type`), and its status is a
     * placed one (`CadenceAdoptRequest::STATUSES`), as `/content/read` asks. A
     * trashed or auto-draft post is one the key cannot read, so it may not
     * rewrite or reslug it either. The key's explicit type list is asked
     * after, and only over a post this predicate admits.
     */
    public static function admits(int $post_id, ?array $post_types, ?string $key_id): bool {
        $post = get_post($post_id);
        if (!$post instanceof WP_Post || !CadenceKey::reaches($post_id, $key_id)
                || !in_array($post->post_status, CadenceAdoptRequest::STATUSES, true)) {
            return false;
        }
        $type = get_post_type($post_id);
        return is_string($type) && CadenceKey::is_content_type($type, $post_types);
    }

    /** @return array{ok: false, code: string, reason: string} */
    public static function out_of_scope(): array {
        return ['ok' => false, 'code' => 'post_out_of_scope', 'reason' => self::OUT_OF_SCOPE_REASON];
    }
}

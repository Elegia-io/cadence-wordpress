<?php
/**
 * The REST boundary: who may ask, and what the answer looks like.
 *
 * @package cadence-connector
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceRestRoute {

    /**
     * THE PLUGIN'S OWN VERSION, mirroring the `Version:` line in the plugin
     * header. Duplicated rather than parsed from the header at request time --
     * this is read on every authenticated reply, and a file read plus a regex
     * per request is a cost the header comment does not need to impose. The
     * two are tied together by `PluginTest::test_the_header_declares_a_plugin_and_the_licence_it_ships`,
     * which reads the header directly and fails the moment a release bumps one
     * without the other, so drift is caught rather than merely discouraged.
     */
    public const VERSION = '0.18.0';

    /**
     * THE REPLY'S OWN SHAPE, as a number the caller can compare with `<=`
     * rather than a semver range it would have to parse. `VERSION` answers
     * "which release is this", for whoever is tracking it across sites, and
     * nothing here reads it back. `REPLY_SCHEMA` answers "can the caller read
     * this reply at all" -- it moves ONLY when a field in `respond()`'s body
     * is added, renamed or dropped in a way a reader must know about,
     * independently of whatever else changed in a release. Collapsing the two
     * into one field would leave the caller re-deriving "does version X
     * support field Y" from a table of ranges it has to keep in step with
     * this file by hand -- a second implementation of the very mapping this
     * constant exists to avoid.
     */
    public const REPLY_SCHEMA = 2;

    /**
     * DOES THIS BODY NAME POSTS AT ALL, in the shape it claims to?
     *
     * What is LEFT of the old per-post `current_user_can('edit_post', $id)`
     * check, and deliberately so: a request authenticated by a Cadence key
     * carries no WordPress user, so a per-user capability question has nobody
     * to ask about and every answer would be "no". The authorisation now lives
     * in the key's own capability set (`CadenceKey::authorises`), and this is
     * the shape check that used to travel with it -- kept because a body this
     * cannot read must be refused before the handler reads it, and because the
     * ids it extracts are compared by test against the ids the handler writes.
     *
     * AND IT IS NOT THE AUTHORISATION EITHER, still. `translation.link` no
     * longer reaches any post on the site -- `CadenceKey::scope_admits` and
     * `CadenceKey::created_by`, called from `CadenceLinkRequest::run`, refuse a
     * post this plugin did not create and one a different key did
     * -- but neither check is duplicated here: this callback can
     * only answer true or false, and WordPress turns false into its own
     * `rest_forbidden` with no code a caller can match on. The refusal that
     * carries `post_out_of_scope` is the one at the write.
     */
    public static function names_posts(array $body): bool {
        $ids = self::post_ids($body);
        // No posts named is not "all of them". An empty request authorises
        // nothing, so there is nothing here to say yes to.
        return $ids !== null && $ids !== [];
    }

    /**
     * HTTPS OR NOTHING: `$permit`, run only over HTTPS. Over plain HTTP the
     * answer is `https_required` (403) before the key is read: a key and a
     * body sent in clear text are a key and a body anyone on the path holds.
     * In the permission callback, not in a filter on the route's text, because
     * WordPress matches routes case-insensitively and the callback is what
     * every match runs. `is_ssl()` is what WordPress itself trusts; behind a
     * proxy that ends TLS, wp-config.php must set `$_SERVER['HTTPS'] = 'on'`
     * from `X-Forwarded-Proto` (see the README).
     */
    public static function over_https(Closure $permit): Closure {
        return static function ($request) use ($permit) {
            if (!is_ssl()) {
                return new WP_Error('https_required',
                    'this site answers Cadence only over HTTPS; nothing was read or written',
                    ['status' => self::STATUS['https_required']]);
            }
            return $permit($request);
        };
    }

    /**
     * WHICH HTTP ANSWER A RESULT FROM `CadenceLinkRequest::run` IS.
     *
     * Not a lookup with a friendly default: an unrecognised refusal is a 500,
     * because the only two things a default could say are both false. 400 tells
     * the caller its plan is wrong, which nothing here established; 200 tells
     * it the write happened, which it did not.
     *
     * Every body carries `connector_version` and `reply_schema` -- success and
     * refusal alike, since a half-upgraded fleet is exactly the case a refusal
     * has to identify too. Never on a reply this method did not build: both
     * routes' `permission_callback`s reject an unauthenticated or
     * capability-less caller BEFORE this runs, so a key that was never
     * accepted never sees which version answered it, and the version cannot
     * be harvested by probing an unauthenticated site with no key at all.
     *
     * @param array $result
     * @return array{status: int, body: array}
     */
    public static function respond(array $result): array {
        $meta = ['connector_version' => self::VERSION, 'reply_schema' => self::REPLY_SCHEMA];

        if (($result['ok'] ?? false) === true) {
            $body = $meta + ['ok' => true];
            // A NAMED SET, so a writer's new key does not reach the caller by
            // accident -- and does not fail to reach it silently either, since
            // `test_a_rewrite_answers_200_and_carries_the_new_revision` asks
            // for the one a replacement cannot be made without.
            foreach (['written', 'post_id', 'created', 'revision',
                      'attestation', 'attestation_kid', 'confirmation_kind'] as $k) {
                if (array_key_exists($k, $result)) {
                    $body[$k] = $result[$k];
                }
            }
            // WHAT THE CALL ACTUALLY DID, when the handler can say. Merged
            // last, so `post_id` is the report's string form -- one field, one
            // type, rather than an int and a string under the same name in two
            // routes' answers.
            //
            // `ok` and `created` STAY. `ok` is the only field the refusal body
            // shares, so dropping it would leave a caller inferring success
            // from an HTTP status; and `created` is the fact that selects 201
            // from 200, which `placed` cannot carry -- a piece that was already
            // there is placed and was not created, and an idempotent retry has
            // to be able to say so.
            if (isset($result['report']) && is_array($result['report'])) {
                $body = array_merge($body, $result['report']);
            }
            // 201 only for something that came into existence. An idempotent
            // repeat is a 200: the caller asked for a post to exist, it does,
            // and nothing was created this time -- which `created` also says.
            return ['status' => ($result['created'] ?? false) === true ? 201 : 200, 'body' => $body];
        }

        $code = $result['code'] ?? null;
        // `$meta` first, and through the variable rather than the return, because
        // this body is no longer final here: a refusal that wrote something adds
        // its count and its report below.
        $body = $meta + array_filter([
            'ok'     => false,
            'code'   => $code,
            'reason' => $result['reason'] ?? null,
        ], static fn ($v) => $v !== null);
        // A REFUSAL THAT WROTE SOMETHING SAYS SO ON THE WIRE. Almost every
        // refusal in this plugin wrote nothing, and for those there is nothing
        // here to carry; the linking route's create path has exactly one point
        // past which it can refuse with the source already written, and a body
        // that dropped the count and the report would tell the caller's ledger
        // that a run which changed the site changed nothing. Conditional on the
        // key being present rather than on the code, so the two stay one fact:
        // whoever stops setting `written` stops sending it.
        if (array_key_exists('written', $result)) {
            $body['written'] = $result['written'];
        }
        // WHICH OF THE FIVE ATTESTATION BRANCHES FIRED, on the wire rather than only
        // inside this plugin. `attestation_unverified` is one code over five different
        // repairs -- nobody pasted a key, a rotation is half done, the header was
        // stripped in transit, it was unreadable, it did not verify -- and the caller
        // decides what to tell an operator from the reply alone. `verify()` has always
        // returned the branch; it stopped at the route, so every refusal reached the
        // caller as a branch it could not name. Conditional on the key, like `written`
        // above, so whoever stops setting it stops sending it.
        if (array_key_exists('attestation_branch', $result)) {
            $body['attestation_branch'] = $result['attestation_branch'];
        }
        // THE WPML VERSION THE SITE REPORTS, on a `wpml_unavailable` that has
        // one. A record for whoever reads the refusal, never a condition here.
        if (array_key_exists('wpml_version', $result)) {
            $body['wpml_version'] = $result['wpml_version'];
        }
        if (isset($result['report']) && is_array($result['report'])) {
            $body = array_merge($body, $result['report']);
        }
        // A refusal with no code is a 500 too; null is never used as an offset,
        // which PHP 8.6 deprecates.
        return ['status' => is_string($code) ? (self::STATUS[$code] ?? 500) : 500, 'body' => $body];
    }

    /**
     * EVERY REFUSAL CODE, AND THE ANSWER IT IS.
     *
     * An explicit table rather than three `in_array` branches with a default,
     * because a code's classification then has somewhere to be MISSING from --
     * `test_every_published_refusal_code_is_mapped` asks whether the code is a
     * key here, which it can answer. Inferring it from the status cannot: 500
     * is both "unclassified" and the honest answer for `insert_failed`, so a
     * test that keys on the number cannot tell a deliberate 500 from a code
     * nobody classified.
     *
     * 400 -- the request is wrong however many times it is sent.
     * 403 -- the key is genuine and may not act on what the request names.
     * 409 -- the request disagrees with this site; re-read and it may not.
     * 503 -- the site cannot do this at all; nothing about the request is wrong.
     * 500 -- this server tried and failed.
     *
     * 403 IS ITS OWN CLASS, not a 400 and not a 409. A 400 says the body is
     * wrong, which sends a caller to re-read its own JSON over a body that is
     * perfectly well formed; a 409 says re-read this site and try again, and
     * the retry can never succeed -- the post will not become one this
     * connector published by being asked about twice. What is wrong is neither
     * the request nor the site: it is that this credential does not reach that
     * post.
     *
     * THE 403s ARE SEPARATE CODES FOR THE SAME REASON THEY ARE SEPARATE
     * BRANCHES. `post_out_of_scope` is a post the presenting key does not
     * reach, `post_type_out_of_scope` a post type this key may not create in,
     * `existing_post_type_out_of_scope` a piece this key already has, placed in
     * a type it may no longer publish into, and `link_post_type_out_of_scope` a
     * post a LINK names that is of a type this key does not reach. One code
     * over all four would make a caller guess which of four unrelated fixes --
     * name a post this key reaches, correct the `post_type` it sent, re-issue
     * this key with a wider scope -- its operator has to make.
     *
     * `existing_post_type_out_of_scope` and `post_type_out_of_scope` are the
     * pair most easily collapsed and least safely: one is the type the REQUEST
     * names, which the caller can change, and the other the type a post it
     * already owns was made in, which it cannot.
     *
     * `link_post_type_out_of_scope` IS NOT `existing_post_type_out_of_scope`.
     * The scope behind both is the key's post-type list and the act is not: one
     * ends "nothing was written", this one "nothing was linked", and the thing
     * refused is a POST the caller named by id rather than a PIECE it named by
     * identifier. The operator's fix happens to be the same -- re-issue the key
     * wider -- and that is not enough to merge them: a caller matching on the
     * code to decide what did not happen would be told about an act it never
     * asked for.
     *
     * `post_out_of_scope` IS ONE CODE OVER ONE PREDICATE, not a merge of two.
     * The linking route used to answer `post_other_key` beside it -- "this
     * connector published that post and a different key did" -- and the pair
     * was a provenance oracle: any id on the site sorted into another tenant's
     * Cadence posts or everything else, behind a credential with no attestation
     * in front of it. `CadenceKey::reaches` now asks the conjunction, so there
     * is one branch and one sentence. See the comment at the scope loop in
     * `CadenceLinkRequest::run` for what a legitimate caller gives up.
     *
     * `/content/read`, `/content/replace` and `/content/reslug` answer the
     * same `post_out_of_scope`, with one fixed sentence per route, for a post
     * that is absent, not a connector piece, another key's, or out of this
     * key's type scope. They used to answer these apart, and the difference
     * sorted any post id into "absent" and "someone else's" for any holder of
     * the key. A signature in front narrows who can ask; it does not make the
     * partition safe to hand back.
     *
     * `adopt_post_out_of_scope` is the same rule on the adopt routes: one
     * code and one fixed sentence for a post that is absent, of a type or in a
     * state the key may not adopt, one of the site's own pages, or carrying
     * another key's rows. `post_already_identified` stays apart only for a
     * post whose rows are this key's own. A key's release answers
     * `not_adopted` alike for an absent post and one it did not adopt.
     *
     * `source_group_unset` and `source_group_unreadable` are 500s and NOT 409s,
     * though a re-read is the caller's next step for both. A 409 invites the
     * same request again, and the likeliest cause of either is that WPML on this
     * site does not answer a language-details read with the trid a write in the
     * same request just invented -- in which case every create fails the same
     * way and a retrying caller loops. "This server tried and failed" is also
     * simply what happened: it wrote the source and could not finish.
     */
    public const STATUS = [
        'bad_plan'                   => 400,
        'contradictory_instructions' => 400,
        'no_group_named'             => 400,
        'bad_request'                => 400,
        'bad_replacement'            => 400,
        'bad_adoption'               => 400,
        'bad_release'                => 400,
        'bad_read'                   => 400,
        'bad_reslug'                 => 400,
        'bad_delete'                 => 400,
        'delete_not_created'         => 403,
        'delete_wrong_site'          => 403,
        'delete_expired'             => 403,
        'delete_trash_disabled'      => 503,
        'delete_not_draft'           => 409,
        'delete_grouped'             => 409,
        'delete_failed'              => 500,
        'slug_mismatch'              => 409,
        'read_password_protected'    => 403,
        'read_wrong_site'            => 403,
        'read_expired'               => 403,
        'adopt_wrong_site'           => 403,
        'adopt_expired'              => 403,
        'adopt_types_unscoped'       => 403,
        'adopt_post_out_of_scope'    => 403,
        'post_already_identified'    => 409,
        'adopt_repeat'               => 409,
        'adopt_piece_taken'          => 409,
        'adopt_busy'                 => 409,
        'adopt_link_unresolved'      => 409,
        'not_adopted'                => 409,
        'adopt_failed'               => 500,
        'post_out_of_scope'          => 403,
        // A live status on `/content`: the body is well formed, and what it
        // asks for is the one thing the connector never does.
        'status_not_allowed'         => 403,
        // A rewrite refused for want of the client's confirmation: absent on
        // an adopted post or on a delivered one, unsigned, for another site,
        // stale, or spent.
        'post_adopted'               => 403,
        'rewrite_unconfirmed'        => 403,
        'confirmation_unsigned'      => 403,
        'confirmation_wrong_site'    => 403,
        'confirmation_expired'       => 403,
        'confirmation_spent'         => 409,
        'request_spent'              => 409,
        'spend_failed'               => 503,
        'publish_wrong_site'         => 403,
        'publish_expired'            => 403,
        'link_wrong_site'            => 403,
        'link_expired'               => 403,
        'https_required'             => 403,
        'retranslate_live'           => 403,
        'post_type_out_of_scope'     => 403,
        'existing_post_type_out_of_scope' => 403,
        'link_post_type_out_of_scope' => 403,
        // ONE CODE OVER FIVE BRANCHES, and 403 for the same reason the four
        // above it are: the body is well formed and the site is fine. What is
        // wrong is that nothing here can show this body came from the tenant
        // who holds the signing key. WHICH of the five fired is in the
        // `reason`, never in the code -- a caller's handling of all five is
        // identical (stop, and put a human on it), and five codes would invite
        // one that retried on `mismatch`.
        'attestation_unverified'     => 403,
        'capability_mismatch'        => 409,
        'unsupported_language'       => 409,
        'group_unknown'              => 409,
        'already_grouped'            => 409,
        'group_disagreement'         => 409,
        'language_disagreement'      => 409,
        'source_group_unset'         => 500,
        'source_group_unreadable'    => 500,
        'identifier_mismatch'        => 409,
        'revision_mismatch'          => 409,
        // WPML's "Translate Everything Automatically" is on, or WPML will not
        // say whether it is: the site has to change, not the request.
        'wpml_translate_everything_on'      => 409,
        'wpml_translate_everything_unknown' => 409,
        'wpml_unavailable'           => 503,
        'no_row_lock'                => 503,
        'insert_failed'              => 500,
        'update_failed'              => 500,
    ];

    /**
     * The post ids in the body, or null if the body is not the shape it claims.
     *
     * Public so the set this extracts can be compared BY TEST against the set
     * `CadenceLinkRequest` goes on to write. The two read the same body
     * independently, and nothing but that comparison stops them drifting.
     *
     * @return list<int>|null
     */
    public static function post_ids(array $body): ?array {
        // A body naming neither is not malformed -- it simply names no posts,
        // and is refused by the caller for that. Kept distinct from null so
        // that refusal has something to be reachable through.
        if (!isset($body['source']) && !isset($body['translations'])) {
            return [];
        }
        if (!isset($body['source']) || !is_array($body['source'])
            || !isset($body['translations']) || !is_array($body['translations'])) {
            return null;
        }
        // The source is a post like any other, and is written like any other,
        // so it is authorised like any other. It leads because that is the
        // order `run` writes in, and the two orders are compared by test.
        $posts = array_merge([$body['source']], $body['translations']);
        // A JSON object decodes to a PHP array too, so only the KEYS separate
        // the documented `[{...}, {...}]` from an `{"a": {...}}` that would
        // otherwise pass every per-post check below. `array_is_list` and not
        // `array_keys(...) === range(0, count - 1)`: `range(0, -1)` is `[0, -1]`,
        // so that spelling rejects the empty list as malformed and the
        // deliberate refusal below it never runs.
        if (!array_is_list($body['translations'])) {
            return null;
        }
        $ids = [];
        foreach ($posts as $p) {
            if (!is_array($p) || !isset($p['post_id'])) {
                return null;
            }
            $id = $p['post_id'];
            // `is_int` is false for '4', for 4.0 and -- unlike the same test in
            // several other languages -- for true. No separate bool check: a
            // guard that cannot fail is not a guard, and mutation says so.
            if (!is_int($id) || $id < 1) {
                return null;
            }
            $ids[] = $id;
        }
        return $ids;
    }
}

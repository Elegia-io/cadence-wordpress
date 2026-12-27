<?php
/**
 * Decide whether one translation link plan may be written, then write it.
 *
 * THIS CODE DOES NOT TRUST ITS CALLER, and that is its whole reason for
 * existing as more than a relay. The caller computes a plan and has its own
 * refusals; they ran on another machine, against a read that may since have
 * gone stale -- somebody unlinked the pair in wp-admin a minute ago. This runs
 * where the truth is, so it re-derives every precondition from the database and
 * refuses when the plan disagrees with what the site actually says.
 *
 * DIRECTION OF ERROR. A missing link costs a human one action in wp-admin. A
 * wrong link tells the site the German post translates the wrong Italian one,
 * and the site serves that to real visitors under an `hreflang` that lies.
 * And WPML's own documentation for `wpml_set_element_language_details`: *"If
 * set to FALSE it will create a new trid for the element causing any potential
 * translation relations to/from it to disappear."* So a write with an
 * unestablished group DESTROYS relations that already exist, including ones a
 * human made by hand.
 *
 * Every refusal below therefore fails toward writing NOTHING, and the whole
 * plan is checked before any of it is written -- a partially applied plan is a
 * translation group with one member in it. Any future change that makes this
 * more eager is a regression even if it raises the automation rate.
 *
 * THE ONE EXCEPTION, AND WHY IT IS UNAVOIDABLE. When the plan says
 * `create_group` there is no group id yet: it is invented by WPML during the
 * first write, and the sentence quoted above says it invents ONE PER ELEMENT.
 * Writing a null trid for every element therefore builds a group of one per
 * post and links nothing, while the count of writes issued still says two. So
 * the create path writes the SOURCE first, reads the group WPML gave it back
 * out of the site, and writes each translation under that id. Two refusals
 * exist for the gap between those steps, and they are the only refusals here
 * that have already written something; both say so in the answer
 * (`written`, and the report's `linked`) rather than leaving the caller to
 * infer it from a bare `ok: false`.
 *
 * TESTED AGAINST WORDPRESS 7.1 AND WPML 5.0.1. A falsy `trid` on
 * `wpml_set_element_language_details` creates a new trid for that element and
 * drops its existing relations (quoted above), and it does so PER ELEMENT --
 * the action is told about one element and has no way to know the call is one
 * of a set, which is why the ordered write below is necessary.
 * `wpml_element_language_details` read immediately afterwards, in the SAME
 * request, answers with the trid the write just invented, which is what lets
 * the create path complete live rather than across two requests.
 *
 * POLYLANG GROUPS POSTS WITHOUT A GROUP ID and links them in one call, so it
 * has its own path, `run_polylang`, entered after the same checks. The rules
 * are the ones above: everything is read first, and a relation the plan does
 * not name is never dropped.
 *
 * WPML reports only PUBLISHED posts from `wpml_get_element_translations`
 * unless it is asked with `all_statuses`, outside an admin request. See
 * `members_outside_plan`.
 *
 * @package CadenceConnector
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

// Loaded by WordPress, never fetched over HTTP: an include reached directly
// runs with none of the environment the code below assumes it has.
if (!defined('ABSPATH')) {
    exit;
}

final class CadenceLinkRequest {

    /**
     * Every code `run` can refuse with. Published so the REST layer can be
     * tested for covering all of them rather than for covering the ones its
     * own tests happened to name.
     */
    public const REFUSAL_CODES = [
        'bad_plan',
        'contradictory_instructions',
        'no_group_named',
        'group_unknown',
        'already_grouped',
        'group_disagreement',
        'language_disagreement',
        'source_group_unset',
        'source_group_unreadable',
        'wpml_unavailable',
        'post_out_of_scope',
        'link_post_type_out_of_scope',
        // ONE CODE OVER FIVE BRANCHES, and the branch travels beside it in
        // `attestation_branch` rather than as five codes: a caller's handling of
        // all five is identical -- stop, and put a human on it.
        CadenceAttestation::CODE,
        'link_wrong_site',
        'link_expired',
        CadenceAttestation::SPENT_CODE,
        'spend_failed',
    ];

    /** A bare lowercase WPML language code: `de`, `pt-br`, `zh-hant-hk`. */
    private const LANGUAGE = '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/';

    /**
     * A REFUSAL CARRIES A CODE AS WELL AS A REASON. The reason is prose, for
     * the human reading a log, and it is free to change. The code is the API:
     * the caller uses it to decide whether to re-read this site and retry
     * (`group_unknown`, `already_grouped`, `group_disagreement`,
     * `language_disagreement` -- the site disagrees with the plan) or to stop
     * and fix the plan itself (`bad_plan`,
     * `contradictory_instructions`, `no_group_named` -- no re-read can help).
     * A caller that had to tell those apart by matching the prose would be
     * matching on spellings this file changes freely.
     *
     * `source_group_unset` and `source_group_unreadable` are a third class and
     * the reason the code is not merely a status in disguise: the source WAS
     * written and the translations were not. A caller reading them as "the site
     * disagreed, nothing happened" would be wrong about the site, so they are
     * not spelled as the 409s above even though a re-read is the next step for
     * both.
     *
     * @param array $plan the JSON body, already decoded
     * @param list<string>|null $post_types the post types the presenting key
     *                    reaches, or null for a key issued before the field
     *                    existed -- which links in any type, exactly as it did
     *                    before this plugin was updated under it. REQUIRED and
     *                    without a default, unlike `$key_id` below: null here
     *                    is the WIDE case, so a call site that forgot it would
     *                    read as a key that named no type and the scope would
     *                    quietly stop applying at this route again.
     * @param string|null $key_id the public id of the presenting key. Null is
     *                    a caller this route cannot name, and it reaches only
     *                    the posts that carry no key stamp -- every post that
     *                    names one is refused. Optional so that the default is
     *                    the NARROW case rather than the wide one: no identity
     *                    is not a wildcard.
     * @param string|null $attestation the `X-Cadence-Attestation` header as
     *                    presented, or null when it is absent. Optional so the
     *                    default is the NARROW case, like `$key_id` above: a
     *                    call site that forgets it sends no signature, which is
     *                    refused on every key that does not carry the
     *                    unsigned-publish exemption.
     * @return array{ok: bool, code?: string, reason?: string, written?: int,
     *               report?: array, attestation?: string, attestation_kid?: string,
     *               attestation_branch?: string}
     */
    public static function run(array $plan, ?array $post_types, ?string $key_id = null,
                               ?string $attestation = null): array {
        // THE ATTESTATION, AND IT RUNS FIRST -- BEFORE THIS SITE IS ASKED
        // ANYTHING AT ALL, including whether it has WPML.
        //
        // WITHOUT attestation, a holder of a leaked `translation.link` key
        // could associate posts with nothing proving the request came from
        // the tenant who holds the signing key -- and `source_language_code`
        // goes straight into WPML's write, so a tamper here ALTERS A WRITE
        // rather than merely causing a refusal.
        //
        // BEFORE EVERY REFUSAL THAT READS THE CLIENT'S SITE, which is the harm
        // property and not merely the place the lines sit. `wpml_unavailable`
        // says whether WPML is installed here; `post_out_of_scope` sorts an id
        // into this key's Cadence posts or everything else; `group_disagreement`
        // names a trid, which is a row id in the client's database. Each is a
        // disclosure, and the attestation is what earns the right to look.
        //
        // AND THE SIGNABLE REDUCTION IS BEFORE IT, because there have to be
        // bytes before there is anything to verify. That refusal is `bad_plan`
        // -- a plan whose `create_group` is not a JSON boolean, or whose
        // `post_id` is a string, has no rendering at all -- and it reads nothing
        // about the site, so it discloses nothing by running first.
        //
        // WHAT IS NOT HERE, DELIBERATELY: the rest of `validate_shape`. Whether
        // two members claim one language, whether a code is well formed, whether
        // a post appears twice -- all of it is decided AFTER the signature, on
        // its own grounds. The tie-break in the canonical order exists exactly
        // so an ambiguous plan still has one material to verify against.
        $fields = CadenceAttestation::link_fields($plan);
        if (is_string($fields)) {
            return ['ok' => false, 'code' => 'bad_plan', 'reason' => $fields];
        }
        $attested = CadenceAttestation::verify(
            $attestation, '/translation-group', $fields, $key_id);
        if ($attested['ok'] !== true) {
            return ['ok' => false, 'code' => $attested['code'],
                    'reason' => $attested['reason'],
                    'attestation_branch' => $attested['branch']];
        }
        // WHICH SITE, WHEN, AND ONCE, before the site is asked anything.
        if ($fields['site'] !== CadenceAttestation::site()) {
            return ['ok' => false, 'code' => 'link_wrong_site',
                    'reason' => 'the plan was signed for another site; nothing was linked'];
        }
        $at = CadenceAdoptRequest::issued_at($fields['issued_at']);
        $now = time();
        if ($at === null || abs($now - $at) > CadenceAdoptRequest::WINDOW) {
            return ['ok' => false, 'code' => 'link_expired', 'reason' => sprintf(
                'issued_at is not a UTC ISO-8601 time within %d seconds of this site\'s clock; nothing was linked',
                CadenceAdoptRequest::WINDOW)];
        }
        $spent = CadenceAttestation::spend('/translation-group', $fields, $now);
        if ($spent !== null) {
            return $spent;
        }

        // BEFORE ANYTHING ELSE, INCLUDING THE PLAN'S OWN SHAPE: a server that
        // cannot perform this request at all has no standing to tell the caller
        // its request is malformed.
        //
        // WordPress is perfectly content with a filter nobody implements -- it
        // hands back the default it was given -- and with an action nobody
        // listens to. So on a site with no WPML every precondition below reads
        // as agreeable and every write goes nowhere: a `200 {"written": 2}`
        // that linked nothing at all.
        //
        // Two plugins at once are refused with the same code: neither one's
        // answer about a group can be taken for the site's.
        //
        // The question is asked of the CAPABILITY -- is anything listening --
        // and not of a name: `defined('ICL_SITEPRESS_VERSION')` would be a
        // check on the spelling of an implementation, and answers yes for a
        // WPML that is present but has these hooks disabled.
        //
        // THE VERSION IS RECORDED, NEVER CONSULTED. The plugin supports WPML
        // 4.5 or newer, and a refusal here names the WPML the site reports,
        // so a support report says which one was in play. It is the value of
        // the refusal's `wpml_version` and nothing else.
        $backend = CadenceLanguages::backend();
        if ($backend !== CadenceLanguages::WPML && $backend !== CadenceLanguages::POLYLANG) {
            return array_filter(['ok' => false, 'code' => 'wpml_unavailable', 'reason' =>
                'this site must run exactly one translation plugin, WPML or Polylang, so a link cannot be read or written here',
                'wpml_version' => self::observed_wpml_version()], static fn ($v) => $v !== null);
        }

        $posts = self::validate_shape($plan);
        if (is_string($posts)) {
            return ['ok' => false, 'code' => 'bad_plan', 'reason' => $posts];
        }

        // WHICH PIECE THIS LINK BELONGS TO, and the one field of the report
        // this route cannot derive from the site. OPTIONAL, and the report is
        // emitted only when it is given: a caller that names no piece gets
        // exactly the `{ok, written}` it got before this field existed, rather
        // than a report filed under an identity that has nothing to join it
        // to. `piece_id` and not a second spelling -- the wire carries
        // one name for this value, and `/content` already answers under it.
        $piece_id = $plan['piece_id'] ?? null;
        if ($piece_id !== null && (!is_string($piece_id) || trim($piece_id) === '')) {
            return ['ok' => false, 'code' => 'bad_plan',
                    'reason' => 'piece_id is present but is not a non-blank string'];
        }
        // THIS IS THE AUTHORISATION BOUNDARY, and it is here rather than in the
        // route's `permission_callback` for two reasons. It is the layer the
        // write cannot be reached without -- anything calling `run` passes
        // through it, including a future second caller that never registers a
        // route -- and a `permission_callback` can only answer true or false,
        // which WordPress turns into its own `rest_forbidden` with no code the
        // caller can match on. `CadenceKey::authorises` up at the route is the
        // TRIPWIRE: it refuses a key that holds nothing here, earlier and
        // cheaper, and this refuses regardless of whether it ran.
        //
        // WHAT IT NARROWS. `translation.link` used to authorise linking ANY
        // post on the site, because the per-post `current_user_can('edit_post')`
        // it replaced had no user to ask about. It now reaches only the posts
        // this plugin created, and of those only the ones THIS key created.
        //
        // ONE REFUSAL OVER BOTH, and that is the correction rather than the
        // original design: they were refused separately, as two facts, until
        // the PAIR of codes turned out to be a provenance oracle -- any id on
        // the site sorted into another tenant's Cadence posts or everything
        // else, behind a credential this route verifies no signature for.
        // `CadenceKey::reaches` asks the conjunction, so there is one branch
        // and the refusal still names what fired. Do not re-split them.
        //
        // AFTER EVERY `bad_plan` AND BEFORE EVERY OTHER CODE. A body this
        // cannot read is refused on its shape whichever posts it names, so
        // "fix your JSON" never depends on which credential asked -- and a
        // caller fixing a malformed body is not sent chasing a scope that was
        // never the problem.
        //
        // BEFORE ANY GROUP IS READ, not merely before any is written. A
        // `group_disagreement` names the trid the site holds for a post, which
        // is a row id in the client's database; a caller that may not touch the
        // post may not learn that about it either. So scope is settled for
        // every post in the plan first, and the plan's own semantics -- which
        // group it names, and whether the site agrees -- are interpreted only
        // over posts this key may act on.
        //
        // ONE QUESTION, ONE CODE, AND THE MERGE IS THE POINT. This asks
        // whether the presenting key REACHES the post, which is a single fact
        // about this caller's entitlement, and the refusal asserts exactly that
        // and nothing finer.
        //
        // IT USED TO BE TWO. `post_out_of_scope` said "not a piece this
        // connector published" -- absent and not-ours together, which
        // `get_post_meta` cannot tell apart anyway -- and `post_other_key` said
        // "ours, but another key's". The second code therefore partitioned the
        // id space into "another tenant's Cadence post" and everything else,
        // and a key holding `translation.link` could walk it one 403 at a time.
        // What that discloses is PROVENANCE -- which of two tenants on one site
        // published a given post -- and per-key scope was added to protect
        // precisely that. The walk needed only a leaked connector key, because
        // this route verified no attestation at all; it verifies one now, and
        // the merge STAYS -- a signature narrows who can ask, and a key
        // carrying the unsigned-publish exemption asks with none.
        //
        // AND IT IS NOT ONE SENTENCE OVER TWO DENY CLASSES, which is the defect
        // the rest of this vocabulary avoids. There is one predicate here,
        // `CadenceKey::reaches`, and one branch; the sentence names the branch
        // that fired and asserts no access that never happened. Merging the
        // MESSAGES while keeping two predicates would have been the defect;
        // merging the QUESTION is what removes the oracle.
        //
        // WHAT A LEGITIMATE CALLER LOSES: it can no longer read "republish this
        // through /content" against "present the key that owns it" off the
        // code. It keeps the id it sent, the fact that this credential does not
        // reach it, and the operator's own record of what it published. The
        // one case that genuinely differs -- a rotated key over its own older
        // pieces -- is answered by the admin screen, on the site, by someone
        // entitled to both.
        //
        // WHAT STAYS WIDE, deliberately: a
        // post carrying no key stamp is admitted to ANY key that reaches it,
        // because every piece published before the stamp existed carries none
        // and refusing them would break every link over content already live.
        // See `CadenceKey::created_by`. That set never grows.
        foreach ($posts as $p) {
            if (!CadenceKey::reaches($p['post_id'], $key_id)) {
                // The id and the claim, and nothing else. Not whether the site
                // has such a post, not whether this connector published it, not
                // the key id it carries, not its identifier, title, type or
                // status -- the same line `identifier_mismatch` draws one route
                // over, for the same reason: a refusal that spelled out what
                // the site holds would hand it to any caller holding a key.
                return ['ok' => false, 'code' => 'post_out_of_scope', 'reason' => sprintf(
                    'post %d is not one this key may link; nothing was linked',
                    $p['post_id'])];
            }
            // AND THE POST IS IN A TYPE THIS KEY STILL REACHES.
            //
            // WHY THE LINKING ROUTE NEEDS IT AT ALL, given that it writes no
            // text. The two predicates above stop at the same place the
            // replace route's do: `created_by` admits every post made before
            // the key stamp existed, and over that set two keys on one site do
            // not separate. A key scoped to `post` could therefore attach an
            // unstamped `page` -- another tenant's, or one an operator has
            // since put out of this key's reach -- into a translation group,
            // and WPML's own action DESTROYS the relations a post already had
            // when it is handed a group that is not its own. The act is
            // narrower than a rewrite; the damage it can do to a relation a
            // human made by hand is not.
            //
            // ITS OWN CODE, NOT `existing_post_type_out_of_scope`. That one is
            // asked of a PIECE the caller named by identifier, on the two
            // routes that create or overwrite text, and its sentence ends
            // "nothing was written". This is asked of a POST the caller named
            // by id, and ends "nothing was linked". A caller matching on the
            // code to decide what did not happen would otherwise be told about
            // an act it never asked for.
            //
            // LAST OF THE THREE, AND THE ORDER IS THE GUARD. The linking route
            // is asked about a bare post ID -- it holds no identifier for the
            // post the way `/content/replace` does, so it has no
            // `identifier_mismatch` to hide behind and this is the ONLY check
            // here that can answer a question about the post's own type. Run
            // first, it would answer "is post N inside this key's types" for
            // every post id on the site, which is the post's type by another
            // name and a type oracle over posts the caller may not touch at
            // all. Run last, it is reachable only for a post that already
            // passed the entitlement check -- one this key published, or an
            // unstamped one it inherits -- so the only type it can be made to
            // speak about is a post the caller already reaches. (ONE check,
            // not two: `reaches` is the conjunction of the two predicates,
            // merged because the pair of codes was an oracle.)
            //
            // THE POSITION MATTERS: move this block above the reach check and
            // two posts outside the key's reach stop answering with the same
            // refusal.
            //
            // `null` names no type and means ANY, so a key issued before the
            // field existed links what it always linked.
            // AN ABSENT POST IS NOT A TYPE QUESTION. `get_post_type()` answers
            // `false` for an id with no row, and `false` is in no key's type
            // list -- so a stamped post that has since been deleted answered
            // "this key does not reach that type" and sent an operator to widen
            // a key over a post that is simply gone. `validate_against_site`
            // below says `does not exist`, which is the true sentence, and it
            // is what a key naming no types has always got for the same input.
            // Nothing leaks by letting it through: reaching the type check at
            // all means the entitlement check already said yes.
            $type = get_post_type($p['post_id']);
            // AND THE POST IS A CONTENT TYPE THIS KEY REACHES, IN ONE CHECK
            // WITH ONE MESSAGE -- the identical guard on `/content/replace`,
            // for the identical reason. `CadenceKey::is_content_type` refuses
            // a type that is not content whatever the scope; the explicit
            // scope-list membership below is the other half. Merged rather than
            // split into two refusals with two sentences: a caller could otherwise tell "this type is
            // never content" apart from "this key was never scoped to it",
            // and neither is the site's to disclose. `$type === false` is an
            // absent post, not a type question, and falls through unchanged
            // to `validate_against_site` below, which names the true reason
            // -- the post does not exist.
            if ($type !== false
                    && (!CadenceKey::is_content_type($type, $post_types)
                        || ($post_types !== null && !in_array($type, $post_types, true)))) {
                // The id the caller sent and the key's OWN scope, which is the
                // caller's to know -- and never the type the post is in, which
                // is the site's: neither sentence below names it, so each is
                // ONE FIXED STRING per key configuration and nothing about the
                // refusal varies with what type the post actually is.
                return ['ok' => false, 'code' => 'link_post_type_out_of_scope', 'reason' => $post_types !== null
                    ? sprintf('post %d is of a type this key does not reach; this key is scoped to '
                        . '%s, and nothing was linked', $p['post_id'], implode(', ', $post_types))
                    : sprintf('post %d is of a type this connector does not work on: it links only a type '
                        . 'the site shows publicly and that has a title and an editor, whatever types the '
                        . 'key names; nothing was linked', $p['post_id'])];
            }
        }

        // NOW the site may be asked about these posts, because the key reaches
        // every one of them. A refusal here is still `bad_plan`: the caller may
        // act on the post and its plan describes it wrongly.
        $site = self::validate_against_site($posts);
        if ($site !== null) {
            return ['ok' => false, 'code' => 'bad_plan', 'reason' => $site];
        }
        if ($backend === CadenceLanguages::POLYLANG) {
            return self::run_polylang($plan, $posts, $piece_id, $attested, $post_types, $key_id);
        }

        $create = $plan['create_group'];
        $trid   = $plan['trid'];

        // CONTRADICTORY INSTRUCTIONS ARE REFUSED, NEVER RESOLVED. `create_group`
        // with a trid asks for both "join group N" and "make a new one", and
        // the eager reading is the destructive one. A caller sending both has a
        // bug; picking a winner would hide it behind a plausible result.
        if ($create && $trid !== null) {
            return ['ok' => false, 'code' => 'contradictory_instructions',
                    'reason' => 'create_group is set and a trid is given; these are contradictory'];
        }
        if (!$create && $trid === null) {
            return ['ok' => false, 'code' => 'no_group_named',
                    'reason' => 'no trid and create_group is not set; there is no group to join'];
        }

        // EVERY POST IS READ BEFORE ANY IS WRITTEN. Reading them one at a time
        // as we write would leave a half-built group behind the first
        // disagreement, which is worse than the state we started in.
        foreach ($posts as $p) {
            $actual = self::current_trid($p['post_id'], $p['element_type']);
            if ($actual === false) {
                return ['ok' => false, 'code' => 'group_unknown', 'reason' => sprintf(
                    'post %d: WPML returned no language details, so its translation group is unknown; refusing to write one',
                    $p['post_id'])];
            }
            // WHAT WOULD BE DETACHED, not merely whether a group exists.
            //
            // This used to refuse on `$actual !== null`, which reads as "this
            // post is already grouped" and is TRUE OF EVERY POST on a real WPML
            // site: WPML assigns a trid on save, to posts this connector
            // created and to a post made by hand with `wp post create` alike.
            // Refusing on that condition would make the create path
            // unreachable and refuse the publish-then-link workflow at its
            // first call.
            //
            // The danger the refusal is for is the one WPML documents in this
            // file's header: a new trid makes existing relations disappear. A
            // post in a group of its OWN has no relations to lose, and that is
            // the state WPML leaves every new post in. So the question is
            // whether the group holds an element THIS PLAN DOES NOT NAME.
            if ($create && $actual !== null) {
                $outside = self::members_outside_plan($actual, $p['element_type'], $posts);
                if ($outside === false) {
                    return ['ok' => false, 'code' => 'group_unknown', 'reason' => sprintf(
                        'post %d is in a translation group, but WPML would not say which elements that '
                        . 'group holds; refusing to regroup a post whose relations cannot be read',
                        $p['post_id'])];
                }
                if ($outside !== []) {
                    return ['ok' => false, 'code' => 'already_grouped', 'reason' => sprintf(
                        'post %d is in a translation group with %s, which this plan does not name, so a '
                        . 'new group cannot be created without detaching %s',
                        $p['post_id'], CadenceReadRequest::name_posts($outside, $post_types, $key_id),
                        count($outside) === 1 ? 'it' : 'them')];
                }
            }
            // AND THE PLAN'S LANGUAGE IS THE SITE'S LANGUAGE.
            //
            // `write_element` writes `language_code` from the PLAN, straight
            // into WPML, and nothing compared it to what the site holds. Two
            // posts this connector placed as `en` and `de`, each alone in its
            // own group as WPML leaves them, named the other way round by a
            // stale plan: the members check passes, because nothing is outside
            // the plan, and the write swaps their languages. The site then
            // serves an `hreflang` that lies, and `linked` cannot see it
            // because it compares trids.
            //
            // The plan is refused rather than corrected: a caller whose read
            // has gone stale needs to know, and picking a winner between two
            // sources that disagree about a live article is the eager reading
            // this file exists not to take.
            $language = self::current_language($p['post_id'], $p['element_type']);
            if ($language !== null && $language !== $p['language_code']) {
                return ['ok' => false, 'code' => 'language_disagreement', 'reason' => sprintf(
                    'post %d is in %s on this site, but the plan calls it %s; refusing to write a '
                    . 'link that would change what language the site serves it as',
                    $p['post_id'], $language, $p['language_code'])];
            }
            if (!$create && $actual !== $trid) {
                return ['ok' => false, 'code' => 'group_disagreement', 'reason' => sprintf(
                    'post %d is %s on this site, but the plan says %d; refusing to write a link over a disagreement',
                    $p['post_id'], $actual === null ? 'in no translation group' : 'in another translation group',
                    $trid)];
            }
        }

        // THE CREATE PATH LEARNS ITS GROUP FROM ITS OWN FIRST WRITE. Handing
        // every element the same null trid asks WPML to invent a group for each
        // of them separately (see the header); the group has to exist before
        // the translations can name it, and the only thing that can bring it
        // into existence is the source's own write.
        //
        // The source, and not an arbitrary member: it is the element the report
        // is filed under and the one `/content` already placed, so if exactly
        // one post ends up in a group of its own, that post is the one a human
        // looking for this piece will find.
        if ($create) {
            $source = $posts[0];
            self::write_element($source, null);

            // READ BACK, NEVER ASSUMED. `do_action` returns nothing, so the id
            // WPML chose is not available from the write and cannot be guessed
            // -- and the two answers that are not an id are the two refusals
            // below rather than a value to write with.
            $group = self::current_trid($source['post_id'], $source['element_type']);
            if ($group === null) {
                // WPML ANSWERED, AND PUTS THE SOURCE IN NO GROUP. Either the
                // write went nowhere or it created nothing; either way there is
                // no id for the translations to join, and writing them with a
                // null trid is the very behaviour this ordering exists to stop.
                //
                // WHAT THIS MAY HAVE DESTROYED, now that the create path no
                // longer requires every post to be in no group. The check
                // above admits a group whose every member this plan names, so
                // the source may have shared its group with the translations,
                // and the null-trid write has just moved it out of that group
                // and left them in it. Nothing OUTSIDE the plan can have been
                // detached, which is what the check guarantees, and a caller
                // that re-reads and sends the identical plan again heals it.
                return self::half_written('source_group_unset', sprintf(
                    'post %d was written with no trid and WPML still puts it in no group, so there is no group for the %d translation(s) to join; they were not written',
                    $source['post_id'], count($posts) - 1), $piece_id, $posts);
            }
            if (!is_int($group)) {
                // A READ THAT IS NOT A READING. `false` is WPML saying nothing
                // usable about an element it answered for a moment ago, which
                // leaves the source's group unknown rather than absent -- and an
                // unknown group is the one thing that must never be written
                // over. A re-read is the caller's next step and the pre-write
                // check will refuse `group_unknown` until the site answers.
                return self::half_written('source_group_unreadable', sprintf(
                    'post %d was written with no trid and WPML then returned no usable language details for it, so the group it is now in cannot be named; the %d translation(s) were not written',
                    $source['post_id'], count($posts) - 1), $piece_id, $posts);
            }
            foreach (array_slice($posts, 1) as $p) {
                self::write_element($p, $group);
            }
        } else {
            foreach ($posts as $p) {
                self::write_element($p, $trid);
            }
        }
        return self::answer($posts, $piece_id, $attested);
    }

    /**
     * THE SAME LINK ON A POLYLANG SITE. Entered once every check that does not
     * depend on the plugin has passed.
     *
     * EVERY POST IS CHECKED BEFORE THE ONE WRITE, because
     * `pll_save_post_translations` protects nothing: it unlinks every old
     * sibling its array omits, and quietly drops an entry whose post holds
     * another language than its key says.
     *
     * NO LANGUAGE IS EVER SET HERE. `pll_set_post_language` on a grouped post
     * rewrites its group.
     *
     * NOT CAUGHT: a person linking one of these posts in wp-admin between the
     * check and the write. The WPML path has the same window.
     *
     * @param list<array> $posts the validated plan, source first
     */
    private static function run_polylang(array $plan, array $posts, ?string $piece_id, array $attested,
                                         ?array $post_types, ?string $key_id): array {
        if ($plan['trid'] !== null) {
            return ['ok' => false, 'code' => 'bad_plan', 'reason' =>
                    'the plan names a trid, and this site runs Polylang, whose translation groups have no number; '
                    . 'nothing was linked'];
        }
        if (!$plan['create_group']) {
            return ['ok' => false, 'code' => 'no_group_named',
                    'reason' => 'no trid and create_group is not set; there is no group to join'];
        }
        // One type for the whole plan: `validate_shape` refuses a mix.
        $type = (string) get_post_type($posts[0]['post_id']);
        if (CadenceLanguageDeclaration::untranslated($type)) {
            return ['ok' => false, 'code' => 'bad_plan', 'reason' => sprintf(
                'Polylang does not translate the post type %s on this site, so its posts cannot be linked; '
                . 'nothing was linked', $type)];
        }
        $named = array_column($posts, 'post_id');
        $group = [];
        foreach ($posts as $p) {
            $language = CadenceLanguages::language_of($p['post_id'], $p['element_type']);
            $siblings = CadenceLanguages::siblings($p['post_id'], $p['element_type']);
            if ($language === null || $siblings === false) {
                return ['ok' => false, 'code' => 'group_unknown', 'reason' => sprintf(
                    'post %d: Polylang would not say which language it is in or which posts translate it; '
                    . 'nothing was linked', $p['post_id'])];
            }
            if ($language !== $p['language_code']) {
                return ['ok' => false, 'code' => 'language_disagreement', 'reason' => sprintf(
                    'post %d is in %s on this site, but the plan calls it %s; nothing was linked',
                    $p['post_id'], $language, $p['language_code'])];
            }
            $outside = array_values(array_diff($siblings, $named));
            if ($outside !== []) {
                return ['ok' => false, 'code' => 'already_grouped', 'reason' => sprintf(
                    'post %d is in a translation group with %s, which this plan does not name, so linking it '
                    . 'would detach %s; nothing was linked',
                    $p['post_id'], CadenceReadRequest::name_posts($outside, $post_types, $key_id),
                    count($outside) === 1 ? 'it' : 'them')];
            }
            $group[$p['language_code']] = $p['post_id'];
        }
        pll_save_post_translations($group);
        // COUNTED FROM THE SITE, not from the plan: Polylang attaches the posts
        // one by one, and a link needs two.
        $linked = count(self::linked($posts));
        return ['written' => $linked === 0 ? 0 : $linked + 1] + self::answer($posts, $piece_id, $attested);
    }

    /**
     * The answer once every write of the plan was issued.
     *
     * @param list<array> $posts the validated plan, source first
     */
    private static function answer(array $posts, ?string $piece_id, array $attested): array {
        // WHAT THE ATTESTATION SAID, carried down from the one verification
        // of this request rather than re-derived: a second would be a second
        // chance to disagree with the first. The same two fields the other two
        // routes answer with, so a caller reading them never has to know which
        // route it called.
        $answer = ['ok' => true, 'written' => count($posts),
                   'attestation' => $attested['attestation']]
            + (isset($attested['kid']) ? ['attestation_kid' => $attested['kid']] : []);
        if ($piece_id !== null) {
            $answer['report'] = self::report($piece_id, $posts);
        }
        return $answer;
    }

    /**
     * One element into one translation group. The only place this file writes.
     *
     * @param array $p one validated plan entry
     * @param int|null $trid the group to write, or null to have WPML invent one
     */
    private static function write_element(array $p, ?int $trid): void {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        do_action('wpml_set_element_language_details', [
            'element_id'           => $p['post_id'],
            'element_type'         => $p['element_type'],
            'trid'                 => $trid,
            'language_code'        => $p['language_code'],
            'source_language_code' => $p['source_language_code'],
        ]);
    }

    /**
     * A REFUSAL THAT HAS ALREADY WRITTEN THE SOURCE, and the only kind here.
     *
     * It carries the same two fields a success does -- `written`, and the
     * report when a piece was named -- because a half-applied plan the caller
     * cannot see is worse than either outcome: the caller's own record would
     * file nothing for a run that changed the site. `written` is 1 by
     * construction and not a count of the loop: the loop below the refusal
     * never ran.
     *
     * The report is the same read-back the success path emits, and on this path
     * it reports `linked: []` for the same reason it reports it anywhere -- the
     * source's group could not be read as an id, so no translation can be shown
     * to share it.
     *
     * @param list<array> $posts the validated plan, source first
     */
    private static function half_written(string $code, string $reason,
                                        ?string $piece_id, array $posts): array {
        $answer = ['ok' => false, 'code' => $code, 'reason' => $reason, 'written' => 1];
        if ($piece_id !== null) {
            $answer['report'] = self::report($piece_id, $posts);
        }
        return $answer;
    }

    /**
     * WHAT THIS CALL ACTUALLY DID, in the fields the caller's verifier reads.
     *
     * `linked` IS RE-READ FROM THE SITE, NEVER PROJECTED FROM THE PLAN. The
     * languages are all sitting in `$posts` and copying them out would be
     * cheaper, truthful-looking and wrong: it would report a link for every
     * element the plan named, which is the request echoed back with an `ok`
     * beside it. `do_action` returns nothing at all, so the only evidence a
     * write landed is what WPML says afterwards -- and the same silence that
     * produced `200 {"written": 2}` on a site with no WPML produces an empty
     * `linked` here, which is the direction of error this field is for.
     *
     * So: the SOURCE's group is read back first, and a translation is reported
     * as linked only when the site puts it in that same group. A group that
     * cannot be read at all (`false`, or `null` for "in no group") links
     * nothing, and `written` beside an empty `linked` is the honest shape for
     * writes that went nowhere. Polylang has no group id to compare, so there a
     * translation is linked when the source's group names it and its own group
     * names the source.
     *
     * `placed` is empty here and always will be, for the mirror image of the
     * reason `linked` is empty on `/content`: this route associates posts that
     * already exist and creates none. Reporting a placement it did not make is
     * the same error one boundary over.
     *
     * `observed_unsupported` is ABSENT rather than empty. This route never asks
     * the site which languages it serves, and an empty list would be an absence
     * nothing measured -- the one field here that would be a claim rather than
     * a reading.
     *
     * Ids, counts and language codes only. No title, no slug, no excerpt: a
     * report travels to a caller that is trusted with the link it asked for and
     * not with the site's copy.
     *
     * @param list<array> $posts the validated plan, source first
     */
    private static function report(string $piece_id, array $posts): array {
        $source = $posts[0];
        // The SOURCE's post id: `piece_id` names the piece, and the source is
        // the post that piece is. It is the pair `/content` already reported
        // when it placed that piece, so the two rows join on both fields; a
        // translation's id would be a different piece's, and picking one of
        // several would be arbitrary.
        return [
            'piece_id' => $piece_id,
            'post_id'  => $source['post_id'],
            'placed'   => [],
            // The source's own language is deliberately NOT in here. It is
            // what `/content` reported under `placed` for this piece, and
            // leaving it out makes an empty `linked` unambiguous: nothing was
            // associated, rather than "only the piece itself".
            'linked'   => self::linked($posts),
            // Nothing was refused per language. Every refusal this route has is
            // total -- it returns `ok: false` and writes nothing -- so a report
            // exists only where there is no refusal to list. Measured, not
            // assumed empty.
            'refused'  => [],
        ];
    }

    /**
     * The languages of the plan's translations that the site now holds in the
     * source's group. See `report()`.
     *
     * @param list<array> $posts the validated plan, source first
     * @return list<string>
     */
    private static function linked(array $posts): array {
        $source = $posts[0];
        $linked = [];
        if (CadenceLanguages::backend() === CadenceLanguages::POLYLANG) {
            // BOTH ENDS ARE ASKED. Polylang writes the list of members once and
            // then attaches each post to it, so a post that failed to attach is
            // still on the list the source reads.
            $named = CadenceLanguages::siblings($source['post_id'], $source['element_type']) ?: [];
            foreach (array_slice($posts, 1) as $p) {
                $back = CadenceLanguages::siblings($p['post_id'], $p['element_type']) ?: [];
                if (in_array($p['post_id'], $named, true) && in_array($source['post_id'], $back, true)) {
                    $linked[] = $p['language_code'];
                }
            }
        } elseif (is_int($group = self::current_trid($source['post_id'], $source['element_type']))) {
            foreach (array_slice($posts, 1) as $p) {
                if (self::current_trid($p['post_id'], $p['element_type']) === $group) {
                    $linked[] = $p['language_code'];
                }
            }
        }
        return $linked;
    }

    /**
     * The plan's own shape, checked without coercion.
     *
     * PHP WILL HAPPILY MAKE `"5"` INTO `5` AND `true` INTO `1`, which is how a
     * boolean post id becomes post 1 and a JSON string trid becomes a real
     * group. Every scalar here is checked with `is_int` / `is_string` / `is_bool`
     * and never cast. Returns the flat post list, or a reason string.
     *
     * @return list<array>|string
     */
    /**
     * The checks that ask the SITE, run only over posts scope already admitted.
     *
     * Split out of `validate_shape` because that runs before the authorisation
     * boundary and these two reads disclose, for any post id, whether it exists
     * and what type it really is. Scope needs only the id -- `get_post_meta` on
     * an id the site does not have answers `''`, so a missing post is refused as
     * out of scope and stops being distinguishable from a post this connector
     * did not publish, which is the right answer to give a caller that may not
     * touch either.
     *
     * Returns a string on refusal, exactly as `validate_shape` does, so the
     * caller's `bad_plan` mapping is unchanged for a caller whose posts it may
     * act on: a Cadence post named with the wrong `element_type` is still a bad
     * plan, and is still told so.
     */
    private static function validate_against_site(array $posts) {
        foreach ($posts as $index => $p) {
            $where = $index === 0 ? 'source' : "translation $index";
            // The post has to be one this site actually has, of the type the
            // plan claims. A plan naming a post id that does not exist is not a
            // link to write; it is a caller talking about a different site.
            $post_type = get_post_type($p['post_id']);
            if ($post_type === false || get_post_status($p['post_id']) === false) {
                return "$where names post {$p['post_id']}, which does not exist on this site";
            }
            if ('post_' . $post_type !== $p['element_type']) {
                return sprintf('%s names post %d, whose type is `%s` and not `%s`',
                    $where, $p['post_id'], $post_type, $p['element_type']);
            }
        }
        return null;
    }

    private static function validate_shape(array $plan) {
        foreach (['trid', 'create_group', 'source', 'translations'] as $key) {
            if (!array_key_exists($key, $plan)) {
                return "the plan has no '$key'";
            }
        }
        if (!is_bool($plan['create_group'])) {
            return 'create_group is not a boolean';
        }
        // `is_bool` first: `true` is an int to a loose check but not a trid.
        if ($plan['trid'] !== null
            && (is_bool($plan['trid']) || !is_int($plan['trid']) || $plan['trid'] <= 0)) {
            return 'trid is neither null nor a positive integer';
        }
        if (!is_array($plan['source']) || !is_array($plan['translations'])) {
            return 'source or translations is not an object';
        }
        if ($plan['translations'] === []) {
            return 'the plan has no translations, so there is nothing to link';
        }

        $posts = [];
        foreach (array_merge([$plan['source']], array_values($plan['translations'])) as $i => $p) {
            $where = $i === 0 ? 'source' : "translation $i";
            if (!is_array($p)) {
                return "$where is not an object";
            }
            foreach (['post_id', 'language_code', 'element_type'] as $key) {
                if (!array_key_exists($key, $p)) {
                    return "$where has no '$key'";
                }
            }
            if (is_bool($p['post_id']) || !is_int($p['post_id']) || $p['post_id'] <= 0) {
                return "$where has a post_id that is not a positive integer";
            }
            if (!is_string($p['language_code'])
                || !preg_match(self::LANGUAGE, $p['language_code'])) {
                return "$where has a language_code that is not a bare lowercase code";
            }
            // The WRITE spelling, which is what WPML's action expects. `page`
            // and `post_page` are different element types to WPML and the wrong
            // one matches nothing -- silently.
            if (!is_string($p['element_type']) || !str_starts_with($p['element_type'], 'post_')) {
                return "$where has an element_type that is not a `post_`-prefixed WPML type";
            }
            $src = $p['source_language_code'] ?? null;
            if ($src !== null && (!is_string($src) || !preg_match(self::LANGUAGE, $src))) {
                return "$where has a source_language_code that is not a bare lowercase code";
            }
            $p['source_language_code'] = $src;

            // WHETHER THE POST EXISTS, AND WHAT TYPE IT IS, ARE ASKED OF THE
            // SITE -- so they are NOT asked here. `validate_shape` runs before
            // the scope loop, and two site reads in it answered, for any post
            // id on the site, whether that post exists and what its real type
            // is: `names post 7, which does not exist on this site` against
            // `names post 7, whose type is 'page' and not 'post_zzz'` is an
            // enumeration oracle for every post on a client's WordPress,
            // reachable with a `translation.link` key alone. Moved to
            // `validate_against_site`, which runs AFTER scope.
            $posts[] = $p;
        }

        // ONE POST PER LANGUAGE, and one post named once. Two candidates for a
        // language is a coin flip whose losing side is served under a lying
        // hreflang; the same post twice would have it written into the group
        // under two languages.
        $by_language = [];
        $ids = [];
        foreach ($posts as $p) {
            if (isset($by_language[$p['language_code']])) {
                return "two posts claim language `{$p['language_code']}`; the mapping is ambiguous";
            }
            if (isset($ids[$p['post_id']])) {
                return "post {$p['post_id']} appears twice in this plan";
            }
            // EVERY MEMBER NAMES THE SAME ELEMENT TYPE. `validate_against_site`
            // checks each member's `element_type` against its OWN post's real
            // type, one at a time, so a plan naming `post_post` for the source
            // and `post_page` for a translation passes that check on both
            // counts while asking WPML to group a post together with a page --
            // a mix nothing downstream refuses. Refused here, on the plan
            // alone, before any write: one translation group holds one kind
            // of member, never two.
            if ($p['element_type'] !== $posts[0]['element_type']) {
                return sprintf(
                    'the plan mixes element types (%s and %s); one translation group cannot hold both',
                    $posts[0]['element_type'], $p['element_type']);
            }
            $by_language[$p['language_code']] = true;
            $ids[$p['post_id']] = true;
        }
        return $posts;
    }

    /**
     * The post's CURRENT translation group, read from WPML.
     *
     * Three outcomes, deliberately distinct: an int is the group, `null` means
     * WPML knows this element and it is in no group, and `false` means WPML
     * returned nothing usable -- which is not the same as "no group" and must
     * never be treated as one. Collapsing the last two is precisely the
     * destructive path.
     *
     * @return int|null|false
     */
    public static function current_trid(int $post_id, string $element_type) {
        // THE DEFAULT IS THE UNUSABLE ONE. `apply_filters` returns this
        // unchanged when nothing answers, so the default is what the code
        // believes about a silent site -- and `null` would make silence mean
        // "known, and in no group", which is the reading that writes.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        $details = apply_filters('wpml_element_language_details', false, [
            'element_id'   => $post_id,
            'element_type' => $element_type,
        ]);
        if ($details === null) {
            return null;
        }
        if (!is_object($details) || !isset($details->trid)) {
            return false;
        }
        $trid = $details->trid;
        if (is_bool($trid) || (!is_int($trid) && !ctype_digit((string) $trid))) {
            return false;
        }
        return (int) $trid;
    }

    /**
     * WHAT LANGUAGE THE SITE HOLDS ONE ELEMENT IN, or null if it will not say.
     *
     * Null is NOT a disagreement: a post WPML has no details for is already the
     * `group_unknown` refusal in the loop above, which fires on the same read
     * and does not need saying twice here.
     *
     * AND THE TWO CANNOT COME APART, so the null guard at the call site is
     * defensive rather than a reachable branch. Measured on WPML 5.0.1:
     *
     *   trid           bigint(20)  NOT NULL
     *   language_code  varchar(7)  NOT NULL
     *
     * A row in `icl_translations` therefore carries both, and no row carries
     * neither. There is no state where the trid reads and the language does
     * not, which is why the suite exercises this only for grouped posts: the
     * stub answers null for a null trid, faithfully, because real WPML has no
     * such row to answer from.
     *
     * Read separately from `current_trid` rather than by widening it. That
     * function is also called after the source's own write, where the trid is
     * the only thing in question, and a second return value there would be a
     * value that call site has no use for and would have to ignore correctly.
     */
    public static function current_language(int $post_id, string $element_type): ?string {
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

    /**
     * WHICH ELEMENTS OF A GROUP THIS PLAN DOES NOT NAME, or false if unreadable.
     *
     * The create path's whole question. An empty list means the group holds
     * nothing but posts already in the plan, so making a new group for them
     * detaches no relation that existed. A non-empty one names what would be
     * lost.
     *
     * `false` IS THE DEFAULT, for the same reason `current_trid` uses it: an
     * `apply_filters` nobody answers returns the default unchanged, so `[]`
     * would make a silent site mean "the group is empty" -- the reading that
     * writes. WPML keys this map by language code and gives each row as an
     * object whose `element_id` is a STRING, so the ids are cast rather than
     * compared loosely.
     *
     * THE LAST TWO ARGUMENTS ARE THE WHOLE POINT: `skip_missing` and
     * `all_statuses`. Asked with three arguments, WPML answers about PUBLISHED
     * posts only when the request is not an admin one, and a REST request is
     * not. Cadence publishes drafts -- `status: draft` is what the pipeline
     * sends and what `/content` places -- so the three-argument call returns an
     * EMPTY MAP for a group full of drafts, which reads as "nothing would be
     * detached" and writes. Observed behaviour, one group holding two drafts,
     * WPML 5.0.1 inside a REST request:
     *
     *   3 args                        -> []
     *   skip_missing false, all true  -> {"de":"10","en":"11"}
     *   skip_missing true,  all true  -> {"de":"10","en":"11"}
     *
     * The same three-argument call answers CORRECTLY under wp-cli, which is
     * not a REST request. It is also why the stub models the status filter:
     * without it, a revert to three arguments passes the whole suite and
     * silently detaches drafts on a real site.
     *
     * @param list<array{post_id: int, element_type: string}> $posts the plan
     * @return list<int>|false
     */
    public static function members_outside_plan(int $trid, string $element_type, array $posts) {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
        $rows = apply_filters('wpml_get_element_translations', false, $trid, $element_type,
                              false, true);
        if (!is_array($rows)) {
            return false;
        }
        $named = array_map(static fn (array $p): int => (int) $p['post_id'], $posts);
        $outside = [];
        foreach ($rows as $row) {
            $id = is_object($row) ? ($row->element_id ?? null)
                : (is_array($row) ? ($row['element_id'] ?? null) : null);
            // A row that will not give up an id is not an absence of members.
            if ($id === null || is_bool($id) || !ctype_digit((string) $id)) {
                return false;
            }
            if (!in_array((int) $id, $named, true)) {
                $outside[] = (int) $id;
            }
        }
        return array_values(array_unique($outside));
    }

    /**
     * The WPML version the site reports, or null when it reports none. A
     * record for the `wpml_unavailable` refusal only, never a condition.
     */
    private static function observed_wpml_version(): ?string {
        return defined('ICL_SITEPRESS_VERSION') ? (string) ICL_SITEPRESS_VERSION : null;
    }
}

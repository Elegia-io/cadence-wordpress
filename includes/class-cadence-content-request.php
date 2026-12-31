<?php
/**
 * Create a post from content the pipeline produced, exactly once.
 *
 * THE FAILURE THIS IS SHAPED AROUND IS THE DUPLICATE. An HTTP pipeline retries,
 * and a request that timed out after WordPress committed the insert but before
 * the response arrived is, to the caller, indistinguishable from one that never
 * ran. Retried, it puts the same article on the site twice -- published, and
 * visible to real visitors and to search engines. A human then has to notice
 * and delete one.
 *
 * So the caller's own identifier for the piece decides, not the request: an
 * identifier already on a post is answered with that post, and nothing is
 * created. `created` in the answer says which happened, so the caller never has
 * to infer it.
 *
 * @package cadence-connector
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class CadenceContentRequest {

    /**
     * Where the caller's identifier lives. Leading underscore: protected meta,
     * so it does not appear in the Custom Fields box for a human to edit into
     * something that no longer matches what the pipeline will send.
     */
    public const META = '_cadence_external_id';

    /**
     * WHICH KEY CREATED THIS POST. Its PUBLIC ID, never its secret: a meta row
     * travels in every database dump and every export, and the secret exists
     * only as a hash in the option table for exactly that reason.
     *
     * Written in the same `wp_insert_post` call as `META`, and for the same
     * argument: a stamp written afterwards leaves a window in which the post
     * exists carrying no identity, and a link request landing in that window
     * takes the null-identity path -- which is the compatibility path for posts
     * that predate the stamp, not a hole for posts made a moment ago.
     *
     * Leading underscore: protected meta, so it is not in the Custom Fields box
     * for a human to edit into another tenant's key id.
     */
    public const KEY_META = '_cadence_key';

    /**
     * WRITTEN ONLY BY THIS ROUTE, just after its insert: the record that the
     * connector created the post, which `/adopt` never writes.
     * `/content/delete` reaches no post without it.
     *
     * ITS VALUE IS THE POST'S OWN ID, so the record is bound to the row: a
     * duplication or import plugin that copies every meta row onto a human's
     * new draft copies an id that is not that draft's, and the delete refuses
     * it. Written after the insert, not in `meta_input`, because the id does
     * not exist before; a write that fails leaves a post the route cannot
     * delete, which is the safe side.
     */
    public const CREATED_META = '_cadence_created';

    /** The site's chosen category for new posts, a term id set on the settings screen; absent: WordPress's default. */
    public const CATEGORY_OPTION = 'cadence_connector_category';

    /**
     * The statuses this endpoint places, and no others: NONE OF THEM IS LIVE.
     *
     * The customer publishes in WordPress. The AI Act art. 50(4)
     * editorial-responsibility exemption rests on a human approving each piece
     * before it goes live, and this connector holds no record of that approval
     * (Elegia-io/cadence#2070), so `publish`, `future` and `private` are
     * refused as `status_not_allowed`. An allowlist, and also the guard it
     * always was: WordPress accepts ANY string as a post status and stores it,
     * and a typo or `auto-draft` produces a row no query and no screen shows.
     */
    public const STATUSES = ['draft', 'pending'];

    /** The code a status outside `STATUSES` is refused with. */
    public const STATUS_REFUSAL = 'status_not_allowed';

    /**
     * Every code `run` can refuse with. Published for the same reason the
     * linker's is: so the REST layer can be tested for covering all of them
     * rather than for covering the ones its own tests happened to name.
     */
    public const REFUSAL_CODES = ['bad_request', self::STATUS_REFUSAL, 'capability_mismatch',
                                 'unsupported_language', 'post_type_out_of_scope',
                                 'existing_post_type_out_of_scope', 'insert_failed',
                                 CadenceAttestation::CODE, 'publish_wrong_site', 'publish_expired',
                                 CadenceAttestation::SPENT_CODE, 'spend_failed',
                                 CadenceWpmlMode::ON, CadenceWpmlMode::UNKNOWN,
                                 CadenceLanguageDeclaration::POLYLANG_REFUSAL,
                                 'language_disagreement'];

    /**
     * @param array    $body       the JSON body, already decoded
     * @param callable $authorises `fn(string $capability): bool`, i.e. does the
     *                             presented key hold this capability. Required,
     *                             with no default: what it gates is whether
     *                             this route hands out the token a rewrite has
     *                             to name, and a default would be a licence to
     *                             skip that at the one call site that forgot it.
     * @param int|null $author     the byline the presenting key names, or null
     *                             for a key issued before a key named one.
     *                             OPTIONAL, unlike `$authorises`, and the
     *                             asymmetry is deliberate: a missing byline
     *                             leaves `post_author` untouched, which is
     *                             exactly what a pre-byline key already does,
     *                             while a missing capability probe would hand
     *                             out a revision token nobody authorised.
     * @param list<string>|null $post_types the post types this key may create
     *                          in, or null for ANY -- the key issued before the
     *                          field existed, which is live on sites this
     *                          repository does not control. REQUIRED, with no
     *                          default, for the same reason `$authorises` is:
     *                          null is the WIDE case, and a default cannot tell
     *                          a key that named no type from a call site that
     *                          forgot to ask. The docblock used to claim it
     *                          could, which is a property no code enforced.
     * @param string|null $key_id the public id of the presenting key. It is
     *                          stamped on a post this call creates, so a later
     *                          `translation.link` can ask whether the post is
     *                          this key's own -- AND it scopes the lookup that
     *                          decides whether anything is created at all, so
     *                          one tenant's `piece_id` never resolves to
     *                          another's post. Null omits the stamp, exactly as
     *                          every insert before the field did, and finds
     *                          only unstamped posts -- the narrow reading, the
     *                          same one `CadenceLinkRequest::run` gives it.
     * @return array{ok: bool, created?: bool, post_id?: int, report?: array,
     *               revision?: string, code?: string, reason?: string}
     */
    public static function run(array $body, callable $authorises, ?array $post_types,
                               ?int $author, ?string $key_id, ?string $attestation): array {
        $fields = self::validate($body);
        if (is_string($fields)) {
            return ['ok' => false, 'code' => 'bad_request', 'reason' => $fields];
        }

        // NOTHING GOES LIVE FROM HERE (see `STATUSES`). Before the attestation
        // and before the piece lookup, so no branch -- the idempotent repeat
        // included -- reads a live status as anything but this refusal.
        if (!in_array($fields['status'], self::STATUSES, true)) {
            return ['ok' => false, 'code' => self::STATUS_REFUSAL,
                    'reason' => sprintf('status must be one of %s: the connector places drafts and the customer '
                                        . 'publishes in WordPress', implode(', ', self::STATUSES))];
        }

        // THE ATTESTATION, AND IT RUNS HERE.
        //
        // AFTER `validate` AND THE STATUS CHECK, BEFORE EVERYTHING ELSE. After, because the
        // signed set has to exist before there are bytes to verify and because
        // an absent or non-string field is this connector's own `bad_request`
        // decided on its own grounds -- folding it in would answer 403
        // `attestation_unverified` over a body that is simply incomplete, and
        // send an operator to look at a signing key over a missing title.
        // `validate` also resolves the `external_id` alias, which is why the
        // material can say `piece_id` on both routes whatever the caller spelled.
        //
        // BEFORE EVERYTHING ELSE, AND THAT IS THE HARM PROPERTY. Not merely
        // before `wp_insert_post`: before `post_type_exists`, before the
        // declaration is verified against WPML, before the site is asked
        // whether this piece is already here. Each of those is a READ of the
        // client's site whose refusal discloses something about it -- which
        // types are registered, which languages are configured, which pieces
        // exist -- and an unattested request learns none of them. A verifier
        // placed after the insert is not a guard at all; one placed after the
        // reads is a guard over the write and an oracle over the site.
        //
        // IT IS ALSO BEFORE THE DECLARATION IS RECORDED. Nothing about this
        // request enters this site -- as a post, as meta, as a declaration
        // acted upon -- until the signature over its bytes has verified.
        $attested = CadenceAttestation::verify($attestation, '/content', $fields, $key_id);
        if ($attested['ok'] !== true) {
            return ['ok' => false, 'code' => $attested['code'],
                    'reason' => $attested['reason'],
                    'attestation_branch' => $attested['branch']];
        }
        // WHICH SITE, WHEN, AND ONCE: signed (or, on an exempt key, sent), so a
        // captured body neither serves on another site nor again later.
        $refused = self::admit($fields);
        if ($refused !== null) {
            return $refused;
        }

        // AUTHORISATION FIRST, AND BEFORE THE SITE IS ASKED ANYTHING.
        //
        // `content.publish` opens this route; WHICH post types it opens it for
        // is this. A key names them at issue time because there is nothing on
        // the site to derive them from -- the post does not exist yet, so it
        // carries no meta to scope by, which is how the other two capabilities
        // are scoped.
        //
        // AND IT RUNS BEFORE `post_type_exists`, DELIBERATELY. That call is a
        // read of the client's site, and its refusal says whether a type is
        // registered there. Asked first, it would answer that question for
        // every type name a caller cared to send, over a type the key may not
        // publish into anyway -- a list of the site's post types, enumerable
        // one 400 at a time from behind a key entitled to none of them. A
        // caller learns what this site registers only for the types its own
        // key already names.
        //
        // The refusal names THIS branch and no other: it says the key does not
        // reach that type, and says nothing about whether the type exists.
        if ($post_types !== null && !in_array($fields['post_type'], $post_types, true)) {
            return ['ok' => false, 'code' => 'post_type_out_of_scope', 'reason' => sprintf(
                'this key creates in %s, and the request names %s; nothing was created',
                implode(', ', $post_types), $fields['post_type'])];
        }

        // NOW the site may be asked about this type, because the key reaches
        // it. Still a `bad_request`: the credential is fine and the body names
        // something this site does not have.
        if (!post_type_exists($fields['post_type'])) {
            return ['ok' => false, 'code' => 'bad_request',
                    'reason' => sprintf('this site has no post type %s', $fields['post_type'])];
        }

        // AND IT IS A TYPE THIS PLUGIN MAY EVER PUBLISH INTO -- ASKED ONLY
        // NOW, AFTER `post_type_exists`, so an unregistered type still
        // answers `bad_request` above and never this. `CadenceKey::is_content_type`
        // has the rule, and naming a type on the key does not widen it.
        // THE SAME CODE as the scope check above: replace and link refuse the
        // identical fact one field later, and creating a piece a later
        // `/content/replace` or `/translation-group` could never reach is the
        // same failure one route earlier.
        if (!CadenceKey::is_content_type($fields['post_type'], $post_types)) {
            // ONE FIXED STRING, so nothing about the refusal varies with which
            // type triggered it.
            return ['ok' => false, 'code' => 'post_type_out_of_scope', 'reason' =>
                    'this connector creates posts only in a type the site shows publicly and that has a '
                    . 'title and an editor, whatever types the key names; nothing was created'];
        }

        // BEFORE ANYTHING IS WRITTEN. A declaration that disagrees with the
        // site is not a detail to report alongside a post that already exists:
        // the post is the thing that must not appear.
        $languages = CadenceLanguageDeclaration::verify($body['declared'] ?? null, $fields['language']);
        if ($languages['ok'] !== true) {
            return ['ok' => false, 'code' => $languages['code'], 'reason' => $languages['reason']];
        }
        // NOR IN A TYPE POLYLANG DOES NOT TRANSLATE, on a site declared
        // multilingual: the post would hold no language to read back. Asked
        // here because `verify` is not told the type.
        if ($languages['multilingual'] && CadenceLanguages::backend() === CadenceLanguages::POLYLANG
                && CadenceLanguageDeclaration::untranslated($fields['post_type'])) {
            return ['ok' => false, 'code' => 'capability_mismatch', 'reason' => sprintf(
                'Polylang does not translate the post type %s on this site, so the piece cannot be placed '
                . 'as %s; enable that type in Polylang\'s settings under "Custom post types and '
                . 'Taxonomies". Nothing was created', $fields['post_type'], $fields['language'])];
        }
        // NOR ON A POLYLANG SITE DECLARED MONOLINGUAL IN ANY LANGUAGE BUT ITS
        // DEFAULT, which is where Polylang files a post nothing moves.
        $polylang = $languages['multilingual'] ? null
            : CadenceLanguageDeclaration::polylang_refusal($fields['language']);
        if ($polylang !== null) {
            return $polylang;
        }
        // AND NOT WHILE WPML WOULD TRANSLATE THE PIECE BY ITSELF. Before the
        // repeat lookup and before any write; after the declaration, which has
        // already asked whether WPML is here.
        $mode = CadenceWpmlMode::refusal('created');
        if ($mode !== null) {
            return $mode;
        }
        $unsupported = $languages['unsupported'];
        // WHETHER THIS SITE HAS LANGUAGES AT ALL, carried down from the check
        // that has already established it rather than asked again: two answers
        // to the same question inside one request can disagree, and the one
        // that gated the refusals above is the one the writes below must obey.
        $multilingual = $languages['multilingual'];
        $element_type = 'post_' . $fields['post_type'];

        // SCOPED TO THE ASKING KEY, so this branch cannot answer with a post
        // the key may not act on -- see `find_by_external_id`.
        $mine = self::find_by_external_id($fields['piece_id'], $key_id);
        // AND ONLY IN THE ASKED LANGUAGE. A translation or a clone can carry a
        // copy of the identifier, so the first match may be another language's
        // post (cadence-wordpress#65). Failing that, a post of a type that is
        // not translated at all, which has no language to differ in.
        $existing = null;
        $held = [];
        foreach ($mine as $id) {
            if (self::placed($id, 'post_' . get_post_type($id), $fields['language'], $multilingual, false)
                    === [$fields['language']]) {
                [$existing, $held] = [$id, [$fields['language']]];
                break;
            }
        }
        foreach ($existing === null ? $mine : [] as $id) {
            if (CadenceLanguageDeclaration::untranslated((string) get_post_type($id))) {
                $existing = $id;
                break;
            }
        }
        // REFUSED, NOT CREATED: the identifier is taken, and a second post
        // under it is the duplicate this class exists to prevent.
        if ($existing === null && $mine !== []) {
            return ['ok' => false, 'code' => 'language_disagreement', 'reason' => sprintf(
                'the piece %s is already on this site, but not on a post the site holds as %s; '
                . 'nothing was created or changed', $fields['piece_id'], $fields['language'])];
        }
        if ($existing !== null) {
            // AND THE FOUND POST'S TYPE IS INSIDE THE KEY'S SCOPE TOO, or the
            // scope is enforced on creation and abandoned on the repeat: a key
            // narrowed to `post` would otherwise be handed the id and the
            // revision of its own `page`, which is exactly the pair
            // `/content/replace` takes.
            //
            // A REFUSAL AND NOT A SECOND POST. The post this resolves to is one
            // this key reaches -- its own stamp, or the unstamped compatibility
            // set -- so saying so discloses nothing it could not already ask
            // for; creating instead would put the same piece on the site twice,
            // which is the failure this whole class exists to prevent.
            //
            // It names THIS branch: the piece is already placed in a type this
            // key does not publish into. It does not name the type, and it is
            // not `post_type_out_of_scope` -- that one is the REQUEST's type,
            // which was admitted above, and a caller told it would go on
            // correcting a `post_type` field that is already right.
            if ($post_types !== null && !in_array(get_post_type($existing), $post_types, true)) {
                return ['ok' => false, 'code' => 'existing_post_type_out_of_scope', 'reason' => sprintf(
                    'the piece %s is already on a post of a type this key does not create in; '
                    . 'this key creates in %s, and nothing was created or changed',
                    $fields['piece_id'], implode(', ', $post_types))];
            }
            // AND IS A TYPE THIS PLUGIN MAY ACT ON AT ALL: a key with no list
            // reaches no further on a repeat than it does when creating.
            if (!CadenceKey::is_content_type((string) get_post_type($existing), $post_types)) {
                return ['ok' => false, 'code' => 'existing_post_type_out_of_scope', 'reason' => sprintf(
                    'the piece %s is already on a post of a type this plugin does not publish into; '
                    . 'nothing was created or changed', $fields['piece_id'])];
            }
            // NEITHER A SECOND POST NOR A REWRITE OF THE FIRST. The identifier
            // means "this piece"; a body that differs under it means the caller
            // believes it is publishing something new, and the live article is
            // not this code's to overwrite on that belief.
            // NOTHING IS WRITTEN. This post already exists, and
            // `CadenceLanguageDeclaration::record` would drop every translation
            // relation the post has, on either plugin -- including ones a human
            // made by hand. `$held` is what
            // the site said above: empty for an untranslated type.
            $answer = ['ok' => true, 'created' => false, 'post_id' => $existing,
                       'report' => self::report($fields, $existing, $unsupported, $held)]
                      + self::attested($attested);
            // WITH THE REVISION THE POST ACTUALLY HOLDS, which is how a caller
            // whose body no longer matches the site finds that out -- and how
            // it gets the value a replacement has to name. Read from the post,
            // so a hand edit since publication is in the answer.
            //
            // BUT ONLY FOR A KEY THAT HOLDS `content.replace`. This route is
            // authorised on `content.publish`, a capability that says nothing
            // about whether the same key may ever rewrite a post -- a key
            // scoped to create only has no use for the proof `/content/replace`
            // demands that the caller has SEEN the text it is about to
            // overwrite, and is not handed it.
            if ($authorises('content.replace')) {
                $answer = array_merge($answer, CadenceRevision::answer($existing));
            }
            return $answer;
        }

        $postarr = [
            'post_type'    => $fields['post_type'],
            'post_status'  => $fields['status'],
            'post_title'   => $fields['title'],
            'post_content' => $fields['content'],
            // IN THE SAME CALL THAT CREATES THE POST. Writing the identifier
            // afterwards leaves a window in which the post exists without it,
            // and a retry landing in that window is exactly the duplicate this
            // class exists to prevent.
            'meta_input'   => [self::META => $fields['piece_id']],
        ];
        // THE CREATING KEY'S IDENTITY, in the same call and for the same
        // reason as the identifier beside it. Null for a caller this route
        // cannot name -- which is what every insert wrote before the stamp
        // existed, and what `CadenceKey::created_by` reads as the documented
        // null-identity path rather than as a key that does not match.
        if ($key_id !== null && trim($key_id) !== '') {
            $postarr['meta_input'][self::KEY_META] = $key_id;
        }
        // THE ONLY THING THE AUTHOR ID DOES IS FILL THIS FIELD.
        //
        // Left out, `post_author` takes 0 -- no user -- and a theme printing a
        // byline prints an empty one or fatals on `get_userdata(0)`, while the
        // posts list sorts and filters by author and these rows sit outside
        // every filter. So the key names a user the client chose.
        //
        // It is NOT an identity. The request is still authenticated by a key
        // that confers none: nothing here calls `wp_set_current_user`, nothing
        // asks `current_user_can` about this id, and the capability boundary is
        // still the key's own grant. A post carries this person's name; the
        // caller did not become them.
        //
        // Null is the pre-existing key, and omits the field exactly as this
        // insert did before the field existed -- see `CadenceKey::author_for`.
        //
        // This is the one place the connector creates a post, and the only
        // place an author is set. `/content/replace` does call
        // `wp_update_post`, but it overwrites the title and the content and
        // nothing else -- a rewrite never moves a post to another author --
        // and an identifier already on a post is answered here with that post,
        // never a rewrite of it.
        if ($author !== null) {
            $postarr['post_author'] = $author;
        }

        // SLASHED, because core unslashes every field it is handed,
        // `meta_input` included: text passed as it is loses each backslash.
        $id = wp_insert_post(wp_slash($postarr), true);

        // WP_Error, or 0, and neither is an exception. Read as an id, `0` is
        // falsy -- which is also what "no post" looks like everywhere else, so
        // an unchecked failure propagates as a plausible absence.
        if (is_wp_error($id)) {
            return ['ok' => false, 'code' => 'insert_failed',
                    'reason' => 'WordPress refused the insert: ' . $id->get_error_message()];
        }
        if (!is_int($id) || $id < 1) {
            return ['ok' => false, 'code' => 'insert_failed',
                    'reason' => 'WordPress returned no post id and no error'];
        }
        add_post_meta($id, self::CREATED_META, (string) $id, true);

        // The revision is read back rather than computed from the body: what
        // WordPress stores is what it was given after `wp_kses` and the save
        // filters have had it, and a revision of the request would disagree
        // with the post from the moment it was made.
        //
        // UNGATED, DELIBERATELY, unlike the branch above. This post did not
        // exist a moment ago and its text is the text this caller just sent,
        // so there is nothing here to disclose -- and gating it would leave a
        // pipeline unable to replace what it published without a capability
        // it does not need in order to publish.
        $placed = self::placed($id, $element_type, $fields['language'], $multilingual, true);
        // After the language is recorded: the category follows the post's.
        self::file_in_chosen_category($id, $fields['post_type'], $element_type);

        return array_merge(self::attested($attested), ['ok' => true, 'created' => true, 'post_id' => $id,
                             'report' => self::report($fields, $id, $unsupported, $placed)],
                           CadenceRevision::answer($id));
    }

    /**
     * Put a post this call created into the chosen category: under WPML or
     * Polylang, into its translation in the language the site holds the post as.
     * No choice, a deleted category or no translation leaves the post as
     * WordPress filed it. No term is created.
     */
    private static function file_in_chosen_category(int $post_id, string $post_type, string $element_type): void {
        $category = (int) get_option(self::CATEGORY_OPTION);
        if ($category < 1 || !is_object_in_taxonomy($post_type, 'category')
                || !term_exists($category, 'category')) {
            return;
        }
        $backend = CadenceLanguages::backend();
        if ($backend !== null) {
            $language = CadenceLanguages::language_of($post_id, $element_type);
            if ($language === null) {
                return;
            }
            $category = $backend === CadenceLanguages::POLYLANG
                ? (int) pll_get_term($category, $language)
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook, which cannot carry this plugin's prefix.
                : (int) apply_filters('wpml_object_id', $category, 'category', false, $language);
        }
        if ($category > 0) {
            wp_set_object_terms($post_id, [$category], 'category');
        }
    }

    /**
     * WHAT THIS CALL ACTUALLY DID, in the six fields the caller's verifier
     * reads. `{ok, created, post_id}` answers "did a row appear"; these answer
     * "is the thing I asked for now true", and the two differ in exactly the
     * cases worth auditing.
     *
     * `post_id` is the INTEGER WordPress gave it, not a string of it. The
     * caller's verifier checks the type before it checks anything else, so a
     * stringified id fails earlier and less legibly than a wrong one -- and
     * this is the one field in the reply that WordPress, not Cadence, names.
     *
     * `linked` is empty here and always will be: this route places a piece,
     * and associating translations is `/translation-group`'s write. Reporting
     * a link this route did not make is the `200 {"written": 2}` on a site
     * with no WPML, one boundary further out.
     *
     * `placed` IS PASSED IN, NOT DERIVED HERE. It used to be
     * `[$fields['language']]`, the request's own language handed back, which is
     * that same unearned report one field over: it agreed with the caller by
     * construction and could not disagree with the site. It now comes
     * from `placed()`, which asks the translation plugin.
     *
     * @param array{piece_id: string, language: string} $fields
     * @param list<string> $unsupported
     * @param list<string> $placed The language the SITE holds, or empty.
     */
    private static function report(array $fields, int $post_id, array $unsupported,
                                   array $placed): array {
        // A LANGUAGE THAT WAS ASKED FOR AND IS NOT HELD gets a row of its own,
        // distinct from an inactive one: the site has this language, the piece
        // simply is not in it. Without this an empty `placed` would carry no
        // reason anywhere in the reply.
        $not_recorded = [];
        if (!in_array($fields['language'], $placed, true)) {
            $reason = sprintf(
                'this piece was created but the site does not hold it as %s, so it is not readable '
                . 'as that language on this site', $fields['language']);
            $type = (string) get_post_type($post_id);
            // The advice is Polylang's; WPML's own types are not it.
            if (CadenceLanguages::backend() === CadenceLanguages::POLYLANG
                    && CadenceLanguageDeclaration::untranslated($type)) {
                $reason .= sprintf('; Polylang does not translate the post type %s, so enable it in '
                    . 'Polylang\'s settings and set this post\'s language', $type);
            }
            $not_recorded = [[$fields['language'], $reason]];
        }
        return [
            'piece_id' => $fields['piece_id'],
            'post_id'  => $post_id,
            'placed'   => $placed,
            'linked'   => [],
            // Per language, with the reason attached, so an operator reading
            // one row does not have to hold the request beside it. Disjoint
            // from `placed` by construction: a language that could not be
            // served never reached the insert.
            'refused'  => array_merge(
                array_map(static fn (string $code): array => [$code, sprintf(
                    'the language %s is not active on this site, so nothing was placed in it', $code
                )], $unsupported),
                $not_recorded
            ),
            'observed_unsupported' => $unsupported,
        ];
    }

    /**
     * WHICH LANGUAGES THIS PIECE IS ACTUALLY IN, asked of the site.
     *
     * A monolingual site without Polylang has nothing to ask; the declaration
     * check has already refused any language but the site locale's, so the
     * request's language is the site's answer there. It is NOT a fallback for a multilingual site
     * that fails to answer: that is the case this whole change exists to stop
     * reporting as a success. A site declared monolingual is only ever read,
     * Polylang or not.
     *
     * @param bool $multilingual what the request declares; `backend()` says
     *        which plugin answers.
     * @param bool $record true on the create path, which writes the language;
     *        false on the repeat, which must only read -- see the call sites.
     * @return list<string>
     */
    private static function placed(int $post_id, string $element_type, string $language,
                                   bool $multilingual, bool $record): array {
        if (!$multilingual) {
            return CadenceLanguages::backend() === null
                || CadenceLanguages::language_of($post_id, $element_type) === $language ? [$language] : [];
        }
        $held = $record
            ? CadenceLanguageDeclaration::record($post_id, $element_type, $language)
            : CadenceLanguages::language_of($post_id, $element_type);
        return $held === null ? [] : [$held];
    }

    /**
     * The body's own shape, checked without coercion.
     *
     * @return array{piece_id: string, language: string, post_type: string, status: string, title: string, content: string}|string
     */
    /**
     * WHAT THE REPLY SAYS ABOUT THE ATTESTATION, and it is two states on the
     * wire rather than three.
     *
     * `verified` carries the kid THAT VERIFIED IT -- not the first kid on the
     * record, which during a rotation's overlap window is as likely to be the
     * retiring one. The reply naming the live key is the only way an operator
     * can see a rotation has taken effect before they remove the other half.
     *
     * `exempt` carries no kid, because no key was used. The third state is not
     * this side's to send: a reply with no `attestation` field at all is an
     * un-upgraded connector, which the caller records as null and must never
     * fold into `exempt` -- "it did not say" and "it said nobody checked" are
     * different facts about a client's site, and only one of them is a
     * decision somebody made.
     *
     * @param array $attested The return of `CadenceAttestation::verify`.
     * @return array{attestation: string, attestation_kid?: string}
     */
    private static function attested(array $attested): array {
        $out = ['attestation' => $attested['attestation']];
        if (isset($attested['kid'])) {
            $out['attestation_kid'] = $attested['kid'];
        }
        return $out;
    }

    /** The site, window and spend checks, in that order; null when all three pass. */
    private static function admit(array $fields): ?array {
        if ($fields['site'] !== CadenceAttestation::site()) {
            return ['ok' => false, 'code' => 'publish_wrong_site',
                    'reason' => 'the request was signed for another site; nothing was written'];
        }
        $at = CadenceAdoptRequest::issued_at($fields['issued_at']);
        $now = time();
        if ($at === null || abs($now - $at) > CadenceAdoptRequest::WINDOW) {
            return ['ok' => false, 'code' => 'publish_expired', 'reason' => sprintf(
                'issued_at is not a UTC ISO-8601 time within %d seconds of this site\'s clock; nothing was written',
                CadenceAdoptRequest::WINDOW)];
        }
        return CadenceAttestation::spend('/content', $fields, $now);
    }

    private static function validate(array $body) {
        // `external_id` is what 0.1.0 called it. Accepted, because a released
        // connector is installed on sites this repository does not control and
        // a rename is not worth a publish that stops working mid-upgrade; the
        // answer says `piece_id` either way.
        if (!isset($body['piece_id']) && isset($body['external_id'])) {
            $body['piece_id'] = $body['external_id'];
        }
        foreach (['piece_id', 'language', 'post_type', 'status', 'title', 'content', 'site', 'issued_at'] as $key) {
            if (!isset($body[$key]) || !is_string($body[$key])) {
                return sprintf('%s must be present and a string', $key);
            }
        }
        if (trim($body['piece_id']) === '') {
            return 'piece_id must not be blank; it is what makes a retry safe';
        }
        // WHETHER THE SITE HAS THIS POST TYPE IS NOT ASKED HERE. It is a read
        // of the client's site and it happens in `run`, after the key's own
        // publish scope has admitted the type -- see the note there. This
        // method reads the BODY and nothing else, which is what makes its
        // refusals safe to give a caller whose entitlement is not yet settled.
        return [
            'piece_id'    => $body['piece_id'],
            'language'    => $body['language'],
            'post_type'   => $body['post_type'],
            'status'      => $body['status'],
            'title'       => $body['title'],
            'content'     => $body['content'],
            'site'        => $body['site'],
            'issued_at'   => $body['issued_at'],
        ];
    }

    /**
     * EVERY POST THIS KEY ALREADY HAS UNDER THIS IDENTIFIER, in any language;
     * the caller picks by language.
     *
     * SCOPED TO THE ASKING KEY, AND THAT IS THE FIX RATHER THAN A REFUSAL
     * BOLTED ON AFTERWARDS. `piece_id` is the CALLER's name for its own piece:
     * two tenants on one WordPress may legitimately choose the same string, and
     * when they do they mean two different pieces. An unscoped lookup answered
     * whichever post carried the string -- any type, any creating key -- so a
     * key that guessed a `piece_id` was handed another tenant's post id and,
     * if it also held `content.replace`, the revision that rewrites it.
     *
     * A REFUSAL ON THAT BRANCH WOULD HAVE BEEN WORSE ON BOTH COUNTS: it
     * confirms the identifier is taken, which is the disclosure itself in
     * smaller print, and it refuses a publish the caller is entitled to. Not
     * finding another tenant's post is simply correct -- B's piece does not
     * exist yet, so B creates it, and each tenant's identifier space is its
     * own.
     *
     * THE NULL-IDENTITY PATH STILL APPLIES, through `created_by`. Every post
     * Cadence made before the stamp existed carries none, and a lookup that
     * skipped those would stop finding every client's existing posts and
     * duplicate them on the next publish -- a worse outcome than the
     * disclosure this closes. That set never grows.
     *
     * EVERY CANDIDATE IS ASKED, not just the first row. `posts_per_page => 1`
     * would hand back whichever post the database happened to order first and
     * then refuse it here, leaving this key unable to find its OWN post behind
     * another tenant's row -- which is the duplicate again, arrived at by a
     * different route.
     *
     * @return list<int>
     */
    private static function find_by_external_id(string $piece_id, ?string $key_id): array {
        $found = get_posts([
            // EVERY POST TYPE THIS SITE REGISTERS, named explicitly rather
            // than `'any'`. `'any'` is a WP_Query SPECIAL CASE that excludes
            // whatever type is registered `exclude_from_search` -- exactly
            // the private custom type a client's own plugin might put this
            // piece in -- so it would leave the one place most worth finding
            // unsearched.
            //
            // EXCEPT `revision`, WHICH THIS SITE ALSO REGISTERS. A plugin
            // that copies post meta onto revisions -- ACF does this with its
            // own fields, and core does for meta registered
            // `revisions_enabled` -- can leave a revision carrying this same
            // identifier, and this lookup answering with a revision id would
            // hand a later replace something that is not a post.
            'post_type'      => array_values(array_diff(get_post_types(), ['revision'])),
            // EVERY STATUS THIS SITE REGISTERS, named explicitly, for the
            // same reason: `'any'` excludes `trash` and `auto-draft`. A piece
            // whose post was moved to the trash still HAS this identifier,
            // and answering "not found" would publish it a second time --
            // resurrecting content somebody deleted.
            'post_status'    => array_keys(get_post_stati()),
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the lookup by this plugin's own piece id; there is no other index to it.
            'meta_key'       => self::META,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the lookup by this plugin's own piece id; there is no other index to it.
            'meta_value'     => $piece_id,
            'fields'         => 'ids',
            'posts_per_page' => -1,
            'no_found_rows'  => true,
        ]);
        return array_values(array_filter(
            array_map('intval', $found),
            static fn (int $id): bool => CadenceKey::created_by($id, $key_id)
        ));
    }
}

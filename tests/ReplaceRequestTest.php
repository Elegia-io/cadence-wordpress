<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Replacing the text of a post this connector published.
 *
 * THE FAILURE THIS IS SHAPED AROUND IS THE OVERWRITE. Somebody opened the
 * article in wp-admin and fixed a sentence; the caller, holding a copy it
 * read before that, sends a rewrite. Applied, the hand edit is gone and
 * nothing anywhere reports it -- the caller is told it succeeded, because it
 * did. That is the same class of failure as a wrong translation link: it
 * destroys work somebody did by hand.
 *
 * So a replacement names the text it believes it is replacing, and this code
 * re-derives that text from the site before it writes. The two disagreeing is
 * a refusal, never a merge and never a write.
 *
 * The revision is DERIVED, never stored. A marker this plugin wrote and only
 * this plugin updates says nothing about the edit that matters, which is the
 * one made by a human who never touched it.
 */
final class ReplaceRequestTest extends TestCase {

    /** The helper's "sign this body with the suite's key" sentinel, distinct from any header. */
    private const SIGN = "\0sign";

    protected function setUp(): void {
        WpStub::reset();
    }

    /** Publish a piece the way the caller does, and hand back what it was told. */
    private function publish(array $over = [], ?string $key_id = CadenceAttest::KEY_ID,
                             ?array $post_types = null): array {
        $body = array_merge([
            'piece_id' => 'piece-1',
            'language'    => 'en',
            // The stub site has the WPML hooks and serves `en` (see
            // ContentRequestTest); a monolingual declaration here would be
            // the disagreement CadenceLanguageDeclaration exists to refuse,
            // which is not what this file is about.
            'declared'    => ['multilingual' => true, 'languages' => ['en']],
            'post_type'   => 'post',
            // PLACED AS A DRAFT, the only way `/content` places anything, and
            // then published by the customer in WordPress -- so what this
            // file rewrites is a live post, as it is on a client's site.
            'status'      => 'draft',
            'title'       => 'The original',
            'content'     => '<p>Original body.</p>',
            'site' => CadenceAttestation::site(), 'issued_at' => CadenceAttest::issued_at(),
        ], $over);
        $r = CadenceContentRequest::run($body,
            // A KEY HOLDING `content.replace`, throughout this file. What is
            // under test here is the rewrite itself -- the disclosure gate
            // that withholds the revision from a key that could never act on
            // it is `content.replace`'s own concern, covered where that gate
            // lives (ContentRequestTest).
            static fn (string $capability): bool => true,
            // Any post type unless a test says otherwise: most of this file
            // is about replacing, not about the publish scope, and `run`
            // demands the argument either way.
            $post_types,
            // No byline.
            null,
            // AND THE STAMP, or none. Written by `/content` in the same call
            // as the identifier, so a test that wants a post belonging to a
            // named key gets one the way the caller makes it rather than by
            // writing the meta row by hand.
            $key_id,
            CadenceAttest::header('/content', CadenceAttest::fields('/content', $body), $key_id));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        // The publish's spend is setup: the query log is the rewrite's own.
        $GLOBALS['wpdb']->log = [];
        if (!isset($over['status'])) {
            WpStub::$posts[$r['post_id']]['post_status'] = 'publish';
        }
        return $r;
    }

    /**
     * `run` as this file's tests mean it: any post type, and no key id.
     *
     * BOTH ARGUMENTS ARE REQUIRED ON `run` ITSELF -- null is the wide case for
     * the first and the narrow one for the second, and a call site that forgot
     * either would be silently wrong in opposite directions. They are defaulted
     * HERE because these tests are about the rewrite, and a key id is only
     * meaningful against a post that carries a stamp, which `publish` does not
     * write. The tests that are about the scope pass both explicitly.
     */
    private function replace(array $body, ?array $post_types = null,
                             ?string $key_id = CadenceAttest::KEY_ID,
                             $attestation = self::SIGN): array {
        return CadenceReplaceRequest::run($body, $post_types, $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::header('/content/replace',
                    CadenceAttest::fields('/content/replace', $body), $key_id)
                : $attestation);
    }

    /** The statements `$wpdb` was given, in order. */
    private function statements(): array {
        return $GLOBALS['wpdb']->log;
    }

    /**
     * A replacement for that piece, naming the revision publishing answered
     * with, and carrying the signed confirmation EVERY rewrite needs: a post
     * this connector delivered is a live page as much as an adopted one is.
     */
    private function body(array $published, array $over = []): array {
        return array_merge($this->bare($published), self::confirmation(), $over);
    }

    /** The same replacement with no confirmation at all. */
    private function bare(array $published, array $over = []): array {
        return array_merge([
            'piece_id' => 'piece-1',
            'post_id'     => $published['post_id'],
            'revision'    => $published['revision'] ?? '',
            'title'       => 'The rewrite',
            'content'     => '<p>Rewritten body.</p>',
        ], $over);
    }

    /**
     * A CALLER HAS TO BE ABLE TO NAME A REVISION AT ALL. Publishing answers
     * with the one the site now holds; without that there is no way to make a
     * first replacement, and the endpoint below is unreachable in practice
     * however well it is tested here.
     */
    #[Group('wpml')]
    public function test_publishing_answers_with_the_revision_the_site_now_holds(): void {
        $r = $this->publish();
        $this->assertIsString($r['revision'] ?? null);
        $this->assertSame(CadenceRevision::of('The original', '<p>Original body.</p>'),
                          $r['revision']);
    }

    /**
     * AND THE REVISION TRACKS THE SITE, NOT THE REQUEST. A repeat under an
     * identifier already used is still answered with the post that exists --
     * and the revision it comes back with is that post's, so a caller whose
     * body no longer matches the site can see it in the answer.
     */
    #[Group('wpml')]
    public function test_a_repeat_answers_with_the_revision_the_post_actually_has(): void {
        $first = $this->publish();
        WpStub::$posts[$first['post_id']]['post_content'] = '<p>A human rewrote this.</p>';

        $again = $this->publish();
        $this->assertFalse($again['created']);
        $this->assertSame(CadenceRevision::of('The original', '<p>A human rewrote this.</p>'),
            $again['revision'], 'the revision was computed from the request, not from the site');
        $this->assertNotSame($first['revision'], $again['revision']);
    }

    /**
     * THE REVISION IS NOT WRITTEN ANYWHERE. A stored one is updated by this
     * plugin and by nothing else, so it agrees with the site exactly until a
     * human edits the post -- the single moment it needed to disagree.
     */
    #[Group('wpml')]
    public function test_the_revision_is_not_recorded_on_the_post(): void {
        $published = $this->publish();
        $this->assertSame([CadenceContentRequest::META, CadenceContentRequest::KEY_META,
                           CadenceContentRequest::CREATED_META],
            array_keys(WpStub::$meta[$published['post_id']]),
            'a stored revision cannot notice the hand edit it exists to notice');
    }

    #[Group('wpml')]
    public function test_a_replacement_naming_the_current_revision_rewrites_the_post(): void {
        $published = $this->publish();
        $r = $this->replace($this->body($published));

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertFalse($r['created'], 'a replacement reported creating something');
        $this->assertSame($published['post_id'], $r['post_id']);
        $this->assertCount(1, WpStub::$updated);
        $this->assertSame($published['post_id'], WpStub::$updated[0]['ID']);
        $this->assertSame('The rewrite', WpStub::$updated[0]['post_title']);
        $this->assertSame('<p>Rewritten body.</p>', WpStub::$updated[0]['post_content']);
        $this->assertCount(1, WpStub::$inserted, 'a replacement created a second post');
        // And the answer carries the new revision, so the caller can make its
        // next replacement without reading the site through some other door.
        $this->assertSame(CadenceRevision::of('The rewrite', '<p>Rewritten body.</p>'),
                          $r['revision']);
        $this->assertNotSame($published['revision'], $r['revision']);
    }

    /**
     * THE ONE THIS ENDPOINT EXISTS FOR. A human edited the post after the
     * caller read it, and the caller asks to replace anyway. The hand edit
     * stays, and the refusal names both revisions so the caller can see which
     * of the two it was wrong about.
     */
    /**
     * ONE ANSWER FOR EVERY POST THIS KEY DOES NOT REACH. A missing id,
     * another key's post, a human's post and this key's piece in a type out
     * of its scope each refuse with the same code and the same sentence, and
     * the sentence names no id. The twin is `a_post_a_human_edited_since...`:
     * this key's own piece at a wrong revision keeps its own code.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('unreached')]
    public function test_a_post_this_key_does_not_reach_answers_one_refusal(string $case): void {
        $published = $this->publish();
        $id = $published['post_id'];
        $post_types = null;
        if ($case === 'missing id') {
            $id = 4242;
        } elseif ($case === 'another key') {
            WpStub::$meta[$id][CadenceContentRequest::KEY_META] = 'ca11ab1e0000key2';
        } elseif ($case === 'a human') {
            WpStub::$meta[$id] = [];
        } else {
            // THE TWIN of the hint below: another key's post, in a type this
            // key does not reach, still answers the one refusal.
            WpStub::$meta[$id][CadenceContentRequest::KEY_META] = 'ca11ab1e0000key2';
            $post_types = ['page'];
        }
        $r = $this->replace($this->body($published, ['post_id' => $id]), $post_types);
        $this->assertSame(['ok' => false, 'code' => 'post_out_of_scope',
                           'reason' => CadenceReplaceRequest::OUT_OF_SCOPE_REASON], $r, $case);
        $this->assertStringNotContainsString((string) $id, $r['reason'], $case);
        $this->assertSame([], WpStub::$updated, $case);
    }

    public static function unreached(): array {
        return ['missing id' => ['missing id'], 'another key' => ['another key'],
                'a human' => ['a human'],
                'another key, type out of scope' => ['another key, type out of scope']];
    }

    /** THE HINT, only over this key's own piece: re-issue the key wider. */
    #[Group('wpml')]
    public function test_this_keys_own_piece_in_an_out_of_scope_type_answers_the_hint(): void {
        $published = $this->publish();
        $r = $this->replace($this->body($published), ['page']);
        $this->assertSame('existing_post_type_out_of_scope', $r['code'] ?? null);
        $this->assertSame([], WpStub::$updated);
    }

    #[Group('wpml')]
    public function test_a_post_a_human_edited_since_is_not_overwritten(): void {
        $published = $this->publish();
        $edited = '<p>Original body, corrected by hand.</p>';
        WpStub::$posts[$published['post_id']]['post_content'] = $edited;

        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok'], 'a hand edit was overwritten');
        $this->assertSame('revision_mismatch', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame($edited, WpStub::$posts[$published['post_id']]['post_content']);
        $this->assertStringContainsString($published['revision'], $r['reason']);
        $this->assertStringContainsString(
            CadenceRevision::of('The original', $edited), $r['reason']);
    }

    /**
     * THE TWIN: the same request against a post nobody touched is written.
     * Without it the refusal above holds for a `run` that refuses everything.
     */
    #[Group('wpml')]
    public function test_the_same_replacement_against_an_untouched_post_is_written(): void {
        $published = $this->publish();
        $r = $this->replace($this->body($published));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertCount(1, WpStub::$updated);
    }

    /**
     * A REPLACEMENT IS NOT A RETRY, AND SAYS SO. Sent twice -- because the
     * first answer was lost to a timeout, which is the case /content exists to
     * survive -- the second is refused rather than applied again. The refusal
     * names the revision the site holds, which is the one the first attempt
     * answered with: a caller comparing them can tell that its write landed.
     */
    #[Group('wpml')]
    public function test_replaying_a_replacement_that_already_landed_is_refused(): void {
        $published = $this->publish();
        $first = $this->replace($this->body($published));
        $this->assertTrue($first['ok'], $first['reason'] ?? '');

        // A FRESH CONFIRMATION, so what refuses is the revision and not the
        // spent record of the first one.
        $replay = $this->replace($this->body($published, self::confirmation([
            'issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 1)])));
        $this->assertFalse($replay['ok']);
        $this->assertSame('revision_mismatch', $replay['code']);
        $this->assertCount(1, WpStub::$updated, 'the replay rewrote the post a second time');
        $this->assertStringContainsString($first['revision'], $replay['reason']);
    }

    /**
     * A POST THIS SITE DOES NOT HAVE IS NOT A POST TO WRITE. Nothing is
     * created in its place: this endpoint replaces, and a caller that wanted
     * something to exist has an endpoint for that.
     */
    #[Group('wpml')]
    public function test_a_replacement_for_a_post_this_site_does_not_have_is_refused(): void {
        $published = $this->publish();
        $r = $this->replace($this->body($published, ['post_id' => 4242]));

        $this->assertFalse($r['ok']);
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertCount(1, WpStub::$inserted, 'a replacement created the post it could not find');
    }

    /**
     * THE POST AND THE PIECE HAVE TO BE THE SAME THING. The caller holds a map
     * from its own identifier to a WordPress post id; that map is on another
     * machine and can be stale -- a restore from backup, a migration, a post
     * deleted and re-created -- and post 41 is then somebody else's article.
     *
     * The two posts here carry the SAME words, so the revision agrees and only
     * the identifier disagrees: a version that dropped this check would write.
     */
    #[Group('wpml')]
    public function test_a_replacement_naming_a_post_that_is_a_different_piece_is_refused(): void {
        $one = $this->publish();
        $two = $this->publish(['piece_id' => 'piece-2']);
        $this->assertSame($one['revision'], $two['revision'], 'the two pieces must be indistinguishable by revision');

        $r = $this->replace($this->body($one, ['post_id' => $two['post_id']]));

        $this->assertFalse($r['ok'], 'a replacement was written over a different piece');
        $this->assertSame('identifier_mismatch', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertStringContainsString('piece-1', $r['reason'],
            'the refusal does not say which piece was asked for');
        // AND NOT THE ONE THE SITE HOLDS. The stored identifier is protected
        // meta, which the REST API does not expose; naming it in a refusal
        // hands it to any caller holding a key with `content.replace`, who can
        // then send a replacement that passes this check for a piece it never
        // had.
        $this->assertStringNotContainsString('piece-2', $r['reason'],
            'the refusal disclosed the identifier the site stores');
        // The two cases are still told apart: this post IS one of ours.
        $this->assertStringContainsString('a different piece', $r['reason']);
    }

    /**
     * AND A POST THIS CONNECTOR NEVER PUBLISHED IS NOT ITS TO REWRITE. Same
     * clause, from the side where the site has no identifier at all -- a page
     * a human wrote, named by a caller whose map points at the wrong site.
     */
    public function test_a_replacement_for_a_post_this_connector_never_published_is_refused(): void {
        WpStub::add_post(7, 'post');
        $r = $this->replace([
            'piece_id' => 'piece-1',
            'post_id'     => 7,
            // The revision the site does hold for it, so nothing but the
            // identifier is in disagreement.
            'revision'    => CadenceRevision::of('', ''),
            'title'       => 'The rewrite',
            'content'     => '<p>Rewritten body.</p>',
        ]);

        $this->assertFalse($r['ok'], 'a post this connector never made was rewritten');
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame(CadenceReplaceRequest::OUT_OF_SCOPE_REASON, $r['reason']);
    }

    /**
     * WHETHER THE PIECE IS IN FRONT OF THE PUBLIC IS NOT A REPLACEMENT'S
     * DECISION. A rewrite that also published a draft, or republished
     * something a human had taken down, is the same destruction one field
     * across -- and it would be reported as a successful rewrite.
     */
    #[Group('wpml')]
    public function test_a_replacement_does_not_change_whether_the_post_is_published(): void {
        $published = $this->publish(['status' => 'draft']);
        $r = $this->replace($this->body($published));

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertArrayNotHasKey('post_status', WpStub::$updated[0],
            'a replacement decided the post status');
        $this->assertSame('draft', WpStub::$posts[$published['post_id']]['post_status']);
    }

    /** And the piece keeps the identifier it is known by. */
    #[Group('wpml')]
    public function test_the_piece_keeps_its_identifier(): void {
        $published = $this->publish();
        $this->replace($this->body($published));
        $this->assertSame('piece-1',
            WpStub::$meta[$published['post_id']][CadenceContentRequest::META] ?? null);
    }

    /**
     * `external_id` IS WHAT 0.1.0 CALLED IT on `/content`, and this route was
     * written asking for it before it was settled that the wire
     * carries ONE spelling. It asks for `piece_id` now, and accepts the old name
     * for the same reason `/content` does -- but the alias is tested rather than
     * assumed, because an alias nothing exercises is a line of code claiming a
     * compatibility nobody has seen work.
     */
    #[Group('wpml')]
    public function test_the_released_field_name_still_says_which_piece(): void {
        $published = $this->publish();
        $body = $this->body($published);
        $body['external_id'] = $body['piece_id'];
        unset($body['piece_id']);

        $r = $this->replace($body);
        $this->assertTrue($r['ok'], 'the 0.1.0 spelling no longer identifies a piece');
    }

    #[Group('wpml')]
    public function test_refuses_a_body_whose_shape_it_cannot_read(): void {
        $published = $this->publish();
        foreach ([
            'no piece_id'           => ['piece_id' => null],
            'piece_id is an int'    => ['piece_id' => 7],
            'piece_id is blank'     => ['piece_id' => '   '],
            'no post_id'            => ['post_id' => null],
            'post_id is a string'   => ['post_id' => '100'],
            'post_id is a float'    => ['post_id' => 100.0],
            'post_id is a bool'     => ['post_id' => true],
            'post_id is zero'       => ['post_id' => 0],
            'post_id is negative'   => ['post_id' => -1],
            'no revision'           => ['revision' => null],
            'revision is an int'    => ['revision' => 7],
            'revision is blank'     => ['revision' => ''],
            'title is an array'     => ['title' => ['a']],
            'content is an int'     => ['content' => 3],
        ] as $why => $over) {
            $r = $this->replace($this->body($published, $over));
            $this->assertFalse($r['ok'], $why);
            $this->assertSame('bad_replacement', $r['code'], $why);
            $this->assertSame([], WpStub::$updated, $why);
        }
    }

    /**
     * WORDPRESS FAILING IS NOT WORDPRESS SUCCEEDING, on this path as on the
     * insert. `wp_update_post` returns a WP_Error rather than throwing.
     */
    #[Group('wpml')]
    public function test_an_update_that_fails_is_reported_as_a_failure(): void {
        $published = $this->publish();
        WpStub::$update_fails = 'database is on fire';
        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok']);
        $this->assertSame('update_failed', $r['code']);
        $this->assertStringContainsString('database is on fire', $r['reason']);
        $this->assertArrayNotHasKey('revision', $r,
            'a revision was answered for a rewrite that did not happen');
    }

    /**
     * AND SO IS A ZERO WITH NO ERROR ATTACHED, which is what a filter in a
     * plugin this one does not control produces. Read as an id it is falsy,
     * and falsy is what "no post" looks like everywhere else.
     */
    #[Group('wpml')]
    public function test_a_zero_with_no_error_is_reported_as_a_failure(): void {
        $published = $this->publish();
        WpStub::$update_returns_zero = true;
        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok']);
        $this->assertSame('update_failed', $r['code']);
        $this->assertSame('The original', WpStub::$posts[$published['post_id']]['post_title'],
            'a rewrite that failed was reported as one that happened');
    }

    /**
     * EVERY REFUSAL CARRIES ITS OWN STABLE CODE, and the five causes carry five
     * different ones. The reason is prose for a human reading a log; the caller
     * is a program deciding whether to re-read this site or to stop and fix
     * itself, and it decides from the code.
     */
    #[Group('wpml')]
    public function test_each_refusal_carries_its_own_code(): void {
        $causes = [
            'bad_replacement' => fn (array $p): array => $this->body($p, ['revision' => 7]),
            'post_out_of_scope' => fn (array $p): array => $this->body($p, ['post_id' => 4242]),
            'identifier_mismatch' => fn (array $p): array => $this->body($p, ['piece_id' => 'piece-9']),
            'revision_mismatch'   => fn (array $p): array => $this->body($p, [
                'revision' => CadenceRevision::of('something', 'else')]),
            'update_failed' => function (array $p): array {
                WpStub::$update_fails = 'nope';
                return $this->body($p);
            },
            'no_row_lock' => function (array $p): array {
                $GLOBALS['wpdb']->fails_on = 'START TRANSACTION';
                return $this->body($p);
            },
        ];
        // The one that needs the call itself narrowed: a scope is a property
        // of the asking key, not of the request.
        $scoped = ['existing_post_type_out_of_scope' => [['page'], 'key-a']];

        $seen = [];
        foreach ($causes as $expected => $arrange) {
            WpStub::reset();
            $r = $this->replace($arrange($this->publish()));
            $this->assertFalse($r['ok'], $expected . ' was supposed to be refused');
            $this->assertSame([], WpStub::$updated, $expected);
            $this->assertSame($expected, $r['code'] ?? null, $expected);
            $seen[] = $r['code'];
        }
        foreach ($scoped as $expected => [$types, $asking]) {
            WpStub::reset();
            $r = $this->replace($this->body($this->publish([], 'key-a')), $types, $asking);
            $this->assertFalse($r['ok'], $expected . ' was supposed to be refused');
            $this->assertSame([], WpStub::$updated, $expected);
            $this->assertSame($expected, $r['code'] ?? null, $expected);
            $seen[] = $r['code'];
        }
        // AND THE ONE THAT IS A PROPERTY OF THE HEADER RATHER THAN OF THE BODY
        // OR THE KEY. Sent with no attestation at all, against a key that does
        // not carry the unsigned-publish exemption.
        WpStub::reset();
        $r = $this->replace($this->body($this->publish()), null, CadenceAttest::KEY_ID, null);
        $this->assertFalse($r['ok'], 'an unattested rewrite was accepted');
        $this->assertSame([], WpStub::$updated);
        $this->assertSame(CadenceAttestation::CODE, $r['code'] ?? null);
        $seen[] = $r['code'];

        // AND THE FIVE AN ADOPTED POST ADDS, each over the same published piece.
        $adopted = [
            'post_adopted'            => [[], self::SIGN],
            'confirmation_wrong_site' => [self::confirmation(['site' => 'other.test']), self::SIGN],
            'confirmation_expired'    => [self::confirmation(['issued_at' => '2020-01-01T00:00:00Z']), self::SIGN],
        ];
        foreach ($adopted as $expected => [$over, $attestation]) {
            WpStub::reset();
            $p = $this->adopted();
            $r = $this->replace($this->bare($p, $over), null, CadenceAttest::KEY_ID, $attestation);
            $this->assertSame($expected, $r['code'] ?? null, $expected);
            $this->assertSame([], WpStub::$updated, $expected);
            $seen[] = $r['code'];
        }
        WpStub::reset();
        $body = $this->body($this->adopted(), self::confirmation());
        $this->assertTrue($this->replace($body)['ok']);
        WpStub::$updated = [];
        $r = $this->replace($body);
        $this->assertSame([], WpStub::$updated);
        $seen[] = $r['code'];

        // AND A DELIVERED POST'S OWN ABSENCE, under its own code.
        WpStub::reset();
        $p = $this->publish();
        $r = $this->replace($this->bare($p));
        $this->assertSame([], WpStub::$updated);
        $seen[] = $r['code'];

        // `confirmation_unsigned` IS UNREACHABLE while this route is in
        // NO_EXEMPTION: no unsigned body gets past the attestation. The branch
        // stays, so dropping the route from that list cannot quietly admit an
        // unsigned confirmation.
        $this->assertContains('/content/replace', CadenceAttestation::NO_EXEMPTION);
        $seen[] = 'confirmation_unsigned';

        // AND THE TWO WPML'S "TRANSLATE EVERYTHING AUTOMATICALLY" ADDS: on,
        // and WPML not saying.
        foreach (['wpml_translate_everything_on' => true,
                  'wpml_translate_everything_unknown' => 'yes'] as $expected => $answer) {
            WpStub::reset();
            $p = $this->publish();
            WpStub::$wpml_translate_everything = $answer;
            $r = $this->replace($this->body($p));
            $this->assertSame($expected, $r['code'] ?? null, $expected);
            $this->assertSame([], WpStub::$updated, $expected);
            $seen[] = $r['code'];
        }

        // AND A RETRANSLATE ONTO A LIVE POST.
        WpStub::reset();
        $p = $this->publish();
        $r = $this->replace($this->body($p, ['confirmation_kind' => 'retranslate']));
        $this->assertSame('retranslate_live', $r['code'] ?? null);
        $seen[] = $r['code'];

        $this->assertCount(17, array_unique($seen));

        // AND THE PUBLISHED LIST IS THAT LIST, so the coverage test over in
        // RestRouteTest has something real to be measured against: a code added
        // here and not classified there would otherwise be a live 500.
        sort($seen);
        $codes = CadenceReplaceRequest::REFUSAL_CODES;
        sort($codes);
        $this->assertSame($seen, $codes);
    }

    public function test_the_same_bytes_are_one_revision_and_different_bytes_are_not(): void {
        $this->assertSame(CadenceRevision::of('t', 'c'), CadenceRevision::of('t', 'c'));
        $this->assertNotSame(CadenceRevision::of('t', 'c'), CadenceRevision::of('t', 'c '));
        $this->assertNotSame(CadenceRevision::of('t', 'c'), CadenceRevision::of('t ', 'c'));
    }

    /**
     * THE BOUNDARY BETWEEN TITLE AND CONTENT IS PART OF WHAT IS HASHED. Under
     * plain concatenation, title `ab` with content `c` and title `a` with
     * content `bc` are one revision -- so a replacement naming either would be
     * accepted against the other, and the check would pass while overwriting
     * a post whose title the caller has never seen.
     */
    public function test_moving_a_character_from_the_title_into_the_content_changes_the_revision(): void {
        $this->assertNotSame(CadenceRevision::of('ab', 'c'), CadenceRevision::of('a', 'bc'));
    }

    /**
     * THE WINDOW BETWEEN THE CHECK AND THE ACT.
     *
     * A check made strictly before a write is not a guard against a concurrent
     * writer: the hand edit that matters is the one that lands in between. Here
     * `get_post` answers what this process read -- WordPress's object cache,
     * which the editing process invalidated in ITS process and not in this one
     * -- while the row itself already holds the correction somebody typed. The
     * revision the request names matches the stale copy exactly, so every check
     * made against that copy passes and the write goes through.
     *
     * The text has to be read where the write happens: from the row, under the
     * lock the write is then made inside.
     */
    #[Group('wpml')]
    public function test_an_edit_that_landed_after_the_cached_read_is_not_overwritten(): void {
        $published = $this->publish();
        $id = $published['post_id'];
        $edited = '<p>Original body, corrected by hand.</p>';
        // `get_post` still answers the pre-edit text; the row does not.
        WpStub::$row_override[$id] = ['post_content' => $edited];

        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok'], 'a hand edit that landed mid-request was overwritten');
        $this->assertSame('revision_mismatch', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertStringContainsString(CadenceRevision::of('The original', $edited),
            $r['reason'], 'the refusal named a revision the row does not hold');
    }

    /**
     * THE TWIN. The same arrangement with the row AGREEING with the cached
     * copy is written -- so the refusal above is about the disagreement and
     * not about the override being set at all.
     */
    #[Group('wpml')]
    public function test_a_row_that_agrees_with_the_cached_read_is_still_written(): void {
        $published = $this->publish();
        WpStub::$row_override[$published['post_id']] =
            ['post_title' => 'The original', 'post_content' => '<p>Original body.</p>'];

        $r = $this->replace($this->body($published));

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertCount(1, WpStub::$updated);
    }

    /**
     * AND THE SAME CLAUSE FROM THE TITLE'S SIDE. Both fields are what a
     * replacement overwrites, so both have to be read from the row: a version
     * reading only the content from there would pass this.
     */
    #[Group('wpml')]
    public function test_a_title_edited_after_the_cached_read_is_not_overwritten(): void {
        $published = $this->publish();
        WpStub::$row_override[$published['post_id']] = ['post_title' => 'Retitled by hand'];

        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok'], 'a hand-edited title was overwritten');
        $this->assertSame('revision_mismatch', $r['code']);
        $this->assertSame([], WpStub::$updated);
    }

    /**
     * THE SAME FAILURE ONE FIELD OVER. Title and content are what a
     * replacement checks a revision against, so an edit to either is caught
     * by `revision_mismatch` above. A status change is not part of the
     * revision at all -- publishing to draft, or back -- and nothing checks
     * it, so a replacement that matches on text alone is applied. If the
     * write then merges a cached copy of the post for the fields it did not
     * name, the status a human just changed underneath it is merged straight
     * back to what the cache still says, and a published draft becomes
     * public again under an edit that only asked to fix a sentence.
     */
    #[Group('wpml')]
    public function test_a_status_change_that_landed_after_the_cached_read_is_not_reverted(): void {
        $published = $this->publish();
        $id = $published['post_id'];
        // The cache -- what `get_post` answers -- still says `publish`; the
        // row a concurrent wp-admin save committed says `draft`.
        WpStub::$row_override[$id] = ['post_status' => 'draft'];

        $r = $this->replace($this->body($published));

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('draft', WpStub::$posts[$id]['post_status'] ?? null,
            'a status changed behind the cached read was reverted by the replacement');
    }

    /** THE TWIN, over a password set rather than a status changed. */
    #[Group('wpml')]
    public function test_a_password_set_after_the_cached_read_is_not_reverted(): void {
        $published = $this->publish();
        $id = $published['post_id'];
        WpStub::$row_override[$id] = ['post_password' => 'set-by-hand'];

        $r = $this->replace($this->body($published));

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('set-by-hand', WpStub::$posts[$id]['post_password'] ?? null,
            'a password set behind the cached read was reverted by the replacement');
    }

    /**
     * `clean_post_cache` IS ITSELF A NO-OP WHILE CACHE INVALIDATION IS
     * SUSPENDED -- WordPress sets that during an import, and a client's own
     * plugin can set it around any bulk operation it runs. A status change
     * that lands behind the cached read during exactly that window must
     * still survive, which is what the direct `wp_cache_delete` call is for.
     */
    #[Group('wpml')]
    public function test_a_status_change_survives_even_while_cache_invalidation_is_suspended(): void {
        $published = $this->publish();
        $id = $published['post_id'];
        WpStub::$row_override[$id] = ['post_status' => 'draft'];
        WpStub::$cache_invalidation_suspended = true;

        $r = $this->replace($this->body($published));

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('draft', WpStub::$posts[$id]['post_status'] ?? null,
            'a status changed behind the cached read was reverted while cache invalidation was suspended');
    }

    /**
     * THE ORDER IS THE GUARANTEE. Lock the row, read it, write it, release --
     * with nothing between the read and the write that another writer could
     * get through. A `SELECT` without `FOR UPDATE` reads the same bytes and
     * holds nothing, so the sequence is asserted, not just the values.
     */
    #[Group('wpml')]
    public function test_the_text_is_read_under_a_lock_the_write_happens_inside(): void {
        $published = $this->publish();
        $r = $this->replace($this->body($published));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');

        $log = $this->statements();
        $this->assertSame('START TRANSACTION', $log[0] ?? null);
        $this->assertStringContainsString('FOR UPDATE', $log[1] ?? '',
            'the row was read without being locked');
        $this->assertStringContainsString('FROM wp_posts', $log[1] ?? '');
        $this->assertStringContainsString('WHERE ID = ' . $published['post_id'], $log[1] ?? '');
        $this->assertSame('UPDATE (wp_update_post)', $log[2] ?? null,
            'the write did not happen between the locking read and the release');
        // The row read back under the same lock, to refuse an unsent column that moved.
        $this->assertSame('SELECT * FROM wp_posts WHERE ID = ' . $published['post_id'], $log[3] ?? null);
        $this->assertSame('COMMIT', $log[4] ?? null);
        $this->assertCount(5, $log, 'the row was touched more times than the sequence allows');
    }

    /**
     * A REFUSAL TAKEN UNDER THE LOCK RELEASES IT, and says the honest thing
     * while doing so: nothing was written, so the transaction is rolled back
     * rather than committed. A refusal that returned without either would hold
     * the row until the process ended, and every other writer would wait.
     */
    #[Group('wpml')]
    public function test_a_refusal_taken_under_the_lock_rolls_back_and_releases(): void {
        $published = $this->publish();
        WpStub::$row_override[$published['post_id']] = ['post_content' => 'edited by hand'];

        $r = $this->replace($this->body($published));

        $this->assertSame('revision_mismatch', $r['code']);
        $log = $this->statements();
        $this->assertSame('ROLLBACK', end($log), 'the lock was not released');
        $this->assertNotContains('COMMIT', $log);
    }

    /**
     * AND A REFUSAL TAKEN BEFORE THE LOCK NEVER TAKES ONE. A request naming a
     * post this site does not have, or naming a different piece, is decided
     * without holding a row anybody else may be waiting for.
     */
    #[Group('wpml')]
    public function test_a_refusal_decided_before_the_lock_opens_no_transaction(): void {
        $published = $this->publish();
        foreach ([
            'bad_replacement'     => ['revision' => 7],
            'post_out_of_scope'   => ['post_id' => 4242],
            'identifier_mismatch' => ['piece_id' => 'piece-9'],
        ] as $code => $over) {
            $GLOBALS['wpdb']->log = [];
            $r = $this->replace($this->body($published, $over));
            $this->assertSame($code, $r['code'] ?? null);
            $this->assertSame([], $this->statements(), $code . ' locked a row to refuse');
        }
    }

    /**
     * A SITE THAT CANNOT SERIALISE THIS REFUSES IT. The transaction is what
     * makes the check and the write one act; without it the endpoint is back
     * to checking one copy and writing over another, and the direction of
     * error says which way that resolves -- a refused rewrite costs the caller
     * a re-read, an applied one costs a human work they cannot get back.
     */
    #[Group('wpml')]
    public function test_a_site_that_cannot_open_a_transaction_is_refused_rather_than_written(): void {
        $published = $this->publish();
        $GLOBALS['wpdb']->fails_on = 'START TRANSACTION';

        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok'], 'a rewrite was written with no lock over it');
        $this->assertSame('no_row_lock', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertNotContains('COMMIT', $this->statements());
    }

    /**
     * A ROW THAT IS GONE BY THE TIME IT IS LOCKED is the same answer as one
     * that was never there -- and, again, not a write. `get_post` answered for
     * it a moment ago; something removed it in between, and this endpoint does
     * not create.
     */
    #[Group('wpml')]
    public function test_a_row_that_is_gone_by_the_time_it_is_locked_is_refused(): void {
        $published = $this->publish();
        WpStub::$rows_gone = [$published['post_id']];

        $r = $this->replace($this->body($published));

        $this->assertFalse($r['ok']);
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $log = $this->statements();
        $this->assertSame('ROLLBACK', end($log));
    }

    /**
     * AND A HOOK THAT THROWS MID-WRITE DOES NOT LEAVE THE ROW LOCKED. Any
     * plugin on the site can hang code on `save_post`, and code that throws
     * inside an open transaction leaves every other writer of that row waiting
     * on a request that is already over.
     */
    #[Group('wpml')]
    public function test_a_write_that_throws_releases_the_row(): void {
        $published = $this->publish();
        WpStub::$update_throws = 'a save_post hook exploded';

        try {
            $this->replace($this->body($published));
            $this->fail('the exception was swallowed');
        } catch (RuntimeException $e) {
            $this->assertSame('a save_post hook exploded', $e->getMessage());
        }
        $log = $this->statements();
        $this->assertSame('ROLLBACK', end($log), 'the lock survived the exception');
        $this->assertNotContains('COMMIT', $log);
    }

    /**
     * WHOSE POST IT IS, WHICH IS NOT WHICH POST IT IS.
     *
     * `identifier_mismatch` answers "is this the post you say it is". The
     * identifier is not a secret -- it travels in plan payloads, ledger rows
     * and operator surfaces -- so on a site holding two keys a caller that
     * learns another tenant's `piece_id` satisfies that check over an article
     * it has nothing to do with, and a replace overwrites a published title
     * and body.
     */
    #[Group('wpml')]
    public function test_a_post_another_key_published_is_not_rewritten(): void {
        $published = $this->publish([], 'key-a');
        $r = $this->replace($this->body($published), null, 'key-b');

        $this->assertFalse($r['ok'], "a second key rewrote the first key's post");
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame('The original', WpStub::$posts[$published['post_id']]['post_title']);
    }

    /**
     * AND THE REFUSAL IS DECIDED BEFORE THE ROW IS TOUCHED. A refusal over the
     * credential has no reason to make every other writer of that post wait on
     * a request that already decided to do nothing.
     */
    #[Group('wpml')]
    public function test_the_identity_refusal_opens_no_transaction(): void {
        $this->replace($this->body($this->publish([], 'key-a')), null, 'key-b');
        $this->assertSame([], $this->statements(), 'the row was held for a refusal decided off it');
    }

    /**
     * THE REFUSAL IS NOT AN ORACLE ABOUT THE TARGET, AND THAT IS THE ORDERING.
     *
     * Two posts another key published: one carrying the identifier the request
     * names, one carrying a different one. `identifier_mismatch` tells those
     * apart -- it has to, for a caller debugging a stale map -- so had it been
     * asked first, only the post that DOES carry the named identifier would
     * ever have reached the identity branch, and which refusal came back would
     * say which case it was. Asked first, identity answers both with one
     * sentence.
     *
     * The reasons are compared as whole strings rather than for a substring:
     * a check that both merely CONTAIN the same clause passes while one of
     * them appends the fact that separates them.
     */
    #[Group('wpml')]
    public function test_the_identity_refusal_cannot_tell_the_two_targets_apart(): void {
        $reasons = [];
        foreach (['piece-1' => 'names the identifier the post carries',
                  'piece-9' => 'names a different identifier'] as $named => $case) {
            WpStub::reset();
            $published = $this->publish([], 'key-a');
            $r = $this->replace($this->body($published, ['piece_id' => $named]), null, 'key-b');
            $this->assertSame('post_out_of_scope', $r['code'] ?? null, $case);
            $reasons[] = $r['reason'];
        }
        $this->assertSame($reasons[0], $reasons[1],
            'the refusal says which of the two cases the target is');
    }

    /**
     * AND IT NAMES NOTHING ABOUT THE POST BUT THE ID THE CALLER ALREADY SENT.
     *
     * Not the key id the post carries -- another tenant's identifier -- and
     * not the post's type, title, author or revision. Asserted against the
     * values this test put on the site, so a refusal that started quoting any
     * of them fails here rather than being read past.
     */
    #[Group('wpml')]
    public function test_the_identity_refusal_names_nothing_the_caller_did_not_send(): void {
        $published = $this->publish(['title' => 'A secret headline',
                                     'content' => '<p>A secret body.</p>',
                                     // A type the sentence cannot name by
                                     // accident: `post` is a word the refusal
                                     // uses for the row itself, so a check
                                     // over it could not fail.
                                     'post_type' => 'page'], 'key-a');
        $r = $this->replace($this->body($published), null, 'key-b');

        foreach (['key-a', 'A secret headline', 'A secret body', 'page',
                  $published['revision']] as $withheld) {
            $this->assertStringNotContainsString($withheld, $r['reason'], $withheld);
        }
        // And it is a sentence about THIS act: a caller matching on the code to
        // decide what did not happen is not told about linking.
        $this->assertStringContainsString('nothing was written', $r['reason']);
        $this->assertStringNotContainsString('linked', $r['reason']);
    }

    /** THE ACCEPT-PROOF: a key rewrites the piece it published itself. */
    #[Group('wpml')]
    public function test_a_key_rewrites_its_own_piece(): void {
        $published = $this->publish([], 'key-a');
        $r = $this->replace($this->body($published), null, 'key-a');

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$published['post_id']]['post_title']);
    }

    /**
     * THE COMPATIBILITY PATH, AND THE SECOND HALF OF THE ACCEPT-PROOF. Every
     * piece already on the site was created before the stamp existed
     * and carries none. Refusing those would turn a working rewrite into a 403
     * the moment the plugin updated under it, for a holder who can neither see
     * the stamp nor add it.
     */
    #[Group('wpml')]
    public function test_a_piece_that_predates_the_key_stamp_is_rewritten_by_any_key(): void {
        $published = $this->publish();
        // A POST FROM BEFORE THE STAMP EXISTED, made the way one on the
        // site actually is: published through this route and then stripped of
        // the meta the old plugin never wrote. Publishing with no key id would
        // be the shorter spelling and is no longer a thing this route does --
        // a request naming no key is refused before it inserts anything.
        unset(WpStub::$meta[$published['post_id']][CadenceContentRequest::KEY_META]);
        $this->assertArrayNotHasKey(CadenceContentRequest::KEY_META,
            WpStub::$meta[$published['post_id']], 'this post was stamped, so it proves nothing');

        $r = $this->replace($this->body($published), null, 'key-b');
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$published['post_id']]['post_title']);
    }

    /**
     * AND NO IDENTITY IS NOT A WILDCARD -- now refused one layer earlier.
     *
     * A caller this route cannot name used to reach `created_by` and be
     * refused `replace_other_key` there. It no longer gets that far: the
     * attestation is stored per connector key, so a request naming none has no
     * record holding a public key and is refused `no_public_key` BEFORE this
     * site is asked who owns the post. Which is the stronger property -- the
     * old refusal disclosed that the post existed and was somebody's, and this
     * one discloses nothing at all.
     *
     * THE OWNERSHIP REFUSAL ITSELF IS STILL PINNED, by the test above this one
     * that presents a real second key.
     */
    #[Group('wpml')]
    public function test_a_stamped_piece_is_not_rewritten_by_a_caller_with_no_identity(): void {
        $published = $this->publish([], 'key-a');
        $r = $this->replace($this->body($published), null, null);

        $this->assertFalse($r['ok'], 'an unnamed caller rewrote a stamped post');
        $this->assertSame('attestation_unverified', $r['code']);
        $this->assertStringContainsString('carries no attestation public key at all', $r['reason']);
        $this->assertSame([], WpStub::$updated);
    }

    /**
     * THE TYPE SCOPE, AND WHAT IT IS FOR HERE. `created_by` admits every post
     * that predates the stamp, and over that set two keys on one site do not
     * separate at all -- so the post types named on the key are the only
     * narrowing left there, and they narrow the stamped case too: an operator
     * who takes `page` off a live key stops that key rewriting the pages it
     * already made, rather than only stopping `/content` telling it their
     * revisions.
     */
    #[Group('wpml')]
    public function test_a_piece_in_a_type_this_key_does_not_reach_is_not_rewritten(): void {
        // The piece is a PAGE and the key does not name `page`, so the two
        // type names are different strings and the pair of assertions below
        // can each fail: the sentence has to carry one and not the other.
        //
        // AND THE SCOPE IS NOT SPELLED THE WAY THE PROSE IS. `post` on its own
        // is a word this refusal uses for the row it is about -- "is on a post
        // of a type" -- so a check for it is satisfied by the sentence with
        // the scope removed from it entirely, which is exactly the mutation
        // this test has to fail on. The scope asserted below is therefore the
        // JOINED list, separator and all: a form only `implode` produces, and
        // one carrying a second type name the sentence has no other use for.
        $published = $this->publish(['post_type' => 'page'], 'key-a');
        $r = $this->replace($this->body($published), ['post', 'cadence_brief'], 'key-a');

        $this->assertFalse($r['ok'], 'a key rewrote a piece in a type it does not reach');
        $this->assertSame('existing_post_type_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame([], $this->statements(), 'the row was held for a refusal decided off it');
        // The key's own scope is the caller's to know; the type the post is
        // actually in is the site's, and is not in the sentence.
        $this->assertStringContainsString('post, cadence_brief', $r['reason'],
            'the refusal does not state the scope this key actually has');
        $this->assertStringNotContainsString('page', $r['reason']);
    }

    /**
     * A NULL TYPE SCOPE IS "ANY REGISTERED TYPE", AND A REVISION IS ONE. A key
     * issued before the type-scope field existed names no types at all, which
     * the check above reads as reaching everything -- including a revision
     * that happens to carry this piece's stamp (a plugin copying meta onto
     * revisions can leave one carrying `_cadence_external_id` and
     * `_cadence_key`), and `nav_menu_item`, which is likewise registered but
     * not a piece of content. Neither is a post `/content` could ever have
     * placed this identifier on through the normal path, so a replace
     * reaching one is not a rewrite of the piece.
     */
    public function test_a_revision_or_a_nav_menu_item_is_refused_even_when_the_key_names_no_type(): void {
        foreach ([21 => 'revision', 22 => 'nav_menu_item'] as $id => $type) {
            WpStub::$posts[$id] = ['post_type' => $type, 'post_status' => 'publish',
                                   'post_title' => 'Not a piece', 'post_content' => '<p>Not a piece.</p>'];
            WpStub::$meta[$id][CadenceContentRequest::META] = 'piece-1';
            WpStub::$meta[$id][CadenceContentRequest::KEY_META] = 'key-a';

            $r = $this->replace([
                'piece_id' => 'piece-1', 'post_id' => $id, 'revision' => 'whatever',
                'title' => 'Taken', 'content' => '<p>Taken.</p>',
            ], null, 'key-a');

            $this->assertFalse($r['ok'], "a $type was rewritten by a key naming no type");
            $this->assertSame('post_out_of_scope', $r['code']);
        }
        $this->assertSame([], WpStub::$updated, 'nothing was written to either row');
        $this->assertSame('Not a piece', WpStub::$posts[21]['post_title']);
        $this->assertSame('Not a piece', WpStub::$posts[22]['post_title']);
    }

    /**
     * ATTACHMENT IS DIFFERENT FROM THE OTHER TWO: `is_post_type_viewable`
     * answers true for it, because an attachment has its own public page.
     * Refused anyway, on Cadence's own grounds -- this connector never
     * creates one, so a piece landing on one is not a piece it published.
     */
    public function test_an_attachment_is_refused_even_though_wordpress_calls_it_viewable(): void {
        WpStub::$post_types[] = 'attachment';
        WpStub::$posts[23] = ['post_type' => 'attachment', 'post_status' => 'publish',
                              'post_title' => 'Not a piece', 'post_content' => ''];
        WpStub::$meta[23][CadenceContentRequest::META] = 'piece-1';
        WpStub::$meta[23][CadenceContentRequest::KEY_META] = 'key-a';

        $r = $this->replace([
            'piece_id' => 'piece-1', 'post_id' => 23, 'revision' => 'whatever',
            'title' => 'Taken', 'content' => '<p>Taken.</p>',
        ], null, 'key-a');

        $this->assertFalse($r['ok'], 'an attachment was rewritten');
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
    }

    /** THE ACCEPT-PROOFS EITHER SIDE OF IT: the named type, and no type named. */
    #[Group('wpml')]
    public function test_a_piece_in_a_type_the_key_names_is_rewritten(): void {
        $published = $this->publish([], 'key-a');
        $r = $this->replace($this->body($published), ['post'], 'key-a');
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$published['post_id']]['post_title']);
    }

    #[Group('wpml')]
    public function test_a_key_that_names_no_type_rewrites_in_any_type(): void {
        $published = $this->publish([], 'key-a');
        $r = $this->replace($this->body($published), null, 'key-a');
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
    }

    /**
     * A KEY SCOPED TO A TYPE REPLACES IT WHATEVER `is_post_type_viewable`
     * SAYS. A plugin's own type registered `public => false` is not publicly
     * viewable, but an operator who named it on the key's scope has declared
     * it content -- the same fact `/content` now agrees with (see
     * `ContentRequestTest::test_a_scoped_key_publishes_into_a_registered_type_that_is_not_publicly_viewable`),
     * so a piece created in it must still be replaceable through the same key.
     */
    #[Group('wpml')]
    public function test_a_scoped_key_replaces_a_registered_type_that_is_not_publicly_viewable(): void {
        WpStub::$post_types[] = 'private_doc';
        WpStub::$non_viewable_types[] = 'private_doc';
        $published = $this->publish(['post_type' => 'private_doc'], 'key-a', ['private_doc']);

        $r = $this->replace($this->body($published), ['private_doc'], 'key-a');

        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$published['post_id']]['post_title']);
    }

    /** THE TWIN: A NULL (WIDE) SCOPE DOES NOT REACH THAT SAME TYPE. */
    #[Group('wpml')]
    public function test_an_unscoped_key_is_refused_a_registered_type_that_is_not_publicly_viewable(): void {
        WpStub::$post_types[] = 'private_doc';
        WpStub::$non_viewable_types[] = 'private_doc';
        $published = $this->publish(['post_type' => 'private_doc'], 'key-a', ['private_doc']);

        $r = $this->replace($this->body($published), null, 'key-a');

        $this->assertFalse($r['ok'], 'an unscoped key rewrote a non-viewable type');
        $this->assertSame('post_out_of_scope', $r['code']);
        // The one out-of-scope sentence, which does not echo `private_doc` back.
        $this->assertSame(CadenceReplaceRequest::OUT_OF_SCOPE_REASON, $r['reason'] ?? '');
        $this->assertSame([], WpStub::$updated);
    }

    /**
     * REVISION AND ATTACHMENT ARE REFUSED EVEN WHEN A KEY NAMES THEM
     * EXPLICITLY -- neither is a piece of content whatever an operator typed
     * into the scope field. AND THE SENTENCE IS THE ORDINARY OUT-OF-SCOPE
     * ONE, not a separate tell: a caller scoped to `revision` alone cannot
     * distinguish "this type is never content" from "this key was never
     * scoped to it" by the reason text.
     */
    public function test_a_revision_or_an_attachment_is_refused_even_when_explicitly_scoped(): void {
        WpStub::$post_types[] = 'attachment';
        foreach ([31 => 'revision', 32 => 'attachment'] as $id => $type) {
            WpStub::$posts[$id] = ['post_type' => $type, 'post_status' => 'publish',
                                   'post_title' => 'Not a piece', 'post_content' => ''];
            WpStub::$meta[$id][CadenceContentRequest::META] = 'piece-1';
            WpStub::$meta[$id][CadenceContentRequest::KEY_META] = 'key-a';

            $r = $this->replace([
                'piece_id' => 'piece-1', 'post_id' => $id, 'revision' => 'whatever',
                'title' => 'Taken', 'content' => '<p>Taken.</p>',
            ], [$type], 'key-a');

            $this->assertFalse($r['ok'], "a $type was rewritten by a key explicitly scoped to it");
            $this->assertSame(CadenceReplaceRequest::out_of_scope(), $r,
                'a scoped key got a different refusal than the ordinary out-of-scope one');
        }
        $this->assertSame([], WpStub::$updated);
    }

    /**
     * AND THE TYPE SCOPE IS ASKED LAST, WHICH IS THE WHOLE OF WHAT MAKES IT
     * SAFE -- pinned here rather than argued in a comment beside the line.
     *
     * The check answers "is this post's type one this key publishes into",
     * and that is a fact about the POST. Asked before `identifier_mismatch`
     * it answers that question for any post id a caller cares to name --
     * including every post on the site this connector never touched -- and
     * the refusal code alone then reports the type: one id answers
     * `existing_post_type_out_of_scope` and the next answers
     * `identifier_mismatch`, which is a type oracle over the whole site
     * needing no knowledge of any identifier at all. Asked last, it can only
     * ever fire over a post this key reaches AND that is the piece named.
     *
     * So: two posts this connector never published, alike in everything but
     * their type, against a key that names one of those types and a piece_id
     * the caller guessed. Both must come back with the SAME refusal, and the
     * same sentence bar the id the caller itself sent. Move the check above
     * `identifier_mismatch` and post 7 separates from post 8.
     */
    public function test_the_type_scope_cannot_be_asked_about_a_post_that_is_not_the_piece(): void {
        // BOTH POSTS ARE THIS KEY'S OWN PIECES, so both pass the scope gate,
        // and the caller names neither: it guesses an identifier. They differ
        // in type and in nothing else, so only the type check's POSITION can
        // tell them apart.
        foreach ([7 => 'page', 8 => 'post'] as $id => $type) {
            WpStub::$posts[$id] = ['post_type' => $type, 'post_status' => 'publish',
                                   'post_title' => 'Ours', 'post_content' => '<p>Ours.</p>'];
            WpStub::$meta[$id] = [CadenceContentRequest::META => 'piece-' . $id,
                                  CadenceContentRequest::KEY_META => 'key-a'];
        }

        $answers = [];
        foreach ([7, 8] as $id) {
            $answers[$id] = $this->replace([
                'piece_id' => 'a-guess', 'post_id' => $id,
                'revision' => 'whatever-the-caller-believes',
                'title' => 'Taken', 'content' => '<p>Taken.</p>',
            ] + self::confirmation(), ['post'], 'key-a');
            $this->assertFalse($answers[$id]['ok'], 'a guessed identifier rewrote post ' . $id);
        }
        $this->assertSame([], WpStub::$updated);
        $this->assertSame([], $this->statements(), 'the row was held for a refusal decided off it');

        // ONE CODE OVER BOTH, and it is the one that says nothing about type.
        $this->assertSame('identifier_mismatch', $answers[7]['code'],
            'the page answered about its type to a caller that named no piece of this key');
        $this->assertSame('identifier_mismatch', $answers[8]['code']);

        // AND ONE SENTENCE OVER BOTH. The post id is the caller's own, so it
        // is put back to a placeholder before the two are compared; anything
        // else that differs is the site telling the caller the posts differ.
        $this->assertSame(
            str_replace('post 7', 'post N', $answers[7]['reason']),
            str_replace('post 8', 'post N', $answers[8]['reason']),
            'the two posts get different sentences, which separates them by type');
        // Neither sentence names a type -- not the scope, which would be the
        // caller's own, and not the post's, which is the site's.
        $this->assertStringNotContainsString('page', $answers[7]['reason']);
        $this->assertStringNotContainsString('publish into', $answers[7]['reason']);
    }

    // ------------------------------------------------------------------
    // An adopted post: rewritten only over a signed, fresh, unspent
    // confirmation for this site.
    // ------------------------------------------------------------------

    /** Publish, then mark the post adopted the way `/adopt` records it. */
    private function adopted(): array {
        $p = $this->publish();
        WpStub::$meta[$p['post_id']][CadenceAdoptRequest::ADOPTED_META] = wp_json_encode(
            ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'key' => CadenceAttest::KEY_ID, 'kid' => CadenceAttest::KID,
             'prior_status' => 'publish', 'prior_trid' => null]);
        return $p;
    }

    /** The three confirmation fields, for this site and this instant. */
    private static function confirmation(array $over = []): array {
        return array_merge(['overwrite_adopted' => true, 'site' => 'example.test',
                            'issued_at' => gmdate('Y-m-d\TH:i:s\Z')], $over);
    }

    /** Every read of the site, leaving out the key store the attestation must read. */
    private static function site_reads(): array {
        $reads = WpStub::$reads;
        unset($reads['get_option:' . CadenceKey::OPTION]);
        return $reads;
    }

    /** Refused with this code, at this status, with nothing written. */
    private function assert_refused_unwritten(string $code, int $status, array $r, int $post_id): void {
        $this->assertFalse($r['ok'], $code . ' was not refused');
        $this->assertSame($code, $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame($status, CadenceRestRoute::respond($r)['status']);
        $this->assertSame([], WpStub::$updated, $code . ': the text was written');
        $this->assertSame('The original', WpStub::$posts[$post_id]['post_title']);
        $this->assertArrayNotHasKey(CadenceReplaceRequest::SPENT_META, WpStub::$meta[$post_id] ?? []);
    }

    #[Group('wpml')]
    public function test_an_adopted_post_is_not_rewritten_without_the_confirmation(): void {
        $p = $this->adopted();
        $r = $this->replace($this->bare($p));
        $this->assert_refused_unwritten('post_adopted', 403, $r, $p['post_id']);
        $this->assertStringContainsString('adopted', $r['reason']);
    }

    /** THE TWIN: the same body with the three fields under the signature is written. */
    #[Group('wpml')]
    public function test_an_adopted_post_is_rewritten_over_a_signed_confirmation(): void {
        $p = $this->adopted();
        $body = $this->body($p, self::confirmation());
        $r = $this->replace($body);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('verified', $r['attestation']);
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);
        // THE SPENT RECORD IS THE DIGEST OF THE VERIFIED MATERIAL, written
        // under the lock the text was written under, before the commit.
        $this->assertSame(hash('sha256', CadenceAttestation::material('/content/replace',
                              CadenceAttest::fields('/content/replace', $body))),
                          WpStub::$meta[$p['post_id']][CadenceReplaceRequest::SPENT_META]);
        $log = $this->statements();
        $this->assertSame('COMMIT', end($log));
    }

    /**
     * A POST THIS CONNECTOR DELIVERED IS REWRITTEN ONLY OVER THE SAME SIGNED
     * CONFIRMATION. It is live on the client's site, and a rewrite replaces
     * its text with no copy kept here, whoever wrote it first.
     */
    #[Group('wpml')]
    public function test_a_delivered_post_is_not_rewritten_without_the_confirmation(): void {
        $p = $this->publish();
        $r = $this->replace($this->bare($p));
        $this->assert_refused_unwritten('rewrite_unconfirmed', 403, $r, $p['post_id']);
        $this->assertStringNotContainsString('adopted', $r['reason']);
    }

    /** THE TWIN: the same delivered post, the three fields under the signature, is written. */
    #[Group('wpml')]
    public function test_a_delivered_post_is_rewritten_over_a_signed_confirmation(): void {
        $p = $this->publish();
        $body = $this->bare($p, self::confirmation());
        $r = $this->replace($body);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('verified', $r['attestation']);
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);
        $this->assertSame(hash('sha256', CadenceAttestation::material('/content/replace',
                              CadenceAttest::fields('/content/replace', $body))),
                          WpStub::$meta[$p['post_id']][CadenceReplaceRequest::SPENT_META]);
    }

    /** On a delivered post the confirmation is checked as on an adopted one: its site and its clock. */
    #[Group('wpml')]
    public function test_a_delivered_posts_confirmation_for_another_site_or_instant_is_refused(): void {
        $p = $this->publish();
        $r = $this->replace($this->bare($p, self::confirmation(['site' => 'other.test'])));
        $this->assert_refused_unwritten('confirmation_wrong_site', 403, $r, $p['post_id']);
        $r = $this->replace($this->bare($p, self::confirmation([
            'issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)])));
        $this->assert_refused_unwritten('confirmation_expired', 403, $r, $p['post_id']);
    }

    /** The three fields outside their signature: a five-field signature over an eight-field body. */
    #[Group('wpml')]
    public function test_the_confirmation_outside_its_signature_is_a_mismatch_and_reads_nothing(): void {
        $p = $this->adopted();
        $five = $this->bare($p);
        $header = CadenceAttest::header('/content/replace',
            CadenceAttest::fields('/content/replace', $five), CadenceAttest::KEY_ID);
        WpStub::$reads = [];
        $r = $this->replace($this->body($p, self::confirmation()), null, CadenceAttest::KEY_ID, $header);
        $this->assertSame('attestation_unverified', $r['code'] ?? null);
        $this->assertSame('mismatch', $r['attestation_branch'] ?? null);
        $this->assertSame([], self::site_reads(), 'an unverified body read the site');
        $this->assertSame([], WpStub::$updated);
    }

    #[Group('wpml')]
    public function test_false_under_the_signature_refuses_like_absence(): void {
        $p = $this->adopted();
        $r = $this->replace($this->body($p, self::confirmation(['overwrite_adopted' => false])));
        $this->assert_refused_unwritten('post_adopted', 403, $r, $p['post_id']);
    }

    /** THE DELIVERED TWIN: `false` under the signature is absence there too. */
    #[Group('wpml')]
    public function test_false_under_the_signature_on_a_delivered_post_refuses_like_absence(): void {
        $p = $this->publish();
        $r = $this->replace($this->body($p, self::confirmation(['overwrite_adopted' => false])));
        $this->assert_refused_unwritten('rewrite_unconfirmed', 403, $r, $p['post_id']);
    }

    public static function malformed_confirmations(): array {
        return [
            'null'                    => [['overwrite_adopted' => null]],
            'the string true'         => [['overwrite_adopted' => 'true']],
            'the integer 1'           => [['overwrite_adopted' => 1]],
            'site not a string'       => [['site' => 7]],
            'site blank'              => [['site' => ' ']],
            'issued_at not UTC'       => [['issued_at' => '2026-09-24 10:00:00']],
            'issued_at no such day'   => [['issued_at' => '2026-02-30T10:00:00Z']],
            'no overwrite_adopted'    => [['overwrite_adopted' => '__unset']],
            'no site'                 => [['site' => '__unset']],
            'no issued_at'            => [['issued_at' => '__unset']],
            'overwrite_adopted alone' => [['site' => '__unset', 'issued_at' => '__unset']],
        ];
    }

    /** Every shape error is `bad_replacement`, before the attestation and before any read. */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed_confirmations')]
    public function test_a_confirmation_not_its_shape_is_bad_replacement_and_reads_nothing(array $over): void {
        $p = $this->adopted();
        $body = $this->body($p, self::confirmation($over));
        $body = array_filter($body, static fn ($v) => $v !== '__unset');
        WpStub::$reads = [];
        // A header that is not readable: reaching the verifier would answer
        // `attestation_unverified`, so `bad_replacement` proves it was not reached.
        $r = $this->replace($body, null, CadenceAttest::KEY_ID, 'v1 x y');
        $this->assertSame('bad_replacement', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame([], self::site_reads());
        $this->assertSame([], WpStub::$updated);
    }

    public static function adopted_or_delivered(): array {
        return ['adopted' => [true], 'delivered' => [false]];
    }

    /**
     * THE EXEMPT KEY WITH NO HEADER IS REFUSED BEFORE THE SITE IS READ, on
     * an adopted post and on a delivered one alike: `/content/replace` takes
     * no unsigned-publish exemption, so the confirmation is never nobody's
     * statement.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('adopted_or_delivered')]
    public function test_an_exempt_key_is_refused_unsigned_and_its_signed_twin_passes(bool $adopted): void {
        $this->assertContains('/content/replace', CadenceAttestation::NO_EXEMPTION);
        $p = $adopted ? $this->adopted() : $this->publish();
        CadenceAttest::exempt_key();
        $body = $this->body($p);
        WpStub::$reads = [];
        $r = $this->replace($body, null, CadenceAttest::KEY_ID, null);
        $this->assertSame(CadenceAttestation::CODE, $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame('exempt_refused', $r['attestation_branch'] ?? null);
        $this->assertSame([], self::site_reads(), 'an unsigned body on an exempt key read the site');
        $this->assertSame([], WpStub::$updated);
        $this->assertSame('The original', WpStub::$posts[$p['post_id']]['post_title']);

        // THE TWIN: the same key, the same body, signed.
        $r = $this->replace($body);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);
    }

    #[Group('wpml')]
    public function test_a_confirmation_for_another_path_on_the_same_host_is_refused(): void {
        WpStub::$home = 'https://example.test/shop';
        $p = $this->adopted();
        $r = $this->replace($this->body($p, self::confirmation(['site' => 'example.test/blog'])));
        $this->assert_refused_unwritten('confirmation_wrong_site', 403, $r, $p['post_id']);

        $this->assertTrue($this->replace($this->body($p, self::confirmation(['site' => 'example.test/shop'])))['ok']);
    }

    #[Group('wpml')]
    public function test_a_confirmation_for_another_site_is_refused_and_its_own_host_passes(): void {
        $p = $this->adopted();
        $r = $this->replace($this->body($p, self::confirmation(['site' => 'staging.example.test'])));
        $this->assert_refused_unwritten('confirmation_wrong_site', 403, $r, $p['post_id']);

        $this->assertTrue($this->replace($this->body($p, self::confirmation(['site' => 'example.test'])))['ok']);
    }

    #[Group('wpml')]
    public function test_a_confirmation_301_seconds_from_the_clock_is_refused_and_now_passes(): void {
        $p = $this->adopted();
        foreach ([-301, 301] as $offset) {
            $r = $this->replace($this->body($p, self::confirmation(
                ['issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $offset)])));
            $this->assert_refused_unwritten('confirmation_expired', 403, $r, $p['post_id']);
        }
        $this->assertTrue($this->replace($this->body($p, self::confirmation()))['ok']);
    }

    #[Group('wpml')]
    public function test_the_same_verified_confirmation_twice_is_spent(): void {
        $p = $this->adopted();
        $body = $this->body($p, self::confirmation());
        $header = CadenceAttest::header('/content/replace',
            CadenceAttest::fields('/content/replace', $body), CadenceAttest::KEY_ID);
        $this->assertTrue($this->replace($body, null, CadenceAttest::KEY_ID, $header)['ok']);
        WpStub::$updated = [];
        $r = $this->replace($body, null, CadenceAttest::KEY_ID, $header);
        $this->assertSame('confirmation_spent', $r['code'] ?? null);
        $this->assertSame(409, CadenceRestRoute::respond($r)['status']);
        $this->assertSame([], WpStub::$updated);
    }

    /**
     * THE A-B-A. The revision is a hash of title and text and nothing else, so
     * a client who restores the original from WordPress Revisions puts the
     * post back on the revision a captured confirmed body names. Replayed
     * inside the window, that body is refused on the spent record alone.
     */
    #[Group('wpml')]
    public function test_a_captured_confirmation_replayed_after_a_restore_is_spent(): void {
        $p = $this->adopted();
        $body = $this->body($p, self::confirmation());
        $header = CadenceAttest::header('/content/replace',
            CadenceAttest::fields('/content/replace', $body), CadenceAttest::KEY_ID);
        $this->assertTrue($this->replace($body, null, CadenceAttest::KEY_ID, $header)['ok']);
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);

        WpStub::restore_revision($p['post_id'], 'The original', '<p>Original body.</p>');
        $this->assertSame($body['revision'], CadenceRevision::of(
            WpStub::$posts[$p['post_id']]['post_title'], WpStub::$posts[$p['post_id']]['post_content']),
            'the restore did not put the post back on the captured revision');

        WpStub::$updated = [];
        $r = $this->replace($body, null, CadenceAttest::KEY_ID, $header);
        $this->assertSame('confirmation_spent', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame([], WpStub::$updated);
        $this->assertSame('The original', WpStub::$posts[$p['post_id']]['post_title']);
    }

    /**
     * THE PINNED RESIDUAL. A confirmed body whose first send never reached
     * the site lands when it is sent again inside the window, over the
     * unchanged text: the site holds no record of a send it never saw, and
     * this is the retry `/content/replace` documents.
     */
    #[Group('wpml')]
    public function test_a_confirmed_body_whose_first_send_was_lost_lands_inside_the_window(): void {
        $p = $this->adopted();
        $body = $this->body($p, self::confirmation(['issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 290)]));
        $header = CadenceAttest::header('/content/replace',
            CadenceAttest::fields('/content/replace', $body), CadenceAttest::KEY_ID);
        // The first send is lost: the site never runs it.
        $r = $this->replace($body, null, CadenceAttest::KEY_ID, $header);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);
    }

    public function test_the_five_confirmation_codes_are_published_at_their_statuses(): void {
        $want = ['post_adopted' => 403, 'rewrite_unconfirmed' => 403,
                 'confirmation_unsigned' => 403, 'confirmation_wrong_site' => 403,
                 'confirmation_expired' => 403, 'confirmation_spent' => 409];
        foreach ($want as $code => $status) {
            $this->assertContains($code, CadenceReplaceRequest::REFUSAL_CODES);
            $this->assertSame($status, CadenceRestRoute::STATUS[$code], $code);
        }
        $this->assertCount(17, CadenceReplaceRequest::REFUSAL_CODES);
    }

    /**
     * EVERY SPENT CONFIRMATION IS KEPT. X lands, the client restores, Y
     * lands over the same revision, the client restores again: the post is
     * back on the revision X names, and X replayed inside its window is
     * refused on its own record, not only on the last one.
     */
    #[Group('wpml')]
    public function test_an_older_confirmation_stays_spent_after_a_newer_one_lands(): void {
        $p = $this->adopted();
        $x = $this->body($p, self::confirmation(['issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 20)]));
        $y = $this->body($p, self::confirmation(['issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 10)]));
        $hx = CadenceAttest::header('/content/replace', CadenceAttest::fields('/content/replace', $x), CadenceAttest::KEY_ID);
        $this->assertTrue($this->replace($x, null, CadenceAttest::KEY_ID, $hx)['ok']);
        WpStub::restore_revision($p['post_id'], 'The original', '<p>Original body.</p>');
        $this->assertTrue($this->replace($y)['ok']);
        WpStub::restore_revision($p['post_id'], 'The original', '<p>Original body.</p>');
        $this->assertCount(2, get_post_meta($p['post_id'], CadenceReplaceRequest::SPENT_META, false));

        WpStub::$updated = [];
        $r = $this->replace($x, null, CadenceAttest::KEY_ID, $hx);
        $this->assertSame('confirmation_spent', $r['code'] ?? null, $r['reason'] ?? '');
        // AND THE NEWER ONE TOO, which is not the first row a single read answers.
        $this->assertSame('confirmation_spent', $this->replace($y)['code'] ?? null);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame('The original', WpStub::$posts[$p['post_id']]['post_title']);
    }

    public static function unchanged_or_changed(): array {
        return ['a new text' => ['The rewrite'], 'the same text again' => ['The original']];
    }

    /**
     * TWO COPIES OF ONE CONFIRMED BODY, CONCURRENTLY. The first takes the row
     * lock and commits while the second waits on it; the second then reads
     * the first's record under the lock and is refused. One write, one
     * `confirmation_spent`, including when the rewrite leaves the text as it
     * was and the revision would still agree.
     */
    #[Group('wpml')]
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('unchanged_or_changed')]
    public function test_two_concurrent_copies_of_one_confirmation_write_once(string $title): void {
        $p = $this->adopted();
        $over = self::confirmation();
        if ($title === 'The original') {
            $over['title'] = 'The original';
            $over['content'] = '<p>Original body.</p>';
        }
        $body = $this->body($p, $over);
        $header = CadenceAttest::header('/content/replace',
            CadenceAttest::fields('/content/replace', $body), CadenceAttest::KEY_ID);
        $first = null;
        WpStub::$on_lock = function () use (&$first, $body, $header): void {
            $first = $this->replace($body, null, CadenceAttest::KEY_ID, $header);
        };
        $second = $this->replace($body, null, CadenceAttest::KEY_ID, $header);

        $this->assertTrue($first['ok'] ?? false, $first['reason'] ?? 'the first copy never ran');
        $this->assertSame('confirmation_spent', $second['code'] ?? null, $second['reason'] ?? '');
        $this->assertCount(1, WpStub::$updated);
        $this->assertCount(1, get_post_meta($p['post_id'], CadenceReplaceRequest::SPENT_META, false));
    }

    /** THE OPTIONAL FIELDS ARE WRITTEN WHEN PRESENT AND SIGNED, and `revision` still covers title and content. */
    #[Group('wpml')]
    public function test_excerpt_and_seo_fields_are_written_when_present_and_signed(): void {
        $p = $this->publish();
        $r = $this->replace($this->body($p, ['excerpt' => 'New excerpt', 'seo_title' => 'New SEO title',
                                              'seo_description' => 'New SEO description']));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('New excerpt', WpStub::$updated[0]['post_excerpt'] ?? null);
        $this->assertSame('New SEO title',
            WpStub::$meta[$p['post_id']][CadenceReadRequest::SEO_META['seo_title']] ?? null);
        $this->assertSame('New SEO description',
            WpStub::$meta[$p['post_id']][CadenceReadRequest::SEO_META['seo_description']] ?? null);
        $this->assertSame(CadenceRevision::of('The rewrite', '<p>Rewritten body.</p>'), $r['revision']);
    }

    /**
     * BACKSLASHES AND QUOTES SURVIVE A REWRITE BYTE FOR BYTE. Core unslashes
     * every field `wp_update_post` is handed, so text passed unslashed loses
     * each backslash: `1\95` is stored as `195` (issue 14).
     */
    #[Group('wpml')]
    public function test_backslashes_and_quotes_survive_a_replace_unchanged(): void {
        $p = $this->publish();
        $title   = 'A \\ title with "quotes" and \'apostrophes\'';
        $content = '<p>1\\95, C:\\path\\to, a \\\\ pair, "double" and \'single\'.</p>';
        $excerpt = 'An excerpt \\n with "quotes"';
        $r = $this->replace($this->body($p, ['title' => $title, 'content' => $content, 'excerpt' => $excerpt]));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $post = WpStub::$posts[$p['post_id']];
        $this->assertSame($title, $post['post_title']);
        $this->assertSame($content, $post['post_content']);
        $this->assertSame($excerpt, $post['post_excerpt']);
        $this->assertSame(CadenceRevision::of($title, $content), $r['revision']);
    }

    /** Twin of the above: absent, nothing is written over what the post holds. */
    #[Group('wpml')]
    public function test_absent_optional_fields_leave_the_post_alone(): void {
        $p = $this->publish();
        WpStub::$meta[$p['post_id']][CadenceReadRequest::SEO_META['seo_title']] = 'Kept';
        $r = $this->replace($this->body($p));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertArrayNotHasKey('post_excerpt', WpStub::$updated[0]);
        $this->assertSame('Kept', WpStub::$meta[$p['post_id']][CadenceReadRequest::SEO_META['seo_title']]);
        $this->assertArrayNotHasKey(CadenceReadRequest::SEO_META['seo_description'], WpStub::$meta[$p['post_id']]);
    }

    /**
     * AN UNSENT EXCERPT IS NOT RE-SAVED (issue 45). Core's save filters (kses,
     * for a REST request) run over every field of the merged row, so an
     * excerpt the rewrite never sent came back rewritten. The sent title and
     * content still pass through them: that is core's check on new text.
     */
    #[Group('wpml')]
    public function test_an_unsent_excerpt_is_byte_identical_under_a_save_filter(): void {
        $p = $this->publish();
        $excerpt = 'Book <iframe src="https://maps.example/x"></iframe> here';
        WpStub::$posts[$p['post_id']]['post_excerpt'] = $excerpt;
        WpStub::$save_pre = static fn (string $s): string => (string) preg_replace('#<iframe.*?</iframe>#', '', $s);
        $r = $this->replace($this->body($p, ['content' => '<p>New <iframe src="x"></iframe></p>']));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame($excerpt, WpStub::$posts[$p['post_id']]['post_excerpt']);
        $this->assertSame('<p>New </p>', WpStub::$posts[$p['post_id']]['post_content']);
        $this->assertSame([], WpHooks::$filters['wp_insert_post_data'], 'the restoring filter outlived its call');
    }

    /**
     * A RESTORED COLUMN KEEPS ITS BACKSLASHES. Core hands `wp_insert_post_data`
     * slashed values and unslashes after, so raw bytes put back there lost
     * every backslash: an unsent `a\b` was stored `ab`.
     */
    #[Group('wpml')]
    public function test_an_unsent_excerpt_keeps_its_backslashes(): void {
        $p = $this->publish();
        WpStub::$posts[$p['post_id']]['post_excerpt'] = 'a\\b \\\\ "q"';
        WpStub::$posts[$p['post_id']]['post_password'] = 'p\\w';
        $r = $this->replace($this->body($p));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('a\\b \\\\ "q"', WpStub::$posts[$p['post_id']]['post_excerpt']);
        $this->assertSame('p\\w', WpStub::$posts[$p['post_id']]['post_password']);
    }

    /**
     * A `save_post` HOOK THAT RE-SAVES THE POST still cannot rewrite an
     * unsent column: the restoring filter holds for the whole call.
     */
    #[Group('wpml')]
    public function test_a_save_post_hook_resaving_the_post_leaves_the_unsent_excerpt(): void {
        $p = $this->publish();
        $excerpt = 'Book <iframe src="https://maps.example/x"></iframe> here';
        WpStub::$posts[$p['post_id']]['post_excerpt'] = $excerpt;
        WpStub::$save_pre = static fn (string $s): string => (string) preg_replace('#<iframe.*?</iframe>#', '', $s);
        WpStub::$on_save_post = static function (int $id): void {
            wp_update_post(['ID' => $id, 'post_title' => wp_slash(get_post($id)->post_title)]);
        };
        $r = $this->replace($this->body($p));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame($excerpt, WpStub::$posts[$p['post_id']]['post_excerpt']);
    }

    /**
     * ANY UNSENT COLUMN THAT STILL MOVED rolls the rewrite back under a named
     * branch: here a `save_post` hook writes the excerpt straight to the row.
     */
    #[Group('wpml')]
    public function test_an_unsent_column_changed_by_a_hook_rolls_the_rewrite_back(): void {
        $p = $this->publish();
        WpStub::$posts[$p['post_id']]['post_excerpt'] = 'Kept';
        WpStub::$on_save_post = static function (int $id): void {
            $GLOBALS['wpdb']->update('wp_posts', ['post_excerpt' => 'Changed'], ['ID' => $id]);
        };
        $r = $this->replace($this->body($p));
        $this->assertSame('update_failed', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertStringContainsString('post_excerpt', $r['reason']);
        $log = $GLOBALS['wpdb']->log;
        $this->assertSame('ROLLBACK', end($log));
        $this->assertNotContains('COMMIT', $log);
    }

    /** Twin: a sent excerpt is written, through the same save filter as the title and content. */
    #[Group('wpml')]
    public function test_a_sent_excerpt_is_written_through_the_save_filter(): void {
        $p = $this->publish();
        WpStub::$posts[$p['post_id']]['post_excerpt'] = 'Old';
        WpStub::$save_pre = static fn (string $s): string => (string) preg_replace('#<iframe.*?</iframe>#', '', $s);
        $r = $this->replace($this->body($p, ['excerpt' => 'New <iframe></iframe>excerpt']));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('New excerpt', WpStub::$posts[$p['post_id']]['post_excerpt']);
    }

    /** An excerpt the signature does not cover is refused; the twin is the signed one above. */
    #[Group('wpml')]
    public function test_unsigned_excerpt_refused(): void {
        $p = $this->publish();
        $signed = $this->body($p);
        $r = $this->replace($signed + ['excerpt' => 'Slipped in'], null, CadenceAttest::KEY_ID,
            CadenceAttest::header('/content/replace', CadenceAttest::fields('/content/replace', $signed),
                                  CadenceAttest::KEY_ID));
        $this->assertSame(CadenceAttestation::CODE, $r['code']);
        $this->assertSame('mismatch', $r['attestation_branch']);
        $this->assertSame([], WpStub::$updated);
    }

    /** One unsigned field per row: each optional field is covered by the signature on its own. */
    #[Group('wpml')]
    public function test_each_unsigned_optional_field_is_refused(): void {
        foreach (['excerpt', 'seo_title', 'seo_description'] as $name) {
            WpStub::reset();
            $p = $this->publish();
            $signed = $this->body($p);
            $r = $this->replace($signed + [$name => 'x'], null, CadenceAttest::KEY_ID,
                CadenceAttest::header('/content/replace', CadenceAttest::fields('/content/replace', $signed),
                                      CadenceAttest::KEY_ID));
            $this->assertSame('mismatch', $r['attestation_branch'] ?? null, $name . ' was not signed');
        }
    }

    public function test_a_non_string_optional_field_is_refused(): void {
        $r = CadenceReplaceRequest::run(['piece_id' => 'p', 'post_id' => 3, 'revision' => 'r',
                                         'title' => 't', 'content' => 'c', 'seo_title' => ['x']],
                                        null, CadenceAttest::KEY_ID, null);
        $this->assertSame('bad_replacement', $r['code']);
    }

    // ------------------------------------------------------------------
    // WHAT THE CLIENT CONFIRMED: the exact text, or a fresh translation they
    // asked for and never saw. Optional, signed when present, recorded.
    // ------------------------------------------------------------------

    public static function confirmation_kinds(): array {
        return ['text' => ['text', 'client confirmed this text'],
                'retranslate' => ['retranslate', 'client asked for a new translation']];
    }

    /** Each kind verifies, is written, is answered, and is recorded with its wording. */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('confirmation_kinds')]
    public function test_a_confirmation_kind_is_signed_written_and_recorded(string $kind, string $note): void {
        // A draft: a retranslate onto a live post is `retranslate_live`, below.
        $p = $this->publish(['status' => 'draft']);
        $body = $this->body($p, ['confirmation_kind' => $kind]);
        $r = $this->replace($body);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);
        $this->assertSame($kind, $r['confirmation_kind']);
        $this->assertSame($kind, CadenceRestRoute::respond($r)['body']['confirmation_kind']);
        $spent = hash('sha256', CadenceAttestation::material('/content/replace',
            CadenceAttest::fields('/content/replace', $body)));
        $this->assertSame([['spent' => $spent, 'kind' => $kind, 'note' => $note]],
                          CadenceReplaceRequest::confirmations($p['post_id']));
    }

    /** ABSENT IS `text`: the existing caller's body is unchanged, verifies, and is recorded as text. */
    #[Group('wpml')]
    public function test_an_absent_kind_is_recorded_as_confirmed_text(): void {
        $p = $this->publish();
        $body = $this->body($p);
        $this->assertArrayNotHasKey('confirmation_kind', $body);
        $r = $this->replace($body);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('text', $r['confirmation_kind']);
        $record = CadenceReplaceRequest::confirmations($p['post_id']);
        $this->assertSame('text', $record[0]['kind']);
        $this->assertSame('client confirmed this text', $record[0]['note']);
    }

    /** A ROW SPENT BEFORE THE KIND EXISTED reads as confirmed text. */
    public function test_a_spent_row_with_no_kind_reads_as_confirmed_text(): void {
        add_post_meta(9, CadenceReplaceRequest::SPENT_META, 'old-digest');
        $this->assertSame([['spent' => 'old-digest', 'kind' => 'text', 'note' => 'client confirmed this text']],
                          CadenceReplaceRequest::confirmations(9));
        $this->assertSame([], CadenceReplaceRequest::confirmations(10));
    }

    /** A post with an old row and a new one keeps each row's own kind, in order. */
    #[Group('wpml')]
    public function test_old_and_new_rows_keep_their_own_kinds(): void {
        $p = $this->publish(['status' => 'draft']);
        add_post_meta($p['post_id'], CadenceReplaceRequest::SPENT_META, 'old-digest');
        $this->assertTrue($this->replace($this->body($p, ['confirmation_kind' => 'retranslate']))['ok']);
        $this->assertSame(['text', 'retranslate'],
            array_column(CadenceReplaceRequest::confirmations($p['post_id']), 'kind'));
    }

    public static function bad_kinds(): array {
        return ['unknown' => ['machine'], 'capitalised' => ['Text'], 'blank' => [''],
                'boolean' => [true], 'null' => [null], 'array' => [['text']]];
    }

    /** Any value but `text` or `retranslate` is `bad_replacement`, before the signature and any read. */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('bad_kinds')]
    public function test_an_unknown_kind_is_refused(mixed $kind): void {
        $p = $this->publish();
        WpStub::$reads = [];
        $r = $this->replace($this->body($p, ['confirmation_kind' => $kind]), null, CadenceAttest::KEY_ID, 'v1 x y');
        $this->assertSame('bad_replacement', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame([], self::site_reads());
        $this->assertSame([], WpStub::$updated);
    }

    /** THE KIND ALONE IS NOT A CONFIRMATION, and is refused rather than ignored. */
    public function test_a_kind_without_the_confirmation_is_refused(): void {
        $r = CadenceReplaceRequest::run(['piece_id' => 'p', 'post_id' => 3, 'revision' => 'r',
                                         'title' => 't', 'content' => 'c', 'confirmation_kind' => 'text'],
                                        null, CadenceAttest::KEY_ID, null);
        $this->assertSame('bad_replacement', $r['code']);
        $this->assertStringContainsString('confirmation_kind', $r['reason']);
    }

    /** STRIPPED after signing: the site must not record `text` over a signed `retranslate`. */
    #[Group('wpml')]
    public function test_a_kind_stripped_after_signing_is_a_mismatch(): void {
        $p = $this->publish();
        $signed = $this->body($p, ['confirmation_kind' => 'retranslate']);
        $sent = $signed;
        unset($sent['confirmation_kind']);
        $r = $this->replace($sent, null, CadenceAttest::KEY_ID,
            CadenceAttest::header('/content/replace', CadenceAttest::fields('/content/replace', $signed),
                                  CadenceAttest::KEY_ID));
        $this->assertSame('mismatch', $r['attestation_branch'] ?? null);
        $this->assertSame([], WpStub::$updated);
    }

    /** ADDED after signing: an intermediary cannot relabel what the client confirmed. */
    #[Group('wpml')]
    public function test_a_kind_added_after_signing_is_a_mismatch(): void {
        $p = $this->publish();
        $signed = $this->body($p);
        $r = $this->replace($signed + ['confirmation_kind' => 'text'], null, CadenceAttest::KEY_ID,
            CadenceAttest::header('/content/replace', CadenceAttest::fields('/content/replace', $signed),
                                  CadenceAttest::KEY_ID));
        $this->assertSame('mismatch', $r['attestation_branch'] ?? null);
        $this->assertSame([], WpStub::$updated);
    }

    /** A KIND ROW NAMING NO KNOWN KIND reads as unreadable, never as text. */
    public function test_a_kind_row_with_an_unknown_kind_reads_as_unreadable(): void {
        foreach (['machine', 'unreadable', null] as $i => $kind) {
            $id = 20 + $i;
            add_post_meta($id, CadenceReplaceRequest::KIND_META, wp_json_encode(['spent' => 'd', 'kind' => $kind]));
            add_post_meta($id, CadenceReplaceRequest::SPENT_META, 'd');
            $this->assertSame([['spent' => 'd', 'kind' => 'unreadable',
                                'note' => 'the kind of confirmation could not be read']],
                              CadenceReplaceRequest::confirmations($id), var_export($kind, true));
        }
    }

    /** AN UNPARSEABLE KIND ROW may have been any digest's: those without their own row are unreadable. */
    public function test_an_unparseable_kind_row_makes_unmatched_digests_unreadable(): void {
        add_post_meta(30, CadenceReplaceRequest::KIND_META, 'not json');
        add_post_meta(30, CadenceReplaceRequest::KIND_META, wp_json_encode(['spent' => 'b', 'kind' => 'retranslate']));
        add_post_meta(30, CadenceReplaceRequest::SPENT_META, 'a');
        add_post_meta(30, CadenceReplaceRequest::SPENT_META, 'b');
        $this->assertSame(['unreadable', 'retranslate'],
            array_column(CadenceReplaceRequest::confirmations(30), 'kind'));
    }

    /** THE KIND NOT RECORDED: the rewrite rolls back and spends nothing. */
    #[Group('wpml')]
    public function test_a_kind_that_cannot_be_recorded_rolls_the_rewrite_back(): void {
        $p = $this->publish(['status' => 'draft']);
        WpStub::$meta_add_fails = [CadenceReplaceRequest::KIND_META];
        $r = $this->replace($this->body($p, ['confirmation_kind' => 'retranslate']));
        $this->assertSame('update_failed', $r['code'] ?? null, $r['reason'] ?? '');
        $log = $this->statements();
        $this->assertSame('ROLLBACK', end($log));
        $this->assertNotContains('COMMIT', $log);
        $this->assertArrayNotHasKey(CadenceReplaceRequest::SPENT_META, WpStub::$meta[$p['post_id']]);
    }

    /** SWAPPED after signing: signed `retranslate`, sent `text`, is a mismatch. */
    #[Group('wpml')]
    public function test_a_kind_swapped_after_signing_is_a_mismatch(): void {
        $p = $this->publish();
        $signed = $this->body($p, ['confirmation_kind' => 'retranslate']);
        $r = $this->replace(array_merge($signed, ['confirmation_kind' => 'text']), null, CadenceAttest::KEY_ID,
            CadenceAttest::header('/content/replace', CadenceAttest::fields('/content/replace', $signed),
                                  CadenceAttest::KEY_ID));
        $this->assertSame('mismatch', $r['attestation_branch'] ?? null);
        $this->assertSame([], WpStub::$updated);
    }

    // ------------------------------------------------------------------
    // A RETRANSLATE IS TEXT NOBODY SAW, so it never lands on a live post.
    // ------------------------------------------------------------------

    public static function live_statuses(): array {
        // Not only the live statuses this site knows: an allowlist refuses
        // a blank status, a custom one and a revision row's alike.
        return ['publish' => ['publish'], 'future' => ['future'], 'private' => ['private'],
                'blank' => [''], 'custom' => ['archived'], 'inherit' => ['inherit']];
    }

    public static function unpublished_statuses(): array {
        return ['draft' => ['draft'], 'pending' => ['pending']];
    }

    /**
     * A retranslate onto any post not draft or pending: 403 `retranslate_live`,
     * rolled back, nothing written or spent. The status is the locked row's;
     * the cached copy holds it too where the scope check admits it.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('live_statuses')]
    public function test_a_retranslate_on_a_live_post_is_refused(string $status): void {
        $p = $this->publish(['status' => 'draft']);
        WpStub::$row_override[$p['post_id']] = ['post_status' => $status];
        if (in_array($status, CadenceAdoptRequest::STATUSES, true)) {
            WpStub::$posts[$p['post_id']]['post_status'] = $status;
        }
        $r = $this->replace($this->body($p, ['confirmation_kind' => 'retranslate']));
        $this->assertSame('retranslate_live', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame(403, CadenceRestRoute::respond($r)['status']);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame('The original', WpStub::$posts[$p['post_id']]['post_title']);
        $this->assertSame([], CadenceReplaceRequest::confirmations($p['post_id']));
        $log = $this->statements();
        $this->assertSame('ROLLBACK', end($log));
        $this->assertNotContains('COMMIT', $log);
    }

    /** Twin: on a draft or a pending post a retranslate writes. */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('unpublished_statuses')]
    public function test_a_retranslate_on_an_unpublished_post_writes(string $status): void {
        $p = $this->publish(['status' => 'draft']);
        WpStub::$posts[$p['post_id']]['post_status'] = $status;
        $r = $this->replace($this->body($p, ['confirmation_kind' => 'retranslate']));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $this->assertSame('The rewrite', WpStub::$posts[$p['post_id']]['post_title']);
    }

    /** Twin: confirmed text still replaces a live post, with the kind named or absent. */
    #[Group('wpml')]
    public function test_confirmed_text_on_a_live_post_writes(): void {
        foreach ([['confirmation_kind' => 'text'], []] as $over) {
            WpStub::reset();
            $p = $this->publish();
            $r = $this->replace($this->body($p, $over));
            $this->assertTrue($r['ok'], $r['reason'] ?? '');
        }
    }

    /** DECIDED FROM THE LOCKED ROW: a post published since the cache was read is refused. */
    #[Group('wpml')]
    public function test_a_post_published_before_the_lock_refuses_a_retranslate(): void {
        $p = $this->publish(['status' => 'draft']);
        WpStub::$row_override[$p['post_id']] = ['post_status' => 'publish'];
        $r = $this->replace($this->body($p, ['confirmation_kind' => 'retranslate']));
        $this->assertSame('retranslate_live', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame([], WpStub::$updated);
    }

    /** And the other way: a post unpublished before the lock takes the retranslate. */
    #[Group('wpml')]
    public function test_a_post_unpublished_before_the_lock_takes_a_retranslate(): void {
        $p = $this->publish();
        WpStub::$row_override[$p['post_id']] = ['post_status' => 'draft'];
        $r = $this->replace($this->body($p, ['confirmation_kind' => 'retranslate']));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
    }
}

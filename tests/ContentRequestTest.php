<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ContentRequestTest extends TestCase {
    private const SIGN = "\0sign";

    protected function setUp(): void {
        WpStub::reset();
        WpStub::$capabilities = ['publish_posts' => [null], 'edit_posts' => [null]];
    }

    private function body(array $over = []): array {
        return array_merge([
            'piece_id'  => 'piece-2026-08-31-en',
            'language'  => 'en',
            'declared'  => ['multilingual' => true, 'languages' => ['en']],
            'post_type' => 'post',
            'status'    => 'draft',
            'title'     => 'A title',
            'content'   => '<p>Body.</p>',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
        ], $over);
    }

    private function publish(array $body, array $capabilities = ['content.replace'],
                             ?int $author = null, ?array $post_types = null,
                             ?string $key_id = CadenceAttest::KEY_ID,
                             $attestation = self::SIGN): array {
        return CadenceContentRequest::run(
            $body,
            static fn (string $capability): bool => in_array($capability, $capabilities, true),
            $post_types,
            $author,
            $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::header('/content', CadenceAttest::fields('/content', $body), $key_id)
                : $attestation
        );
    }

    public function test_refuses_every_status_but_draft_and_pending(): void {
        foreach (['publish', 'future', 'private', 'Publish', 'draft ', 'auto-draft',
                  'inherit', 'trash', 'publised', ''] as $status) {
            WpStub::reset();
            WpStub::$capabilities = ['publish_posts' => [null], 'edit_posts' => [null]];
            $r = $this->publish($this->body(['status' => $status]));
            $this->assertFalse($r['ok'], var_export($status, true) . ' was accepted');
            $this->assertSame('status_not_allowed', $r['code'], var_export($status, true));
            $this->assertSame([], WpStub::$inserted, var_export($status, true));
        }
    }

    public function test_the_same_signed_body_twice_is_spent_and_reads_nothing(): void {
        $body = $this->body();
        $this->assertTrue($this->publish($body)['ok']);
        WpStub::$reads = [];
        $GLOBALS['wpdb']->log = [];

        $r = $this->publish($body);
        $this->assertSame(CadenceAttestation::SPENT_CODE, $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame(409, CadenceRestRoute::respond($r)['status']);
        $this->assertCount(1, WpStub::$inserted, 'the replay inserted a second post');
        $this->assertArrayNotHasKey('post_id', $r, 'the replay was told which post the body made');
        unset(WpStub::$reads['get_option:' . CadenceKey::OPTION], WpStub::$reads['get_option:home']);
        $this->assertSame([], WpStub::$reads, 'the replay read the site');
    }

    /** HARM: a piece published in the wrong language while the reply says it is right. */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_polylang_reports_only_the_language_the_post_holds(): void {
        require __DIR__ . '/polylang-stub.php';
        WpStub::$wpml_reads = WpStub::$wpml_writes = false;
        $GLOBALS['pll_held'] = 'it';
        $one = static fn (string $lang): array => ['piece_id' => 'piece-' . $lang, 'language' => $lang,
            'declared' => ['multilingual' => false, 'languages' => [$lang]]];

        $r = $this->publish($this->body($one('en')));
        $this->assertSame('polylang_language_not_default', $r['code'] ?? null);
        $this->assertSame(409, CadenceRestRoute::respond($r)['status']);
        $this->assertSame([], WpStub::$inserted);

        $r = $this->publish($this->body($one('it')));
        $this->assertSame(['it'], $r['report']['placed'] ?? null, $r['reason'] ?? '');

        $GLOBALS['pll_held'] = false;
        $r = $this->publish($this->body(['title' => 'Again'] + $one('it')));
        $this->assertSame('language_disagreement', $r['code'] ?? null, $r['reason'] ?? '');

        // A type Polylang does not translate holds no language: the retry is answered.
        $GLOBALS['pll_translated'] = false;
        $r = $this->publish($this->body(['title' => 'And again'] + $one('it')));
        $this->assertFalse($r['created'] ?? null, $r['reason'] ?? '');
        $this->assertSame([], $r['report']['placed']);
        $this->assertStringContainsString('enable it in Polylang', $r['report']['refused'][0][1]);
    }

    /** HARM: a piece published in the wrong language while the reply says it is right. */
    public function test_without_wpml_or_polylang_only_the_locales_language_is_placed(): void {
        WpStub::$wpml_reads = WpStub::$wpml_writes = false;
        WpStub::$locale = 'de_DE_formal';
        $one = static fn (string $lang): array => ['piece_id' => 'piece-' . $lang, 'language' => $lang,
            'declared' => ['multilingual' => false, 'languages' => [$lang]]];

        foreach (['en', 'de-ch'] as $lang) {
            $r = $this->publish($this->body($one($lang)));
            $this->assertSame('unsupported_language', $r['code'] ?? null, $lang);
        }
        $this->assertSame([], WpStub::$inserted);

        $r = $this->publish($this->body($one('de')));
        $this->assertSame(['de'], $r['report']['placed'] ?? null, $r['reason'] ?? '');
    }

    /** HARM: a retried publish puts the same article on the site twice. */
    public function test_a_retry_with_a_backslash_in_its_piece_id_creates_nothing(): void {
        $over = ['piece_id' => 'piece\\1'];
        $id = $this->publish($this->body($over))['post_id'];

        $r = $this->publish($this->body($over + ['title' => 'Again']));
        $this->assertFalse($r['created'] ?? null, $r['reason'] ?? '');
        $this->assertSame($id, $r['post_id']);
        $this->assertCount(1, WpStub::$inserted);
    }

    /** HARM: a key with no type list is handed a post of a type it may not act on. */
    public function test_a_repeat_never_answers_with_a_post_of_a_type_without_public_pages(): void {
        $id = $this->publish($this->body())['post_id'];
        WpStub::$post_types[] = 'secret';
        WpStub::$non_viewable_types[] = 'secret';
        WpStub::$posts[$id]['post_type'] = 'secret';

        $r = $this->publish($this->body(['title' => 'Again']));
        $this->assertSame('existing_post_type_out_of_scope', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertArrayNotHasKey('post_id', $r);
        $this->assertArrayNotHasKey('revision', $r);
    }

    /** HARM: a later publish or replace acts on another language's post. */
    public function test_a_repeat_never_answers_with_another_languages_post(): void {
        $en = $this->publish($this->body())['post_id'];
        // A translation carrying a copy of the meta, listed first as the newer post is.
        $de = 900;
        WpStub::$posts[$de] = array_merge(WpStub::$posts[$en], ['language' => 'de']);
        WpStub::$meta = [$de => WpStub::$meta[$en]] + WpStub::$meta;

        $r = $this->publish($this->body(['title' => 'Again']));
        $this->assertSame($en, $r['post_id'] ?? null, $r['reason'] ?? '');

        // Only the copy is left.
        unset(WpStub::$meta[$en], WpStub::$posts[$en]);
        $r = $this->publish($this->body(['title' => 'Once more']));
        $this->assertSame('language_disagreement', $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame(409, CadenceRestRoute::respond($r)['status']);
        $this->assertArrayNotHasKey('post_id', $r);
        $this->assertCount(1, WpStub::$inserted, 'a second post was created');

        // Unless WPML does not translate the type: then there is no language to disagree on.
        WpStub::$posts[$de]['language'] = null;
        WpStub::$wpml_untranslated_types = ['post'];
        $r = $this->publish($this->body(['title' => 'Untranslated']));
        $this->assertSame($de, $r['post_id'] ?? null, $r['reason'] ?? '');
        $this->assertSame([], $r['report']['placed']);
    }
}

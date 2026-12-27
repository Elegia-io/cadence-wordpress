<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ReplaceRequestTest extends TestCase {
    private const SIGN = "\0sign";

    protected function setUp(): void {
        WpStub::reset();
    }

    private function publish(array $over = [], ?string $key_id = CadenceAttest::KEY_ID,
                             ?array $post_types = null): array {
        $body = array_merge([
            'piece_id' => 'piece-1',
            'language'    => 'en',
            'declared'    => ['multilingual' => true, 'languages' => ['en']],
            'post_type'   => 'post',
            'status'      => 'draft',
            'title'       => 'The original',
            'content'     => '<p>Original body.</p>',
            'site' => CadenceAttestation::site(), 'issued_at' => CadenceAttest::issued_at(),
        ], $over);
        $r = CadenceContentRequest::run($body,
            static fn (string $capability): bool => true,
            $post_types,
            null,
            $key_id,
            CadenceAttest::header('/content', CadenceAttest::fields('/content', $body), $key_id));
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        $GLOBALS['wpdb']->log = [];
        if (!isset($over['status'])) {
            WpStub::$posts[$r['post_id']]['post_status'] = 'publish';
        }
        return $r;
    }

    private function replace(array $body, ?array $post_types = null,
                             ?string $key_id = CadenceAttest::KEY_ID,
                             $attestation = self::SIGN): array {
        return CadenceReplaceRequest::run($body, $post_types, $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::header('/content/replace',
                    CadenceAttest::fields('/content/replace', $body), $key_id)
                : $attestation);
    }

    private function body(array $published, array $over = []): array {
        return array_merge($this->bare($published), self::confirmation(), $over);
    }

    private function bare(array $published, array $over = []): array {
        return array_merge([
            'piece_id' => 'piece-1',
            'post_id'     => $published['post_id'],
            'revision'    => $published['revision'] ?? '',
            'title'       => 'The rewrite',
            'content'     => '<p>Rewritten body.</p>',
        ], $over);
    }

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

    public function test_a_replacement_for_a_post_this_connector_never_published_is_refused(): void {
        WpStub::add_post(7, 'post');
        $r = $this->replace([
            'piece_id' => 'piece-1',
            'post_id'     => 7,
            'revision'    => CadenceRevision::of('', ''),
            'title'       => 'The rewrite',
            'content'     => '<p>Rewritten body.</p>',
        ]);

        $this->assertFalse($r['ok'], 'a post this connector never made was rewritten');
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertSame([], WpStub::$updated);
        $this->assertSame(CadenceReplaceRequest::OUT_OF_SCOPE_REASON, $r['reason']);
    }

    private function adopted(): array {
        $p = $this->publish();
        WpStub::$meta[$p['post_id']][CadenceAdoptRequest::ADOPTED_META] = wp_json_encode(
            ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'key' => CadenceAttest::KEY_ID, 'kid' => CadenceAttest::KID,
             'prior_status' => 'publish', 'prior_trid' => null]);
        return $p;
    }

    private static function confirmation(array $over = []): array {
        return array_merge(['overwrite_adopted' => true, 'site' => 'example.test',
                            'issued_at' => gmdate('Y-m-d\TH:i:s\Z')], $over);
    }

    private function assert_refused_unwritten(string $code, int $status, array $r, int $post_id): void {
        $this->assertFalse($r['ok'], $code . ' was not refused');
        $this->assertSame($code, $r['code'] ?? null, $r['reason'] ?? '');
        $this->assertSame($status, CadenceRestRoute::respond($r)['status']);
        $this->assertSame([], WpStub::$updated, $code . ': the text was written');
        $this->assertSame('The original', WpStub::$posts[$post_id]['post_title']);
        $this->assertArrayNotHasKey(CadenceReplaceRequest::SPENT_META, WpStub::$meta[$post_id] ?? []);
    }

    public function test_an_adopted_post_is_not_rewritten_without_the_confirmation(): void {
        $p = $this->adopted();
        $r = $this->replace($this->bare($p));
        $this->assert_refused_unwritten('post_adopted', 403, $r, $p['post_id']);
        $this->assertStringContainsString('adopted', $r['reason']);
    }

    /** HARM: a translation nobody read goes live, published between the check and the write. */
    public function test_a_retranslate_is_refused_where_the_row_cannot_be_locked(): void {
        $p = $this->publish(['status' => 'draft']);
        $body = $this->body($p, ['confirmation_kind' => 'retranslate']);
        $GLOBALS['wpdb']->engine = 'MyISAM';
        $this->assert_refused_unwritten('retranslate_not_transactional', 503, $this->replace($body), $p['post_id']);
        $GLOBALS['wpdb']->engine = 'InnoDB';
        $this->assertTrue($this->replace($body)['ok']);
    }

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
}

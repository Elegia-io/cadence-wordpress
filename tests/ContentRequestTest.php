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
        $this->assertSame([], $r['report']['placed'] ?? null, $r['reason'] ?? '');
    }
}

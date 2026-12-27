<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class LinkRequestTest extends TestCase {
    private const SIGN = "\0sign";

    protected function setUp(): void {
        WpStub::reset();
    }

    private function link(array $plan, ?array $post_types = null,
                          ?string $key_id = CadenceAttest::KEY_ID,
                          $attestation = self::SIGN): array {
        return CadenceLinkRequest::run(
            $plan,
            $post_types,
            $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::link_header($plan, $key_id)
                : $attestation
        );
    }

    private function plan(array $over = []): array {
        return array_merge([
            'trid' => 5,
            'create_group' => false,
            'source' => ['post_id' => 1, 'language_code' => 'en',
                         'element_type' => 'post_page', 'source_language_code' => null],
            'translations' => [
                ['post_id' => 2, 'language_code' => 'de',
                 'element_type' => 'post_page', 'source_language_code' => 'en'],
            ],
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
        ], $over);
    }

    private function ours(int ...$ids): void {
        foreach ($ids as $id) {
            WpStub::cadence_published($id);
        }
    }

    public function test_a_plan_disagreeing_with_the_sites_own_group_writes_nothing(): void {
        WpStub::add_post(1, 'page', 'en', 5);
        WpStub::add_post(2, 'page', 'de', 9);   // the site says 9, the plan says 5
        $this->ours(1, 2);
        $r = $this->link($this->plan(), null);
        $this->assertFalse($r['ok']);
        $this->assertSame('group_disagreement', $r['code']);
        $this->assertStringNotContainsString('9', $r['reason']);
        $this->assertSame([], WpStub::$writes);
    }

    // CLIENT SEPARATION: a refusal must not name a post the key cannot read.
    public function test_a_refusal_counts_and_never_names_a_post_the_key_cannot_read(): void {
        WpStub::add_post(1, 'page', 'en', 9);
        WpStub::add_post(2, 'page', 'de', null);
        WpStub::add_post(777, 'page', 'fr', 9);   // another tenant's, or a human's
        $this->ours(1, 2);
        $r = $this->link($this->plan(['create_group' => true, 'trid' => null]), null);
        $this->assertSame('already_grouped', $r['code']);
        $this->assertStringNotContainsString('777', $r['reason']);
        $this->assertStringContainsString('1 post this key cannot read', $r['reason']);
    }
}

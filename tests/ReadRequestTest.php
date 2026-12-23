<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ReadRequestTest extends TestCase {
    private const SIGN = "\0sign";

    private const ID = 11;

    protected function setUp(): void {
        WpStub::reset();
    }

    private function post(array $over = [], array $meta = []): void {
        WpStub::$posts[self::ID] = array_merge([
            'post_type' => 'post', 'status' => 'publish', 'post_status' => 'publish',
            'language' => 'en', 'trid' => 5,
            'post_title' => 'The title', 'post_content' => '<p>The body.</p>',
            'post_name' => 'the-title', 'post_excerpt' => 'An excerpt.', 'post_password' => '',
        ], $over);
        foreach ([12 => 'it', 13 => 'de', 14 => 'fr'] as $id => $lang) {
            WpStub::$posts[$id] = ['post_type' => 'post', 'status' => 'draft', 'language' => $lang,
                                   'trid' => 5, 'post_title' => 'T ' . $lang, 'post_content' => ''];
        }
        WpStub::$meta[12] = [CadenceContentRequest::META => 'piece-1-it',
                             CadenceContentRequest::KEY_META => CadenceAttest::KEY_ID];
        WpStub::$meta[13] = [CadenceContentRequest::META => 'piece-9-de',
                             CadenceContentRequest::KEY_META => 'ca11ab1e0000key2'];
        WpStub::$meta[self::ID] = array_merge([
            CadenceContentRequest::META     => 'piece-1',
            CadenceContentRequest::KEY_META => CadenceAttest::KEY_ID,
            CadenceReadRequest::SEO_META['seo_title']       => 'SEO title',
            CadenceReadRequest::SEO_META['seo_description'] => 'SEO description',
        ], $meta);
    }

    private function read(array $body = [], ?string $key_id = CadenceAttest::KEY_ID,
                          $attestation = self::SIGN, ?array $post_types = null): array {
        $body = array_merge(['link' => 'https://example.test/?p=' . self::ID,
                             'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at()], $body);
        return CadenceReadRequest::run($body, $post_types, $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::header('/content/read', $body, $key_id)
                : $attestation);
    }

    public function test_another_keys_post_is_refused(): void {
        $this->post([], [CadenceContentRequest::KEY_META => 'ca11ab1e0000key2']);
        $r = $this->read();
        $this->assertFalse($r['ok']);
        $this->assertSame('post_out_of_scope', $r['code']);
        $this->assertArrayNotHasKey('report', $r);
    }
}

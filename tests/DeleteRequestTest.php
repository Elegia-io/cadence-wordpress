<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

use PHPUnit\Framework\Attributes\DataProvider;

final class DeleteRequestTest extends TestCase {
    private const SIGN = "\0sign";

    private const ID = 31;

    protected function setUp(): void {
        WpStub::reset();
        WpStub::$posts[self::ID] = ['post_type' => 'post', 'post_status' => 'draft', 'language' => 'en',
                                    'trid' => null, 'post_title' => 'T', 'post_content' => 'C'];
        WpStub::$meta[self::ID] = [CadenceContentRequest::META => 'piece-1',
                                   CadenceContentRequest::KEY_META => CadenceAttest::KEY_ID,
                                   CadenceContentRequest::CREATED_META => (string) self::ID];
    }

    private function body(array $over = []): array {
        return array_merge(['piece_id' => 'piece-1', 'post_id' => self::ID, 'site' => 'example.test',
                            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z')], $over);
    }

    private function delete(array $body, ?string $key_id = CadenceAttest::KEY_ID,
                            $attestation = self::SIGN, ?array $post_types = null): array {
        return CadenceDeleteRequest::run($body, $post_types, $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::header('/content/delete',
                    CadenceAttest::fields('/content/delete', $body), $key_id)
                : $attestation);
    }

    private function assertRefused(string $code, array $r): void {
        $this->assertFalse($r['ok']);
        $this->assertSame($code, $r['code'], $r['reason'] ?? '');
        $this->assertSame([], WpStub::$trashed, 'a refusal trashed a post');
        $this->assertArrayHasKey($code, CadenceRestRoute::STATUS);
        $this->assertContains($code, CadenceDeleteRequest::REFUSAL_CODES);
    }

    public static function not_drafts(): array {
        return ['published' => ['publish'], 'scheduled' => ['future'],
                'pending' => ['pending'], 'private' => ['private']];
    }

    #[DataProvider('not_drafts')]
    public function test_a_post_that_is_not_a_draft_is_refused(string $status): void {
        WpStub::$posts[self::ID]['post_status'] = $status;
        $r = $this->delete($this->body());
        $this->assertRefused('delete_not_draft', $r);
        $this->assertStringContainsString('`' . $status . '`', $r['reason']);
        $this->assertSame($status, WpStub::$posts[self::ID]['post_status']);
    }

    /** HARM: a delete already served before the update is served again after it. */
    public function test_a_request_spent_under_the_earlier_row_name_stays_spent(): void {
        $body = $this->body();
        $call = static fn (string $method, ...$args) =>
            (new ReflectionMethod(CadenceAttestation::class, $method))->invoke(null, ...$args);
        $material = $call('material', '/content/delete', CadenceAttest::fields('/content/delete', $body));
        WpStub::$options[CadenceAttestation::SPENT_PREFIX . bin2hex($call('digest', $material))]
            = (string) (time() + 300);
        $this->assertRefused(CadenceAttestation::SPENT_CODE, $this->delete($body));
    }

    public function test_a_post_the_connector_never_touched_is_refused(): void {
        WpStub::$meta[self::ID] = [];
        $this->assertRefused('post_out_of_scope', $this->delete($this->body()));
    }
}

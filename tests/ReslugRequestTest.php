<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReslugRequestTest extends TestCase {
    private const SIGN = "\0sign";

    private const ID = 21;

    protected function setUp(): void {
        WpStub::reset();
        WpStub::$posts[self::ID] = ['post_type' => 'post', 'status' => 'publish', 'language' => 'en',
                                    'trid' => null, 'post_title' => 'T', 'post_content' => 'C',
                                    'post_name' => 'old-slug'];
        WpStub::$meta[self::ID] = [CadenceContentRequest::META => 'piece-1',
                                   CadenceContentRequest::KEY_META => CadenceAttest::KEY_ID];
    }

    private function body(array $over = []): array {
        return array_merge(['piece_id' => 'piece-1', 'post_id' => self::ID, 'old_slug' => 'old-slug',
                            'slug' => 'new-slug', 'overwrite_adopted' => true, 'site' => 'example.test',
                            'issued_at' => gmdate('Y-m-d\TH:i:s\Z')], $over);
    }

    private function reslug(array $body, ?string $key_id = CadenceAttest::KEY_ID,
                            $attestation = self::SIGN, ?array $post_types = null): array {
        return CadenceReslugRequest::run($body, $post_types, $key_id,
            $attestation === self::SIGN
                ? CadenceAttest::header('/content/reslug',
                    CadenceAttest::fields('/content/reslug', $body), $key_id)
                : $attestation);
    }

    public function test_a_confirmation_that_says_false_is_refused(): void {
        $r = $this->reslug($this->body(['overwrite_adopted' => false]));
        $this->assertSame('post_adopted', $r['code']);
        $this->assertSame([], WpStub::$updated);
    }

    #[DataProvider('unreached')]
    public function test_a_post_this_key_does_not_reach_answers_one_refusal(callable $arrange): void {
        [$over, $post_types] = $arrange();
        $body = $this->body($over);
        $r = $this->reslug($body, CadenceAttest::KEY_ID, self::SIGN, $post_types);
        $this->assertSame(['ok' => false, 'code' => 'post_out_of_scope',
                           'reason' => CadenceReplaceRequest::OUT_OF_SCOPE_REASON], $r);
        $this->assertStringNotContainsString((string) $body['post_id'], $r['reason']);
        $this->assertSame([], WpStub::$updated);
    }

    public static function unreached(): array {
        return [
            'another key\'s post' => [function () {
                WpStub::$meta[self::ID][CadenceContentRequest::KEY_META] = 'ca11ab1e0000key2';
                return [[], null];
            }],
        ];
    }
}

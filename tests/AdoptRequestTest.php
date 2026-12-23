<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

use PHPUnit\Framework\Attributes\DataProvider;

final class AdoptRequestTest extends TestCase {
    private const SIGN = "\0sign";

    private const KEY = CadenceAttest::KEY_ID;

    protected function setUp(): void {
        WpStub::reset();
        WpStub::$post_types[] = 'product';
        self::post(41);
    }

    private static function body(array $over = []): array {
        return array_merge(['piece_id' => 'piece-new', 'post_id' => 41, 'language' => 'en',
                            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at()], $over);
    }

    private static function post(int $id, array $over = []): void {
        $status = $over['status'] ?? 'draft';
        WpStub::add_post($id, $over['type'] ?? 'post', $over['language'] ?? 'en',
                         array_key_exists('trid', $over) ? $over['trid'] : 500 + $id,
                         $over['wpml_knows'] ?? true, $status);
        WpStub::$posts[$id]['post_status']   = $status;
        WpStub::$posts[$id]['post_title']    = $over['title'] ?? 'A title';
        WpStub::$posts[$id]['post_content']  = $over['content'] ?? 'Some text';
        WpStub::$posts[$id]['post_password'] = $over['password'] ?? '';
    }

    private static function adopt(array $body, ?array $types = ['post'], ?string $key = self::KEY,
                                  $attestation = self::SIGN): array {
        return CadenceAdoptRequest::run($body, $types, $key, $attestation === self::SIGN
            ? CadenceAttest::header('/adopt', CadenceAttest::fields('/adopt', $body), $key)
            : $attestation);
    }

    public static function rows(): array {
        return [
            'row 11: another key made it' => [static function (): void {
                                                  WpStub::$meta[41] = ['_cadence_external_id' => 'piece-new',
                                                      '_cadence_key' => 'someoneelse00key']; },
                                              ['post'], [], 'adopt_post_out_of_scope'],
        ];
    }

    #[DataProvider('rows')]
    public function test_each_row_refuses_its_shape_and_its_twin_passes(callable $arrange, ?array $types,
                                                                          array $over, string $want): void {
        $arrange();
        $r = self::adopt(self::body($over), $types);
        $this->assertSame($want, ($r['ok'] ?? false) === true ? 'ok' : ($r['code'] ?? '?'),
            $r['reason'] ?? '');
        if ($want !== 'ok') {
            $this->assertSame([], WpStub::$meta_added, 'a refusal wrote');
        }
        $this->assertSame([], array_filter(array_keys(WpStub::$options),
            static fn ($k) => str_starts_with($k, 'cadence_adopt_')), 'a claim was left behind');
    }
}

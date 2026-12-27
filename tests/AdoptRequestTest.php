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

    // PERMISSIONS: a page is adopted only on an administrator's own offer, which a copy of the page does not carry.
    public function test_a_page_is_adopted_only_while_an_administrator_offers_it(): void {
        $refused = static fn (array $r): bool => $r['ok'] === false && $r['code'] === 'adopt_post_out_of_scope';
        self::post(41, ['type' => 'page']);
        self::post(42, ['type' => 'page']);
        try {
            CadenceAdmin::handle_offer('edit.php', CadenceAdmin::OFFER, [41]);
            $this->fail('a user without manage_options offered a page');
        } catch (CadenceTestDied $e) {
        }
        $this->assertTrue($refused(self::adopt(self::body(), ['page'])));

        WpStub::$capabilities['manage_options'] = [null];
        CadenceAdmin::handle_offer('edit.php', CadenceAdmin::OFFER, [41]);
        WpStub::$meta[42] = WpStub::$meta[41];
        $this->assertTrue($refused(self::adopt(self::body(['post_id' => 42]), ['page'])), 'a copied offer counted');
        CadenceAdmin::handle_offer('edit.php', CadenceAdmin::WITHDRAW, [41]);
        $this->assertTrue($refused(self::adopt(self::body(['piece_id' => 'piece-2']), ['page'])));

        CadenceAdmin::handle_offer('edit.php', CadenceAdmin::OFFER, [41]);
        $r = self::adopt(self::body(['piece_id' => 'piece-3']), ['page']);
        $this->assertTrue($r['ok'], $r['reason'] ?? '');
        // WRONG CORE RESULT: a retry after a lost reply must not be told that its own page was never adopted.
        CadenceAdmin::handle_offer('edit.php', CadenceAdmin::WITHDRAW, [41]);
        $this->assertSame('adopt_repeat', self::adopt(self::body(['piece_id' => 'piece-3']), ['page'])['code'] ?? null);
    }

    // CLIENT SEPARATION: busy on another key's in-flight adoption would tell this key about it.
    public function test_a_post_claimed_by_another_key_is_out_of_scope_and_by_its_own_key_busy(): void {
        foreach (['someoneelse00key' => 'adopt_post_out_of_scope', self::KEY => 'adopt_busy'] as $holder => $want) {
            $this->setUp();
            $second = null;
            // The holder's second claim: it holds post 41 and has written no row yet.
            WpStub::$on_claim = static function () use (&$second): void {
                WpStub::$on_claim = static function () use (&$second): void {
                    $second = self::adopt(self::body(['piece_id' => 'piece-second']));
                };
            };
            $first = self::adopt(self::body(), ['post'], (string) $holder);
            $this->assertTrue($first['ok'], $first['reason'] ?? '');
            $this->assertSame($want, $second['code'] ?? '?', "claim held by $holder");

            // The same pair, the holder finishing before the claim: the re-check under it.
            $this->setUp();
            WpStub::$on_claim = static function () use (&$first, $holder): void {
                $first = self::adopt(self::body(), ['post'], (string) $holder);
            };
            $second = self::adopt(self::body(['piece_id' => 'piece-second']));
            $this->assertTrue($first['ok'], $first['reason'] ?? '');
            $this->assertSame($want, $second['code'] ?? '?', "post adopted by $holder");
        }
    }
}

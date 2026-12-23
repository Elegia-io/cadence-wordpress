<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AttestationTest extends TestCase {
    private const KEY = 'ca11ab1e0000key2';

    protected function setUp(): void {
        WpStub::reset();
        CadenceAttest::install(self::KEY);
    }

    private function signed(string $route, array $fields, ?string $kid = null): string {
        return CadenceAttest::header($route, $fields, self::KEY, $kid);
    }

    private function content_fields(array $over = []): array {
        return $over + ['piece_id' => 'p-1', 'language' => 'en-gb', 'post_type' => 'post',
                        'status' => 'draft', 'title' => 'T', 'content' => 'C',
                        'site' => 'example.test', 'issued_at' => '2026-09-24T12:00:00Z'];
    }

    public function test_the_exemption_covers_an_absent_header_and_nothing_else(): void {
        CadenceKey::set_unsigned_ok(self::KEY, true, 3);
        $fields = $this->content_fields();

        $absent = CadenceAttestation::verify(null, '/content', $fields, self::KEY);
        $this->assertTrue($absent['ok']);
        $this->assertSame('exempt', $absent['attestation']);
        $this->assertArrayNotHasKey('kid', $absent);

        $good = CadenceAttestation::verify($this->signed('/content', $fields), '/content',
                                           $fields, self::KEY);
        $this->assertTrue($good['ok']);
        $this->assertSame('verified', $good['attestation'],
            'an exempt key reported `exempt` for a signature that actually verified');
        $this->assertSame(CadenceAttest::KID, $good['kid']);

        $signature = CadenceAttest::sign(CadenceAttestation::material('/content', $fields));
        foreach ([['v1 not-a-kid xxx', 'malformed'],
                  [$this->signed('/content', $this->content_fields(['title' => 'X'])), 'mismatch'],
                  ['v1 ffffffffffffffff ' . $signature, 'unknown_kid']] as [$h, $branch]) {
            $r = CadenceAttestation::verify($h, '/content', $fields, self::KEY);
            $this->assertFalse($r['ok'],
                'the exemption let a ' . $branch . ' header through, so the flag skips verification');
            $this->assertSame($branch, $r['branch']);
        }
    }

    public function test_one_tenants_public_key_does_not_verify_anothers_request(): void {
        $other = 'ca11ab1e0000key3';
        $pair = sodium_crypto_sign_keypair();
        CadenceAttest::install($other);
        $this->assertTrue(CadenceKey::add_verify_key($other, 'cccccccccccccccc',
            base64_encode(sodium_crypto_sign_publickey($pair))));
        $fields = $this->content_fields();

        $header = 'v1 cccccccccccccccc ' . CadenceAttest::sign(CadenceAttestation::material('/content', $fields),
                                                                sodium_crypto_sign_secretkey($pair));
        $r = CadenceAttestation::verify($header, '/content', $fields, self::KEY);

        $this->assertFalse($r['ok'], 'a key on another tenant\'s record verified this request');
        $this->assertSame('unknown_kid', $r['branch']);
        $this->assertTrue(CadenceAttestation::verify($header, '/content', $fields, $other)['ok']);
    }

    public function test_an_unattested_publish_is_refused_before_the_site_is_read(): void {
        $r = CadenceContentRequest::run([
            'piece_id'  => 'p-1',
            'language'  => 'en',
            'post_type' => 'no_such_type_on_this_site',
            'status'    => 'draft',
            'title'     => 'T',
            'content'   => 'C',
            'site'      => 'example.test',
            'issued_at' => CadenceAttest::issued_at(),
            'declared'  => ['multilingual' => false],
        ], static fn (string $c): bool => true, ['post'], null, self::KEY, null);

        $this->assertFalse($r['ok'], 'an unattested publish was accepted');
        $this->assertSame('attestation_unverified', $r['code'],
            'a check that reads the site ran before the signature did');
        $this->assertStringContainsString('carried no ' . CadenceAttestation::HEADER
            . ' header at all', $r['reason'], 'the refusal did not name the absent branch');
        $this->assertSame([], WpStub::$inserted, 'an unattested publish reached wp_insert_post');
    }

    public function test_an_unattested_rewrite_is_refused_before_the_post_is_read(): void {
        $r = CadenceReplaceRequest::run([
            'piece_id' => 'p-1', 'post_id' => 4242,
            'revision' => 'sha256:whatever', 'title' => 'T', 'content' => 'C',
        ], null, self::KEY, null);

        $this->assertFalse($r['ok']);
        $this->assertSame('attestation_unverified', $r['code'],
            'the site was read before the signature was checked');
        $this->assertSame([], WpStub::$updated);
    }
}

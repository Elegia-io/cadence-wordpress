<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class KeyTest extends TestCase {
    protected function setUp(): void {
        WpStub::reset();
    }

    private function issue(array $caps = ['content.publish'], string $label = 'tenant-a',
                           $author = 7): array {
        $key = CadenceKey::issue($label, $caps, $author);
        $this->assertIsArray($key, is_string($key) ? $key : '');
        return $key;
    }

    public function test_one_tenants_key_does_not_authorise_under_anothers_id(): void {
        $a = $this->issue(['content.publish'], 'tenant-a');
        $b = $this->issue(['translation.link'], 'tenant-b');
        $this->assertNotSame($a['id'], $b['id']);
        [, $a_secret] = explode('.', $a['secret'], 2);
        $this->assertFalse(CadenceKey::authorises($b['id'] . '.' . $a_secret, 'translation.link'),
            'one tenant\'s secret authorised under another tenant\'s id');
    }

    public function test_a_revoked_key_authorises_nothing(): void {
        $key = $this->issue(['content.publish']);
        $this->assertTrue(CadenceKey::revoke($key['id']));
        $this->assertFalse(CadenceKey::authorises($key['secret'], 'content.publish'));
        $this->assertFalse(CadenceKey::revoke($key['id']), 'revoking twice reported a second withdrawal');
        $this->assertSame('tenant-a', CadenceKey::all()[$key['id']]['label'],
            'the record vanished, so nothing records that this tenant ever had a key');
    }
}

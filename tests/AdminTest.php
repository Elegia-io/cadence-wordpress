<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AdminTest extends TestCase {
    protected function setUp(): void {
        WpStub::reset();
        $_POST = [];
        $_GET  = [];
    }

    public function test_handle_refuses_without_manage_options_before_any_write(): void {
        $_POST = ['label' => 'tenant-a', 'author' => '7', 'caps' => ['content.publish']];
        try {
            CadenceAdmin::handle();
            $this->fail('handle() did not refuse a request with no manage_options');
        } catch (CadenceTestDied $e) {
        }
        $this->assertSame([], CadenceKey::all(), 'a refused request still wrote a key');
    }

    // PERMISSIONS: one damaged record stopped the screen, so no key listed after it could be revoked.
    public function test_a_malformed_record_is_listed_and_revoked_like_the_keys_after_it(): void {
        WpStub::$capabilities['manage_options'] = [null];
        $bad = ['aa' => 'x', 'bb' => null, 'cc' => new stdClass(), 'dd' => [],
                'ee' => ['label' => 'e', 'hash' => 'h', 'revoked_at' => null]];
        WpStub::$options[CadenceKey::OPTION] = $bad;
        $good = CadenceKey::issue('tenant-a', ['content.publish'], 7);
        ob_start();
        CadenceAdmin::screen();
        $html = (string) ob_get_clean();
        foreach ([...array_keys($bad), $good['id']] as $id) {
            $this->assertStringContainsString('name="do" value="revoke"><input type="hidden" name="id" value="' . $id . '"', $html);
            $this->assertTrue(CadenceKey::revoke($id), $id);
            $this->assertNotNull(CadenceKey::all()[$id]['revoked_at'], $id);
        }
    }
}

<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class WpmlModeTest extends TestCase {
    protected function setUp(): void {
        WpStub::reset();
    }

    private static function multilingual(): array {
        return ['multilingual' => true, 'languages' => ['en']];
    }

    private function publish(array $declared): array {
        $body = [
            'piece_id'  => 'piece-1',
            'language'  => 'en',
            'declared'  => $declared,
            'post_type' => 'post',
            'status'    => 'draft',
            'title'     => 'The original',
            'content'   => '<p>Original body.</p>',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
        ];
        $r = CadenceContentRequest::run($body, static fn (string $c): bool => true, null, null,
            CadenceAttest::KEY_ID,
            CadenceAttest::header('/content', CadenceAttest::fields('/content', $body), CadenceAttest::KEY_ID));
        $GLOBALS['wpdb']->log = [];
        return $r;
    }

    private function replace(array $published): array {
        $body = [
            'piece_id' => 'piece-1',
            'post_id'  => $published['post_id'],
            'revision' => $published['revision'],
            'title'    => 'The rewrite',
            'content'  => '<p>Rewritten body.</p>',
            'overwrite_adopted' => true,
            'site'     => 'example.test',
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z'),
        ];
        return CadenceReplaceRequest::run($body, null, CadenceAttest::KEY_ID,
            CadenceAttest::header('/content/replace',
                CadenceAttest::fields('/content/replace', $body), CadenceAttest::KEY_ID));
    }

    public function test_a_rewrite_is_refused_while_translate_everything_is_on(): void {
        $published = $this->publish(self::multilingual());
        $this->assertTrue($published['ok'], $published['reason'] ?? '');
        WpStub::$wpml_translate_everything = true;

        $r = $this->replace($published);

        $this->assertFalse($r['ok']);
        $this->assertSame('wpml_translate_everything_on', $r['code']);
        $this->assertSame([], WpStub::$updated, 'the post was rewritten');
        $this->assertSame([], $GLOBALS['wpdb']->log, 'a transaction was opened');
    }
}

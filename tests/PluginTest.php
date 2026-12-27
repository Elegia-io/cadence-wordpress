<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase {
    private array $route;
    private array $routes = [];

    protected function setUp(): void {
        WpStub::reset();
        require_once dirname(__DIR__) . '/cadence-connector.php';
        WpHooks::$routes = [];
        WpHooks::fire('rest_api_init');

        foreach (WpHooks::$routes as [$namespace, $path, $args]) {
            $this->assertSame('cadence/v1', $namespace, $path);
            $this->routes[$path] = $args;
        }
        $this->assertSame(['/translation-group', '/content', '/content/replace', '/content/read',
                           '/content/reslug', '/content/delete',
                           '/adopt/preview', '/adopt',
                           '/adopt/release/preview', '/adopt/release'],
            array_keys($this->routes));
        $this->route = ['cadence/v1', '/translation-group', $this->routes['/translation-group']];
    }

    public function test_the_content_route_takes_only_a_publishing_key(): void {
        $permit = $this->routes['/content']['permission_callback'];
        $this->assertIsCallable($permit);
        $body = ['piece_id' => 'x', 'post_type' => 'page', 'status' => 'draft'];

        $this->assertFalse($permit(new WP_REST_Request($body, WP_REST_Request::NO_KEY)),
            'no key at all was let through');

        $linker = CadenceKey::issue('tenant-a', ['translation.link'], 7);
        $this->assertFalse($permit(new WP_REST_Request($body, $this->key($linker))),
            'a key for linking translations was allowed to publish content');

        $publisher = CadenceKey::issue('tenant-b', ['content.publish'], 7);
        $this->assertTrue($permit(new WP_REST_Request($body, $this->key($publisher))));
    }

    private function key(array $issued): array {
        CadenceKey::set_unsigned_ok($issued['id'], true, 1);
        return [strtolower(CadenceKey::HEADER) => $issued['secret']];
    }

    private function signed_rewrite(array $issued, array $body, int $issued_at = 0): array {
        $body += ['overwrite_adopted' => true, 'site' => CadenceAttestation::site(),
                  'issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - $issued_at)];
        return [$body, $this->key($issued) + [strtolower(CadenceAttestation::HEADER) =>
            CadenceAttest::header('/content/replace',
                CadenceAttest::fields('/content/replace', $body), $issued['id'])]];
    }

    public function test_one_tenants_key_cannot_replace_another_tenants_post(): void {
        $a = CadenceKey::issue('tenant-a', ['content.publish', 'content.replace'], 7);
        $b = CadenceKey::issue('tenant-b', ['content.publish', 'content.replace'], 7);
        $this->assertIsArray($a, is_string($a) ? $a : '');
        $this->assertIsArray($b, is_string($b) ? $b : '');

        $made = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'piece-a', 'post_type' => 'post', 'status' => 'draft',
            'title' => "A's title", 'content' => "<p>A's body.</p>", 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $this->key($a)));
        $this->assertSame(201, $made->get_status(), (string) ($made->get_data()['reason'] ?? ''));
        $mine = $made->get_data()['post_id'];

        $replace = $this->routes['/content/replace'];
        [$rewrite, $headers] = $this->signed_rewrite($b, ['piece_id' => 'piece-a', 'post_id' => $mine,
                    'revision' => $made->get_data()['revision'],
                    'title' => 'B took it', 'content' => '<p>B body.</p>']);

        $this->assertTrue(($replace['permission_callback'])(new WP_REST_Request($rewrite, $this->key($b))));
        $refused = ($replace['callback'])(new WP_REST_Request($rewrite, $headers));
        $this->assertSame(403, $refused->get_status(), (string) ($refused->get_data()['reason'] ?? ''));
        $this->assertSame('post_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$updated, "a second tenant's key rewrote the post anyway");
        $this->assertSame("A's title", WpStub::$posts[$mine]['post_title']);

        [$rewrite, $mine_headers] = $this->signed_rewrite($a, $rewrite);
        $written = ($replace['callback'])(new WP_REST_Request($rewrite, $mine_headers));
        $this->assertSame(200, $written->get_status(), (string) ($written->get_data()['reason'] ?? ''));
        $this->assertSame('B took it', WpStub::$posts[$mine]['post_title']);
    }

    public function test_one_tenants_key_cannot_link_another_tenants_posts(): void {
        $a = $this->key(CadenceKey::issue('tenant-a', ['content.publish', 'translation.link'], 7));
        $b = $this->key(CadenceKey::issue('tenant-b', ['content.publish', 'translation.link'], 7));
        $publish = $this->routes['/content']['callback'];
        $ids = [];
        foreach (['en' => 'piece-en', 'de' => 'piece-de'] as $language => $piece) {
            $made = $publish(new WP_REST_Request([
                'piece_id' => $piece, 'post_type' => 'post', 'status' => 'draft',
                'title' => 'T-' . $language, 'content' => 'C', 'language' => $language,
                'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                'declared' => ['multilingual' => true, 'languages' => ['en', 'de']]], $a));
            $this->assertSame(201, $made->get_status(), $language);
            $ids[$language] = $made->get_data()['post_id'];
        }
        $plan = ['piece_id' => 'piece-en', 'trid' => null, 'create_group' => true,
                 'source' => ['post_id' => $ids['en'], 'language_code' => 'en',
                              'element_type' => 'post_post', 'source_language_code' => null],
                 'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                 'translations' => [['post_id' => $ids['de'], 'language_code' => 'de',
                                     'element_type' => 'post_post', 'source_language_code' => 'en']]];
        $link = $this->route[2]['callback'];

        WpStub::$writes = [];

        $this->assertTrue(($this->route[2]['permission_callback'])(new WP_REST_Request($plan, $b)));
        $refused = $link(new WP_REST_Request($plan, $b));
        $this->assertSame(403, $refused->get_status());
        $this->assertSame('post_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$writes, "a second tenant's key linked these posts anyway");

        $linked = $link(new WP_REST_Request(['issued_at' => CadenceAttest::issued_at()] + $plan, $a));
        $this->assertSame(200, $linked->get_status(), (string) ($linked->get_data()['reason'] ?? ''));
        $this->assertSame(2, $linked->get_data()['written']);
        $this->assertCount(2, WpStub::$writes);
    }
}

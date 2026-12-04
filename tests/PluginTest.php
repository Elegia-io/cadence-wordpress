<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * WHAT THE PLUGIN FILE REGISTERS, not what it looks like it registers.
 *
 * The classes either side of this are covered by their own tests and could
 * both be perfect while the route is wired to the wrong callback, hooked to
 * nothing, or -- the one that matters -- registered with a permission callback
 * that returns true. So this loads the real entry file and interrogates the
 * registration it produced.
 */
final class PluginTest extends TestCase {

    private array $route;
    private array $routes = [];

    protected function setUp(): void {
        WpStub::reset();
        // The file cannot be loaded fresh per test -- PHP will not re-declare
        // what it already has -- so it is included once and the hook it
        // registered is re-fired here. $actions is deliberately NOT cleared:
        // clearing it leaves nothing to fire from the second test onwards, and
        // every assertion below would then be made about an empty list.
        require_once dirname(__DIR__) . '/cadence-connector.php';
        WpHooks::$routes = [];
        WpHooks::fire('rest_api_init');

        foreach (WpHooks::$routes as [$namespace, $path, $args]) {
            $this->assertSame('cadence/v1', $namespace, $path);
            $this->routes[$path] = $args;
        }
        // Named, not indexed: a test reading `$routes[0]` starts asserting
        // about a different endpoint the day one is registered above it, and
        // still passes while doing so.
        $this->assertSame(['/translation-group', '/content', '/content/replace', '/content/read',
                           '/content/reslug', '/content/delete',
                           '/adopt/preview', '/adopt',
                           '/adopt/release/preview', '/adopt/release'],
            array_keys($this->routes));
        $this->route = ['cadence/v1', '/translation-group', $this->routes['/translation-group']];
    }

    /**
     * ADOPTING IS ITS OWN CAPABILITY. A key carrying the other three grants
     * reaches neither adopt route; a key carrying this one reaches both.
     */
    public function test_the_route_takes_only_an_adopting_key(): void {
        $others = CadenceKey::issue('tenant-a', ['content.publish', 'content.replace', 'translation.link'], 7);
        $adopter = CadenceKey::issue('tenant-b', ['content.adopt'], 7);
        foreach (['/adopt', '/adopt/preview', '/adopt/release', '/adopt/release/preview'] as $path) {
            $permit = $this->routes[$path]['permission_callback'];
            $this->assertSame('POST', $this->routes[$path]['methods']);
            $this->assertFalse($permit(new WP_REST_Request(['post_id' => 41], WP_REST_Request::NO_KEY)), $path);
            $this->assertFalse($permit(new WP_REST_Request(['post_id' => 41], $this->key($others))),
                $path . ' let in a key without content.adopt');
            $this->assertTrue($permit(new WP_REST_Request(['post_id' => 41], $this->key($adopter))), $path);
        }
    }

    /** DELETING A DRAFT takes `content.publish`, the grant that created it, and refuses a body without ids. */
    public function test_the_delete_route_takes_a_publishing_key(): void {
        $other = CadenceKey::issue('tenant-a', ['content.replace', 'translation.link', 'content.adopt'], 7);
        $publisher = CadenceKey::issue('tenant-b', ['content.publish'], 7);
        $permit = $this->routes['/content/delete']['permission_callback'];
        $this->assertSame('POST', $this->routes['/content/delete']['methods']);
        $this->assertFalse($permit(new WP_REST_Request(['post_id' => 41], WP_REST_Request::NO_KEY)));
        $this->assertFalse($permit(new WP_REST_Request(['post_id' => 41], $this->key($other))));
        $this->assertTrue($permit(new WP_REST_Request(['post_id' => 41], $this->key($publisher))));
        $r = ($this->routes['/content/delete']['callback'])(new WP_REST_Request(null));
        $this->assertSame(400, $r->get_status());
        $this->assertSame('bad_delete', $r->get_data()['code']);
    }

    /** The route hands the body to the adopt code and answers its status. */
    public function test_the_adopt_route_refuses_a_body_it_cannot_read(): void {
        foreach (['/adopt' => 'bad_adoption', '/adopt/preview' => 'bad_adoption',
                  '/adopt/release' => 'bad_release', '/adopt/release/preview' => 'bad_release'] as $path => $code) {
            $r = ($this->routes[$path]['callback'])(new WP_REST_Request(null));
            $this->assertSame(400, $r->get_status(), $path);
            $this->assertSame($code, $r->get_data()['code'], $path);
        }
    }

    public function test_registers_its_routes_under_its_own_namespace_as_post(): void {
        $this->assertSame('POST', $this->routes['/translation-group']['methods']);
        $this->assertSame('POST', $this->routes['/content']['methods']);
        $this->assertSame('POST', $this->routes['/content/replace']['methods']);
    }

    /**
     * REPLACING IS ITS OWN ROUTE, AND ITS OWN CAPABILITY. The content route is
     * authorised on `content.publish`; that grants nothing here, because a key
     * that may create must not silently also be able to overwrite -- creating
     * writes a post nobody has seen, and replacing destroys text a human may
     * have hand-edited since. A caller that needs both holds both.
     */
    public function test_the_replace_route_takes_only_a_replace_capable_key(): void {
        $permit = $this->routes['/content/replace']['permission_callback'];
        $this->assertIsCallable($permit);
        $this->assertNotSame('__return_true', $permit);
        $this->assertFalse($permit(new WP_REST_Request(null)));

        $publisher = CadenceKey::issue('tenant-a', ['content.publish'], 7);
        $this->assertFalse($permit(new WP_REST_Request(['post_id' => 41], $this->key($publisher))),
            'a key that may only create was allowed to rewrite');

        $replacer = CadenceKey::issue('tenant-b', ['content.replace'], 7);
        $this->assertTrue($permit(new WP_REST_Request(['post_id' => 41], $this->key($replacer))));
    }

    /**
     * READING IS ASKED OF THE KEY THAT MAY REWRITE, and no other: an adopting
     * key, or one that may only create, reads nothing.
     */
    public function test_the_read_route_takes_only_a_replace_capable_key(): void {
        $permit = $this->routes['/content/read']['permission_callback'];
        $this->assertSame('POST', $this->routes['/content/read']['methods']);
        $this->assertFalse($permit(new WP_REST_Request(null)));
        foreach ([['content.adopt'], ['content.publish', 'translation.link']] as $i => $caps) {
            $other = CadenceKey::issue('tenant-' . $i, $caps, 7);
            $this->assertFalse($permit(new WP_REST_Request(['link' => 'x'], $this->key($other))),
                implode(',', $caps) . ' was allowed to read');
        }
        $replacer = CadenceKey::issue('tenant-r', ['content.replace'], 7);
        $this->assertTrue($permit(new WP_REST_Request(['link' => 'x'], $this->key($replacer))));
    }

    public function test_the_reslug_route_takes_only_a_replace_capable_key(): void {
        $permit = $this->routes['/content/reslug']['permission_callback'];
        $this->assertSame('POST', $this->routes['/content/reslug']['methods']);
        $this->assertFalse($permit(new WP_REST_Request(null)));
        $other = CadenceKey::issue('tenant-a', ['content.publish', 'content.adopt', 'translation.link'], 7);
        $this->assertFalse($permit(new WP_REST_Request(['post_id' => 41], $this->key($other))));
        $replacer = CadenceKey::issue('tenant-r', ['content.replace'], 7);
        $this->assertTrue($permit(new WP_REST_Request(['post_id' => 41], $this->key($replacer))));
        $r = ($this->routes['/content/reslug']['callback'])(new WP_REST_Request(null));
        $this->assertSame(400, $r->get_status());
        $this->assertSame('bad_reslug', $r->get_data()['code']);
    }

    public function test_the_read_route_refuses_a_body_it_cannot_read(): void {
        $r = ($this->routes['/content/read']['callback'])(new WP_REST_Request(null));
        $this->assertSame(400, $r->get_status());
        $this->assertSame('bad_read', $r->get_data()['code']);
    }

    /**
     * THE ROUTE REWRITES ONCE. Sent a second time -- the shape a lost response
     * produces -- it is refused with the status that tells the caller to
     * re-read the site rather than to keep sending.
     */
    #[Group('wpml')]
    public function test_the_replace_route_rewrites_once_and_refuses_the_replay(): void {
        $k = CadenceKey::issue('tenant-r', ['content.publish', 'content.replace'], 7);
        $made = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'p-1', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $this->key($k)));
        [$body, $headers] = $this->signed_rewrite($k, ['piece_id' => 'p-1',
                 'post_id' => $made->get_data()['post_id'],
                 'revision' => $made->get_data()['revision'],
                 'title' => 'T2', 'content' => 'C2']);

        $call = $this->routes['/content/replace']['callback'];
        $done = $call(new WP_REST_Request($body, $headers));
        $this->assertSame(200, $done->get_status());
        $this->assertFalse($done->get_data()['created']);
        $this->assertNotSame($body['revision'], $done->get_data()['revision']);
        $this->assertCount(1, WpStub::$updated);

        // A FRESH CONFIRMATION over the same text, so what refuses is the
        // revision, not the spent record of the first one.
        unset($body['overwrite_adopted'], $body['site'], $body['issued_at']);
        [$body, $headers] = $this->signed_rewrite($k, $body, 1);
        $replay = $call(new WP_REST_Request($body, $headers));
        $this->assertSame(409, $replay->get_status());
        $this->assertSame('revision_mismatch', $replay->get_data()['code']);
        $this->assertCount(1, WpStub::$updated, 'the replay rewrote the post again');
    }

    public function test_the_replace_route_refuses_a_body_it_cannot_read(): void {
        $r = ($this->routes['/content/replace']['callback'])(new WP_REST_Request(null));
        $this->assertSame(400, $r->get_status());
        $this->assertSame('bad_replacement', $r->get_data()['code']);
        $this->assertSame([], WpStub::$updated);
    }

    /**
     * THE CONTENT ROUTE IS AUTHORISED BY A KEY SCOPED TO PUBLISHING, and the
     * linker's key does not open it.
     *
     * The two capabilities are separate for the reason the whole scheme exists:
     * a credential is worth what its widest grant is worth, and a key held by a
     * caller that only ever publishes should not also be able to rearrange
     * the site's translation groups.
     */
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

    /**
     * THE ROUTE PASSES THE PRESENTING KEY'S BYLINE TO THE INSERT.
     *
     * Asserted at the route: the handler can fill `post_author` perfectly from
     * an argument the route never passes it, and every handler test still
     * passes while every post the connector creates has no author.
     */
    #[Group('wpml')]
    public function test_the_content_route_gives_the_post_the_keys_byline(): void {
        WpStub::$users = [7 => 'A Real Person', 9 => 'Another Person'];
        $key = CadenceKey::issue('tenant-b', ['content.publish'], 9);
        $this->assertIsArray($key, is_string($key) ? $key : '');
        $body = ['piece_id' => 'p-3', 'post_type' => 'post', 'status' => 'draft',
                 'title' => 'T', 'content' => 'C', 'language' => 'en',
                 'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                 'declared' => ['multilingual' => true, 'languages' => ['en']]];

        $made = ($this->routes['/content']['callback'])(new WP_REST_Request($body, $this->key($key)));

        $this->assertSame(201, $made->get_status());
        $this->assertSame(9, WpStub::$inserted[0]['post_author'] ?? null);
    }

    /** The header, spelled as it travels on the wire. */
    private function key(array $issued): array {
        // WITH THE UNSIGNED-PUBLISH EXEMPTION, because this file is about the
        // routing -- which callback, which capability, which status -- and a
        // key freshly issued by `CadenceKey::issue` carries no attestation
        // public key, so every request through it would be refused
        // `no_public_key` before reaching the thing under test. The tests that
        // are about the signature are in `AttestationTest`, and the ones here
        // that send a header pass it explicitly beside this.
        CadenceKey::set_unsigned_ok($issued['id'], true, 1);
        return [strtolower(CadenceKey::HEADER) => $issued['secret']];
    }

    /**
     * A rewrite as the sending service sends one: the client's confirmation in
     * the body and the whole body signed. `/content/replace` takes no
     * unsigned-publish exemption, so `key()` alone no longer reaches it.
     *
     * @return array{0: array, 1: array} the body and its headers
     */
    private function signed_rewrite(array $issued, array $body, int $issued_at = 0): array {
        $body += ['overwrite_adopted' => true, 'site' => CadenceAttestation::site(),
                  'issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - $issued_at)];
        return [$body, $this->key($issued) + [strtolower(CadenceAttestation::HEADER) =>
            CadenceAttest::header('/content/replace',
                CadenceAttest::fields('/content/replace', $body), $issued['id'])]];
    }

    #[Group('wpml')]
    public function test_the_content_route_creates_once_and_answers_201_then_200(): void {
        $call = $this->routes['/content']['callback'];
        $body = ['piece_id' => 'p-1', 'post_type' => 'post', 'status' => 'draft',
                 'title' => 'T', 'content' => 'C', 'language' => 'en',
                 'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                 'declared' => ['multilingual' => true, 'languages' => ['en']]];

        $made = $call(new WP_REST_Request($body));
        $this->assertSame(201, $made->get_status());
        $this->assertTrue($made->get_data()['created']);

        // A RETRY, re-signed as Cadence re-signs one: the same body twice is spent.
        $again = $call(new WP_REST_Request(['issued_at' => CadenceAttest::issued_at()] + $body));
        $this->assertSame(200, $again->get_status());
        $this->assertFalse($again->get_data()['created']);
        $this->assertSame($made->get_data()['post_id'], $again->get_data()['post_id']);
        $this->assertCount(1, WpStub::$inserted);
    }

    /**
     * THE SIX FIELDS REACH THE WIRE.
     *
     * Asserted at the ROUTE, not at the handler: the handler can report
     * perfectly into a response body that drops it, and every test of the
     * handler still passes. What the caller's verifier parses is what comes
     * back from here.
     */
    #[Group('wpml')]
    public function test_the_content_routes_answer_carries_the_report(): void {
        WpStub::$active_languages = ['en' => [], 'de' => []];
        $response = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'p-2', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en', 'it']],
        ]));
        $body = $response->get_data();
        $this->assertSame(201, $response->get_status());
        foreach (['piece_id', 'post_id', 'placed', 'linked', 'refused', 'observed_unsupported'] as $field) {
            $this->assertArrayHasKey($field, $body, $field);
        }
        $this->assertSame('p-2', $body['piece_id']);
        $this->assertIsInt($body['post_id']);
        $this->assertSame(['en'], $body['placed']);
        $this->assertSame(['it'], $body['observed_unsupported']);
        // `ok` and `created` kept: the refusal body shares `ok`, and `created`
        // is what selects 201 from 200.
        $this->assertTrue($body['ok']);
        $this->assertTrue($body['created']);
    }

    public function test_the_content_route_refuses_a_body_it_cannot_read(): void {
        $r = ($this->routes['/content']['callback'])(new WP_REST_Request(null));
        $this->assertSame(400, $r->get_status());
        $this->assertSame('bad_request', $r->get_data()['code']);
        $this->assertSame([], WpStub::$inserted);
    }

    /**
     * THE ROUTE HAS A PERMISSION CALLBACK AND IT IS NOT `__return_true`.
     * Asserted by calling it, not by reading its name: a callback that returns
     * true is what an omitted one becomes, and it is the difference between an
     * authenticated endpoint and a public one that edits the site.
     */
    public function test_the_permission_callback_refuses_an_anonymous_empty_request(): void {
        $permit = $this->route[2]['permission_callback'];
        $this->assertIsCallable($permit);
        $this->assertNotSame('__return_true', $permit);
        $this->assertFalse($permit(new WP_REST_Request(null)));
        $this->assertFalse($permit(new WP_REST_Request([])));
        $this->assertFalse($permit(new WP_REST_Request('not json at all')));
    }

    /**
     * AND A WORDPRESS ADMINISTRATOR IS NOT A WAY IN.
     *
     * This is the change, not a detail of it: the route no longer asks
     * `current_user_can`, so a site owner logged in with every capability
     * WordPress has still cannot reach it, and neither can anything holding a
     * stolen application password. There is one way in, and it is a key issued
     * for this capability.
     */
    public function test_a_wordpress_user_with_every_capability_is_still_refused(): void {
        WpStub::$capabilities = ['edit_post' => [1, 2], 'create_posts' => [null],
                                 'publish_posts' => [null], 'manage_options' => [null]];
        $body = ['source' => ['post_id' => 1], 'translations' => [['post_id' => 2]]];
        $this->assertFalse(($this->route[2]['permission_callback'])(
            new WP_REST_Request($body, WP_REST_Request::NO_KEY)));
        $this->assertFalse(($this->routes['/content']['permission_callback'])(new WP_REST_Request(
            ['piece_id' => 'x', 'post_type' => 'post', 'status' => 'draft'],
            WP_REST_Request::NO_KEY)));
        $this->assertFalse(($this->routes['/content/replace']['permission_callback'])(new WP_REST_Request(
            ['post_id' => 1], WP_REST_Request::NO_KEY)),
            'a WordPress user with every capability rewrote a post through a route that asks no user at all');
    }

    /**
     * AND IT PERMITS A KEY ISSUED FOR LINKING -- otherwise the assertions above
     * hold for a callback wired to nothing at all.
     *
     * The body shape is still checked here: a key authorises the capability,
     * not a body, and one that cannot be read names no posts to link.
     */
    public function test_the_permission_callback_permits_a_linking_key(): void {
        $permit = $this->route[2]['permission_callback'];
        $header = $this->key(CadenceKey::issue('tenant-a', ['translation.link'], 7));
        $this->assertTrue($permit(new WP_REST_Request([
            'source' => ['post_id' => 1], 'translations' => [['post_id' => 2]],
        ], $header)));
        $this->assertFalse($permit(new WP_REST_Request([
            'source' => ['post_id' => 1], 'translations' => [['post_id' => '2']],
        ], $header)), 'a body naming no readable post id was authorised');
        $this->assertFalse($permit(new WP_REST_Request([], $header)));
    }

    #[Group('wpml')]
    public function test_a_refused_plan_comes_back_as_the_refusals_own_status(): void {
        WpStub::add_post(1, 'page', 'en', 9);
        WpStub::add_post(2, 'page', 'de', 9);
        WpStub::cadence_published(1);
        WpStub::cadence_published(2);
        $response = ($this->route[2]['callback'])(new WP_REST_Request([
            'trid' => 5, 'create_group' => false,
            'source' => ['post_id' => 1, 'language_code' => 'en',
                         'element_type' => 'post_page', 'source_language_code' => null],
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'translations' => [['post_id' => 2, 'language_code' => 'de',
                                'element_type' => 'post_page', 'source_language_code' => 'en']],
        ]));
        $this->assertSame(409, $response->get_status());
        $this->assertSame('group_disagreement', $response->get_data()['code']);
        $this->assertSame([], WpStub::$writes);
    }

    #[Group('wpml')]
    public function test_a_written_plan_comes_back_200(): void {
        WpStub::add_post(1, 'page', 'en', 5);
        WpStub::add_post(2, 'page', 'de', 5);
        WpStub::cadence_published(1);
        WpStub::cadence_published(2);
        $response = ($this->route[2]['callback'])(new WP_REST_Request([
            'trid' => 5, 'create_group' => false,
            'source' => ['post_id' => 1, 'language_code' => 'en',
                         'element_type' => 'post_page', 'source_language_code' => null],
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'translations' => [['post_id' => 2, 'language_code' => 'de',
                                'element_type' => 'post_page', 'source_language_code' => 'en']],
        ]));
        $this->assertSame(200, $response->get_status());
        $this->assertSame(2, $response->get_data()['written']);
    }

    /**
     * THE HEADER IS THE PLUGIN, as far as WordPress is concerned: a file whose
     * `Plugin Name` line is malformed is not a broken plugin, it is not a
     * plugin, and it simply never appears on the plugins screen.
     *
     * The licence line is checked against the LICENSE file actually shipped
     * beside it rather than against a string typed twice. Distribution under
     * GPL is what the header promises and what the file has to deliver, so the
     * two disagreeing is not cosmetic.
     */
    public function test_the_header_declares_a_plugin_and_the_licence_it_ships(): void {
        $header = substr((string) file_get_contents(dirname(__DIR__) . '/cadence-connector.php'), 0, 8192);
        $field = static function (string $name) use ($header): string {
            preg_match('/^[ \t\/*#@]*' . preg_quote($name, '/') . ':(.*)$/mi', $header, $m);
            return isset($m[1]) ? trim($m[1]) : '';
        };

        $this->assertSame('Cadence Connector', $field('Plugin Name'));
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $field('Version'));
        $this->assertNotSame('', $field('Description'));

        // THE VERSION ON THE REPLY IS THIS SAME VERSION. `CadenceRestRoute::VERSION`
        // is a second copy of this line rather than a parse of it, so nothing
        // enforces the two moving together except this comparison -- a release
        // that bumps the header and forgets the constant now fails here instead
        // of shipping a reply that names the version it was before the bump.
        $this->assertSame($field('Version'), CadenceRestRoute::VERSION,
            'the header was bumped without CadenceRestRoute::VERSION, so every reply now names the wrong version');

        // `array_is_list` and the typed closures below it are 8.1; a header
        // claiming less lets WordPress activate this on a host it fatals on.
        $this->assertTrue(version_compare($field('Requires PHP'), '8.1', '>='),
            'header allows a PHP older than the code needs');

        $this->assertSame('GPL-2.0-or-later', $field('License'));
        $licence = (string) file_get_contents(dirname(__DIR__) . '/LICENSE');
        $this->assertStringContainsString('GNU GENERAL PUBLIC LICENSE', $licence);
        $this->assertStringContainsString('Version 2, June 1991', $licence);
    }

    /** A body that is not JSON at all reaches the writer as nothing, and is refused. */
    public function test_a_body_that_is_not_json_is_refused_without_writing(): void {
        $response = ($this->route[2]['callback'])(new WP_REST_Request(null));
        $this->assertSame(400, $response->get_status());
        $this->assertSame([], WpStub::$writes);
    }

    /**
     * THE ORDINARY FLOW, END TO END THROUGH THE REGISTERED ROUTES: publish each
     * language with `/content`, then link them with `/translation-group`.
     *
     * THE ACCEPT-PROOF FOR THE NARROWING. A scope is only safe if the work it
     * is supposed to permit still happens, and this is the shape the caller
     * actually sends -- every member of the link plan is composed from what
     * `/content` answered, so every member carries the identifier the scope
     * reads. Nothing here writes the meta by hand: the two routes are asked in
     * the order a publish run asks them, which is what makes this a proof that
     * the ordinary request passes rather than that the fixture does.
     */
    #[Group('wpml')]
    public function test_publishing_two_languages_then_linking_them_still_succeeds(): void {
        $publish = $this->routes['/content']['callback'];
        $ids = [];
        foreach (['en' => 'piece-en', 'de' => 'piece-de'] as $language => $piece) {
            $made = $publish(new WP_REST_Request([
                'piece_id' => $piece, 'post_type' => 'post', 'status' => 'draft',
                'title' => 'T-' . $language, 'content' => 'C', 'language' => $language,
                'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                'declared' => ['multilingual' => true, 'languages' => ['en', 'de']]]));
            $this->assertSame(201, $made->get_status(), $language);
            $ids[$language] = $made->get_data()['post_id'];
        }

        // THE PUBLISHES ARE SETUP, AND THEY NOW WRITE. `/content` records each
        // piece's language with WPML, so the write log holds those two
        // before the link route is called at all. Counting from zero here is
        // what makes the assertion below about LINKING rather than about
        // everything that has happened in this test.
        //
        // And each of those posts is now in a group of its own, exactly as WPML
        // leaves every post it sees. That is the state `create_group` used to
        // refuse, and this test is the one that said it did not.
        $this->assertCount(2, WpStub::$writes, 'the two publishes each record a language');
        WpStub::$writes = [];

        $linked = ($this->route[2]['callback'])(new WP_REST_Request([
            'piece_id' => 'piece-en', 'trid' => null, 'create_group' => true,
            'source' => ['post_id' => $ids['en'], 'language_code' => 'en',
                         'element_type' => 'post_post', 'source_language_code' => null],
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'translations' => [['post_id' => $ids['de'], 'language_code' => 'de',
                                'element_type' => 'post_post', 'source_language_code' => 'en']],
        ]));

        $this->assertSame(200, $linked->get_status(), (string) ($linked->get_data()['reason'] ?? ''));
        $this->assertSame(2, $linked->get_data()['written']);
        $this->assertCount(2, WpStub::$writes);
    }

    /**
     * AND THE SAME ROUTE REFUSES A POST THIS CONNECTOR NEVER PUBLISHED, with a
     * code and a status rather than WordPress's own `rest_forbidden`.
     *
     * The key is genuine and carries `translation.link`, so the tripwire at the
     * `permission_callback` says yes -- which is the point: the boundary is at
     * the write, and it is what a caller can read an answer off. Before this,
     * `translation.link` authorised linking any post on the site, and the site
     * ITSELF is what a wrong group destroys the translation relations of.
     */
    #[Group('wpml')]
    public function test_a_linking_key_cannot_reach_a_post_this_connector_never_published(): void {
        WpStub::add_post(41, 'page', 'en', null);
        WpStub::add_post(42, 'page', 'de', null);
        WpStub::cadence_published(41);
        $header = $this->key(CadenceKey::issue('tenant-a', ['translation.link'], 7));
        $body = ['trid' => null, 'create_group' => true,
                 'source' => ['post_id' => 41, 'language_code' => 'en',
                              'element_type' => 'post_page', 'source_language_code' => null],
                 'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                 'translations' => [['post_id' => 42, 'language_code' => 'de',
                                     'element_type' => 'post_page', 'source_language_code' => 'en']]];

        // The capability tripwire permits it -- a key holding this grant, a body
        // whose shape reads. Nothing about the request is wrong.
        $this->assertTrue(($this->route[2]['permission_callback'])(new WP_REST_Request($body, $header)));

        $response = ($this->route[2]['callback'])(new WP_REST_Request($body, $header));
        $this->assertSame(403, $response->get_status());
        $this->assertSame('post_out_of_scope', $response->get_data()['code']);
        $this->assertFalse($response->get_data()['ok']);
        $this->assertSame([], WpStub::$writes, 'a post outside the scope was linked anyway');
    }

    /**
     * THE LINKING ROUTE APPLIES THE SAME SCOPE, at the route and not merely in
     * the handler.
     *
     * The key's post types reached `/content` and `/content/replace` first and
     * stopped there: `CadenceLinkRequest` refused perfectly on an argument the
     * callback never passed it, and every handler test in `LinkRequestTest`
     * would go on passing while a key scoped to `post` linked pages. So both
     * halves below go through the registered callback with a real key in a
     * header, and read the code off the REST response body rather than off the
     * handler's return.
     */
    #[Group('wpml')]
    public function test_the_linking_route_applies_the_keys_publish_scope(): void {
        $call = $this->route[2]['callback'];
        $header = $this->key(CadenceKey::issue('tenant-a', ['translation.link'], 7, ['post']));
        WpStub::add_post(41, 'page', 'en', null);
        WpStub::add_post(42, 'page', 'de', null);
        WpStub::cadence_published(41);
        WpStub::cadence_published(42);
        $body = ['trid' => null, 'create_group' => true,
                 'source' => ['post_id' => 41, 'language_code' => 'en',
                              'element_type' => 'post_page', 'source_language_code' => null],
                 'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                 'translations' => [['post_id' => 42, 'language_code' => 'de',
                                     'element_type' => 'post_page', 'source_language_code' => 'en']]];

        // The capability tripwire permits it: the key holds `translation.link`
        // and the body reads. What it does not hold is the type.
        $this->assertTrue(($this->route[2]['permission_callback'])(new WP_REST_Request($body, $header)));

        $refused = $call(new WP_REST_Request($body, $header));
        $this->assertSame(403, $refused->get_status());
        $this->assertSame('link_post_type_out_of_scope', $refused->get_data()['code']);
        $this->assertFalse($refused->get_data()['ok']);
        $this->assertSame([], WpStub::$writes, 'a key scoped to post linked two pages');
        // The key's own scope travels in the reason; the pages' type does not.
        $this->assertStringContainsString('post', $refused->get_data()['reason']);
        $this->assertStringNotContainsString('page', $refused->get_data()['reason']);

        // THE ACCEPT-PROOF, through the same callback and the same key: two
        // posts of the type this key names are still linked. Without it the
        // assertions above pass on a route that links nothing at all.
        WpStub::add_post(43, 'post', 'en', null);
        WpStub::add_post(44, 'post', 'de', null);
        WpStub::cadence_published(43);
        WpStub::cadence_published(44);
        $linked = $call(new WP_REST_Request([
            'trid' => null, 'create_group' => true,
            'source' => ['post_id' => 43, 'language_code' => 'en',
                         'element_type' => 'post_post', 'source_language_code' => null],
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'translations' => [['post_id' => 44, 'language_code' => 'de',
                                'element_type' => 'post_post', 'source_language_code' => 'en']],
        ], $header));
        $this->assertSame(200, $linked->get_status(), (string) ($linked->get_data()['reason'] ?? ''));
        $this->assertSame(2, $linked->get_data()['written']);
        $this->assertCount(2, WpStub::$writes);
    }

    /**
     * THE ROUTE APPLIES THE PRESENTING KEY'S PUBLISH SCOPE.
     *
     * Asserted at the route, not at the handler: the handler can refuse
     * perfectly on an argument the route never passes it, and every handler
     * test still passes while a key scoped to `post` goes on creating pages.
     * Both halves here -- the refusal and the ordinary publish that must still
     * work -- go through the registered callback with a real key in a header.
     */
    #[Group('wpml')]
    public function test_the_content_route_applies_the_keys_publish_scope(): void {
        $call = $this->routes['/content']['callback'];
        $header = $this->key(CadenceKey::issue('tenant-a', ['content.publish'], 7, ['post']));
        $body = ['piece_id' => 'p-1', 'status' => 'draft', 'title' => 'T', 'content' => 'C',
                 'language' => 'en', 'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                 'declared' => ['multilingual' => true, 'languages' => ['en']]];

        $refused = $call(new WP_REST_Request($body + ['post_type' => 'page'], $header));
        $this->assertSame(403, $refused->get_status());
        $this->assertSame('post_type_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$inserted, 'a key scoped to post created a page');

        // THE ACCEPT-PROOF. A narrowing with only a refusal test is one nobody
        // can tell from a connector that publishes nothing.
        $made = $call(new WP_REST_Request($body + ['post_type' => 'post'], $header));
        $this->assertSame(201, $made->get_status(), (string) ($made->get_data()['reason'] ?? ''));
        $this->assertCount(1, WpStub::$inserted);
    }

    /**
     * AND A KEY THAT NAMES NO POST TYPE STILL PUBLISHES INTO ANY.
     *
     * The compatibility path, at the route: keys are live on sites this
     * repository does not control, and the upgrade must not turn a working
     * publish into a 403 over a field the key's holder cannot see.
     */
    #[Group('wpml')]
    public function test_the_content_route_lets_an_unscoped_key_publish_into_any_type(): void {
        $header = $this->key(CadenceKey::issue('tenant-a', ['content.publish'], 7));
        $made = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'p-1', 'post_type' => 'page', 'status' => 'draft', 'title' => 'T',
            'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $header));

        $this->assertSame(201, $made->get_status(), (string) ($made->get_data()['reason'] ?? ''));
        $this->assertSame('page', WpStub::$inserted[0]['post_type'] ?? null);
    }

    /**
     * TWO KEYS ON ONE SITE DO NOT SHARE A SCOPE, end to end through the
     * registered routes.
     *
     * The shape this guards against is two brands sharing one WordPress, or an
     * agency site serving two separate tenants. Nothing writes
     * the stamp by hand: tenant A publishes through `/content` and tenant B
     * asks `/translation-group` about what A created, in the order the two
     * callers actually run -- which is what makes this a boundary rather than
     * a field.
     */
    #[Group('wpml')]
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

        // FROM ZERO, so the assertion below is about the LINK. The two
        // publishes above each recorded a language with WPML, and
        // counting those as evidence that tenant B linked something would make
        // this boundary test pass or fail for the wrong reason.
        WpStub::$writes = [];

        // Tenant B's key is genuine and carries `translation.link`, so the
        // capability tripwire says yes -- which is the point: the boundary is
        // at the write, and `scope_admits` alone would have admitted these
        // posts, because Cadence did publish them.
        $this->assertTrue(($this->route[2]['permission_callback'])(new WP_REST_Request($plan, $b)));
        $refused = $link(new WP_REST_Request($plan, $b));
        $this->assertSame(403, $refused->get_status());
        $this->assertSame('post_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$writes, "a second tenant's key linked these posts anyway");

        // THE ACCEPT-PROOF: tenant A links its own pieces, through the same
        // route, with the same plan, re-signed: B's refused request spent it.
        $linked = $link(new WP_REST_Request(['issued_at' => CadenceAttest::issued_at()] + $plan, $a));
        $this->assertSame(200, $linked->get_status(), (string) ($linked->get_data()['reason'] ?? ''));
        $this->assertSame(2, $linked->get_data()['written']);
        $this->assertCount(2, WpStub::$writes);
    }

    /**
     * AND TENANT B CANNOT TELL TENANT A'S POSTS FROM POSTS THAT ARE NOT THERE,
     * asserted on the REPLY BODY through the registered route.
     *
     * `post_other_key` used to answer "this connector published that post and a
     * different key did" beside `post_out_of_scope`'s "absent, or not this
     * connector's". The pair sorted every integer on the site into another
     * tenant's Cadence pieces and everything else -- one `403` at a time, to a
     * caller holding a leaked connector key and nothing else, because this
     * route verifies no attestation. Provenance is the fact per-key scope was
     * added to protect, so the two questions are asked as one.
     *
     * OFF THE BODY AND NOT OFF `run`'s RETURN: what leaks is what reaches the
     * caller, and a field that never left the plugin proves nothing.
     */
    #[Group('wpml')]
    public function test_a_second_tenant_cannot_tell_the_first_tenants_posts_from_absent_ones(): void {
        $a = $this->key(CadenceKey::issue('tenant-a', ['content.publish', 'translation.link'], 7));
        $b = $this->key(CadenceKey::issue('tenant-b', ['content.publish', 'translation.link'], 7));
        $publish = $this->routes['/content']['callback'];
        $link    = $this->route[2]['callback'];

        $made = $publish(new WP_REST_Request([
            'piece_id' => 'a-en', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en', 'de']]], $a));
        $this->assertSame(201, $made->get_status());
        $theirs = $made->get_data()['post_id'];

        $mine = $publish(new WP_REST_Request([
            'piece_id' => 'b-de', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'de',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en', 'de']]], $b));
        $this->assertSame(201, $mine->get_status());

        // A post on the site this connector never published, of the type the
        // plan names -- so nothing but the Cadence stamp separates it from
        // tenant A's, and an existence or type read moved above the scope loop
        // would show up as a third answer here.
        $a_stranger = 5000;
        WpStub::add_post($a_stranger, 'post', 'en', null);
        $absent = 5001;

        $bodies = [];
        foreach (['absent' => $absent, 'not ours' => $a_stranger, "tenant A's" => $theirs] as $case => $probe) {
            WpStub::$writes = [];
            $plan = ['trid' => null, 'create_group' => true,
                     'source' => ['post_id' => $probe, 'language_code' => 'en',
                                  'element_type' => 'post_post', 'source_language_code' => null],
                     'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                     'translations' => [['post_id' => $mine->get_data()['post_id'],
                                         'language_code' => 'de', 'element_type' => 'post_post',
                                         'source_language_code' => 'en']]];
            $r = $link(new WP_REST_Request($plan, $b));
            $this->assertSame(403, $r->get_status(), $case);
            $this->assertSame([], WpStub::$writes, $case);
            $body = $r->get_data();
            $this->assertFalse($body['ok'], $case);
            // The whole body, not the code alone: a status, a branch name or a
            // stray field would separate the cases just as well as a sentence.
            $bodies[$case] = preg_replace('/\d+/', '<n>', json_encode($body));
        }
        $this->assertCount(1, array_unique($bodies),
            'a second tenant could tell the three cases apart: ' . implode(' | ', $bodies));
        $this->assertStringContainsString('post_out_of_scope', $bodies['absent']);
        // AND THE ACCEPT-PROOF is the test above: tenant A links the same
        // pieces through the same route and is written.
    }

    /**
     * A SECOND TENANT THAT GUESSES A `piece_id` LEARNS NOTHING ABOUT THE FIRST
     * TENANT'S POST, and cannot rewrite it with what it is handed.
     *
     * THE REVIEWER'S SCENARIO, driven through the registered routes because
     * that is where it was reachable: `/content`'s idempotent-repeat branch
     * used to answer with whatever post carried the identifier -- any type, any
     * creating key -- so key B, scoped to `post` and holding
     * `content.replace`, was answered `200` with key A's PAGE: its post id and
     * the revision that rewrites it, from behind a type scope that post
     * violates, and then `/content/replace` took the pair. The amplifier is
     * that B needed no prior knowledge of the post id; it guessed a slug.
     *
     * Asserted at the route and not at the handler: the handler can scope the
     * lookup perfectly while the route passes it no key id, and every handler
     * test would still pass.
     */
    #[Group('wpml')]
    public function test_a_second_tenants_guessed_piece_id_reaches_neither_the_post_id_nor_the_revision(): void {
        $a = CadenceKey::issue('tenant-a', ['content.publish'], 7, ['page']);
        $b = CadenceKey::issue('tenant-b', ['content.publish', 'content.replace'], 7, ['post']);
        $this->assertIsArray($a, is_string($a) ? $a : '');
        $this->assertIsArray($b, is_string($b) ? $b : '');
        $publish = $this->routes['/content']['callback'];
        $piece = ['piece_id' => 'shared-slug', 'language' => 'en',
                  'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
                  'declared' => ['multilingual' => true, 'languages' => ['en']]];

        $made = $publish(new WP_REST_Request($piece + ['post_type' => 'page', 'status' => 'draft',
            'title' => "A's title", 'content' => "<p>A's body.</p>"], $this->key($a)));
        $this->assertSame(201, $made->get_status());
        $mine = $made->get_data()['post_id'];
        $this->assertSame($a['id'], WpStub::$meta[$mine][CadenceContentRequest::KEY_META]);

        // B names the same identifier, under the one type its own key admits.
        $repeat = $publish(new WP_REST_Request($piece + ['post_type' => 'post', 'status' => 'draft',
            'title' => "B's title", 'content' => "<p>B's body.</p>"], $this->key($b)));

        // B GETS ITS OWN PIECE. Not a refusal: a refusal would confirm the
        // identifier is taken, and would refuse a publish B may make.
        $this->assertSame(201, $repeat->get_status(), (string) ($repeat->get_data()['reason'] ?? ''));
        $theirs = $repeat->get_data()['post_id'];
        $this->assertNotSame($mine, $theirs, "B was handed A's post id");
        $this->assertNotSame($made->get_data()['revision'], $repeat->get_data()['revision'],
            "B was handed the revision of A's post");
        $this->assertSame($b['id'], WpStub::$meta[$theirs][CadenceContentRequest::KEY_META]);
        $this->assertSame('post', WpStub::$posts[$theirs]['post_type']);
        // A's post is untouched and still A's.
        $this->assertSame("A's title", WpStub::$posts[$mine]['post_title']);

        // AND THE PAIR B HOLDS DOES NOT REWRITE A'S POST. Even handed the id
        // by this test -- which the route no longer discloses -- the post is
        // not B's, and the replace route now asks that before it compares any
        // text: a 403 over the credential rather than the 409 the revision
        // would have produced. Both refuse, and they are not the same fact --
        // a revision the caller re-read would satisfy the second and can never
        // satisfy the first.
        $replace = $this->routes['/content/replace'];
        [$rewrite, $headers] = $this->signed_rewrite($b, ['piece_id' => 'shared-slug', 'post_id' => $mine,
                    'revision' => $repeat->get_data()['revision'],
                    'title' => 'B took it', 'content' => '<p>B body.</p>']);
        $this->assertTrue(($replace['permission_callback'])(new WP_REST_Request($rewrite, $this->key($b))));
        $refused = ($replace['callback'])(new WP_REST_Request($rewrite, $headers));

        $this->assertSame(403, $refused->get_status());
        $this->assertSame('post_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$updated, "A's post was rewritten anyway");
        $this->assertSame($a['id'], WpStub::$meta[$mine][CadenceContentRequest::KEY_META]);
    }

    /**
     * ONE TENANT'S KEY DOES NOT REWRITE ANOTHER TENANT'S POST, EVEN HOLDING
     * THE IDENTIFIER AND THE REVISION.
     *
     * The identifier is not a secret: it travels in plan payloads, ledger rows
     * and the tenant's own operator surface. This test hands B both -- the
     * `piece_id` and the revision read off A's live post -- so nothing but the
     * key identity is left to refuse on, and a replace overwrites a published
     * title and body.
     *
     * DRIVEN THROUGH THE REGISTERED ROUTE, and that is the point rather than a
     * style: `CadenceReplaceRequest` can ask `created_by` perfectly while the
     * route passes it no key id, and every handler test would still pass.
     */
    #[Group('wpml')]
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

        // B's key is genuine and carries `content.replace`, so the capability
        // tripwire says yes -- which is the point: the boundary is at the
        // write, and `identifier_mismatch` agrees with B, because B named the
        // identifier the post really carries.
        $this->assertTrue(($replace['permission_callback'])(new WP_REST_Request($rewrite, $this->key($b))));
        $refused = ($replace['callback'])(new WP_REST_Request($rewrite, $headers));
        $this->assertSame(403, $refused->get_status(), (string) ($refused->get_data()['reason'] ?? ''));
        $this->assertSame('post_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$updated, "a second tenant's key rewrote the post anyway");
        $this->assertSame("A's title", WpStub::$posts[$mine]['post_title']);

        // THE ACCEPT-PROOF: tenant A sends the identical body through the same
        // route and its own post is rewritten.
        [$rewrite, $mine_headers] = $this->signed_rewrite($a, $rewrite);
        $written = ($replace['callback'])(new WP_REST_Request($rewrite, $mine_headers));
        $this->assertSame(200, $written->get_status(), (string) ($written->get_data()['reason'] ?? ''));
        $this->assertSame('B took it', WpStub::$posts[$mine]['post_title']);
    }

    /**
     * AT THE ROUTE, the rewrite and slug routes answer one body for every post
     * a signed key does not reach: absent, a human's, another tenant's, and a
     * stamped post whose type is not content. Off the whole body, with digits
     * blanked, as the linking test above does.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('scoped_routes')]
    public function test_a_signed_key_cannot_tell_unreached_posts_apart_at_the_route(string $route): void {
        $a = CadenceKey::issue('tenant-a', ['content.publish', 'content.replace'], 7);
        $b = CadenceKey::issue('tenant-b', ['content.publish', 'content.replace'], 7);
        $made = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'piece-a', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $this->key($a)));
        $this->assertSame(201, $made->get_status());
        WpStub::add_post(5000, 'post', 'en', null);
        WpStub::add_post(5002, 'revision', 'en', null);
        WpStub::$meta[5002] = [CadenceContentRequest::META => 'piece-a',
                               CadenceContentRequest::KEY_META => $b['id']];
        // B's OWN piece, in the trash: a post B cannot read, so it may not
        // rewrite or reslug it either, and it answers like the rest.
        $own = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'piece-a', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $this->key($b)));
        $this->assertSame(201, $own->get_status());
        WpStub::$posts[$own->get_data()['post_id']]['post_status'] = 'trash';

        $bodies = [];
        foreach (['absent' => 5001, 'a human' => 5000, "tenant A's" => $made->get_data()['post_id'],
                  'not content' => 5002, 'its own, trashed' => $own->get_data()['post_id']] as $case => $id) {
            $body = $route === '/content/replace'
                ? ['piece_id' => 'piece-a', 'post_id' => $id, 'revision' => 'sha256:' . str_repeat('0', 64),
                   'title' => 'X', 'content' => '<p>X</p>']
                : ['piece_id' => 'piece-a', 'post_id' => $id, 'old_slug' => 'a', 'slug' => 'b',
                   'overwrite_adopted' => true, 'site' => CadenceAttestation::site(),
                   'issued_at' => CadenceAttest::issued_at()];
            $headers = $this->key($b) + [strtolower(CadenceAttestation::HEADER) =>
                CadenceAttest::header($route, CadenceAttest::fields($route, $body), $b['id'])];
            WpStub::$updated = [];
            $r = ($this->routes[$route]['callback'])(new WP_REST_Request($body, $headers));
            $this->assertSame(403, $r->get_status(), $case . ': ' . json_encode($r->get_data()));
            $this->assertSame([], WpStub::$updated, $case);
            $bodies[$case] = preg_replace('/\d+/', '<n>', json_encode($r->get_data()));
        }
        $this->assertCount(1, array_unique($bodies),
            'a signed key could tell the cases apart: ' . implode(' | ', $bodies));
        $this->assertStringContainsString('post_out_of_scope', $bodies['absent']);
    }

    public static function scoped_routes(): array {
        return ['replace' => ['/content/replace'], 'reslug' => ['/content/reslug']];
    }

    /**
     * A KEY'S OWN PIECE IN A STATUS THAT IS NOT PLACED answers the body an
     * absent post answers, byte for byte with digits blanked, on both routes:
     * `/content/read` refuses it, so replace and reslug refuse it alike.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('unplaced_statuses')]
    public function test_a_keys_own_piece_in_an_unplaced_status_answers_like_an_absent_post(
            string $route, string $status): void {
        $b = CadenceKey::issue('tenant-b', ['content.publish', 'content.replace'], 7);
        $own = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'piece-a', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $this->key($b)));
        $this->assertSame(201, $own->get_status());
        $id = $own->get_data()['post_id'];
        WpStub::$posts[$id]['post_status'] = $status;
        $bodies = [];
        foreach (['absent' => 7001, $status => $id] as $case => $post_id) {
            $body = $route === '/content/replace'
                ? ['piece_id' => 'piece-a', 'post_id' => $post_id, 'revision' => 'sha256:' . str_repeat('0', 64),
                   'title' => 'X', 'content' => '<p>X</p>']
                : ['piece_id' => 'piece-a', 'post_id' => $post_id, 'old_slug' => 'a', 'slug' => 'b',
                   'overwrite_adopted' => true, 'site' => CadenceAttestation::site(),
                   'issued_at' => CadenceAttest::issued_at()];
            $headers = $this->key($b) + [strtolower(CadenceAttestation::HEADER) =>
                CadenceAttest::header($route, CadenceAttest::fields($route, $body), $b['id'])];
            WpStub::$updated = [];
            $r = ($this->routes[$route]['callback'])(new WP_REST_Request($body, $headers));
            $this->assertSame(403, $r->get_status(), $case . ': ' . json_encode($r->get_data()));
            $this->assertSame('post_out_of_scope', $r->get_data()['code'], $case);
            $this->assertSame([], WpStub::$updated, $case);
            $bodies[$case] = preg_replace('/\d+/', '<n>', json_encode($r->get_data()));
        }
        $this->assertSame($bodies['absent'], $bodies[$status]);
    }

    public static function unplaced_statuses(): array {
        $out = [];
        foreach (['/content/replace', '/content/reslug'] as $route) {
            foreach (['trash', 'auto-draft', 'inherit', 'wc-on-hold'] as $status) {
                $out[$route . ' ' . $status] = [$route, $status];
            }
        }
        return $out;
    }

    /**
     * THE TWIN of the trashed case above: the same key's own piece in a placed
     * status is reached, so the answer is not the one-code refusal.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('scoped_routes')]
    public function test_a_key_reaches_its_own_piece_in_a_placed_status(string $route): void {
        $b = CadenceKey::issue('tenant-b', ['content.publish', 'content.replace'], 7);
        $own = ($this->routes['/content']['callback'])(new WP_REST_Request([
            'piece_id' => 'piece-a', 'post_type' => 'post', 'status' => 'draft',
            'title' => 'T', 'content' => 'C', 'language' => 'en',
            'site' => 'example.test', 'issued_at' => CadenceAttest::issued_at(),
            'declared' => ['multilingual' => true, 'languages' => ['en']]], $this->key($b)));
        $id = $own->get_data()['post_id'];
        foreach (CadenceAdoptRequest::STATUSES as $status) {
            WpStub::$posts[$id]['post_status'] = $status;
            $body = $route === '/content/replace'
                ? ['piece_id' => 'piece-a', 'post_id' => $id, 'revision' => 'sha256:' . str_repeat('0', 64),
                   'title' => 'X', 'content' => '<p>X</p>']
                : ['piece_id' => 'piece-a', 'post_id' => $id, 'old_slug' => 'a', 'slug' => 'b',
                   'overwrite_adopted' => true, 'site' => CadenceAttestation::site(),
                   'issued_at' => CadenceAttest::issued_at()];
            $headers = $this->key($b) + [strtolower(CadenceAttestation::HEADER) =>
                CadenceAttest::header($route, CadenceAttest::fields($route, $body), $b['id'])];
            $r = ($this->routes[$route]['callback'])(new WP_REST_Request($body, $headers));
            $this->assertNotSame('post_out_of_scope', $r->get_data()['code'] ?? null, $status);
        }
    }

    /**
     * AT THE ROUTE, BOTH ADOPT ROUTES answer one body for every post a signed
     * adopting key may not adopt: absent, of a type outside its scope, in a
     * state that cannot be adopted, password-protected, one of the site's own
     * pages, another key's piece, another key's adoption, and a piece that
     * predates the stamp. Off the whole body, with digits blanked, and the
     * sentence holds no digit at all, so no id.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('adopt_routes')]
    public function test_a_signed_adopting_key_cannot_tell_unadoptable_posts_apart(string $route): void {
        $b = CadenceKey::issue('tenant-b', ['content.adopt'], 7, ['post']);
        $cases = ['absent' => 6001, 'a page' => 6002, 'trashed' => 6003, 'a password' => 6004,
                  'the front page' => 6005, "tenant A's piece" => 6006, "tenant A's adoption" => 6007,
                  'a piece before the stamp' => 6008];
        foreach (array_slice($cases, 1) as $id) {
            WpStub::add_post($id, 'post', 'en', null);
            WpStub::$posts[$id]['post_status'] = 'publish';
        }
        WpStub::$posts[6002]['post_type'] = 'page';
        WpStub::$posts[6003]['post_status'] = 'trash';
        WpStub::$posts[6004]['post_password'] = 'hunter2';
        WpStub::$options['page_on_front'] = '6005';
        WpStub::$meta[6006] = [CadenceContentRequest::META => 'piece-x', CadenceContentRequest::KEY_META => 'tenant-a-key'];
        WpStub::$meta[6007] = [CadenceAdoptRequest::ADOPTED_META => '{"key":"tenant-a-key"}'];
        WpStub::$meta[6008] = [CadenceContentRequest::META => 'piece-x'];
        $before = WpStub::$meta;

        $bodies = [];
        foreach ($cases as $case => $id) {
            $r = $this->adopt_at($route, $b, $id);
            $this->assertSame(403, $r->get_status(), $case . ': ' . json_encode($r->get_data()));
            $this->assertSame(CadenceAdoptRequest::OUT_OF_SCOPE_REASON, $r->get_data()['reason'], $case);
            $this->assertSame(0, preg_match('/\d/', $r->get_data()['reason']), $case);
            $bodies[$case] = preg_replace('/\d+/', '<n>', json_encode($r->get_data()));
        }
        $this->assertSame($before, WpStub::$meta, 'a refused adopt wrote a row');
        $this->assertCount(1, array_unique($bodies),
            'a signed key could tell the cases apart: ' . implode(' | ', $bodies));
        $this->assertStringContainsString('adopt_post_out_of_scope', $bodies['absent']);
    }

    /**
     * THE KEPT CODE, AND ITS TWIN. A post carrying THIS key's rows under
     * another piece is this key's own, so it hears `post_already_identified`;
     * the same rows naming another key are the one-code refusal.
     */
    #[Group('wpml')]
    #[\PHPUnit\Framework\Attributes\DataProvider('adopt_routes')]
    public function test_only_this_keys_own_rows_answer_post_already_identified(string $route): void {
        $b = CadenceKey::issue('tenant-b', ['content.adopt'], 7, ['post']);
        foreach (['stamp' => [CadenceContentRequest::META => 'piece-x', CadenceContentRequest::KEY_META => $b['id']],
                  'record' => [CadenceAdoptRequest::ADOPTED_META => json_encode(['key' => $b['id']])]] as $what => $rows) {
            WpStub::add_post(6010, 'post', 'en', null);
            WpStub::$posts[6010]['post_status'] = 'publish';
            WpStub::$meta[6010] = $rows;
            $mine = $this->adopt_at($route, $b, 6010);
            $this->assertSame(409, $mine->get_status(), $what);
            $this->assertSame('post_already_identified', $mine->get_data()['code'], $what);

            WpStub::$meta[6010] = str_replace($b['id'], 'tenant-a-key', $rows);
            $theirs = $this->adopt_at($route, $b, 6010);
            $this->assertSame('adopt_post_out_of_scope', $theirs->get_data()['code'], $what);
        }
    }

    /**
     * A KEY'S RELEASE answers one body for an absent post, a post nobody
     * adopted and a post another key adopted. Its twin: the post this key
     * adopted is released.
     */
    #[Group('wpml')]
    public function test_a_signed_releasing_key_cannot_tell_posts_it_did_not_adopt_apart(): void {
        $b = CadenceKey::issue('tenant-b', ['content.adopt'], 7, ['post']);
        foreach ([6021, 6022, 6023] as $id) {
            WpStub::add_post($id, 'post', 'en', 500 + $id);
            WpStub::$posts[$id]['post_status'] = 'publish';
        }
        WpStub::$meta[6022] = [CadenceContentRequest::META => 'piece-x', CadenceContentRequest::KEY_META => 'tenant-a-key',
                               CadenceAdoptRequest::ADOPTED_META => '{"key":"tenant-a-key"}'];
        WpStub::$meta[6023] = [CadenceContentRequest::META => 'piece-x', CadenceContentRequest::KEY_META => $b['id'],
                               CadenceAdoptRequest::ADOPTED_META => json_encode(['key' => $b['id']])];
        $bodies = [];
        foreach (['absent' => 6020, 'nobody adopted it' => 6021, "tenant A's" => 6022] as $case => $id) {
            $r = $this->release_at($b, $id);
            $this->assertSame(409, $r->get_status(), $case . ': ' . json_encode($r->get_data()));
            $this->assertSame(0, preg_match('/\d/', $r->get_data()['reason']), $case);
            $bodies[$case] = preg_replace('/\d+/', '<n>', json_encode($r->get_data()));
        }
        $this->assertCount(1, array_unique($bodies),
            'a signed key could tell the cases apart: ' . implode(' | ', $bodies));
        $this->assertStringContainsString('not_adopted', $bodies['absent']);

        $mine = $this->release_at($b, 6023);
        $this->assertSame(200, $mine->get_status(), json_encode($mine->get_data()));
        $this->assertTrue($mine->get_data()['released']);
    }

    public static function adopt_routes(): array {
        return ['adopt' => ['/adopt'], 'preview' => ['/adopt/preview']];
    }

    private function adopt_at(string $route, array $key, int $id): WP_REST_Response {
        $body = ['piece_id' => 'piece-b', 'site' => CadenceAttestation::site(),
                 'issued_at' => CadenceAttest::issued_at()]
            + ($route === '/adopt' ? ['post_id' => $id, 'language' => 'en']
                                   : ['link' => 'https://example.test/?p=' . $id]);
        $headers = $this->key($key) + [strtolower(CadenceAttestation::HEADER) =>
            CadenceAttest::header($route, CadenceAttest::fields($route, $body), $key['id'])];
        return ($this->routes[$route]['callback'])(new WP_REST_Request($body, $headers));
    }

    private function release_at(array $key, int $id): WP_REST_Response {
        $body = ['piece_id' => 'piece-x', 'post_id' => $id, 'site' => CadenceAttestation::site(),
                 'issued_at' => CadenceAttest::issued_at()];
        $headers = $this->key($key) + [strtolower(CadenceAttestation::HEADER) =>
            CadenceAttest::header('/adopt/release', CadenceAttest::fields('/adopt/release', $body), $key['id'])];
        return ($this->routes['/adopt/release']['callback'])(new WP_REST_Request($body, $headers));
    }

    /**
     * AND THE TYPE SCOPE REACHES THE POSTS THAT PREDATE THE STAMP, which is
     * the set `created_by` admits to everybody and the only narrowing left
     * over it. A piece this connector published before it recorded which key
     * made it is reachable by any key -- deliberately, or an upgrade would
     * break every rewrite of work already done -- so a key that names `post`
     * must not reach such a `page`.
     *
     * At the route, for the same reason as above: the handler cannot apply a
     * scope the route never hands it.
     *
     * In the wpml lane because the accept-proof's write is reached only past
     * the check that WPML is not translating everything automatically.
     */
    #[Group('wpml')]
    public function test_a_key_does_not_rewrite_a_pre_stamp_piece_outside_its_types(): void {
        $narrow = CadenceKey::issue('tenant-narrow', ['content.replace'], 7, ['post']);
        $this->assertIsArray($narrow, is_string($narrow) ? $narrow : '');
        // A page this connector published before the stamp existed: the
        // identifier is there and no key id is.
        WpStub::add_post(41, 'page');
        WpStub::cadence_published(41, 'piece-old');
        $this->assertArrayNotHasKey(CadenceContentRequest::KEY_META, WpStub::$meta[41]);

        $replace = $this->routes['/content/replace'];
        [$rewrite, $headers] = $this->signed_rewrite($narrow, ['piece_id' => 'piece-old', 'post_id' => 41,
                    'revision' => CadenceRevision::of('', ''),
                    'title' => 'Rewritten', 'content' => '<p>Rewritten.</p>']);
        $this->assertTrue(($replace['permission_callback'])(
            new WP_REST_Request($rewrite, $this->key($narrow))));

        $refused = ($replace['callback'])(new WP_REST_Request($rewrite, $headers));
        $this->assertSame(403, $refused->get_status(), (string) ($refused->get_data()['reason'] ?? ''));
        $this->assertSame('existing_post_type_out_of_scope', $refused->get_data()['code']);
        $this->assertSame([], WpStub::$updated);

        // THE ACCEPT-PROOF: a key that names no type is the compatibility case
        // and rewrites exactly what it always rewrote.
        $wide = CadenceKey::issue('tenant-wide', ['content.replace'], 7);
        $this->assertIsArray($wide, is_string($wide) ? $wide : '');
        [$rewrite, $wide_headers] = $this->signed_rewrite($wide, $rewrite);
        $written = ($replace['callback'])(new WP_REST_Request($rewrite, $wide_headers));
        $this->assertSame(200, $written->get_status(), (string) ($written->get_data()['reason'] ?? ''));
        $this->assertSame('Rewritten', WpStub::$posts[41]['post_title']);
    }

    /**
     * EVERY ROUTE REFUSES PLAIN HTTP IN ITS PERMISSION CALLBACK, before the
     * key is read: `https_required`, 403. The callback is what every route
     * match runs, whatever case the path was sent in (WordPress matches
     * `/Cadence/V1/content` to `/content`), so the route's text decides nothing.
     */
    public function test_every_route_refuses_plain_http_whatever_the_case_of_its_path(): void {
        $key = $this->key(CadenceKey::issue('tenant-a',
            ['content.publish', 'content.replace', 'translation.link', 'content.adopt'], 7));
        $body = ['post_id' => 41, 'source' => ['post_id' => 1], 'translations' => [['post_id' => 2]]];
        $this->assertCount(10, $this->routes);
        foreach ($this->routes as $path => $args) {
            $request = new WP_REST_Request($body, $key);
            $request->route = '/Cadence/V1' . strtoupper($path);
            WpStub::$ssl = false;
            $r = ($args['permission_callback'])($request);
            $this->assertInstanceOf(WP_Error::class, $r, $path);
            $this->assertSame('https_required', $r->get_error_code(), $path);
            $this->assertSame(['status' => 403], $r->get_error_data(), $path);
            // BEFORE THE KEY IS READ: no key, and a key that is not one, are
            // refused for HTTP and not for the key.
            foreach ([WP_REST_Request::NO_KEY, [strtolower(CadenceKey::HEADER) => 'not-a-key']] as $headers) {
                $bare = new WP_REST_Request($body, $headers);
                $this->assertSame('https_required', ($args['permission_callback'])($bare)->get_error_code(), $path);
            }

            // THE TWIN: the same request over HTTPS is let through.
            WpStub::$ssl = true;
            $this->assertTrue(($args['permission_callback'])($request), $path);
        }
    }
}

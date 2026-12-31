<?php
/**
 * The cases `run.sh` runs against the real Polylang plugin.
 *
 * Loaded by WP-CLI on the site under test. Each request goes OVER HTTP, signed
 * with the plugin's own material and digest, so the web server's process is the
 * one that writes. What it wrote is then read here through Polylang's own
 * functions, never through the connector's.
 */
declare(strict_types=1);

final class PolylangLane {

    private const KID = ['a' => 'aaaaaaaaaaaaaaaa', 'b' => 'bbbbbbbbbbbbbbbb'];

    /** @var array<string, array{id: string, secret: string, sk: string}> */
    private array $keys = [];
    /** @var list<string> */
    private array $failures = [];
    /** @var array<string, int> language => post id, the three posts cases 2 to 6 share */
    private array $trio = [];
    private int $ticks = 0;

    public function __construct(private string $url) {
        foreach (self::KID as $who => $kid) {
            // One post type more than `post`: the one Polylang does not translate.
            $issued = CadenceKey::issue('lane ' . $who,
                ['content.publish', 'content.replace', 'translation.link', 'content.adopt'], 1, ['post', 'lane_note']);
            $pair = sodium_crypto_sign_keypair();
            $added = is_array($issued) ? CadenceKey::add_verify_key(
                $issued['id'], $kid, base64_encode(sodium_crypto_sign_publickey($pair))) : $issued;
            if ($added !== true) {
                throw new RuntimeException('no connector key: ' . $added);
            }
            $this->keys[$who] = $issued + ['sk' => sodium_crypto_sign_secretkey($pair)];
        }
    }

    public function run(): bool {
        $cases = [
            'declared monolingual: the default language, and no other' => 'monolingual',
            'publish in each language'                                 => 'each_language',
            'the same piece again'                                     => 'repeat',
            'a language or a type Polylang does not hold'              => 'unsupported',
            'link three'                                               => 'link',
            'link the same three again'                                => 'link_again',
            'a hand-made link outside the plan'                        => 'hand_link',
            'a plan altered after signing'                             => 'tampered',
            'another key\'s post in the plan'                          => 'other_key',
            'read by a translated URL'                                 => 'read',
            'adopt, rewrite and release'                               => 'adopt',
            'delete a linked draft, then an unlinked one'              => 'delete',
            'the chosen category, in the post\'s language'            => 'chosen_category',
        ];
        $passed = 0;
        $n = 0;
        foreach ($cases as $title => $method) {
            $this->failures = [];
            try {
                $this->$method();
            } catch (Throwable $e) {
                $this->failures[] = get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine();
            }
            printf("%s %d %s\n", $this->failures === [] ? 'ok  ' : 'FAIL', ++$n, $title);
            foreach ($this->failures as $failure) {
                echo '       ', $failure, "\n";
            }
            $passed += $this->failures === [] ? 1 : 0;
        }
        printf("polylang lane: %d/%d\n", $passed, count($cases));
        return $passed === count($cases);
    }

    // ---- the cases -------------------------------------------------------

    private function monolingual(): void {
        $only = static fn (string $code): array => ['multilingual' => false, 'languages' => [$code]];
        $made = $this->publish('a', 'mono-en', 'en', ['declared' => $only('en')]);
        $this->same('placed', ['en'], $made['placed'] ?? $made);
        $this->same('Polylang says', 'en', pll_get_post_language((int) ($made['post_id'] ?? 0)));
        $this->refused('polylang_language_not_default',
            $this->publish('a', 'mono-it', 'it', ['declared' => $only('it')]));
        $this->same('posts made', [], $this->posts_of('mono-it'));
    }

    private function each_language(): void {
        $this->trio = $this->publish_each('trio', ['en', 'it', 'de']);
        foreach ($this->trio as $code => $id) {
            $this->same("Polylang says of $code", $code, pll_get_post_language($id));
            $this->same("category languages of $code", [$code], array_map(
                static fn (int $term) => pll_get_term_language($term), wp_get_post_categories($id)));
        }
    }

    private function repeat(): void {
        $before = $this->group($this->trio['it']);
        $again = $this->publish('a', 'trio-it', 'it');
        $this->same('created', false, $again['created'] ?? $again);
        $this->same('post', $this->trio['it'], $again['post_id'] ?? null);
        $this->same('posts made', [$this->trio['it']], $this->posts_of('trio-it'));
        $this->same('language', 'it', pll_get_post_language($this->trio['it']));
        $this->same('group', $before, $this->group($this->trio['it']));
    }

    private function unsupported(): void {
        $this->refused('unsupported_language', $this->publish('a', 'no-fr', 'fr'));
        $this->same('posts made in fr', [], $this->posts_of('no-fr'));
        $this->refused('capability_mismatch', $this->publish('a', 'note', 'en', ['post_type' => 'lane_note']));
        $this->same('notes made', [], $this->posts_of('note'));
        $made = $this->publish('a', 'note', 'en', ['post_type' => 'lane_note',
            'declared' => ['multilingual' => false, 'languages' => ['en']]]);
        $this->same('created', true, $made['created'] ?? $made);
        $this->same('placed', [], $made['placed'] ?? $made);
        $this->same('posts made', [(int) ($made['post_id'] ?? 0)], $this->posts_of('note'));
    }

    private function link(): void {
        $done = $this->plan('a', $this->trio);
        $this->same('written', 3, $done['written'] ?? $done);
        $this->same('linked', ['it', 'de'], $done['linked'] ?? $done);
        $this->grouped($this->trio);
    }

    private function link_again(): void {
        $done = $this->plan('a', $this->trio);
        $this->same('ok', true, $done['ok'] ?? $done);
        $this->grouped($this->trio);
    }

    private function hand_link(): void {
        $ids = $this->publish_each('hand', ['en', 'it']);
        $hand = $this->by_hand('de', 'draft');
        pll_save_post_translations(['en' => $ids['en'], 'de' => $hand]);
        $this->refused('already_grouped', $this->plan('a', $ids));
        $this->grouped(['en' => $ids['en'], 'de' => $hand]);
        $this->grouped(['it' => $ids['it']]);
    }

    private function tampered(): void {
        $ids = $this->publish_each('tamper', ['en', 'it']);
        $answer = $this->plan('a', $ids, static function (array $body): array {
            $body['translations'][0]['language_code'] = 'de';
            return $body;
        });
        $this->refused(CadenceAttestation::CODE, $answer);
        $this->same('branch', 'mismatch', $answer['attestation_branch'] ?? null);
        foreach ($ids as $code => $id) {
            $this->grouped([$code => $id]);
        }
    }

    private function other_key(): void {
        $ids = $this->publish_each('mine', ['en']) + $this->publish_each('theirs', ['it'], 'b');
        $this->refused('post_out_of_scope', $this->plan('a', $ids));
        foreach ($ids as $code => $id) {
            $this->grouped([$code => $id]);
        }
    }

    private function read(): void {
        $ids = $this->publish_each('read', ['en', 'de']);
        $theirs = $this->publish_each('read-theirs', ['it'], 'b');
        pll_save_post_translations($ids + $theirs);
        wp_update_post(['ID' => $ids['de'], 'post_status' => 'publish']);
        $link = (string) get_permalink($ids['de']);
        $this->same('a /de/ URL', true, str_contains($link, '/de/'));
        $read = $this->send('a', '/content/read', ['link' => $link]);
        $this->same('post', $ids['de'], $read['post_id'] ?? $read);
        $this->same('language', 'de', $read['language'] ?? null);
        $this->same('siblings', ['en' => $ids['en']], $read['translations'] ?? null);
    }

    private function adopt(): void {
        $id = $this->by_hand('it', 'publish');
        $others = $this->stamped();
        $this->same('stamped before', false, in_array($id, $others, true));
        $seen = $this->send('a', '/adopt/preview', ['piece_id' => 'adopted', 'link' => get_permalink($id)]);
        $this->same('previewed', $id, $seen['post_id'] ?? $seen);
        $this->same('stamped by the preview', $others, $this->stamped());

        $done = $this->send('a', '/adopt', ['piece_id' => 'adopted', 'post_id' => $id, 'language' => 'it']);
        $this->same('adopted', true, $done['adopted'] ?? $done);
        $this->same('newly stamped', [$id], array_values(array_diff($this->stamped(), $others)));

        $post = get_post($id);
        $done = $this->send('a', '/content/replace', [
            'piece_id' => 'adopted', 'post_id' => $id,
            'revision' => CadenceRevision::of($post->post_title, $post->post_content),
            'title' => 'Rewritten', 'content' => '<p>Rewritten</p>', 'overwrite_adopted' => true]);
        $this->same('rewritten', true, $done['ok'] ?? $done);
        $this->same('title', 'Rewritten', get_post($id)->post_title);
        $this->same('language after the rewrite', 'it', pll_get_post_language($id));

        $done = $this->send('a', '/adopt/release', ['piece_id' => 'adopted', 'post_id' => $id]);
        $this->same('released', true, $done['released'] ?? $done);
        $this->same('stamped after the release', $others, $this->stamped());
        $this->same('language after the release', 'it', pll_get_post_language($id));
        $this->grouped(['it' => $id]);
    }

    private function delete(): void {
        $id = $this->trio['it'];
        $this->refused('delete_grouped',
            $this->send('a', '/content/delete', ['piece_id' => 'trio-it', 'post_id' => $id]));
        $this->same('status', 'draft', get_post_status($id));
        $this->grouped($this->trio);
        $alone = $this->publish_each('alone', ['it'])['it'];
        $done = $this->send('a', '/content/delete', ['piece_id' => 'alone-it', 'post_id' => $alone]);
        $this->same('trashed', 'trash', $done['post_status'] ?? $done);
        $this->same('status', 'trash', get_post_status($alone));

        // A type switched off in Polylang after its posts were linked keeps the links.
        $notes = [];
        foreach (['en', 'it', 'none'] as $name) {
            $made = $this->publish('a', 'off-' . $name, 'en', ['post_type' => 'lane_note',
                'declared' => ['multilingual' => false, 'languages' => ['en']]]);
            $notes[$name] = (int) ($made['post_id'] ?? 0);
        }
        pll_set_post_language($notes['en'], 'en');
        pll_set_post_language($notes['it'], 'it');
        $linked = array_diff_key($notes, ['none' => 0]);
        pll_save_post_translations($linked);
        $this->grouped($linked);
        $this->refused('delete_grouped',
            $this->send('a', '/content/delete', ['piece_id' => 'off-it', 'post_id' => $notes['it']]));
        $this->same('status of the linked note', 'draft', get_post_status($notes['it']));
        $done = $this->send('a', '/content/delete', ['piece_id' => 'off-none', 'post_id' => $notes['none']]);
        $this->same('note trashed', 'trash', $done['post_status'] ?? $done);
    }

    private function chosen_category(): void {
        $terms = [];
        foreach (['en', 'it'] as $code) {
            $terms[$code] = (int) wp_insert_term('Chosen ' . $code, 'category')['term_id'];
            pll_set_term_language($terms[$code], $code);
        }
        pll_save_term_translations($terms);
        update_option(CadenceContentRequest::CATEGORY_OPTION, $terms['en']);
        $ids = $this->publish_each('chosen', ['en', 'it', 'de']);
        delete_option(CadenceContentRequest::CATEGORY_OPTION);
        foreach ($terms as $code => $term) {
            $this->same("category of $code", [$term], wp_get_post_categories($ids[$code]));
        }
        // No German translation of the choice: German's default category, as when unset.
        $this->same('category of de', [(int) pll_get_term((int) get_option('default_category'), 'de')],
            wp_get_post_categories($ids['de']));
    }

    // ---- sending ---------------------------------------------------------

    private function publish(string $who, string $piece, string $language, array $with = []): array {
        return $this->send($who, '/content', $with + [
            'piece_id' => $piece, 'language' => $language, 'post_type' => 'post', 'status' => 'draft',
            'title' => 'Title ' . $piece, 'content' => '<p>Text of ' . $piece . '</p>',
            'declared' => ['multilingual' => true, 'languages' => array_values(array_unique(['en', $language]))],
        ]);
    }

    /** @return array<string, int> language => the id of the draft made in it */
    private function publish_each(string $piece, array $languages, string $who = 'a'): array {
        $ids = [];
        foreach ($languages as $code) {
            $made = $this->publish($who, $piece . '-' . $code, $code);
            $this->same("placed for $code", [$code], $made['placed'] ?? $made);
            $ids[$code] = (int) ($made['post_id'] ?? 0);
        }
        return $ids;
    }

    /** The link plan over these posts, the first one its source. */
    private function plan(string $who, array $ids, ?callable $alter = null): array {
        $source = (string) array_key_first($ids);
        $members = [];
        foreach ($ids as $code => $id) {
            $members[] = ['post_id' => $id, 'language_code' => $code, 'element_type' => 'post_post',
                          'source_language_code' => $code === $source ? null : $source];
        }
        return $this->send($who, '/translation-group', [
            'trid' => null, 'create_group' => true, 'source' => array_shift($members),
            'translations' => $members, 'piece_id' => 'plan-' . $source], $alter);
    }

    /** Sign one body, send it, and drop every post this process had cached. */
    private function send(string $who, string $route, array $body, ?callable $alter = null): array {
        $key = $this->keys[$who];
        // A second apart from the last one: the same body signed twice in one
        // second is one request, and is refused as already spent.
        $body += ['site' => CadenceAttestation::site(),
                  'issued_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 200 + $this->ticks++)];
        $material = CadenceAttestation::material($route, self::signed($route, $body));
        $signature = sodium_crypto_sign_detached(CadenceAttestation::digest($material), $key['sk']);
        $response = wp_remote_post($this->url . '/wp-json/cadence/v1' . $route, [
            'timeout' => 30,
            'headers' => [
                'Content-Type'             => 'application/json',
                CadenceKey::HEADER         => $key['secret'],
                CadenceAttestation::HEADER => 'v1 ' . self::KID[$who] . ' '
                    . rtrim(strtr(base64_encode($signature), '+/', '-_'), '='),
            ],
            'body' => wp_json_encode($alter === null ? $body : $alter($body)),
        ]);
        wp_cache_flush();
        if (is_wp_error($response)) {
            throw new RuntimeException($route . ': ' . $response->get_error_message());
        }
        $answer = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($answer)) {
            throw new RuntimeException($route . ' answered no JSON: '
                . substr(wp_remote_retrieve_body($response), 0, 300));
        }
        return $answer;
    }

    private static function signed(string $route, array $body): array {
        if ($route === '/translation-group') {
            $fields = CadenceAttestation::link_fields($body);
            if (is_string($fields)) {
                throw new RuntimeException($fields);
            }
            return $fields;
        }
        $out = [];
        foreach (CadenceAttestation::FIELDS[$route] as $name) {
            $optional = strncmp($name, CadenceAttestation::OPTIONAL, 1) === 0;
            $name = $optional ? substr($name, 1) : $name;
            if (!$optional || array_key_exists($name, $body)) {
                $out[$name] = is_bool($body[$name]) ? ($body[$name] ? 'true' : 'false') : $body[$name];
            }
        }
        return $out;
    }

    // ---- reading the site back -------------------------------------------

    /** A post somebody wrote in WordPress, in a language they chose. */
    private function by_hand(string $language, string $status): int {
        $id = wp_insert_post(['post_title' => 'By hand ' . $language, 'post_content' => '<p>By hand</p>',
                              'post_status' => $status, 'post_type' => 'post', 'post_author' => 1], true);
        if (is_wp_error($id)) {
            throw new RuntimeException($id->get_error_message());
        }
        pll_set_post_language($id, $language);
        return $id;
    }

    /** @return array<string, int> */
    private function group(int $id): array {
        $group = pll_get_post_translations($id);
        ksort($group);
        return $group;
    }

    /** Each of these posts is in a group of exactly these posts. */
    private function grouped(array $ids): void {
        ksort($ids);
        foreach ($ids as $code => $id) {
            // A post alone is a group of itself, or no group at all.
            $this->same("group of $code", $ids, $this->group($id) ?: [$code => $id]);
        }
    }

    /** @return list<int> */
    private function posts_of(string $piece): array {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s ORDER BY post_id",
            CadenceContentRequest::META, $piece)));
    }

    /**
     * Every post carrying a row that says whose piece it is. The spent record of
     * a rewrite is not one: it stays after a release, so a captured confirmation
     * never serves again.
     *
     * @return list<int>
     */
    private function stamped(): array {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) ORDER BY post_id",
            CadenceContentRequest::META, CadenceContentRequest::KEY_META, CadenceAdoptRequest::ADOPTED_META)));
    }

    // ---- saying what went wrong ------------------------------------------

    private function same(string $what, $expected, $actual): void {
        if ($expected !== $actual) {
            $this->failures[] = sprintf('%s: expected %s, got %s', $what,
                wp_json_encode($expected), wp_json_encode($actual));
        }
    }

    private function refused(string $code, array $answer): void {
        $this->same('refusal', $code, $answer['code'] ?? $answer);
    }
}

// The site calls itself https, as the connector asks, and its container serves
// plain HTTP on its own network.
exit((new PolylangLane('http://' . CadenceAttestation::site()))->run() ? 0 : 1);

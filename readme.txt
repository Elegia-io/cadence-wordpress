=== Cadence Connector ===
Contributors: elegiaio
Tags: rest-api, wpml, multilingual, drafts, translation
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.21.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Receives articles from Cadence, Elegia's content system, as WordPress drafts, with each language version linked as a WPML or Polylang translation.

== Description ==

Cadence is Elegia's content system. It drafts, translates and reviews articles
in a brand's own voice, starting from what the brand has already published.
This plugin is how those articles reach your site: Cadence sends each finished
piece to WordPress as a draft for you to review and publish, and links its
language versions as WPML or Polylang translations so nobody has to do it by hand.

Neither WPML nor free Polylang documents a REST endpoint for creating or linking
translated posts, so the language variants of a piece never become each other's
translations without somebody linking them by hand. This plugin exposes an
endpoint that writes that relationship through WPML's own
`wpml_set_element_language_details` action or Polylang's
`pll_save_post_translations` function, plus endpoints to create a piece as a draft or pending post and to replace one it
created.

Callers authenticate with a connector key issued on the settings screen, not as
a WordPress user, and every request carries an Ed25519 signature over its own
bytes: the key says a caller may write here, the signature says this body is
the one that caller composed. A request that disagrees with the site's state
is refused rather than reconciled: a duplicate identifier, a language the site
does not run, a post this key did not create.

Nothing else is added: no post types, no front-end output, no telemetry, and no
network requests of its own. The plugin never calls out; it only answers.

The translation-linking endpoint supports WPML 4.5 or newer. The plugin checks
that WPML's translation hooks are present, not which WPML version is installed,
so an older WPML is not refused, but it is outside the supported range. Only
WPML's core plugin is used, not the String Translation or Translation Management
add-ons.

Polylang free 3.9 or later is supported; Polylang Pro is not needed. The plugin
checks that Polylang is there, not which version is installed. A post type other
than posts and pages must be enabled for translation in Polylang's settings.
Free Polylang does not let two languages share a slug. The language in a
subdirectory of the URL is supported; a subdomain or a domain per language has
not been tested. A site with WPML and Polylang both active is refused.

Monolingual sites run the same plugin with neither. Whether a site is
multilingual must be declared in the request rather than detected here.

Source, full endpoint reference and the security model:
https://github.com/Elegia-io/cadence-wordpress

== Installation ==

1. Install through **Plugins → Add New**, or upload the plugin directory to
   `wp-content/plugins/`.
2. Activate it. The ten endpoints go live under `/wp-json/cadence/v1/`.
3. Go to **Settings → Cadence Connector** and issue a connector key: give it a
   label naming the tenant, tick the capabilities it needs, choose the byline
   its posts carry and the post types it may create posts in.
4. The key is shown once and never again; the site stores only a SHA-256 of it.
   Callers present it as an `X-Cadence-Key` header.

== Frequently Asked Questions ==

= Does the plugin send anything anywhere? =

No. It answers requests and makes none of its own. It has no update-fetching
code of its own either: updates arrive through WordPress.org like any other
hosted plugin.

= Does it need WPML or Polylang? =

Only a multilingual site does: WPML 4.5 or newer, or Polylang 3.9 or later.
Creating drafts and replacing work on a monolingual site with neither. There, a
piece must be in the language of the site's locale.

= Can I run WPML and Polylang together? =

No. Each keeps its own record of a post's language, so the connector refuses
to create or link while both are active.

= Does it work with WPML's "Translate Everything Automatically"? =

No. The connector refuses to create or replace a post while WPML's
"Translate Everything Automatically" mode is on, because WPML would then
machine-translate each piece by itself. Switch the mode off in WPML first.

== Changelog ==

= 0.21.0 =
* New setting under **Settings → Cadence Connector**: the category new posts
  go into. On a WPML or Polylang site a post goes into that category's
  translation in its own language; where there is none, and when nothing is
  chosen, WordPress's default category applies, as before.

= 0.20.0 =
* Polylang (free, 3.9 or later) is supported: a piece can be placed
  as a draft in any enabled language, translations are linked, and reading, adopting, releasing
  and deleting work as they do with WPML. WPML and Polylang active together
  are refused.
* With neither WPML nor Polylang, `/content` accepts only the language of the
  site's locale and refuses any other (`unsupported_language`). Check the site
  language under **Settings → General** before upgrading.
* A repeated `/content` request is answered only with a post in the asked
  language; otherwise it is refused (`language_disagreement`).
* A page, or a post of another hierarchical type, can be adopted only after an
  administrator picks **Offer to Cadence** for it.
* A key works only on post types that are viewable and support a title and an
  editor. This also applies to keys already issued.
* A `retranslate` on a posts table that is not InnoDB is refused
  (`retranslate_not_transactional`).
* Refusals name only the posts the key can read, and no translation group
  numbers. Another key's adoption in progress is no longer disclosed.
* Ships `wpml-config.xml`, so WPML does not copy the connector's post meta to
  translations.
* A slug change now fires `post_updated`, so SEO and redirect plugins learn the
  new address. A refused write no longer leaves the unsaved text in the cache.
* Deleting the plugin removes its rows from the options table and every page
  offer.

= 0.19.0 =
* Every endpoint now answers only over HTTPS. A request over plain HTTP is
  refused (`https_required`, 403) and nothing is read or written. Behind a
  proxy that ends TLS, see the README before upgrading.
* `/content` and `/translation-group` now require the signed body to name
  this site and a time (`site`, `issued_at`), like the other endpoints. Upgrade
  the sending service and this plugin together: each refuses the other's
  older requests.
* A signed request is served once. The same request sent again within its
  five-minute window is refused (`request_spent`, 409); a retry signs again.
* The unsigned-publish exemption now lapses 30 days after it is ticked
  (`exempt_expired`). The settings page shows when.
* A slug change (`/content/reslug`) now writes the slug and nothing else. It
  used to save the whole post again, and WordPress's HTML filter then removed
  markup it does not allow from the title, content and excerpt: an embedded
  map, booking form or Custom HTML block was lost on a slug change. The post's
  "last modified" time no longer changes on a slug change.
* A slug that WordPress cleans down to nothing (`!!!`) is now refused
  (`bad_reslug`) instead of being replaced by one made from the title.
* A replace (`/content/replace`) now writes only the title, content and, when
  sent, the excerpt. An excerpt it does not send is no longer passed through the
  HTML filter, and keeps its backslashes. If something else on the site changes
  any other field of the post while the replace is saved, the replace is
  refused (`update_failed`) and nothing is written.

= 0.18.0 =
* A replace that carries a `retranslate` confirmation (the client asked for a
  new translation and has not seen it) now changes only a draft or a pending
  post. On a published, scheduled, private or any other post it is refused
  (`retranslate_live`, 403) and nothing is written. A replace whose
  confirmation is `text` works as before.
* The read endpoint (`/content/read`) now returns the post's `post_status`.

= 0.17.1 =
* Fixes backslashes being dropped from posts the connector writes. Creating a
  post (`/content`) and replacing one (`/content/replace`) now keep every
  backslash in the title, content, excerpt and piece identifier: `1\95` used
  to be saved as `195`. A slug change (`/content/reslug`) now passes its slug
  to WordPress the same way; WordPress still removes backslashes from slugs.
* A post created before this fix was saved with any backslash in its piece
  identifier dropped. A retry of that request no longer finds the post and
  creates a second one, so check for a duplicate if your identifiers hold `\`.
* The connector's tests now check the delete route's signing format against
  the sending service's own example.

= 0.17.0 =
* The connector now only creates drafts and pending posts. A request to publish
  is refused (`status_not_allowed`, 403), and so is any other status. You
  publish in WordPress.

= 0.16.1 =
* Tested with WordPress 7.2.
* Fixes a PHP 8.6 deprecation (null array offset) when the connector refuses a
  request with no error code.

= 0.16.0 =
* Publishing and replacing refuse while WPML's "Translate Everything
  Automatically" mode is on, with `wpml_translate_everything_on` (409) and a
  reason that says to switch the mode off. Where WPML is active and will not
  say whether the mode is on, they refuse with
  `wpml_translate_everything_unknown` (409). Nothing is written either way.
  A site with no WPML is unaffected.

= 0.15.0 =
* The post edit screen shows a "Confirmed rewrites" box on any post that has
  taken a confirmed rewrite, newest first, each in the site's own words:
  "client confirmed this text", "client asked for a new translation",
  "client confirmed this slug change", or "the kind of confirmation could not
  be read". It is read-only, appears only to users who can edit that post,
  and is absent on posts with no confirmed rewrite. The site records no time
  for a confirmation, so the box shows none.

= 0.14.0 =
* The replace endpoint accepts an optional, signed `confirmation_kind` with
  the confirmation: `text` when the client confirmed the exact new text,
  `retranslate` when the client asked for a fresh translation and did not
  see the result. Absent means `text`, so existing callers are unchanged.
  Any other value, or the field without the confirmation, is refused.
* The site records the kind beside each spent confirmation and the replace
  answer carries it as `confirmation_kind`. Confirmations recorded before
  this version read as `text`; a slug change records its own kind.

= 0.13.0 =
* The replace endpoint requires the client's signed confirmation
  (`overwrite_adopted`, `site`, `issued_at`) for every rewrite, of a post
  this connector delivered as well as an adopted one. A delivered post
  rewritten without it is refused with `rewrite_unconfirmed`.
* The replace endpoint takes no unsigned-publish exemption: a key carrying
  it is refused with no signature, as on the read, slug-change and adopt
  endpoints.

= 0.12.0 =
* The adopt endpoints answer `adopt_piece_taken` only when the piece is on
  another post this key published or adopted. A piece id is the key's own
  name for its piece, as on the publish endpoint, so the same id on another
  key's post no longer refuses, and the answer no longer tells a key whether
  a piece id exists anywhere on the site.

= 0.11.0 =
* The adopt endpoints answer one code, `adopt_post_out_of_scope`, and one
  sentence naming no id, for a post that is absent, of a type or in a state
  the key may not adopt, one of the site's own pages, or carrying another
  key's rows. `post_missing`, `adopt_post_type_out_of_scope`,
  `adopt_post_unavailable` and `adopt_site_page` are gone from them.
  `post_already_identified` now means the post carries this key's own rows.
* A key's release answers `not_adopted`, with no id, for an absent post as
  for one it did not adopt.
* The replace and slug-change endpoints refuse a post in a status that is
  not placed (trash, auto-draft and the like) with `post_out_of_scope`, as
  the read endpoint already does.

= 0.10.0 =
* The replace and slug-change endpoints answer one code, `post_out_of_scope`,
  and one sentence naming no id, for a post that is absent, not published or
  adopted through this plugin, or made by another key. `replace_other_key` is
  gone and `post_missing` no longer comes from these two endpoints. A key's own
  piece in a post type it does not reach still answers
  `existing_post_type_out_of_scope`.

= 0.9.0 =
* New endpoint to read one post, signed and bound to this site and a short
  time window, for a key allowed to rewrite that post.
* The replace endpoint accepts an optional excerpt, SEO title and SEO
  description, each signed when present.
* New endpoint to change a post's slug, signed and confirmed once, and only
  from the slug the caller saw. WordPress keeps redirecting the old address of
  a published post, as it does for any slug change.

= 0.8.0 =
* New capability, `content.adopt`, and four endpoints to use it: preview then
  adopt a post this connector did not create, by pasting its wp-admin edit
  link or its public permalink, so it can become the source of a translation
  group; preview then release one, undoing an adoption. A "Release from
  Cadence" row action does the same from the posts list in wp-admin.
* Rewriting an adopted post's title or text through the replace endpoint now
  needs a signed, time-limited, one-time confirmation from the caller.
* Signed adopt, release and rewrite requests name the site by host and path,
  so two installs on one host cannot accept each other's requests.
* Trashed pieces are now found by the duplicate-piece lookup, so a piece
  already trashed on the site is not published a second time.
* A status or password change made by hand while a rewrite is in flight is no
  longer reverted by that rewrite.
* Revisions, attachments and other posts that are not ordinary content are
  now refused by the endpoints that publish, replace and link, instead of
  being acted on.
* A translation group now holds one post type only; linking a plan that mixes
  types is refused.
* The settings screen no longer uses dashes.
* An attestation public key already attached to one connector key is refused
  on another, so each connector key needs its own signing key.
* Fixed: the settings screen could fail to load for a key whose id was all digits.

= 0.7.0 =
* The translation-linking route now requires an Ed25519 attestation over the
  plan's own bytes, as the publishing and replacing routes already did.
* Connector keys carry the post types they may reach; a key that no longer
  publishes a type no longer links it either.

== Upgrade Notice ==

= 0.21.0 =
Adds an optional setting for the category new posts go into. Nothing changes until you choose one.

= 0.20.0 =
Adds Polylang. Without WPML or Polylang, a piece must now be in the site's language. Pages must be offered before adoption. Keys no longer work on post types without a title, editor or public view. A retranslate needs InnoDB.

= 0.19.0 =
The site must answer over HTTPS, and the Cadence sending service must be on its matching release: each refuses the other's older requests. Upgrade both together.

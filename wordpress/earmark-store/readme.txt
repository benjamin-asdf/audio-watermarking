=== Earmark Store ===
Contributors: benjaminschwerdtner
Tags: music, licensing, audio player, woocommerce, watermark
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell your music with a licence. Upload a track, choose licences and prices, and get a player with buy buttons.

== Description ==

Earmark Store turns WooCommerce into a small music store for producers.

* Upload the original of a track in the product editor. Large files work even if your host limits uploads.
* Choose licences and prices: ready-made ones or your own. Each licence becomes a variation of the product.
* Every file is marked with an inaudible ID by the service earmark, so that a track found somewhere can be traced back to you and its licence.
* A player with waveform and playlist, as a block or with the shortcode `[earmark_player]`. Visitors only ever hear the marked preview.
* After payment the buyer gets the marked file and the text of exactly the licence version they bought.
* Optional: personal copies. Every buyer gets a file with its own ID.
* Exclusive licences are sold once. Afterwards the track leaves the store; earlier sales stay valid.
* Refunds close the download and, with personal copies, revoke the purchase ID.

The ready-made licences are drafts and have not been checked by a lawyer. This is shown to you and to buyers.

= Shortcode =

`[earmark_player ids="12,15" category="lofi" limit="10" buy="no"]`, all optional. Without `ids` it shows your newest tracks.

= External service =

The plugin needs an account at [earmark](https://benjamin-schwerdtner.de/earmark/) and sends data to it over HTTPS:

* when you add a track: the original audio file, artist, title, the address of the product page, licence, and ISRC and contact if you entered them. Artist, title, link, licence, ISRC and contact become a public record. The audio is deleted there as soon as it has been marked; results are deleted once your shop has fetched them, after 24 hours at the latest.
* when you change these details: the new details.
* for each sale, only if personal copies are switched on: the original audio file, the licence and a random buyer number. Never the buyer's name, email address or order. A refund sends the request to revoke that purchase.
* to load the list and texts of licences: nothing but the request itself.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Sign in on the earmark website and create an API key for a store.
3. Go to Earmark > Setup, paste the key, choose your usual licences and prices, and save.
4. Go to Earmark > Add track, choose the audio file, and publish. The track can be bought as soon as it is marked, usually after a few minutes.
5. Add the block "Earmark player" to a page.

= For administrators: wp-config.php =

* `define( 'EARMARK_STORE_API_KEY', '...' );` keeps the key out of the database.
* `define( 'EARMARK_STORE_DIR', '/path/outside/the/web/folder' );` sets the folder for private files. Set it before the first upload, or move the files along.

== Frequently Asked Questions ==

= Where are my original files? =

In a private folder next to your WordPress folder or, if your host does not allow that, in a folder with a random name in uploads. In both cases every file starts with a line of code that makes the web server answer "403 Forbidden", also on nginx. The plugin tests this and accepts no audio if the test fails. The setup page shows the folder. Include it in your backups. Some security scanners report these files because they end in .php and contain binary data; that is expected.

= What happens when I delete the plugin? =

Settings and the API key are removed. Your originals, the buyers' files and the sales data stay on the server and are found again after a new installation, unless you tick "If I delete this plugin, also delete all original audio, buyers' files and sales data" on the setup page first.

= A buyer waits for a personal copy. What can I do? =

The copy is made in the background and retried for several hours. The order shows the state and a "Try again now" button. You get an email if it finally fails. Background work depends on WP-Cron: on a site with very few visitors, set up a real cron job.

= Somebody paid after the track had been sold exclusively. =

This can happen with slow payment methods such as bank transfer: the first paid order wins. Nothing is delivered for the later one, the order gets a note, and you get an email asking you to refund it.

= Can I undo a refund? =

No. A revoked purchase stays revoked. The buyer has to order again.

== Screenshots ==

1. Setup page
2. Adding a track
3. Playlist with licences

== Changelog ==

= 0.1.0 =
* First version.

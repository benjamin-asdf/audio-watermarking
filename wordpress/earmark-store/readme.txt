=== Earmark Store ===
Contributors: benjaminschwerdtner
Tags: music, licensing, audio player, woocommerce, watermark
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell your music with a licence. Upload a track, choose licences and prices, and get a player with buy buttons.

== Description ==

Earmark Store turns WooCommerce into a small music store for producers.

* Upload the original of a track in the product editor: WAV, FLAC, AIFF or MP3, up to 300 MB and about 15 minutes per track. Large files work even if your host limits uploads.
* Choose licences and prices: ready-made ones or your own. Each licence becomes a variation of the product.
* Every file is marked with an inaudible ID by the service earmark, so that a track found somewhere can be traced back to you and its licence.
* A player with waveform and playlist, as a block or with the shortcode `[earmark_player]`. Visitors only ever hear the marked preview.
* After payment the buyer gets the marked file and the text of exactly the licence version they bought.
* Exclusive licences are sold once. Afterwards the track leaves the store; earlier sales stay valid.
* Refunds close the download and, with personal copies, revoke the purchase ID.
* A music page for all your tracks, made with one click, in three looks: Catalogue (dark), Beat store (light), Artist. Colours, font and corners can be changed, with a preview.

= Modules =

Switch on what you need under Earmark > Modules. Switching off hides a module and deletes nothing.

* Albums and playlists: pages with a cover, a description, tracks in your order and "Play all". Buyers still license single tracks.
* Tags and search: genre, mood, instrument, keywords, BPM and key; visitors search and filter, also without JavaScript.
* Tag suggestions (AI): earmark listens to a track and suggests tags, BPM and key. Nothing is public until you confirm it.
* Purchase IDs: every buyer gets a personal copy with its own ID. Buyers of a free licence (price 0) always get the shared file.

The ready-made licences are drafts and have not been checked by a lawyer. This is shown to you and to buyers.

= Shortcode =

`[earmark_player ids="12,15" album="7" category="lofi" limit="10" buy="no" look="beats"]`, all optional. Without `ids` or `album` it shows your newest tracks.

`[earmark_catalogue look="catalogue" per_page="25"]` shows everything, with albums, search and filters if they are switched on. Looks: catalogue, beats, artist.

= External service =

The plugin needs an account at [earmark](https://benjamin-schwerdtner.de/earmark/) and sends data to it over HTTPS:

* when you add a track: the original audio file, artist, title, the address of the product page, licence, and ISRC and contact if you entered them. Artist, title, link, licence, ISRC and contact become a public record. The audio is deleted there as soon as it has been marked; results are deleted once your shop has fetched them, after 24 hours at the latest.
* when you change these details: the new details.
* for each sale, only if personal copies are switched on: the original audio file, the licence and a random buyer number. Never the buyer's name, email address or order. A refund sends the request to revoke that purchase.
* only if tag suggestions are switched on: the original audio file once more. It is deleted there right after the analysis.
* to show how much of your plan is used: nothing but the request with your API key.
* to load the list of licences, their texts and the vocabulary for tags: nothing but the request itself.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Sign in on the earmark website and create an API key for a store.
3. Go to Earmark > Setup, paste the key, choose your usual licences and prices, and save.
4. Go to Earmark > Add track, choose the audio file (up to 300 MB and about 15 minutes per track), and publish. The track can be bought as soon as it is marked, usually after a few minutes.
5. Go to Earmark > Look, choose a look and create your music page.

= For administrators: wp-config.php =

* `define( 'EARMARK_STORE_API_KEY', '...' );` keeps the key out of the database.
* `define( 'EARMARK_STORE_DIR', '/path/outside/the/web/folder' );` sets the folder for private files. Set it before the first upload, or move the files along.

== Frequently Asked Questions ==

= Where are my original files? =

In a private folder next to your WordPress folder or, if your host does not allow that, in a folder with a random name in uploads. In both cases every file starts with a line of code that makes the web server answer "403 Forbidden", also on nginx. The plugin tests this and accepts no audio if the test fails. The setup page shows the folder. Include it in your backups. Some security scanners report these files because they end in .php and contain binary data; that is expected.

= What happens when I delete the plugin? =

Settings and the API key are removed. Your originals, the buyers' files and the sales data stay on the server and are found again after a new installation, unless you tick "If I delete this plugin, also delete all original audio, buyers' files, sales data, albums and tags" on the setup page first.

= A buyer waits for a personal copy. What can I do? =

The copy is made in the background and retried for several hours. The order shows the state and a "Try again now" button. You get an email if it finally fails. Background work depends on WP-Cron: on a site with very few visitors, set up a real cron job.

= Marking or a personal copy fails with "Your web host ended the transfer". What now? =

Your host stops requests that take long, and sending a large file to earmark can take several minutes. After seven tries the plugin gives up and tells you. Ask your host to allow background requests of 15 minutes, or to run WP-Cron from the command line. A smaller file, such as FLAC instead of WAV, helps too.

= When does a buyer get the download? =

As soon as the money is there. Most payment services report that by themselves. An order "On hold" (bank transfer, cheque) is delivered when you or a banking plugin set it to "Processing" or "Completed". Cash on delivery, and services that do not report the payment, leave the order at "Processing": it waits, you get an email, and the buyer reads why. Set it to "Completed" when you have the money. Free orders are delivered at once.

= My payment service only authorises the payment, and I capture it later. =

Capture the payment first. If you set the order to "Processing" or "Completed" by hand before that, you confirm that you have the money, and the buyer gets the track. If the capture fails afterwards and the order becomes "Failed", the download is closed, but the buyer may already have the file.

= What if a payment is taken back, or I cancel an order that was paid? =

When a paid order becomes "Cancelled" or "Failed", its downloads are closed, purchase IDs are revoked and an exclusive licence is free again, as with a refund; the order gets a note. If the order is paid again later, or you set it to "Completed", the buyer gets the track again under the old links, with a new purchase ID if you use them. If the track has been sold exclusively to somebody else in the meantime, nothing is delivered and you are asked to refund it.

= Somebody paid after the track had been sold exclusively. =

This can happen with slow payment methods such as bank transfer: the first paid order wins. Nothing is delivered for the later one, the order gets a note, and you get an email asking you to refund it.

= What happens when my earmark plan is used up? =

Tracks that are for sale stay for sale. A new track is saved with its audio, licences and prices and waits; it is marked as soon as your plan has room. If your plan has no purchase IDs, buyers get the track's marked file instead of a personal copy.

= Can my theme change the album pages? =

Yes. Add the templates `single-earmark_album` and `archive-earmark_album` to your theme and use the block or shortcode "Earmark player" there. Without them the plugin shows its own page between your theme's header and footer.

= Can I undo a refund? =

No. A refunded purchase stays revoked, whatever happens to the order. The buyer has to order again.

== Screenshots ==

1. Setup page
2. Adding a track
3. Music page, look Catalogue
4. Album page
5. Modules

== Changelog ==

= 0.2.0 =
* Music page and three looks.
* Modules: albums and playlists, tags and search, tag suggestions, purchase IDs.
* The product page shows licence cards instead of a dropdown.
* One player per page with a queue.
* The public record of a track lists all licences it is offered under, and none after an exclusive sale.
* Tracks are delivered only when the money has arrived; an order that is cancelled or fails after the payment ends its sales.
* Shows your earmark plan; tracks wait instead of failing when it is used up.

= 0.1.0 =
* First version.

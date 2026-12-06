=== Mera Image Compressor ===
Contributors: vigyapanwaale
Tags: compress images, image size limit, resize images, performance, media
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Set a maximum file size in KB (default 200 KB) and compress JPEG, PNG and WebP images towards it, on your own server.

== Description ==

Most image optimizers ask you to pick a quality level, so you never know how big the files will end up. Mera Image Compressor works the other way round: **you set a maximum file size in KB** (for example 200 KB), and every JPEG, PNG and WebP file, including every thumbnail size, is compressed towards that limit.

It compresses images **on your own server** with the image library WordPress already uses (Imagick or GD). There's no account, no API key, no monthly limit, and your images never leave your site.

= How it reaches the size limit =

1. Very large photos are first resized to a maximum width (1920 px by default).
2. JPEG and WebP quality is lowered step by step, only as far as needed, and never below a minimum quality you choose (45 by default).
3. PNGs over the limit are reduced to a 256-colour palette, keeping transparency.
4. If the file is still too big, the image is scaled down, but never narrower than a minimum width you choose (800 px by default).

If an image can't reach the limit without going below your minimum quality or width, the plugin keeps the smallest version it made and marks the image **"Still over limit"**, so you can see exactly which images need attention. It never ruins an image just to hit a number.

= Features =

* **Size budget, not quality presets.** Set the limit in KB and the plugin works out the settings for each file.
* **Automatic on upload.** The main image and every thumbnail size are compressed as soon as you upload.
* **Your existing library too.** Compress everything with one click, or let the background job work through it every 5 minutes.
* **Clear results.** A Media Library column shows each image's status, file size and space saved, and the settings page counts images that are still over the limit.
* **Backups and restore.** Images are backed up to a protected folder before compression and can be restored one by one from the Media Library list view.
* **Optional: delete big originals.** WordPress keeps the full-size upload next to the copy your site displays. You can have it deleted to save disk space.
* **WP-CLI support** for large libraries: `wp vigic compress`, `wp vigic compress --recheck`, `wp vigic stats`.

= What it doesn't do =

* GIF and SVG files are not compressed. They are left exactly as they are.
* It does not convert images to other formats such as WebP or AVIF.

= Privacy =

This plugin does not connect to any external service, does not collect any data and does not track users. All processing happens on your server.

== Installation ==

1. Go to Plugins > Add New, search for "Mera Image Compressor", then install and activate it.
2. Go to Media > Image Compressor and click "Compress all images now".
3. New uploads are compressed automatically from now on.

== Frequently Asked Questions ==

= Will it change how my images look? =

The plugin only lowers quality as far as needed to reach your limit, and it starts at quality 82, which looks the same as the original for most photos. You can raise the minimum quality in the settings.

= Some images say "Still over limit". What can I do? =

They couldn't reach the limit at your minimum quality and minimum width. Lower either setting, then click "Re-check all images". Large photos saved as PNG get much smaller if you upload them as JPEG or WebP instead.

= Can I undo the compression? =

Yes, as long as backups are turned on (they are by default). Use "Restore backup" in the Media Library list view. Backups are stored in a protected folder inside wp-content/uploads/vigyapan-image-compressor/.

= Does it need an API key or a paid account? =

No. Everything runs on your own server.

= My server doesn't have Imagick or GD. =

The settings page will tell you if no image library is available. Ask your host to enable the PHP Imagick or GD extension.

= The background job isn't running. =

WP-Cron only runs when your site gets visits. On low-traffic sites, use the "Compress all images now" button or set up a real server cron job for wp-cron.php.

= My page still shows the old, larger image. =

Clear your page cache or CDN so visitors get the new files.

== Screenshots ==

1. Settings page with library stats and one-click bulk compression.
2. Compression column in the Media Library list view.

== Changelog ==

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release.

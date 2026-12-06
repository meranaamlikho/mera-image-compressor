# Mera Image Compressor

Free WordPress plugin that keeps every image in your Media Library under a file size you choose
(200 KB by default), including all thumbnail sizes. Runs on your own server. No API key, no account,
no monthly limit, and your images never leave your site.
Built by **Vigyapan Waale**.

## Download

**[Download mera-image-compressor.zip (latest release)](https://github.com/meranaamlikho/mera-image-compressor/releases/latest)**

Open the link, then under **Assets** click `mera-image-compressor.zip`.
Don't use GitHub's green "Code → Download ZIP" button. That file contains the whole repository and WordPress won't accept it.

## Install
1. In WordPress go to **Plugins → Add New → Upload Plugin**.
2. Choose `mera-image-compressor.zip`, click **Install Now**, then **Activate**.
3. Go to **Media → Image Compressor** and click **Compress all images now**.
4. New uploads are compressed automatically from then on.

Requires WordPress 6.0+ and PHP 7.4+, with the Imagick or GD extension (most hosts have one).

## How it works
You set a maximum file size in KB. For each image the plugin:
1. Resizes very large photos to a maximum width (1920 px by default).
2. Lowers JPEG and WebP quality step by step, never below your minimum quality (45 by default).
3. Reduces PNGs over the limit to a 256-colour palette, keeping transparency.
4. Scales the image down if it is still too big, never narrower than your minimum width.

Images that can't reach the limit are marked **Still over limit** so you can see why.

## Features
- Size budget instead of quality presets
- Automatic compression on upload, for the main image and every thumbnail
- One-click bulk compression of your existing library, plus a background job
- Media Library column showing status, size and space saved
- Backups and one-click restore
- Optional deletion of big original files
- WP-CLI: `wp vigic compress`, `wp vigic compress --recheck`, `wp vigic stats`

GIF and SVG files are left untouched. The plugin does not convert formats and does not contact any external service.

## License
GPL-2.0-or-later. See [LICENSE](LICENSE).

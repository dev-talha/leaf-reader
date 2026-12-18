# Leaf Reader - personal PDF library

A small single-user PHP/MySQL reader. The original supplied PDF is included unchanged for private reading, with its table of contents and 184 physical PDF pages (last page appears blank). Do not redistribute the book publicly without permission. The supplied reader design reference is included separately.

## Requirements
- PHP 8.1+ with pdo_mysql, fileinfo and sessions; MySQL 8+ or compatible MariaDB with JSON support.
- Modern browser (Chrome, Edge, Firefox, Safari); internet access to jsDelivr for PDF.js and StPageFlip. No Node build required.
- Writable `storage/` directory. PHP upload_max_filesize=100M and post_max_size=110M for large uploads.

## Local setup (Windows / XAMPP or other PHP installation)
1. Extract the ZIP. Start MySQL in XAMPP (or your preferred MySQL server).
2. Import `schema.sql` in phpMyAdmin (SQL tab/import), or run `mysql -u root -p < schema.sql`.
3. Set database credentials in `config.php` (or environment variables DB_HOST, DB_NAME, DB_USER, DB_PASSWORD).
4. Open a terminal in the project folder and run `php -S 127.0.0.1:8000 -t public` (use `C:\xampp\php\php.exe` if PHP is not on PATH).
5. Open http://127.0.0.1:8000 in your browser. The first book is already registered. Click Add PDF to upload other books.

## Hosting
Set the web document root to `public/` only. Keep config.php, schema.sql and storage/ outside the public document root. Use HTTPS and set a long unique READER_PASSWORD (or config access_password) before exposing the site on a network. The built-in PHP server is for local development only. Use a dedicated database account, not root, for hosting. This is a single-user prototype; it is not a multi-user SaaS. Do not publish the supplied copyrighted book.

## Features
- Library with title/author filter, PDF upload and progress per book.
- Four specified reading palettes, original-color mode and automatic system dark mode. Canvas color remapping retains the original PDF layout; colored illustrations may change. Original mode restores original colors.
- Automatic desktop spread / mobile single page, explicit single/double, scroll reading and experimental extracted-text mode.
- StPageFlip 2.0.7 page curl, mouse/touch interaction and 700ms animation; flat fallback if unavailable; keyboard arrows, page number (English/Bangla digits), progress slider, contents and keyword search with result links.
- Generated paper-like rustle WAV, volume and mute; browser requires interaction before audio playback.
- Brightness, warmth, text-mode contrast and size, texture, zoom, fullscreen and focus mode; reading timer and optional 20-minute eye break reminder.
- Per-book MySQL page/settings, bookmarks and page visit history, local browser fallback. In double mode the saved page is the first page of the spread. Scroll mode saves offset within the current page.
- PDF.js Web Worker and bounded canvas rendering around the current page; scroll mode uses lazy loading. PDF bytes are served via PHP (no HTTP range implementation; the file can be downloaded in full by PDF.js).

## Limitations / validation
PHP and JavaScript syntax checked. MySQL and real browser interaction were not tested in the generation environment, which has no pdo_mysql or MySQL server and cannot download CDN dependencies. Verify upload, persistence, mobile layout, page curl and search after installation. PDF.js 4.10.38 is pinned as a prototype dependency and is no longer upstream-supported; update to a supported version and test compatibility before network deployment. The text-mode extraction and search depend on PDF text encoding; some Bangla glyph mappings in the included PDF are imperfect, and scanned PDFs need OCR (not included). No full text selection overlay, IndexedDB PDF cache or offline mode is implemented. Sound is synthesized, not a recording of real paper. Large-PDF performance has not been benchmarked. No authentication brute-force protection is included; use local-only access or server-level access controls if deploying. To remove the included book for public deployment, remove its seed row and storage file and cover.

## Quick smoke test after installation
- Open the seeded book, enter 15 in Go to page; verify the chapter is visible.
- Switch all four palettes, scroll/single/double, zoom and sound.
- Turn a page, refresh, confirm resume; add a bookmark and reopen it from Search.
- Search an extractable term; click a result. Try the contents links if Bangla mapping prevents a match.
- Upload a second PDF, confirm its reading position is independent.
- Test at 390px and 1440px widths, including fullscreen and focus mode.

## Dependencies
PDF.js: https://github.com/mozilla/pdf.js (Apache-2.0)
StPageFlip: https://github.com/Nodlik/StPageFlip (MIT)

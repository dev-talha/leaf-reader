# Leaf Reader

A lightweight, distraction-free **PHP + MySQL + Docker** personal PDF library and realistic book reader powered by **PDF.js** and **StPageFlip**.

## Features

### Library & 3D Bookshelf
- **3D Standing Book Mockups:** Every book renders as a 3D paperback with front cover, spine crease, paper edge layers, and shadow. Book thickness scales dynamically with page count.
- **Public Reading, Admin-Only Management:** Visitors can browse, search, filter (`All` / `Reading` / `Finished`), and read books without logging in. Adding, editing, replacing PDFs/covers, and deleting books require **Admin Login**.
- **Cover Upload & Auto Page Detection:** Optional cover upload (`JPG`, `PNG`, `WebP`, recommended `600 × 900 px` 2:3 portrait, up to 5 MB) with live preview. PDF page count is auto-detected in the browser via PDF.js and on the server via PHP.
- **Search & Pagination:** Instant filtering for small shelves and automatic server-side pagination (`20` books per page) with cross-page search when the library exceeds 20 books.

### Realistic Book Reader
- **Reading Modes:** `Automatic` (2-page spread on desktop, 1-page on mobile), `Single page`, `Double page`, `Scroll reading` (centered), and `Extracted text mode`.
- **Realistic Page Flip & Dynamic Book Thickness:** Smooth 700ms curl animation via `StPageFlip` (`2.0.7`) with flat fallback, plus dynamic left/right stacked paper edges that shift thickness as you progress from the start to the end of a book.
- **Crisp Typography & Rendering:** Supersampled PDF.js canvas rendering with high-quality multi-step downsampling, contrast/ink optimization, and Bengali (`Noto Serif Bengali`, `Hind Siliguri`) font support.
- **Live Preview Reading Settings (`Aa`):** Non-blocking floating side panel with instant slider preview (`Zoom`, `Brightness`, `Warmth`, `Text contrast`, `Text size` in text mode, `Sound volume`), theme presets (`Sepia`, `Soft Light`, `Soft Green`, `Dark Reading`, `Automatic`, `Original PDF`), paper texture, 20-20-20 eye-break timer, and `Reset to defaults`.
- **Navigation, Audio & Persistence:** Synthesized paper rustle sound on both button clicks and mouse drags, keyword search inside text-based PDFs, TOC/outline navigation, bookmarks, reading history, and per-book MySQL + `localStorage` resume.

## Tech Stack
- **Backend:** PHP 8.3 (PDO MySQL, `fileinfo`, sessions, CSRF protection)
- **Database:** MySQL 8+ (`utf8mb4`)
- **Frontend:** Vanilla ES Modules, CSS 3D Transforms, [PDF.js](https://github.com/mozilla/pdf.js) (`4.10.38`), [StPageFlip](https://github.com/Nodlik/StPageFlip) (`2.0.7`)
- **Runtime:** Docker (`webdevops/php-nginx:8.3`) with bind mount (`./:/app`) and Nginx reverse proxy

## Quick Setup (Docker)

1. Clone the repository and copy the environment template:
   ```bash
   cp .env.example .env
   ```
2. Edit `.env` with your MySQL credentials and `ADMIN_PASSWORD`:
   ```env
   DB_HOST=mysql-main
   DB_NAME=leaf_reader
   DB_USER=leaf_reader
   DB_PASSWORD=your_strong_db_password
   READER_PASSWORD=
   ADMIN_PASSWORD=your_strong_admin_password
   ```
   - Leave `READER_PASSWORD` empty for public reading + admin-only uploads (`ADMIN_PASSWORD`).
   - Set `READER_PASSWORD` if you want the entire site behind a private password.
3. Import `schema.sql` into your MySQL instance:
   ```bash
   mysql -u root -p --default-character-set=utf8mb4 < schema.sql
   ```
4. Ensure `storage/` and `storage/covers/` are writable by the PHP/web user (UID `1000` in `webdevops/php-nginx`), then start the container:
   ```bash
   docker compose up -d
   ```
5. Point your reverse proxy (e.g., Nginx) to `127.0.0.1:8998` with `client_max_body_size 110M;` and set `public/` as the document root if hosting directly.

## Security Notes
- `.env`, uploaded PDFs (`storage/*.pdf`), and uploaded covers (`storage/covers/*`) are excluded via `.gitignore`.
- Never commit real database passwords, `ADMIN_PASSWORD`, or copyrighted PDF files to version control.

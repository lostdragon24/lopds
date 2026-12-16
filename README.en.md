# Little OPDS 📚

**Self-hosted e-book library for huge archived collections: a fast native scanner, a modern web UI and an OPDS catalog.**

[English](README.en.md) | [Русский](README.md)

- **Scanner** — written in C. Works with books stored inside ZIP/RAR/7Z archives
  without full extraction, imports INPX catalogs, runs on low-power hardware.
- **Web UI** — PHP + JavaScript. Built-in reader (FB2, EPUB, PDF via third-party
  JavaScript libraries), OPDS catalog, admin panel. Available in 5 languages
  (English, Russian, Ukrainian, Belarusian, Kazakh), auto-detected from the
  browser locale, manually switchable.

## Why Little OPDS?

Most self-hosted library servers expect neatly unpacked, per-book files.
Little OPDS is built for real-world "wild" collections: hundreds of thousands
of books packed in archives, messy metadata, duplicates everywhere. It was
developed and hardened against a real 406 GB collection (226 archives,
552,463 files) — every deduplication and parsing feature exists because a
real collection demanded it.

## ✨ Features

### Scanner
- 📁 Automatic scanning of book directories
- 📦 ZIP, RAR, 7Z support — books are read inside archives, no full extraction
- 📊 Metadata parsing: titles, authors, series, genres, descriptions
- 🗄️ SQLite and MySQL
- 🔍 Smart rescan: unchanged files are skipped via hash tracking
- 🔄 INPX import for library collections
- 📝 Full operation logging
- ⚙️ Optional duplicate detection (title + author, keeps the larger file)

### Web interface
- 🔎 Search with autocomplete, filters by author and genre
- 📖 Book pages with read / download, built-in browser reader
- 🔖 Bookmarks and quotes while reading online
- ⭐ Favorites and 1–5 star ratings
- 📚 Series pages, personal and smart shelves
- 📈 Collection statistics
- 🛠 Admin panel: settings, book management and editing, web upload with
  automatic metadata extraction (FB2/EPUB), author & book deduplication,
  orphaned files management, series management, optional download disabling
- 🌐 OPDS catalog + OpenSearch
- 🗣 5 interface languages

## 📚 Supported formats

| Format | Status |
|--------|--------|
| FB2    | ✅ Full metadata parsing |
| EPUB   | ✅ Full metadata parsing |
| PDF    | With `pdftotext` installed — reads metadata from the file; otherwise falls back to the filename. The web UI can also try OS tools (pdftotext, Ghostscript, ImageMagick) |
| TXT    | Partial (filename as title) |
| MOBI   | 🚧 Planned |

Archives: **ZIP, RAR, 7Z**

## 🚀 Benchmark

Dataset: **406.28 GB — 226 archives / 552,463 files**

| CPU | RAM | Storage | DB | Time (h:mm) |
|-----|-----|---------|----|-------------|
| Ky X1 8-core RISC-V | 8 GB | SSD | SQLite | 1:48 |
| Ky X1 8-core RISC-V | 8 GB | SSD | MySQL  | 2:32 |
| Intel Celeron 1007U @ 1.50GHz | 4 GB | HDD | SQLite | 4:27 |
| Intel Celeron 1007U @ 1.50GHz | 4 GB | HDD | MySQL  | 4:43 |


## 🛠 Under the hood

- **libarchive** — archive handling
- **SQLite3 / MySQL C API** — database
- **OpenSSL** — hashing (MD5, SHA1, SHA256, SHA512)
- **iconv** — encoding conversion (UTF-8, Windows-1251)

Architectures: x86_64, ARM (Raspberry Pi), RISC-V (Orange Pi RV2).
OS: Linux, FreeBSD, macOS, Windows (with minor tweaks).

## 📦 Installation

### Debian / Ubuntu package (amd64)

A prebuilt package is available in [`build/deb`](build/deb):

```bash
sudo apt install lopds_0.1.18_amd64.deb
```

### Building from source

Dependencies (Ubuntu/Debian):

```bash
sudo apt-get install libsqlite3-dev libarchive-dev libssl-dev libmysqlclient-dev libiconv-dev
# RISC-V (Orange Pi RV2): use default-libmysqlclient-dev instead of libmysqlclient-dev
```

Build:

```bash
make                # release build
make lto EXTRA_CFLAGS="-march=native -mtune=native"   # max optimization for your CPU
make debug          # debug build
make clean
```

> Note: MySQL vs MariaDB headers differ (`bool` / `my_bool`), which may cause build errors.

### Web interface

Serve the `www/` directory with PHP and your favourite web server.
A web-based installer is available in `www/install`.
Optional tools for PDF metadata: `pdftotext` (poppler-utils), Ghostscript, ImageMagick.

## ⚙ Configuration

Create `config.ini`:

```ini
[database]
type = sqlite              ; or mysql
path = ./books.db          ; for SQLite
; For MySQL:
; type = mysql
; host = localhost
; user = username
; password = password
; database = booklib
; port = 3306

[scanner]
books_dir = /path/to/your/books
log_file = ./scanner.log
rescan_unchanged = no
enable_inpx = yes
clear_database_inpx = no
hash_algorithm = md5       ; md5, sha1, sha256, sha512
log_level = info           ; debug, info, warning, error

; Batch size for DB inserts (depends on your RAM; 1,000–100,000 is optimal)
batch_size = 100

; Worker threads: for HDD use 1 (more threads = head thrashing);
; for SSD use CPU cores - 1 (one core is reserved for the DB thread)
num_workers = 4

; Find duplicates in the DB and replace them with larger files
; (slightly slower, but not significantly)
find_dup = no
```

Run:

```bash
./book_scanner              # auto-discovers config.ini
./book_scanner config.ini   # explicit config path
```

## 🖥 Web interface & OPDS


|Page                                                                                            |Description                                    |
|-----------------------------------------------------------------------------------------------------|--------------------------------------------|
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/index_searche.png)        |Home Search and navigation         |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/book_info.png)           |Book details Read download        |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/book_read.png)           |Built-in reader Read in the browser|
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/book_bokmark_and_citats.png)|Bookmarks & quotes While reading online                           |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/favorites.png)            |Favorites Personal collection                |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/ratings.png)|Ratings 1–5 stars             |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/bookmarks.png)            |Bookmark system - for online reading        |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/citats.png)              |Quotes - saved/selected quotes...           |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/stats.png)                |Collection statistics                       |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_dashboard.png)      |Main page - control panels                  |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_settings.png)      |General settings                            |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_book_edit.png)      |Book management                             |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_book_edit2.png)      |Editing book data                           |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_book_add.png)      |Adding a book via the web interface         |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_dedup_author.png)      |Author deduplication                        |
|![](https://raw.githubusercontent.com/lostdragon24/lopds/refs/heads/main/doc/admin_dedup_book.png)      |Book deduplication                          |


OPDS catalog: `http://your-server/api/opds.php` (with `www/` as document root).
OpenSearch is supported.

## 🔍 Fighting duplicates

- **`file_hash` is unique** in the `books` table — exact duplicates can't be added twice.
- **`find_dup = yes`** — the scanner matches duplicates by title + author and
  replaces the smaller stored copy with the larger file.
- **Admin panel:**
  - *Book deduplication* — exact duplicates and similar titles. Only DB records
    are removed; single files outside archives are moved to *Orphaned files*.
  - *Author deduplication* — merges similar names ("Толстой Лев", "Толстой Л.Н."),
    reassigning books to the merged author. Multiple selection with a chosen primary.

## 📊 Database schema

**books**: id, file_path, file_name, file_size, file_type, archive_path,
archive_internal_path, file_hash, title, author, genre, series, series_number,
year, language, publisher, description, added_date, last_modified, last_scanned.

**archives** — archive state tracking, change-detection hashes, per-file stats.
**book_ratings** — 1–5 ratings, bound to a browser fingerprint, revote protection.
**book_favorites**, **bookmarks** — per-browser personal data.

## 🧹 Maintenance

Regular DB optimization via crontab:

```bash
0 2 * * * php /path/to/www/cron/optimize_tables.php >> /var/log/library_optimize.log 2>&1
```

## ⚠️ Troubleshooting

MySQL/MariaDB connection drops due to FTS index cache overflow — tune in
`/etc/mysql/mariadb.conf.d/50-server.cnf` or `/etc/my.cnf`:

```ini
innodb_ft_cache_size = 67108864
innodb_ft_total_cache_size = 536870912
max_allowed_packet = 268435456
wait_timeout = 600
```

## 📄 License

GNU GPL v2 — see [LICENSE](LICENSE).

---
Little OPDS — made with ❤️ for book lovers and open source.

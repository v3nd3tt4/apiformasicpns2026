# AGENTS.md

Two-file PHP/Python app (no framework, no package manifests, no tests). Serves a filterable
CASN/CPNS "formasi" viewer over MySQL, and imports the dataset from the BKN API.

## Files

- `index.php` — the entire web app: HTML viewer, filters, pagination, and a JSON AJAX endpoint.
- `getFormasi.py` — downloads the BKN API payload and upserts it into MySQL (creates DB + tables).
- `data_formasi.json` — 54 MB committed payload (`{"data": [...]}`, ~21k records). Do not `cat` it,
  print it whole, or reformat it; inspect single records with a small Python snippet.
- `.env` — DB credentials, loaded by both scripts (untracked). `.htaccess` blocks web access to it.

## Commands

```powershell
pip install requests mysql-connector-python   # or: pymysql
python getFormasi.py                          # download + import
python getFormasi.py --skip-download --file data_formasi.json   # import existing JSON only
python getFormasi.py --skip-import            # download only
```

`getFormasi.py` creates the `db_formasicpns` database and tables on first run, so no separate SQL
step. Serve `index.php` through Laragon/Apache (or `php -S 127.0.0.1:8000`) and open the root URL.

## Environment / database

Both programs load root `.env` with a tiny built-in parser (`load_env_file()` in each file); no
`vlucas/phpdotenv` or `python-dotenv`. Real process env vars take precedence, and **blank values are
ignored** (so `DB_PASSWORD=` is fine, but `DB_HOST=` silently falls back to the default). Defaults:
`127.0.0.1:3306`, user `root`, empty password, DB `db_formasicpns`. Both read env at call time, so
edits to `.env` take effect on the next request/run.

Gotchas:
- If you add a new env var, read it via `getenv()` (not `$_ENV`) so it matches the existing style.
- Apache/PHP on Windows does not inherit shell env vars set after the server started — restart
  Apache after changing real (non-`.env`) environment variables.
- `.env` lives in the web root and is protected only by `.htaccess` (Apache). On nginx that file is
  ignored — do not serve this directory with nginx without an equivalent deny rule.

## Schema and data flow

- `getFormasi.py` writes: `formasi` (main), `persyaratan`, `formasi_persyaratan` (M2M),
  `formasi_sync` (single row, id=1: last update + totals).
- `index.php` reads `formasi` and `formasi_sync` for the table, and joins `persyaratan` +
  `formasi_persyaratan` only for the per-row detail popup.
- `daerah` is derived from `lokasi_formasi` at import time, with a runtime migration
  (`ALTER TABLE ... ADD COLUMN daerah`) in `create_tables()`.
- `index.php` detects whether `formasi.daerah` exists at request time. If missing, it falls back to
  deriving `daerah` in PHP and filtering **all** rows in memory — slow. Re-run the importer after
  schema changes so the column exists.
- `derive_daerah()` is intentionally duplicated in `index.php` (PHP) and `getFormasi.py` (Python).
  Change both together or the viewer and stored `daerah` values diverge.

## index.php structure

- Top of file is a JSON endpoint: `?action=options&field=pendidikan|daerah|jabatan&q=...&page=...`.
  It must `exit` before any HTML; keep that contract when editing.
- Second JSON endpoint: `?action=detail&id=<uuid>` returns `{data, persyaratan}` for the row modal.
  It tolerates a missing `persyaratan` table (returns an empty list). No auth: any known formasi id
  is readable.
- The Detail button (`.btn-detail`, `data-id`) opens `#detailModal`; body is built client-side with
  `textContent`, not `innerHTML`, so keep server values as raw JSON (do not pre-render HTML there).
- The GitHub CTA (`.github-fork`) sits in `.top-actions` at the top-right, in normal flow (not
  fixed) so it never covers the table while scrolling. The footer repeats the self-host link.
  The repo URL is hardcoded to `https://github.com/v3nd3tt4/apiformasicpns2026`.
- Below 800px the table is restyled as stacked cards via CSS (`data-label` on each `<td>` supplies
  the field caption). Do not reintroduce `min-width` on `table` or horizontal scrolling for mobile.
- "Bagikan Gambar"/"Unduh" render a PNG client-side with the Canvas API (`buildShareCanvas`), not a
  server image library. The per-row "Bagikan" button (`.btn-share-row`) reuses the same path: it
  fetches `action=detail` for that id, then shares/downloads, with a toast for status. Images include
  the `cpns2026.pilopa.my.id` watermark, the official notice
  "Informasi resmi dapat dilihat di https://sscasn.bkn.go.id/daftar-formasi/", **every** persyaratan
  (do not truncate or cap the list/line count), and a self-host footer pointing to the GitHub repo.
  Web Share API is used when available, otherwise the file is downloaded. Keep that fallback working
  — desktop browsers often lack file share, and Web Share needs HTTPS/localhost.
- All output of user data goes through `h()`; LIKE values through `like_escape()`; queries are PDO
  prepared statements. Preserve this.
- `per_page` is restricted to `10, 20, 50, 100`; anything else resets to 20.
- UI text/comments are Indonesian — keep new user-facing strings Indonesian.

## Verification

No test suite. Smoke-test changes with a real database:

```powershell
php -l index.php
python -m py_compile getFormasi.py
python -c "import getFormasi; c=getFormasi.get_connection(); cur=c.cursor(); cur.execute('select 1'); print(cur.fetchone()); c.close()"
python getFormasi.py --skip-download --file data_formasi.json
```

`.env` is loaded on import, so `get_connection()` above also verifies the parser.

Then load the page and hit the AJAX endpoints directly, e.g.
`index.php?action=options&field=daerah&q=jawa&page=1` and
`index.php?action=detail&id=<uuid>`, and confirm both return JSON (`results` / `data`).

For UI changes, also check a narrow viewport (the table should become cards, no horizontal scroll).
The share image is pure browser Canvas code: after changing it, verify via a headless browser
(Chrome `--headless=new --dump-dom`) that `buildShareCanvas` returns a canvas and throws nothing.

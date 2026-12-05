#!/usr/bin/env python3
"""
Satu file untuk:
1) Mengunduh data formasi CASN dari API SSCASN/BKN ke file JSON.
2) Membuat database/tabel (jika belum ada) lalu insert/update (upsert) data ke MySQL.

Sumber data yang diproses: key "data" pada JSON.

Pemakaian:
  python getFormasi.py
  python getFormasi.py --skip-download --file data_formasi.json

Opsi:
  --url URL            URL API (default: endpoint BKN yang sudah diset)
  --file PATH          Path file JSON output/input (default: data_formasi.json)
  --skip-download      Lewati unduh, langsung import dari file JSON
  --skip-import        Hanya unduh JSON, tanpa import ke DB
  --batch-size N       Ukuran batch insert (default: 500)

Konfigurasi DB (env):
  DB_HOST (default: 127.0.0.1)
  DB_PORT (default: 3306)
  DB_USER (default: root)
  DB_PASSWORD (default: kosong)
  DB_NAME (default: db_formasicpns)

Dependensi:
  pip install requests mysql-connector-python
  (driver MySQL bisa juga: pip install pymysql)
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
from datetime import datetime
from typing import Any, Iterable

DEFAULT_URL = "https://api-rekrutmen.bkn.go.id/portal/api/spf/01a1f6d0-b9de-7098-8ffc-ea929f5ad285"
DEFAULT_HEADERS = {
    "User-Agent": (
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
        "AppleWebKit/537.36 (KHTML, like Gecko) "
        "Chrome/158.0.0.0 Safari/537.36"
    ),
    "Accept": "application/json",
    "Origin": "https://sscasn.bkn.go.id",
    "Referer": "https://sscasn.bkn.go.id/",
}

_ENV_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), ".env")


def load_env_file(path: str = _ENV_FILE) -> None:
    """Muat KEY=VALUE dari .env bila ada. Env asli menang; nilai kosong diabaikan."""
    if not os.path.isfile(path):
        return
    try:
        with open(path, "r", encoding="utf-8-sig") as f:
            lines = f.readlines()
    except OSError:
        return
    for raw in lines:
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        if line.startswith("export "):
            line = line[len("export "):].strip()
        if "=" not in line:
            continue
        key, val = line.split("=", 1)
        key = key.strip()
        val = val.strip()
        if not key or os.getenv(key) is not None:
            continue
        if len(val) >= 2 and val[0] == val[-1] and val[0] in ("'", '"'):
            val = val[1:-1]
        if val == "":
            continue
        os.environ[key] = val


load_env_file()


# =========================
# 1) DOWNLOAD JSON
# =========================

def download_json(url: str, output_path: str, timeout: int = 60) -> None:
    try:
        import requests  # type: ignore
    except ImportError as e:
        raise SystemExit(
            "Modul 'requests' belum terpasang. Install dengan:\n"
            "  pip install requests"
        ) from e

    print(f"Mengunduh data dari: {url}")
    with requests.get(url, headers=DEFAULT_HEADERS, stream=True, timeout=timeout) as response:
        response.raise_for_status()
        with open(output_path, "wb") as f:
            for chunk in response.iter_content(chunk_size=8192):
                if chunk:
                    f.write(chunk)
    print(f"Data berhasil diunduh ke: {output_path}")


# =========================
# 2) DATABASE / IMPORT
# =========================

def _connect_raw(host: str, port: int, user: str, password: str, database: str | None):
    """Buat koneksi MySQL (low-level). Coba mysql.connector lalu PyMySQL."""
    # Opsi 1: mysql-connector-python
    try:
        import mysql.connector  # type: ignore

        kwargs = dict(
            host=host,
            port=port,
            user=user,
            password=password,
            charset="utf8mb4",
            autocommit=False,
        )
        if database:
            kwargs["database"] = database
        return mysql.connector.connect(**kwargs)
    except ImportError:
        pass

    # Opsi 2: PyMySQL
    try:
        import pymysql  # type: ignore

        kwargs = dict(
            host=host,
            port=port,
            user=user,
            password=password,
            charset="utf8mb4",
            autocommit=False,
            cursorclass=pymysql.cursors.Cursor,
        )
        if database:
            kwargs["database"] = database
        return pymysql.connect(**kwargs)
    except ImportError as e:
        raise SystemExit(
            "Driver MySQL tidak ditemukan. Install salah satu:\n"
            "  pip install mysql-connector-python\n"
            "  pip install pymysql"
        ) from e


def ensure_database() -> None:
    """Buat database jika belum ada."""
    host = os.getenv("DB_HOST", "127.0.0.1")
    port = int(os.getenv("DB_PORT", "3306"))
    user = os.getenv("DB_USER", "root")
    password = os.getenv("DB_PASSWORD", "")
    database = os.getenv("DB_NAME", "db_formasicpns")

    conn = _connect_raw(host, port, user, password, database=None)
    try:
        cur = conn.cursor()
        try:
            cur.execute(
                f"CREATE DATABASE IF NOT EXISTS `{database}` "
                "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            )
            conn.commit()
        finally:
            cur.close()
    finally:
        conn.close()


def get_connection():
    """Buat koneksi MySQL ke database target."""
    host = os.getenv("DB_HOST", "127.0.0.1")
    port = int(os.getenv("DB_PORT", "3306"))
    user = os.getenv("DB_USER", "root")
    password = os.getenv("DB_PASSWORD", "")
    database = os.getenv("DB_NAME", "db_formasicpns")
    return _connect_raw(host, port, user, password, database=database)


_PROVINSI = [
    "Aceh", "Sumatera Utara", "Sumatera Barat", "Riau", "Jambi", "Sumatera Selatan", "Bengkulu", "Lampung",
    "Kepulauan Bangka Belitung", "Kepulauan Riau", "DKI Jakarta", "Jawa Barat", "Jawa Tengah", "DI Yogyakarta",
    "Jawa Timur", "Banten", "Bali", "Nusa Tenggara Barat", "Nusa Tenggara Timur", "Kalimantan Barat",
    "Kalimantan Tengah", "Kalimantan Selatan", "Kalimantan Timur", "Kalimantan Utara", "Sulawesi Utara",
    "Sulawesi Tengah", "Sulawesi Selatan", "Sulawesi Tenggara", "Gorontalo", "Sulawesi Barat", "Maluku",
    "Maluku Utara", "Papua", "Papua Barat", "Papua Selatan", "Papua Tengah", "Papua Pegunungan", "Papua Barat Daya",
]
# Urutkan dari nama terpanjang agar "Papua Barat Daya" cocok sebelum "Papua"
_PROVINSI_SORTED = sorted(_PROVINSI, key=len, reverse=True)


def derive_daerah(lokasi: Any) -> str:
    """Ambil nama daerah dari lokasi_formasi. Jika tidak terdeteksi, kembalikan 'Pusat'."""
    if not lokasi:
        return "Pusat"
    v = str(lokasi).strip()
    if not v:
        return "Pusat"
    parts = [p.strip() for p in v.split("|") if p.strip()]

    # Contoh: "KPPG Kelas II Penajam Paser Utara" -> "Penajam Paser Utara"
    for p in parts:
        m = re.match(r"^KPPG\s+Kelas\s+\S+\s+(.+)$", p, re.IGNORECASE)
        if m:
            name = m.group(1).strip()
            return name if name else "Pusat"

    # Nilai/segmen "Provinsi ..."
    for p in parts:
        if re.match(r"^Provinsi\s+", p, re.IGNORECASE):
            return p.strip()
    if re.match(r"^Provinsi\s+", v, re.IGNORECASE):
        return v.strip()

    # Pola KAB./KABUPATEN/KOTA di dalam teks
    m = re.search(r"\b((?:KABUPATEN|KAB\.|KOTA)\s+[A-Za-z0-9][A-Za-z0-9.\-' ]+?)(?=\s*(?:\||$))", v, re.IGNORECASE)
    if m:
        name = re.sub(r"\s+", " ", m.group(1).strip(" -|")).strip()
        return name if name else "Pusat"

    # Fallback: deteksi nama provinsi yang disebut di lokasi (mis. "BALAI VETERINER LAMPUNG")
    upper = " " + re.sub(r"\s+", " ", v).upper() + " "
    for prov in _PROVINSI_SORTED:
        pat = r"(?<![A-Z0-9])" + re.escape(prov.upper()) + r"(?![A-Z0-9])"
        if re.search(pat, upper):
            return prov

    return "Pusat"


DDL_STATEMENTS = [
    # Tabel utama formasi
    """
    CREATE TABLE IF NOT EXISTS formasi (
        id VARCHAR(36) NOT NULL,
        event_id VARCHAR(36) NULL,
        nama_event VARCHAR(255) NULL,
        rekrutmen_id VARCHAR(36) NULL,
        instansi VARCHAR(255) NULL,
        jenis_pengadaan VARCHAR(100) NULL,
        jenis_formasi VARCHAR(100) NULL,
        periode INT NULL,
        jabatan_kode VARCHAR(50) NULL,
        nama_jabatan VARCHAR(255) NULL,
        group_pendidikan VARCHAR(150) NULL,
        nama_pendidikan LONGTEXT NULL,
        lokasi_formasi VARCHAR(500) NULL,
        daerah VARCHAR(150) NULL,
        is_disabilitas TINYINT(1) NULL,
        jumlah INT NULL,
        usia_min INT NULL,
        usia_max INT NULL,
        jobdesc TEXT NULL,
        penghasilan_min BIGINT NULL,
        penghasilan_max BIGINT NULL,
        is_butuh_str TINYINT(1) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_formasi_instansi (instansi),
        KEY idx_formasi_event (event_id),
        KEY idx_formasi_rekrutmen (rekrutmen_id),
        KEY idx_formasi_jabatan_kode (jabatan_kode),
        KEY idx_formasi_jenis (jenis_pengadaan, jenis_formasi),
        KEY idx_formasi_daerah (daerah)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
    # Tabel master persyaratan (unik per id persyaratan)
    """
    CREATE TABLE IF NOT EXISTS persyaratan (
        id VARCHAR(36) NOT NULL,
        nama TEXT NOT NULL,
        mandatory TINYINT(1) NULL,
        jenis_formasi_id VARCHAR(36) NULL,
        jenis_formasi_nama VARCHAR(100) NULL,
        jabatan_id VARCHAR(36) NULL,
        lokasi_formasi_id VARCHAR(36) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
    # Tabel relasi formasi <-> persyaratan (many-to-many)
    """
    CREATE TABLE IF NOT EXISTS formasi_persyaratan (
        formasi_id VARCHAR(36) NOT NULL,
        persyaratan_id VARCHAR(36) NOT NULL,
        PRIMARY KEY (formasi_id, persyaratan_id),
        KEY idx_fp_persyaratan (persyaratan_id),
        CONSTRAINT fk_fp_formasi FOREIGN KEY (formasi_id)
            REFERENCES formasi (id) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_fp_persyaratan FOREIGN KEY (persyaratan_id)
            REFERENCES persyaratan (id) ON DELETE CASCADE ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
    # Metadata/sync: kapan terakhir diperbarui dan jumlah formasi terkini
    """
    CREATE TABLE IF NOT EXISTS formasi_sync (
        id TINYINT UNSIGNED NOT NULL,
        sumber_file VARCHAR(255) NULL,
        jumlah_formasi INT UNSIGNED NOT NULL DEFAULT 0,
        total_kebutuhan INT UNSIGNED NOT NULL DEFAULT 0,
        terakhir_diperbarui DATETIME NOT NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    """,
]


def create_tables(conn) -> None:
    cur = conn.cursor()
    try:
        for ddl in DDL_STATEMENTS:
            cur.execute(ddl)
        # Migrasi ringan: tambah kolom daerah jika tabel lama belum punya
        try:
            cur.execute("ALTER TABLE formasi ADD COLUMN daerah VARCHAR(150) NULL AFTER lokasi_formasi")
        except Exception:
            pass
        try:
            cur.execute("ALTER TABLE formasi ADD INDEX idx_formasi_daerah (daerah)")
        except Exception:
            pass
        conn.commit()
    finally:
        cur.close()


def to_int_bool(value: Any) -> Any:
    """Konversi nilai '0'/'1'/0/1/None ke int 0/1 atau None."""
    if value is None or value == "":
        return None
    if isinstance(value, bool):
        return 1 if value else 0
    if isinstance(value, (int, float)):
        return int(value)
    s = str(value).strip()
    if s.lower() in ("1", "true", "ya", "yes"):
        return 1
    if s.lower() in ("0", "false", "tidak", "no"):
        return 0
    # fallback: coba parse angka
    try:
        return int(float(s))
    except ValueError:
        return None


def to_int(value: Any) -> Any:
    if value is None or value == "":
        return None
    try:
        return int(value)
    except (TypeError, ValueError):
        try:
            return int(float(str(value)))
        except (TypeError, ValueError):
            return None


def to_bigint(value: Any) -> Any:
    # Sama dengan to_int tapi eksplisit untuk nominal
    return to_int(value)


def chunks(seq: list, size: int) -> Iterable[list]:
    for i in range(0, len(seq), size):
        yield seq[i : i + size]


UPSERT_FORMASI_SQL = """
INSERT INTO formasi (
    id, event_id, nama_event, rekrutmen_id, instansi, jenis_pengadaan,
    jenis_formasi, periode, jabatan_kode, nama_jabatan, group_pendidikan,
    nama_pendidikan, lokasi_formasi, daerah, is_disabilitas, jumlah, usia_min, usia_max,
    jobdesc, penghasilan_min, penghasilan_max, is_butuh_str
) VALUES (
    %(id)s, %(event_id)s, %(nama_event)s, %(rekrutmen_id)s, %(instansi)s, %(jenis_pengadaan)s,
    %(jenis_formasi)s, %(periode)s, %(jabatan_kode)s, %(nama_jabatan)s, %(group_pendidikan)s,
    %(nama_pendidikan)s, %(lokasi_formasi)s, %(daerah)s, %(is_disabilitas)s, %(jumlah)s, %(usia_min)s, %(usia_max)s,
    %(jobdesc)s, %(penghasilan_min)s, %(penghasilan_max)s, %(is_butuh_str)s
)
ON DUPLICATE KEY UPDATE
    event_id = VALUES(event_id),
    nama_event = VALUES(nama_event),
    rekrutmen_id = VALUES(rekrutmen_id),
    instansi = VALUES(instansi),
    jenis_pengadaan = VALUES(jenis_pengadaan),
    jenis_formasi = VALUES(jenis_formasi),
    periode = VALUES(periode),
    jabatan_kode = VALUES(jabatan_kode),
    nama_jabatan = VALUES(nama_jabatan),
    group_pendidikan = VALUES(group_pendidikan),
    nama_pendidikan = VALUES(nama_pendidikan),
    lokasi_formasi = VALUES(lokasi_formasi),
    daerah = VALUES(daerah),
    is_disabilitas = VALUES(is_disabilitas),
    jumlah = VALUES(jumlah),
    usia_min = VALUES(usia_min),
    usia_max = VALUES(usia_max),
    jobdesc = VALUES(jobdesc),
    penghasilan_min = VALUES(penghasilan_min),
    penghasilan_max = VALUES(penghasilan_max),
    is_butuh_str = VALUES(is_butuh_str)
"""

UPSERT_PERSYARATAN_SQL = """
INSERT INTO persyaratan (
    id, nama, mandatory, jenis_formasi_id, jenis_formasi_nama, jabatan_id, lokasi_formasi_id
) VALUES (
    %(id)s, %(nama)s, %(mandatory)s, %(jenis_formasi_id)s, %(jenis_formasi_nama)s, %(jabatan_id)s, %(lokasi_formasi_id)s
)
ON DUPLICATE KEY UPDATE
    nama = VALUES(nama),
    mandatory = VALUES(mandatory),
    jenis_formasi_id = VALUES(jenis_formasi_id),
    jenis_formasi_nama = VALUES(jenis_formasi_nama),
    jabatan_id = VALUES(jabatan_id),
    lokasi_formasi_id = VALUES(lokasi_formasi_id)
"""

INSERT_FORMASI_PERSYARATAN_SQL = """
INSERT IGNORE INTO formasi_persyaratan (formasi_id, persyaratan_id)
VALUES (%s, %s)
"""

UPSERT_SYNC_SQL = """
INSERT INTO formasi_sync (id, sumber_file, jumlah_formasi, total_kebutuhan, terakhir_diperbarui)
VALUES (%(id)s, %(sumber_file)s, %(jumlah_formasi)s, %(total_kebutuhan)s, %(terakhir_diperbarui)s)
ON DUPLICATE KEY UPDATE
    sumber_file = VALUES(sumber_file),
    jumlah_formasi = VALUES(jumlah_formasi),
    total_kebutuhan = VALUES(total_kebutuhan),
    terakhir_diperbarui = VALUES(terakhir_diperbarui)
"""


def normalize_formasi(item: dict) -> dict:
    lokasi = item.get("lokasi_formasi")
    return {
        "id": item.get("id"),
        "event_id": item.get("event_id"),
        "nama_event": item.get("nama_event"),
        "rekrutmen_id": item.get("rekrutmen_id"),
        "instansi": item.get("instansi"),
        "jenis_pengadaan": item.get("jenis_pengadaan"),
        "jenis_formasi": item.get("jenis_formasi"),
        "periode": to_int(item.get("periode")),
        "jabatan_kode": item.get("jabatan_kode"),
        "nama_jabatan": item.get("nama_jabatan"),
        "group_pendidikan": item.get("group_pendidikan"),
        "nama_pendidikan": item.get("nama_pendidikan"),
        "lokasi_formasi": lokasi,
        "daerah": derive_daerah(lokasi),
        "is_disabilitas": to_int_bool(item.get("is_disabilitas")),
        "jumlah": to_int(item.get("jumlah")),
        "usia_min": to_int(item.get("usia_min")),
        "usia_max": to_int(item.get("usia_max")),
        "jobdesc": item.get("jobdesc"),
        "penghasilan_min": to_bigint(item.get("penghasilan_min")),
        "penghasilan_max": to_bigint(item.get("penghasilan_max")),
        "is_butuh_str": to_int_bool(item.get("is_butuh_str")),
    }


def normalize_persyaratan(p: dict) -> dict:
    return {
        "id": p.get("id"),
        "nama": p.get("nama"),
        "mandatory": to_int_bool(p.get("mandatory")),
        "jenis_formasi_id": p.get("jenis_formasi_id"),
        "jenis_formasi_nama": p.get("jenis_formasi_nama"),
        "jabatan_id": p.get("jabatan_id"),
        "lokasi_formasi_id": p.get("lokasi_formasi_id"),
    }


def load_json_data(path: str) -> list[dict]:
    with open(path, "r", encoding="utf-8-sig") as f:
        payload = json.load(f)

    # Mendukung format {"data": [...]} maupun langsung list [...]
    if isinstance(payload, dict):
        data = payload.get("data")
        if data is None:
            raise ValueError('Key "data" tidak ditemukan pada JSON.')
        if not isinstance(data, list):
            raise ValueError('Nilai "data" harus berupa list.')
        return data

    if isinstance(payload, list):
        return payload

    raise ValueError("Format JSON tidak dikenali (harus object dengan key 'data' atau list).")


def import_data(conn, items: list[dict], batch_size: int = 500, sumber_file: str = "") -> dict:
    cur = conn.cursor()
    stats = {
        "formasi": 0,
        "persyaratan_unique": 0,
        "relasi": 0,
        "total_kebutuhan": 0,
    }

    try:
        # 1) Upsert persyaratan unik dulu (agar FK relasi aman)
        seen_persyaratan: set[str] = set()
        persyaratan_rows: list[dict] = []
        for item in items:
            for p in item.get("persyaratan") or []:
                pid = p.get("id")
                if not pid or pid in seen_persyaratan:
                    continue
                seen_persyaratan.add(pid)
                persyaratan_rows.append(normalize_persyaratan(p))

        for batch in chunks(persyaratan_rows, batch_size):
            cur.executemany(UPSERT_PERSYARATAN_SQL, batch)
        stats["persyaratan_unique"] = len(persyaratan_rows)
        conn.commit()

        # 2) Upsert formasi
        formasi_rows = [normalize_formasi(it) for it in items]
        for batch in chunks(formasi_rows, batch_size):
            cur.executemany(UPSERT_FORMASI_SQL, batch)
        stats["formasi"] = len(formasi_rows)
        conn.commit()

        # 3) Upsert relasi formasi_persyaratan
        rel_rows: list[tuple[str, str]] = []
        seen_rel: set[tuple[str, str]] = set()
        for item in items:
            formasi_id = item.get("id")
            if not formasi_id:
                continue
            for p in item.get("persyaratan") or []:
                pid = p.get("id")
                if not pid:
                    continue
                key = (formasi_id, pid)
                if key in seen_rel:
                    continue
                seen_rel.add(key)
                rel_rows.append(key)

        for batch in chunks(rel_rows, batch_size):
            cur.executemany(INSERT_FORMASI_PERSYARATAN_SQL, batch)
        stats["relasi"] = len(rel_rows)
        conn.commit()

        # 4) Simpan metadata sinkronisasi (terakhir diperbarui + jumlah formasi)
        total_kebutuhan = 0
        for it in items:
            try:
                total_kebutuhan += int(it.get("jumlah") or 0)
            except (TypeError, ValueError):
                pass
        stats["total_kebutuhan"] = total_kebutuhan

        cur.execute(UPSERT_SYNC_SQL, {
            "id": 1,
            "sumber_file": os.path.basename(sumber_file) if sumber_file else None,
            "jumlah_formasi": len(items),
            "total_kebutuhan": total_kebutuhan,
            "terakhir_diperbarui": datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
        })
        conn.commit()

        return stats
    except Exception:
        conn.rollback()
        raise
    finally:
        cur.close()


# =========================
# MAIN
# =========================

def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Download JSON formasi CASN lalu import (upsert) ke MySQL dalam satu langkah."
    )
    parser.add_argument(
        "--url",
        default=DEFAULT_URL,
        help="URL API sumber data formasi (default: endpoint BKN).",
    )
    parser.add_argument(
        "--file",
        default="data_formasi.json",
        help="Path file JSON output/input (default: data_formasi.json).",
    )
    parser.add_argument(
        "--skip-download",
        action="store_true",
        help="Lewati proses download, langsung import dari file JSON.",
    )
    parser.add_argument(
        "--skip-import",
        action="store_true",
        help="Hanya download JSON, tanpa import ke database.",
    )
    parser.add_argument(
        "--batch-size",
        type=int,
        default=500,
        help="Ukuran batch insert (default: 500).",
    )
    return parser.parse_args()


def main() -> int:
    args = parse_args()
    json_path = args.file

    if not args.skip_download:
        try:
            download_json(args.url, json_path)
        except SystemExit:
            raise
        except Exception as e:
            print(f"Gagal mengunduh data: {e}", file=sys.stderr)
            return 1
    else:
        print(f"Skip download. Menggunakan file: {json_path}")

    if args.skip_import:
        print("Skip import (--skip-import). Selesai.")
        return 0

    if not os.path.exists(json_path):
        print(f"File tidak ditemukan: {json_path}", file=sys.stderr)
        return 1

    print(f"Membaca JSON: {json_path}")
    items = load_json_data(json_path)
    print(f"Jumlah record di 'data': {len(items)}")

    print("Memastikan database ada...")
    ensure_database()

    conn = get_connection()
    try:
        print("Membuat tabel (jika belum ada)...")
        create_tables(conn)
        print("Tabel siap.")

        print("Mengimpor data (insert/update)...")
        stats = import_data(conn, items, batch_size=args.batch_size, sumber_file=json_path)
        print("Selesai.")
        print(f"  - Formasi diproses          : {stats['formasi']}")
        print(f"  - Total kebutuhan (jumlah)  : {stats['total_kebutuhan']}")
        print(f"  - Persyaratan unik diproses : {stats['persyaratan_unique']}")
        print(f"  - Relasi formasi-persyaratan: {stats['relasi']}")
        print("  - Metadata sync             : tersimpan (formasi_sync)")
    finally:
        conn.close()

    return 0


if __name__ == "__main__":
    raise SystemExit(main())

<?php
/**
 * Formasi CASN - Viewer (1 file PHP)
 * Menampilkan data dari tabel `formasi` (db_formasicpns) dengan filter.
 *
 * Konfigurasi DB: ubah $db di bawah atau set env DB_HOST/DB_PORT/DB_USER/DB_PASSWORD/DB_NAME.
 */
declare(strict_types=1);
mb_internal_encoding('UTF-8');

/**
 * Muat variabel dari file .env (format KEY=VALUE) bila ada.
 * Variabel environment yang sudah diset tidak ditimpa; nilai kosong diabaikan.
 */
function load_env_file(string $path): void
{
    if (!is_file($path) || !is_readable($path)) return;
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) return;
    foreach ($lines as $line) {
        $line = trim($line);
        if (str_starts_with($line, "\xEF\xBB\xBF")) $line = trim(substr($line, 3)); // BOM UTF-8
        if ($line === '' || $line[0] === '#') continue;
        if (str_starts_with($line, 'export ')) $line = trim(substr($line, 7));
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        if ($key === '' || getenv($key) !== false) continue;
        $len = strlen($val);
        if ($len >= 2 && (($val[0] === '"' && $val[$len - 1] === '"') || ($val[0] === "'" && $val[$len - 1] === "'"))) {
            $val = substr($val, 1, -1);
        }
        if ($val === '') continue;
        putenv($key . '=' . $val);
    }
}

load_env_file(__DIR__ . '/.env');

$db = [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306',
    'user' => getenv('DB_USER') ?: 'root',
    'pass' => getenv('DB_PASSWORD') ?: '',
    'name' => getenv('DB_NAME') ?: 'db_formasicpns',
];

function h(?string $v): string
{
    return htmlspecialchars($v ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function fmt_rupiah($n): string
{
    if ($n === null || $n === '') return '-';
    return 'Rp ' . number_format((float)$n, 0, ',', '.');
}
function like_escape(string $v): string
{
    // Escape wildcard chars for LIKE ... ESCAPE '\'
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
}
function derive_daerah(?string $lokasi): string
{
    static $provinsi = null;
    if ($provinsi === null) {
        $provinsi = [
            "Aceh","Sumatera Utara","Sumatera Barat","Riau","Jambi","Sumatera Selatan","Bengkulu","Lampung",
            "Kepulauan Bangka Belitung","Kepulauan Riau","DKI Jakarta","Jawa Barat","Jawa Tengah","DI Yogyakarta",
            "Jawa Timur","Banten","Bali","Nusa Tenggara Barat","Nusa Tenggara Timur","Kalimantan Barat",
            "Kalimantan Tengah","Kalimantan Selatan","Kalimantan Timur","Kalimantan Utara","Sulawesi Utara",
            "Sulawesi Tengah","Sulawesi Selatan","Sulawesi Tenggara","Gorontalo","Sulawesi Barat","Maluku",
            "Maluku Utara","Papua","Papua Barat","Papua Selatan","Papua Tengah","Papua Pegunungan","Papua Barat Daya",
        ];
        usort($provinsi, fn($a, $b) => strlen($b) <=> strlen($a)); // terpanjang dulu
    }

    $v = trim((string)$lokasi);
    if ($v === '') return 'Pusat';
    $parts = array_values(array_filter(array_map('trim', explode('|', $v)), fn($p) => $p !== ''));

    // Contoh: "KPPG Kelas II Penajam Paser Utara" -> "Penajam Paser Utara"
    foreach ($parts as $p) {
        if (preg_match('/^KPPG\s+Kelas\s+\S+\s+(.+)$/i', $p, $m)) {
            $name = trim($m[1]);
            return $name !== '' ? $name : 'Pusat';
        }
    }
    // Segmen "Provinsi ..."
    foreach ($parts as $p) {
        if (preg_match('/^Provinsi\s+/i', $p)) return trim($p);
    }
    if (preg_match('/^Provinsi\s+/i', $v)) return trim($v);

    // Pola KAB./KABUPATEN/KOTA
    if (preg_match('/\b((?:KABUPATEN|KAB\.|KOTA)\s+[A-Za-z0-9][A-Za-z0-9.\-\' ]+?)(?=\s*(?:\||$))/i', $v, $m)) {
        $name = trim(preg_replace('/\s+/', ' ', trim($m[1], " -|")));
        return $name !== '' ? $name : 'Pusat';
    }

    // Fallback: deteksi nama provinsi di dalam teks lokasi (mis. "BALAI VETERINER LAMPUNG")
    $upper = ' ' . strtoupper(preg_replace('/\s+/', ' ', $v)) . ' ';
    foreach ($provinsi as $prov) {
        $pUpper = strtoupper($prov);
        $pos = strpos($upper, $pUpper);
        if ($pos === false) continue;
        $before = $upper[$pos - 1] ?? ' ';
        $after  = $upper[$pos + strlen($pUpper)] ?? ' ';
        $isWord = fn($ch) => ctype_alnum($ch);
        if (!$isWord($before) && !$isWord($after)) {
            return $prov;
        }
    }

    return 'Pusat';
}

/**
 * Tandai keyword yang dipilih user dengan <mark class="hl">.
 * Input teks mentah; output sudah HTML-escaped.
 */
function highlight(?string $text, array $terms = []): string
{
    $text = (string)($text ?? '');
    if ($text === '') return '';
    $clean = [];
    foreach ($terms as $t) {
        $t = trim((string)$t);
        if ($t === '') continue;
        $clean[mb_strtolower($t)] = $t;
    }
    if (!$clean) return h($text);

    // Urutkan dari yang terpanjang agar match yang lebih spesifik didahulukan
    uasort($clean, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));

    $pattern = '/(' . implode('|', array_map(fn($t) => preg_quote($t, '/'), array_values($clean))) . ')/iu';
    $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return h($text);

    $out = '';
    foreach ($parts as $part) {
        if ($part === '') continue;
        if (preg_match($pattern, $part)) {
            $out .= '<mark class="hl">' . h($part) . '</mark>';
        } else {
            $out .= h($part);
        }
    }
    return $out;
}

$pdo = null;
$dbError = null;
try {
    $dsn = "mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

// --- Deteksi kolom daerah (agar tetap jalan walau DB belum re-import) ---
$hasDaerah = false;
if ($pdo) {
    try {
        $pdo->query("SELECT daerah FROM formasi LIMIT 0");
        $hasDaerah = true;
    } catch (Throwable $e) {
        $hasDaerah = false;
    }
}

// --- AJAX endpoint untuk Select2 (opsi jurusan pendidikan / daerah / jabatan) ---
$action = (string)($_GET['action'] ?? '');
if ($action === 'options') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$pdo) {
        echo json_encode(['results' => [], 'error' => $dbError], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $field = (string)($_GET['field'] ?? '');
    $term  = trim((string)($_GET['q'] ?? ''));
    $page  = max(1, (int)($_GET['page'] ?? 1));
    $pageSize = 30;
    $results = [];
    $more = false;

    try {
        if ($field === 'pendidikan') {
            // Ambil kombinasi nama_pendidikan yang cocok, lalu pecah per jurusan (delimiter " | ")
            $sql = "SELECT DISTINCT nama_pendidikan AS v FROM formasi WHERE nama_pendidikan IS NOT NULL AND nama_pendidikan <> ''";
            $params = [];
            if ($term !== '') {
                $sql .= " AND nama_pendidikan LIKE :term";
                $params[':term'] = '%' . like_escape($term) . '%';
            }
            $sql .= " ORDER BY nama_pendidikan LIMIT 800";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $set = [];
            $termLower = mb_strtolower($term);
            while ($row = $stmt->fetch()) {
                $parts = explode('|', (string)$row['v']);
                foreach ($parts as $part) {
                    $part = trim($part);
                    if ($part === '') continue;
                    if ($termLower !== '' && mb_strpos(mb_strtolower($part), $termLower) === false) continue;
                    $set[$part] = true;
                }
            }
            $all = array_keys($set);
            natcasesort($all);
            $all = array_values($all);
            $totalAll = count($all);
            $offsetOpt = ($page - 1) * $pageSize;
            $slice = array_slice($all, $offsetOpt, $pageSize);
            foreach ($slice as $v) {
                $results[] = ['id' => $v, 'text' => $v];
            }
            $more = ($offsetOpt + $pageSize) < $totalAll;
        } elseif ($field === 'daerah') {
            if ($hasDaerah) {
                $sql = "SELECT DISTINCT COALESCE(NULLIF(TRIM(daerah),''), 'Pusat') AS v FROM formasi";
                $params = [];
                if ($term !== '') {
                    $sql .= " WHERE COALESCE(NULLIF(TRIM(daerah),''), 'Pusat') LIKE :term";
                    $params[':term'] = '%' . like_escape($term) . '%';
                }
                $sql .= " ORDER BY (v = 'Pusat') DESC, v ASC LIMIT :limit OFFSET :offset";
                $stmt = $pdo->prepare($sql);
                foreach ($params as $k => $v) $stmt->bindValue($k, $v, PDO::PARAM_STR);
                $stmt->bindValue(':limit', $pageSize + 1, PDO::PARAM_INT);
                $stmt->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
                $stmt->execute();
                $rowsOpt = $stmt->fetchAll();
                $more = count($rowsOpt) > $pageSize;
                if ($more) array_pop($rowsOpt);
                foreach ($rowsOpt as $r) {
                    $results[] = ['id' => $r['v'], 'text' => $r['v']];
                }
            } else {
                // Fallback jika kolom daerah belum ada: derive dari lokasi_formasi
                $rowsOptRaw = $pdo->query("SELECT DISTINCT lokasi_formasi AS lokasi FROM formasi WHERE lokasi_formasi IS NOT NULL AND lokasi_formasi <> ''")->fetchAll(PDO::FETCH_COLUMN);
                $set = [];
                $termLower = mb_strtolower($term);
                foreach ($rowsOptRaw as $lok) {
                    $d = derive_daerah((string)$lok);
                    if ($termLower !== '' && mb_strpos(mb_strtolower($d), $termLower) === false) continue;
                    $set[$d] = true;
                }
                $all = array_keys($set);
                usort($all, function ($a, $b) {
                    if ($a === 'Pusat' && $b !== 'Pusat') return -1;
                    if ($b === 'Pusat' && $a !== 'Pusat') return 1;
                    return strcasecmp($a, $b);
                });
                $totalAll = count($all);
                $offsetOpt = ($page - 1) * $pageSize;
                $slice = array_slice($all, $offsetOpt, $pageSize);
                foreach ($slice as $v) {
                    $results[] = ['id' => $v, 'text' => $v];
                }
                $more = ($offsetOpt + $pageSize) < $totalAll;
            }
        } elseif ($field === 'jabatan') {
            $sql = "SELECT DISTINCT nama_jabatan AS v FROM formasi WHERE nama_jabatan IS NOT NULL AND nama_jabatan <> ''";
            $params = [];
            if ($term !== '') {
                $sql .= " AND nama_jabatan LIKE :term";
                $params[':term'] = '%' . like_escape($term) . '%';
            }
            $sql .= " ORDER BY nama_jabatan LIMIT :limit OFFSET :offset";
            $stmt = $pdo->prepare($sql);
            foreach ($params as $k => $v) $stmt->bindValue($k, $v, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $pageSize + 1, PDO::PARAM_INT);
            $stmt->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
            $stmt->execute();
            $rowsOpt = $stmt->fetchAll();
            $more = count($rowsOpt) > $pageSize;
            if ($more) array_pop($rowsOpt);
            foreach ($rowsOpt as $r) {
                $results[] = ['id' => $r['v'], 'text' => $r['v']];
            }
        } else {
            echo json_encode(['results' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
    } catch (Throwable $e) {
        echo json_encode(['results' => [], 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['results' => $results, 'pagination' => ['more' => $more]], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- AJAX endpoint detail formasi + persyaratan (popup) ---
if ($action === 'detail') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$pdo) {
        http_response_code(503);
        echo json_encode(['error' => $dbError ?: 'Koneksi database gagal.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $id = trim((string)($_GET['id'] ?? ''));
    if ($id === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Parameter id wajib diisi.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT id, event_id, nama_event, rekrutmen_id, instansi, jenis_pengadaan, jenis_formasi,
                    periode, jabatan_kode, nama_jabatan, group_pendidikan, nama_pendidikan,
                    lokasi_formasi, is_disabilitas, jumlah, usia_min, usia_max, jobdesc,
                    penghasilan_min, penghasilan_max, is_butuh_str, created_at, updated_at
             FROM formasi WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            http_response_code(404);
            echo json_encode(['error' => 'Formasi tidak ditemukan.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Samakan dengan tabel: daerah selalu hasil derive dari lokasi_formasi
        $row['daerah'] = derive_daerah((string)($row['lokasi_formasi'] ?? ''));

        $persyaratan = [];
        try {
            $stmtP = $pdo->prepare(
                "SELECT p.nama, p.mandatory
                 FROM formasi_persyaratan fp
                 JOIN persyaratan p ON p.id = fp.persyaratan_id
                 WHERE fp.formasi_id = :id
                 ORDER BY p.mandatory DESC, p.nama ASC"
            );
            $stmtP->execute([':id' => $id]);
            $persyaratan = $stmtP->fetchAll();
        } catch (Throwable $e) {
            // Tabel persyaratan belum ada / belum diimpor -> tampilkan daftar kosong
        }

        echo json_encode(['data' => $row, 'persyaratan' => $persyaratan], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// --- Ambil opsi filter (distinct, nilai kecil) ---
$optInstansi = $optJenisPengadaan = $optJenisFormasi = $optGroupPendidikan = [];
if ($pdo) {
    try {
        $optInstansi = $pdo->query("SELECT DISTINCT instansi FROM formasi WHERE instansi IS NOT NULL AND instansi <> '' ORDER BY instansi")->fetchAll(PDO::FETCH_COLUMN);
        $optJenisPengadaan = $pdo->query("SELECT DISTINCT jenis_pengadaan FROM formasi WHERE jenis_pengadaan IS NOT NULL AND jenis_pengadaan <> '' ORDER BY jenis_pengadaan")->fetchAll(PDO::FETCH_COLUMN);
        $optJenisFormasi = $pdo->query("SELECT DISTINCT jenis_formasi FROM formasi WHERE jenis_formasi IS NOT NULL AND jenis_formasi <> '' ORDER BY jenis_formasi")->fetchAll(PDO::FETCH_COLUMN);
        $optGroupPendidikan = $pdo->query("SELECT DISTINCT group_pendidikan FROM formasi WHERE group_pendidikan IS NOT NULL AND group_pendidikan <> '' ORDER BY group_pendidikan")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        if (!$dbError) $dbError = $e->getMessage();
    }
}

// --- Baca filter dari query string ---
$instansi        = trim((string)($_GET['instansi'] ?? ''));
$jenisPengadaan  = trim((string)($_GET['jenis_pengadaan'] ?? ''));
$jenisFormasi    = trim((string)($_GET['jenis_formasi'] ?? ''));
$groupPendidikan = trim((string)($_GET['group_pendidikan'] ?? ''));
$pendidikan      = trim((string)($_GET['pendidikan'] ?? ''));   // jurusan pendidikan (satu item dalam daftar pipe)
$daerah          = trim((string)($_GET['daerah'] ?? ''));
$jabatan         = trim((string)($_GET['jabatan'] ?? ''));
$perPage         = (int)($_GET['per_page'] ?? 20);
if (!in_array($perPage, [10, 20, 50, 100], true)) $perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

// --- Bangun WHERE ---
$where = [];
$params = [];
if ($instansi !== '') {
    $where[] = "instansi = :instansi";
    $params[':instansi'] = $instansi;
}
if ($jenisPengadaan !== '') {
    $where[] = "jenis_pengadaan = :jenis_pengadaan";
    $params[':jenis_pengadaan'] = $jenisPengadaan;
}
if ($jenisFormasi !== '') {
    $where[] = "jenis_formasi = :jenis_formasi";
    $params[':jenis_formasi'] = $jenisFormasi;
}
if ($groupPendidikan !== '') {
    $where[] = "group_pendidikan = :group_pendidikan";
    $params[':group_pendidikan'] = $groupPendidikan;
}
if ($pendidikan !== '') {
    // Cocokkan jurusan sebagai token dalam daftar yang dipisah " | "
    $where[] = "(nama_pendidikan = :pd OR nama_pendidikan LIKE :pd1 OR nama_pendidikan LIKE :pd2 OR nama_pendidikan LIKE :pd3)";
    $esc = like_escape($pendidikan);
    $params[':pd']  = $pendidikan;
    $params[':pd1'] = $esc . ' | %';
    $params[':pd2'] = '% | ' . $esc;
    $params[':pd3'] = '% | ' . $esc . ' | %';
}
if ($daerah !== '' && $hasDaerah) {
    if ($daerah === 'Pusat') {
        $where[] = "COALESCE(NULLIF(TRIM(daerah),''), 'Pusat') = :daerah";
        $params[':daerah'] = $daerah;
    } else {
        // Cocokkan berdasarkan kolom daerah.
        // Fallback: bila data DB belum di-reimport (daerah lama masih "Pusat"),
        // cocokkan juga lewat teks lokasi_formasi yang mengandung nama daerah.
        $where[] = "(COALESCE(NULLIF(TRIM(daerah),''), 'Pusat') = :daerah OR (COALESCE(NULLIF(TRIM(daerah),''), 'Pusat') = 'Pusat' AND lokasi_formasi LIKE :daerah_like))";
        $params[':daerah'] = $daerah;
        $params[':daerah_like'] = '%' . like_escape($daerah) . '%';
    }
}
if ($jabatan !== '') {
    $where[] = "nama_jabatan = :jabatan";
    $params[':jabatan'] = $jabatan;
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$total = 0;
$rows = [];
$totalJumlah = 0;
if ($pdo && !$dbError) {
    try {
        $sqlCount = "SELECT COUNT(*) FROM formasi $whereSql";
        $sqlSum = "SELECT COALESCE(SUM(jumlah),0) FROM formasi $whereSql";

        // Fallback filter daerah saat kolom daerah belum ada di DB
        $needsDaerahFallback = ($daerah !== '' && !$hasDaerah);

        if (!$needsDaerahFallback) {
            $stmt = $pdo->prepare($sqlCount);
            $stmt->execute($params);
            $total = (int)$stmt->fetchColumn();

            $stmtSum = $pdo->prepare($sqlSum);
            $stmtSum->execute($params);
            $totalJumlah = (int)$stmtSum->fetchColumn();

            $sql = "SELECT id, instansi, jenis_pengadaan, jenis_formasi, jabatan_kode, nama_jabatan,
                           group_pendidikan, nama_pendidikan, lokasi_formasi,
                           " . ($hasDaerah ? "COALESCE(NULLIF(TRIM(daerah),''), 'Pusat') AS daerah" : "lokasi_formasi AS daerah") . ",
                           jumlah, usia_min, usia_max, penghasilan_min, penghasilan_max, is_butuh_str
                    FROM formasi
                    $whereSql
                    ORDER BY instansi ASC, nama_jabatan ASC, id ASC
                    LIMIT :limit OFFSET :offset";
            $stmt = $pdo->prepare($sql);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll();
        } else {
            // Ambil data yang cocok dengan filter lain, lalu filter daerah di PHP
            $sql = "SELECT id, instansi, jenis_pengadaan, jenis_formasi, jabatan_kode, nama_jabatan,
                           group_pendidikan, nama_pendidikan, lokasi_formasi,
                           lokasi_formasi AS daerah,
                           jumlah, usia_min, usia_max, penghasilan_min, penghasilan_max, is_butuh_str
                    FROM formasi
                    $whereSql
                    ORDER BY instansi ASC, nama_jabatan ASC, id ASC";
            $stmt = $pdo->prepare($sql);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $allRows = $stmt->fetchAll();
            $filtered = [];
            foreach ($allRows as $r) {
                $d = derive_daerah($r['lokasi_formasi'] ?? '');
                if ($d !== $daerah) continue;
                $r['daerah'] = $d;
                $filtered[] = $r;
            }
            $total = count($filtered);
            foreach ($filtered as $r) {
                $totalJumlah += (int)($r['jumlah'] ?? 0);
            }
            $totalPagesTmp = max(1, (int)ceil($total / $perPage));
            if ($page > $totalPagesTmp) {
                $page = $totalPagesTmp;
                $offset = ($page - 1) * $perPage;
            }
            $rows = array_slice($filtered, $offset, $perPage);
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$totalPages = max(1, (int)ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

function build_url(array $overrides = []): string
{
    $params = $_GET;
    unset($params['action']); // jangan bawa action=options
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    $qs = http_build_query($params);
    $base = strtok((string)$_SERVER['REQUEST_URI'], '?');
    return $base . ($qs ? ('?' . $qs) : '');
}

$self = h(strtok((string)$_SERVER['REQUEST_URI'], '?'));
$activeFilters = array_filter([
    'Instansi' => $instansi,
    'Jenis Pengadaan' => $jenisPengadaan,
    'Jenis Formasi' => $jenisFormasi,
    'Jenjang' => $groupPendidikan,
    'Pendidikan' => $pendidikan,
    'Daerah' => $daerah,
    'Jabatan' => $jabatan,
], fn($v) => $v !== '');

// Metadata sinkronisasi (terakhir diperbarui + jumlah formasi terkini)
$syncInfo = null;
if ($pdo) {
    try {
        $stmtSync = $pdo->query("SELECT sumber_file, jumlah_formasi, total_kebutuhan, terakhir_diperbarui FROM formasi_sync WHERE id = 1 LIMIT 1");
        $syncInfo = $stmtSync->fetch() ?: null;
    } catch (Throwable $e) {
        // Tabel belum ada (belum re-import dengan script terbaru) -> fallback hitung langsung
        try {
            $stmtSync = $pdo->query("SELECT COUNT(*) AS jumlah_formasi, COALESCE(SUM(jumlah),0) AS total_kebutuhan, MAX(updated_at) AS terakhir_diperbarui FROM formasi");
            $syncInfo = $stmtSync->fetch() ?: null;
        } catch (Throwable $e2) {
            $syncInfo = null;
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Data Formasi CASN</title>
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <style>
        :root {
            --bg: #f4f7fb;
            --card: #ffffff;
            --text: #1f2937;
            --muted: #6b7280;
            --line: #e5e7eb;
            --primary: #1a73e8;
            --primary-dark: #155fc0;
            --accent: #eff6ff;
            --danger: #b91c1c;
            --danger-bg: #fef2f2;
            --green: #166534;
            --green-bg: #ecfdf5;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.4;
        }
        .container { max-width: 1520px; margin: 0 auto; padding: 24px 16px 40px; }
        .page-header { margin-bottom: 18px; }
        .page-header .row { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
        .page-header .col-7 { flex: 1 1 auto; min-width: 0; }
        .page-header .col-5 { flex: 0 0 auto; display: flex; justify-content: flex-end; padding-top: 6px; }
        .page-title-row { display: flex; flex-wrap: wrap; align-items: baseline; gap: 8px 12px; }
        .page-header h1 { margin: 0 0 4px; font-size: 28px; color: #111827; }
        .page-header p { margin: 0; color: var(--muted); }
        .updated-at { font-size: 12px; color: var(--muted); white-space: nowrap; }

        /* Badge GitHub di pojok kanan atas — ajakan self-host */
        .top-actions {
            display: flex;
            justify-content: flex-end;
            margin: 0;
        }
        .github-fork {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 9px 14px 9px 12px;
            border-radius: 999px;
            background: linear-gradient(135deg, #111827, #1f2937);
            border: 1px solid rgba(255, 255, 255, 0.12);
            color: #fff;
            text-decoration: none;
            line-height: 1.2;
            box-shadow: 0 6px 18px rgba(17, 24, 39, 0.24);
            animation: github-fork-in 0.35s ease-out both;
            transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }
        .github-fork:hover {
            transform: translateY(-2px);
            background: linear-gradient(135deg, #0b1220, #111827);
            box-shadow: 0 10px 26px rgba(17, 24, 39, 0.32);
            color: #fff;
        }
        .github-fork:focus-visible {
            outline: 3px solid rgba(26, 115, 232, 0.45);
            outline-offset: 3px;
        }
        .github-fork-icon { width: 20px; height: 20px; flex: none; }
        .github-fork-text { display: flex; flex-direction: column; }
        .github-fork-label { font-size: 12.5px; font-weight: 700; white-space: nowrap; }
        .github-fork-sub { font-size: 10.5px; font-weight: 500; color: rgba(255, 255, 255, 0.72); white-space: nowrap; }
        .github-fork-arrow { width: 12px; height: 12px; flex: none; opacity: 0.7; }
        @keyframes github-fork-in {
            from { opacity: 0; transform: translateY(-6px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @media (prefers-reduced-motion: reduce) {
            .github-fork { animation: none; }
        }
        @media (max-width: 800px) {
            .page-header .row { flex-direction: column; align-items: stretch; gap: 10px; }
            .page-header .col-5 { justify-content: flex-start; padding-top: 0; }
        }
        @media (max-width: 600px) {
            .github-fork { gap: 8px; padding: 8px 12px 8px 10px; }
            .github-fork-label { font-size: 12px; }
        }
        .card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 10px;
            padding: 18px;
            margin-bottom: 16px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.04);
        }
        .card-title {
            font-size: 14px;
            font-weight: 700;
            color: #374151;
            margin: 0 0 14px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--line);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .filters {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px 16px;
            align-items: end;
        }
        .field label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #374151;
            margin-bottom: 6px;
        }
        .field input[type="text"], .field select {
            width: 100%;
            min-height: 40px;
            padding: 8px 10px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            background: #fff;
            color: var(--text);
        }
        .field input[type="text"]:focus, .field select:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(26,115,232,0.10);
        }
        .hint { font-size: 11px; color: var(--muted); margin-top: 5px; }
        .actions-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px 16px;
            align-items: flex-end;
            justify-content: space-between;
            margin-top: 16px;
            padding-top: 14px;
            border-top: 1px solid var(--line);
        }
        .actions-left { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 16px;
            border-radius: 6px;
            border: 1px solid transparent;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            white-space: nowrap;
        }
        .btn-primary { background: var(--primary); color: #fff; }
        .btn-primary:hover { background: var(--primary-dark); }
        .btn-secondary { background: #fff; color: #374151; border-color: #d1d5db; }
        .btn-secondary:hover { background: #f9fafb; }
        .per-page { min-width: 150px; }
        .meta {
            display: flex;
            flex-wrap: wrap;
            gap: 10px 20px;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
            color: var(--muted);
            font-size: 14px;
        }
        .meta strong { color: var(--text); }
        .active-filters { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 12px; }
        .chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            background: var(--accent);
            color: #1e40af;
            border: 1px solid #bfdbfe;
            border-radius: 999px;
            font-size: 12px;
        }
        .chip b { color: #1e3a8a; }
        .table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; min-width: 1180px; }
        th, td {
            padding: 10px 10px;
            border-bottom: 1px solid var(--line);
            vertical-align: top;
            text-align: left;
        }
        th {
            background: #f8fafc;
            color: #374151;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.02em;
            white-space: nowrap;
            position: sticky;
            top: 0;
            z-index: 1;
        }
        tbody tr:hover td { background: #f8fbff; }
        tbody tr:last-child td { border-bottom: none; }
        .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .muted { color: var(--muted); }
        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 600;
            background: #eef2ff;
            color: #3730a3;
            white-space: nowrap;
        }
        .badge.gray { background: #f3f4f6; color: #374151; }
        .badge.green { background: var(--green-bg); color: var(--green); }
        .jabatan { font-weight: 600; color: #111827; margin-bottom: 3px; }
        .lokasi { color: #4b5563; font-size: 12px; }
        .pendidikan { font-size: 12px; color: #374151; line-height: 1.55; white-space: normal; word-break: break-word; }
        .lokasi-full { font-size: 11px; color: #6b7280; margin-top: 4px; line-height: 1.5; white-space: normal; word-break: break-word; }
        mark.hl {
            background: #fff3a3;
            color: #7a4b00;
            padding: 1px 4px;
            border-radius: 4px;
            font-weight: 700;
            box-shadow: inset 0 0 0 1px #f5d76e;
        }
        .pagination {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            justify-content: space-between;
            margin-top: 14px;
        }
        .pages { display: flex; flex-wrap: wrap; gap: 6px; }
        .page-link {
            padding: 7px 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            text-decoration: none;
            color: #374151;
            font-size: 13px;
            background: #fff;
            min-width: 36px;
            text-align: center;
        }
        .page-link:hover { background: #f9fafb; }
        .page-link.active { background: var(--primary); color: #fff; border-color: var(--primary); }
        .page-link.disabled { color: #9ca3af; pointer-events: none; background: #f9fafb; }
        .error {
            background: var(--danger-bg);
            color: var(--danger);
            border: 1px solid #fecaca;
            padding: 12px 14px;
            border-radius: 8px;
            margin-bottom: 16px;
        }
        .empty { padding: 32px 16px; text-align: center; color: var(--muted); }
        .note { font-size: 12px; color: var(--muted); margin-top: 10px; }
        .note a { color: var(--primary); }

        /* Tombol & modal detail */
        .btn-detail {
            padding: 5px 11px;
            border: 1px solid #bfdbfe;
            border-radius: 6px;
            background: var(--accent);
            color: #1e40af;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
        }
        .btn-detail:hover { background: #dbeafe; border-color: #93c5fd; }
        .row-actions { display: flex; flex-wrap: wrap; gap: 6px; }
        .btn-share-row {
            padding: 5px 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            background: #fff;
            color: #374151;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
        }
        .btn-share-row:hover { background: #f9fafb; }
        .btn-share-row[disabled] { opacity: 0.6; cursor: progress; }
        .toast {
            position: fixed;
            left: 50%;
            bottom: 24px;
            transform: translateX(-50%);
            z-index: 1200;
            max-width: calc(100% - 32px);
            padding: 10px 16px;
            border-radius: 8px;
            background: #111827;
            color: #fff;
            font-size: 13px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.22);
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s ease;
        }
        .toast.show { opacity: 1; }
        .toast.error { background: var(--danger); }
        body.modal-open { overflow: hidden; }
        .modal {
            position: fixed;
            inset: 0;
            z-index: 1000;
            display: none;
        }
        .modal.is-open { display: block; }
        .modal-backdrop {
            position: absolute;
            inset: 0;
            background: rgba(15, 23, 42, 0.55);
        }
        .modal-dialog {
            position: relative;
            max-width: 900px;
            width: calc(100% - 32px);
            max-height: calc(100vh - 64px);
            margin: 32px auto;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.25);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .modal-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            padding: 16px 20px;
            border-bottom: 1px solid var(--line);
            background: #f8fafc;
        }
        .modal-head h2 { margin: 0; font-size: 18px; color: #111827; }
        .modal-head .modal-sub { margin: 3px 0 0; font-size: 13px; color: var(--muted); }
        .modal-close {
            border: 0;
            background: transparent;
            font-size: 26px;
            line-height: 1;
            color: #6b7280;
            cursor: pointer;
            padding: 0 2px;
        }
        .modal-close:hover { color: #111827; }
        .modal-body { padding: 20px; overflow-y: auto; flex: 1 1 auto; min-height: 0; }
        .detail-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px 18px;
        }
        .detail-item { min-width: 0; }
        .detail-item.full { grid-column: 1 / -1; }
        .detail-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: var(--muted);
            margin-bottom: 3px;
        }
        .detail-value { font-size: 14px; color: #111827; word-break: break-word; }
        .detail-value.pre { white-space: pre-line; line-height: 1.55; }
        .detail-section-title {
            margin: 22px 0 10px;
            padding-top: 16px;
            border-top: 1px solid var(--line);
            font-size: 14px;
            font-weight: 700;
            color: #374151;
        }
        .syarat-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
        .syarat-item {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid var(--line);
            border-radius: 8px;
            font-size: 13px;
        }
        .syarat-item .badge { flex: 0 0 auto; }
        .detail-loading, .detail-error { padding: 24px 8px; text-align: center; color: var(--muted); }
        .detail-error { color: var(--danger); }
        .modal-foot {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            padding: 12px 20px;
            border-top: 1px solid var(--line);
            background: #f8fafc;
        }
        .modal-foot .btn { padding: 8px 15px; font-size: 13px; }
        .modal-foot .btn[disabled] { opacity: 0.5; cursor: not-allowed; }
        .modal-foot .watermark { margin-left: auto; font-size: 12px; font-weight: 700; color: var(--primary); }
        .share-status { flex: 1 1 100%; font-size: 12px; color: var(--muted); }
        .share-status:empty { display: none; }
        .share-status.error { color: var(--danger); }
        .share-preview { margin-top: 18px; padding-top: 14px; border-top: 1px solid var(--line); }
        .share-preview img {
            display: block;
            width: 100%;
            height: auto;
            border: 1px solid var(--line);
            border-radius: 8px;
        }
        @media (max-width: 700px) {
            .detail-grid { grid-template-columns: 1fr; }
            .modal-dialog { margin: 12px auto; max-height: calc(100vh - 24px); }
            .modal-foot .btn { flex: 1 1 45%; }
            .modal-foot .watermark { flex: 1 1 100%; margin-left: 0; text-align: right; }
        }

        .site-footer {
            max-width: 1520px;
            margin: 0 auto 28px;
            padding: 0 16px;
            text-align: center;
            font-size: 12px;
            color: var(--muted);
        }
        .site-footer strong { color: var(--primary); }
        .site-footer a { color: var(--primary); }
        .site-footer .footer-repo { display: block; margin-top: 6px; }

        /* Select2 tweaks agar selaras dengan form */
        .select2-container .select2-selection--single {
            height: 40px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
        }
        .select2-container--default .select2-selection--single .select2-selection__rendered {
            line-height: 38px;
            padding-left: 10px;
            padding-right: 28px;
            font-size: 14px;
            color: #1f2937;
        }
        .select2-container--default .select2-selection--single .select2-selection__placeholder { color: #6b7280; }
        .select2-container--default .select2-selection--single .select2-selection__arrow { height: 38px; right: 6px; }
        .select2-container--default.select2-container--focus .select2-selection--single {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(26,115,232,0.10);
        }
        .select2-dropdown { border-color: #d1d5db; }
        .select2-results__option { font-size: 13px; }
        .select2-container { width: 100% !important; }

        @media (max-width: 1200px) {
            .filters { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 800px) {
            .filters { grid-template-columns: repeat(2, minmax(0, 1fr)); }

            /* Tabel berubah menjadi kartu agar tidak perlu scroll horizontal */
            .table-wrap { overflow: visible; border: 0; border-radius: 0; }
            table { display: block; min-width: 0; font-size: 14px; }
            thead { display: none; }
            tbody { display: block; }
            tbody tr {
                display: block;
                background: #fff;
                border: 1px solid var(--line);
                border-radius: 10px;
                padding: 12px 14px;
                margin-bottom: 12px;
                box-shadow: 0 1px 2px rgba(0,0,0,0.04);
            }
            tbody tr:hover td { background: transparent; }
            tbody tr:last-child td { border-bottom: 0; }
            tbody td {
                display: block;
                border: 0;
                padding: 5px 0;
                text-align: left;
            }
            tbody td::before {
                content: attr(data-label);
                display: block;
                font-size: 10px;
                font-weight: 700;
                letter-spacing: 0.03em;
                text-transform: uppercase;
                color: var(--muted);
                margin-bottom: 2px;
            }
            tbody td[data-label=""]::before, tbody td:not([data-label])::before { display: none; }
            tbody td.col-no { display: none; }
            tbody td.num { text-align: left; }
            tbody td.col-aksi { padding-top: 10px; }
            tbody td.col-aksi .row-actions { display: flex; gap: 8px; }
            tbody td.col-aksi .row-actions button { flex: 1 1 0; padding: 10px; font-size: 13px; }
            .empty { padding: 24px 8px; }
        }
        @media (max-width: 600px) {
            .filters { grid-template-columns: 1fr; }
            .page-header h1 { font-size: 23px; }
            .actions-row { flex-direction: column; align-items: stretch; }
            .per-page { width: 100%; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="page-header">
        <div class="row">
            <div class="col-7">
                <div class="page-title-row">
                    <h1>Data Formasi CASN</h1>
                    <?php if (!empty($syncInfo['terakhir_diperbarui'])): ?>
                        <span class="updated-at" title="Terakhir diperbarui">Diperbarui <?= h((string)$syncInfo['terakhir_diperbarui']) ?></span>
                    <?php endif; ?>
                </div>
                <p>Portal pencarian formasi CASN. Gunakan filter di bawah untuk menemukan formasi yang sesuai.</p>
            </div>
            <div class="col-5">
                <!--<div class="top-actions">
                    <a class="github-fork"
                       href="https://github.com/v3nd3tt4/apiformasicpns2026"
                       target="_blank" rel="noopener noreferrer"
                       title="Fork proyek ini di GitHub untuk self-hosted"
                       aria-label="Fork proyek ini di GitHub untuk self-hosted (membuka tab baru)">
                        <svg class="github-fork-icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                            <path fill="currentColor" d="M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.13-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.02.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27s1.36.09 2 .27c1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.01 8.01 0 0 0 16 8c0-4.42-3.58-8-8-8z"/>
                        </svg>
                        <span class="github-fork-text">
                            <span class="github-fork-label">Fork di GitHub</span>
                            <span class="github-fork-sub">Self-host gratis</span>
                        </span>
                        <svg class="github-fork-arrow" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false">
                            <path d="M3.5 1.5h7v7M10.5 1.5 1.5 10.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </a>
                </div>-->
            </div>
        </div>

    </div>

    <?php if ($dbError): ?>
        <div class="error">
            <strong>Gagal memuat data.</strong><br>
            <?= h($dbError) ?><br>
            <span class="muted">Pastikan database sudah diimport (<code>python getFormasi.py --file data_formasi.json</code>) dan konfigurasi DB benar.</span>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-title">Filter Pencarian</div>
        <form method="get" action="<?= $self ?>" id="filterForm">
            <div class="filters">
                <div class="field">
                    <label for="instansi">Instansi</label>
                    <select id="instansi" name="instansi" class="select2" data-placeholder="Semua Instansi">
                        <option value="">Semua Instansi</option>
                        <?php foreach ($optInstansi as $opt): ?>
                            <option value="<?= h((string)$opt) ?>" <?= $instansi === (string)$opt ? 'selected' : '' ?>><?= h((string)$opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="jenis_pengadaan">Jenis Pengadaan</label>
                    <select id="jenis_pengadaan" name="jenis_pengadaan" class="select2" data-placeholder="Semua Jenis Pengadaan">
                        <option value="">Semua Jenis Pengadaan</option>
                        <?php foreach ($optJenisPengadaan as $opt): ?>
                            <option value="<?= h((string)$opt) ?>" <?= $jenisPengadaan === (string)$opt ? 'selected' : '' ?>><?= h((string)$opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="jenis_formasi">Jenis Formasi</label>
                    <select id="jenis_formasi" name="jenis_formasi" class="select2" data-placeholder="Semua Jenis Formasi">
                        <option value="">Semua Jenis Formasi</option>
                        <?php foreach ($optJenisFormasi as $opt): ?>
                            <option value="<?= h((string)$opt) ?>" <?= $jenisFormasi === (string)$opt ? 'selected' : '' ?>><?= h((string)$opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="group_pendidikan">Jenjang Pendidikan</label>
                    <select id="group_pendidikan" name="group_pendidikan" class="select2" data-placeholder="Semua Jenjang Pendidikan">
                        <option value="">Semua Jenjang Pendidikan</option>
                        <?php foreach ($optGroupPendidikan as $opt): ?>
                            <option value="<?= h((string)$opt) ?>" <?= $groupPendidikan === (string)$opt ? 'selected' : '' ?>><?= h((string)$opt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="pendidikan">Jurusan Pendidikan</label>
                    <select id="pendidikan" name="pendidikan" class="select2-ajax" data-field="pendidikan" data-placeholder="Ketik untuk cari jurusan...">
                        <option value="">Semua Jurusan Pendidikan</option>
                        <?php if ($pendidikan !== ''): ?>
                            <option value="<?= h($pendidikan) ?>" selected><?= h($pendidikan) ?></option>
                        <?php endif; ?>
                    </select>
                    <div class="hint">Ketik nama jurusan (contoh: S-1 Hukum, D-III Keperawatan).</div>
                </div>

                <div class="field">
                    <label for="daerah">Lokasi / Daerah</label>
                    <select id="daerah" name="daerah" class="select2-ajax" data-field="daerah" data-placeholder="Ketik untuk cari daerah...">
                        <option value="">Semua Lokasi / Daerah</option>
                        <?php if ($daerah !== ''): ?>
                            <option value="<?= h($daerah) ?>" selected><?= h($daerah) ?></option>
                        <?php endif; ?>
                    </select>
                    <div class="hint">Pilih nama daerah (jika tidak spesifik akan tampil sebagai "Pusat").</div>
                </div>

                <div class="field">
                    <label for="jabatan">Jabatan</label>
                    <select id="jabatan" name="jabatan" class="select2-ajax" data-field="jabatan" data-placeholder="Ketik untuk cari jabatan...">
                        <option value="">Semua Jabatan</option>
                        <?php if ($jabatan !== ''): ?>
                            <option value="<?= h($jabatan) ?>" selected><?= h($jabatan) ?></option>
                        <?php endif; ?>
                    </select>
                    <div class="hint">Cari berdasarkan nama jabatan.</div>
                </div>

                <div class="field per-page">
                    <label for="per_page">Tampilkan per halaman</label>
                    <select id="per_page" name="per_page" class="select2-nosearch">
                        <?php foreach ([10, 20, 50, 100] as $n): ?>
                            <option value="<?= $n ?>" <?= $perPage === $n ? 'selected' : '' ?>><?= $n ?> data</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="actions-row">
                <div class="actions-left">
                    <button type="submit" class="btn btn-primary">Terapkan Filter</button>
                    <a class="btn btn-secondary" href="<?= $self ?>">Reset</a>
                </div>
                <div class="muted" style="font-size:12px;">
                    <?php if (!$hasDaerah): ?>
                        Catatan: kolom daerah belum ada di DB. Jalankan ulang <code>python import_formasi.py --file data_formasi.json</code> untuk hasil filter daerah yang lebih cepat/akurat.
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="meta">
            <div>
                Menampilkan <strong><?= number_format(count($rows), 0, ',', '.') ?></strong>
                dari <strong><?= number_format($total, 0, ',', '.') ?></strong> formasi
                &nbsp;|&nbsp; Total kebutuhan: <strong><?= number_format($totalJumlah, 0, ',', '.') ?></strong> orang
            </div>
            <div>Halaman <?= number_format($page, 0, ',', '.') ?> dari <?= number_format($totalPages, 0, ',', '.') ?></div>
        </div>

        <?php if ($activeFilters): ?>
            <div class="active-filters">
                <?php foreach ($activeFilters as $label => $val): ?>
                    <span class="chip"><b><?= h($label) ?>:</b> <?= h((string)$val) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:48px;" class="num">No</th>
                        <th>Instansi</th>
                        <th>Jabatan</th>
                        <th>Lokasi (Daerah)</th>
                        <th>Jenis</th>
                        <th>Pendidikan</th>
                        <th class="num">Formasi</th>
                        <th class="num">Usia</th>
                        <th>Penghasilan</th>
                        <!--<th style="width:150px;">Aksi</th>-->
                    </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="10" class="empty">Tidak ada data yang cocok dengan filter.</td></tr>
                <?php else: ?>
                    <?php $no = $offset + 1; foreach ($rows as $r): ?>
                        <?php
                            // Tampilkan daerah hasil deteksi (konsisten walau DB lama belum di-reimport)
                            $daerahTampil = derive_daerah((string)($r['lokasi_formasi'] ?? ''));
                            if ($daerahTampil === '') $daerahTampil = 'Pusat';
                        ?>
                        <tr>
                            <td class="num muted col-no" data-label="No"><?= $no++ ?></td>
                            <td data-label="Instansi">
                                <div><?= h($r['instansi']) ?></div>
                                <div class="muted" style="font-size:12px; margin-top:2px;"><?= h($r['jabatan_kode'] ?? '') ?></div>
                                <div class="row-actions">
                                    <button type="button" class="btn-detail"
                                            data-id="<?= h((string)$r['id']) ?>"
                                            title="Lihat detail lengkap">Detail</button>
                                    <button type="button" class="btn-share-row"
                                            data-id="<?= h((string)$r['id']) ?>"
                                            title="Bagikan atau unduh gambar formasi">Bagikan</button>
                                </div>
                            </td>
                            <td data-label="Jabatan">
                                <div class="jabatan"><?= highlight($r['nama_jabatan'] ?? '', $jabatan !== '' ? [$jabatan] : []) ?></div>
                            </td>
                            <td data-label="Lokasi (Daerah)">
                                <div class="lokasi" style="font-size:13px; color:#1f2937; font-weight:600;"><?= highlight($daerahTampil, $daerah !== '' ? [$daerah] : []) ?></div>
                                <div class="lokasi-full"><?= highlight((string)($r['lokasi_formasi'] ?? ''), $daerah !== '' ? [$daerah] : []) ?></div>
                            </td>
                            <td data-label="Jenis">
                                <div><span class="badge gray"><?= h($r['jenis_pengadaan'] ?: '-') ?></span></div>
                                <div style="margin-top:4px;"><span class="badge"><?= h($r['jenis_formasi'] ?: '-') ?></span></div>
                                <?php if ((string)$r['is_butuh_str'] === '1'): ?>
                                    <div style="margin-top:4px;"><span class="badge green">Butuh STR</span></div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Pendidikan">
                                <div style="font-weight:600; font-size:12px; margin-bottom:3px;"><?= highlight((string)($r['group_pendidikan'] ?? '-'), $groupPendidikan !== '' ? [$groupPendidikan] : []) ?></div>
                                <div class="pendidikan"><?= highlight((string)($r['nama_pendidikan'] ?? ''), $pendidikan !== '' ? [$pendidikan] : []) ?></div>
                            </td>
                            <td class="num" data-label="Formasi"><strong><?= number_format((int)($r['jumlah'] ?? 0), 0, ',', '.') ?></strong></td>
                            <td class="num muted" data-label="Usia" style="white-space:nowrap;">
                                <?= h((string)($r['usia_min'] ?? '-')) ?> - <?= h((string)($r['usia_max'] ?? '-')) ?> th
                            </td>
                            <td data-label="Penghasilan" style="white-space:nowrap; font-size:12px;">
                                <div><?= h(fmt_rupiah($r['penghasilan_min'])) ?></div>
                                <div class="muted">s/d <?= h(fmt_rupiah($r['penghasilan_max'])) ?></div>
                            </td>
                            <!--<td class="col-aksi" data-label="">
                                <div class="row-actions">
                                    <button type="button" class="btn-detail"
                                            data-id="<?= h((string)$r['id']) ?>"
                                            title="Lihat detail lengkap">Detail</button>
                                    <button type="button" class="btn-share-row"
                                            data-id="<?= h((string)$r['id']) ?>"
                                            title="Bagikan atau unduh gambar formasi">Bagikan</button>
                                </div>
                            </td>-->
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <div class="pages">
                    <?php
                    $prev = max(1, $page - 1);
                    $next = min($totalPages, $page + 1);
                    $start = max(1, $page - 2);
                    $end = min($totalPages, $page + 2);
                    ?>
                    <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(build_url(['page' => 1])) ?>">« Awal</a>
                    <a class="page-link <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= h(build_url(['page' => $prev])) ?>">‹ Prev</a>
                    <?php if ($start > 1): ?><span class="page-link disabled">...</span><?php endif; ?>
                    <?php for ($p = $start; $p <= $end; $p++): ?>
                        <a class="page-link <?= $p === $page ? 'active' : '' ?>" href="<?= h(build_url(['page' => $p])) ?>"><?= $p ?></a>
                    <?php endfor; ?>
                    <?php if ($end < $totalPages): ?><span class="page-link disabled">...</span><?php endif; ?>
                    <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(build_url(['page' => $next])) ?>">Next ›</a>
                    <a class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>" href="<?= h(build_url(['page' => $totalPages])) ?>">Akhir »</a>
                </div>
                <div class="muted" style="font-size:13px;">Total <?= number_format($totalPages, 0, ',', '.') ?> halaman</div>
            </div>
        <?php endif; ?>

        <div class="note">Tip: pada filter <strong>Jurusan Pendidikan</strong>, ketik nama jurusan (mis. "Hukum", "Informatika", "Keperawatan") lalu pilih dari daftar.</div>
    </div>
</div>

<footer class="site-footer">
    <span>&copy; <?= date('Y') ?> <strong>cpns2026.pilopa.my.id</strong> &middot; Sumber data: SSCASN/BKN &middot;
        Informasi resmi: <a href="https://sscasn.bkn.go.id/daftar-formasi/" target="_blank" rel="noopener noreferrer">sscasn.bkn.go.id/daftar-formasi</a></span>
    <span class="footer-repo">Ingin self-host? <a href="https://github.com/v3nd3tt4/apiformasicpns2026" target="_blank" rel="noopener noreferrer">Fork repo di GitHub</a> — gratis dan terbuka.</span>
</footer>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<!-- Modal detail formasi + persyaratan -->
<div class="modal" id="detailModal" aria-hidden="true">
    <div class="modal-backdrop" data-close></div>
    <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="detailTitle">
        <div class="modal-head">
            <div>
                <h2 id="detailTitle">Detail Formasi</h2>
                <p class="modal-sub" id="detailSub"></p>
            </div>
            <button type="button" class="modal-close" data-close aria-label="Tutup">&times;</button>
        </div>
        <div class="modal-body" id="detailBody"></div>
        <div class="modal-foot">
            <button type="button" class="btn btn-primary" id="btnShareImage" disabled>Bagikan Gambar</button>
            <button type="button" class="btn btn-secondary" id="btnDownloadImage" disabled>Unduh</button>
            <span class="watermark">cpns2026.pilopa.my.id</span>
            <div class="share-status" id="shareStatus" role="status" aria-live="polite"></div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
(function () {
    var baseUrl = <?= json_encode(strtok((string)$_SERVER['REQUEST_URI'], '?'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

    // Select2 untuk dropdown statis (opsi sudah ada di HTML)
    $('.select2').each(function () {
        var $el = $(this);
        $el.select2({
            width: '100%',
            allowClear: true,
            placeholder: $el.data('placeholder') || 'Pilih...'
        });
    });

    // Select2 tanpa kotak pencarian (untuk per_page)
    $('.select2-nosearch').select2({
        width: '100%',
        minimumResultsForSearch: Infinity
    });

    // Select2 dengan AJAX (jurusan pendidikan, daerah, jabatan) - data besar
    $('.select2-ajax').each(function () {
        var $el = $(this);
        var field = $el.data('field');
        $el.select2({
            width: '100%',
            allowClear: true,
            placeholder: $el.data('placeholder') || 'Ketik untuk mencari...',
            minimumInputLength: 0,
            ajax: {
                url: baseUrl,
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        action: 'options',
                        field: field,
                        q: params.term || '',
                        page: params.page || 1
                    };
                },
                processResults: function (data, params) {
                    params.page = params.page || 1;
                    return {
                        results: data.results || [],
                        pagination: { more: data.pagination && data.pagination.more }
                    };
                },
                cache: true
            },
            language: {
                inputTooShort: function () { return 'Ketik untuk mencari...'; },
                searching: function () { return 'Mencari...'; },
                noResults: function () { return 'Tidak ada hasil'; },
                loadingMore: function () { return 'Memuat lainnya...'; }
            }
        });
    });

    // Auto-submit saat per_page berubah
    $('#per_page').on('change', function () {
        document.getElementById('filterForm').submit();
    });

    // --- Modal detail formasi + persyaratan ---
    var modal = document.getElementById('detailModal');
    var modalBody = document.getElementById('detailBody');
    var modalSub = document.getElementById('detailSub');
    var lastFocus = null;
    var lastDetail = null;
    var shareStatusEl = document.getElementById('shareStatus');
    var btnShare = document.getElementById('btnShareImage');
    var btnDownload = document.getElementById('btnDownloadImage');
    var toastEl = document.getElementById('toast');
    var toastTimer = null;
    var OFFICIAL_URL = 'https://sscasn.bkn.go.id/daftar-formasi/';
    var OFFICIAL_TEXT = 'Informasi resmi dapat dilihat di ' + OFFICIAL_URL;

    function make(tag, cls, value) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (value !== undefined) e.textContent = value;
        return e;
    }
    function text(v) {
        return (v === null || v === undefined || v === '') ? '-' : String(v);
    }
    function fmtNum(v) {
        if (v === null || v === undefined || v === '') return '-';
        var n = Number(v);
        return isNaN(n) ? String(v) : n.toLocaleString('id-ID');
    }
    function fmtRp(v) {
        if (v === null || v === undefined || v === '') return '-';
        var n = Number(v);
        return isNaN(n) ? String(v) : 'Rp ' + n.toLocaleString('id-ID');
    }
    function addItem(grid, label, value, opts) {
        opts = opts || {};
        var box = make('div', 'detail-item' + (opts.full ? ' full' : ''));
        box.appendChild(make('div', 'detail-label', label));
        box.appendChild(make('div', 'detail-value' + (opts.pre ? ' pre' : ''), value));
        grid.appendChild(box);
    }
    function openModal() {
        lastFocus = document.activeElement;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
        var closeBtn = modal.querySelector('.modal-close');
        if (closeBtn) closeBtn.focus();
    }
    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
        clearSharePreview();
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    function setShareStatus(msg, isError) {
        shareStatusEl.textContent = msg || '';
        shareStatusEl.classList.toggle('error', !!isError);
    }
    function showToast(msg, isError) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.toggle('error', !!isError);
        toastEl.classList.add('show');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            toastEl.classList.remove('show');
        }, 3500);
    }
    function setShareEnabled(on) {
        btnShare.disabled = !on;
        btnDownload.disabled = !on;
    }
    function showLoading() {
        lastDetail = null;
        clearSharePreview();
        setShareStatus('', false);
        setShareEnabled(false);
        modalSub.textContent = '';
        modalBody.innerHTML = '';
        modalBody.appendChild(make('div', 'detail-loading', 'Memuat detail...'));
    }
    function renderDetail(payload) {
        var d = payload.data || {};
        var syarat = payload.persyaratan || [];

        modalSub.textContent = [d.instansi, d.nama_jabatan].filter(Boolean).join(' — ');
        modalBody.innerHTML = '';

        var grid = make('div', 'detail-grid');
        addItem(grid, 'Instansi', text(d.instansi));
        addItem(grid, 'Nama Jabatan', text(d.nama_jabatan));
        addItem(grid, 'Kode Jabatan', text(d.jabatan_kode));
        addItem(grid, 'Jenis Pengadaan', text(d.jenis_pengadaan));
        addItem(grid, 'Jenis Formasi', text(d.jenis_formasi));
        addItem(grid, 'Periode', text(d.periode));
        addItem(grid, 'Jenjang Pendidikan', text(d.group_pendidikan));
        addItem(grid, 'Jurusan Pendidikan', text(d.nama_pendidikan), { full: true });
        addItem(grid, 'Daerah', text(d.daerah));
        addItem(grid, 'Lokasi Formasi', text(d.lokasi_formasi), { full: true });
        addItem(grid, 'Jumlah Formasi', fmtNum(d.jumlah));
        addItem(grid, 'Usia', (d.usia_min == null && d.usia_max == null)
            ? '-' : (text(d.usia_min) + ' - ' + text(d.usia_max) + ' tahun'));
        addItem(grid, 'Penghasilan', fmtRp(d.penghasilan_min) + ' s/d ' + fmtRp(d.penghasilan_max));
        addItem(grid, 'Butuh STR', String(d.is_butuh_str) === '1' ? 'Ya' : 'Tidak');
        addItem(grid, 'Disabilitas', String(d.is_disabilitas) === '1' ? 'Ya' : 'Tidak');
        addItem(grid, 'Nama Event', text(d.nama_event), { full: true });
        addItem(grid, 'Event ID', text(d.event_id));
        addItem(grid, 'Rekrutmen ID', text(d.rekrutmen_id));
        addItem(grid, 'ID Formasi', text(d.id), { full: true });
        addItem(grid, 'Jobdesc', text(d.jobdesc), { full: true, pre: true });
        addItem(grid, 'Dibuat', text(d.created_at));
        addItem(grid, 'Diperbarui', text(d.updated_at));
        modalBody.appendChild(grid);

        modalBody.appendChild(make('div', 'detail-section-title', 'Persyaratan (' + syarat.length + ')'));
        if (!syarat.length) {
            modalBody.appendChild(make('div', 'note', 'Tidak ada data persyaratan untuk formasi ini.'));
        } else {
            var ul = make('ul', 'syarat-list');
            syarat.forEach(function (s) {
                var wajib = String(s.mandatory) === '1';
                var li = make('li', 'syarat-item');
                li.appendChild(make('span', 'badge' + (wajib ? '' : ' gray'), wajib ? 'Wajib' : 'Opsional'));
                li.appendChild(make('span', '', text(s.nama)));
                ul.appendChild(li);
            });
            modalBody.appendChild(ul);
        }

        var official = make('div', 'note');
        official.appendChild(document.createTextNode('Informasi resmi dapat dilihat di '));
        var officialLink = document.createElement('a');
        officialLink.href = OFFICIAL_URL;
        officialLink.target = '_blank';
        officialLink.rel = 'noopener noreferrer';
        officialLink.textContent = OFFICIAL_URL;
        official.appendChild(officialLink);
        modalBody.appendChild(official);

        lastDetail = payload;
        setShareEnabled(true);
        setShareStatus('', false);
    }

    // --- Gambar share (canvas) ---
    function roundRect(ctx, x, y, w, h, r) {
        var radius = Math.min(r, h / 2);
        ctx.beginPath();
        ctx.moveTo(x + radius, y);
        ctx.lineTo(x + w - radius, y);
        ctx.arcTo(x + w, y, x + w, y + radius, radius);
        ctx.lineTo(x + w, y + h - radius);
        ctx.arcTo(x + w, y + h, x + w - radius, y + h, radius);
        ctx.lineTo(x + radius, y + h);
        ctx.arcTo(x, y + h, x, y + h - radius, radius);
        ctx.lineTo(x, y + radius);
        ctx.arcTo(x, y, x + radius, y, radius);
        ctx.closePath();
    }
    function wrapLines(ctx, value, maxWidth) {
        var str = String(value == null ? '' : value).replace(/\s+/g, ' ').trim();
        if (!str) return ['-'];
        var lines = [];
        var line = '';
        function put(word) {
            var test = line ? line + ' ' + word : word;
            if (ctx.measureText(test).width <= maxWidth) { line = test; return; }
            if (line) { lines.push(line); line = ''; }
            if (ctx.measureText(word).width <= maxWidth) { line = word; return; }
            var chunk = '';
            for (var i = 0; i < word.length; i++) {
                var t = chunk + word[i];
                if (ctx.measureText(t).width > maxWidth && chunk) {
                    lines.push(chunk);
                    chunk = word[i];
                } else {
                    chunk = t;
                }
            }
            line = chunk;
        }
        str.split(' ').forEach(put);
        if (line) lines.push(line);
        return lines;
    }
    function buildShareCanvas(d, syarat) {
        var W = 1080, PAD = 64, CW = W - PAD * 2;
        var FONT = '"Segoe UI", Roboto, Arial, sans-serif';
        var measure = document.createElement('canvas').getContext('2d');
        var ops = [];
        var y = 96;

        function setFont(size, weight) {
            measure.font = (weight || '400') + ' ' + size + 'px ' + FONT;
        }
        function push(lines, x, top, size, weight, color, lh, align) {
            ops.push({ type: 'text', lines: lines, x: x, y: top, size: size, weight: weight, color: color, lh: lh, align: align || 'left' });
        }
        function block(value, opts) {
            opts = opts || {};
            var size = opts.size || 26;
            var weight = opts.weight || '400';
            var lh = opts.lh || Math.round(size * 1.45);
            setFont(size, weight);
            var lines = wrapLines(measure, value, opts.width || CW);
            if (opts.maxLines && lines.length > opts.maxLines) {
                lines = lines.slice(0, opts.maxLines);
                lines[lines.length - 1] = lines[lines.length - 1].replace(/\s+\S*$/, '') + '…';
            }
            push(lines, opts.x != null ? opts.x : PAD, y + (opts.mt || 0), size, weight, opts.color || '#111827', lh, opts.align);
            y += (opts.mt || 0) + lines.length * lh + (opts.mb || 0);
        }
        function label(value, mb) {
            block(String(value).toUpperCase(), { size: 19, weight: '700', color: '#9ca3af', lh: 24, mb: mb == null ? 4 : mb });
        }
        function divider(mt, mb) {
            y += mt || 0;
            ops.push({ type: 'line', x1: PAD, x2: W - PAD, y: y, color: '#e5e7eb' });
            y += mb || 0;
        }
        function badgeRow(items) {
            var x = PAD, padX = 18, h = 40, gap = 10, shown = 0;
            setFont(21, '600');
            items.forEach(function (item) {
                if (!item) return;
                var w = measure.measureText(item.text).width + padX * 2;
                if (x + w > W - PAD) return;
                ops.push({ type: 'badge', x: x, y: y, w: w, h: h, text: item.text, bg: item.bg, color: item.color });
                x += w + gap;
                shown++;
            });
            if (shown) y += h;
        }
        function fields(pairs) {
            var gapX = 32, colW = (CW - gapX) / 2;
            for (var i = 0; i < pairs.length; i += 2) {
                var cells = [];
                var rowH = 0;
                for (var c = 0; c < 2; c++) {
                    var pair = pairs[i + c];
                    if (!pair) continue;
                    setFont(19, '700');
                    var lab = wrapLines(measure, String(pair[0]).toUpperCase(), colW);
                    setFont(26, '400');
                    var val = wrapLines(measure, pair[1], colW);
                    var h = lab.length * 24 + 6 + val.length * 34;
                    cells.push({ x: PAD + c * (colW + gapX), lab: lab, val: val });
                    rowH = Math.max(rowH, h);
                }
                cells.forEach(function (cell) {
                    push(cell.lab, cell.x, y, 19, '700', '#9ca3af', 24);
                    push(cell.val, cell.x, y + cell.lab.length * 24 + 6, 26, '400', '#111827', 34);
                });
                y += rowH + 20;
            }
        }

        setFont(20, '700');
        push(['FORMASI CASN'], PAD, 42, 20, '700', '#1a73e8', 26);
        push(['cpns2026.pilopa.my.id'], W - PAD, 42, 20, '700', '#1a73e8', 26, 'right');

        block(d.nama_jabatan || '-', { size: 46, weight: '700', lh: 58, maxLines: 3, mb: 8 });
        block(d.instansi || '-', { size: 26, weight: '600', lh: 36, color: '#4b5563', maxLines: 2, mb: 20 });

        badgeRow([
            d.jenis_pengadaan ? { text: d.jenis_pengadaan, bg: '#f3f4f6', color: '#374151' } : null,
            d.jenis_formasi ? { text: d.jenis_formasi, bg: '#eef2ff', color: '#3730a3' } : null,
            d.group_pendidikan ? { text: d.group_pendidikan, bg: '#ecfdf5', color: '#166534' } : null
        ]);
        divider(22, 26);

        fields([
            ['Daerah', text(d.daerah)],
            ['Jumlah Formasi', fmtNum(d.jumlah) + ' orang'],
            ['Usia', (d.usia_min == null && d.usia_max == null) ? '-' : (text(d.usia_min) + ' - ' + text(d.usia_max) + ' tahun')],
            ['Penghasilan', fmtRp(d.penghasilan_min) + ' s/d ' + fmtRp(d.penghasilan_max)],
            ['Jenjang', text(d.group_pendidikan)],
            ['Butuh STR', String(d.is_butuh_str) === '1' ? 'Ya' : 'Tidak']
        ]);

        label('Lokasi Formasi', 4);
        block(d.lokasi_formasi || '-', { size: 24, lh: 32, mb: 16, maxLines: 3 });
        label('Jurusan Pendidikan', 4);
        block(d.nama_pendidikan || '-', { size: 24, lh: 32, mb: 8, maxLines: 4 });

        divider(18, 24);

        block('Persyaratan (' + syarat.length + ')', { size: 28, weight: '700', lh: 38, mb: 14 });
        if (!syarat.length) {
            block('Tidak ada data persyaratan.', { size: 24, color: '#6b7280', lh: 32 });
        } else {
            // Tampilkan seluruh persyaratan tanpa dipotong
            syarat.forEach(function (s, idx) {
                setFont(24, '400');
                var lines = wrapLines(measure, s.nama, CW - 48);
                push([String(idx + 1) + '.'], PAD, y, 24, '700', '#1a73e8', 34);
                push(lines, PAD + 48, y, 24, '400', '#374151', 34);
                y += lines.length * 34 + 16;
            });
        }

        divider(18, 24);
        block(OFFICIAL_TEXT, { size: 20, color: '#374151', lh: 28, mb: 14 });
        push(['Diperbarui: ' + text(d.updated_at || d.created_at)], PAD, y, 20, '400', '#6b7280', 28);
        push(['Sumber: cpns2026.pilopa.my.id'], W - PAD, y, 20, '700', '#1a73e8', 28, 'right');
        y += 28 + 22;

        // Footer ajakan self-host, sama seperti footer di halaman web
        var selfHostText = 'Ingin self-host? Fork repo di GitHub — gratis dan terbuka.';
        var selfHostUrl = 'https://github.com/v3nd3tt4/apiformasicpns2026';
        setFont(23, '600');
        var selfHostLines = wrapLines(measure, selfHostText, CW - 48);
        setFont(22, '700');
        var selfHostUrlLines = wrapLines(measure, selfHostUrl, CW - 48);
        var footPad = 20;
        var footH = footPad * 2 + selfHostLines.length * 31 + 8 + selfHostUrlLines.length * 29;
        ops.push({ type: 'box', x: PAD, y: y, w: CW, h: footH, r: 14, bg: '#f8fafc', stroke: '#e5e7eb' });
        push(selfHostLines, PAD + 24, y + footPad, 23, '600', '#111827', 31);
        push(selfHostUrlLines, PAD + 24, y + footPad + selfHostLines.length * 31 + 8, 22, '700', '#1a73e8', 29);
        y += footH + 28;

        var H = y + 40;
        var canvas = document.createElement('canvas');
        canvas.width = W;
        canvas.height = H;
        var ctx = canvas.getContext('2d');

        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, W, H);
        var grad = ctx.createLinearGradient(0, 0, W, 0);
        grad.addColorStop(0, '#1a73e8');
        grad.addColorStop(1, '#60a5fa');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, W, 12);

        ctx.save();
        ctx.translate(W / 2, H / 2);
        ctx.rotate(-Math.PI / 6);
        ctx.font = '700 140px ' + FONT;
        ctx.fillStyle = 'rgba(26, 115, 232, 0.055)';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText('cpns2026.pilopa.my.id', 0, 0);
        ctx.restore();

        ops.forEach(function (op) {
            if (op.type === 'text') {
                ctx.font = op.weight + ' ' + op.size + 'px ' + FONT;
                ctx.fillStyle = op.color;
                ctx.textAlign = op.align || 'left';
                ctx.textBaseline = 'top';
                op.lines.forEach(function (line, i) {
                    ctx.fillText(line, op.x, op.y + i * op.lh);
                });
            } else if (op.type === 'line') {
                ctx.strokeStyle = op.color;
                ctx.lineWidth = 2;
                ctx.beginPath();
                ctx.moveTo(op.x1, op.y + 1);
                ctx.lineTo(op.x2, op.y + 1);
                ctx.stroke();
            } else if (op.type === 'badge') {
                roundRect(ctx, op.x, op.y, op.w, op.h, op.h / 2);
                ctx.fillStyle = op.bg;
                ctx.fill();
                ctx.fillStyle = op.color;
                ctx.font = '600 21px ' + FONT;
                ctx.textAlign = 'left';
                ctx.textBaseline = 'middle';
                ctx.fillText(op.text, op.x + 18, op.y + op.h / 2);
            } else if (op.type === 'box') {
                roundRect(ctx, op.x, op.y, op.w, op.h, op.r);
                ctx.fillStyle = op.bg;
                ctx.fill();
                if (op.stroke) {
                    ctx.strokeStyle = op.stroke;
                    ctx.lineWidth = 2;
                    ctx.stroke();
                }
            }
        });

        return canvas;
    }
    function slugify(value) {
        return String(value || 'formasi').toLowerCase()
            .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60) || 'formasi';
    }
    function downloadBlob(blob, filename) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 5000);
    }
    function makeShareFile(payload) {
        return new Promise(function (resolve, reject) {
            var detail = payload || lastDetail;
            if (!detail) { reject(new Error('Detail belum dimuat.')); return; }
            var data = detail.data || {};
            var canvas = buildShareCanvas(data, detail.persyaratan || []);
            canvas.toBlob(function (blob) {
                if (!blob) { reject(new Error('Gagal membuat gambar.')); return; }
                var filename = 'formasi-' + slugify(data.nama_jabatan) + '-cpns2026.pilopa.my.id.png';
                var file = null;
                try { file = new File([blob], filename, { type: 'image/png' }); } catch (e) { file = null; }
                resolve({ blob: blob, filename: filename, file: file, data: data });
            }, 'image/png');
        });
    }
    function canShareFile(file) {
        if (!file || !navigator.share || !navigator.canShare) return false;
        try { return navigator.canShare({ files: [file] }); } catch (e) { return false; }
    }
    function clearSharePreview() {
        var old = document.getElementById('sharePreview');
        if (!old) return;
        if (old.dataset.url) URL.revokeObjectURL(old.dataset.url);
        old.remove();
    }
    function showSharePreview(res) {
        clearSharePreview();
        var wrap = make('div', 'share-preview');
        wrap.id = 'sharePreview';
        var url = URL.createObjectURL(res.blob);
        wrap.dataset.url = url;
        var img = document.createElement('img');
        img.src = url;
        img.alt = 'Pratinjau gambar formasi untuk dibagikan';
        wrap.appendChild(img);
        wrap.appendChild(make('div', 'note', 'Di HP: tekan lama gambar untuk menyimpan atau membagikan langsung ke WhatsApp/Status.'));
        modalBody.appendChild(wrap);
        if (wrap.scrollIntoView) wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    function shareFallback(res, onStatus) {
        downloadBlob(res.blob, res.filename);
        onStatus('Share tidak tersedia di perangkat ini. Gambar diunduh — bagikan lewat WhatsApp/Status.', false, res);
    }
    function shareImage(payload, onStatus, onPreview) {
        return makeShareFile(payload).then(function (res) {
            if (onPreview) onPreview(res);
            if (canShareFile(res.file)) {
                return navigator.share({
                    files: [res.file],
                    title: 'Formasi CASN — ' + text(res.data.nama_jabatan),
                    text: 'Info formasi CASN lengkap dari cpns2026.pilopa.my.id. ' + OFFICIAL_TEXT
                }).then(function () {
                    onStatus('Gambar berhasil dibagikan.', false, res);
                }).catch(function (err) {
                    if (err && err.name === 'AbortError') { onStatus('', false, res); return; }
                    downloadBlob(res.blob, res.filename);
                    onStatus('Menu share tidak tersedia. Gambar diunduh sebagai gantinya.', false, res);
                });
            }
            shareFallback(res, onStatus);
        });
    }

    btnShare.addEventListener('click', function () {
        if (!lastDetail) return;
        setShareStatus('Membuat gambar...', false);
        shareImage(lastDetail, function (msg, isError) {
            setShareStatus(msg, isError);
        }, showSharePreview).catch(function (err) {
            setShareStatus('Gagal membuat gambar: ' + err.message, true);
        });
    });

    btnDownload.addEventListener('click', function () {
        if (!lastDetail) return;
        setShareStatus('Membuat gambar...', false);
        makeShareFile(lastDetail).then(function (res) {
            showSharePreview(res);
            downloadBlob(res.blob, res.filename);
            setShareStatus('Gambar diunduh: ' + res.filename, false);
        }).catch(function (err) {
            setShareStatus('Gagal membuat gambar: ' + err.message, true);
        });
    });

    function fetchDetail(id) {
        return fetch(baseUrl + '?action=detail&id=' + encodeURIComponent(id), {
            headers: { 'Accept': 'application/json' }
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (body) {
                if (!res.ok) throw new Error(body.error || ('HTTP ' + res.status));
                return body;
            });
        });
    }

    document.addEventListener('click', function (ev) {
        var shareBtn = ev.target.closest('.btn-share-row');
        if (shareBtn) {
            var shareId = shareBtn.getAttribute('data-id');
            if (!shareId) return;
            var originalLabel = shareBtn.textContent;
            shareBtn.disabled = true;
            shareBtn.textContent = 'Menyiapkan...';
            var restore = function () {
                shareBtn.disabled = false;
                shareBtn.textContent = originalLabel;
            };
            fetchDetail(shareId).then(function (payload) {
                return shareImage(payload, function (msg, isError) {
                    if (msg) showToast(msg, isError);
                    restore();
                });
            }).catch(function (err) {
                showToast('Gagal membuat gambar: ' + err.message, true);
                restore();
            });
            return;
        }
        var btn = ev.target.closest('.btn-detail');
        if (btn) {
            var id = btn.getAttribute('data-id');
            if (!id) return;
            showLoading();
            openModal();
            fetchDetail(id).then(renderDetail).catch(function (err) {
                modalSub.textContent = '';
                modalBody.innerHTML = '';
                modalBody.appendChild(make('div', 'detail-error', 'Gagal memuat detail: ' + err.message));
            });
            return;
        }
        if (ev.target.closest('[data-close]')) closeModal();
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });
})();
</script>
</body>
</html>

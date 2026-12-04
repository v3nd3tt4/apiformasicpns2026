<?php
/**
 * Formasi CASN - Viewer (1 file PHP)
 * Menampilkan data dari tabel `formasi` (db_formasicpns) dengan filter.
 *
 * Konfigurasi DB: ubah $db di bawah atau set env DB_HOST/DB_PORT/DB_USER/DB_PASSWORD/DB_NAME.
 */
declare(strict_types=1);
mb_internal_encoding('UTF-8');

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
        .page-header h1 { margin: 0 0 4px; font-size: 28px; color: #111827; }
        .page-header p { margin: 0; color: var(--muted); }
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

        .sync-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
        }
        .sync-item {
            background: #f8fafc;
            border: 1px solid var(--line);
            border-radius: 8px;
            padding: 12px 14px;
        }
        .sync-label {
            font-size: 12px;
            color: var(--muted);
            margin-bottom: 4px;
            font-weight: 600;
        }
        .sync-value {
            font-size: 18px;
            font-weight: 700;
            color: #111827;
        }
        .sync-value.small { font-size: 14px; font-weight: 600; }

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
        }
        @media (max-width: 600px) {
            .filters { grid-template-columns: 1fr; }
            .sync-grid { grid-template-columns: 1fr; }
            .actions-row { flex-direction: column; align-items: stretch; }
            .per-page { width: 100%; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="page-header">
        <h1>Data Formasi CASN</h1>
        <p>Portal pencarian formasi CASN. Gunakan filter di bawah untuk menemukan formasi yang sesuai.</p>
    </div>

    <?php if ($dbError): ?>
        <div class="error">
            <strong>Gagal memuat data.</strong><br>
            <?= h($dbError) ?><br>
            <span class="muted">Pastikan database sudah diimport (<code>python import_formasi.py --file data_formasi.json</code>) dan konfigurasi DB benar.</span>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-title">Informasi Data</div>
        <div class="sync-grid">
            <div class="sync-item">
                <div class="sync-label">Terakhir Diperbarui</div>
                <div class="sync-value small">
                    <?php
                        $lastUpdate = $syncInfo['terakhir_diperbarui'] ?? null;
                        echo $lastUpdate ? h((string)$lastUpdate) : '-';
                    ?>
                </div>
            </div>
            <div class="sync-item">
                <div class="sync-label">Jumlah Formasi Terkini</div>
                <div class="sync-value"><?= number_format((int)($syncInfo['jumlah_formasi'] ?? 0), 0, ',', '.') ?></div>
            </div>
            <div class="sync-item">
                <div class="sync-label">Total Kebutuhan (Orang)</div>
                <div class="sync-value"><?= number_format((int)($syncInfo['total_kebutuhan'] ?? 0), 0, ',', '.') ?></div>
            </div>
        </div>
        <div class="note" style="margin-top:8px;">
            <?php if (!empty($syncInfo['sumber_file'])): ?>
                Sumber: <code><?= h((string)$syncInfo['sumber_file']) ?></code>
            <?php else: ?>
                Data diambil dari tabel <code>formasi</code>. Jalankan <code>python getFormasi.py</code> (atau <code>python getFormasi.py --skip-download --file data_formasi.json</code>) untuk memperbarui metadata sinkronisasi.
            <?php endif; ?>
        </div>
    </div>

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
                    </tr>
                </thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="9" class="empty">Tidak ada data yang cocok dengan filter.</td></tr>
                <?php else: ?>
                    <?php $no = $offset + 1; foreach ($rows as $r): ?>
                        <?php
                            // Tampilkan daerah hasil deteksi (konsisten walau DB lama belum di-reimport)
                            $daerahTampil = derive_daerah((string)($r['lokasi_formasi'] ?? ''));
                            if ($daerahTampil === '') $daerahTampil = 'Pusat';
                        ?>
                        <tr>
                            <td class="num muted"><?= $no++ ?></td>
                            <td>
                                <div><?= h($r['instansi']) ?></div>
                                <div class="muted" style="font-size:12px; margin-top:2px;"><?= h($r['jabatan_kode'] ?? '') ?></div>
                            </td>
                            <td>
                                <div class="jabatan"><?= highlight($r['nama_jabatan'] ?? '', $jabatan !== '' ? [$jabatan] : []) ?></div>
                            </td>
                            <td>
                                <div class="lokasi" style="font-size:13px; color:#1f2937; font-weight:600;"><?= highlight($daerahTampil, $daerah !== '' ? [$daerah] : []) ?></div>
                                <div class="lokasi-full"><?= highlight((string)($r['lokasi_formasi'] ?? ''), $daerah !== '' ? [$daerah] : []) ?></div>
                            </td>
                            <td>
                                <div><span class="badge gray"><?= h($r['jenis_pengadaan'] ?: '-') ?></span></div>
                                <div style="margin-top:4px;"><span class="badge"><?= h($r['jenis_formasi'] ?: '-') ?></span></div>
                                <?php if ((string)$r['is_butuh_str'] === '1'): ?>
                                    <div style="margin-top:4px;"><span class="badge green">Butuh STR</span></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="font-weight:600; font-size:12px; margin-bottom:3px;"><?= highlight((string)($r['group_pendidikan'] ?? '-'), $groupPendidikan !== '' ? [$groupPendidikan] : []) ?></div>
                                <div class="pendidikan"><?= highlight((string)($r['nama_pendidikan'] ?? ''), $pendidikan !== '' ? [$pendidikan] : []) ?></div>
                            </td>
                            <td class="num"><strong><?= number_format((int)($r['jumlah'] ?? 0), 0, ',', '.') ?></strong></td>
                            <td class="num muted" style="white-space:nowrap;">
                                <?= h((string)($r['usia_min'] ?? '-')) ?> - <?= h((string)($r['usia_max'] ?? '-')) ?> th
                            </td>
                            <td style="white-space:nowrap; font-size:12px;">
                                <div><?= h(fmt_rupiah($r['penghasilan_min'])) ?></div>
                                <div class="muted">s/d <?= h(fmt_rupiah($r['penghasilan_max'])) ?></div>
                            </td>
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
})();
</script>
</body>
</html>

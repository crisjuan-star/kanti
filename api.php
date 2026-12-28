<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// api.php dinonaktifkan
http_response_code(503);
echo json_encode(['ok' => false, 'disabled' => true, 'error' => 'api.php dinonaktifkan']);
exit;

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ===========================================================
// DATABASE CONNECTION (MySQL Primary -> SQLite Auto-Fallback)
// ===========================================================
$dbDriver = 'mysql';
$dbName = 'kantinkita_web';
$pdo = null;

// Fast TCP check (150ms) so fallback to SQLite is instant when XAMPP MySQL is stopped
$mysqlUp = false;
$fp = @fsockopen('127.0.0.1', 3306, $errno, $errstr, 0.15);
if ($fp) {
    fclose($fp);
    $mysqlUp = true;
}

if ($mysqlUp) {
    try {
        $dsnNoDb = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
        $tmpPdo = new PDO($dsnNoDb, 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 1,
        ]);
        $tmpPdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$dbName;charset=utf8mb4", 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        $pdo = null;
    }
}

if (!$pdo) {
    // Fallback to SQLite if MySQL/XAMPP is not running
    $dbDriver = 'sqlite';
    $dbName = __DIR__ . DIRECTORY_SEPARATOR . 'kantinkita.sqlite';
    $pdo = new PDO('sqlite:' . $dbName, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

// ===========================================================
// AUTO-CREATE TABLES
// ===========================================================
$longText = $dbDriver === 'mysql' ? 'LONGTEXT' : 'TEXT';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id VARCHAR(64) PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        email VARCHAR(150) NOT NULL,
        password VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL,
        stand_name VARCHAR(150) NULL,
        stand_avatar $longText NULL,
        premium_until VARCHAR(40) NULL,
        is_trial_premium TINYINT DEFAULT 0,
        bca_va VARCHAR(64) NULL,
        bri_va VARCHAR(64) NULL,
        mandiri_va VARCHAR(64) NULL,
        gopay_no VARCHAR(64) NULL,
        ovo_no VARCHAR(64) NULL,
        dana_no VARCHAR(64) NULL,
        qris_nmid VARCHAR(64) NULL,
        qris_image $longText NULL,
        created_at VARCHAR(40) NOT NULL
    )
");

try { $pdo->exec("ALTER TABLE users ADD COLUMN gopay_no VARCHAR(64) NULL"); } catch (Throwable $e) {}
try { $pdo->exec("ALTER TABLE users ADD COLUMN ovo_no VARCHAR(64) NULL"); } catch (Throwable $e) {}
try { $pdo->exec("ALTER TABLE users ADD COLUMN dana_no VARCHAR(64) NULL"); } catch (Throwable $e) {}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS menus (
        id VARCHAR(64) PRIMARY KEY,
        tenant_id VARCHAR(64) NOT NULL,
        name VARCHAR(150) NOT NULL,
        category VARCHAR(50) NOT NULL,
        price INT NOT NULL,
        stock INT NOT NULL DEFAULT 0,
        description TEXT NULL,
        image $longText NULL
    )
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS orders (
        id VARCHAR(64) PRIMARY KEY,
        type VARCHAR(20) NOT NULL,
        buyer_id VARCHAR(64) NOT NULL,
        buyer_name VARCHAR(150) NOT NULL,
        tenant_id VARCHAR(64) NULL,
        stand_name VARCHAR(150) NULL,
        menu_id VARCHAR(64) NULL,
        menu_name VARCHAR(150) NULL,
        title VARCHAR(200) NULL,
        qty INT DEFAULT 1,
        amount INT NOT NULL,
        method_label VARCHAR(100) NOT NULL,
        status VARCHAR(30) DEFAULT 'PENDING_VERIFICATION',
        proof_image $longText NULL,
        created_at VARCHAR(40) NOT NULL
    )
");

// Migrasi otomatis kolom status & proof_image untuk tabel orders yang sudah ada
try { $pdo->exec("ALTER TABLE orders ADD COLUMN status VARCHAR(30) DEFAULT 'PAID'"); } catch (Throwable $e) {}
try { $pdo->exec("ALTER TABLE orders ADD COLUMN proof_image $longText NULL"); } catch (Throwable $e) {}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS chats (
        id VARCHAR(64) PRIMARY KEY,
        from_id VARCHAR(64) NOT NULL,
        to_id VARCHAR(64) NOT NULL,
        is_receipt TINYINT DEFAULT 0,
        receipt_json TEXT NULL,
        text TEXT NOT NULL,
        is_read TINYINT DEFAULT 0,
        created_at VARCHAR(40) NOT NULL
    )
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS system_settings (
        id INT PRIMARY KEY,
        bca_va VARCHAR(64) NOT NULL,
        bri_va VARCHAR(64) NOT NULL,
        mandiri_va VARCHAR(64) NOT NULL,
        gopay_no VARCHAR(64) NULL,
        ovo_no VARCHAR(64) NULL,
        dana_no VARCHAR(64) NULL,
        merchant_name VARCHAR(150) NOT NULL,
        nmid VARCHAR(64) NOT NULL,
        qris_image $longText NULL
    )
");

try { $pdo->exec("ALTER TABLE system_settings ADD COLUMN gopay_no VARCHAR(64) NULL"); } catch (Throwable $e) {}
try { $pdo->exec("ALTER TABLE system_settings ADD COLUMN ovo_no VARCHAR(64) NULL"); } catch (Throwable $e) {}
try { $pdo->exec("ALTER TABLE system_settings ADD COLUMN dana_no VARCHAR(64) NULL"); } catch (Throwable $e) {}

// Ensure default system_settings row exists
$stmt = $pdo->query("SELECT COUNT(*) AS cnt FROM system_settings WHERE id = 1");
if ((int)$stmt->fetch()['cnt'] === 0) {
    $ins = $pdo->prepare("
        INSERT INTO system_settings (id, bca_va, bri_va, mandiri_va, gopay_no, ovo_no, dana_no, merchant_name, nmid, qris_image)
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([
        '5270192837',
        '034101001928374',
        '1270001928374',
        '081215701001',
        '081215701001',
        '081215701001',
        'KANTINKITA UNIV TRILOGI',
        'ID1026001574321',
        '',
    ]);
}

// ===========================================================
// ROUTER
// ===========================================================
$action = $_GET['action'] ?? 'status';
$input = json_decode(file_get_contents('php://input'), true);

function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'status') {
    jsonOut([
        'ok' => true,
        'driver' => $dbDriver,
        'database' => $dbDriver === 'mysql' ? $dbName : basename($dbName),
    ]);
}

if ($action === 'load') {
    // Users
    $users = [];
    foreach ($pdo->query("SELECT * FROM users ORDER BY created_at ASC") as $r) {
        $u = [
            'id' => $r['id'],
            'name' => $r['name'],
            'email' => $r['email'],
            'password' => $r['password'],
            'role' => $r['role'],
            'createdAt' => $r['created_at'],
        ];
        if ($r['role'] === 'pengunjung') {
            $u['premiumUntil'] = $r['premium_until'];
            $u['isTrialPremium'] = (bool)$r['is_trial_premium'];
        } else {
            $u['standName'] = $r['stand_name'];
            $u['standAvatar'] = $r['stand_avatar'];
            $u['payment'] = [
                'bcaRek' => $r['bca_va'] ?? '',
                'briRek' => $r['bri_va'] ?? '',
                'mandiriRek' => $r['mandiri_va'] ?? '',
                'gopayNo' => $r['gopay_no'] ?? '',
                'ovoNo' => $r['ovo_no'] ?? '',
                'danaNo' => $r['dana_no'] ?? '',
                'nmid' => $r['qris_nmid'] ?? '',
                'qrisImage' => $r['qris_image'] ?? '',
            ];
        }
        $users[] = $u;
    }

    // Menus
    $menus = [];
    foreach ($pdo->query("SELECT * FROM menus") as $r) {
        $menus[] = [
            'id' => $r['id'],
            'tenantId' => $r['tenant_id'],
            'name' => $r['name'],
            'category' => $r['category'],
            'price' => (int)$r['price'],
            'stock' => (int)$r['stock'],
            'description' => $r['description'] ?? '',
            'image' => $r['image'] ?? '',
        ];
    }

    // Orders
    $orders = [];
    foreach ($pdo->query("SELECT * FROM orders ORDER BY created_at ASC") as $r) {
        $orders[] = [
            'id' => $r['id'],
            'type' => $r['type'],
            'buyerId' => $r['buyer_id'],
            'buyerName' => $r['buyer_name'],
            'tenantId' => $r['tenant_id'],
            'standName' => $r['stand_name'],
            'menuId' => $r['menu_id'],
            'menuName' => $r['menu_name'],
            'title' => $r['title'],
            'qty' => (int)$r['qty'],
            'amount' => (int)$r['amount'],
            'methodLabel' => $r['method_label'],
            'status' => $r['status'] ?? 'PAID',
            'proofImage' => $r['proof_image'] ?? '',
            'createdAt' => $r['created_at'],
        ];
    }

    // Chats
    $chats = [];
    foreach ($pdo->query("SELECT * FROM chats ORDER BY created_at ASC") as $r) {
        $c = [
            'id' => $r['id'],
            'fromId' => $r['from_id'],
            'toId' => $r['to_id'],
            'isReceipt' => (bool)$r['is_receipt'],
            'text' => $r['text'],
            'read' => (bool)$r['is_read'],
            'createdAt' => $r['created_at'],
        ];
        if (!empty($r['receipt_json'])) {
            $c['receipt'] = json_decode($r['receipt_json'], true);
        }
        $chats[] = $c;
    }

    // System Settings
    $s = $pdo->query("SELECT * FROM system_settings WHERE id = 1")->fetch();
    $sysPay = [
        'bcaRek' => $s['bca_va'],
        'briRek' => $s['bri_va'],
        'mandiriRek' => $s['mandiri_va'],
        'gopayNo' => $s['gopay_no'] ?: '081215701001',
        'ovoNo' => $s['ovo_no'] ?: '081215701001',
        'danaNo' => $s['dana_no'] ?: '081215701001',
        'merchantName' => $s['merchant_name'],
        'nmid' => $s['nmid'],
        'qrisImage' => $s['qris_image'] ?? '',
    ];

    jsonOut([
        'ok' => true,
        'driver' => $dbDriver,
        'database' => $dbDriver === 'mysql' ? $dbName : basename($dbName),
        'users' => $users,
        'menus' => $menus,
        'orders' => $orders,
        'chats' => $chats,
        'sysPay' => $sysPay,
    ]);
}

if ($action === 'save_users' && is_array($input)) {
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM users");
        $ins = $pdo->prepare("
            INSERT INTO users (id, name, email, password, role, stand_name, stand_avatar, premium_until, is_trial_premium, bca_va, bri_va, mandiri_va, gopay_no, ovo_no, dana_no, qris_nmid, qris_image, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($input as $u) {
            $pay = $u['payment'] ?? [];
            $ins->execute([
                $u['id'],
                $u['name'] ?? '',
                $u['email'] ?? '',
                $u['password'] ?? '',
                $u['role'] ?? 'pengunjung',
                $u['standName'] ?? null,
                $u['standAvatar'] ?? null,
                $u['premiumUntil'] ?? null,
                !empty($u['isTrialPremium']) ? 1 : 0,
                $pay['bcaRek'] ?? $pay['bcaVa'] ?? null,
                $pay['briRek'] ?? $pay['briVa'] ?? null,
                $pay['mandiriRek'] ?? $pay['mandiriVa'] ?? null,
                $pay['gopayNo'] ?? null,
                $pay['ovoNo'] ?? null,
                $pay['danaNo'] ?? null,
                $pay['nmid'] ?? null,
                $pay['qrisImage'] ?? null,
                $u['createdAt'] ?? date('c'),
            ]);
        }
        $pdo->commit();
        jsonOut(['ok' => true]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonOut(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'save_menus' && is_array($input)) {
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM menus");
        $ins = $pdo->prepare("
            INSERT INTO menus (id, tenant_id, name, category, price, stock, description, image)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($input as $m) {
            $ins->execute([
                $m['id'],
                $m['tenantId'] ?? '',
                $m['name'] ?? '',
                $m['category'] ?? 'Makanan',
                (int)($m['price'] ?? 0),
                (int)($m['stock'] ?? 0),
                $m['description'] ?? '',
                $m['image'] ?? '',
            ]);
        }
        $pdo->commit();
        jsonOut(['ok' => true]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonOut(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'save_orders' && is_array($input)) {
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM orders");
        $ins = $pdo->prepare("
            INSERT INTO orders (id, type, buyer_id, buyer_name, tenant_id, stand_name, menu_id, menu_name, title, qty, amount, method_label, status, proof_image, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($input as $o) {
            $ins->execute([
                $o['id'],
                $o['type'] ?? 'order',
                $o['buyerId'] ?? '',
                $o['buyerName'] ?? '',
                $o['tenantId'] ?? null,
                $o['standName'] ?? null,
                $o['menuId'] ?? null,
                $o['menuName'] ?? null,
                $o['title'] ?? null,
                (int)($o['qty'] ?? 1),
                (int)($o['amount'] ?? 0),
                $o['methodLabel'] ?? '',
                $o['status'] ?? 'PENDING_VERIFICATION',
                $o['proofImage'] ?? '',
                $o['createdAt'] ?? date('c'),
            ]);
        }
        $pdo->commit();
        jsonOut(['ok' => true]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonOut(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'save_chats' && is_array($input)) {
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM chats");
        $ins = $pdo->prepare("
            INSERT INTO chats (id, from_id, to_id, is_receipt, receipt_json, text, is_read, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($input as $c) {
            $ins->execute([
                $c['id'],
                $c['fromId'] ?? '',
                $c['toId'] ?? '',
                !empty($c['isReceipt']) ? 1 : 0,
                isset($c['receipt']) ? json_encode($c['receipt'], JSON_UNESCAPED_UNICODE) : null,
                $c['text'] ?? '',
                !empty($c['read']) ? 1 : 0,
                $c['createdAt'] ?? date('c'),
            ]);
        }
        $pdo->commit();
        jsonOut(['ok' => true]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        jsonOut(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

if ($action === 'save_sys_pay' && is_array($input)) {
    try {
        $upd = $pdo->prepare("
            UPDATE system_settings
            SET bca_va = ?, bri_va = ?, mandiri_va = ?, gopay_no = ?, ovo_no = ?, dana_no = ?, merchant_name = ?, nmid = ?, qris_image = ?
            WHERE id = 1
        ");
        $upd->execute([
            $input['bcaRek'] ?? $input['bcaVa'] ?? '',
            $input['briRek'] ?? $input['briVa'] ?? '',
            $input['mandiriRek'] ?? $input['mandiriVa'] ?? '',
            $input['gopayNo'] ?? '',
            $input['ovoNo'] ?? '',
            $input['danaNo'] ?? '',
            $input['merchantName'] ?? 'KANTINKITA UNIV TRILOGI',
            $input['nmid'] ?? '',
            $input['qrisImage'] ?? '',
        ]);
        jsonOut(['ok' => true]);
    } catch (Throwable $e) {
        jsonOut(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

jsonOut(['ok' => false, 'error' => 'Invalid action'], 400);

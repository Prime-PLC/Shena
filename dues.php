<?php
// Upload beside Shena's index.php. Sign in as an administrator on the same host.
define('ROOT_PATH', __DIR__);
define('APP_PATH', ROOT_PATH . '/app');
ini_set('display_errors', '0');
require ROOT_PATH . '/config/config.php';
date_default_timezone_set('Africa/Nairobi');
ini_set('session.cookie_httponly', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_secure', defined('LOCAL_OVERRIDE_APPLIED') ? '0' : '1');
ini_set('session.cookie_samesite', 'Strict');
session_start();
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (empty($_SESSION['user_id'])) {
    http_response_code(403);
    exit('Sign in to Shena as an administrator on this same domain, then open dues.php again.');
}
$userId = (int) $_SESSION['user_id'];
session_write_close();
spl_autoload_register(function ($class) {
    foreach (['core', 'services', 'models'] as $folder) {
        $file = APP_PATH . '/' . $folder . '/' . $class . '.php';
        if (is_file($file)) { require_once $file; return; }
    }
});
$connection = null;
try {
    $db = Database::getInstance();
    $connection = $db->getConnection();
    $connection->exec('START TRANSACTION READ ONLY');
    $user = $db->fetch('SELECT role, status FROM users WHERE id = :id', ['id' => $userId]);
    if (!$user || !in_array($user['role'], ['admin', 'super_admin'], true) || $user['status'] !== 'active') {
        $connection->rollBack();
        http_response_code(403);
        exit('Access restricted to active administrators.');
    }
    $service = new PaymentStatusService();
    $asOf = new DateTime('today');
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Month', 'Member number', 'Name', 'Phone', 'Monthly account amount (KES)', 'Paid toward current month (KES)', 'Current month outstanding (KES)']);
    // The live billing service is authoritative; stored members.monthly_contribution is not an eligibility gate.
    $members = $db->fetchAll("SELECT m.*, u.first_name, u.last_name, u.phone FROM members m JOIN users u ON u.id = m.user_id WHERE m.status = 'active' ORDER BY u.first_name, u.last_name, m.member_number");
    foreach ($members as $member) {
        try {
            $payments = $db->fetchAll('SELECT * FROM payments WHERE member_id = :id ORDER BY COALESCE(payment_date, created_at) DESC', ['id' => (int) $member['id']]);
            $snapshot = $service->buildMonthlyPaymentSnapshot($member, $payments, $asOf);
            $due = (float) $snapshot['current_balance_due'];
            if ((float)$snapshot['monthly_contribution'] <= 0 || $due <= 0.005) { continue; }
            $safe = static function ($value) {
                $value = (string) $value;
                return preg_match('/^[\\s]*[=+@-]/u', $value) ? "'" . $value : $value;
            };
            fputcsv($out, [$asOf->format('Y-m'), $safe($member['member_number']), $safe(trim($member['first_name'] . ' ' . $member['last_name'])), $safe($member['phone']), number_format((float) $snapshot['monthly_contribution'], 2, '.', ''), number_format((float) $snapshot['paid_amount'], 2, '.', ''), number_format($due, 2, '.', '')]);
        } catch (Throwable $e) {
            error_log('Shena dues export skipped member #' . (int)($member['id'] ?? 0) . ': ' . $e->getMessage());
            continue;
        }
    }
    $connection->rollBack();
    rewind($out);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="dues-' . $asOf->format('Y-m') . '.csv"');
    fpassthru($out);
    fclose($out);
} catch (Throwable $e) {
    if ($connection && $connection->inTransaction()) { $connection->rollBack(); }
    error_log('Shena dues export failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Export failed. Check the PHP error log and ensure this file is beside Shena index.php.');
}

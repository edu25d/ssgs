<?php
/**
 * api/auth/beta_review.php
 * 내부(internal) 관리자 전용 베타 테스터 신청 승인/반려 API
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/response.php';

$adminId = requireTeacherAuth();
if (($_SESSION['user_role'] ?? '') !== 'internal') {
    jsonError('내부 관리자(internal) 권한이 필요합니다.', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('POST 요청만 허용됩니다.', 405);
}

$input  = getJsonInput();
$appId  = (int)($input['application_id'] ?? 0);
$action = trim((string)($input['action'] ?? ''));

if (!$appId || !in_array($action, ['approve', 'reject'], true)) {
    jsonError('유효하지 않은 요청입니다.', 400);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM beta_applications WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $appId]);
    $app = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$app) {
        $pdo->rollBack();
        jsonError('신청 내역을 찾을 수 없습니다.', 404);
    }

    $newStatus = ($action === 'approve') ? 'approved' : 'rejected';
    $upApp = $pdo->prepare("
        UPDATE beta_applications
        SET status = :status, reviewed_by = :by, reviewed_at = NOW()
        WHERE id = :id
    ");
    $upApp->execute([
        'status' => $newStatus,
        'by'     => $adminId,
        'id'     => $appId
    ]);

    if ($action === 'approve') {
        $email = strtolower(trim((string)$app['email']));
        $name  = trim((string)$app['name']);

        $uStmt = $pdo->prepare("SELECT id, role FROM users WHERE LOWER(email) = :email LIMIT 1");
        $uStmt->execute(['email' => $email]);
        $existingUser = $uStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingUser) {
            $pdo->prepare("UPDATE users SET role = 'internal' WHERE id = :id")
                ->execute(['id' => (int)$existingUser['id']]);
        } else {
            $cleanUsername = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', explode('@', $email)[0])) ?: 'teacher';
            $rankStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = :u");
            $rankStmt->execute(['u' => $cleanUsername]);
            $kioskRank = (int)$rankStmt->fetchColumn();

            $insUser = $pdo->prepare("
                INSERT INTO users (username, name, email, kiosk_rank, role, google_folder_name, created_at)
                VALUES (:u, :name, :email, :rank, 'internal', '쌤글라스', NOW())
            ");
            $insUser->execute([
                'u'     => $cleanUsername,
                'name'  => $name,
                'email' => $email,
                'rank'  => $kioskRank
            ]);
        }
    }

    $pdo->commit();
    jsonSuccess(['status' => $newStatus], $action === 'approve' ? '승인 완료되었습니다. 해당 이메일로 즉시 로그인 가능합니다.' : '반려 처리되었습니다.');
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    jsonError('처리 중 오류가 발생했습니다: ' . safeExceptionMessage($e), 500);
}

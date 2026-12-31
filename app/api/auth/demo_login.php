<?php
/**
 * api/auth/demo_login.php
 * 체험용 데모(demo) 계정 원클릭 로그인 엔드포인트
 * - 지정된 데모 콘텐츠 관리 계정(DEMO_ACCOUNT_EMAIL)의 데이터를 읽기 전용(demo) 세션으로 열람
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';

requirePostAndCsrf(false);

try {
    // 기존 세션 정리 (키오스크/학생 등 타 세션 충돌 방지)
    unset($_SESSION['kiosk_class_id'], $_SESSION['student_id']);

    $demoEmail = strtolower(trim((string)env('DEMO_ACCOUNT_EMAIL', 'edu25d@gmail.com')));

    $stmt = $pdo->prepare("SELECT id, name, username, role FROM users WHERE LOWER(email) = :email LIMIT 1");
    $stmt->execute(['email' => $demoEmail]);
    $demoUser = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$demoUser) {
        $cleanUsername = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', explode('@', $demoEmail)[0])) ?: 'demo';
        $insStmt = $pdo->prepare("
            INSERT INTO users (username, name, email, kiosk_rank, role, google_folder_name, created_at)
            VALUES (:u, '체험용 교사', :email, 0, 'internal', '쌤글라스', NOW())
        ");
        $insStmt->execute([
            'u'     => $cleanUsername,
            'email' => $demoEmail
        ]);
        $demoId = (int)$pdo->lastInsertId();
        $demoUser = [
            'id'       => $demoId,
            'name'     => '체험용 교사',
            'username' => $cleanUsername,
            'role'     => 'internal'
        ];
    }

    session_regenerate_id(true);
    $_SESSION['user_id']       = (int)$demoUser['id'];
    $_SESSION['teacher_name']  = '체험용 교사';
    $_SESSION['username']      = $demoUser['username'] ?? 'demo';
    $_SESSION['user_role']     = 'demo'; // 방문자 세션은 항상 읽기 전용(demo)
    $_SESSION['last_activity'] = time();

    header("Location: /views/dashboard/main.php?demo=1");
    exit;
} catch (Exception $e) {
    echo "<script>alert('체험용 데모 로그인 중 오류가 발생했습니다: " . addslashes(safeExceptionMessage($e)) . "'); window.location.href='/views/auth/login.php';</script>";
    exit;
}

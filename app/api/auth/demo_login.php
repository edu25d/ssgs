<?php
/**
 * api/auth/demo_login.php
 * 체험용 데모(demo) 계정 원클릭 로그인 엔드포인트
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';

try {
    // 기존 세션 정리 (키오스크/학생 등 타 세션 충돌 방지)
    unset($_SESSION['kiosk_class_id'], $_SESSION['student_id']);

    $stmt = $pdo->prepare("SELECT id, name, username, role FROM users WHERE role = 'demo' LIMIT 1");
    $stmt->execute();
    $demoUser = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$demoUser) {
        $insStmt = $pdo->prepare("
            INSERT INTO users (username, name, email, kiosk_rank, role, google_folder_name, created_at)
            VALUES ('demo', '체험용 교사', 'demo@ssamglass.local', 0, 'demo', '쌤글라스_데모', NOW())
        ");
        $insStmt->execute();
        $demoId = (int)$pdo->lastInsertId();
        $demoUser = [
            'id'       => $demoId,
            'name'     => '체험용 교사',
            'username' => 'demo',
            'role'     => 'demo'
        ];
    }

    $_SESSION['user_id']       = (int)$demoUser['id'];
    $_SESSION['teacher_name']  = $demoUser['name'] ?? '체험용 교사';
    $_SESSION['username']      = $demoUser['username'] ?? 'demo';
    $_SESSION['user_role']     = 'demo';
    $_SESSION['last_activity'] = time();

    header("Location: /views/dashboard/main.php?demo=1");
    exit;
} catch (Exception $e) {
    echo "<script>alert('체험용 데모 로그인 중 오류가 발생했습니다: " . addslashes($e->getMessage()) . "'); window.location.href='/views/auth/login.php';</script>";
    exit;
}

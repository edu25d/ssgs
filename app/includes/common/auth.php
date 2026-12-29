<?php
/**
 * includes/common/auth.php
 * 세션 검증 가드 함수 모음
 */

require_once __DIR__ . '/response.php';

function isApiRequest(): bool {
    return (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
        || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false)
        || (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false);
}

/**
 * 교사 세션 검증 가드
 */
function requireTeacherAuth(): int {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['user_id'])) {
        if (isApiRequest()) {
            jsonError('로그인이 필요합니다.', 401, ['redirect' => '/index.php']);
        }
        header("Location: /index.php");
        exit;
    }
    return (int)$_SESSION['user_id'];
}

/**
 * 현재 세션이 체험용 데모(demo) 계정인지 확인
 */
function isDemoUser(): bool {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    return ($_SESSION['user_role'] ?? '') === 'demo';
}

/**
 * 데모 계정의 쓰기/AI 호출 차단 가드
 */
function requireNonDemo(string $actionLabel = '수정 및 AI 실행'): void {
    if (isDemoUser()) {
        $msg = "데모 버전에서는 {$actionLabel} 기능이 작동하지 않습니다.";
        if (isApiRequest()) {
            jsonError($msg, 403, ['demo_readonly' => true]);
        }
        echo "<script>alert(" . json_encode($msg, JSON_UNESCAPED_UNICODE) . "); if (window.history.length > 1) { history.back(); } else { window.location.href = '/views/dashboard/main.php'; }</script>";
        exit;
    }
}

/**
 * 학생 세션 검증 가드
 */
function requireStudentAuth(int $classId = 0): int {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['student_id'])) {
        $returnUrl = urlencode($_SERVER['REQUEST_URI'] ?? '/');
        $redirectUrl = "/views/student/login.php?redirect_to={$returnUrl}";
        if ($classId > 0) {
            $redirectUrl .= "&class_id={$classId}";
        }
        if (isApiRequest()) {
            jsonError('학생 로그인이 필요합니다.', 401, ['redirect' => $redirectUrl]);
        }
        header("Location: {$redirectUrl}");
        exit;
    }
    return (int)$_SESSION['student_id'];
}

/**
 * 키오스크(학급 단말) 세션 검증 가드
 */
function requireKioskAuth(): int {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['kiosk_class_id'])) {
        if (isApiRequest()) {
            jsonError('학급 키오스크 로그인이 필요합니다.', 401, ['redirect' => '/index.php']);
        }
        header("Location: /index.php");
        exit;
    }
    return (int)$_SESSION['kiosk_class_id'];
}

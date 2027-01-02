<?php
/**
 * views/grading/review.php
 * 문항별/학생별 실시간 채점 결과 점검 및 첨삭/부분점수 부여 뷰
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/utils.php';

$userId   = requireTeacherAuth();
$assignId = (int)($_GET['assign_id'] ?? 0);
if (!$assignId) {
    die("잘못된 접근입니다. 과제 ID가 필요합니다.");
}

// 과제 및 템플릿 정보 조회 (show_answer 안전 조회)
$showAnswer = 0;
require_once APP_ROOT . '/includes/common/privacy_helper.php';
require_once APP_ROOT . '/includes/google/google_drive_helper.php';

try {
    $stmt = $pdo->prepare("
        SELECT t.title AS template_name, t.roi_data, t.pages_data, t.image_path, c.id AS class_id, c.class_name, c.sheet_id, c.class_salt, COALESCE(a.show_answer, 0) AS show_answer 
        FROM assignments a 
        JOIN templates t ON a.template_id = t.id 
        LEFT JOIN classes c ON a.class_id = c.id
        WHERE a.id = :id AND (t.user_id = :t_uid OR c.user_id = :c_uid)
    ");
    $stmt->execute(['id' => $assignId, 't_uid' => $userId, 'c_uid' => $userId]);
    $info = $stmt->fetch(PDO::FETCH_ASSOC);
    $showAnswer = (int)($info['show_answer'] ?? 0);
} catch (Exception $e) {
    $stmt = $pdo->prepare("
        SELECT t.title AS template_name, t.roi_data, t.pages_data, t.image_path, c.id AS class_id, c.class_name, c.sheet_id, c.class_salt 
        FROM assignments a 
        JOIN templates t ON a.template_id = t.id 
        LEFT JOIN classes c ON a.class_id = c.id
        WHERE a.id = :id AND (t.user_id = :t_uid OR c.user_id = :c_uid)
    ");
    $stmt->execute(['id' => $assignId, 't_uid' => $userId, 'c_uid' => $userId]);
    $info = $stmt->fetch(PDO::FETCH_ASSOC);
}
if (!$info) {
    die("과제를 찾을 수 없거나 열람 권한이 없습니다.");
}
$templateName      = $info['template_name'] ?? '평가 점검';
$className         = $info['class_name'] ?? '';
$examName          = $templateName . ($className ? ' - ' . $className : '');
$templateImagePath = $info['image_path'] ?? '';
$templatePagesData = [];
if (!empty($info['pages_data'])) {
    $templatePagesData = json_decode($info['pages_data'], true) ?: [];
}
if (empty($templatePagesData) && !empty($templateImagePath)) {
    $templatePagesData = [[
        'page_uid'   => 'p_1_default',
        'page_num'   => 1,
        'title'      => '1쪽',
        'image_path' => $templateImagePath,
        'width'      => 1200,
        'height'     => 1700
    ]];
}
$templateRois = [];
if (!empty($info['roi_data'])) {
    $templateRois = json_decode($info['roi_data'], true) ?: [];
}

$classId   = (int)($info['class_id'] ?? 0);
$classSalt = !empty($info['class_salt']) ? $info['class_salt'] : ($classId > 0 ? getOrCreateClassSalt($pdo, $classId) : '');
$sheetId   = $info['sheet_id'] ?? null;

// Phase 3: 교사 구글 시트에서 학생 실명 명단 실시간 조회 (Client-Side Join 준비, 서버 DB 미보관)
$studentNameLookup = []; // hash => realName
if (!empty($sheetId)) {
    $token = getValidAccessToken($pdo, $_SESSION['user_id']);
    if ($token) {
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/' . urlencode($sheetId) . '/values/A5:B55';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token],
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => true
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200) {
            $sheetData = json_decode($response, true);
            $values = $sheetData['values'] ?? [];
            foreach ($values as $row) {
                $sName = trim($row[0] ?? '');
                if (empty($sName)) continue;
                $sHash = makeStudentHash($classSalt, $sName);
                $studentNameLookup[$sHash] = $sName;
            }
            if (!empty($studentNameLookup)) {
                $_SESSION['sheet_student_names'][$classId] = $studentNameLookup;
            }
        }
    }
}
if (empty($studentNameLookup) && !empty($_SESSION['sheet_student_names'][$classId])) {
    $studentNameLookup = $_SESSION['sheet_student_names'][$classId];
}

// exam_results 쿼리 (학생 실명 대신 가명 student_hash 조회)
$stmtResult = $pdo->prepare("
    SELECT e.id, e.assignment_id, e.student_id, s.student_hash, e.total_score, e.is_reviewed, e.raw_results, e.submitted_at 
    FROM exam_results e
    LEFT JOIN students s ON e.student_id = s.id
    WHERE e.assignment_id = :assign_id 
    ORDER BY e.id ASC
");
$stmtResult->execute(['assign_id' => $assignId]);
$initialRows = $stmtResult->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">
    <title><?= e($templateName) ?><?= $className ? ' (' . e($className) . ')' : '' ?> - 채점 검수</title>
    <script src="/public/js/csrf.js"></script>
    <link rel="stylesheet" href="/public/assets/css/dashboard.css">
    <link rel="stylesheet" href="/public/assets/css/theme-c.css">
    <link rel="stylesheet" href="/public/assets/css/reverse_print.css?v=<?= @filemtime(__DIR__ . '/../../public/assets/css/reverse_print.css') ?: '20261229' ?>">
    <style>
        body { 
            font-family: -apple-system, BlinkMacSystemFont, "Pretendard", "Segoe UI", Roboto, sans-serif; 
            background: var(--bg); 
            color: var(--gray-900);
            font-size: 15px;
            padding: 12px 20px; 
            margin: 0; 
            padding-bottom: 40px; 
        }

        /* 1줄 통합 슬림 헤더 */
        .navbar-compact {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #ffffff;
            height: 52px;
            padding: 0 16px;
            border-radius: 10px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
            border: 1px solid var(--border);
            margin-bottom: 8px;
            gap: 12px;
        }
        .nav-left {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            flex-shrink: 1;
        }
        .btn-icon-back {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            background: var(--gray-100);
            border: 1px solid var(--border-strong);
            color: var(--text);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
            flex-shrink: 0;
        }
        .btn-icon-back:hover {
            background: var(--border);
            color: var(--gray-900);
        }
        .badge-class {
            background: var(--gray-100);
            color: var(--text);
            border: 1px solid var(--border-strong);
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 0.8rem;
            font-weight: 800;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .exam-title-wrap {
            display: flex;
            align-items: center;
            gap: 6px;
            min-width: 0;
            overflow: hidden;
        }
        .exam-title {
            font-size: 1.05rem;
            font-weight: 800;
            color: var(--gray-900);
            margin: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .screen-context {
            font-size: 0.86rem;
            color: var(--text-muted);
            font-weight: 600;
            white-space: nowrap;
            flex-shrink: 0;
        }

        .nav-center {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .segmented-control {
            display: flex;
            gap: 2px;
            background: var(--gray-100);
            padding: 3px;
            border-radius: 8px;
            border: 1px solid var(--border);
        }
        .seg-btn {
            padding: 5px 12px;
            border: none;
            border-radius: 6px;
            font-weight: 700;
            font-size: 0.84rem;
            cursor: pointer;
            background: transparent;
            color: var(--text-muted);
            transition: all 0.15s ease;
        }
        .seg-btn.active {
            background: white;
            color: var(--gray-900);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
        }
        .chip-filter {
            padding: 5px 11px;
            border-radius: 7px;
            border: 1.5px solid var(--border-strong);
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            background: white;
            color: var(--text);
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.15s ease;
        }
        .chip-filter:hover { background: var(--bg); }
        .chip-filter.active {
            background: var(--primary-light);
            color: var(--primary);
            border-color: var(--primary-border);
        }
        .chip-filter.warn-chip {
            border-color: #fcd34d;
            background: #fffbeb;
            color: #b45309;
        }
        .chip-filter.warn-chip:hover { background: #fef3c7; }
        .chip-filter.warn-chip.active {
            background: #f59e0b;
            color: #ffffff;
            border-color: #d97706;
        }

        .nav-right {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
        }
        .badge-pending-pulse {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #b45309;
            padding: 4px 10px;
            border-radius: 16px;
            font-size: 0.8rem;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: 0.15s;
            animation: pendingPulse 2s infinite ease-in-out;
        }
        @keyframes pendingPulse {
            0%, 100% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0.4); }
            50% { box-shadow: 0 0 0 5px rgba(245, 158, 11, 0); }
        }
        .badge-pending-pulse:hover {
            background: #fef3c7;
        }

        /* 정답 공개 스위치 */
        .toggle-switch-label {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--text);
            user-select: none;
            padding: 4px 8px;
            border-radius: 6px;
            background: var(--bg);
            border: 1px solid var(--border);
        }
        .toggle-switch-label input { display: none; }
        .toggle-track {
            width: 28px;
            height: 16px;
            background: var(--border-strong);
            border-radius: 10px;
            position: relative;
            transition: background 0.2s;
        }
        .toggle-track::after {
            content: '';
            position: absolute;
            top: 2px;
            left: 2px;
            width: 12px;
            height: 12px;
            background: white;
            border-radius: 50%;
            transition: transform 0.2s;
        }
        .toggle-switch-label input:checked + .toggle-track {
            background: var(--primary);
        }
        .toggle-switch-label input:checked + .toggle-track::after {
            transform: translateX(12px);
        }

        .btn-nav-action {
            padding: 5px 11px;
            background: #ffffff;
            color: var(--text);
            border: 1.5px solid var(--border-strong);
            border-radius: 7px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.15s ease;
        }
        .btn-nav-action:hover { background: var(--gray-100); color: var(--gray-900); }

        .sync-status-indicator {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.8rem;
            font-weight: 700;
            color: #059669;
        }
        .sync-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #10b981;
            display: inline-block;
            box-shadow: 0 0 0 2px rgba(16,185,129,0.25);
        }

        /* 더보기 드롭다운 */
        .dropdown-wrap {
            position: relative;
        }
        .btn-icon-more {
            width: 32px;
            height: 32px;
            border-radius: 7px;
            border: 1.5px solid var(--border-strong);
            background: #ffffff;
            color: var(--text);
            font-size: 1.1rem;
            font-weight: bold;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
        }
        .btn-icon-more:hover { background: var(--gray-100); }
        .dropdown-menu {
            display: none;
            position: absolute;
            top: calc(100% + 6px);
            right: 0;
            background: white;
            min-width: 210px;
            border-radius: 8px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.12);
            border: 1px solid var(--border);
            z-index: 1000;
            padding: 6px 0;
        }
        .dropdown-menu.show { display: block; }
        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 8px 14px;
            background: transparent;
            border: none;
            font-size: 0.84rem;
            font-weight: 600;
            color: var(--text);
            text-align: left;
            cursor: pointer;
            text-decoration: none;
            transition: background 0.12s;
            box-sizing: border-box;
        }
        .dropdown-item:hover { background: var(--bg); color: var(--gray-900); }
        .dropdown-divider {
            height: 1px;
            background: var(--border);
            margin: 4px 0;
        }

        /* 💡 상단 고정 헤더 패널 (옵션 C: 필터 + 문항 번호 통합 고정 바) */
        .sticky-header-panel {
            position: sticky;
            top: 0;
            z-index: 500;
            background: var(--bg);
            padding: 6px 0;
            border-bottom: 1.5px solid var(--border);
            margin-bottom: 10px;
        }
        .sticky-controls-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }

        /* 탭 네비게이션 래퍼 */
        .sub-tabs-wrapper {
            display: flex;
            align-items: center;
            gap: 6px;
            position: relative;
            flex: 1 1 420px;
            min-width: 0;
        }
        .tab-scroll-btn {
            width: 28px;
            height: 36px;
            border: 1px solid var(--border-strong);
            background: #ffffff;
            border-radius: 6px;
            color: var(--text-muted);
            font-weight: bold;
            font-size: 1.1rem;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            transition: 0.15s;
            user-select: none;
        }
        .tab-scroll-btn:hover { background: var(--border); color: var(--gray-900); }

        .sub-tabs { 
            display: flex; 
            gap: 6px; 
            overflow-x: auto; 
            padding: 3px 2px; 
            scroll-behavior: smooth;
            flex-grow: 1;
            scrollbar-width: thin; 
            scrollbar-color: var(--border-strong) transparent; 
        }
        .sub-tabs::-webkit-scrollbar { height: 4px; }
        .sub-tabs::-webkit-scrollbar-track { background: transparent; }
        .sub-tabs::-webkit-scrollbar-thumb { background: var(--border-strong); border-radius: 4px; }
        .sub-tabs::-webkit-scrollbar-thumb:hover { background: var(--text-muted); }

        /* 컴팩트 문항 알약 (폭 42px) */
        .sub-tab-pill { 
            flex: 0 0 42px;
            width: 42px;
            height: 36px;
            padding: 2px 0;
            background: white; 
            border: 1.5px solid var(--border-strong); 
            border-radius: 7px; 
            cursor: pointer; 
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            transition: all 0.15s ease;
            user-select: none;
            box-sizing: border-box;
        }
        .sub-tab-pill:hover { border-color: var(--text-muted); background: var(--bg); }
        .sub-tab-pill.active { 
            background: var(--primary); 
            border-color: var(--primary); 
            box-shadow: 0 2px 6px rgba(28, 96, 242, 0.25);
        }
        .sub-tab-pill.student-pill {
            flex: 0 0 auto;
            width: auto;
            padding: 6px 12px;
            font-size: 0.86rem;
        }
        .sub-tab-pill .pill-num {
            font-size: 0.82rem;
            font-weight: 800;
            color: var(--text);
            line-height: 1.1;
        }
        .sub-tab-pill.active .pill-num {
            color: #ffffff;
        }

        /* 유형 표시 미니 닷 */
        .type-dot {
            width: 5px;
            height: 5px;
            border-radius: 50%;
            margin-top: 2px;
        }
        .type-dot.objective { background: #94a3b8; }
        .type-dot.short_answer { background: #0284c7; }
        .type-dot.subjective { background: #7c3aed; }
        .type-dot.matching_line { background: #059669; }
        .type-dot-multi {
            display: flex;
            gap: 2px;
            margin-top: 2px;
        }
        .type-dot-multi span {
            width: 4px;
            height: 4px;
            border-radius: 50%;
            background: #d97706;
        }
        .sub-tab-pill.active .type-dot.objective { background: var(--border-strong); }
        .sub-tab-pill.active .type-dot.short_answer { background: #38bdf8; }
        .sub-tab-pill.active .type-dot.subjective { background: #c084fc; }
        .sub-tab-pill.active .type-dot.matching_line { background: #34d399; }
        .sub-tab-pill.active .type-dot-multi span { background: #fbbf24; }

        /* 💡 최상단 기준 모범답안 & 배점 벤치마크 바 */
        .benchmark-bar {
            background: #ffffff;
            border: 1px solid var(--border-strong);
            border-left: 4px solid var(--primary);
            border-radius: 7px;
            padding: 6px 14px;
            margin-bottom: 2px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.03);
            flex-wrap: wrap;
        }
        .benchmark-info-left {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .benchmark-title {
            font-size: 0.92rem;
            font-weight: 800;
            color: var(--gray-900);
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .benchmark-answers-group {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .benchmark-answer-tag {
            background: var(--primary-light);
            border: 1px solid var(--primary-border);
            color: var(--primary-hover);
            padding: 3px 8px;
            border-radius: 5px;
            font-size: 0.82rem;
            font-weight: 700;
        }
        .benchmark-badge-partial {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            color: #047857;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 0.78rem;
            font-weight: 800;
        }
        .benchmark-badge-nopartial {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #b91c1c;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 0.78rem;
            font-weight: 800;
        }
        
        table { width: 100%; border-collapse: separate; border-spacing: 0 6px; }
        tr {
            scroll-margin-top: 130px;
            scroll-margin-bottom: 90px;
        }
        th, td { 
            padding: 6px 12px; 
            vertical-align: middle; 
            border-top: 1.5px solid var(--border); 
            border-bottom: 1.5px solid var(--border); 
            transition: background 0.15s, border-color 0.15s, box-shadow 0.15s;
        }
        td:first-child { 
            border-left: 1.5px solid var(--border); 
            border-radius: 8px 0 0 8px; 
            width: 15%; 
            text-align: center; 
            line-height: 1.3; 
        }
        td:nth-child(2) { text-align: left; padding: 6px 10px; width: 59%; } 
        td:last-child { 
            border-right: 1.5px solid var(--border); 
            border-radius: 0 8px 8px 0; 
            width: 26%; 
            text-align: center; 
        }
        
        /* 4색 상태 전체 배경 틴트 복원 */
        tr.correct td { 
            background-color: #f0fdf4 !important; 
            border-top-color: #bbf7d0 !important; 
            border-bottom-color: #bbf7d0 !important; 
        }
        tr.correct td:first-child { border-left-color: #86efac !important; }
        tr.correct td:last-child { border-right-color: #86efac !important; }

        tr.incorrect td { 
            background-color: #fef2f2 !important; 
            border-top-color: #fecaca !important; 
            border-bottom-color: #fecaca !important; 
        }
        tr.incorrect td:first-child { border-left-color: #fca5a5 !important; }
        tr.incorrect td:last-child { border-right-color: #fca5a5 !important; }

        tr.partial td { 
            background-color: #fffbeb !important; 
            border-top-color: #fde68a !important; 
            border-bottom-color: #fde68a !important; 
        }
        tr.partial td:first-child { border-left-color: #fcd34d !important; }
        tr.partial td:last-child { border-right-color: #fcd34d !important; }

        tr.pending td { 
            background-color: #ffffff !important; 
            border-top-color: var(--border) !important; 
            border-bottom-color: var(--border) !important; 
        }
        tr.pending td:first-child { border-left-color: var(--border-strong) !important; }
        tr.pending td:last-child { border-right-color: var(--border-strong) !important; }

        tr.needs-review td {
            background-color: #fffbeb !important;
            border-top-color: #fcd34d !important;
            border-bottom-color: #fcd34d !important;
        }
        tr.needs-review td:first-child { border-left: 4px solid #f59e0b !important; }
        tr.needs-review td:last-child { border-right-color: #fcd34d !important; }

        /* Level 1: 학생 단위 (대문항 전체) 포커스 스타일 (내부 세로선 창살 제거: 외곽만 표시) */
        tr.focused-box td {
            border-top: 2px solid var(--primary) !important;
            border-bottom: 2px solid var(--primary) !important;
            box-shadow: none !important;
        }
        tr.focused-box td:first-child {
            border-left: 4px solid var(--primary) !important;
        }
        tr.focused-box td:last-child {
            border-right: 2px solid var(--primary) !important;
        }

        /* 상단 고정 열 맞춤 정답 기준 헤더 */
        #stickyAnswerHead th {
            position: sticky;
            top: var(--review-sticky-top, 72px);
            z-index: 45;
            background: var(--surface);
            border-top: 1.5px solid var(--primary-border);
            border-bottom: 2px solid var(--primary-border);
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--text-muted);
            padding: 7px 10px;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
        }
        #stickyAnswerHead th:first-child {
            width: 15%;
            border-left: 1.5px solid var(--primary-border);
            border-radius: 8px 0 0 8px;
            text-align: center;
        }
        #stickyAnswerHead th:nth-child(2) {
            width: 59%;
            text-align: left;
        }
        #stickyAnswerHead th:last-child {
            width: 26%;
            border-right: 1.5px solid var(--primary-border);
            border-radius: 0 8px 8px 0;
            text-align: center;
        }
        .sticky-ans-row {
            display: flex;
            gap: 8px;
            align-items: center;
        }
        .sticky-ans-cell {
            flex: 1;
            min-width: 0;
            background: var(--primary-light);
            border: 1px solid var(--primary-border);
            color: var(--primary-strong);
            border-radius: 6px;
            padding: 4px 8px;
            font-size: 0.82rem;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Level 2: 소문항 단위 포커스 시 부모 행 스타일 */
        tr.focused-sub td {
            border-top: 1.5px solid var(--text-muted) !important;
            border-bottom: 1.5px solid var(--text-muted) !important;
        }
        tr.focused-sub td:first-child {
            border-left: 4px solid var(--text-muted) !important;
        }
        tr.focused-sub td:last-child {
            border-right: 1.5px solid var(--text-muted) !important;
        }

        /* 3색 상태 뱃지 */
        .badge-status {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 5px;
            font-size: 0.78rem;
            font-weight: 700;
        }
        .badge-pending { background: var(--gray-100); color: var(--text-muted); border: 1px solid var(--border-strong); }
        .badge-correct { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
        .badge-incorrect { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
        .badge-partial { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
        .badge-review { background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; }

        .badge-appeal {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 5px;
            font-size: 0.75rem;
            font-weight: 800;
            background: #f5f3ff;
            color: #6d28d9;
            border: 1px solid #ddd6fe;
        }
        
        /* 플랫 소문항 패널 구조 */
        .sub-items-row {
            display: flex;
            gap: 6px;
            align-items: stretch;
            width: 100%;
        }
        .sub-crop-pane {
            flex: 1 1 0;
            min-width: 0;
            position: relative;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #ffffff;
            border: 1px solid var(--border-strong);
            border-radius: 6px;
            padding: 4px;
            cursor: pointer;
            transition: all 0.15s ease;
            min-height: 82px;
            overflow: hidden;
        }
        .sub-crop-pane:hover {
            border-color: var(--text-muted);
        }
        /* Level 2 소문항 활성 포커스 스타일 */
        .sub-crop-pane.active {
            border-color: var(--primary) !important;
            background: var(--primary-light) !important;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.3) !important;
        }

        /* 📸 크롭 이미지: 한 화면 밀도를 높이기 위해 78px로 컴팩트 최적화 */
        .crop-img-large { 
            max-width: 100%; 
            height: 78px; 
            border-radius: 4px; 
            display: block; 
            object-fit: contain;
            background: transparent;
        }

        /* 소문항 번호 미니멀 라벨 */
        .sub-pane-tag {
            position: absolute;
            top: 4px;
            left: 6px;
            font-size: 0.78rem;
            font-weight: 800;
            color: var(--text);
            display: inline-flex;
            align-items: center;
            gap: 3px;
            background: rgba(241, 245, 249, 0.9);
            padding: 1px 6px;
            border-radius: 4px;
            backdrop-filter: blur(2px);
            z-index: 4;
            border: 1px solid rgba(203, 213, 225, 0.6);
        }
        .sub-crop-pane.active .sub-pane-tag {
            color: var(--primary-hover);
            background: var(--primary-light);
            border-color: var(--primary-border);
        }

        /* 소문항 상태 뱃지 */
        .sub-status-overlay {
            position: absolute;
            top: 4px;
            right: 6px;
            z-index: 4;
            font-size: 0.74rem;
            padding: 1px 5px;
        }

        /* AI 인식값 플로팅 오버레이 */
        .ai-recognition-overlay {
            position: absolute;
            bottom: 4px;
            right: 6px;
            font-size: 0.82rem;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 6px;
            background: rgba(15, 23, 42, 0.88);
            color: #ffffff;
            box-shadow: 0 1px 4px rgba(0,0,0,0.18);
            backdrop-filter: blur(3px);
            z-index: 4;
            pointer-events: none;
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .ai-recognition-overlay b {
            color: #ffffff;
            font-size: 1.04em;
            font-weight: 800;
        }
        .ai-recognition-overlay.is-correct {
            background: rgba(4, 120, 87, 0.94);
        }
        .ai-recognition-overlay.is-incorrect {
            background: rgba(185, 28, 28, 0.94);
        }
        .ai-recognition-overlay.is-review {
            background: rgba(180, 83, 9, 0.96);
        }
        .ai-recognition-overlay.is-review b {
            color: #ffffff;
        }

        /* 크롭 확장 버튼 */
        .expand-btn { 
            position: absolute; 
            background: rgba(37, 99, 235, 0.6); 
            cursor: pointer; 
            transition: opacity 0.15s ease; 
            opacity: 0; 
            pointer-events: none; 
            z-index: 5;
        }
        .sub-crop-pane:hover .expand-btn { 
            opacity: 0.65; 
            pointer-events: auto; 
        }
        .expand-btn:hover { 
            opacity: 1 !important; 
            background: rgba(37, 99, 235, 0.95); 
        }
        .expand-top { top: 0; left: 0; right: 0; height: 7px; }
        .expand-bottom { bottom: 0; left: 0; right: 0; height: 7px; }
        .expand-left { top: 0; bottom: 0; left: 0; width: 7px; }
        .expand-right { top: 0; bottom: 0; right: 0; width: 7px; }
        
        /* 버튼 스타일 */
        .score-btn-group {
            display: flex;
            gap: 5px;
            justify-content: center;
        }
        .score-btn { 
            padding: 6px 10px; 
            font-size: 0.84em; 
            font-weight: 700; 
            white-space: nowrap;
            border: 1.5px solid var(--border-strong); 
            border-radius: 6px; 
            margin: 1px 2px; 
            cursor: pointer; 
            background: white; 
            transition: all 0.12s ease; 
        }
        .btn-o { color: #047857; border-color: #a7f3d0; background: #ecfdf5; } 
        .btn-o:hover { background: #059669; color: white; border-color: #059669; }
        .btn-x { color: #b91c1c; border-color: #fecaca; background: #fef2f2; } 
        .btn-x:hover { background: #dc2626; color: white; border-color: #dc2626; }
        .btn-p { color: #b45309; border-color: #fde68a; background: #fffbeb; }
        .btn-p:hover { background: #d97706; color: white; border-color: #d97706; }
        .btn-tab-drill-compact { 
            color: var(--primary); 
            border: 1px solid var(--primary-border); 
            background: var(--primary-light); 
            font-size: 0.78em; 
            padding: 3px 8px;
            border-radius: 5px;
            display: inline-block;
            cursor: pointer;
            font-weight: 700;
        }
        .btn-tab-drill-compact:hover { background: var(--primary); color: white; }
        .btn-sub-exit {
            background: var(--gray-100);
            color: var(--text-muted);
            font-size: 0.75rem;
            padding: 3px 7px;
            border: 1px solid var(--border-strong);
            border-radius: 4px;
            cursor: pointer;
            font-weight: 600;
        }
        .btn-sub-exit:hover { background: var(--border); color: var(--gray-900); }
        
        .partial-input-wrapper { display: none; margin-top: 6px; }
        tr.partial-mode .partial-input-wrapper { display: block; }
        .partial-input { width: 55px; padding: 3px; font-size: 0.95em; text-align: center; border: 2px solid #f59e0b; border-radius: 5px; font-weight: bold; outline: none; }
        .empty-msg { text-align: center; padding: 40px; font-size: 1.05em; color: var(--text-muted); }

        /* 부분점수 퀵 프리셋 버튼 */
        .preset-score-btn {
            padding: 2px 6px;
            margin: 1px;
            border-radius: 4px;
            border: 1px solid #f59e0b;
            background: #fffbeb;
            color: #b45309;
            font-size: 0.74rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.12s;
        }
        .preset-score-btn:hover { background: #fde68a; }

        /* 토스트 알림 */
        #toastNotice {
            position: fixed;
            top: 20px;
            left: 50%;
            transform: translateX(-50%);
            background: var(--gray-800);
            color: white;
            padding: 8px 18px;
            border-radius: 8px;
            font-size: 0.88rem;
            font-weight: 700;
            box-shadow: 0 4px 14px rgba(0,0,0,0.2);
            z-index: 2000;
            display: none;
            align-items: center;
            gap: 8px;
            transition: opacity 0.2s;
        }

        /* 듀얼 하단 고정 바 */
        #bottomShortcutBar {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            height: 46px;
            padding: 0 16px;
            background: var(--gray-900);
            color: var(--bg);
            border-top: 2px solid var(--primary);
            font-size: 13px;
            z-index: 1000;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 -3px 12px rgba(0,0,0,0.15);
            gap: 16px;
        }
        .bot-nav-wrap {
            display: flex;
            align-items: center;
            gap: 6px;
            flex: 1 1 auto;
            min-width: 0;
        }
        .btn-bot-nav {
            padding: 4px 10px;
            background: var(--gray-800);
            color: var(--bg);
            border: 1px solid var(--text);
            border-radius: 5px;
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.12s;
            user-select: none;
            flex-shrink: 0;
        }
        .btn-bot-nav:hover { background: var(--primary); border-color: var(--primary); }
        .bot-scrubber {
            display: flex;
            gap: 4px;
            align-items: center;
            overflow-x: auto;
            scrollbar-width: thin;
            scrollbar-color: var(--text) transparent;
            padding: 2px 0;
            flex: 1 1 auto;
            min-width: 0;
        }
        .bot-scrubber::-webkit-scrollbar { height: 3px; }
        .bot-scrubber::-webkit-scrollbar-thumb { background: var(--text); border-radius: 3px; }
        .bot-scrub-chip {
            padding: 3px 8px;
            border-radius: 4px;
            background: var(--gray-800);
            color: var(--text-muted);
            border: 1px solid var(--text);
            font-size: 0.76rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.12s;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .bot-scrub-chip:hover { background: var(--text); color: #fff; }
        .bot-scrub-chip.active { background: var(--primary); color: #fff; border-color: var(--primary); }

        .bot-shortcut-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-shrink: 0;
            margin-left: auto;
        }

        /* 옵션 C: 2단 워크스페이스 (좌측 1열 검수 + 우측 슬림 문제 원문/모범답안 카드) */
        .review-workspace {
            display: flex;
            align-items: flex-start;
            gap: 16px;
            width: 100%;
        }
        .review-main-col {
            flex: 1 1 auto;
            width: 100%;
            min-width: 0;
            container-type: inline-size;
            container-name: reviewcol;
        }
        .review-side-card {
            width: 460px;
            flex-shrink: 0;
            position: sticky;
            top: var(--review-sticky-top, 72px);
            background: #ffffff;
            border: 1.5px solid var(--border-strong);
            border-radius: 10px;
            padding: 14px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05);
            display: flex;
            flex-direction: column;
            gap: 12px;
            max-height: calc(100vh - var(--review-sticky-top, 72px) - 16px);
            overflow-y: auto;
        }
        .side-section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 6px;
        }
        .side-section-title {
            font-size: 0.85rem;
            font-weight: 800;
            color: var(--gray-900);
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .btn-zoom-prompt {
            padding: 3px 8px;
            border-radius: 6px;
            border: 1px solid var(--border-strong);
            background: var(--bg);
            color: var(--text);
            font-size: 0.74rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.15s;
        }
        .btn-zoom-prompt:hover { background: var(--border); color: var(--gray-900); }
        .side-prompt-box {
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 6px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 120px;
            cursor: pointer;
            position: relative;
            overflow: hidden;
        }
        .side-prompt-box:hover { border-color: var(--text-muted); }
        #sidePromptCanvas {
            max-width: 100%;
            height: auto;
            border-radius: 4px;
            display: block;
        }
        .side-prompt-empty {
            font-size: 0.8rem;
            color: var(--text-muted);
            text-align: center;
            padding: 18px 8px;
        }
        .side-benchmark-box {
            background: var(--bg);
            border: 1px solid var(--border);
            border-left: 4px solid var(--primary);
            border-radius: 8px;
            padding: 10px 12px;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .side-nav-actions {
            display: flex;
            gap: 8px;
        }
        .btn-side-nav {
            flex: 1 1 0;
            padding: 8px 10px;
            border-radius: 7px;
            border: 1.5px solid var(--border-strong);
            background: #ffffff;
            color: var(--text);
            font-size: 0.82rem;
            font-weight: 800;
            cursor: pointer;
            transition: 0.15s;
            text-align: center;
        }
        .btn-side-nav:hover:not(:disabled) { background: var(--gray-100); border-color: var(--text-muted); }
        .btn-side-nav.primary {
            background: var(--primary);
            border-color: var(--primary);
            color: #ffffff;
        }
        .btn-side-nav.primary:hover:not(:disabled) { background: var(--primary-hover); border-color: var(--primary-hover); }
        .btn-side-nav:disabled { opacity: 0.4; cursor: not-allowed; }

        .side-shortcut-box {
            background: var(--gray-100);
            color: var(--text-muted);
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            padding: 8px 10px;
            font-size: 0.75rem;
            line-height: 1.5;
        }
        /* C안 버튼 위계: 역인쇄 보조 외곽선으로 정리 (주 행동 버튼만 진한 파랑) */
        .navbar-compact .btn-nav-reverse-print {
            background: var(--surface);
            color: var(--primary-strong) !important;
            border: 1.5px solid var(--primary-border);
            border-radius: var(--radius-btn);
            box-shadow: none;
        }
        .navbar-compact .btn-nav-reverse-print:hover {
            background: var(--primary-light);
            border-color: var(--primary);
            box-shadow: none;
        }

        /* 1열 리스트 맨 아래 다음 문항 전환 카드 */
        .list-end-nav-card {
            margin-top: 10px;
            background: #ffffff;
            border: 1.5px solid var(--border-strong);
            border-radius: 10px;
            padding: 12px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            box-shadow: 0 1px 4px rgba(15, 23, 42, 0.04);
        }
        .list-end-nav-info {
            font-size: 0.86rem;
            font-weight: 700;
            color: var(--text-muted);
        }
        .list-end-nav-btns {
            display: flex;
            gap: 8px;
            align-items: center;
        }
        .btn-list-end-next {
            padding: 8px 16px;
            border-radius: 8px;
            border: none;
            background: var(--primary);
            color: #ffffff;
            font-size: 0.86rem;
            font-weight: 800;
            cursor: pointer;
            transition: 0.15s;
        }
        .btn-list-end-next:hover:not(:disabled) { background: var(--primary-hover); }
        .btn-list-end-next:disabled { background: var(--border-strong); cursor: not-allowed; }
        .btn-list-end-prev {
            padding: 8px 12px;
            border-radius: 8px;
            border: 1.5px solid var(--border-strong);
            background: #ffffff;
            color: var(--text);
            font-size: 0.84rem;
            font-weight: 700;
            cursor: pointer;
        }
        .btn-list-end-prev:hover:not(:disabled) { background: var(--gray-100); }
        .btn-list-end-prev:disabled { opacity: 0.4; cursor: not-allowed; }

        /* 문제 원문 크게 보기 모달 */
        #promptLightboxModal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.72);
            z-index: 3000;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        #promptLightboxModal.open { display: flex; }
        .prompt-lightbox-card {
            background: #ffffff;
            border-radius: 12px;
            max-width: 92vw;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
        }
        .prompt-lightbox-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 10px 16px;
            border-bottom: 1px solid var(--border);
            font-weight: 800;
            font-size: 0.92rem;
            flex-wrap: wrap;
        }
        .prompt-lightbox-pages {
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .prompt-page-tab {
            padding: 4px 10px;
            border-radius: 6px;
            border: 1px solid var(--border-strong);
            background: var(--bg);
            color: var(--text-muted);
            font-size: 0.78rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.12s;
        }
        .prompt-page-tab:hover { background: var(--border); color: var(--gray-900); }
        .prompt-page-tab.active {
            background: var(--gray-800);
            border-color: var(--text);
            color: #ffffff;
        }
        .side-prompt-box {
            cursor: grab;
        }
        .side-prompt-box.is-dragging {
            cursor: grabbing;
        }
        .prompt-lightbox-body {
            overflow: auto;
            padding: 12px;
            background: var(--gray-100);
            text-align: center;
        }
        .prompt-lightbox-body img {
            max-width: 100%;
            height: auto;
            border-radius: 6px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
        }

        /* 소문항 반응형: 좌측 열 폭이 780px 이하로 줄면 채점 버튼만 2줄 스택 */
        @container reviewcol (max-width: 780px) {
            #stickyAnswerHead th:last-child { width: 112px; }
            .score-btn-group {
                flex-direction: column;
                gap: 4px;
            }
            .score-btn {
                width: 100%;
                padding: 5px 6px;
                font-size: 0.8em;
                margin: 0;
            }
        }
        @container reviewcol (max-width: 560px) {
            .sub-items-row,
            .sticky-ans-row {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        /* 1200px 미만: 우측 패널 기본 접힘 + 우측 가장자리 서랍 손잡이 오버레이 */
        .side-edge-tab,
        .side-backdrop,
        .btn-side-close {
            display: none;
        }
        @media (min-width: 1200px) {
            #benchmarkBar { display: none !important; }
        }
        @media (max-width: 1199px) {
            #benchmarkBar { display: none !important; }
            .review-workspace {
                padding-right: 34px;
            }
            .side-edge-tab {
                display: flex;
                position: fixed;
                top: 170px;
                right: 0;
                z-index: 510;
                flex-direction: column;
                align-items: center;
                justify-content: center;
                gap: 4px;
                width: 30px;
                padding: 12px 4px;
                border: 1.5px solid var(--border-strong);
                border-right: none;
                border-radius: 10px 0 0 10px;
                background: #ffffff;
                color: var(--primary-strong);
                box-shadow: -3px 2px 12px rgba(15, 23, 42, 0.12);
                cursor: pointer;
                transition: right 0.18s ease, background 0.15s ease, width 0.15s ease;
            }
            .side-edge-tab:hover {
                background: var(--primary-light);
                border-color: var(--primary-border);
                width: 34px;
            }
            .side-edge-chevron {
                font-size: 16px;
                font-weight: 900;
                line-height: 1;
            }
            .side-edge-label {
                writing-mode: vertical-rl;
                text-orientation: upright;
                font-size: 11px;
                font-weight: 800;
                letter-spacing: 1px;
                line-height: 1.1;
            }
            .review-side-card {
                display: none;
            }
            body.side-panel-open .side-backdrop {
                display: block;
                position: fixed;
                inset: 0;
                background: rgba(15, 23, 42, 0.28);
                z-index: 900;
            }
            body.side-panel-open .review-side-card {
                display: flex;
                position: fixed;
                top: 0;
                right: 0;
                bottom: 0;
                width: min(440px, calc(100vw - 36px));
                max-height: 100vh;
                border-radius: 12px 0 0 12px;
                border-right: none;
                z-index: 910;
                overflow-y: auto;
                box-shadow: -8px 0 28px rgba(15, 23, 42, 0.18);
            }
            body.side-panel-open .side-edge-tab {
                right: min(440px, calc(100vw - 36px));
                background: var(--primary);
                border-color: var(--primary);
                color: #ffffff;
                z-index: 920;
            }
            body.side-panel-open .btn-side-close {
                display: inline-flex;
                align-items: center;
                padding: 3px 9px;
                border-radius: 6px;
                border: 1px solid var(--border-strong);
                background: var(--bg);
                color: var(--text);
                font-size: 0.76rem;
                font-weight: 700;
                cursor: pointer;
            }
        }
    </style>
</head>
<body>

    <div id="toastNotice"></div>

    <!-- PC 1줄 통합 슬림 헤더 바 -->
    <header class="navbar-compact">
        <div class="nav-left">
            <button type="button" class="btn-icon-back" onclick="goBackAndReset()" title="과제 목록으로 돌아가기">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
            </button>
            <?php if (!empty($className)): ?>
                <span class="badge-class"><?= e($className) ?></span>
            <?php endif; ?>
            <div class="exam-title-wrap">
                <h1 class="exam-title"><?= e($templateName) ?></h1>
                <span class="screen-context">· 채점 검수</span>
            </div>
        </div>

        <div class="nav-right">
            <!-- 정답 공개 토글 스위치 -->
            <label class="toggle-switch-label" title="학생에게 모범 답안을 공개할지 여부를 설정합니다">
                <input type="checkbox" id="chkShowAnswer" onchange="toggleAnswerVisibility()" <?= $showAnswer ? 'checked' : '' ?>>
                <span class="toggle-track"></span>
                <span>답안공개</span>
            </label>

            <a href="/views/grading/print_slips.php?assign_id=<?= $assignId ?>" class="btn-nav-action" target="_blank" title="학생 배부용 정오표를 인쇄합니다">
                🖨️ 정오표
            </a>

            <!-- 시험지 역인쇄 (원본 시험지 위 채점 오버레이 물리 인쇄) -->
            <button type="button" class="btn-nav-reverse-print" onclick="ReversePrintEngine.openModal()" title="학생의 기존 원본 시험지 위에 채점 오버레이를 물리 인쇄합니다">
                <span>🖨️</span> 시험지 역인쇄
            </button>

            <!-- 동기화 상태 인디케이터 -->
            <div id="syncStatus" class="sync-status-indicator" title="서버와 실시간 동기화 완료">
                <span class="sync-dot" id="syncDot"></span>
            </div>

            <!-- 더보기 드롭다운 -->
            <div class="dropdown-wrap">
                <button type="button" class="btn-icon-more" onclick="toggleMoreMenu(event)" title="추가 작업 메뉴">⋮</button>
                <div class="dropdown-menu" id="moreMenu">
                    <button type="button" class="dropdown-item" onclick="syncWithTemplate()">🔄 템플릿 배점/정답 재동기화</button>
                    <button type="button" class="dropdown-item" onclick="syncGoogleSheet()">📊 구글 시트로 최종 성적 반영</button>
                    <div class="dropdown-divider"></div>
                    <a href="/views/grading/diagnose.php?assign_id=<?= $assignId ?>" class="dropdown-item" target="_blank" onclick="if (IS_DEMO_MODE) { event.preventDefault(); alert('데모 버전에서는 [AI 정밀 진단] 기능이 작동하지 않습니다.'); return false; }">🔬 AI 정밀 진단 (엔지니어용)</a>
                </div>
            </div>
        </div>
    </header>

    <!-- 💡 상단 통합 고정 헤더 패널 (옵션 C: 모드/필터 + 문항 번호 바를 스크롤 시에도 항상 고정) -->
    <div class="sticky-header-panel">
        <div class="sticky-controls-row">
            <div class="nav-center">
                <div class="segmented-control">
                    <button type="button" class="seg-btn active" id="btnModeQ" onclick="switchViewMode('question')">📝 문항별</button>
                    <button type="button" class="seg-btn" id="btnModeS" onclick="switchViewMode('student')">👤 학생별</button>
                </div>
                <button type="button" class="chip-filter" id="btnSubjectiveOnly" onclick="toggleFilter()">
                    <span>✍️ 주관식만</span>
                </button>
                <button type="button" class="chip-filter warn-chip" id="btnNeedsReviewOnly" onclick="toggleNeedsReviewFilter()" style="display:none;" title="AI 오인식 가능성이 높은 유사 답안만 모아 봅니다">
                    <span>⚠️ 확인 필요</span>
                    <b id="needsReviewFilterCount">0</b>
                </button>
                <button type="button" id="btnPendingBadge" class="badge-pending-pulse" onclick="regradePending()" style="display:none;" title="미판독 문항을 즉시 AI 재채점합니다">
                    <span id="pendingBadgeLabel">⚡ 미판독 <b id="pendingCount">0</b>건 [채점]</span>
                </button>
            </div>
            <div class="sub-tabs-wrapper">
                <button type="button" class="tab-scroll-btn" onclick="scrollTabs(-1)" title="이전 문항 스크롤">‹</button>
                <div class="sub-tabs" id="subTabsContainer"></div>
                <button type="button" class="tab-scroll-btn" onclick="scrollTabs(1)" title="다음 문항 스크롤">›</button>
            </div>
        </div>
        <div id="benchmarkBar" class="benchmark-bar" style="display:none; margin-top:6px;"></div>
    </div>

    <div class="side-backdrop" onclick="toggleReviewSidePanel(false)"></div>
    <button type="button" class="side-edge-tab" id="sideEdgeTab" onclick="toggleReviewSidePanel()" title="문제 원문 · 모범답안">
        <span class="side-edge-chevron" id="sideEdgeChevron">‹</span>
        <span class="side-edge-label">원문</span>
    </button>

    <div class="review-workspace">
        <div class="review-main-col">
            <table id="reviewTable">
                <thead id="stickyAnswerHead" style="display:none;"></thead>
                <tbody id="studentList"></tbody>
            </table>
            <div id="listEndNavCard" class="list-end-nav-card" style="display:none;">
                <div class="list-end-nav-info" id="listEndNavInfo"></div>
                <div class="list-end-nav-btns">
                    <button type="button" class="btn-list-end-prev" id="endPrevQBtn" onclick="navigateFilter(-1)">‹ 이전</button>
                    <button type="button" class="btn-list-end-next" id="endNextQBtn" onclick="navigateFilter(1)">다음 문항으로 이동 →</button>
                </div>
            </div>
        </div>

        <!-- 우측 슬림 고정 카드: 문제 원문 보기 + 기준 모범답안 + 다음 문항 이동 -->
        <aside class="review-side-card" id="reviewSideCard">
            <div>
                <div class="side-section-header">
                    <span class="side-section-title">📄 문제 원문 보기</span>
                    <div style="display:flex; align-items:center; gap:4px;">
                        <button type="button" class="btn-zoom-prompt" id="btnResetPromptPan" onclick="resetSidePromptPan()" style="display:none;" title="원래 문항 위치로 복귀">↺ 원위치</button>
                        <button type="button" class="btn-zoom-prompt" id="btnZoomPrompt" onclick="openPromptLightbox()" style="display:none;">🔍 크게 보기</button>
                        <button type="button" class="btn-side-close" onclick="toggleReviewSidePanel(false)">접기 ✕</button>
                    </div>
                </div>
                <div class="side-prompt-box" id="sidePromptBox" title="드래그: 주변 영역 이동 · 클릭: 원문 크게 보기">
                    <canvas id="sidePromptCanvas" style="display:none;"></canvas>
                    <div id="sidePromptEmpty" class="side-prompt-empty">문항을 선택하면 시험지 원문이 표시됩니다.</div>
                </div>
            </div>

            <div class="side-benchmark-box" id="sideBenchmarkBox">
                <div style="font-size:0.82rem; color:var(--text-muted);">문항을 선택하면 기준 모범답안이 표시됩니다.</div>
            </div>

            <div class="side-nav-actions">
                <button type="button" class="btn-side-nav" id="sidePrevQBtn" onclick="navigateFilter(-1)" title="이전 문항 (단축키 [ 또는 PageUp)">‹ 이전</button>
                <button type="button" class="btn-side-nav primary" id="sideNextQBtn" onclick="navigateFilter(1)" title="다음 문항 (단축키 ] 또는 PageDown)">다음 문항 ›</button>
            </div>

            <div class="side-shortcut-box">
                <div id="shortcutKeyText"></div>
                <div style="color:var(--text-muted); margin-top:3px; font-size:0.72rem;">[ / ] 문항 이동 · Shift+방향키 크롭 확장</div>
            </div>
        </aside>
    </div>

    <div id="promptLightboxModal" onclick="closePromptLightbox(event)">
        <div class="prompt-lightbox-card" onclick="event.stopPropagation()">
            <div class="prompt-lightbox-head">
                <span id="promptLightboxTitle">📄 시험지 원문 보기</span>
                <div style="display:flex; align-items:center; gap:8px;">
                    <div id="promptLightboxPageTabs" class="prompt-lightbox-pages" style="display:none;"></div>
                    <button type="button" class="btn-zoom-prompt" onclick="closePromptLightbox()">✕ 닫기</button>
                </div>
            </div>
            <div class="prompt-lightbox-body" id="promptLightboxBody">
                <img id="promptLightboxImg" src="" alt="시험지 원문">
            </div>
        </div>
    </div>

<script>
    const IS_DEMO_MODE = <?= isDemoUser() ? 'true' : 'false' ?>;
    const assignId = <?= $assignId ?>;
    const studentNameLookup = <?= json_encode($studentNameLookup ?? [], JSON_UNESCAPED_UNICODE) ?>;
    const initialDbRows = <?= json_encode($initialRows, JSON_UNESCAPED_UNICODE) ?>;
    const templateRois = <?= json_encode($templateRois ?? [], JSON_UNESCAPED_UNICODE) ?>;
    const templatePages = <?= json_encode($templatePagesData ?? [], JSON_UNESCAPED_UNICODE) ?>;
    const templateImagePath = <?= json_encode($templateImagePath ?? '', JSON_UNESCAPED_UNICODE) ?>;
    
    const storageKey = `gradingState_${assignId}`;
    const savedState = JSON.parse(sessionStorage.getItem(storageKey) || '{}');
    
    let rawRowsData = [];         

    // ReversePrintEngine(reverse_print.js) 연동용 전역 바인딩
    window.assignId = assignId;
    window.studentNameLookup = studentNameLookup;
    window.initialDbRows = initialDbRows;
    window.templateRois = templateRois;
    window.templatePages = templatePages;
    window.rawRowsData = rawRowsData;
    let filteredData = [];        
    let displayRows = [];         
    
    let viewMode = savedState.viewMode || 'question';    
    let showSubjectiveOnly = false; // 진입 시 항상 전체 문항 기본 표시
    let showNeedsReviewOnly = false;
    let selectedFilterKey = savedState.selectedFilterKey || null; 

    // 한글 자모 분해 및 손글씨 혼동 자모 가중치 기반 유사 답안 판별 (1단계: 규칙 기반)
    const HANGUL_CHOSEONG = ['ㄱ','ㄲ','ㄴ','ㄷ','ㄸ','ㄹ','ㅁ','ㅂ','ㅃ','ㅅ','ㅆ','ㅇ','ㅈ','ㅉ','ㅊ','ㅋ','ㅌ','ㅍ','ㅎ'];
    const HANGUL_JUNGSEONG = ['ㅏ','ㅐ','ㅑ','ㅒ','ㅓ','ㅔ','ㅕ','ㅖ','ㅗ','ㅘ','ㅙ','ㅚ','ㅛ','ㅜ','ㅝ','ㅞ','ㅟ','ㅠ','ㅡ','ㅢ','ㅣ'];
    const HANGUL_JONGSEONG = ['','ㄱ','ㄲ','ㄳ','ㄴ','ㄵ','ㄶ','ㄷ','ㄹ','ㄺ','ㄻ','ㄼ','ㄽ','ㄾ','ㄿ','ㅀ','ㅁ','ㅂ','ㅄ','ㅅ','ㅆ','ㅇ','ㅈ','ㅊ','ㅋ','ㅌ','ㅍ','ㅎ'];

    // 손글씨/OCR에서 형태가 겹쳐 자주 혼동되는 자모 쌍 (치환 비용 0.4)
    const CONFUSABLE_JAMO_PAIRS = [
        ['ㅁ', 'ㅇ'], ['ㄴ', 'ㄷ'], ['ㄷ', 'ㄹ'], ['ㄴ', 'ㄹ'],
        ['ㅂ', 'ㅍ'], ['ㅂ', 'ㅁ'], ['ㅅ', 'ㅈ'], ['ㅈ', 'ㅊ'],
        ['ㅅ', 'ㅊ'], ['ㅇ', 'ㅎ'], ['ㄱ', 'ㅋ'], ['ㄱ', 'ㄴ'],
        ['ㅏ', 'ㅑ'], ['ㅓ', 'ㅕ'], ['ㅗ', 'ㅛ'], ['ㅜ', 'ㅠ'],
        ['ㅐ', 'ㅔ'], ['ㅒ', 'ㅖ'], ['ㄴ', 'ㅇ']
    ];
    const CONFUSABLE_JAMO_SET = new Set(
        CONFUSABLE_JAMO_PAIRS.flatMap(([a, b]) => [`${a}|${b}`, `${b}|${a}`])
    );

    function escapeHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }

    function normalizeAnswerForSimilarity(str) {
        return String(str || '').replace(/[\s()[\]{}.,!?'"·\-_]/g, '').toLowerCase();
    }

    function decomposeHangulJamo(str) {
        const clean = normalizeAnswerForSimilarity(str);
        const jamo = [];
        for (const ch of clean) {
            const code = ch.charCodeAt(0);
            if (code >= 0xAC00 && code <= 0xD7A3) {
                const offset = code - 0xAC00;
                const cho = Math.floor(offset / 588);
                const jung = Math.floor((offset % 588) / 28);
                const jong = offset % 28;
                jamo.push(HANGUL_CHOSEONG[cho], HANGUL_JUNGSEONG[jung]);
                if (jong > 0) jamo.push(HANGUL_JONGSEONG[jong]);
            } else {
                jamo.push(ch);
            }
        }
        return jamo;
    }

    function weightedJamoDistance(aArr, bArr) {
        const m = aArr.length;
        const n = bArr.length;
        const dp = Array.from({ length: m + 1 }, () => new Array(n + 1).fill(0));
        for (let i = 0; i <= m; i++) dp[i][0] = i;
        for (let j = 0; j <= n; j++) dp[0][j] = j;
        for (let i = 1; i <= m; i++) {
            for (let j = 1; j <= n; j++) {
                const a = aArr[i - 1];
                const b = bArr[j - 1];
                let subCost = 1.0;
                if (a === b) subCost = 0;
                else if (CONFUSABLE_JAMO_SET.has(`${a}|${b}`)) subCost = 0.4;
                dp[i][j] = Math.min(
                    dp[i - 1][j] + 1.0,
                    dp[i][j - 1] + 1.0,
                    dp[i - 1][j - 1] + subCost
                );
            }
        }
        return dp[m][n];
    }

    function isSimilarShortAnswer(recognized, expected) {
        const recClean = normalizeAnswerForSimilarity(recognized);
        const expRaw = String(expected || '').trim();
        if (!recClean || !expRaw || expRaw === '미지정') return false;
        if (recClean === '미기재' || recClean === '판독불가' || recClean === '판독대기') return false;

        const candidates = expRaw.split(/[,/;|]/).map(s => normalizeAnswerForSimilarity(s)).filter(Boolean);
        return candidates.some(cand => {
            if (!/[가-힣]/.test(cand)) return false; // 숫자·기호·영문 단답은 제외
            if (recClean === cand) return false;
            if (Math.abs(recClean.length - cand.length) >= 2) return false;

            const dist = weightedJamoDistance(decomposeHangulJamo(recClean), decomposeHangulJamo(cand));
            const maxAllowed = cand.length <= 2 ? 0.5 : 1.0;
            return dist <= maxAllowed;
        });
    }
    let selectedSubFilter = savedState.selectedSubFilter || 'all'; 
    
    // 포커스 상태 관리:
    // focusLevel: 'box' (학생/대문항 전체 L1 포커스) | 'sub' (소문항 크롭 L2 포커스)
    let currentRowIndex = -1;
    let focusLevel = 'box';
    let isPartialMode = false;
    let maxLastId = 0; 

    // 템플릿 메타데이터 파싱 (부분점수 허용 여부 등)
    const templateQuestionMeta = new Map();
    if (Array.isArray(templateRois)) {
        templateRois.forEach((r, idx) => {
            const rawId = String(r.id || (idx + 1));
            const subId = (r.sub_id !== undefined && r.sub_id !== null && r.sub_id !== '') ? String(r.sub_id) : '';
            const dispNum = String(r.display_num || (subId !== '' ? `${rawId}-${subId}` : rawId));
            const parentId = dispNum.includes('-') ? dispNum.split('-')[0].trim() : (rawId.includes('-') ? rawId.split('-')[0].trim() : rawId);
            
            if (!templateQuestionMeta.has(parentId)) {
                templateQuestionMeta.set(parentId, {
                    parentId: parentId,
                    has_partial_score: Boolean(r.has_partial_score),
                    type: r.type || 'objective',
                    criteria: r.criteria || '',
                    answer: r.answer || '',
                    score: parseFloat(r.score || 0),
                    subItems: []
                });
            }
            const pMeta = templateQuestionMeta.get(parentId);
            if (r.has_partial_score) pMeta.has_partial_score = true;
            if (!pMeta.criteria && r.criteria) pMeta.criteria = r.criteria;
            pMeta.subItems.push({
                item_id: dispNum,
                sub_id: subId,
                answer: r.answer || '',
                score: parseFloat(r.score || 0),
                has_partial_score: Boolean(r.has_partial_score)
            });
        });
    }

    function showToast(msg) {
        const toast = document.getElementById('toastNotice');
        if (!toast) return;
        toast.innerHTML = msg;
        toast.style.display = 'flex';
        toast.style.opacity = '1';
        clearTimeout(toast._timer);
        toast._timer = setTimeout(() => {
            toast.style.opacity = '0';
            setTimeout(() => { toast.style.display = 'none'; }, 200);
        }, 2200);
    }

    function goBackAndReset() {
        const dbIds = new Set();
        if (Array.isArray(rawRowsData)) {
            rawRowsData.forEach(r => { if (r.db_id) dbIds.add(r.db_id); });
        }
        if (Array.isArray(initialDbRows)) {
            initialDbRows.forEach(r => { if (r.id) dbIds.add(r.id); });
        }

        dbIds.forEach(dbId => {
            const formData = new FormData();
            formData.append('db_id', dbId);
            if (window.getCsrfToken) {
                formData.append('csrf_token', window.getCsrfToken());
            }
            navigator.sendBeacon('/api/grading/delete_temp_image.php', formData);
        });

        sessionStorage.removeItem(storageKey);
        location.href = '/views/dashboard/main.php';
    }

    const btnSubjInit = document.getElementById('btnSubjectiveOnly');
    if (btnSubjInit) btnSubjInit.classList.toggle('active', showSubjectiveOnly);
    document.getElementById('btnModeQ').classList.toggle('active', viewMode === 'question');
    document.getElementById('btnModeS').classList.toggle('active', viewMode === 'student');

    function saveState() {
        sessionStorage.setItem(storageKey, JSON.stringify({
            viewMode: viewMode,
            showSubjectiveOnly: showSubjectiveOnly,
            selectedFilterKey: selectedFilterKey
        }));
    }

    function unpackDbRow(dbRow) {
        const resultsMap = new Map(); 
        let rawList = [];
        try {
            rawList = typeof dbRow.raw_results === 'string' ? JSON.parse(dbRow.raw_results) : (dbRow.raw_results || []);
        } catch(e) { rawList = []; }

        if (!Array.isArray(rawList) && rawList && Array.isArray(rawList.items)) {
            rawList = rawList.items;
        } else if (!Array.isArray(rawList)) {
            rawList = [];
        }

        const studentHash = dbRow.student_hash || '';
        const studentLabel = studentNameLookup[studentHash] || dbRow.student_name || ('학생 ' + (dbRow.student_id || dbRow.id)); 

        rawList.forEach(item => {
            const rawIdStr = String(item.item_id || item.id || '0');
            const subIdVal = (item.sub_id !== undefined && item.sub_id !== null && item.sub_id !== '') ? String(item.sub_id) : '';
            const displayNum = (item.display_num || (subIdVal !== '' ? `${rawIdStr}-${subIdVal}` : rawIdStr)).toString();
            
            let parentId = '';
            let resolvedSubId = subIdVal;
            if (displayNum.includes('-')) {
                const parts = displayNum.split('-');
                parentId = parts[0].trim();
                if (!resolvedSubId && parts[1]) resolvedSubId = parts[1].trim();
            } else if (rawIdStr.includes('-')) {
                const parts = rawIdStr.split('-');
                parentId = parts[0].trim();
                if (!resolvedSubId && parts[1]) resolvedSubId = parts[1].trim();
            } else {
                parentId = rawIdStr.trim();
            }
            const itemId = displayNum;
            const maxScore = parseFloat(item.score || 0);
            
            let statusCode = -1;
            if (item.status !== undefined && item.status !== null) {
                if (typeof item.status === 'number') statusCode = item.status;
                else if (item.status === 'correct') statusCode = 1;
                else if (item.status === 'incorrect') statusCode = 0;
                else if (item.status === 'partial') statusCode = 2;
                else if (item.status === 'pending') statusCode = -1;
            }

            const statusClassMap = { 1: 'correct', 0: 'incorrect', 2: 'partial', '-1': 'pending' };
            const statusStr = statusClassMap[statusCode] || 'pending';

            let currentScore = 0;
            if (item.currentScore !== undefined && item.currentScore !== null) {
                currentScore = parseFloat(item.currentScore);
            } else if (statusCode === 1) {
                currentScore = maxScore;
            } else if (statusCode === 2) {
                currentScore = parseFloat(item.score_awarded || 0);
            }

            const recognizedText = (item.rawText || item.recognized_text || '').trim();
            const isAiPending = (item.type !== 'subjective') && (recognizedText === '판독대기' || recognizedText === 'AI 채점 중...' || (statusCode === -1 && !recognizedText));
            const isUnread = (item.type !== 'subjective') && !isAiPending && (!recognizedText || recognizedText === '미기재' || recognizedText === '판독불가');
            const itemType = (resolvedSubId ? 'sub_item' : (item.type || 'objective'));
            const itemAnswer = item.answer || item.model_answer || '미지정';
            const isManuallyEdited = Boolean(item.is_manually_edited);
            const needsReview = (statusCode === 0) && !isManuallyEdited && itemType !== 'subjective' && itemType !== 'essay' && itemType !== 'matching_line' && isSimilarShortAnswer(recognizedText, itemAnswer);

            resultsMap.set(itemId, {
                db_id: dbRow.id,
                student_id: dbRow.student_id,
                studentName: studentLabel,
                item_id: itemId,
                raw_id: parentId,
                parentId: parentId,
                sub_id: resolvedSubId || null,
                page: parseInt(item.page || 1, 10),
                type: itemType,
                score: maxScore,
                currentScore: currentScore,
                statusCode: statusCode,
                status: statusStr,
                answer: itemAnswer,
                criteria: item.criteria || '',
                rawText: recognizedText,
                detected_pairs: item.detected_pairs || [],
                has_partial_score: Boolean(item.has_partial_score),
                isAiPending: isAiPending,
                isUnread: isUnread,
                isManuallyEdited: isManuallyEdited,
                needsReview: needsReview,
                crop_image_url: item.crop_url || item.crop_image_url || '',
                appeal: !item.appeal_resolved && !!item.appeal,
                appeal_reason: item.appeal_reason || '확인 요청'
            });
        });
        
        return Array.from(resultsMap.values()); 
    }

    if (Array.isArray(initialDbRows)) {
        initialDbRows.forEach(row => {
            const rowId = parseInt(row.id || 0);
            if (rowId > maxLastId) maxLastId = rowId;

            const items = unpackDbRow(row);
            items.forEach(item => {
                const idx = rawRowsData.findIndex(r => r.db_id === item.db_id && r.item_id === item.item_id);
                if (idx >= 0) rawRowsData[idx] = item;
                else rawRowsData.push(item);
            });
        });
        applyFiltersAndRefresh(true);
    }

    function fetchLatestResults() {
        fetch(`/api/grading/get_results.php?assign_id=${assignId}`)
            .then(res => res.json())
            .then(dataList => {
                const statusDot = document.getElementById('syncDot');
                if (statusDot) statusDot.style.background = '#10b981';

                if (!Array.isArray(dataList) || dataList.length === 0) return;

                let hasNewData = false;
                dataList.forEach(data => {
                    const items = unpackDbRow(data);
                    items.forEach(item => {
                        const idx = rawRowsData.findIndex(r => r.db_id === item.db_id && r.item_id === item.item_id);
                        if (idx >= 0) {
                            const prev = rawRowsData[idx];
                            if (prev.statusCode !== item.statusCode || prev.currentScore !== item.currentScore || prev.rawText !== item.rawText) {
                                rawRowsData[idx] = item;
                                hasNewData = true;
                            }
                        } else {
                            rawRowsData.push(item);
                            hasNewData = true;
                        }
                    });
                });

                if (hasNewData) {
                    if (isPartialMode) return;
                    const prevBox = displayRows[currentRowIndex];
                    const prevSubIdx = prevBox ? prevBox.activeSubIndex : -1;
                    const prevLevel = focusLevel;
                    applyFiltersAndRefresh(false);
                    if (prevBox) {
                        const restoredBoxIdx = displayRows.findIndex(b => b.db_id === prevBox.db_id && b.parentId === prevBox.parentId);
                        if (restoredBoxIdx >= 0) {
                            currentRowIndex = restoredBoxIdx;
                            focusLevel = prevLevel;
                            displayRows[restoredBoxIdx].activeSubIndex = prevSubIdx;
                        }
                    }
                    renderTable();
                }
            })
            .catch(() => {
                const statusDot = document.getElementById('syncDot');
                if (statusDot) statusDot.style.background = '#f59e0b';
            });
    }

    function updatePendingBadge() {
        let pendingCount = 0;
        if (Array.isArray(rawRowsData)) {
            rawRowsData.forEach(r => {
                if (r.type !== 'subjective' && (r.isAiPending || r.statusCode === -1)) {
                    pendingCount++;
                }
            });
        }
        const badge = document.getElementById('btnPendingBadge');
        const labelEl = document.getElementById('pendingBadgeLabel');
        if (badge && labelEl) {
            labelEl.innerHTML = `⚡ 미판독 <b id="pendingCount">${pendingCount}</b>건 [채점]`;
            badge.style.display = (pendingCount > 0) ? 'inline-flex' : 'none';
        }
    }

    function toggleMoreMenu(e) {
        if (e) e.stopPropagation();
        const menu = document.getElementById('moreMenu');
        if (menu) menu.classList.toggle('show');
    }
    document.addEventListener('click', (e) => {
        const menu = document.getElementById('moreMenu');
        if (menu && !e.target.closest('.dropdown-wrap')) {
            menu.classList.remove('show');
        }
    });

    function syncGoogleSheet() {
        if (IS_DEMO_MODE) {
            alert('데모 버전에서는 [구글 시트 동기화] 기능이 작동하지 않습니다.');
            return;
        }
        if (!confirm('현재까지의 검수 및 채점 결과를 교사 구글 시트에 최종 반영하시겠습니까?')) {
            return;
        }
        showToast('⏳ 구글 시트로 동기화 중...');
        fetch('/api/google/sync_sheet.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ assignment_id: assignId })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                alert('✅ 구글 시트 동기화가 성공적으로 완료되었습니다.');
            } else {
                alert('동기화 실패: ' + (data.error || '오류 발생'));
            }
        })
        .catch(err => {
            alert('네트워크 통신 오류: ' + err.message);
        });
    }

    function scrollTabs(direction) {
        const tabsEl = document.getElementById('subTabsContainer');
        if (tabsEl) {
            tabsEl.scrollBy({ left: direction * 220, behavior: 'smooth' });
        }
    }

    function regradePending() {
        if (IS_DEMO_MODE) {
            alert('데모 버전에서는 [AI 재채점] 기능이 작동하지 않습니다.');
            return;
        }
        const btn = document.getElementById('btnPendingBadge');
        const labelEl = document.getElementById('pendingBadgeLabel');
        if (btn) {
            btn.disabled = true;
            if (labelEl) labelEl.textContent = "⏳ AI 채점 중...";
        }

        fetch('/api/grading/regrade_pending.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ assignment_id: assignId })
        })
        .then(res => res.json())
        .then(res => {
            if (btn) {
                btn.disabled = false;
            }
            if (res.success) {
                showToast('✅ ' + (res.message || '미판독 문항 채점이 완료되었습니다.'));
                fetchLatestResults();
            } else {
                alert('재채점 실패: ' + (res.error || '오류가 발생했습니다.'));
                updatePendingBadge();
            }
        })
        .catch(err => {
            if (btn) btn.disabled = false;
            alert('통신 오류: ' + err.message);
            updatePendingBadge();
        });
    }

    function syncWithTemplate() {
        if (IS_DEMO_MODE) {
            alert('데모 버전에서는 [템플릿 배점/정답 재동기화] 기능이 작동하지 않습니다.');
            return;
        }
        if (!confirm("템플릿 에디터에서 수정한 최신 정답/배점을 전체 학생 결과에 반영하시겠습니까?\n\n- 선생님이 수기 검수한 점수는 안전하게 유지됩니다.\n- 배점이 변경된 부분점수 문항은 '재검수 필요' 상태로 전환됩니다.")) {
            return;
        }
        showToast('⏳ 템플릿 동기화 중...');

        fetch('/api/grading/regrade_by_template.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ assignment_id: assignId })
        })
        .then(res => res.json())
        .then(res => {
            if (res.success) {
                alert(res.message || '템플릿 동기화가 완료되었습니다.');
                location.reload();
            } else {
                alert('동기화 실패: ' + (res.error || '알 수 없는 오류'));
            }
        })
        .catch(err => {
            console.error('동기화 오류:', err);
            alert('네트워크 통신 오류가 발생했습니다.');
        });
    }

    setInterval(fetchLatestResults, 3000);

    function toggleFilter() {
        showSubjectiveOnly = !showSubjectiveOnly;
        const btnSubj = document.getElementById('btnSubjectiveOnly');
        if (btnSubj) btnSubj.classList.toggle('active', showSubjectiveOnly);
        saveState();
        applyFiltersAndRefresh(true);
    }

    function toggleNeedsReviewFilter() {
        showNeedsReviewOnly = !showNeedsReviewOnly;
        const btnRev = document.getElementById('btnNeedsReviewOnly');
        if (btnRev) btnRev.classList.toggle('active', showNeedsReviewOnly);
        applyFiltersAndRefresh(true);
    }

    function updateNeedsReviewBadge() {
        let revCount = 0;
        if (Array.isArray(rawRowsData)) {
            rawRowsData.forEach(r => {
                if (r.needsReview) revCount++;
            });
        }
        const btnRev = document.getElementById('btnNeedsReviewOnly');
        const countEl = document.getElementById('needsReviewFilterCount');
        if (btnRev && countEl) {
            countEl.textContent = revCount;
            btnRev.style.display = (revCount > 0 || showNeedsReviewOnly) ? 'inline-flex' : 'none';
            btnRev.classList.toggle('active', showNeedsReviewOnly);
        }
    }

    function applyFiltersAndRefresh(resetFocus = false) {
        filteredData = rawRowsData.filter(r => {
            if (showSubjectiveOnly) {
                const t = r.type || 'objective';
                if (t !== 'subjective' && t !== 'short_answer' && t !== 'essay') return false;
            }
            if (showNeedsReviewOnly && !r.needsReview) {
                return false;
            }
            return true;
        });
        updatePendingBadge();
        updateNeedsReviewBadge();
        refreshTabsAndView(resetFocus);
    }

    function switchViewMode(mode) {
        viewMode = mode;
        selectedFilterKey = null; 
        saveState();
        document.getElementById('btnModeQ').classList.toggle('active', mode === 'question');
        document.getElementById('btnModeS').classList.toggle('active', mode === 'student');
        refreshTabsAndView(true);
    }

    function updateBoxSummary(box) {
        let totalMax = 0;
        let totalCur = 0;
        let allCorrect = true;
        let anyIncorrect = false;
        let anyPending = false;
        let anyPartial = false;
        let anyNeedsReview = false;
        let hasAppeal = false;
        let appealReason = '';

        box.subItems.forEach(sub => {
            totalMax += sub.score;
            totalCur += sub.currentScore;
            if (sub.statusCode === 1) {
                // 정답
            } else if (sub.statusCode === 0) {
                allCorrect = false;
                anyIncorrect = true;
                if (sub.needsReview) anyNeedsReview = true;
            } else if (sub.statusCode === 2) {
                allCorrect = false;
                anyPartial = true;
            } else {
                allCorrect = false;
                anyPending = true;
            }
            if (sub.appeal) {
                hasAppeal = true;
                if (!appealReason) appealReason = sub.appeal_reason;
            }
        });

        box.totalMaxScore = Math.round(totalMax * 10) / 10;
        box.totalCurrentScore = Math.round(totalCur * 10) / 10;
        box.hasAppeal = hasAppeal;
        box.appealReason = appealReason || '확인 요청';
        box.needsReview = anyNeedsReview && !anyPending;

        if (anyPending) {
            box.status = 'pending';
        } else if (allCorrect) {
            box.status = 'correct';
        } else if (totalCur > 0 && totalCur < totalMax) {
            box.status = 'partial';
        } else if (totalCur === 0) {
            box.status = 'incorrect';
        } else {
            box.status = 'partial';
        }
    }

    // 💡 최상단 모범답안 & 우측 슬림 카드 동기화 렌더링
    let currentPromptImageUrl = '';
    let currentPromptPageNum = 1;
    let promptPanState = null;

    function drawSidePromptViewport() {
        const canvas = document.getElementById('sidePromptCanvas');
        const emptyEl = document.getElementById('sidePromptEmpty');
        const resetBtn = document.getElementById('btnResetPromptPan');
        if (!canvas || !promptPanState || !promptPanState.img) return;

        const st = promptPanState;
        const targetW = 430;
        const scale = targetW / st.sw;
        canvas.width = targetW;
        canvas.height = Math.round(st.sh * scale);

        const ctx = canvas.getContext('2d');
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(st.img, st.sx, st.sy, st.sw, st.sh, 0, 0, canvas.width, canvas.height);

        if (st.targetRoi && st.targetRoi.w && st.targetRoi.h) {
            ctx.save();
            ctx.strokeStyle = 'rgba(37, 99, 235, 0.55)';
            ctx.lineWidth = 1.5;
            ctx.setLineDash([4, 3]);
            ctx.strokeRect(
                (st.targetRoi.x - st.sx) * scale,
                (st.targetRoi.y - st.sy) * scale,
                st.targetRoi.w * scale,
                st.targetRoi.h * scale
            );
            ctx.restore();
        }

        if (resetBtn) {
            const moved = (Math.abs(st.sx - st.baseSx) > 2 || Math.abs(st.sy - st.baseSy) > 2);
            resetBtn.style.display = moved ? 'inline-block' : 'none';
        }

        canvas.style.display = 'block';
        if (emptyEl) emptyEl.style.display = 'none';
    }

    function resetSidePromptPan() {
        if (!promptPanState) return;
        promptPanState.sx = promptPanState.baseSx;
        promptPanState.sy = promptPanState.baseSy;
        drawSidePromptViewport();
    }

    function renderSidePromptPreview() {
        const canvas = document.getElementById('sidePromptCanvas');
        const emptyEl = document.getElementById('sidePromptEmpty');
        const zoomBtn = document.getElementById('btnZoomPrompt');
        const resetBtn = document.getElementById('btnResetPromptPan');
        if (!canvas || !emptyEl) return;

        promptPanState = null;
        if (resetBtn) resetBtn.style.display = 'none';

        if (viewMode !== 'question' || !selectedFilterKey) {
            canvas.style.display = 'none';
            emptyEl.style.display = 'block';
            emptyEl.textContent = (viewMode === 'student')
                ? '학생별 보기에서는 문항별 원문 미리보기가 숨겨집니다.'
                : '문항을 선택하면 시험지 원문이 표시됩니다.';
            if (zoomBtn) zoomBtn.style.display = 'none';
            currentPromptImageUrl = '';
            return;
        }

        const targetRoi = Array.isArray(templateRois)
            ? templateRois.find(r => {
                const rawId = String(r.id || '');
                const disp = String(r.display_num || rawId);
                const pId = disp.includes('-') ? disp.split('-')[0].trim() : rawId.split('-')[0].trim();
                return pId === String(selectedFilterKey);
            })
            : null;

        const pageNum = targetRoi ? Math.max(1, parseInt(targetRoi.page || 1, 10)) : 1;
        currentPromptPageNum = pageNum;
        const pageMeta = (Array.isArray(templatePages) && templatePages[pageNum - 1]) ? templatePages[pageNum - 1] : null;
        const imgPath = (pageMeta && pageMeta.image_path) ? pageMeta.image_path : templateImagePath;

        if (!imgPath) {
            canvas.style.display = 'none';
            emptyEl.style.display = 'block';
            emptyEl.textContent = '등록된 시험지 원문 이미지가 없습니다.';
            if (zoomBtn) zoomBtn.style.display = 'none';
            currentPromptImageUrl = '';
            return;
        }

        currentPromptImageUrl = imgPath;
        if (zoomBtn) zoomBtn.style.display = 'inline-block';

        const requestKey = `${selectedFilterKey}_${pageNum}`;
        const img = new Image();
        img.onload = () => {
            if (`${selectedFilterKey}_${currentPromptPageNum}` !== requestKey) return;
            const natW = img.naturalWidth || img.width;
            const natH = img.naturalHeight || img.height;
            if (!natW || !natH) return;

            let sx = 0, sy = 0, sw = natW, sh = Math.min(natH, Math.round(natW * 0.72));
            let anchorY = 0;
            if (targetRoi && (targetRoi.w || targetRoi.num_roi)) {
                const numRoi = targetRoi.num_roi || {};
                const anchorX = (numRoi.x !== undefined) ? numRoi.x : (targetRoi.x || 0);
                anchorY = (numRoi.y !== undefined) ? numRoi.y : (targetRoi.y || 0);
                const ansX = targetRoi.x || anchorX;
                const ansY = targetRoi.y || anchorY;
                const ansW = targetRoi.w || 220;
                const ansH = targetRoi.h || 100;

                // 2단 시험지 여부 판별 후, 현재 문항이 속한 단(좌/우) 폭으로 가로 영역 설정
                const isTwoCol = Array.isArray(templateRois) && templateRois.some(r => parseInt(r.page || 1, 10) === pageNum && ((r.num_roi && r.num_roi.x !== undefined ? r.num_roi.x : (r.x || 0)) > natW * 0.48))
                    && templateRois.some(r => parseInt(r.page || 1, 10) === pageNum && ((r.num_roi && r.num_roi.x !== undefined ? r.num_roi.x : (r.x || 0)) < natW * 0.45));

                if (isTwoCol) {
                    const isRightCol = anchorX > natW * 0.47;
                    sx = isRightCol ? Math.max(0, Math.floor(natW * 0.47)) : Math.max(0, Math.floor(anchorX - 36));
                    var maxEx = isRightCol ? Math.min(natW, Math.ceil(natW * 0.98)) : Math.min(natW, Math.ceil(natW * 0.52));
                } else {
                    sx = Math.max(0, Math.floor(Math.min(anchorX, ansX) - 40));
                    var maxEx = Math.min(natW, Math.ceil(Math.max(ansX + ansW + 120, natW * 0.94)));
                }

                // 위쪽은 문제 번호 바로 위 28px만 포함, 아래쪽은 같은 단의 다음 문항 시작 직전까지
                sy = Math.max(0, Math.floor(Math.min(anchorY, ansY) - 28));
                let nextY = natH;
                if (Array.isArray(templateRois)) {
                    templateRois.forEach(r => {
                        if (parseInt(r.page || 1, 10) !== pageNum) return;
                        const rX = (r.num_roi && r.num_roi.x !== undefined) ? r.num_roi.x : (r.x || 0);
                        const rY = (r.num_roi && r.num_roi.y !== undefined) ? r.num_roi.y : (r.y || 0);
                        if (isTwoCol) {
                            const sameCol = (anchorX > natW * 0.47) === (rX > natW * 0.47);
                            if (!sameCol) return;
                        }
                        if (rY > anchorY + 40 && rY < nextY) {
                            nextY = rY;
                        }
                    });
                }

                const defaultBottom = Math.max(ansY + ansH + 220, sy + natH * 0.24);
                const ey = Math.min(natH, Math.ceil(nextY < natH ? Math.max(ansY + ansH + 20, nextY - 14) : defaultBottom));
                sw = Math.max(240, maxEx - sx);
                sh = Math.max(160, ey - sy);
            }

            promptPanState = {
                img,
                natW,
                natH,
                baseSx: sx,
                baseSy: sy,
                sx,
                sy,
                sw,
                sh,
                pageNum,
                anchorY,
                targetRoi
            };
            drawSidePromptViewport();
        };
        img.onerror = () => {
            canvas.style.display = 'none';
            emptyEl.style.display = 'block';
            emptyEl.textContent = '시험지 원문을 불러올 수 없습니다.';
        };
        img.src = imgPath;
    }

    // 사이드 카드 마우스 드래그 패닝 + 제자리 클릭(5px 미만) 구분
    (function initSidePromptDragPan() {
        const box = document.getElementById('sidePromptBox');
        if (!box) return;

        let dragging = false;
        let moved = false;
        let startX = 0;
        let startY = 0;
        let startSx = 0;
        let startSy = 0;

        box.addEventListener('mousedown', (e) => {
            if (e.button !== 0 || !promptPanState) return;
            dragging = true;
            moved = false;
            startX = e.clientX;
            startY = e.clientY;
            startSx = promptPanState.sx;
            startSy = promptPanState.sy;
            box.classList.add('is-dragging');
            e.preventDefault();
        });

        window.addEventListener('mousemove', (e) => {
            if (!dragging || !promptPanState) return;
            const dx = e.clientX - startX;
            const dy = e.clientY - startY;
            if (!moved && Math.hypot(dx, dy) >= 5) {
                moved = true;
            }
            if (!moved) return;

            const scale = 430 / promptPanState.sw;
            const nextSx = startSx - (dx / scale);
            const nextSy = startSy - (dy / scale);
            promptPanState.sx = Math.max(0, Math.min(promptPanState.natW - promptPanState.sw, nextSx));
            promptPanState.sy = Math.max(0, Math.min(promptPanState.natH - promptPanState.sh, nextSy));
            drawSidePromptViewport();
        });

        window.addEventListener('mouseup', (e) => {
            if (!dragging) return;
            dragging = false;
            box.classList.remove('is-dragging');
            if (!moved && e.target && box.contains(e.target)) {
                openPromptLightbox();
            }
        });
    })();

    function renderPromptLightboxTabs(activePageNum) {
        const tabsEl = document.getElementById('promptLightboxPageTabs');
        if (!tabsEl) return;
        const pages = Array.isArray(templatePages) ? templatePages : [];
        if (pages.length <= 1) {
            tabsEl.style.display = 'none';
            tabsEl.innerHTML = '';
            return;
        }
        tabsEl.innerHTML = '';
        pages.forEach((p, idx) => {
            const pNum = parseInt(p.page_num || (idx + 1), 10);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `prompt-page-tab ${pNum === activePageNum ? 'active' : ''}`;
            const hasCurQ = (pNum === currentPromptPageNum && viewMode === 'question' && selectedFilterKey);
            btn.textContent = hasCurQ ? `${pNum}쪽 (${selectedFilterKey}번)` : `${pNum}쪽`;
            btn.onclick = () => openPromptLightbox(pNum);
            tabsEl.appendChild(btn);
        });
        tabsEl.style.display = 'inline-flex';
    }

    function openPromptLightbox(requestedPageNum = null) {
        if (!currentPromptImageUrl && (!Array.isArray(templatePages) || templatePages.length === 0)) return;
        const modal = document.getElementById('promptLightboxModal');
        const imgEl = document.getElementById('promptLightboxImg');
        const bodyEl = document.getElementById('promptLightboxBody');
        const titleEl = document.getElementById('promptLightboxTitle');
        if (!modal || !imgEl) return;

        const targetPage = requestedPageNum ? parseInt(requestedPageNum, 10) : currentPromptPageNum;
        const pageMeta = (Array.isArray(templatePages) && templatePages[targetPage - 1]) ? templatePages[targetPage - 1] : null;
        const imgUrl = (pageMeta && pageMeta.image_path) ? pageMeta.image_path : currentPromptImageUrl;
        if (!imgUrl) return;

        if (titleEl) {
            titleEl.textContent = (viewMode === 'question' && selectedFilterKey)
                ? `📄 ${selectedFilterKey}번 시험지 원문 (${targetPage}쪽)`
                : `📄 시험지 원문 (${targetPage}쪽)`;
        }
        renderPromptLightboxTabs(targetPage);
        modal.classList.add('open');

        imgEl.onload = () => {
            if (!bodyEl) return;
            if (targetPage === currentPromptPageNum && promptPanState && promptPanState.natH > 0) {
                const displayRatio = imgEl.clientHeight / (imgEl.naturalHeight || promptPanState.natH);
                const focusY = (promptPanState.anchorY || promptPanState.baseSy) * displayRatio;
                const targetTop = Math.max(0, Math.round(focusY - (bodyEl.clientHeight * 0.30)));
                bodyEl.scrollTop = targetTop;
            } else {
                bodyEl.scrollTop = 0;
            }
        };
        imgEl.src = imgUrl;
    }

    function closePromptLightbox() {
        const modal = document.getElementById('promptLightboxModal');
        if (modal) modal.classList.remove('open');
    }

    function updateBenchmarkBar() {
        const bar = document.getElementById('benchmarkBar');
        const sideBox = document.getElementById('sideBenchmarkBox');
        const stickyHead = document.getElementById('stickyAnswerHead');
        renderSidePromptPreview();

        if (viewMode !== 'question' || !selectedFilterKey || displayRows.length === 0) {
            if (bar) {
                bar.style.display = 'none';
                bar.innerHTML = '';
            }
            if (stickyHead) {
                stickyHead.style.display = 'none';
                stickyHead.innerHTML = '';
            }
            if (sideBox) {
                sideBox.innerHTML = `<div style="font-size:0.82rem; color:var(--text-muted);">${viewMode === 'student' ? '학생별 보기 모드입니다.' : '문항을 선택하면 기준 모범답안이 표시됩니다.'}</div>`;
            }
            return;
        }

        const sampleBox = displayRows[0];
        const pMeta = templateQuestionMeta.get(String(selectedFilterKey)) || {};
        const hasMultipleSub = sampleBox.subItems.length > 1;
        const hasPartial = sampleBox.hasPartialScore;

        let answersHtml = '';
        sampleBox.subItems.forEach(sub => {
            answersHtml += `<span class="benchmark-answer-tag"><b>[${sub.item_id}번]</b> 정답: ${escapeHtml(sub.answer)} (${sub.score}점)</span>`;
        });

        let partialBadgeHtml = '';
        if (hasMultipleSub) {
            partialBadgeHtml = hasPartial 
                ? `<span class="benchmark-badge-partial">✓ 부분점수 인정 (소문항별 채점 가능)</span>`
                : `<span class="benchmark-badge-nopartial">✕ 부분점수 불가 (All or Nothing: 만점 또는 0점)</span>`;
        }

        let criteriaHtml = '';
        const criteriaText = pMeta.criteria || (sampleBox.subItems[0] && sampleBox.subItems[0].criteria);
        if (criteriaText) {
            criteriaHtml = `<div style="width:100%; font-size:0.82rem; color:var(--text-muted); margin-top:4px; padding-top:4px; border-top:1px dashed var(--border-strong);">
                <b>💡 루브릭(채점 기준):</b> ${escapeHtml(criteriaText)}
            </div>`;
        }

        let stickyCellsHtml = '';
        sampleBox.subItems.forEach(sub => {
            stickyCellsHtml += `<div class="sticky-ans-cell" title="${escapeHtml(sub.answer)}">${hasMultipleSub ? `<b>${escapeHtml(sub.item_id)}</b> ` : ''}정답: ${escapeHtml(sub.answer)} <span style="opacity:0.75;">(${sub.score}점)</span></div>`;
        });
        if (stickyHead) {
            stickyHead.innerHTML = `<tr><th>학생 (${displayRows.length}명)</th><th><div class="sticky-ans-row">${stickyCellsHtml}</div></th><th>채점</th></tr>`;
            stickyHead.style.display = 'table-header-group';
        }

        if (sideBox) {
            sideBox.innerHTML = `
                <div class="benchmark-title" style="justify-content:space-between; width:100%;">
                    <span>📌 ${selectedFilterKey}번 모범답안</span>
                    <span style="font-size:0.8rem; color:var(--text-muted); font-weight:700;">배점 ${sampleBox.totalMaxScore}점 · ${displayRows.length}명</span>
                </div>
                <div class="benchmark-answers-group">${answersHtml}</div>
                ${partialBadgeHtml ? `<div>${partialBadgeHtml}</div>` : ''}
                ${criteriaHtml}
            `;
        }

        if (bar) {
            bar.innerHTML = `
                <div class="benchmark-info-left">
                    <div class="benchmark-title">
                        <span>📌 ${selectedFilterKey}번 기준 모범답안</span>
                        <span style="font-size:0.85rem; color:var(--text-muted); font-weight:normal;">(총 배점 ${sampleBox.totalMaxScore}점)</span>
                    </div>
                    <div class="benchmark-answers-group">${answersHtml}</div>
                    ${partialBadgeHtml}
                </div>
                <div style="display:flex; align-items:center; gap:10px;">
                    <span style="font-size:0.82rem; color:var(--text-muted); font-weight:700;">응시 인원: ${displayRows.length}명</span>
                </div>
                ${criteriaHtml}
            `;
            bar.style.display = 'flex';
        }
    }

    function updateBottomBarNav(list, currentKey) {
        const curIdx = list.indexOf(String(currentKey));
        const hasPrev = curIdx > 0;
        const hasNext = curIdx >= 0 && curIdx < list.length - 1;
        const nextKey = hasNext ? list[curIdx + 1] : null;
        const prevKey = hasPrev ? list[curIdx - 1] : null;
        const unitLabel = (viewMode === 'question') ? '번' : '';

        const sidePrev = document.getElementById('sidePrevQBtn');
        const sideNext = document.getElementById('sideNextQBtn');
        if (sidePrev) {
            sidePrev.disabled = !hasPrev;
            sidePrev.textContent = hasPrev ? `‹ ${prevKey}${unitLabel}` : '‹ 이전';
        }
        if (sideNext) {
            sideNext.disabled = !hasNext;
            sideNext.textContent = hasNext
                ? (viewMode === 'question' ? `다음 (${nextKey}번) ›` : `다음 (${nextKey}) ›`)
                : '마지막 항목';
        }

        const endCard = document.getElementById('listEndNavCard');
        const endInfo = document.getElementById('listEndNavInfo');
        const endPrev = document.getElementById('endPrevQBtn');
        const endNext = document.getElementById('endNextQBtn');
        if (endCard) {
            if (list.length > 0 && currentKey) {
                endCard.style.display = 'flex';
                if (endInfo) {
                    endInfo.textContent = (viewMode === 'question')
                        ? `${currentKey}번 문항 (${displayRows.length}명) 검수 끝`
                        : `현재 학생 (${displayRows.length}문항) 검수 끝`;
                }
                if (endPrev) {
                    endPrev.disabled = !hasPrev;
                    endPrev.textContent = hasPrev ? `‹ ${prevKey}${unitLabel}` : '‹ 이전';
                }
                if (endNext) {
                    endNext.disabled = !hasNext;
                    endNext.textContent = hasNext
                        ? (viewMode === 'question' ? `다음 문항 (${nextKey}번)으로 이동 →` : `다음 학생으로 이동 →`)
                        : '모든 문항 검수 완료';
                }
            } else {
                endCard.style.display = 'none';
            }
        }
    }

    function navigateFilter(delta) {
        if (viewMode === 'question') {
            const parentMap = new Map();
            filteredData.forEach(r => {
                const pId = String(r.parentId || '1');
                if (!parentMap.has(pId)) parentMap.set(pId, true);
            });
            const qList = Array.from(parentMap.keys()).sort((a,b) => String(a).localeCompare(String(b), undefined, { numeric: true }));
            const curIdx = qList.indexOf(String(selectedFilterKey));
            if (curIdx >= 0) {
                const nextIdx = curIdx + delta;
                if (nextIdx >= 0 && nextIdx < qList.length) {
                    selectedFilterKey = qList[nextIdx];
                    saveState();
                    refreshTabsAndView(true);
                }
            }
        } else {
            const sList = [];
            filteredData.forEach(r => {
                if (!sList.includes(r.db_id)) sList.push(r.db_id);
            });
            const curIdx = sList.indexOf(selectedFilterKey);
            if (curIdx >= 0) {
                const nextIdx = curIdx + delta;
                if (nextIdx >= 0 && nextIdx < sList.length) {
                    selectedFilterKey = sList[nextIdx];
                    saveState();
                    refreshTabsAndView(true);
                }
            }
        }
    }

    function refreshTabsAndView(resetFocus = false) {
        const container = document.getElementById('subTabsContainer');
        container.innerHTML = '';

        const btnQ = document.getElementById('btnModeQ');
        const btnS = document.getElementById('btnModeS');
        if (btnQ) btnQ.classList.toggle('active', viewMode === 'question');
        if (btnS) btnS.classList.toggle('active', viewMode === 'student');
        
        if (filteredData.length === 0) {
            displayRows = [];
            updateBottomBarNav([], null);
            try { updateBenchmarkBar(); } catch (e) { console.error('updateBenchmarkBar error:', e); }
            renderTable();
            return;
        }

        let navKeyList = [];

        if (viewMode === 'question') {
            const parentMap = new Map();
            filteredData.forEach(r => {
                const pId = String(r.parentId || '1');
                if (!parentMap.has(pId)) {
                    parentMap.set(pId, {
                        parentId: pId,
                        type: r.type,
                        criteria: r.criteria || '',
                        subItems: new Set()
                    });
                }
                const pObj = parentMap.get(pId);
                if (r.sub_id !== null && r.sub_id !== undefined && r.sub_id !== '') {
                    pObj.subItems.add(String(r.item_id));
                }
                if (!pObj.criteria && r.criteria) {
                    pObj.criteria = r.criteria;
                }
            });

            const questions = Array.from(parentMap.values());
            questions.sort((a,b) => String(a.parentId).localeCompare(String(b.parentId), undefined, { numeric: true }));

            if (selectedFilterKey && !questions.some(q => q.parentId === selectedFilterKey)) {
                selectedFilterKey = null;
            }
            if (!selectedFilterKey && questions.length > 0) {
                selectedFilterKey = questions[0].parentId;
            }

            questions.forEach(q => {
                const btn = document.createElement('button');
                const isActive = (q.parentId === selectedFilterKey);
                btn.className = `sub-tab-pill ${isActive ? 'active' : ''}`;
                btn.id = `tab-item-${q.parentId}`;
                
                let typeName = '객관식';
                let dotHtml = '';
                
                if (q.subItems.size > 1) {
                    typeName = `소문항 ${q.subItems.size}개`;
                    dotHtml = `<span class="type-dot-multi" title="${typeName}"><span></span><span></span></span>`;
                } else if (q.type === 'subjective') {
                    typeName = '주관식';
                    dotHtml = `<span class="type-dot subjective" title="${typeName}"></span>`;
                } else if (q.type === 'short_answer') {
                    typeName = '단답형';
                    dotHtml = `<span class="type-dot short_answer" title="${typeName}"></span>`;
                } else if (q.type === 'matching_line') {
                    typeName = '선잇기';
                    dotHtml = `<span class="type-dot matching_line" title="${typeName}"></span>`;
                } else {
                    dotHtml = `<span class="type-dot objective" title="${typeName}"></span>`;
                }

                btn.title = `${q.parentId}번 (${typeName})`;
                btn.innerHTML = `<span class="pill-num">${q.parentId}번</span>${dotHtml}`;
                btn.onclick = () => { 
                    selectedFilterKey = q.parentId; 
                    saveState(); 
                    refreshTabsAndView(true); 
                };
                container.appendChild(btn);
            });

            navKeyList = questions.map(q => String(q.parentId));

            // 문제 박스 단위 그룹핑 (학생별로 1개 행)
            if (selectedFilterKey) {
                const studentGroupMap = new Map();
                const matchingItems = filteredData.filter(r => String(r.parentId) === String(selectedFilterKey));
                const pMeta = templateQuestionMeta.get(String(selectedFilterKey));
                const questionHasPartial = pMeta ? pMeta.has_partial_score : false;
                
                matchingItems.forEach(item => {
                    if (!studentGroupMap.has(item.db_id)) {
                        studentGroupMap.set(item.db_id, {
                            db_id: item.db_id,
                            student_id: item.student_id,
                            studentName: item.studentName,
                            parentId: selectedFilterKey,
                            hasPartialScore: questionHasPartial || item.has_partial_score,
                            subItems: [],
                            activeSubIndex: -1 // 기본값: 학생 전체 포커스
                        });
                    }
                    studentGroupMap.get(item.db_id).subItems.push(item);
                });

                displayRows = Array.from(studentGroupMap.values());
                displayRows.forEach(box => {
                    box.subItems.sort((a,b) => String(a.item_id).localeCompare(String(b.item_id), undefined, {numeric: true}));
                    updateBoxSummary(box);
                });
                displayRows.sort((a,b) => a.db_id - b.db_id);
            } else {
                displayRows = [];
            }

        } else {
            // 학생별 보기 모드
            const students = [];
            filteredData.forEach(r => {
                if (!students.some(s => s.db_id === r.db_id)) {
                    students.push({ db_id: r.db_id, studentName: r.studentName });
                }
            });

            if (selectedFilterKey && !students.some(s => s.db_id === selectedFilterKey)) {
                selectedFilterKey = null;
            }

            students.forEach(s => {
                const btn = document.createElement('button');
                const isActive = (s.db_id === selectedFilterKey);
                btn.className = `sub-tab-pill student-pill ${isActive ? 'active' : ''}`;
                btn.id = `tab-item-${s.db_id}`;
                btn.title = s.studentName;
                btn.innerHTML = `<span class="pill-num">${escapeHtml(s.studentName)}</span>`;
                btn.onclick = () => { selectedFilterKey = s.db_id; saveState(); refreshTabsAndView(true); };
                container.appendChild(btn);
            });

            navKeyList = students.map(s => s.db_id);

            if (selectedFilterKey) {
                const parentGroupMap = new Map();
                const studentItems = filteredData.filter(r => r.db_id === selectedFilterKey);

                studentItems.forEach(item => {
                    const pId = String(item.parentId);
                    const pMeta = templateQuestionMeta.get(pId);
                    const questionHasPartial = pMeta ? pMeta.has_partial_score : false;

                    if (!parentGroupMap.has(pId)) {
                        parentGroupMap.set(pId, {
                            db_id: item.db_id,
                            student_id: item.student_id,
                            studentName: item.studentName,
                            parentId: pId,
                            hasPartialScore: questionHasPartial || item.has_partial_score,
                            subItems: [],
                            activeSubIndex: -1
                        });
                    }
                    parentGroupMap.get(pId).subItems.push(item);
                });

                displayRows = Array.from(parentGroupMap.values());
                displayRows.forEach(box => {
                    box.subItems.sort((a,b) => String(a.item_id).localeCompare(String(b.item_id), undefined, {numeric: true}));
                    updateBoxSummary(box);
                });
                displayRows.sort((a,b) => String(a.parentId).localeCompare(String(b.parentId), undefined, { numeric: true }));
            } else {
                displayRows = [];
            }
        }

        updateBottomBarNav(navKeyList, selectedFilterKey);
        try { updateBenchmarkBar(); } catch (e) { console.error('updateBenchmarkBar error:', e); }
        renderTable();
        
        // 활성 탭 자동 중앙 스크롤
        const activeTabEl = document.getElementById(`tab-item-${selectedFilterKey}`);
        if (activeTabEl) {
            activeTabEl.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
        }

        // 이동 시 항상 학생 단위(Level 1: 'box')로 최우선 포커스!
        if (resetFocus && displayRows.length > 0) setFocus(0, 'box');
        else if (displayRows.length === 0) setFocus(-1, 'box');
    }

    function updateShortcutGuide() {
        const textEl = document.getElementById('shortcutKeyText');
        if (!textEl) return;

        if (focusLevel === 'sub') {
            textEl.innerHTML = `
                ⌨️ <b>소문항:</b> 
                <span style="color:var(--success); font-weight:700;">[1] O</span> | 
                <span style="color:var(--danger); font-weight:700;">[2] X</span> | 
                <span style="color:var(--warning); font-weight:700;">[3] △</span> | 
                <span style="color:var(--primary); font-weight:700;">[Tab] 다음</span> | 
                <span>[Esc] 복귀</span>
            `;
        } else {
            textEl.innerHTML = `
                ⌨️ <b>단축키:</b> 
                <span style="color:var(--success); font-weight:700;">[1] 만점</span> | 
                <span style="color:var(--danger); font-weight:700;">[2] 오답</span> | 
                <span style="color:var(--primary); font-weight:700;">[Tab] 소문항</span> | 
                <span>[↑/↓] 학생</span> | 
                <span>[Backspace] 취소</span>
            `;
        }
    }

    function renderTable() {
        const tbody = document.getElementById('studentList');
        tbody.innerHTML = '';

        if (displayRows.length === 0) {
            const msg = selectedFilterKey ? '조건에 맞는 데이터가 없습니다.' : '👆 상단의 탭(문항 또는 학생)을 먼저 선택해주세요.';
            tbody.innerHTML = `<tr id="emptyRow"><td colspan="3" class="empty-msg">${msg}</td></tr>`;
            return;
        }

        displayRows.forEach((box, index) => {
            const tr = document.createElement('tr');
            tr.id = `row-${index}`;
            tr.className = box.needsReview ? `${box.status} needs-review` : box.status; 
            
            const isCurrent = (index === currentRowIndex);
            if (isCurrent) {
                if (focusLevel === 'box') {
                    tr.classList.add('focused-box');
                } else {
                    tr.classList.add('focused-sub');
                }
            }
            if (isPartialMode && isCurrent) tr.classList.add('partial-mode');

            const hasMultipleSub = box.subItems.length > 1;
            const curSubIdx = (box.activeSubIndex >= 0) ? box.activeSubIndex : 0;
            const activeSub = box.subItems[curSubIdx] || box.subItems[0] || {};

            // 좌측 열: 학생 정보 및 대문항 총점/상태
            let leftHeaderTitle = '';
            if (viewMode === 'question') {
                const subBadge = hasMultipleSub ? `<span style="font-size:0.8em; color:#7c3aed; font-weight:700;">(소문항 ${box.subItems.length}개)</span>` : '';
                leftHeaderTitle = `<div>${escapeHtml(box.studentName)} ${subBadge}</div>`;
            } else {
                const subBadge = hasMultipleSub ? `<span style="font-size:0.8em; color:#7c3aed; font-weight:700;">(소문항 ${box.subItems.length}개)</span>` : '';
                leftHeaderTitle = `<div>${box.parentId}번 ${subBadge}</div>`;
            }

            let boxStatusBadge = '';
            if (box.status === 'incorrect' && box.needsReview) {
                boxStatusBadge = `<span class="badge-status badge-review">⚠️ 확인 필요</span>`;
            } else if (box.status === 'partial') {
                boxStatusBadge = `<span class="badge-status badge-partial">△ 부분 (${box.totalCurrentScore}점)</span>`
                    + (box.needsReview ? ` <span class="badge-status badge-review">⚠️ 확인 필요</span>` : '');
            } else if (box.status !== 'correct' && box.status !== 'incorrect') {
                boxStatusBadge = `<span class="badge-status badge-pending">⏳ 검수대기</span>`;
            }

            let appealHtml = '';
            if (box.hasAppeal) {
                appealHtml = `<div style="margin-top:3px;"><span class="badge-appeal">🙋 "${escapeHtml(box.appealReason)}"</span></div>`;
            }

            // 중앙 열: 박스 겹치기를 완전히 제거하고 크롭 이미지를 큼직하게 극대화한 플랫 뷰
            let subItemsCardsHtml = `<div class="sub-items-row">`;
            box.subItems.forEach((sub, subIdx) => {
                const isSubActive = (isCurrent && focusLevel === 'sub' && box.activeSubIndex === subIdx);
                // 소문항 번호 태그는 상단 고정 헤더(#stickyAnswerHead)가 열 위치로 안내하므로 제거
                const tagLabelHtml = '';

                // 소문항 개별 상태 뱃지: 중복 제거 (AI 판독 중·확인 필요 예외만 표시)
                let statusBadgeHtml = '';
                if (sub.isAiPending) {
                    statusBadgeHtml = `<span class="badge-status badge-pending sub-status-overlay" style="color:var(--primary);">AI 판독 중</span>`;
                } else if (sub.status === 'incorrect' && sub.needsReview) {
                    statusBadgeHtml = `<span class="badge-status badge-review sub-status-overlay">확인 필요</span>`;
                }

                // AI 인식값 (세로 공간 0px 소모! 우측 하단 플로팅 오버레이 칩)
                let aiOverlayHtml = '';
                if (sub.type === 'matching_line') {
                    const pairsText = escapeHtml(sub.rawText || '미인식');
                    aiOverlayHtml = `<div class="ai-recognition-overlay"><span>선잇기: <b>${pairsText}</b></span></div>`;
                } else if (sub.type !== 'subjective' && sub.type !== 'essay') {
                    if (sub.isAiPending) {
                        aiOverlayHtml = `<div class="ai-recognition-overlay"><span>🤖 AI 채점 중...</span></div>`;
                    } else if (sub.rawText) {
                        const isMatch = (sub.status === 'correct');
                        const isReview = (sub.status === 'incorrect' && sub.needsReview);
                        const isMismatch = (sub.status === 'incorrect' && !isReview);
                        const overlayClass = isMatch ? 'is-correct' : (isReview ? 'is-review' : (isMismatch ? 'is-incorrect' : ''));
                        const resText = isMatch ? '일치' : (isReview ? '유사' : (isMismatch ? '불일치' : ''));
                        aiOverlayHtml = `
                            <div class="ai-recognition-overlay ${overlayClass}">
                                <span><b>${escapeHtml(sub.rawText)}</b></span>
                                ${resText ? `<span style="font-size:0.75em; opacity:0.9;">(${resText})</span>` : ''}
                            </div>
                        `;
                    } else if (sub.isUnread) {
                        aiOverlayHtml = `<div class="ai-recognition-overlay is-incorrect"><span>⚠️ 미기재/판독불가</span></div>`;
                    }
                }

                const hasCropImg = Boolean(sub.crop_image_url && String(sub.crop_image_url).trim() !== '');
                const expandBtnsHtml = hasCropImg ? `
                        <div class="expand-btn expand-top" onclick="expandSubImage(${index}, ${subIdx}, 'top', event)" title="Shift+↑ 확장"></div>
                        <div class="expand-btn expand-bottom" onclick="expandSubImage(${index}, ${subIdx}, 'bottom', event)" title="Shift+↓ 확장"></div>
                        <div class="expand-btn expand-left" onclick="expandSubImage(${index}, ${subIdx}, 'left', event)" title="Shift+← 확장"></div>
                        <div class="expand-btn expand-right" onclick="expandSubImage(${index}, ${subIdx}, 'right', event)" title="Shift+→ 확장"></div>
                ` : '';
                const cropBodyHtml = hasCropImg
                    ? `<img src="${escapeHtml(sub.crop_image_url)}" class="crop-img-large" id="cropImg-${index}-${subIdx}" alt="${escapeHtml(sub.item_id)} 답안 크롭">`
                    : `<div style="font-size:0.78rem; color:var(--text-muted); text-align:center; padding:10px 12px; line-height:1.4;">📄 드라이브 원본 이미지 없음<br><span style="font-size:0.72rem; color:var(--text-muted);">(시트 채점 기록 유지됨)</span></div>`;

                subItemsCardsHtml += `
                    <div class="sub-crop-pane ${isSubActive ? 'active' : ''}" onclick="handleSubCardClick(${index}, ${subIdx}, event)">
                        ${tagLabelHtml}
                        ${statusBadgeHtml}
                        ${expandBtnsHtml}
                        ${cropBodyHtml}
                        ${aiOverlayHtml}
                    </div>
                `;
            });
            subItemsCardsHtml += `</div>`;

            // 우측 열: 포커스 상태(학생 전체 vs 소문항 개별)에 따른 맞춤형 채점 컨트롤
            let actionControlHtml = '';
            
            if (!isCurrent || focusLevel === 'box') {
                // [Level 1: 학생 전체 포커스] 1타 일괄 채점
                let tabDrillBtnHtml = '';
                if (hasMultipleSub && box.hasPartialScore) {
                    tabDrillBtnHtml = `
                        <div style="margin-top:4px;">
                            <button type="button" class="btn-tab-drill-compact" onclick="enterSubFocus(${index}, 0, event)">
                                🔍 <b>[Tab]</b> 소문항 개별
                            </button>
                        </div>
                    `;
                }

                actionControlHtml = `
                    <div class="score-btn-group">
                        <button class="score-btn btn-o" onclick="markAllSubScores(${index}, 'correct', event)"><b>[1]</b> 만점 (${box.totalMaxScore}점)</button>
                        <button class="score-btn btn-x" onclick="markAllSubScores(${index}, 'incorrect', event)"><b>[2]</b> 오답 (0점)</button>
                    </div>
                    ${tabDrillBtnHtml}
                `;
            } else {
                // [Level 2: 소문항 개별 포커스 (Tab 진입 상태)]
                let presetBtnsHtml = '';
                if (activeSub.score > 1) {
                    const step = activeSub.score >= 5 ? 1.0 : (activeSub.score >= 3 ? 1.0 : 0.5);
                    const presetList = [];
                    for (let ps = activeSub.score - step; ps > 0; ps -= step) {
                        presetList.push(Math.round(ps * 10) / 10);
                    }
                    presetBtnsHtml = `<div style="margin-top:4px; display:flex; gap:3px; justify-content:center; flex-wrap:wrap;">` + presetList.map(ps => 
                        `<button type="button" class="preset-score-btn" onclick="savePartialScore(${index}, ${activeSub.score}, ${ps}, event)" title="${ps}점 즉시 부여">${ps}점</button>`
                    ).join('') + `</div>`;
                }

                actionControlHtml = `
                    <div style="font-size:0.8rem; font-weight:800; color:var(--primary); margin-bottom:3px;">
                        🎯 <b>[${activeSub.item_id}번]</b> 채점 중 
                        <span style="font-size:0.72rem; color:var(--text-muted); font-weight:normal;">(Tab: 다음)</span>
                    </div>
                    <div class="score-btn-group">
                        <button class="score-btn btn-o" onclick="markSubScore(${index}, ${curSubIdx}, ${activeSub.score}, 'correct', event)"><b>[1]</b> O (${activeSub.score})</button>
                        <button class="score-btn btn-x" onclick="markSubScore(${index}, ${curSubIdx}, 0, 'incorrect', event)"><b>[2]</b> X (0)</button>
                        <button class="score-btn btn-p" onclick="enterPartialMode(${index}, ${curSubIdx}, event)"><b>[3]</b> △</button>
                    </div>
                    <div style="margin-top:3px;">
                        <button type="button" class="btn-sub-exit" onclick="exitSubFocus(${index}, event)">
                            ↩ [Esc] 복귀
                        </button>
                    </div>

                    <div class="partial-input-wrapper">
                        <div>
                            <input type="number" class="partial-input" id="partialInput-${index}" 
                                   min="0" max="${activeSub.score}" step="0.5" 
                                   value="${activeSub.currentScore !== null ? activeSub.currentScore : Math.floor(activeSub.score/2)}">
                            <span style="font-weight:bold; font-size:0.85rem;"> / ${activeSub.score}점</span>
                        </div>
                        ${presetBtnsHtml}
                    </div>
                `;
            }

            tr.onclick = (e) => {
                if (e.target.tagName !== 'BUTTON' && e.target.tagName !== 'INPUT' && !e.target.classList.contains('expand-btn') && !e.target.closest('.sub-item-card')) {
                    setFocus(index, 'box');
                }
            };

            tr.innerHTML = `
                <td>
                    <div style="font-size:0.96rem; font-weight:800; color:var(--gray-900);">${leftHeaderTitle}</div>
                    <div class="box-score-summary" style="font-size:0.82rem; color:var(--text-muted); margin:2px 0;">
                        <b>${box.totalCurrentScore}</b> / ${box.totalMaxScore}점
                    </div>
                    <div>${boxStatusBadge}</div>
                    ${appealHtml}
                </td>
                <td>
                    ${subItemsCardsHtml}
                </td>
                <td>
                    ${actionControlHtml}
                </td>
            `;
            tbody.appendChild(tr);
        });
    }

    // 포커스 카드 스마트 자동 스크롤 함수 (상단 고정 헤더 가림 방지)
    function scrollToFocusedRow(targetRow) {
        if (!targetRow) return;
        requestAnimationFrame(() => {
            const rect = targetRow.getBoundingClientRect();
            const safeBottomMargin = 32;
            const bottomCutoff = window.innerHeight - safeBottomMargin;

            const stickyHeader = document.querySelector('.sticky-header-panel');
            const topOffset = stickyHeader ? (stickyHeader.getBoundingClientRect().bottom + 14) : 90;

            if (rect.bottom > bottomCutoff) {
                // 카드가 화면 하단 바에 가려지거나 너무 아래에 위치한 경우: 화면을 아래로 스크롤하여 카드를 위로 올림
                const scrollNeeded = rect.bottom - bottomCutoff;
                if (rect.height > (bottomCutoff - topOffset)) {
                    // 카드의 전체 높이가 가용 화면 높이보다 큰 경우 상단을 고정 헤더 바로 아래에 정렬
                    const topScroll = rect.top - topOffset;
                    window.scrollBy({ top: topScroll, behavior: 'smooth' });
                } else {
                    window.scrollBy({ top: scrollNeeded, behavior: 'smooth' });
                }
            } else if (rect.top < topOffset) {
                // 카드가 상단 고정 헤더에 가려지는 경우: 화면을 위로 스크롤하여 카드를 아래로 내림
                const scrollNeeded = rect.top - topOffset;
                window.scrollBy({ top: scrollNeeded, behavior: 'smooth' });
            }
        });
    }

    // 포커스 제어 함수 (이동 시 항상 학생 전체 L1 'box'로 시작)
    function setFocus(boxIndex, level = 'box', subIdx = 0) {
        if (boxIndex < 0 || boxIndex >= displayRows.length) {
            currentRowIndex = -1;
            focusLevel = 'box';
            renderTable();
            updateShortcutGuide();
            return;
        }
        currentRowIndex = boxIndex;
        focusLevel = level;
        if (displayRows[boxIndex]) {
            displayRows[boxIndex].activeSubIndex = (level === 'sub') ? subIdx : -1;
        }
        isPartialMode = false;
        renderTable();
        updateShortcutGuide();
        
        const targetRow = document.getElementById(`row-${boxIndex}`);
        if (targetRow) scrollToFocusedRow(targetRow);
    }

    // 소문항 모드로 진입 (Tab 키 또는 버튼 클릭)
    function enterSubFocus(boxIndex, subIdx = 0, e = null) {
        if (e) e.stopPropagation();
        const box = displayRows[boxIndex];
        if (!box) return;

        // 부분점수 인정 여부 검증 (미인정 시 진입 차단)
        if (!box.hasPartialScore) {
            showToast('⚠️ 이 문항은 부분 점수가 인정되지 않아 소문항 개별 채점이 불가능합니다. (All or Nothing)');
            return;
        }

        setFocus(boxIndex, 'sub', subIdx);
    }

    // 학생 전체 모드로 복귀 (Esc 키 또는 복귀 버튼)
    function exitSubFocus(boxIndex, e = null) {
        if (e) e.stopPropagation();
        setFocus(boxIndex, 'box');
    }

    // 소문항 카드 직접 클릭 시 처리
    function handleSubCardClick(boxIndex, subIdx, e) {
        if (e) e.stopPropagation();
        const box = displayRows[boxIndex];
        if (!box) return;

        if (!box.hasPartialScore) {
            showToast('⚠️ 이 문항은 부분 점수가 인정되지 않습니다. (문항 전체 정/오답만 가능)');
            setFocus(boxIndex, 'box');
            return;
        }

        setFocus(boxIndex, 'sub', subIdx);
    }

    // [핵심] 학생 전체(대문항 전체) 일괄 채점 함수 (1타 처리 후 즉시 다음 학생 이동)
    function markAllSubScores(boxIndex, targetStatus, e = null) {
        if (e) e.stopPropagation();
        const box = displayRows[boxIndex];
        if (!box) return;

        const isCorrect = (targetStatus === 'correct');
        const isIncorrect = (targetStatus === 'incorrect');
        const isPending = (targetStatus === 'pending');

        const savePromises = [];

        box.subItems.forEach(sub => {
            if (isCorrect) {
                sub.currentScore = sub.score;
                sub.status = 'correct';
                sub.statusCode = 1;
            } else if (isIncorrect) {
                sub.currentScore = 0;
                sub.status = 'incorrect';
                sub.statusCode = 0;
            } else {
                sub.currentScore = 0;
                sub.status = 'pending';
                sub.statusCode = -1;
            }
            sub.appeal = false;
            sub.isManuallyEdited = true;
            sub.needsReview = false;

            // rawRowsData 원본 동기화
            const rawIdx = rawRowsData.findIndex(r => r.db_id === box.db_id && r.item_id === sub.item_id);
            if (rawIdx >= 0) {
                rawRowsData[rawIdx].currentScore = sub.currentScore;
                rawRowsData[rawIdx].status = sub.status;
                rawRowsData[rawIdx].statusCode = sub.statusCode;
                rawRowsData[rawIdx].appeal = false;
                rawRowsData[rawIdx].isManuallyEdited = true;
                rawRowsData[rawIdx].needsReview = false;
            }

            // DB 저장 API 호출
            savePromises.push(
                fetch('/api/grading/save_score.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        db_id: box.db_id,
                        item_id: sub.item_id,
                        score: sub.currentScore,
                        status: sub.statusCode
                    })
                }).then(res => res.json())
            );
        });

        updateBoxSummary(box);
        updateNeedsReviewBadge();

        // 일괄 채점 완료 후 즉시 다음 학생의 L1(학생 전체 포커스)으로 자동 이동!
        if (boxIndex + 1 < displayRows.length) {
            setFocus(boxIndex + 1, 'box');
        } else {
            renderTable();
        }

        Promise.all(savePromises).then(results => {
            const hasError = results.some(r => !r || !r.success);
            if (hasError) console.error('일부 점수 저장 실패');
        });
    }

    // 소문항 개별 채점 함수
    function markSubScore(boxIndex, subIdx, score, forceStatus = null, e = null) {
        if (e) e.stopPropagation();
        const box = displayRows[boxIndex];
        if (!box || !box.subItems[subIdx]) return;
        const sub = box.subItems[subIdx];

        sub.currentScore = score;
        sub.appeal = false;
        sub.isManuallyEdited = true;
        sub.needsReview = false;
        
        if (forceStatus) {
            sub.status = forceStatus;
            sub.statusCode = (forceStatus === 'correct') ? 1 : ((forceStatus === 'incorrect') ? 0 : ((forceStatus === 'pending') ? -1 : 2));
        } else {
            if (score === sub.score) { sub.status = 'correct'; sub.statusCode = 1; }
            else if (score === 0) { sub.status = 'incorrect'; sub.statusCode = 0; }
            else { sub.status = 'partial'; sub.statusCode = 2; }
        }

        updateBoxSummary(box);
        updateNeedsReviewBadge();

        // rawRowsData 원본 동기화
        const rawIdx = rawRowsData.findIndex(r => r.db_id === box.db_id && r.item_id === sub.item_id);
        if (rawIdx >= 0) {
            rawRowsData[rawIdx].currentScore = score;
            rawRowsData[rawIdx].status = sub.status;
            rawRowsData[rawIdx].statusCode = sub.statusCode;
            rawRowsData[rawIdx].appeal = false;
            rawRowsData[rawIdx].isManuallyEdited = true;
            rawRowsData[rawIdx].needsReview = false;
        }

        // DB 저장 비동기 호출
        fetch('/api/grading/save_score.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                db_id: box.db_id,
                item_id: sub.item_id,
                score: score,
                status: sub.statusCode
            })
        }).then(res => res.json()).then(res => {
            if (!res.success) console.error('점수 저장 실패:', res.error);
        });

        // 소문항 개별 채점 후 포커스 이동 규칙:
        // 1) 아직 소문항이 남아있으면 다음 소문항으로 포커스
        // 2) 마지막 소문항 채점이 완료되면 해당 학생 완료 -> 다음 학생의 L1(학생 전체)으로 자동 이동!
        if (subIdx + 1 < box.subItems.length) {
            setFocus(boxIndex, 'sub', subIdx + 1);
        } else {
            if (boxIndex + 1 < displayRows.length) {
                setFocus(boxIndex + 1, 'box');
            } else {
                focusLevel = 'box';
                renderTable();
                updateShortcutGuide();
            }
        }
    }

    function enterPartialMode(boxIndex, subIdx, e = null) {
        if (e) e.stopPropagation();
        if (currentRowIndex !== boxIndex || focusLevel !== 'sub' || displayRows[boxIndex].activeSubIndex !== subIdx) {
            setFocus(boxIndex, 'sub', subIdx);
        }
        isPartialMode = true;
        renderTable();
        setTimeout(() => {
            const inputEl = document.getElementById(`partialInput-${boxIndex}`);
            if (inputEl) { inputEl.focus(); inputEl.select(); }
        }, 50);
    }

    function savePartialScore(boxIndex, maxScore, score, e = null) {
        if (e) e.stopPropagation();
        if (isNaN(score) || score < 0) score = 0;
        const box = displayRows[boxIndex];
        const subIdx = box && box.activeSubIndex >= 0 ? box.activeSubIndex : 0;
        markSubScore(boxIndex, subIdx, score, 'partial');
    }

    // 전역 키보드 인터랙션 제어
    document.addEventListener('keydown', (e) => {
        if (currentRowIndex < 0 || displayRows.length === 0) return;
        const box = displayRows[currentRowIndex];
        if (!box) return;

        const curSubIdx = box.activeSubIndex >= 0 ? box.activeSubIndex : 0;
        const sub = box.subItems[curSubIdx] || box.subItems[0];

        // 1. Tab 키: 포커스 계층 전환 및 소문항 이동
        if (e.key === 'Tab') {
            e.preventDefault();
            
            if (focusLevel === 'box') {
                // 학생 전체 포커스 상태에서 Tab 누름:
                // 소문항이 2개 이상이고 부분점수가 인정되는 문항일 때만 소문항 개별 모드로 진입!
                if (box.subItems.length > 1) {
                    if (box.hasPartialScore) {
                        enterSubFocus(currentRowIndex, 0);
                    } else {
                        showToast('⚠️ 이 문항은 부분 점수가 인정되지 않아 소문항 개별 채점을 할 수 없습니다. (All or Nothing)');
                    }
                }
            } else {
                // 이미 소문항 포커스 상태에서 Tab 누름:
                if (e.shiftKey) {
                    if (box.activeSubIndex > 0) {
                        box.activeSubIndex--;
                        renderTable();
                    } else {
                        // 첫 번째 소문항에서 Shift+Tab 시 학생 전체 포커스로 복귀
                        exitSubFocus(currentRowIndex);
                    }
                } else {
                    box.activeSubIndex = (box.activeSubIndex + 1) % box.subItems.length;
                    renderTable();
                }
            }
            return;
        }

        // 2. Escape 키: 소문항 모드 탈출 후 학생 전체 포커스로 복귀
        if (e.key === 'Escape') {
            const lbModal = document.getElementById('promptLightboxModal');
            if (lbModal && lbModal.classList.contains('open')) {
                closePromptLightbox();
                return;
            }
            if (isPartialMode) {
                isPartialMode = false;
                renderTable();
                return;
            }
            if (focusLevel === 'sub') {
                exitSubFocus(currentRowIndex);
                return;
            }
        }

        // 3. Shift + 방향키: 현재 포커스된 소문항 크롭 이미지 동적 확장
        if (e.shiftKey) {
            if (e.key === 'ArrowUp') { e.preventDefault(); expandSubImage(currentRowIndex, curSubIdx, 'top'); }
            if (e.key === 'ArrowDown') { e.preventDefault(); expandSubImage(currentRowIndex, curSubIdx, 'bottom'); }
            if (e.key === 'ArrowLeft') { e.preventDefault(); expandSubImage(currentRowIndex, curSubIdx, 'left'); }
            if (e.key === 'ArrowRight') { e.preventDefault(); expandSubImage(currentRowIndex, curSubIdx, 'right'); }
            return;
        }

        // 4. 부분점수 수치 입력 모드
        if (isPartialMode) {
            const inputEl = document.getElementById(`partialInput-${currentRowIndex}`);
            if (e.key === 'Enter') {
                e.preventDefault();
                savePartialScore(currentRowIndex, sub.score, parseFloat(inputEl.value));
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                inputEl.value = Math.min(sub.score, (parseFloat(inputEl.value) || 0) + 0.5);
            } else if (e.key === 'ArrowDown') {
                e.preventDefault();
                inputEl.value = Math.max(0, (parseFloat(inputEl.value) || 0) - 0.5);
            }
            return;
        }

        // 5. 문항 간 이동 단축키 [ / ] 또는 PageUp / PageDown
        if (!isPartialMode) {
            if (e.key === '[' || e.key === 'PageUp') {
                e.preventDefault();
                navigateFilter(-1);
                return;
            }
            if (e.key === ']' || e.key === 'PageDown') {
                e.preventDefault();
                navigateFilter(1);
                return;
            }
        }

        // 6. 메인 단축키 [1], [2], [3], [ArrowUp], [ArrowDown], [Backspace]
        switch (e.key) {
            case '1':
                e.preventDefault();
                if (focusLevel === 'box') {
                    // 학생 전체 포커스: 1타 일괄 만점 처리 후 다음 학생 이동
                    markAllSubScores(currentRowIndex, 'correct');
                } else {
                    // 소문항 포커스: 해당 소문항 만점 처리
                    markSubScore(currentRowIndex, box.activeSubIndex, sub.score, 'correct');
                }
                break;

            case '2':
                e.preventDefault();
                if (focusLevel === 'box') {
                    // 학생 전체 포커스: 1타 일괄 0점 처리 후 다음 학생 이동
                    markAllSubScores(currentRowIndex, 'incorrect');
                } else {
                    // 소문항 포커스: 해당 소문항 0점 처리
                    markSubScore(currentRowIndex, box.activeSubIndex, 0, 'incorrect');
                }
                break;

            case '3':
                e.preventDefault();
                if (focusLevel === 'box') {
                    if (box.subItems.length > 1) {
                        if (box.hasPartialScore) {
                            enterSubFocus(currentRowIndex, 0);
                            enterPartialMode(currentRowIndex, 0);
                        } else {
                            showToast('⚠️ 이 문항은 부분 점수가 인정되지 않습니다.');
                        }
                    } else {
                        enterPartialMode(currentRowIndex, 0);
                    }
                } else {
                    enterPartialMode(currentRowIndex, box.activeSubIndex);
                }
                break;

            case 'ArrowDown':
                e.preventDefault(); 
                // 학생 간 이동 시 항상 학생 단위(Level 1: 'box')로 최우선 포커스!
                if (currentRowIndex + 1 < displayRows.length) {
                    setFocus(currentRowIndex + 1, 'box');
                }
                break;

            case 'ArrowUp':
                e.preventDefault(); 
                // 학생 간 이동 시 항상 학생 단위(Level 1: 'box')로 최우선 포커스!
                if (currentRowIndex > 0) {
                    setFocus(currentRowIndex - 1, 'box');
                }
                break;

            case 'Backspace':
                e.preventDefault();
                if (focusLevel === 'sub') {
                    if (box.activeSubIndex > 0) {
                        markSubScore(currentRowIndex, box.activeSubIndex - 1, 0, 'pending');
                        setFocus(currentRowIndex, 'sub', box.activeSubIndex - 1);
                    } else {
                        exitSubFocus(currentRowIndex);
                    }
                } else {
                    if (currentRowIndex > 0) {
                        markAllSubScores(currentRowIndex - 1, 'pending');
                        setFocus(currentRowIndex - 1, 'box');
                    }
                }
                break;
        }
    });

    function expandSubImage(boxIndex, subIdx, direction, e) {
        if (e) e.stopPropagation();
        const box = displayRows[boxIndex];
        if (!box || !box.subItems[subIdx]) return;
        const sub = box.subItems[subIdx];
        if (!sub.crop_image_url || String(sub.crop_image_url).trim() === '') {
            showToast('⚠️ 원본 이미지가 없어 크롭을 확장할 수 없습니다.');
            return;
        }

        const imgEl = document.getElementById(`cropImg-${boxIndex}-${subIdx}`);
        if (imgEl) imgEl.style.opacity = '0.5';

        fetch('/api/grading/expand_crop.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                db_id: box.db_id,
                item_id: sub.item_id,
                direction: direction
            })
        })
            .then(res => res.json())
            .then(data => {
                if (imgEl) imgEl.style.opacity = '1';
                if (data.success && data.new_image_base64) {
                    if (imgEl) imgEl.src = data.new_image_base64;
                    sub.crop_image_url = data.new_image_base64;
                    const rawIdx = rawRowsData.findIndex(r => r.db_id === box.db_id && r.item_id === sub.item_id);
                    if (rawIdx >= 0) rawRowsData[rawIdx].crop_image_url = data.new_image_base64;
                } else {
                    showToast('⚠️ 이미지를 확장할 수 없습니다: ' + (data.error || '원본 파일 없음'));
                }
            })
            .catch(() => { if (imgEl) imgEl.style.opacity = '1'; });
    }

    function toggleAnswerVisibility() {
        const chk = document.getElementById('chkShowAnswer');
        if (IS_DEMO_MODE) {
            alert('데모 버전에서는 [모범답안 공개 설정 변경] 기능이 작동하지 않습니다.');
            if (chk) chk.checked = !chk.checked;
            return;
        }
        const isChecked = chk.checked;
        fetch('/api/grading/toggle_answer_visibility.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                assignment_id: assignId,
                show_answer: isChecked ? 1 : 0
            })
        })
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                alert('설정 변경 실패: ' + (data.error || '오류 발생'));
                document.getElementById('chkShowAnswer').checked = !isChecked;
            } else {
                showToast('💡 ' + data.message);
            }
        })
        .catch(() => {
            alert('네트워크 통신 오류가 발생했습니다.');
            document.getElementById('chkShowAnswer').checked = !isChecked;
        });
    }

    // 마우스 휠 가로 스크롤 지원
    const tabsContainerEl = document.getElementById('subTabsContainer');
    if (tabsContainerEl) {
        tabsContainerEl.addEventListener('wheel', (e) => {
            if (e.deltaY !== 0) {
                e.preventDefault();
                tabsContainerEl.scrollLeft += e.deltaY;
            }
        }, { passive: false });
    }

    // 상단 고정 필터 바의 실제 높이(중간 해상도 줄바꿈 포함)에 맞춰 우측 원문 카드 sticky top 동기화
    (function syncStickyHeaderOffset() {
        const panel = document.querySelector('.sticky-header-panel');
        if (!panel) return;
        const update = () => {
            const h = Math.ceil(panel.getBoundingClientRect().height);
            if (h > 0) {
                document.documentElement.style.setProperty('--review-sticky-top', (h + 10) + 'px');
            }
        };
        update();
        window.addEventListener('resize', update);
        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(update).observe(panel);
        }
    })();

    // 1200px 미만 우측 원문/모범답안 패널 오버레이 토글
    function toggleReviewSidePanel(force) {
        const next = typeof force === 'boolean' ? force : !document.body.classList.contains('side-panel-open');
        document.body.classList.toggle('side-panel-open', next);
        const chev = document.getElementById('sideEdgeChevron');
        if (chev) chev.textContent = next ? '›' : '‹';
    }
    window.addEventListener('resize', () => {
        if (window.innerWidth >= 1200 && document.body.classList.contains('side-panel-open')) {
            toggleReviewSidePanel(false);
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && document.body.classList.contains('side-panel-open')) {
            toggleReviewSidePanel(false);
        }
    });
</script>

<!-- 채점 역인쇄(Overprinting) 3단계 안전 인터로킹 모달 및 엔진 스크립트 -->
<?php require_once __DIR__ . '/reverse_print_modal.php'; ?>
<script src="/public/assets/js/pdf-lib.min.js"></script>
<script src="/public/assets/js/reverse_print.js?v=<?= @filemtime(__DIR__ . '/../../public/assets/js/reverse_print.js') ?: '20261229' ?>"></script>
<script>
    if (new URLSearchParams(window.location.search).get('open_reverse_print') === '1') {
        window.addEventListener('load', function() {
            setTimeout(function() {
                if (typeof ReversePrintEngine !== 'undefined') {
                    ReversePrintEngine.openModal();
                }
            }, 350);
        });
    }
</script>
</body>
</html>

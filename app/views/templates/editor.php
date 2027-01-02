<?php
// ============================================================================
// _FIX_VERIFIED_202611231905 — loadPage: img.onload/img.onerror를 img.src보다
// 먼저 부착하여 브라우저 캐시 이미지에서도 정상 로드되도록 수정 (Race Condition fix)
// ============================================================================
// OPcache timestamp 강제 변경용 주석 블록 (파일 수정 시간 갱신 목적)
// 이 주석은 에디터 기능에는 영향을 주지 않으며, 서버 OPcache가 이전 버전의
// 바이트코드를 계속 서빙하는 문제를 해결하기 위해 file mtime을 변경합니다.
// ============================================================================

/**

 * views/templates/editor.php

 * 고급 ROI 지정 및 배점/정답 설정 에디터 뷰 (N쪽 다면 평가지 탭 & page_uid 무결성 보존)

 */



// _SIG_v2_20261125020000 — 세션 만료 시 팝업 재로그인 및 자동 재저장 플로우 탑재
if (function_exists('opcache_invalidate')) {
    opcache_invalidate(__FILE__, true);
}
require_once dirname(__DIR__, 2) . '/config/db.php';

require_once APP_ROOT . '/includes/common/auth.php';

require_once APP_ROOT . '/includes/common/utils.php';



$userId = requireTeacherAuth();



$id = (int)($_GET['id'] ?? 0);
$fromParam = $_GET['from'] ?? 'dashboard';
$returnUrl = ($fromParam === 'templates') ? '/views/templates/list.php' : '/views/dashboard/main.php';
$returnLabel = ($fromParam === 'templates') ? '템플릿 보관함' : '대시보드';

if (!$id) { 

    header("Location: " . $returnUrl); 

    exit; 

}



$stmt = $pdo->prepare("SELECT * FROM templates WHERE id = :id AND user_id = :u");

$stmt->execute(['id' => $id, 'u' => $userId]);

$template = $stmt->fetch(PDO::FETCH_ASSOC);



if (!$template) { 

    die("존재하지 않거나 권한이 없는 템플릿입니다."); 

}



// SSOT Contract A: pages_data 로드 및 레거시 1쪽 폴백

$pagesData = [];

if (!empty($template['pages_data'])) {

    $pagesData = json_decode($template['pages_data'], true) ?: [];

}

if (empty($pagesData)) {

    $pagesData = [[

        'page_uid'   => 'p_1_default',

        'page_num'   => 1,

        'title'      => '1쪽',

        'image_path' => $template['image_path'],

        'width'      => 1200,

        'height'     => 1700

    ]];

}



// SSOT Contract B: roi_data 로드 및 안전 디코딩

$roiData = [];

if (!empty($template['roi_data'])) {

    $roiData = json_decode($template['roi_data'], true) ?: [];

}



// 개인정보 보호 마스킹 영역 로드 (없을 시 자가 치유 1회 탐지)

require_once APP_ROOT . '/includes/common/upstage.php';

$privacyMaskData = getOrDetectPrivacyMaskRois($pdo, $id, $template);

?>

<!DOCTYPE html>

<html lang="ko">

<head>
    <meta name='viewport' content='width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover'>

    <meta charset="UTF-8">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">

    <title><?= e($template['title']) ?> - ROI 지정 및 정답 설정</title>
    <script src="/public/js/csrf.js"></script>

    <link rel="stylesheet" href="/public/assets/css/theme-c.css">
    <style>
        :root {
            --bg-base: var(--bg);
            --bg-surface: var(--surface);
            --bg-surface-elevated: var(--gray-100);
            --bg-surface-hover: var(--border);
            --bg-input: var(--surface);
            --border-subtle: var(--border-strong);
            --border-focus: var(--primary);
            --brand-primary: var(--primary);
            --brand-primary-hover: var(--primary-hover);
            --brand-accent: #6366f1;
            --text-main: var(--text);
            --text-muted: var(--text-muted);
            --text-dim: #64748b;
            --color-obj: #0284c7;
            --color-short: #d97706;
            --color-matching: #0d9488;
            --color-essay: #7c3aed;
            --color-danger: #ef4444;
            --color-success: #10b981;
            --color-warning: #f59e0b;
        }

        * { box-sizing: border-box; }
        html, body {
            margin: 0; padding: 0;
            height: 100%;
            background: var(--bg-base);
            color: var(--text-main);
            font-family: -apple-system, BlinkMacSystemFont, "Pretendard", "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
            overflow: hidden;
            -webkit-font-smoothing: antialiased;
        }

        /* =========================================================
           1. 최상단 통합 스마트 헤더 (Smart GNB)
           ========================================================= */
        .app-header {
            height: 52px;
            background: var(--surface);
            border-bottom: 1px solid var(--border-subtle);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 14px;
            gap: 12px;
            z-index: 100;
            position: relative;
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            flex-shrink: 0;
        }

        .btn-back-dashboard {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: var(--text-muted);
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            padding: 6px 10px;
            border-radius: 6px;
            background: var(--gray-100);
            border: 1px solid var(--border-strong);
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .btn-back-dashboard:hover {
            color: var(--primary-strong);
            background: var(--primary-light);
            border-color: var(--primary-border);
        }

        .header-title-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
        }

        .header-badge-tag {
            font-size: 11px;
            font-weight: 700;
            padding: 3px 7px;
            border-radius: 5px;
            background: rgba(2, 132, 199, 0.2);
            color: var(--primary-strong);
            border: 1px solid rgba(56, 189, 248, 0.3);
            white-space: nowrap;
        }

        .header-title {
            font-size: 15px;
            font-weight: 800;
            margin: 0;
            color: var(--gray-900);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 260px;
            letter-spacing: -0.3px;
        }
        .header-manage-wrap {
            position: relative;
            display: inline-flex;
        }
        .header-manage-menu {
            display: none;
            position: absolute;
            top: calc(100% + 6px);
            right: 0;
            min-width: 176px;
            background: #ffffff;
            border: 1.5px solid var(--border-strong);
            border-radius: 10px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.14);
            padding: 6px;
            z-index: 300;
            flex-direction: column;
            gap: 2px;
        }
        .header-manage-menu.open {
            display: flex;
        }
        .header-manage-item {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            text-align: left;
            padding: 8px 10px;
            border: none;
            border-radius: 7px;
            background: transparent;
            color: var(--text);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
        }
        .header-manage-item:hover {
            background: var(--gray-100);
        }
        .header-manage-divider {
            height: 1px;
            background: var(--border);
            margin: 4px 2px;
        }
        .header-manage-item.danger {
            color: #dc2626;
        }
        .header-manage-item.danger:hover {
            background: #fef2f2;
        }

        /* 헤더 중앙: 페이지 탭 바 (시험지 캔버스 영역 기준 중앙 정렬) */
        .header-center {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            min-width: 0;
            padding: 0 8px;
        }
        @media (min-width: 1025px) {
            .header-center {
                position: absolute;
                top: 50%;
                transform: translateY(-50%);
                left: var(--canvas-tabs-left, 50%);
                flex: none;
                padding: 0;
                z-index: 10;
            }
        }

        .page-tabs-scroller {
            display: flex;
            gap: 5px;
            overflow-x: auto;
            max-width: 100%;
            scrollbar-width: thin;
            padding: 2px 4px;
        }
        .page-tabs-scroller::-webkit-scrollbar { height: 4px; }
        .page-tabs-scroller::-webkit-scrollbar-thumb { background: var(--border-subtle); border-radius: 2px; }

        .page-tab-btn {
            background: var(--bg-surface);
            color: var(--text-muted);
            border: 1px solid var(--border-subtle);
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .page-tab-btn:hover { background: var(--bg-surface-elevated); color: var(--primary-strong); border-color: var(--border-subtle); }
        .page-tab-btn.active {
            background: var(--brand-primary);
            color: #fff;
            border-color: var(--primary-strong);
            box-shadow: 0 2px 8px rgba(2, 132, 199, 0.35);
        }

        .tab-badge {
            background: var(--gray-100);
            font-size: 10.5px;
            padding: 1px 6px;
            border-radius: 10px;
            color: var(--text-main);
        }
        .page-tab-btn.active .tab-badge {
            background: rgba(255, 255, 255, 0.25);
            color: #fff;
        }

        /* 헤더 우측: 주요 액션 그룹 */
        .header-right {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-shrink: 0;
        }

        .btn-header-action {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 11px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all 0.15s ease;
            white-space: nowrap;
        }

        .btn-import-answer {
            background: var(--brand-primary);
            color: #fff;
            border-color: var(--brand-primary-hover);
        }
        .btn-import-answer:hover { background: var(--brand-primary-hover); }

        .btn-ai-reextract {
            background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%);
            color: #fff;
            border-color: #6366f1;
            box-shadow: 0 2px 6px rgba(79, 70, 229, 0.3);
        }
        .btn-ai-reextract:hover { filter: brightness(1.1); }

        .btn-mask-tool {
            background: var(--bg-surface);
            color: var(--text-main);
            border: 1px solid var(--border-subtle);
        }
        .btn-mask-tool:hover { background: var(--bg-surface-hover); color: var(--primary-strong); }

        .btn-manage-pages {
            background: var(--bg-surface);
            color: var(--text-main);
            border: 1px solid var(--border-subtle);
        }
        .btn-manage-pages:hover { background: var(--bg-surface-elevated); color: var(--primary-strong); }

        .btn-reset-rois {
            background: rgba(239, 68, 68, 0.12);
            color: #dc2626;
            border: 1px solid rgba(239, 68, 68, 0.35);
        }
        .btn-reset-rois:hover { background: #dc2626; color: #fff; }

        .btn-save-header {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: #fff;
            border-color: #10b981;
            font-weight: 800;
            padding: 7px 14px;
            box-shadow: 0 2px 8px rgba(16, 185, 129, 0.35);
        }
        .btn-save-header:hover { filter: brightness(1.1); }

        /* =========================================================
           2. 모바일 세그먼트 스위처 (모바일 전용)
           ========================================================= */
        .mobile-segment-tabs {
            display: none;
            height: 42px;
            background: var(--bg-surface-elevated);
            border-bottom: 1px solid var(--border-subtle);
            padding: 4px 8px;
            gap: 6px;
        }
        .mobile-tab-btn {
            flex: 1;
            background: transparent;
            border: 1px solid transparent;
            color: var(--text-muted);
            border-radius: 6px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: all 0.15s ease;
        }
        .mobile-tab-btn.active {
            background: var(--bg-surface);
            color: var(--primary-strong);
            border-color: var(--border-subtle);
            box-shadow: 0 1px 4px var(--gray-100);
        }
        .mobile-tab-badge {
            background: var(--brand-primary);
            color: #fff;
            font-size: 11px;
            padding: 1px 6px;
            border-radius: 10px;
        }

        /* =========================================================
           3. 메인 작업 레이아웃 (.wrapper)
           ========================================================= */
        .wrapper {
            display: flex;
            height: calc(100vh - 52px);
            width: 100%;
            overflow: hidden;
            background: var(--bg-base);
        }

        /* 좌측 캔버스 패널 */
        .canvas-panel {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            position: relative;
            background: #090d16;
            overflow: hidden;
        }

        /* 캔버스 상단 슬림 툴바 */
        .canvas-top-bar {
            height: 38px;
            background: var(--bg-surface-elevated);
            border-bottom: 1px solid var(--border-subtle);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 12px;
            font-size: 12px;
            z-index: 10;
        }

        .canvas-zoom-group {
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .btn-zoom {
            background: var(--bg-surface);
            color: var(--text-main);
            border: 1px solid var(--border-subtle);
            padding: 4px 8px;
            border-radius: 5px;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s;
        }
        .btn-zoom:hover { background: var(--brand-primary); color: #fff; border-color: var(--primary-strong); }

        .zoom-badge {
            background: var(--bg-input);
            color: var(--primary-strong);
            padding: 3px 8px;
            border-radius: 5px;
            font-size: 11.5px;
            font-weight: 800;
            border: 1px solid var(--bg-surface);
            min-width: 44px;
            text-align: center;
        }

        .canvas-shortcut-hint {
            font-size: 11.5px;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .canvas-shortcut-hint b { font-weight: 700; }

        .canvas-container {
            flex: 1;
            background: var(--bg-base);
            overflow: auto;
            position: relative;
            text-align: center;
            display: flex;
            align-items: center;
            justify-content: center;
            scrollbar-width: thin;
        }
        .canvas-container::-webkit-scrollbar { width: 8px; height: 8px; }
        .canvas-container::-webkit-scrollbar-thumb { background: var(--border-subtle); border-radius: 4px; }

        canvas {
            display: block;
            margin: auto;
            box-shadow: 0 4px 18px rgba(15, 23, 42, 0.12);
            border: 1px solid var(--border-subtle);
            transition: width 0.1s ease, height 0.1s ease;
        }

        /* =========================================================
           4. 우측 사이드바 (.sidebar)
           ========================================================= */
                .sidebar {
            width: 440px;
            min-width: 280px;
            max-width: calc(100vw - 320px);
            flex: 0 0 auto;
            background: var(--bg-base);
            border-left: 1px solid var(--border-subtle);
            padding: 12px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: -4px 0 20px var(--gray-100);
        }

        /* 좌우 분할 조절 스플리터 리사이저 바 */
        .gutter-resizer {
            width: 8px;
            cursor: col-resize;
            background: var(--gray-100);
            border-left: 1px solid var(--border-subtle);
            border-right: 1px solid var(--border-subtle);
            position: relative;
            flex-shrink: 0;
            transition: background 0.15s ease;
            z-index: 15;
            display: flex;
            align-items: center;
            justify-content: center;
            user-select: none;
        }
        .gutter-resizer::after {
            content: "";
            width: 2px;
            height: 38px;
            background: var(--border-subtle);
            border-radius: 2px;
            transition: all 0.15s ease;
        }
        .gutter-resizer:hover,
        .gutter-resizer.is-dragging {
            background: rgba(2, 132, 199, 0.3);
        }
        .gutter-resizer:hover::after,
        .gutter-resizer.is-dragging::after {
            background: var(--primary-strong);
            height: 64px;
            box-shadow: 0 0 10px rgba(56, 189, 248, 0.7);
        }
        @media (max-width: 768px) {
            .gutter-resizer { display: none !important; }
        }

        /* 스마트 배점 컨트롤 패널 */
        .score-control-panel {
            background: var(--bg-surface-elevated);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 10px 12px;
            margin-bottom: 10px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .score-summary-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-main);
            gap: 8px;
        }

        .score-stat-group {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .score-stat-pill {
            background: var(--bg-base);
            padding: 3px 8px;
            border-radius: 5px;
            border: 1px solid var(--border-subtle);
            font-size: 12px;
        }
        .score-stat-pill strong { color: var(--primary-strong); }

        .base-score { color: #15803d; font-weight: 800; }
        .base-score.exceeded { color: #dc2626; font-weight: 800; }
        .base-score.matched { color: var(--primary-strong); font-weight: 800; }

        .target-score-group {
            display: flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .target-score-group input {
            width: 50px;
            padding: 3px 5px;
            text-align: center;
            border-radius: 5px;
            border: 1px solid var(--border-subtle);
            background: var(--bg-base);
            color: #fff;
            font-weight: 700;
            font-size: 12px;
        }

        .btn-action {
            padding: 4px 9px;
            background: var(--brand-primary);
            color: #fff;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 11.5px;
            font-weight: 700;
            transition: all 0.15s;
        }
        .btn-action:hover { background: var(--brand-primary-hover); }

        /* 배점 일괄 적용 서브 바 */
        .score-batch-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: var(--bg-base);
            border: 1px solid var(--bg-surface);
            border-radius: 6px;
            padding: 6px 9px;
            font-size: 11.5px;
            gap: 6px;
            flex-wrap: wrap;
        }

        .batch-item {
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .batch-item input {
            width: 44px;
            padding: 3px 4px;
            border-radius: 4px;
            border: 1px solid var(--border-subtle);
            background: var(--bg-input);
            color: #fff;
            font-size: 11.5px;
            text-align: center;
        }
        .batch-divider { color: var(--border-subtle); }

        /* 문항 목록 박스 */
        .roi-list-box {
            flex: 1;
            overflow-y: auto;
            margin-bottom: 10px;
            padding-right: 4px;
            scrollbar-width: thin;
        }
        .roi-list-box::-webkit-scrollbar { width: 6px; }
        .roi-list-box::-webkit-scrollbar-thumb { background: var(--bg-surface-elevated); border-radius: 3px; }

        /* 문항 카드 */
        .roi-item {
            display: flex;
            flex-direction: column;
            gap: 6px;
            background: var(--bg-surface);
            padding: 9px 11px;
            margin-bottom: 8px;
            border-radius: var(--radius-md, 10px);
            border: 1px solid var(--border);
            border-left: 5px solid var(--color-obj);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .roi-item:hover { background: var(--bg-surface); border-color: var(--primary-border); box-shadow: 0 2px 8px rgba(28, 96, 242, 0.08); }
        .roi-item.objective { border-left-color: var(--color-obj); }
        .roi-item.short_answer { border-left-color: var(--color-short); }
        .roi-item.matching_line { border-left-color: var(--color-matching); }
        .roi-item.essay { border-left-color: var(--color-essay); }
        .roi-item.subjective { border-left-color: var(--color-short); }
        .roi-item.sub_item { border-left-color: var(--color-short); }

        .roi-item.selected-focus {
            background: var(--primary-light) !important;
            border-color: var(--primary) !important;
            border-left-color: var(--primary) !important;
            border-left-width: 6px !important;
            box-shadow: 0 0 0 2px rgba(28, 96, 242, 0.18), 0 4px 12px rgba(15, 23, 42, 0.08) !important;
        }
        .roi-item.other-page { opacity: 0.65; background: var(--bg-base); }

        .roi-item-main-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            flex-wrap: wrap;
        }

        .roi-row-left {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .roi-page-tag {
            font-size: 10.5px;
            padding: 2px 5px;
            border-radius: 4px;
            background: var(--bg-base);
            color: var(--primary-strong);
            font-weight: 700;
        }
        .roi-title {
            font-weight: 800;
            font-size: 14px;
            color: #b45309;
        }

        .type-toggle {
            display: inline-flex;
            background: var(--bg-base);
            border-radius: 5px;
            border: 1px solid var(--border-subtle);
            overflow: hidden;
            flex-shrink: 0;
        }
        .type-btn {
            padding: 3px 6px;
            font-size: 11px;
            border: none;
            background: transparent;
            color: var(--text-muted);
            cursor: pointer;
            transition: all 0.15s;
            font-weight: 600;
        }
        .type-btn:hover { background: var(--bg-surface-elevated); color: var(--primary-strong); }
        .type-btn.active.obj { background: var(--color-obj); color: #fff; }
        .type-btn.active.short { background: var(--color-short); color: #fff; }
        .type-btn.active.matching { background: var(--color-matching); color: #fff; }
        .type-btn.active.essay { background: var(--color-essay); color: #fff; }
        .type-btn.active.subj { background: var(--color-short); color: #fff; }

        .roi-row-right {
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .score-wrap {
            display: flex;
            align-items: center;
            gap: 3px;
            font-size: 12px;
            color: var(--text-main);
            font-weight: 600;
        }
        .input-score {
            width: 44px;
            padding: 4px 2px;
            text-align: center;
            border-radius: 4px;
            border: 1px solid var(--border-subtle);
            background: var(--bg-input);
            color: #fff;
            font-size: 12px;
            font-weight: 700;
        }
        .input-score:focus { outline: none; border-color: var(--primary-strong); }

        .btn-add-sub {
            font-size: 10.5px;
            padding: 3px 6px;
            border-radius: 4px;
            border: 1px solid var(--border-strong);
            background: var(--surface);
            color: var(--text-muted);
            cursor: pointer;
            white-space: nowrap;
            font-weight: 600;
            transition: all 0.15s;
        }
        .btn-add-sub:hover {
            background: var(--primary-light);
            border-color: var(--primary);
            color: var(--primary-strong);
        }

        .btn-delete {
            background: transparent;
            color: #dc2626;
            border: 1px solid rgba(239, 68, 68, 0.4);
            padding: 3px 6px;
            border-radius: 4px;
            cursor: pointer;
            font-size: 11px;
            transition: all 0.15s;
        }
        .btn-delete:hover { background: #ef4444; color: #fff; }

        .roi-item-answer-row {
            display: flex;
            align-items: center;
            gap: 6px;
            width: 100%;
        }
        .input-answer {
            flex: 1;
            padding: 6px 9px;
            border-radius: 5px;
            border: 1px solid var(--border-subtle);
            background: var(--bg-input);
            color: #fff;
            font-size: 12.5px;
            transition: border-color 0.15s;
        }
        .input-answer:focus { outline: none; border-color: var(--primary); background: #ffffff; box-shadow: 0 0 0 2px rgba(28, 96, 242, 0.14); }

        /* 소문항 그룹 카드 (C안 라이트 테마 통일) */
        .roi-subgroup-card {
            background: #f8faff;
            border: 1px solid var(--border-strong);
            border-left: 4px solid #7c3aed;
            border-radius: 8px;
            margin-bottom: 8px;
            padding: 8px 10px;
            display: flex;
            flex-direction: column;
            gap: 6px;
            transition: all 0.2s ease;
        }
        .roi-subgroup-card:hover { border-color: #8b5cf6; background: #f3f6ff; }
        .roi-subgroup-card.has-focus { border-color: #7c3aed; box-shadow: 0 0 0 1px #7c3aed, 0 4px 12px rgba(124, 58, 237, 0.14); }
        .roi-subgroup-card.other-page { opacity: 0.68; background: #f1f5f9; }

        .subgroup-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            cursor: pointer;
        }
        .subgroup-header-left { display: flex; align-items: center; gap: 6px; }
        .subgroup-title { font-size: 14.5px; font-weight: 800; color: #5b21b6; }
        .subgroup-badge {
            font-size: 10.5px; font-weight: 700;
            padding: 2px 6px; border-radius: 10px;
            background: #ede9fe; color: #5b21b6;
            border: 1px solid #ddd6fe;
        }
        .subgroup-header-right { display: flex; align-items: center; gap: 5px; }
        .subgroup-score-badge {
            font-size: 11px; font-weight: 700; color: var(--text-main);
            background: #ffffff; padding: 2px 6px; border-radius: 4px;
            border: 1px solid var(--border);
        }
        .subgroup-score-badge .score-num { color: var(--primary-strong); font-weight: 800; }

        .subgroup-partial-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 5px 8px;
            background: #ffffff;
            border-radius: 5px;
            border: 1px solid var(--border);
            gap: 6px;
            user-select: none;
        }
        .partial-score-label {
            display: flex; align-items: center; gap: 5px;
            font-size: 11px; font-weight: 700; color: var(--text-main);
            cursor: pointer; margin: 0;
        }
        .partial-score-label input[type="checkbox"] { accent-color: #8b5cf6; width: 14px; height: 14px; cursor: pointer; }

        .subgroup-partial-status {
            font-size: 10.5px; font-weight: 600; padding: 2px 6px; border-radius: 4px;
        }
        .subgroup-partial-status.is-partial {
            background: rgba(16, 185, 129, 0.15); color: #15803d; border: 1px solid rgba(16, 185, 129, 0.35);
        }
        .subgroup-partial-status.is-all-or-nothing {
            background: rgba(239, 68, 68, 0.15); color: #dc2626; border: 1px solid rgba(239, 68, 68, 0.35);
        }

        .subgroup-children {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding-left: 8px;
            border-left: 2px solid rgba(139, 92, 246, 0.35);
            margin-left: 4px;
        }

        .roi-item.sub-item-card {
            background: var(--bg-surface);
            border: 1px solid var(--border);
            border-left: 4px solid #8b5cf6;
            border-radius: 6px;
            padding: 6px 9px;
            margin-bottom: 0;
        }
        .roi-item.sub-item-card:hover { background: var(--bg-surface-elevated); border-color: var(--primary-border); }
        .roi-item.sub-item-card.selected-focus {
            background: var(--primary-light) !important;
            border-color: var(--primary-strong) !important;
            border-left-color: var(--primary-strong) !important;
        }
        .sub-item-pill {
            font-size: 11px; font-weight: 800; color: #5b21b6;
            background: #ede9fe; padding: 2px 6px; border-radius: 4px;
            border: 1px solid #c4b5fd;
        }
        .adding-sub-guide {
            background: #f5f3ff;
            border: 1px solid #ddd6fe;
            color: #5b21b6;
            border-radius: 6px;
            padding: 6px 8px;
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.4;
        }

        /* 선 잇기 전용 UI & 아코디언 */
        .matching-box {
            width: 100%;
            margin-top: 3px;
            padding: 7px 9px;
            background: #f0fdfa;
            border-radius: 8px;
            border: 1px solid #99f6e4;
            box-sizing: border-box;
        }
        .matching-accordion-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
            user-select: none;
            padding-bottom: 4px;
        }
        .matching-accordion-header:hover { opacity: 0.95; }
        .btn-acc-toggle {
            font-size: 11px;
            color: #0f766e;
            background: rgba(13, 148, 136, 0.2);
            border: 1px solid #14b8a6;
            padding: 2px 6px;
            border-radius: 4px;
            cursor: pointer;
            font-weight: 700;
        }

        .pair-chip {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 2px 6px; border-radius: 4px;
            background: rgba(13, 148, 136, 0.25); border: 1px solid #14b8a6;
            color: #0f766e; font-size: 11px; font-weight: 700;
        }
        .pair-chip-empty { color: #64748b; font-size: 11px; font-style: italic; }

        .matching-diagram-thumb-wrap {
            margin-top: 6px;
            border-radius: 6px;
            border: 1px solid #99f6e4;
            overflow: hidden;
            background: #ffffff;
        }
        .thumb-header {
            display: flex; align-items: center; justify-content: space-between;
            padding: 4px 8px; background: #ccfbf1;
            font-size: 11px; font-weight: 700; color: #0f766e;
        }
        .thumb-badge {
            background: #0f766e; color: #fff; font-size: 10px;
            padding: 1px 5px; border-radius: 3px;
        }
        .matching-diagram-canvas {
            display: block; width: 100%; height: auto; max-height: 140px;
            background: #ffffff;
        }

        .partial-score-box {
            margin-top: 6px;
            background: #ffffff;
            border: 1px solid #99f6e4;
            border-radius: 5px;
            padding: 6px 8px;
        }
        .sub-scores-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
            gap: 4px;
        }
        .sub-score-item {
            display: flex; align-items: center; justify-content: space-between;
            gap: 4px; font-size: 11px; color: var(--text-main);
            background: #f0fdfa; padding: 3px 6px; border-radius: 4px;
            border: 1px solid #99f6e4;
        }
        .sub-score-input {
            width: 36px; padding: 2px; text-align: center;
            background: #ffffff; border: 1px solid #5eead4;
            border-radius: 3px; color: var(--text-main); font-size: 11px; font-weight: 700;
        }
        .sub-score-total-bar {
            margin-top: 5px; font-size: 10.5px; font-weight: 700; color: #14b8a6;
            display: flex; justify-content: space-between; align-items: center;
        }

        .criteria-banner {
            width: 100%; margin-top: 3px; padding: 5px 8px;
            background: rgba(124, 58, 237, 0.12);
            border: 1px solid rgba(139, 92, 246, 0.35);
            border-radius: 5px; font-size: 11px; line-height: 1.4;
            color: #ddd6fe; display: flex; gap: 5px;
        }
        .criteria-icon { flex-shrink: 0; }
        .criteria-text { min-width: 0; overflow-wrap: anywhere; }

        /* 하단 저장 버튼 */
        .btn-save {
            width: 100%;
            padding: 12px;
            font-size: 14.5px;
            font-weight: 800;
            background: linear-gradient(135deg, var(--brand-primary) 0%, #2563eb 100%);
            color: white;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(2, 132, 199, 0.35);
            transition: all 0.2s;
        }
        .btn-save:hover { filter: brightness(1.1); transform: translateY(-1px); }

        /* =========================================================
           5. 모달 창 디자인 시스템 다크 일원화
           ========================================================= */
        .modal-backdrop {
            position: fixed;
            top: 0; left: 0; width: 100%; height: 100vh;
            background: rgba(10, 15, 26, 0.8);
            backdrop-filter: blur(5px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 10000;
        }
        .modal-card {
            background: #1a2538;
            color: var(--text-main);
            width: 90%;
            max-width: 580px;
            border-radius: 12px;
            border: 1px solid var(--border-subtle);
            padding: 22px;
            box-shadow: 0 20px 50px rgba(0,0,0,0.6);
        }
        .modal-title { font-size: 1.15rem; font-weight: 800; margin: 0 0 14px 0; color: #fff; }
        .modal-page-list { max-height: 350px; overflow-y: auto; margin-bottom: 14px; }
        .modal-page-row {
            display: flex; align-items: center; justify-content: space-between;
            padding: 9px 12px; background: var(--bg-base); border-radius: 6px;
            margin-bottom: 7px; border: 1px solid var(--bg-surface-elevated);
        }
        .modal-page-info { display: flex; align-items: center; gap: 10px; }
        .modal-page-thumb { width: 42px; height: 56px; object-fit: cover; border-radius: 4px; border: 1px solid var(--border-subtle); }
        .btn-modal-action {
            background: var(--bg-surface); color: var(--text-main); border: 1px solid var(--border-subtle);
            padding: 4px 8px; border-radius: 4px; cursor: pointer; font-size: 11.5px;
        }
        .btn-modal-action:hover { background: #2b3b54; color: #fff; }
        .btn-modal-action.btn-del:hover { background: #dc2626; border-color: #dc2626; color: #fff; }
        .modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; }
        .btn-modal-close {
            background: var(--brand-primary); color: white; border: none;
            padding: 8px 16px; border-radius: 6px; font-weight: 700; cursor: pointer;
        }

        /* 알림 토스트 */
        .toast-banner {
            position: fixed;
            top: 20px;
            left: 50%;
            transform: translateX(-50%);
            background: var(--bg-surface);
            border: 1.5px solid var(--primary-strong);
            color: var(--text-main);
            padding: 10px 20px;
            border-radius: 8px;
            box-shadow: 0 8px 24px rgba(0,0,0,0.5);
            z-index: 10001;
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 700;
            font-size: 13.5px;
            animation: fadeInDown 0.3s ease;
        }
        @keyframes fadeInDown {
            from { opacity: 0; transform: translate(-50%, -20px); }
            to { opacity: 1; transform: translate(-50%, 0); }
        }

        /* =========================================================
           6. 반응형 미디어 쿼리 (가로폭 변화 및 모바일 세로 대응)
           ========================================================= */
        @media (max-width: 1200px) {
            .sidebar { width: 400px; min-width: 360px; }
            .header-title { max-width: 220px; }
        }

        @media (max-width: 960px) {
            .sidebar { width: 360px; min-width: 320px; }
            .header-title { max-width: 160px; font-size: 14px; }
            .btn-reset-rois { display: none; } /* 공간 부족 시 헤더에서 숨김 */
        }

        /* 모바일 세로 화면 대응 (< 768px) */
        @media (max-width: 768px) {
            html, body { overflow: auto; }
            .app-header {
                height: 48px;
                padding: 0 10px;
            }
            .header-title { max-width: 140px; font-size: 13px; }
            .header-badge-tag { display: none; }
            .header-center { display: none; } /* 모바일에서는 상단 탭을 하단 서브바로 이동 */
            .btn-manage-pages, .btn-reset-rois, .btn-import-answer, .btn-ai-reextract { display: none; }
            
            .mobile-segment-tabs {
                display: flex;
            }

            .wrapper {
                flex-direction: column;
                height: calc(100vh - 90px);
            }

            /* 모바일 뷰 전환 모드 */
            body.mobile-view-canvas .sidebar {
                display: none !important;
            }
            body.mobile-view-canvas .canvas-panel {
                display: flex !important;
                flex: 1;
                width: 100%;
                height: 100%;
            }

            body.mobile-view-sidebar .canvas-panel {
                display: none !important;
            }
            body.mobile-view-sidebar .sidebar {
                display: flex !important;
                width: 100% !important;
                min-width: 100% !important;
                max-width: 100% !important;
                height: 100%;
                border-left: none;
            }

            .canvas-shortcut-hint { display: none; }
            .score-batch-row { font-size: 11px; }
            .batch-item input { width: 38px; }
        }

    
        /* 라이트 C안 공통: 입력창 글자색/배경, 호버 대비 보장 */
        input, select, textarea {
            color: var(--text-main) !important;
            background-color: var(--bg-input);
        }
        .page-tab-btn:hover, .btn-mask-tool:hover, .btn-manage-pages:hover, .type-btn:hover {
            color: var(--primary-strong) !important;
        }
        .btn-zoom:hover {
            color: #ffffff !important;
        }

        /* 확정안: 나머지 영역(var1: 헤더 #fff, 캔버스 #e5ecf6, 저장 #1c60f2) + 우측 패널(var2: #f4f7fb 배경 + 순백 카드) */
        body {
            --bg-base: #e5ecf6;
            --bg-surface: #ffffff;
            --bg-surface-elevated: #ebf1fa;
            --bg-surface-hover: #dce5f2;
            --bg-input: #ffffff;
            --border-subtle: #c7d5e8;
            --brand-primary: #1c60f2;
            --brand-primary-hover: #164adf;
        }
        .sidebar { background: #f4f7fb; border-left: 1px solid #c7d5e8; }
        .roi-item { background: #ffffff; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05); }
        .btn-save-header,
        .btn-save-all {
            background: #1c60f2 !important;
            border-color: #1c60f2 !important;
            box-shadow: 0 2px 6px rgba(28, 96, 242, 0.25) !important;
        }
        .btn-import-answer {
            background: #ffffff;
            color: #123eb8;
            border-color: #b3ceff;
        }
        .btn-import-answer:hover { background: #e6f0ff; }
        .btn-ai-reextract {
            background: #eef2ff;
            color: #4338ca;
            border-color: #c7d2fe;
            box-shadow: none;
        }
</style>

</head>

<body class="mobile-view-canvas">

    <!-- 최상단 스마트 헤더 -->
    <header class="app-header">
        <div class="header-left">
            <a href="<?= e($returnUrl) ?>" class="btn-back-dashboard" title="<?= e($returnLabel) ?>로 돌아가기">
                <span>←</span> <?= e($returnLabel) ?>
            </a>
            <div class="header-title-wrap">
                <h1 class="header-title" title="<?= e($template['title']) ?>"><?= e($template['title']) ?></h1>
            </div>
        </div>

        <div class="header-center">
            <div class="page-tabs-scroller" id="pageTabs"></div>
        </div>

        <div class="header-right">
            <button type="button" class="btn-header-action btn-ai-reextract" onclick="reExtractAi()" title="문항과 답안 영역을 다시 인식합니다.">
                문항 재인식
            </button>
            <button type="button" class="btn-header-action btn-mask-tool" id="btnMaskTool" onclick="handleMaskToolClick()" title="1쪽 인적사항 마스킹 영역 확인 및 조절">
                🛡️ 개인정보 마스킹
            </button>
            <div class="header-manage-wrap" id="headerManageWrap">
                <button type="button" class="btn-header-action btn-manage-pages" id="btnHeaderManage" onclick="toggleHeaderManageMenu(event)" aria-expanded="false">
                    ⚙️ 관리 ▾
                </button>
                <div class="header-manage-menu" id="headerManageMenu">
                    <button type="button" class="header-manage-item" onclick="closeHeaderManageMenu(); openAnswerKeyModal();">
                        📋 정답표 입력
                    </button>
                    <button type="button" class="header-manage-item" onclick="closeHeaderManageMenu(); openPageManager();">
                        ⚙️ 페이지 관리
                    </button>
                    <div class="header-manage-divider"></div>
                    <button type="button" class="header-manage-item danger" onclick="closeHeaderManageMenu(); resetAllRois();">
                        🗑️ 전체 초기화
                    </button>
                </div>
            </div>
            <button type="button" class="btn-header-action btn-save-header" onclick="saveTemplate()" title="단축키: Ctrl + S">
                💾 저장
            </button>
        </div>
    </header>

    <!-- 모바일 세그먼트 스위처 -->
    <div class="mobile-segment-tabs">
        <button type="button" class="mobile-tab-btn active" id="btnMobileViewCanvas" onclick="switchMobileView('canvas')">
            📄 시험지 캔버스
        </button>
        <button type="button" class="mobile-tab-btn" id="btnMobileViewSidebar" onclick="switchMobileView('sidebar')">
            📝 문항·배점 (<span id="mobileRoiBadge">0</span>)
        </button>
    </div>

    <!-- 메인 2컬럼 작업 레이아웃 -->
    <div class="wrapper">
        <!-- 좌측: 캔버스 패널 -->
        <div class="canvas-panel">
            <div class="canvas-top-bar">
                <div class="canvas-zoom-group">
                    <button type="button" class="btn-zoom" onclick="fitWidth()" title="캔버스 너비를 화면에 100% 맞춤">↔ 너비</button>
                    <button type="button" class="btn-zoom" onclick="fitPage()" title="시험지 1쪽 전체가 화면에 들어오도록 맞춤">↕ 세로</button>
                    <button type="button" class="btn-zoom" onclick="zoomReset()">100%</button>
                    <button type="button" class="btn-zoom" onclick="zoomIn()">＋ 확대</button>
                    <button type="button" class="btn-zoom" onclick="zoomOut()">－ 축소</button>
                    <span class="zoom-badge" id="zoomBadge">82%</span>
                </div>
                <div class="canvas-shortcut-hint">
                    <span>💡 답란 클릭: <b style="color:var(--primary-strong)">객관식↔주관식 전환</b> · 실행취소 <b style="color:#059669">[Ctrl+Z]</b> · 선택 취소 <b style="color:#d97706">[ESC]</b></span>
                </div>
            </div>

            <div class="canvas-container">
                <canvas id="editorCanvas"></canvas>
            </div>
        </div>

        <!-- 좌우 너비 조절 리사이저 바 -->
        <div class="gutter-resizer" id="editorResizer" title="마우스로 드래그하여 캔버스와 문항 패널 너비 조절"></div>

        <!-- 우측: 사이드바 패널 -->
        <div class="sidebar">
            <div class="score-control-panel">
                <div class="score-summary-row">
                    <div class="score-stat-group">
                        <span class="score-stat-pill">문항 <strong><span id="summaryCount">0</span></strong>개</span>
                        <span class="score-stat-pill">배점 <strong><span id="summaryTotalScore">0</span></strong>점</span>
                        <span class="score-stat-pill" title="만점에서 현재 배점 합계를 뺀 미배정 점수">남은 배점: <span id="summaryBaseScore" class="base-score">100점</span></span>
                    </div>
                    <div class="target-score-group">
                        <span>만점:</span>
                        <input type="number" id="targetTotalScore" value="100" min="0"> 점
                        <button type="button" class="btn-action" onclick="applyTargetScore()">적용</button>
                    </div>
                </div>

                <div class="score-batch-row">
                    <div class="batch-item">
                        <span>일괄:</span>
                        <input type="number" id="batchAllVal" placeholder="점수" min="0"> 점
                        <button type="button" class="btn-action" onclick="applyBatchAll()">적용</button>
                    </div>
                    <span class="batch-divider">|</span>
                    <div class="batch-item">
                        <span>객관식:</span>
                        <input type="number" id="batchObjVal" placeholder="점수" min="0"> 점
                        <span>/ 주관식:</span>
                        <input type="number" id="batchSubjVal" placeholder="점수" min="0"> 점
                        <button type="button" class="btn-action" onclick="applyBatchType()">적용</button>
                    </div>
                </div>
            </div>

            <div class="roi-list-box" id="roiList"></div>
        </div>
    </div>

    <!-- 페이지 관리 모달 -->
    <div class="modal-backdrop" id="pageModal">
        <div class="modal-card">
            <h3 class="modal-title">⚙️ 페이지 순서 변경 및 관리</h3>
            <div class="modal-page-list" id="modalPageList"></div>
            <div class="modal-footer">
                <button type="button" class="btn-modal-close" onclick="closePageManager()">확인 및 닫기</button>
            </div>
        </div>
    </div>

    <!-- 정답표 / 이원목적분류표 자동입력 모달 (다크 테마 일원화) -->
    <div class="modal-backdrop" id="answerKeyModal" style="display:none; align-items:center; justify-content:center;">
        <div class="modal-card" style="max-width: 560px; width: 90%;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
                <h3 class="modal-title" style="margin: 0;">📋 정답표 / 이원목적분류표 자동입력</h3>
                <button type="button" onclick="closeAnswerKeyModal()" style="background:none; border:none; font-size:18px; cursor:pointer; color:#94a3b8;">✕</button>
            </div>
            
            <div style="display: flex; gap: 8px; margin-bottom: 14px; border-bottom: 1px solid #334155; padding-bottom: 8px;">
                <button type="button" id="tabBtnFile" onclick="switchAnsKeyTab('file')" style="background:#0284c7; color:#fff; border:none; padding:6px 14px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">📁 파일 업로드 (PDF/이미지)</button>
                <button type="button" id="tabBtnText" onclick="switchAnsKeyTab('text')" style="background:#202c3f; color:#94a3b8; border:1px solid #334155; padding:6px 14px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">📝 텍스트/표 붙여넣기</button>
            </div>

            <!-- 탭 1: 파일 업로드 -->
            <div id="ansKeyFileTab">
                <input type="file" id="ansKeyModalFileInput" accept="application/pdf,image/jpeg,image/png,image/webp" style="display: none;">
                <div id="ansKeyModalDropzone" style="border: 2px dashed #475569; border-radius: 8px; padding: 24px 20px; text-align: center; cursor: pointer; background: #131b29; transition: all 0.2s;">
                    <div style="font-size: 32px; margin-bottom: 6px;">📑</div>
                    <div id="ansKeyModalFileText" style="font-weight: 700; color: #f8fafc; font-size: 14px;">이원목적분류표 PDF 또는 사진 이미지 선택</div>
                    <div id="ansKeyModalFileSubtext" style="font-size: 12px; color: #94a3b8; margin-top: 4px;">클릭하거나 파일을 여기로 끌어다 놓으세요.</div>
                </div>
            </div>

            <!-- 탭 2: 텍스트 / 표 붙여넣기 -->
            <div id="ansKeyTextTab" style="display: none;">
                <textarea id="ansKeyModalTextarea" rows="7" placeholder="한글(HWP)이나 엑셀에서 정답표를 복사하여 여기에 붙여넣으세요.&#10;예시:&#10;1  ②  5&#10;2  ⑤  5&#10;7  아래 참조  5" style="width: 100%; border: 1.5px solid #334155; border-radius: 6px; padding: 10px; font-size: 13px; font-family: monospace; resize: vertical; box-sizing: border-box; background: #0f172a; color: #fff;"></textarea>
            </div>

            <div class="modal-footer">
                <button type="button" onclick="closeAnswerKeyModal()" style="background:#202c3f; color:#cbd5e1; border:1px solid #334155; padding:8px 16px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">취소</button>
                <button type="button" id="btnSubmitAnsKey" onclick="submitAnswerKeyModal()" style="background:#0284c7; color:#fff; border:none; padding:8px 18px; border-radius:6px; font-size:13px; font-weight:700; cursor:pointer;">정답표 적용</button>
            </div>
        </div>
    </div>

    <!-- 세션 만료 재로그인 모달 (다크 테마 일원화) -->
    <div class="modal-backdrop" id="reauthModal" style="display:none; align-items:center; justify-content:center; z-index:10002; background:rgba(10,15,26,0.85); backdrop-filter:blur(5px);">
        <div class="modal-card" style="background:#1a2538; color:#f8fafc; max-width:480px; width:90%; border-radius:14px; padding:28px 24px; text-align:center; border:1px solid #334155; box-shadow:0 20px 45px rgba(0,0,0,0.5);">
            <div style="font-size:40px; margin-bottom:10px;">🔒</div>
            <h3 style="margin:0 0 10px; font-size:1.25rem; font-weight:800; color:#fff;">로그인 세션 만료 안내</h3>
            <p style="margin:0 0 14px; font-size:0.92rem; color:#94a3b8; line-height:1.6;">
                장시간 자리를 비우시어 서버 로그인 세션이 만료되었습니다.
            </p>
            <div style="background:rgba(2,132,199,0.15); border:1px solid rgba(56,189,248,0.35); color:#bae6fd; padding:12px 14px; border-radius:8px; margin-bottom:18px; font-size:12.5px; text-align:left; line-height:1.55;">
                <strong style="display:block; margin-bottom:4px; font-size:13px; color:#38bdf8;">🛡️ 작성 중인 내용은 안전하게 보존되어 있습니다!</strong>
                새 창에서 로그인하시면 <strong>현재 편집 내용이 즉시 안전하게 자동 저장</strong>됩니다.
            </div>
            <div style="display:flex; flex-direction:column; gap:8px;">
                <button type="button" id="btnOpenReauthPopup" onclick="openReauthPopup()" style="background:#0284c7; color:#ffffff; border:none; padding:12px 18px; border-radius:8px; font-size:0.98rem; font-weight:700; cursor:pointer; box-shadow:0 4px 12px rgba(2,132,199,0.35); transition:all 0.2s;">
                    🔑 새 창에서 로그인하고 저장 완료하기
                </button>
                <button type="button" onclick="closeReauthModal()" style="background:#202c3f; color:#94a3b8; border:1px solid #334155; padding:9px 14px; border-radius:6px; font-size:0.86rem; font-weight:600; cursor:pointer;">
                    닫기 (나중에 저장)
                </button>
            </div>
            <div id="reauthStatusText" style="margin-top:12px; font-size:0.84rem; color:#94a3b8; min-height:18px;"></div>
        </div>
    </div>


    <script>

// ============================================================================
// UI/UX Renewal Helpers: Matching Accordion, Mobile View & Shortcuts
// ============================================================================
const matchingAccordionStates = {};

function toggleMatchingAccordion(idx) {
    if (matchingAccordionStates[idx] === undefined) {
        matchingAccordionStates[idx] = true; // 기본값은 펼침 (expanded)
    }
    matchingAccordionStates[idx] = !matchingAccordionStates[idx];
    const isExp = matchingAccordionStates[idx];
    const bodyEl = document.getElementById(`matching-body-${idx}`);
    const btnEl = document.getElementById(`matching-acc-btn-${idx}`);
    if (bodyEl) {
        bodyEl.style.display = isExp ? 'block' : 'none';
    }
    if (btnEl) {
        btnEl.innerText = isExp ? '▲ 접기' : '▼ 펼치기';
    }
    if (isExp && typeof renderMatchingCropPreviews === 'function') {
        setTimeout(renderMatchingCropPreviews, 50);
    }
}

function switchMobileView(mode) {
    const btnCanvas = document.getElementById('btnMobileViewCanvas');
    const btnSidebar = document.getElementById('btnMobileViewSidebar');
    if (mode === 'canvas') {
        document.body.classList.remove('mobile-view-sidebar');
        document.body.classList.add('mobile-view-canvas');
        if (btnCanvas) btnCanvas.classList.add('active');
        if (btnSidebar) btnSidebar.classList.remove('active');
        setTimeout(() => { if (typeof fitWidth === 'function') fitWidth(); }, 80);
    } else {
        document.body.classList.remove('mobile-view-canvas');
        document.body.classList.add('mobile-view-sidebar');
        if (btnSidebar) btnSidebar.classList.add('active');
        if (btnCanvas) btnCanvas.classList.remove('active');
    }
}

// Ctrl + S 전역 단축키 바인딩 (저장)
window.addEventListener('keydown', function(e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        e.preventDefault();
        saveTemplate();
    }
});

// ============================================================================
// 마우스 드래그 좌우 너비 조절 (Splitter Resizer) & 로컬스토리지 복원
// ============================================================================
function initSplitterResizer() {
    const resizer = document.getElementById('editorResizer');
    const sidebar = document.querySelector('.sidebar');
    if (!resizer || !sidebar) return;

    // 이전에 저장된 사용자 너비 복원
    try {
        const savedW = localStorage.getItem('editor_sidebar_width');
        if (savedW && window.innerWidth >= 768) {
            const numW = parseInt(savedW, 10);
            const maxAllowed = window.innerWidth - 320;
            if (!isNaN(numW) && numW >= 280 && numW <= maxAllowed) {
                sidebar.style.width = numW + 'px';
            }
        }
    } catch (e) {}

    let isDragging = false;
    let startX = 0;
    let startWidth = 0;

    resizer.addEventListener('mousedown', function(e) {
        if (window.innerWidth < 768) return;
        isDragging = true;
        startX = e.clientX;
        startWidth = sidebar.getBoundingClientRect().width;

        resizer.classList.add('is-dragging');
        document.body.style.userSelect = 'none';
        document.body.style.cursor = 'col-resize';
        e.preventDefault();
    });

    window.addEventListener('mousemove', function(e) {
        if (!isDragging) return;
        const dx = e.clientX - startX;
        let newWidth = startWidth - dx; // 마우스를 왼쪽으로 당기면 사이드바 너비 증가

        const minWidth = 280;
        const maxWidth = Math.max(minWidth, window.innerWidth - 320);

        if (newWidth < minWidth) newWidth = minWidth;
        if (newWidth > maxWidth) newWidth = maxWidth;

        sidebar.style.width = newWidth + 'px';
    });

    window.addEventListener('mouseup', function() {
        if (!isDragging) return;
        isDragging = false;
        resizer.classList.remove('is-dragging');
        document.body.style.userSelect = '';
        document.body.style.cursor = '';

        const finalWidth = Math.round(sidebar.getBoundingClientRect().width);
        try {
            localStorage.setItem('editor_sidebar_width', finalWidth);
        } catch (e) {}

        // 캔버스 크기 재계산 및 뷰포트 재드로우
        if (typeof draw === 'function') {
            requestAnimationFrame(draw);
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSplitterResizer);
} else {
    initSplitterResizer();
}



        const templateId = <?= $id ?>;

        const canvas = document.getElementById('editorCanvas');

        const ctx = canvas.getContext('2d');

        const roiListContainer = document.getElementById('roiList');

        const pageTabsContainer = document.getElementById('pageTabs');



        // SSOT Contract A: 페이지 목록

        let pages = <?= json_encode($pagesData, JSON_UNESCAPED_UNICODE) ?>;

        let activePageIndex = 0;

        let pageImages = {}; // 캐시: { [pageIndex]: HTMLImageElement }



        // SSOT Contract B: 문항 목록 (page_uid 영구 바인딩)

        let rawRois = <?= json_encode($roiData, JSON_UNESCAPED_UNICODE) ?>;

        let rois = (Array.isArray(rawRois) ? rawRois : []).map((r, i) => {

            const pageNum = parseInt(r.page) || 1;

            const matchedPage = pages.find(p => p.page_uid === r.page_uid) || pages[pageNum - 1] || pages[0];

            const rawId = r.id || (i + 1);

            const subId = r.sub_id || null;

            const displayNum = r.display_num || (subId ? `${rawId}-${subId}` : `${rawId}`);

            return {

                id: rawId,

                sub_id: subId,

                display_num: displayNum,

                page_uid: r.page_uid || (matchedPage ? matchedPage.page_uid : 'p_1_default'),

                page: matchedPage ? matchedPage.page_num : pageNum,

                num_roi: r.num_roi || { x: r.x || 50, y: r.y || 50, w: 50, h: 30 },

                ans_roi: r.ans_roi || { x: (r.x ? r.x + 60 : 110), y: r.y || 50, w: r.w || 60, h: r.h || 35 },

                ans_rois: Array.isArray(r.ans_rois) ? r.ans_rois : null,

                type: r.type || 'objective',

                sub_type: r.sub_type || r.type || 'objective',

                answer: r.answer || '',

                score: typeof r.score === 'number' ? r.score : 0,

                has_partial_score: Boolean(r.has_partial_score),

                sub_scores: (typeof r.sub_scores === 'object' && r.sub_scores !== null) ? r.sub_scores : {},

                criteria: r.criteria || '',

                matching_direction: r.matching_direction || 'auto',

                matching_info: r.matching_info || null

            };

        });



        let targetScore = 100;

        let currentStage = 'NUM';

        let tempNumRoi = null;

        let hoveredRoiIndex = null;



        let dragMode = null;

        let activeTarget = null;

        let dragStartPos = { x: 0, y: 0 };

        let initialRect = null;

        let selectedRoiIndex = null;

        let addAnsTargetIndex = null; // 추가 소문항/다답형 답안 드로잉 대기 대상 인덱스



        // 개인정보 보호 마스킹 영역 상태 관리 (단 1개의 통합 직사각형)

        let privacyMaskRois = <?= json_encode($privacyMaskData, JSON_UNESCAPED_UNICODE) ?> || [];

        let selectedMaskIndex = null;



        const HANDLE_SIZE = 8;



        // 미분석 선잇기 문항 자동 감지 및 백그라운드 Gemini 분석 트리거

        function checkAutoAnalyzeMatchingLines() {

            rois.forEach((r, idx) => {

                if (getDisplayType(r) === 'matching_line' && (!r.matching_info || !r.matching_info.source_dots || r.matching_info.source_dots.length === 0)) {

                    setTimeout(() => triggerGeminiMatchingAnalysis(idx), 200 * (idx + 1));

                }

            });

        }



        // 실행 취소(Undo) 히스토리 스택

        const undoStack = [];

        const MAX_UNDO = 30;

        let roiSnapshotBeforeDrag = null;



        function pushUndoState(snapshot = null) {

            const stateToPush = snapshot ? snapshot : JSON.parse(JSON.stringify(rois));

            undoStack.push(stateToPush);

            if (undoStack.length > MAX_UNDO) {

                undoStack.shift();

            }

        }



        function undo() {

            if (undoStack.length === 0) {

                showToast("더 이상 실행 취소할 작업이 없습니다.");

                return;

            }

            rois = undoStack.pop();

            selectedRoiIndex = null;

            tempNumRoi = null;

            currentStage = 'NUM';

            draw();

            renderSidebar();

            renderPageTabs();

            showToast("실행 취소(Undo)되었습니다.");

        }



        // 현재 활성 페이지 기준으로 신규 문항 생성 시 부여될 스마트 번호 계산

        function getNextQuestionNumberForActivePage() {

            const currentPg = pages[activePageIndex];

            if (!currentPg) return rois.length + 1;

            let insertIdx = -1;

            for (let i = rois.length - 1; i >= 0; i--) {

                if (rois[i].page_uid === currentPg.page_uid || rois[i].page === currentPg.page_num) {

                    insertIdx = i + 1;

                    break;

                }

            }

            if (insertIdx === -1) {

                for (let i = 0; i < rois.length; i++) {

                    const rPageIdx = pages.findIndex(p => p.page_uid === rois[i].page_uid || p.page_num === rois[i].page);

                    if (rPageIdx > activePageIndex) {

                        insertIdx = i;

                        break;

                    }

                }

                if (insertIdx === -1) insertIdx = rois.length;

            }

            return insertIdx + 1;

        }



        // 키보드 단축키 (문항 생성 취소, 문항 삭제, Undo 등)

        window.addEventListener('keydown', (e) => {

            if (['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) return;



            // 1. Ctrl + Z (또는 Cmd + Z) 실행 취소

            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {

                e.preventDefault();

                if (tempNumRoi !== null || currentStage === 'ANS') {

                    // 번호 상자만 그린 상태에서 Ctrl+Z: 번호 지정 취소

                    tempNumRoi = null;

                    currentStage = 'NUM';

                    draw();

                    showToast("문항 번호 지정이 취소되었습니다.");

                } else {

                    // 일반 Undo 실행

                    undo();

                }

                return;

            }



            // 2. ESC (Escape): 번호 상자 취소, 추가 답안 모드 종료 또는 선택 해제

            if (e.key === 'Escape') {

                e.preventDefault();

                if (addAnsTargetIndex !== null) {

                    addAnsTargetIndex = null;

                    currentStage = 'NUM';

                    reindexRois();

                    draw();

                    renderSidebar();

                } else if (tempNumRoi !== null || currentStage === 'ANS') {

                    tempNumRoi = null;

                    currentStage = 'NUM';

                    draw();

                    showToast("문항 번호 지정이 취소되었습니다.");

                } else if (selectedMaskIndex !== null && privacyMaskRois[selectedMaskIndex]) {

                    e.preventDefault();

                    privacyMaskRois.splice(selectedMaskIndex, 1);

                    selectedMaskIndex = null;

                    draw();

                    showToast('🛡️ 개인정보 마스킹 영역이 삭제되었습니다.');

                    return;

                }

                if (selectedRoiIndex !== null) {

                    selectedRoiIndex = null;

                    draw();

                    renderSidebar();

                }

                return;

            }



            // 3. Delete / Backspace: 번호 상자 취소 또는 선택 문항 삭제

            if (e.key === 'Delete' || e.key === 'Backspace') {

                if (tempNumRoi !== null || currentStage === 'ANS') {

                    e.preventDefault();

                    tempNumRoi = null;

                    currentStage = 'NUM';

                    draw();

                    showToast("문항 번호 지정이 취소되었습니다.");

                    return;

                }

                if (selectedMaskIndex !== null && privacyMaskRois[selectedMaskIndex]) {

                    e.preventDefault();

                    privacyMaskRois.splice(selectedMaskIndex, 1);

                    selectedMaskIndex = null;

                    draw();

                    showToast('🛡️ 개인정보 마스킹 영역이 삭제되었습니다.');

                    return;

                }

                if (selectedRoiIndex !== null) {

                    e.preventDefault();

                    deleteRoi(selectedRoiIndex);

                    selectedRoiIndex = null;

                    showToast("선택된 문항 영역이 삭제되었습니다.");

                    return;

                }

            }

        });



        // 페이지 네비게이션 렌더링 및 첫 페이지 로드

        renderPageTabs();

        loadPage(0);



        function renderPageTabs() {

            pageTabsContainer.innerHTML = "";

            pages.forEach((page, idx) => {

                const count = rois.filter(r => r.page_uid === page.page_uid).length;

                const btn = document.createElement('button');

                btn.type = 'button';

                btn.className = `page-tab-btn ${idx === activePageIndex ? 'active' : ''}`;

                btn.innerHTML = `📄 ${page.title || (page.page_num + '쪽')} <span class="tab-badge">${count}문항</span>`;

                btn.onclick = () => switchPage(idx);

                pageTabsContainer.appendChild(btn);

            });

        }



        function switchPage(idx) {

            if (idx < 0 || idx >= pages.length) return;

            activePageIndex = idx;

            currentStage = 'NUM';

            tempNumRoi = null;

            selectedRoiIndex = null;

            renderPageTabs();

            loadPage(idx);

        }



        function loadPage(idx) {

            const page = pages[idx];

            if (!page) return;



            if (pageImages[idx] && pageImages[idx].complete) {

                applyCanvasImage(pageImages[idx]);

            } else {

                const img = new Image();

                img.onload = () => {

                    pageImages[idx] = img;

                    applyCanvasImage(img);

                    checkAutoAnalyzeMatchingLines();

                };

                img.onerror = () => {

                    console.error("이미지 로드 실패:", page.image_path);

                    showToast(`⚠️ ${page.page_num || (idx + 1)}쪽 이미지를 불러오지 못했습니다. 경로를 확인해주세요.`, 5000);

                };

                img.src = page.image_path;

            }

        }



        let currentZoom = 1.0;



        function setZoom(scale) {

            currentZoom = Math.min(Math.max(scale, 0.3), 3.0);

            applyZoom();

        }



        function applyZoom() {

            if (!canvas.width) return;

            const displayW = Math.round(canvas.width * currentZoom);

            const displayH = Math.round(canvas.height * currentZoom);

            canvas.style.width = displayW + 'px';

            canvas.style.height = displayH + 'px';

            const badge = document.getElementById('zoomBadge');

            if (badge) badge.innerText = Math.round(currentZoom * 100) + '%';

        }



        function zoomIn() {

            setZoom(currentZoom + 0.1);

        }



        function zoomOut() {

            setZoom(currentZoom - 0.1);

        }



        function zoomReset() {

            setZoom(1.0);

        }



        function fitWidth() {

            const container = document.querySelector('.canvas-container');

            if (!container || !canvas.width) return;

            const availableW = container.clientWidth - 16;

            if (availableW > 0) {

                const scale = availableW / canvas.width;

                setZoom(scale);

            }

        }



        function fitPage() {

            const container = document.querySelector('.canvas-container');

            if (!container || !canvas.width || !canvas.height) return;

            const availableW = container.clientWidth - 20;

            const availableH = container.clientHeight - 20;

            if (availableW > 0 && availableH > 0) {

                const scale = Math.min(availableW / canvas.width, availableH / canvas.height);

                setZoom(scale);

            }

        }



        function applyCanvasImage(img) {

            canvas.width = img.naturalWidth || 1200;

            canvas.height = img.naturalHeight || 1700;

            fitWidth();

            draw();

            renderSidebar();

        }



        canvas.addEventListener('mousedown', onMouseDown);

        canvas.addEventListener('mousemove', onMouseMove);

        canvas.addEventListener('mouseup', onMouseUp);

        canvas.addEventListener('mouseleave', () => { 

            if (!dragMode) {

                canvas.style.cursor = 'default';

                draw(); 

            }

        });

        canvas.addEventListener('wheel', onWheel, { passive: false });



        function onMouseDown(e) {

            const pos = getCanvasPos(e);

            dragStartPos = { x: pos.x, y: pos.y };

            // [사용자 편의 제스처] Ctrl(또는 Cmd) + 클릭 시 해당 위치 문항에 소문항 즉시 추가
            if (e.ctrlKey || e.metaKey) {
                handleAddSubItemAtPos(pos.x, pos.y);
                return;
            }

            // 소문항 추가 모드일 때는 기존 상자 선택/이동을 막고 바로 새 답란 드래그
            if (addAnsTargetIndex !== null && rois[addAnsTargetIndex]) {
                selectedRoiIndex = addAnsTargetIndex;
                dragMode = 'DRAW';
                return;
            }

            const target = findRoiAtPos(pos.x, pos.y);



            if (target) {

                roiSnapshotBeforeDrag = JSON.parse(JSON.stringify(rois));

                activeTarget = target;



                if (target.isAnchorDot) {

                    selectedRoiIndex = target.itemIndex;

                    dragMode = 'ANCHOR_DOT';

                    draw();

                    renderSidebar();

                    return;

                }



                const rect = getTargetRect(target);

                initialRect = { ...rect };



                if (target.handle) {

                    selectedRoiIndex = target.itemIndex;

                    dragMode = 'RESIZE';

                    draw();

                    renderSidebar();

                } else {

                    dragMode = 'MOVE';

                }

                return;

            }



            selectedRoiIndex = null;

            renderSidebar();

            dragMode = 'DRAW';

        }



        function onMouseMove(e) {

            const pos = getCanvasPos(e);

            // [사용자 편의 제스처] Ctrl 키가 눌려있을 때 소문항 추가 프리뷰 제공 (대상 문항 유형 색·번호 미리보기)
            if ((e.ctrlKey || e.metaKey) && !dragMode) {
                canvas.style.cursor = 'copy';
                const matched = findSubItemTargetAtPos(pos.x, pos.y);
                hoveredRoiIndex = matched ? matched.index : null;
                draw();
                const previewW = 60, previewH = 35;
                let strokeCol = '#7c3aed';
                let fillCol = 'rgba(124, 58, 237, 0.2)';
                let previewLabel = '[Ctrl+클릭: 소문항 추가]';
                if (matched && matched.roi) {
                    const targetItem = matched.roi;
                    const targetType = targetItem.type === 'sub_item' ? (targetItem.sub_type || 'objective') : (targetItem.type || 'objective');
                    const tStyle = getCanvasTypeStyle(targetType);
                    strokeCol = tStyle.color;
                    fillCol = tStyle.dragFill;
                    const pk = targetItem.num_roi ? `${targetItem.page_uid}_${Math.round(targetItem.num_roi.x)}_${Math.round(targetItem.num_roi.y)}` : null;
                    const subCount = pk ? rois.filter(rx => rx.num_roi && `${rx.page_uid}_${Math.round(rx.num_roi.x)}_${Math.round(rx.num_roi.y)}` === pk).length : 1;
                    previewLabel = `+ Q${targetItem.id}-${subCount + 1} ${tStyle.tag}`;
                }
                ctx.save();
                ctx.lineWidth = 2;
                ctx.strokeStyle = strokeCol;
                ctx.setLineDash([4, 4]);
                ctx.fillStyle = fillCol;
                ctx.fillRect(pos.x - previewW / 2, pos.y - previewH / 2, previewW, previewH);
                ctx.strokeRect(pos.x - previewW / 2, pos.y - previewH / 2, previewW, previewH);
                ctx.setLineDash([]);
                ctx.restore();
                drawCanvasLabelPill(ctx, previewLabel, pos.x - previewW / 2, pos.y - previewH / 2 - 5, strokeCol, 1);
                return;
            }



            if (dragMode === 'ANCHOR_DOT' && activeTarget) {

                canvas.style.cursor = 'grabbing';

                const item = rois[activeTarget.itemIndex];

                if (item && item.ans_roi && activeTarget.dot) {

                    const ar = item.ans_roi;

                    const relX = Math.max(0, Math.min(ar.w, pos.x - ar.x));

                    const relY = Math.max(0, Math.min(ar.h, pos.y - ar.y));

                    activeTarget.dot.roi_norm_x = (ar.w > 0) ? (relX / ar.w) : 0;

                    activeTarget.dot.roi_norm_y = (ar.h > 0) ? (relY / ar.h) : 0;

                    activeTarget.dot.abs_x = ar.x + relX;

                    activeTarget.dot.abs_y = ar.y + relY;

                    draw();

                    renderMatchingCropPreviews();

                }

                return;

            }



            if (dragMode === 'RESIZE' && activeTarget) {

                const rect = getTargetRect(activeTarget);

                const dx = pos.x - dragStartPos.x;

                const dy = pos.y - dragStartPos.y;

                const minSize = 15;



                switch (activeTarget.handle) {

                    case 'br':

                        rect.w = Math.max(minSize, initialRect.w + dx);

                        rect.h = Math.max(minSize, initialRect.h + dy);

                        break;

                    case 'bl':

                        const newW_bl = Math.max(minSize, initialRect.w - dx);

                        rect.x = initialRect.x + (initialRect.w - newW_bl);

                        rect.w = newW_bl;

                        rect.h = Math.max(minSize, initialRect.h + dy);

                        break;

                    case 'tr':

                        rect.w = Math.max(minSize, initialRect.w + dx);

                        const newH_tr = Math.max(minSize, initialRect.h - dy);

                        rect.y = initialRect.y + (initialRect.h - newH_tr);

                        rect.h = newH_tr;

                        break;

                    case 'tl':

                        const newW_tl = Math.max(minSize, initialRect.w - dx);

                        rect.x = initialRect.x + (initialRect.w - newW_tl);

                        rect.w = newW_tl;

                        const newH_tl = Math.max(minSize, initialRect.h - dy);

                        rect.y = initialRect.y + (initialRect.h - newH_tl);

                        rect.h = newH_tl;

                        break;

                }

                draw();

                return;

            }



            if (dragMode === 'MOVE' && activeTarget) {

                const rect = getTargetRect(activeTarget);

                rect.x = initialRect.x + (pos.x - dragStartPos.x);

                rect.y = initialRect.y + (pos.y - dragStartPos.y);

                draw();

                return;

            }



            const isAddingSub = (addAnsTargetIndex !== null && rois[addAnsTargetIndex]);
            const isNumStage = (currentStage === 'NUM' && !isAddingSub);

            const defaultW = isNumStage ? 50 : 60;

            const defaultH = isNumStage ? 30 : 35;



            if (dragMode === 'DRAW') {

                draw();

                const rawW = pos.x - dragStartPos.x;

                const rawH = pos.y - dragStartPos.y;

                const w = Math.abs(rawW);

                const h = Math.abs(rawH);



                ctx.lineWidth = 2;

                let subPreviewStyle = null;
                if (isAddingSub) {
                    const targetItem = rois[addAnsTargetIndex];
                    const targetType = targetItem.type === 'sub_item' ? (targetItem.sub_type || 'objective') : (targetItem.type || 'objective');
                    subPreviewStyle = getCanvasTypeStyle(targetType);
                }

                ctx.strokeStyle = subPreviewStyle ? subPreviewStyle.color : (isNumStage ? '#ffc107' : '#007bff');



                const rectX = (w < 10 && h < 10) ? (pos.x - defaultW / 2) : Math.min(dragStartPos.x, pos.x);

                const rectY = (w < 10 && h < 10) ? (pos.y - defaultH / 2) : Math.min(dragStartPos.y, pos.y);

                const rectW = (w < 10 && h < 10) ? defaultW : w;

                const rectH = (w < 10 && h < 10) ? defaultH : h;



                ctx.strokeRect(rectX, rectY, rectW, rectH);



                // 드래그 중인 상자 상단에 프리뷰 번호 렌더링
                if (isAddingSub && subPreviewStyle) {
                    const targetItem = rois[addAnsTargetIndex];
                    const pk = targetItem.num_roi ? `${targetItem.page_uid}_${Math.round(targetItem.num_roi.x)}_${Math.round(targetItem.num_roi.y)}` : null;
                    const subCount = pk ? rois.filter(rx => rx.num_roi && `${rx.page_uid}_${Math.round(rx.num_roi.x)}_${Math.round(rx.num_roi.y)}` === pk).length : 1;
                    drawCanvasLabelPill(ctx, `Q${targetItem.id}-${subCount + 1} ${subPreviewStyle.tag}`, rectX, rectY - 5, subPreviewStyle.color);
                } else {
                    const nextQNum = getNextQuestionNumberForActivePage();
                    ctx.fillStyle = isNumStage ? '#ffc107' : '#007bff';
                    ctx.font = isNumStage ? 'bold 16px sans-serif' : 'bold 14px sans-serif';
                    ctx.fillText(isNumStage ? `문항 ${nextQNum}` : `문항 ${nextQNum} 답안`, rectX, rectY - 5);
                }

                return;

            }



            if (addAnsTargetIndex !== null && rois[addAnsTargetIndex]) {

                const targetItem = rois[addAnsTargetIndex];

                canvas.style.cursor = 'crosshair';

                draw();

                const targetType = targetItem.type === 'sub_item' ? (targetItem.sub_type || 'objective') : (targetItem.type || 'objective');
                const tStyle = getCanvasTypeStyle(targetType);
                const themeColor = tStyle.color;
                const fillColor = tStyle.dragFill;



                const boxW = 60, boxH = 35;

                const boxX = pos.x - boxW / 2;

                const boxY = pos.y - boxH / 2;



                ctx.save();

                ctx.lineWidth = 2;

                ctx.strokeStyle = themeColor;

                ctx.setLineDash([4, 4]);

                ctx.fillStyle = fillColor;

                ctx.fillRect(boxX, boxY, boxW, boxH);

                ctx.strokeRect(boxX, boxY, boxW, boxH);

                ctx.setLineDash([]);



                let label = '';

                if (isComp) {

                    const ansCount = Array.isArray(targetItem.ans_rois) ? targetItem.ans_rois.length : 1;

                    label = `Q${targetItem.id} 답-${ansCount + 1} ${tStyle.tag}`;

                } else {

                    const pk = targetItem.num_roi ? `${targetItem.page_uid}_${Math.round(targetItem.num_roi.x)}_${Math.round(targetItem.num_roi.y)}` : null;

                    const subCount = pk ? rois.filter(rx => rx.num_roi && `${rx.page_uid}_${Math.round(rx.num_roi.x)}_${Math.round(rx.num_roi.y)}` === pk).length : 1;

                    label = `Q${targetItem.id}-${subCount + 1} ${tStyle.tag}`;

                }



                ctx.font = 'bold 12px sans-serif';

                const txtW = ctx.measureText(label).width;

                const pillX = boxX;

                const pillY = boxY - 22;

                const pillW = txtW + 12;

                const pillH = 18;



                ctx.fillStyle = 'rgba(20, 20, 24, 0.88)';

                if (ctx.roundRect) {

                    ctx.beginPath();

                    ctx.roundRect(pillX, pillY, pillW, pillH, 4);

                    ctx.fill();

                    ctx.strokeStyle = themeColor;

                    ctx.lineWidth = 1;

                    ctx.stroke();

                } else {

                    ctx.fillRect(pillX, pillY, pillW, pillH);

                    ctx.strokeStyle = themeColor;

                    ctx.strokeRect(pillX, pillY, pillW, pillH);

                }



                ctx.fillStyle = themeColor;

                ctx.fillText(label, pillX + 6, pillY + 13);

                ctx.restore();

                return;

            }



            const hoveredTarget = findRoiAtPos(pos.x, pos.y);
            hoveredRoiIndex = hoveredTarget ? hoveredTarget.itemIndex : null;

            if (hoveredTarget) {

                if (hoveredTarget.isAnchorDot) {

                    canvas.style.cursor = 'grab';

                } else if (hoveredTarget.handle) {

                    canvas.style.cursor = (hoveredTarget.handle === 'tl' || hoveredTarget.handle === 'br') ? 'nwse-resize' : 'nesw-resize';

                } else {

                    canvas.style.cursor = 'pointer';

                }

                draw();

                if (hoveredTarget.isAnchorDot && hoveredTarget.dot) {
                    const item = rois[hoveredTarget.itemIndex];
                    if (item && item.ans_roi) {
                        const pt = getMatchingDotCanvasPos(item, hoveredTarget.dot);
                        ctx.save();
                        ctx.beginPath();
                        ctx.arc(pt.x, pt.y, 11, 0, Math.PI * 2);
                        ctx.strokeStyle = "#38bdf8";
                        ctx.lineWidth = 2.5;
                        ctx.shadowColor = "#38bdf8";
                        ctx.shadowBlur = 8;
                        ctx.stroke();
                        ctx.restore();
                    }
                }

            } else {

                canvas.style.cursor = 'crosshair';

                draw();

                ctx.lineWidth = 2;

                ctx.strokeStyle = isNumStage ? '#ffc107' : '#007bff';

                ctx.setLineDash([4, 4]);

                ctx.strokeRect(pos.x - defaultW / 2, pos.y - defaultH / 2, defaultW, defaultH);

                ctx.setLineDash([]);

            }

        }



        function onMouseUp(e) {

            const pos = getCanvasPos(e);

            const distMoved = Math.hypot(pos.x - dragStartPos.x, pos.y - dragStartPos.y);



            if (dragMode === 'ANCHOR_DOT' && activeTarget) {

                const item = rois[activeTarget.itemIndex];

                if (item && item.ans_roi && activeTarget.dot) {

                    snapDotToNearestDarkBullet(item, activeTarget.dot);

                }

                if (roiSnapshotBeforeDrag) {

                    pushUndoState(roiSnapshotBeforeDrag);

                    roiSnapshotBeforeDrag = null;

                }

                dragMode = null;

                activeTarget = null;

                draw();

                renderSidebar();

                renderMatchingCropPreviews();

                return;

            }



            if (dragMode === 'MOVE' && activeTarget) {

                if (distMoved < 5) {

                    // Click without drag: 단순 선택/포커싱만 수행 (정답 영역 클릭 시 문제 유형 변경 방지)

                    if (activeTarget.roiType === 'num_roi') {

                        selectedRoiIndex = (selectedRoiIndex === activeTarget.itemIndex) ? null : activeTarget.itemIndex;

                        renderSidebar();

                        draw();

                    } else if (activeTarget.roiType === 'ans_roi' || activeTarget.roiType === 'ans_rois') {

                        selectedRoiIndex = activeTarget.itemIndex;

                        // [사용자 요구 반영] 답안 영역 안을 마우스 클릭할 때 문제 유형 순환 변경 (소문항 포함)
                        cycleRoiType(activeTarget.itemIndex);

                    }

                } else {

                    // 드래그 이동 완료

                    if (roiSnapshotBeforeDrag) {

                        pushUndoState(roiSnapshotBeforeDrag);

                        roiSnapshotBeforeDrag = null;

                    }

                    selectedRoiIndex = activeTarget.itemIndex;

                }

            }



            if (dragMode === 'RESIZE' && activeTarget) {

                if (roiSnapshotBeforeDrag) {

                    pushUndoState(roiSnapshotBeforeDrag);

                    roiSnapshotBeforeDrag = null;

                }

            }



            if (dragMode === 'DRAW') {

                const w = Math.abs(pos.x - dragStartPos.x);

                const h = Math.abs(pos.y - dragStartPos.y);



                let x, y, finalW, finalH;

                const isNumStage = (currentStage === 'NUM' && addAnsTargetIndex === null);

                const defaultW = isNumStage ? 50 : 60;

                const defaultH = isNumStage ? 30 : 35;



                if (w < 10 && h < 10) {

                    finalW = defaultW;

                    finalH = defaultH;

                    x = pos.x - defaultW / 2;

                    y = pos.y - defaultH / 2;

                } else {

                    finalW = w;

                    finalH = h;

                    x = Math.min(dragStartPos.x, pos.x);

                    y = Math.min(dragStartPos.y, pos.y);

                }



                if (addAnsTargetIndex !== null && rois[addAnsTargetIndex]) {

                    // 기존 문항에 추가 답안 영역 또는 소문항 등록

                    pushUndoState();

                    const targetItem = rois[addAnsTargetIndex];

                    const targetId = targetItem.id;

                    const newRect = { x, y, w: finalW, h: finalH };



                    // 소문항(sub_item) 추가

                    targetItem.type = 'sub_item';

                    targetItem.sub_type = targetItem.sub_type || 'objective';



                        let insertPos = addAnsTargetIndex + 1;

                        while (insertPos < rois.length && rois[insertPos].type === 'sub_item' && rois[insertPos].id === targetId) {

                            insertPos++;

                        }

                        const newSub = {

                            id: targetId,

                            page_uid: targetItem.page_uid,

                            page: targetItem.page,

                            num_roi: targetItem.num_roi,

                            ans_roi: newRect,

                            ans_rois: null,

                            type: 'sub_item',

                            sub_type: targetItem.sub_type || 'objective',

                            answer: '',

                            score: 0,

                            has_partial_score: targetItem.has_partial_score !== undefined ? targetItem.has_partial_score : true

                        };

                        rois.splice(insertPos, 0, newSub);

                    // ponytail: 연속 추가 모드 유지 (휠 또는 ESC로 종료 시까지 대기)

                    reindexRois();

                    const refreshedIdx = rois.findIndex(rx => rx.page_uid === targetItem.page_uid && rx.id === targetId);

                    if (refreshedIdx !== -1) {

                        addAnsTargetIndex = refreshedIdx;

                        selectedRoiIndex = refreshedIdx;

                    }

                } else if (currentStage === 'NUM') {

                    tempNumRoi = { x, y, w: finalW, h: finalH };

                    currentStage = 'ANS';

                } else {

                    pushUndoState(); // 신규 문항 추가 직전 상태 저장

                    const currentPg = pages[activePageIndex];

                    // 스마트 번호 매김: 현재 페이지의 마지막 문항 바로 뒤에 삽입

                    let insertIdx = -1;

                    for (let i = rois.length - 1; i >= 0; i--) {

                        if (rois[i].page_uid === currentPg.page_uid || rois[i].page === currentPg.page_num) {

                            insertIdx = i + 1;

                            break;

                        }

                    }

                    if (insertIdx === -1) {

                        for (let i = 0; i < rois.length; i++) {

                            const rPageIdx = pages.findIndex(p => p.page_uid === rois[i].page_uid || p.page_num === rois[i].page);

                            if (rPageIdx > activePageIndex) {

                                insertIdx = i;

                                break;

                            }

                        }

                        if (insertIdx === -1) insertIdx = rois.length;

                    }



                    const newRoi = {

                        id: insertIdx + 1,

                        page_uid: currentPg.page_uid,

                        page: currentPg.page_num,

                        num_roi: tempNumRoi,

                        ans_roi: { x, y, w: finalW, h: finalH },

                        type: 'objective',

                        answer: '',

                        score: 0

                    };

                    rois.splice(insertIdx, 0, newRoi);

                    reindexRois();

                    selectedRoiIndex = insertIdx;

                    tempNumRoi = null;

                    currentStage = 'NUM';

                }

            }



            dragMode = null;

            activeTarget = null;

            initialRect = null;

            draw();

            renderSidebar();

            renderPageTabs();

        }



        function onWheel(e) {

            // ponytail: 추가 소문항/답안 모드 중 마우스 휠을 굴리면 모드 종료 -> 새 문항 번호(NUM) 모드로 복귀

            if (addAnsTargetIndex !== null) {

                e.preventDefault();

                addAnsTargetIndex = null;

                currentStage = 'NUM';

                reindexRois();

                draw();

                renderSidebar();

                return;

            }

            // 시험지 스크롤과 충돌하는 마우스 휠에 의한 문제 유형 변경 동작은 제거됨 (답안 영역 클릭으로 대체)

        }



        // Phase 3 헬퍼 함수 정의

        function escapeHtml(str) {

            if (!str) return '';

            return String(str)

                .replace(/&/g, '&amp;')

                .replace(/</g, '&lt;')

                .replace(/>/g, '&gt;')

                .replace(/"/g, '&quot;')

                .replace(/'/g, '&#039;');

        }



        // 선 잇기 정답 문자열 실시간 파싱 ((1)-㉢, (2)-㉡, (3)-㉠ 또는 1-ㄷ, 2-ㄴ, 3-ㄱ 또는 1 ➔ ㉢)

        function parseMatchingPairs(ansText) {

            if (!ansText || typeof ansText !== 'string') return [];

            const text = ansText.trim();

            const pairs = [];

            // [수정 E] 줄바꿈 분리 없이 텍스트 전체에서 글로벌 매칭 — 한 줄 복수 쌍도 개별 추출
            const regex = /[\(（]?(\d+)[\)）]?[\s*\-➔→=~:>]*([㉠-㉭ㄱ-ㅎ가-힣\w]+)/gu;
            let m;
            while ((m = regex.exec(text)) !== null) {
                pairs.push({ from: '(' + m[1] + ')', to: m[2], raw: m[0] });
            }

            return pairs;

        }



        // 4대 문항 표준 유형 매핑 (하위 호환 지원)

        function getDisplayType(r) {
            if (!r) return 'objective';
            // QUESTION TYPE SYSTEM 기준: type을 재변환하지 않고 그대로 표시한다.
            // 단답형/주관식 type 통일(short_answer/subjective) 이후이므로
            // type 값을 그대로 노출한다.
            // [수정 C] 소문항은 r.type === 'sub_item'일 때 r.sub_type으로 실제 세부 유형 노출
            if (r.type === 'sub_item') {
                return r.sub_type || 'short_answer';
            }
            return r.type || 'objective';
        }



        // 점 배치(2행 vs 2열) 판별 → 연결선 방향 결정 보조
        // 용어 정의: 연결선의 방향 기준으로 horizontal/vertical 구분
        //   - 2행 배치(위쪽 행 + 아래쪽 행) → 연결선 상하(세로) → 'vertical'
        //   - 2열 배치(왼쪽 열 + 오른쪽 열) → 연결선 좌우(가로) → 'horizontal'
        function detectDotArrangement(sDots, tDots, r) {
            const toAbs = (d, ar) => ({
                x: d.abs_x != null ? d.abs_x : (d.roi_norm_x != null && ar ? d.roi_norm_x * ar.w + ar.x : 0),
                y: d.abs_y != null ? d.abs_y : (d.roi_norm_y != null && ar ? d.roi_norm_y * ar.h + ar.y : 0)
            });
            if (!sDots || !tDots || sDots.length < 2 || tDots.length < 2) return null;
            const ar = r ? r.ans_roi : null;
            const sAbs = sDots.map(d => toAbs(d, ar));
            const tAbs = tDots.map(d => toAbs(d, ar));
            const sXRange = Math.max(...sAbs.map(p => p.x)) - Math.min(...sAbs.map(p => p.x));
            const sYRange = Math.max(...sAbs.map(p => p.y)) - Math.min(...sAbs.map(p => p.y));
            const tXRange = Math.max(...tAbs.map(p => p.x)) - Math.min(...tAbs.map(p => p.x));
            const tYRange = Math.max(...tAbs.map(p => p.y)) - Math.min(...tAbs.map(p => p.y));

            // 각 그룹 내부 점들의 분포 (비율 기반)
            const isColumnLayout = (sXRange < sYRange * 0.6 && tXRange < tYRange * 0.6);
            const isRowLayout = (sYRange < sXRange * 0.6 && tYRange < tXRange * 0.6);
            if (isColumnLayout && !isRowLayout) return 'horizontal';
            if (isRowLayout && !isColumnLayout) return 'vertical';

            // 그룹 간 중심점(centroid) 거리 비교
            const sCx = sAbs.reduce((a, b) => a + b.x, 0) / sAbs.length;
            const sCy = sAbs.reduce((a, b) => a + b.y, 0) / sAbs.length;
            const tCx = tAbs.reduce((a, b) => a + b.x, 0) / tAbs.length;
            const tCy = tAbs.reduce((a, b) => a + b.y, 0) / tAbs.length;
            const dx = Math.abs(tCx - sCx);
            const dy = Math.abs(tCy - sCy);
            if (dy > dx * 1.2) return 'vertical';
            if (dx > dy * 1.2) return 'horizontal';
            return dy >= dx ? 'vertical' : 'horizontal';
        }

        function handleAnswerInput(idx, val) {

            const r = rois[idx];

            if (!r) return;

            r.answer = val;



            if (getDisplayType(r) === 'matching_line') {

                console.log('[Q16 DEBUG] handleAnswerInput', { idx, displayNum: r.display_num, answer: r.answer });
                const previewPairs = parseMatchingPairs(r.answer);
                console.log('[Q16 DEBUG] parseMatchingPairs 결과', { count: previewPairs.length, pairs: previewPairs });

                const previewEl = document.getElementById(`matching-preview-${idx}`);

                const pairs = parseMatchingPairs(r.answer);

                if (previewEl) {

                    if (pairs.length > 0) {

                        previewEl.innerHTML = pairs.map(p => `<span class="pair-chip">🔗 ${escapeHtml(p.from)} ➔ ${escapeHtml(p.to)}</span>`).join('');

                    } else {

                        previewEl.innerHTML = `<span class="pair-chip-empty">정답 예시: (1)-㉢, (2)-㉡, (3)-㉠ 또는 1-ㄷ, 2-ㄴ, 3-ㄱ</span>`;

                    }

                }

                draw(); // 선잇기 실시간 캔버스 오버레이 즉시 리드로우

            }

        }



        function handleAnswerChange(idx, val) {

            const r = rois[idx];

            if (!r) return;

            r.answer = val.trim();

            if (getDisplayType(r) === 'matching_line' && r.has_partial_score) {

                const pairs = parseMatchingPairs(r.answer);

                refreshSubScoresForPairs(idx, pairs);

            }

            draw();

            renderSidebar();

        }



        function refreshSubScoresForPairs(idx, pairs) {

            const r = rois[idx];

            if (!r || !pairs || pairs.length === 0) return;

            if (!r.sub_scores) r.sub_scores = {};

            const base = Math.max(1, Math.floor((r.score || pairs.length) / pairs.length));

            let currentSum = 0;

            pairs.forEach((p, i) => {

                const k = String(i + 1);

                if (r.sub_scores[k] === undefined) {

                    r.sub_scores[k] = base;

                }

                currentSum += Number(r.sub_scores[k]);

            });

            r.score = currentSum;

        }



        function updateSubScore(idx, pairKey, val) {

            const r = rois[idx];

            if (!r) return;

            if (!r.sub_scores) r.sub_scores = {};

            r.sub_scores[pairKey] = parseFloat(val) || 0;



            let sum = 0;

            for (let k in r.sub_scores) {

                sum += Number(r.sub_scores[k]) || 0;

            }

            r.score = sum;

            renderSidebar();

        }



        function togglePartialScore(idx, isChecked) {

            const r = rois[idx];

            if (!r) return;

            pushUndoState();

            r.has_partial_score = isChecked;

            if (isChecked) {

                if (!r.sub_scores) r.sub_scores = {};

                if (getDisplayType(r) === 'matching_line') {

                    const pairs = parseMatchingPairs(r.answer || '');

                    if (pairs.length > 0) {

                        refreshSubScoresForPairs(idx, pairs);

                    }

                } else {

                    const tokens = (r.answer || '').split(/[,;]+/).map(s => s.trim()).filter(Boolean);

                    const count = Math.max(tokens.length, (Array.isArray(r.ans_rois) ? r.ans_rois.length : 1));

                    const base = Math.max(1, Math.floor((r.score || count) / count));

                    let sum = 0;

                    for (let t = 0; t < count; t++) {

                        const k = String(t + 1);

                        if (r.sub_scores[k] === undefined) {

                            r.sub_scores[k] = base;

                        }

                        sum += Number(r.sub_scores[k]);

                    }

                    r.score = sum;

                }

            }

            renderSidebar();

        }

        // 소문항 그룹 부분 점수 인정 여부 일괄 토글
        function toggleSubGroupPartialScore(parentId, isChecked) {
            pushUndoState();
            let updated = false;
            rois.forEach(r => {
                if (r.id === parentId && r.type === 'sub_item') {
                    r.has_partial_score = isChecked;
                    updated = true;
                }
            });
            if (updated) {
                renderSidebar();
            }
        }

        // 소문항 대문항 및 전체 소문항 일괄 삭제
        function deleteSubGroup(parentId) {
            if (!confirm(`Q${parentId}번 대문항과 속한 모든 소문항을 삭제하시겠습니까?`)) return;
            pushUndoState();
            rois = rois.filter(r => !(r.id === parentId && r.type === 'sub_item'));
            reindexRois();
            draw();
            renderSidebar();
            renderPageTabs();
        }

        // 소문항 그룹 헤더 클릭 시 첫 소문항으로 포커스
        function selectFirstSubInGroup(firstIndex) {
            const item = rois[firstIndex];
            if (!item) return;
            const targetPageIdx = pages.findIndex(p => p.page_uid === item.page_uid || p.page_num === item.page);
            if (targetPageIdx >= 0 && targetPageIdx !== activePageIndex) {
                switchPage(targetPageIdx);
            }
            selectedRoiIndex = firstIndex;
            draw();
            renderSidebar();
        }

        // 선 잇기 방향 설정 (세로형 / 가로형)
        function setMatchingDirection(idx, dir) {
            const r = rois[idx];
            if (!r) return;
            pushUndoState();
            r.matching_direction = dir;
            if (!r.matching_info) r.matching_info = {};
            r.matching_info.direction = dir;

            // 방향 전환 시 기존 가상 점들 또는 AI 미인식 점들을 해당 방향에 맞게 즉시 재배치
            if (Array.isArray(r.matching_info.source_dots)) {
                r.matching_info.source_dots = r.matching_info.source_dots.filter(d => !d.is_synthetic);
            }
            if (Array.isArray(r.matching_info.target_dots)) {
                r.matching_info.target_dots = r.matching_info.target_dots.filter(d => !d.is_synthetic);
            }
            ensureMatchingDotsInitialized(r, true);

            console.log('[Matching] Direction updated', { idx, displayNum: r.display_num, direction: dir });
            draw();
            renderSidebar();
        }        // 다양한 AI 반환 스케일(0.0~1.0, 0~100%, 0~1000)을 [0.0, 1.0]으로 정규화하는 안전 헬퍼



        function normCoord(val) {



            const v = parseFloat(val);



            if (isNaN(v) || v <= 0) return 0.0;



            if (v <= 1.0) return v;



            if (v <= 100.0) return v / 100.0;



            if (v <= 1000.0) return v / 1000.0;



            return 1.0;



        }







        // 선 잇기 문항 Gemini Vision 정밀 분석 트리거



        async function triggerGeminiMatchingAnalysis(idx) {



            const r = rois[idx];



            if (!r || !r.ans_roi) return;







            // 해당 문항의 페이지로 전환 확인



            const targetPageIdx = pages.findIndex(p => p.page_uid === r.page_uid || p.page_num === r.page);



            if (targetPageIdx >= 0 && targetPageIdx !== activePageIndex) {



                switchPage(targetPageIdx);



            }







                        const pageImg = (targetPageIdx >= 0 && pageImages[targetPageIdx] && pageImages[targetPageIdx].complete)
                ? pageImages[targetPageIdx]
                : pageImages[activePageIndex];



            if (!pageImg || !pageImg.complete || pageImg.naturalWidth === 0) {



                showToast('시험지 이미지를 로드 중입니다. 잠시 후 다시 시도해주세요.');



                return;



            }







            const btnEl = document.getElementById(`btn-ai-${idx}`);



            const origBtnHtml = btnEl ? btnEl.innerHTML : '';



            if (btnEl) {



                btnEl.disabled = true;



                btnEl.innerHTML = '⏳ AI 분석 중...';



            }







            try {



                // 문항 영역 크롭 계산 (문항 시작점부터 다음 문항 바로 위까지)
                const topY = r.num_roi ? Math.max(0, r.num_roi.y - 40) : Math.max(0, r.ans_roi.y - 40);

                // 같은 페이지의 다른 문항들 중 아래쪽에 위치한 첫 문항 탐색
                const samePageRois = rois.filter((other, oIdx) => oIdx !== idx && (other.page_uid === r.page_uid || other.page === r.page));
                const thisColLeft = (r.num_roi ? r.num_roi.x : r.ans_roi.x) < pageImg.naturalWidth * 0.5;
                const nextQuestions = samePageRois.filter(other => {
                    const otherX = other.num_roi ? other.num_roi.x : other.ans_roi.x;
                    const otherIsLeft = (otherX < pageImg.naturalWidth * 0.5);
                    if (otherIsLeft !== thisColLeft) return false;
                    const otherY = (other.num_roi ? other.num_roi.y : other.ans_roi.y);
                    return otherY > (r.num_roi ? r.num_roi.y + 15 : r.ans_roi.y);
                }).sort((a, b) => {
                    const ay = a.num_roi ? a.num_roi.y : a.ans_roi.y;
                    const by = b.num_roi ? b.num_roi.y : b.ans_roi.y;
                    return ay - by;
                });

                let bottomY = (nextQuestions.length > 0)
                    ? (nextQuestions[0].num_roi ? nextQuestions[0].num_roi.y - 6 : nextQuestions[0].ans_roi.y - 6)
                    : Math.min(pageImg.naturalHeight - 15, topY + 700);

                bottomY = Math.min(pageImg.naturalHeight, Math.max(topY + 200, bottomY));







                const isLeftCol = (r.num_roi ? r.num_roi.x : r.ans_roi.x) < pageImg.naturalWidth * 0.5;



                const cropX = isLeftCol ? Math.max(0, Math.round(pageImg.naturalWidth * 0.04)) : Math.round(pageImg.naturalWidth * 0.50);



                let cropW = Math.round(pageImg.naturalWidth * 0.46);



                if (cropX + cropW > pageImg.naturalWidth) {



                    cropW = pageImg.naturalWidth - cropX;



                }



                const cropY = topY;



                let cropH = bottomY - topY;



                if (cropY + cropH > pageImg.naturalHeight) {



                    cropH = pageImg.naturalHeight - cropY;



                }







                // 오프스크린 캔버스에 크롭 렌더링



                const offCanvas = document.createElement('canvas');



                offCanvas.width = cropW;



                offCanvas.height = cropH;



                const offCtx = offCanvas.getContext('2d');



                offCtx.drawImage(pageImg, cropX, cropY, cropW, cropH, 0, 0, cropW, cropH);



                const base64Data = offCanvas.toDataURL('image/jpeg', 0.88);







                const resp = await fetch('/api/templates/analyze_matching.php', {



                    method: 'POST',



                    headers: { 'Content-Type': 'application/json' },



                    body: JSON.stringify({



                        image_base64: base64Data,



                        answer_key: r.answer || ''



                    })



                });







                const json = await resp.json();

                if (!json.success) {
                    throw new Error(json.message || json.error || 'AI 분석에 실패했습니다.');
                }

                const resData = json.data || json;
                if (!resData || (!resData.source_dots && !resData.target_dots && !resData.is_matching)) {
                    throw new Error(json.message || json.error || 'AI 분석 데이터를 수신하지 못했습니다.');
                }
                // [Q16 DEBUG] Gemini API raw 응답 확인 — source_dots norm_x 문제 원인 추적
                if (resData.source_dots && resData.source_dots.length > 0) {
                    console.log('[Q16 DEBUG] Gemini raw source_dots:', JSON.stringify(
                        resData.source_dots.map(d => ({ label: d.label, norm_x: d.norm_x, norm_y: d.norm_y })), null, 2
                    ));
                }
                if (resData.target_dots && resData.target_dots.length > 0) {
                    console.log('[Q16 DEBUG] Gemini raw target_dots:', JSON.stringify(
                        resData.target_dots.map(d => ({ label: d.label, norm_x: d.norm_x, norm_y: d.norm_y })), null, 2
                    ));
                }




                pushUndoState();

                // 1. matching_box가 감지되었으면 ans_roi를 통합 영역으로 자동 업데이트 (normCoord 독립 정규화 적용)
                if (resData.matching_box && typeof resData.matching_box.ymin !== 'undefined') {
                    const box = resData.matching_box;
                    let mYmin = normCoord(box.ymin);
                    let mXmin = normCoord(box.xmin);
                    let mYmax = normCoord(box.ymax);
                    let mXmax = normCoord(box.xmax);

                    // 감지된 점들이 matching_box 바깥에 있어 클램핑되는 현상 방지: 점들을 모두 포함하도록 박스 확장 (2% 마진)
                    const allDots = [...(resData.source_dots || []), ...(resData.target_dots || [])];
                    allDots.forEach(d => {
                        const dx = normCoord(d.norm_x);
                        const dy = normCoord(d.norm_y);
                        if (dx > 0) {
                            mXmin = Math.min(mXmin, Math.max(0.0, dx - 0.02));
                            mXmax = Math.max(mXmax, Math.min(1.0, dx + 0.02));
                        }
                        if (dy > 0) {
                            mYmin = Math.min(mYmin, Math.max(0.0, dy - 0.02));
                            mYmax = Math.max(mYmax, Math.min(1.0, dy + 0.02));
                        }
                    });

                    if (mXmax <= mXmin) { mXmin = 0.05; mXmax = 0.95; }
                    if (mYmax <= mYmin) { mYmin = 0.15; mYmax = 0.95; }

                    const rawX = Math.round(cropX + mXmin * cropW);
                    const rawY = Math.round(cropY + mYmin * cropH);
                    const rawW = Math.round((mXmax - mXmin) * cropW);
                    const rawH = Math.round((mYmax - mYmin) * cropH);

                    // 단(Column) 경계 및 다음 문항 침범 엄격 클램핑 (Strict Clamping)
                    const colRight = cropX + cropW;
                    const newX = Math.max(cropX, Math.min(colRight - 40, rawX));
                    const newW = Math.max(40, Math.min(colRight - newX, rawW));
                    const newY = Math.max(cropY, Math.min(bottomY - 30, rawY));
                    const newH = Math.max(40, Math.min(bottomY - newY, rawH));

                    r.ans_roi.x = newX;
                    r.ans_roi.y = newY;
                    r.ans_roi.w = newW;
                    r.ans_roi.h = newH;
                }

                // 2. dot들을 r.ans_roi 기준 정규화 좌표(0.0~1.0)로 변환하여 matching_info에 저장
                const curAr = r.ans_roi;
                const normSourceDots = (resData.source_dots || []).map(d => {
                    const dnx = normCoord(d.norm_x);
                    const dny = normCoord(d.norm_y);
                    const absX = cropX + dnx * cropW;
                    const absY = cropY + dny * cropH;
                    const roiNormX = (curAr.w > 0) ? Math.max(0.0, Math.min(1.0, (absX - curAr.x) / curAr.w)) : dnx;
                    const roiNormY = (curAr.h > 0) ? Math.max(0.0, Math.min(1.0, (absY - curAr.y) / curAr.h)) : dny;
                    const dotObj = {
                        label: d.label || '',
                        abs_x: absX,
                        abs_y: absY,
                        roi_norm_x: roiNormX,
                        roi_norm_y: roiNormY,
                        item_box: d.item_box || null
                    };
                    snapDotToNearestDarkBullet(r, dotObj);
                    return dotObj;
                });

                const normTargetDots = (resData.target_dots || []).map(d => {
                    const dnx = normCoord(d.norm_x);
                    const dny = normCoord(d.norm_y);
                    const absX = cropX + dnx * cropW;
                    const absY = cropY + dny * cropH;
                    const roiNormX = (curAr.w > 0) ? Math.max(0.0, Math.min(1.0, (absX - curAr.x) / curAr.w)) : dnx;
                    const roiNormY = (curAr.h > 0) ? Math.max(0.0, Math.min(1.0, (absY - curAr.y) / curAr.h)) : dny;
                    const dotObj = {
                        label: d.label || '',
                        abs_x: absX,
                        abs_y: absY,
                        roi_norm_x: roiNormX,
                        roi_norm_y: roiNormY,
                        item_box: d.item_box || null
                    };
                    snapDotToNearestDarkBullet(r, dotObj);
                    return dotObj;
                });







                r.matching_info = {



                    direction: resData.direction || 'vertical',



                    source_dots: normSourceDots,



                    target_dots: normTargetDots,



                    analyzed_at: new Date().toISOString()



                };



                r.matching_direction = r.matching_info.direction;







                showToast(`✨ Q${r.display_num || r.id} 선잇기 정밀 인식 완료 (${r.matching_info.direction === 'vertical' ? '세로형' : '가로형'}, 점 ${normSourceDots.length + normTargetDots.length}개)`);



            } catch (err) {

                console.error('[Gemini Matching Analysis Error]', err);

                showToast('선잇기 AI 분석 안내: ' + err.message);

            } finally {

                if (btnEl) {

                    btnEl.disabled = false;

                    btnEl.innerHTML = origBtnHtml;

                }

                draw();

                renderSidebar();

            }

        }



        // ponytail: 답안 영역 클릭 시 유형 순환 (단일 문항 4대 유형 순환 및 소문항 sub_type 순환)

        function cycleRoiType(idx) {

            const item = rois[idx];

            if (!item) return;



            const parentKey = item.num_roi ? `${item.page_uid}_${Math.round(item.num_roi.x)}_${Math.round(item.num_roi.y)}` : '';

            const subCount = parentKey ? rois.filter(x => x.num_roi && `${x.page_uid}_${Math.round(x.num_roi.x)}_${Math.round(x.num_roi.y)}` === parentKey).length : 1;

            const hasMultipleAns = subCount > 1 || item.type === 'sub_item';

            const order = ['objective', 'short_answer', 'matching_line', 'subjective'];



            if (hasMultipleAns) {

                // [사용자 요구 반영] 소문항 문항의 문제 유형(sub_type)을 순환 변경 (소문항 구조 유지)

                const curType = item.sub_type || 'objective';

                const curIdx = order.indexOf(curType);

                const nextType = order[(curIdx + 1) % order.length];



                pushUndoState();



                const targetId = item.id;

                rois.forEach(r => {

                    if (r.type === 'sub_item') {

                        const rPk = r.num_roi ? `${r.page_uid}_${Math.round(r.num_roi.x)}_${Math.round(r.num_roi.y)}` : null;

                        if ((parentKey && rPk === parentKey) || r.id === targetId) {

                            r.sub_type = nextType;

                        }

                    }

                });



                draw();

                renderSidebar();

            } else {

                // 답안 영역이 1개: 4대 유형 순환 (객관식 ➔ 단답/OX ➔ 선잇기 ➔ 서술형)

                const curType = getDisplayType(item);

                const curIdx = order.indexOf(curType);

                const nextType = order[(curIdx + 1) % order.length];

                setType(idx, nextType, false);

            }

            selectedRoiIndex = idx;

        }



        // [Ctrl+마우스 클릭 모션] 클릭 지점의 문항을 인식해 소문항 ROI 자동 추가

        function findSubItemTargetAtPos(x, y) {
            const currentPg = pages[activePageIndex];
            if (!currentPg) return null;

            const pageRois = [];
            rois.forEach((r, idx) => {
                if (r && (r.page_uid === currentPg.page_uid || r.page === currentPg.page_num)) {
                    pageRois.push({ roi: r, index: idx });
                }
            });
            if (pageRois.length === 0) return null;

            const isLeftClick = (x < canvas.width * 0.52);
            let candidates = pageRois.filter(item => {
                const nr = item.roi.num_roi;
                if (!nr) return false;
                const isItemLeft = (nr.x < canvas.width * 0.52);
                if (canvas.width > 800 && isItemLeft !== isLeftClick) return false;
                return nr.y <= y + 25;
            });

            if (candidates.length === 0) {
                const colItems = pageRois.filter(item => {
                    const nr = item.roi.num_roi;
                    if (!nr) return true;
                    return canvas.width <= 800 || ((nr.x < canvas.width * 0.52) === isLeftClick);
                });
                if (colItems.length > 0) {
                    colItems.sort((a, b) => {
                        const ay = a.roi.num_roi ? a.roi.num_roi.y : 0;
                        const by = b.roi.num_roi ? b.roi.num_roi.y : 0;
                        return Math.abs(ay - y) - Math.abs(by - y);
                    });
                    candidates = [colItems[0]];
                } else {
                    candidates = pageRois;
                }
            }

            candidates.sort((a, b) => {
                const ay = a.roi.num_roi ? a.roi.num_roi.y : 0;
                const by = b.roi.num_roi ? b.roi.num_roi.y : 0;
                return by - ay;
            });

            return candidates[0] || null;
        }

        function handleAddSubItemAtPos(x, y) {

            const matched = findSubItemTargetAtPos(x, y);
            if (!matched) return;

            const targetItem = matched.roi;

            const targetId = targetItem.id;



            pushUndoState();



            let boxW = 60, boxH = 35;

            if (targetItem.ans_roi && targetItem.ans_roi.w > 20 && targetItem.ans_roi.h > 15) {

                if (targetItem.ans_roi.w < 250) {

                    boxW = targetItem.ans_roi.w;

                    boxH = targetItem.ans_roi.h;

                }

            }

            const newX = Math.max(10, Math.min(canvas.width - boxW - 10, Math.round(x - boxW / 2)));

            const newY = Math.max(10, Math.min(canvas.height - boxH - 10, Math.round(y - boxH / 2)));

            const newRect = { x: newX, y: newY, w: boxW, h: boxH };



            if (targetItem.type === 'sub_item') {

                let lastSubIdx = -1;

                let maxSubId = 0;

                for (let i = 0; i < rois.length; i++) {

                    if (rois[i].id === targetId && rois[i].type === 'sub_item') {

                        lastSubIdx = i;

                        if (rois[i].sub_id && rois[i].sub_id > maxSubId) {

                            maxSubId = rois[i].sub_id;

                        }

                    }

                }

                const nextSubId = maxSubId + 1;

                const newSub = {

                    id: targetId,

                    sub_id: nextSubId,

                    display_num: `${targetId}-${nextSubId}`,

                    page_uid: targetItem.page_uid,

                    page: targetItem.page,

                    num_roi: targetItem.num_roi,

                    ans_roi: newRect,

                    ans_rois: null,

                    type: 'sub_item',

                    sub_type: targetItem.sub_type || 'objective',

                    answer: '',

                    score: 0,

                    has_partial_score: targetItem.has_partial_score !== undefined ? targetItem.has_partial_score : true

                };

                rois.splice(lastSubIdx + 1, 0, newSub);

                selectedRoiIndex = lastSubIdx + 1;

            } else {

                const origType = targetItem.type || 'objective';

                targetItem.type = 'sub_item';

                targetItem.sub_type = origType;

                targetItem.sub_id = 1;

                targetItem.display_num = `${targetId}-1`;

                if (targetItem.has_partial_score === undefined) {

                    targetItem.has_partial_score = true;

                }



                const newSub = {

                    id: targetId,

                    sub_id: 2,

                    display_num: `${targetId}-2`,

                    page_uid: targetItem.page_uid,

                    page: targetItem.page,

                    num_roi: targetItem.num_roi,

                    ans_roi: newRect,

                    ans_rois: null,

                    type: 'sub_item',

                    sub_type: origType,

                    answer: '',

                    score: 0,

                    has_partial_score: targetItem.has_partial_score !== undefined ? targetItem.has_partial_score : true

                };

                const targetIdx = rois.indexOf(targetItem);

                rois.splice(targetIdx + 1, 0, newSub);

                selectedRoiIndex = targetIdx + 1;

            }



            reindexRois();

            draw();

            renderSidebar();

        }



        function startAddAnsRoiMode(idx) {

            const item = rois[idx];

            if (!item) return;



            // [단일 문항 대응] 단일 문항에서 소문항 추가 모드로 진입 시 첫 소문항(Q-1)으로 자동 승격

            if (item.type !== 'sub_item') {

                pushUndoState();

                const origType = item.type || 'objective';

                item.type = 'sub_item';

                item.sub_type = origType;

                item.sub_id = 1;

                item.display_num = `${item.id}-1`;

                if (item.has_partial_score === undefined) {

                    item.has_partial_score = true;

                }

                reindexRois();

            }



            addAnsTargetIndex = idx;

            selectedRoiIndex = idx;



            if (item) {

                const targetPageIdx = pages.findIndex(p => p.page_uid === item.page_uid || p.page_num === item.page);

                if (targetPageIdx >= 0 && targetPageIdx !== activePageIndex) {

                    switchPage(targetPageIdx);

                }

            }

            draw();

            renderSidebar();

        }



        function getTargetRect(target) {

            if (!target) return null;

            if (target.isMask && privacyMaskRois[target.maskIndex]) {

                return privacyMaskRois[target.maskIndex];

            }

            const item = rois[target.itemIndex];

            if (!item) return null;

            if (target.roiType === 'ans_rois' && Array.isArray(item.ans_rois) && typeof target.subAnsIndex === 'number') {

                return item.ans_rois[target.subAnsIndex];

            }

            return item[target.roiType];

        }



        // 현재 활성 페이지에 속한 ROI만 타겟팅

                // 선잇기 앵커 점의 캔버스 절대 좌표 단일 계산 함수 (SSOT)

        function getMatchingDotCanvasPos(r, dot) {

            if (!r || !r.ans_roi || !dot) return { x: 0, y: 0 };

            const ar = r.ans_roi;

            const nx = (dot.roi_norm_x !== undefined) ? dot.roi_norm_x : (dot.norm_x !== undefined ? dot.norm_x : 0.5);

            const ny = (dot.roi_norm_y !== undefined) ? dot.roi_norm_y : (dot.norm_y !== undefined ? dot.norm_y : 0.5);

            return {

                x: ar.x + nx * ar.w,

                y: ar.y + ny * ar.h

            };

        }



                // 원문자 및 한글 자음, 괄호 등 라벨 정규화 헬퍼 (SSOT)
        function normalizeMatchingLabel(s) {
            if (!s) return '';
            let str = String(s).trim().replace(/[\(\)\（\）\s\.\,\:\-]/g, '').toLowerCase();
            const circledHangul = {
                '㉠': 'ㄱ', '㉡': 'ㄴ', '㉢': 'ㄷ', '㉣': 'ㄹ', '㉤': 'ㅁ',
                '㉥': 'ㅂ', '㉦': 'ㅅ', '㉧': 'ㅇ', '㉨': 'ㅈ', '㉩': 'ㅊ',
                '㉪': 'ㅋ', '㉫': 'ㅌ', '㉬': 'ㅍ', '㉭': 'ㅎ'
            };
            const circledNumbers = {
                '①': '1', '②': '2', '③': '3', '④': '4', '⑤': '5',
                '⑥': '6', '⑦': '7', '⑧': '8', '⑨': '9', '⑩': '10',
                '⑪': '11', '⑫': '12', '⑬': '13', '⑭': '14', '⑮': '15'
            };
            for (const [k, v] of Object.entries(circledHangul)) {
                str = str.split(k).join(v);
            }
            for (const [k, v] of Object.entries(circledNumbers)) {
                str = str.split(k).join(v);
            }
            return str;
        }

        function matchMatchingLabels(dotLabel, targetLabel, index) {
            const dNorm = normalizeMatchingLabel(dotLabel);
            const tNorm = normalizeMatchingLabel(targetLabel);
            if (!dNorm || !tNorm) return false;
            if (dNorm === tNorm) return true;
            if (index !== undefined && dNorm === String(index + 1)) return true;
            return false;
        }

        // 선잇기 문항의 모든 페어가 고유한 앵커 객체를 갖도록 보장하는 동기화 헬퍼

        function ensureMatchingDotsInitialized(r, forceRecreate = false) {
            if (!r.matching_info) {
                r.matching_info = {
                    direction: (r.ans_roi && r.ans_roi.h > r.ans_roi.w * 0.75) ? 'vertical' : 'horizontal',
                    source_dots: [],
                    target_dots: [],
                    pairs: []
                };
            }
            const pairs = parseMatchingPairs(r.answer || '');
            const isVertical = (r.matching_direction && r.matching_direction !== 'auto')
                ? (r.matching_direction === 'vertical')
                : (r.matching_info.direction === 'vertical');

            if (!Array.isArray(r.matching_info.source_dots)) r.matching_info.source_dots = [];
            if (!Array.isArray(r.matching_info.target_dots)) r.matching_info.target_dots = [];

            if (forceRecreate) {
                r.matching_info.source_dots = r.matching_info.source_dots.filter(d => !d.is_synthetic);
                r.matching_info.target_dots = r.matching_info.target_dots.filter(d => !d.is_synthetic);
            }

            // 1. source_dots 확인 및 누락분 자동 생성
            pairs.forEach((p, pIdx) => {
                let found = r.matching_info.source_dots.find(d => matchMatchingLabels(d.label, p.from, pIdx));
                if (!found) {
                    const normX = isVertical ? ((pIdx + 0.5) / Math.max(1, pairs.length)) : 0.42;
                    const normY = isVertical ? 0.55 : ((pIdx + 0.5) / Math.max(1, pairs.length));
                    const newDot = {
                        label: p.from,
                        roi_norm_x: normX,
                        roi_norm_y: normY,
                        abs_x: r.ans_roi ? (r.ans_roi.x + normX * r.ans_roi.w) : 0,
                        abs_y: r.ans_roi ? (r.ans_roi.y + normY * r.ans_roi.h) : 0,
                        is_synthetic: true
                    };
                    snapDotToNearestDarkBullet(r, newDot);
                    r.matching_info.source_dots.push(newDot);
                }
            });

            // 2. target_dots 확인 및 누락분 자동 생성
            const allTargets = Array.from(new Set(pairs.map(item => item.to))).sort();
            pairs.forEach((p, pIdx) => {
                let found = r.matching_info.target_dots.find(d => matchMatchingLabels(d.label, p.to));
                if (!found) {
                    let tIdx = allTargets.indexOf(p.to);
                    if (tIdx < 0) tIdx = pIdx;
                    const tCount = Math.max(allTargets.length, pairs.length);
                    const normX = isVertical ? ((tIdx + 0.5) / Math.max(1, tCount)) : 0.78;
                    const normY = isVertical ? 0.85 : ((tIdx + 0.5) / Math.max(1, tCount));
                    const newDot = {
                        label: p.to,
                        roi_norm_x: normX,
                        roi_norm_y: normY,
                        abs_x: r.ans_roi ? (r.ans_roi.x + normX * r.ans_roi.w) : 0,
                        abs_y: r.ans_roi ? (r.ans_roi.y + normY * r.ans_roi.h) : 0,
                        is_synthetic: true
                    };
                    snapDotToNearestDarkBullet(r, newDot);
                    r.matching_info.target_dots.push(newDot);
                }
            });
        }

        // 드래그된 점 근처의 인쇄된 흑색 점(•)으로 적응형 자석 스냅 (15px -> 24px -> 30px)
        function snapDotToNearestDarkBullet(r, dot) {
            if (!r || !r.ans_roi || !dot) return;
            const targetPageIdx = pages.findIndex(p => p.page_uid === r.page_uid || p.page_num === r.page);
            const pageImg = (targetPageIdx >= 0 && pageImages[targetPageIdx] && pageImages[targetPageIdx].complete)
                ? pageImages[targetPageIdx]
                : pageImages[activePageIndex];
            if (!pageImg || !pageImg.complete || pageImg.naturalWidth === 0) return;

            const ar = r.ans_roi;
            const pt = getMatchingDotCanvasPos(r, dot);
            const maxRadius = 30;
            const radii = [15, 24, 30];

            const off = document.createElement('canvas');
            const offSize = maxRadius * 2 + 1;
            off.width = offSize;
            off.height = offSize;
            const oCtx = off.getContext('2d');
            try {
                oCtx.drawImage(pageImg, pt.x - maxRadius, pt.y - maxRadius, offSize, offSize, 0, 0, offSize, offSize);
                const imgData = oCtx.getImageData(0, 0, offSize, offSize);
                const data = imgData.data;

                let lastSumX = 0, lastSumY = 0, lastDarkCount = 0;
                let snapped = false;

                for (const radius of radii) {
                    let sumX = 0, sumY = 0, darkCount = 0;
                    for (let py = maxRadius - radius; py <= maxRadius + radius; py++) {
                        for (let px = maxRadius - radius; px <= maxRadius + radius; px++) {
                            const idx = (py * offSize + px) * 4;
                            const red = data[idx];
                            const green = data[idx + 1];
                            const blue = data[idx + 2];
                            const dist = Math.hypot(px - maxRadius, py - maxRadius);
                            if (dist <= radius && red < 95 && green < 95 && blue < 95) {
                                sumX += px;
                                sumY += py;
                                darkCount++;
                            }
                        }
                    }
                    lastSumX = sumX;
                    lastSumY = sumY;
                    lastDarkCount = darkCount;

                    // 불릿 점(4~28픽셀) 우선 스냅
                    if (darkCount >= 4 && darkCount <= 28) {
                        const snapCanvasX = (pt.x - maxRadius) + (sumX / darkCount);
                        const snapCanvasY = (pt.y - maxRadius) + (sumY / darkCount);
                        const relX = Math.max(0, Math.min(ar.w, snapCanvasX - ar.x));
                        const relY = Math.max(0, Math.min(ar.h, snapCanvasY - ar.y));
                        dot.roi_norm_x = (ar.w > 0) ? (relX / ar.w) : 0;
                        dot.roi_norm_y = (ar.h > 0) ? (relY / ar.h) : 0;
                        dot.abs_x = ar.x + relX;
                        dot.abs_y = ar.y + relY;
                        snapped = true;
                        break;
                    }
                }

                if (!snapped && lastDarkCount >= 4) {
                    const snapCanvasX = (pt.x - maxRadius) + (lastSumX / lastDarkCount);
                    const snapCanvasY = (pt.y - maxRadius) + (lastSumY / lastDarkCount);
                    const relX = Math.max(0, Math.min(ar.w, snapCanvasX - ar.x));
                    const relY = Math.max(0, Math.min(ar.h, snapCanvasY - ar.y));
                    dot.roi_norm_x = (ar.w > 0) ? (relX / ar.w) : 0;
                    dot.roi_norm_y = (ar.h > 0) ? (relY / ar.h) : 0;
                    dot.abs_x = ar.x + relX;
                    dot.abs_y = ar.y + relY;
                }
            } catch (e) {
                // cross-origin 등 예외 발생 시 원래 위치 유지
            }
        }



        function findRoiAtPos(x, y) {

            const currentPg = pages[activePageIndex];

            if (!currentPg) return null;



            // 1쪽인 경우 개인정보 마스킹 영역 히트테스트

            if (activePageIndex === 0 && Array.isArray(privacyMaskRois)) {

                for (let m = privacyMaskRois.length - 1; m >= 0; m--) {

                    const mask = privacyMaskRois[m];

                    if (!mask) continue;

                    const handles = getHandles(mask);

                    for (let hKey in handles) {

                        const h = handles[hKey];

                        if (x >= h.x && x <= h.x + h.w && y >= h.y && y <= h.y + h.h) {

                            selectedMaskIndex = m;

                            selectedRoiIndex = null;

                            return { isMask: true, maskIndex: m, handle: hKey };

                        }

                    }

                    if (x >= mask.x && x <= mask.x + mask.w && y >= mask.y && y <= mask.y + mask.h) {

                        selectedMaskIndex = m;

                        selectedRoiIndex = null;

                        return { isMask: true, maskIndex: m, handle: null };

                    }

                }

            }



            // 0. 선잇기(Matching Line) 문항의 기준점(Anchor Dots) 히트테스트 (우선순위 최고, 반경 16px)

            for (let i = rois.length - 1; i >= 0; i--) {

                const item = rois[i];

                if (!item || getDisplayType(item) !== 'matching_line') continue;

                if (item.page_uid !== currentPg.page_uid && item.page !== currentPg.page_num) continue;

                if (!item.ans_roi) continue;



                ensureMatchingDotsInitialized(item);



                const sDots = item.matching_info.source_dots || [];

                for (let sIdx = 0; sIdx < sDots.length; sIdx++) {

                    const d = sDots[sIdx];

                    const pt = getMatchingDotCanvasPos(item, d);

                    if (Math.hypot(x - pt.x, y - pt.y) <= 16) {

                        return { itemIndex: i, isAnchorDot: true, dotType: 'source', dotIndex: sIdx, dot: d };

                    }

                }



                const tDots = item.matching_info.target_dots || [];

                for (let tIdx = 0; tIdx < tDots.length; tIdx++) {

                    const d = tDots[tIdx];

                    const pt = getMatchingDotCanvasPos(item, d);

                    if (Math.hypot(x - pt.x, y - pt.y) <= 16) {

                        return { itemIndex: i, isAnchorDot: true, dotType: 'target', dotIndex: tIdx, dot: d };

                    }

                }

            }



            for (let i = rois.length - 1; i >= 0; i--) {

                const item = rois[i];

                if (!item) continue;

                if (item.page_uid !== currentPg.page_uid && item.page !== currentPg.page_num) continue;






                // 2. 일반 ans_roi 및 num_roi 검사

                const roiTypes = ['ans_roi', 'num_roi'];



                for (let type of roiTypes) {

                    const rect = item[type];

                    if (!rect) continue;



                    const handles = getHandles(rect);

                    for (let hKey in handles) {

                        const h = handles[hKey];

                        if (x >= h.x && x <= h.x + h.w && y >= h.y && y <= h.y + h.h) {

                            return { itemIndex: i, roiType: type, handle: hKey };

                        }

                    }



                    if (x >= rect.x && x <= rect.x + rect.w && y >= rect.y && y <= rect.y + rect.h) {

                        return { itemIndex: i, roiType: type, handle: null };

                    }

                }

            }

            return null;

        }



        function getHandles(rect) {

            const s = HANDLE_SIZE;

            return {

                tl: { x: rect.x - s / 2, y: rect.y - s / 2, w: s, h: s },

                tr: { x: rect.x + rect.w - s / 2, y: rect.y - s / 2, w: s, h: s },

                bl: { x: rect.x - s / 2, y: rect.y + rect.h - s / 2, w: s, h: s },

                br: { x: rect.x + rect.w - s / 2, y: rect.y + rect.h - s / 2, w: s, h: s }

            };

        }



        // ponytail: 문항 유형 변경 (4대 표준 유형 및 소문항/복합 호환)

        function setType(idx, type, startDrawMode = true) {

            const r = rois[idx];

            if (!r) return;



            // 해당 문항의 페이지로 이동 및 포커스 설정

            const targetPageIdx = pages.findIndex(p => p.page_uid === r.page_uid || p.page_num === r.page);

            if (targetPageIdx >= 0 && targetPageIdx !== activePageIndex) {

                switchPage(targetPageIdx);

            }

            selectedRoiIndex = idx;



            // 이미 동일한 타입인 경우: 소문항 또는 복합이면 추가 답안 모드로 진입

            if (r.type === type) {

                if (type === 'sub_item') {

                    startAddAnsRoiMode(idx);

                }

                return;

            }



            // 이미 다중 답안을 가진 문항을 단일 문항으로 변경하려는 경우

            const pk = r.num_roi ? `${r.page_uid}_${Math.round(r.num_roi.x)}_${Math.round(r.num_roi.y)}` : null;

            const sameGroupSubs = (r.type === 'sub_item' && pk)

                ? rois.filter(rx => rx.num_roi && `${rx.page_uid}_${Math.round(rx.num_roi.x)}_${Math.round(rx.num_roi.y)}` === pk)

                : [];

            const isSubMulti = sameGroupSubs.length > 1;



            const isSingleTarget = ['objective', 'short_answer', 'matching_line', 'subjective'].includes(type);

            // [사용자 편의 개선] 소문항 문항에서 사이드바 유형 버튼 클릭 시: 해당 소문항의 세부 유형(sub_type) 변경
            if (isSingleTarget && r.type === 'sub_item') {
                pushUndoState();
                r.sub_type = type;
                draw();
                renderSidebar();
                return;
            }

            if (isSingleTarget && isSubMulti) {

                let targetName = '단일 문항';

                if (type === 'objective') targetName = '객관식';

                else if (type === 'short_answer') targetName = '단답/OX';

                else if (type === 'matching_line') targetName = '선잇기';

                else if (type === 'essay') targetName = '서술형';



                if (!confirm(`이 문항에는 여러 개의 답안 영역이 설정되어 있습니다.\n단일 ${targetName}(으)로 변경하면 첫 번째 답안 영역만 남고 나머지는 삭제됩니다. 계속하시겠습니까?`)) {

                    renderSidebar();

                    return;

                }

                pushUndoState();

                if (isSubMulti) {

                    const keepRoi = sameGroupSubs[0];

                    const removeIndices = [];

                    rois.forEach((item, i) => {

                        if (sameGroupSubs.includes(item) && item !== keepRoi) {

                            removeIndices.push(i);

                        }

                    });

                    for (let i = removeIndices.length - 1; i >= 0; i--) {

                        rois.splice(removeIndices[i], 1);

                    }

                    selectedRoiIndex = rois.indexOf(keepRoi);

                }

            } else {

                pushUndoState();

            }



            const targetRoi = rois[selectedRoiIndex];

            if (!targetRoi) return;



            targetRoi.type = type;

            targetRoi.sub_type = type;

            if (type === 'sub_item') {

                targetRoi.ans_rois = null;

            } else {

                targetRoi.ans_rois = null;

                targetRoi.sub_id = null;

            }



            // 선잇기 전환 시 기본값 보장 및 Gemini 자동 분석 트리거

            if (type === 'matching_line') {

                if (targetRoi.has_partial_score === undefined) targetRoi.has_partial_score = false;

                if (!targetRoi.sub_scores) targetRoi.sub_scores = {};

                // 사용자가 선잇기로 유형 전환 시 자동으로 Gemini 정밀 분석 수행

                if (!targetRoi.matching_info) {

                    setTimeout(() => triggerGeminiMatchingAnalysis(idx), 60);

                }

            }



            // 소문항 버튼 클릭 시 reindexRois 전에 추가 모드 타깃을 미리 등록하여 단일 객관식 강등 방지

            if (startDrawMode && type === 'sub_item') {

                addAnsTargetIndex = selectedRoiIndex;

            } else {

                addAnsTargetIndex = null;

            }



            reindexRois();

            draw();

            renderSidebar();



            if (startDrawMode && type === 'sub_item') {

                startAddAnsRoiMode(selectedRoiIndex);

            }

        }



        function deleteRoi(idx) {

            pushUndoState();

            rois.splice(idx, 1);

            reindexRois();

            draw();

            renderSidebar();

            renderPageTabs();

        }



        // ponytail: 소문항/복합 답안이 1개만 남으면 단일 문항(객관식)으로 자동 승격 및 재색인

        function reindexRois() {

            // 1. 각 num_roi 기준 그룹 개수 집계

            const groupCounts = {};

            rois.forEach(r => {

                if (r.num_roi) {

                    const pk = `${r.page_uid}_${Math.round(r.num_roi.x)}_${Math.round(r.num_roi.y)}`;

                    groupCounts[pk] = (groupCounts[pk] || 0) + 1;

                }

            });



            let currentMainNum = 0;

            let lastParentKey = null;

            let currentSubNum = 0;



            for (let i = 0; i < rois.length; i++) {

                const r = rois[i];

                const parentKey = r.num_roi ? `${r.page_uid}_${Math.round(r.num_roi.x)}_${Math.round(r.num_roi.y)}` : null;

                const countInGroup = parentKey ? (groupCounts[parentKey] || 1) : 1;



                // ponytail: 현재 사용자가 추가 작업 중인 문항인지 확인 (추가 모드 중에는 1개여도 강등 방지)

                const targetRoi = (addAnsTargetIndex !== null) ? rois[addAnsTargetIndex] : null;

                const isUnderAddition = targetRoi && (r.id === targetRoi.id || i === addAnsTargetIndex || (r.num_roi && targetRoi.num_roi && r.page_uid === targetRoi.page_uid && Math.round(r.num_roi.x) === Math.round(targetRoi.num_roi.x) && Math.round(r.num_roi.y) === Math.round(targetRoi.num_roi.y)));




                // 소문항이었으나 그룹 내 1개만 남은 경우 (단, 추가 모드 중이면 유지)

                const isActualSubItem = (r.type === 'sub_item' || r.sub_id) && (countInGroup > 1 || isUnderAddition);



                if (isActualSubItem) {

                    if (parentKey !== lastParentKey) {

                        currentMainNum++;

                        lastParentKey = parentKey;

                        currentSubNum = 1;

                    } else {

                        currentSubNum++;

                    }

                    r.id = currentMainNum;

                    r.sub_id = currentSubNum;

                    r.display_num = `${currentMainNum}-${currentSubNum}`;

                    r.type = 'sub_item';

                } else {

                    // 단일 문항으로 승격 또는 유지

                    if (r.type === 'sub_item') {

                        r.type = (r.sub_type === 'subjective') ? 'subjective' : 'objective';

                    }

                    currentMainNum++;

                    lastParentKey = null;

                    currentSubNum = 0;

                    r.id = currentMainNum;

                    r.sub_id = null;

                    r.display_num = `${currentMainNum}`;

                }

            }

        }



        function drawHandles(rect) {

            const handles = getHandles(rect);

            ctx.fillStyle = "#ffffff";

            ctx.strokeStyle = "#000000";

            ctx.lineWidth = 1;

            for (let hKey in handles) {

                const h = handles[hKey];

                ctx.fillRect(h.x, h.y, h.w, h.h);

                ctx.strokeRect(h.x, h.y, h.w, h.h);

            }

        }



        function getCanvasPos(e) {

            const rect = canvas.getBoundingClientRect();

            const scaleX = canvas.width / rect.width;

            const scaleY = canvas.height / rect.height;

            return {

                x: (e.clientX - rect.left) * scaleX,

                y: (e.clientY - rect.top) * scaleY

            };

        }



        // 선잇기(Matching Line) 문항의 연결선 오버레이 실시간 렌더링



        function drawMatchingLinesOverlay(r, isSelected) {



            if (!r || !r.ans_roi) return;
            console.log('[Q16 DEBUG] drawMatchingLinesOverlay 진입', { displayNum: r.display_num, answer: r.answer });



            ensureMatchingDotsInitialized(r);



            const pairs = parseMatchingPairs(r.answer || '');



            const sDots = (r.matching_info && Array.isArray(r.matching_info.source_dots)) ? r.matching_info.source_dots : [];
            const tDots = (r.matching_info && Array.isArray(r.matching_info.target_dots)) ? r.matching_info.target_dots : [];
            const dotArrangement = detectDotArrangement(sDots, tDots, r);
            let dir = 'horizontal';
            if (r.matching_direction && r.matching_direction !== 'auto') {
                dir = r.matching_direction;
            } else if (dotArrangement === 'vertical' || dotArrangement === 'horizontal') {
                dir = dotArrangement;
            } else if (r.matching_info && r.matching_info.direction) {
                dir = r.matching_info.direction;
            } else {
                dir = (r.ans_roi && r.ans_roi.h > r.ans_roi.w * 0.75) ? 'vertical' : 'horizontal';
            }
            const isVertical = (dir === 'vertical');

















            const cleanLabel = (s) => String(s || '').replace(/[\(\)\（\）\s]/g, '');



            const pairColors = ['#0284c7', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ea580c'];







            if (pairs.length === 0) {



                // 답안 미입력 시: 감지된 점들의 위치 안내



                [...sDots, ...tDots].forEach(d => {



                    const pt = getMatchingDotCanvasPos(r, d);



                    ctx.save();



                    ctx.beginPath();



                    ctx.arc(pt.x, pt.y, 4.5, 0, Math.PI * 2);



                    ctx.fillStyle = "#0d9488";



                    ctx.fill();



                    ctx.lineWidth = 1.5;



                    ctx.strokeStyle = "#ffffff";



                    ctx.stroke();







                    ctx.font = "bold 10.5px sans-serif";



                    ctx.fillStyle = "#5eead4";



                    ctx.fillText(d.label || '', pt.x + 6, pt.y + 3);



                    ctx.restore();



                });



                return;



            }







            pairs.forEach((p, pIdx) => {



                const pCol = pairColors[pIdx % pairColors.length];



                const fromCl = cleanLabel(p.from);



                const toCl = cleanLabel(p.to);







                // 1. 시작점(Source Dot) 위치 결정 (SSOT getMatchingDotCanvasPos 사용)



                let startPt = null;



                const matchedSDot = sDots.find(d => matchMatchingLabels(d.label, p.from, pIdx));



                if (matchedSDot) {



                    startPt = getMatchingDotCanvasPos(r, matchedSDot);



                } else {



                    startPt = isVertical



                        ? { x: r.ans_roi.x + r.ans_roi.w * ((pIdx + 0.5) / pairs.length), y: r.ans_roi.y + r.ans_roi.h * 0.35 }



                        : { x: r.ans_roi.x + r.ans_roi.w * 0.42, y: r.ans_roi.y + r.ans_roi.h * ((pIdx + 0.5) / pairs.length) };



                }







                // 2. 도착점(Target Dot) 위치 결정 (SSOT getMatchingDotCanvasPos 사용)



                let endPt = null;



                const matchedTDot = tDots.find(d => matchMatchingLabels(d.label, p.to));



                if (matchedTDot) {



                    endPt = getMatchingDotCanvasPos(r, matchedTDot);



                } else {



                    const allTargets = Array.from(new Set(pairs.map(item => item.to))).sort();



                    let tIdx = allTargets.indexOf(p.to);



                    if (tIdx < 0) tIdx = pIdx;



                    const tCount = Math.max(allTargets.length, pairs.length);



                    endPt = isVertical



                        ? { x: r.ans_roi.x + r.ans_roi.w * ((tIdx + 0.5) / tCount), y: r.ans_roi.y + r.ans_roi.h * 0.85 }



                        : { x: r.ans_roi.x + r.ans_roi.w * 0.78, y: r.ans_roi.y + r.ans_roi.h * ((tIdx + 0.5) / tCount) };



                }







                // 3. 연결선 렌더링

                ctx.save();

                ctx.strokeStyle = pCol;

                ctx.lineWidth = isSelected ? 3.5 : 2.5;

                if (isSelected) {

                    ctx.shadowColor = pCol;

                    ctx.shadowBlur = 8;

                }

                ctx.beginPath();

                ctx.moveTo(startPt.x, startPt.y);

                ctx.lineTo(endPt.x, endPt.y);

                ctx.stroke();

                ctx.restore();



                // 4. 시작점 앵커 원 (드래그 핸들)

                ctx.save();

                ctx.beginPath();

                ctx.arc(startPt.x, startPt.y, isSelected ? 5.5 : 4.5, 0, Math.PI * 2);

                ctx.fillStyle = pCol;

                ctx.fill();

                ctx.lineWidth = isSelected ? 2 : 1.5;

                ctx.strokeStyle = "#ffffff";

                ctx.stroke();

                if (isSelected) {

                    ctx.beginPath();

                    ctx.arc(startPt.x, startPt.y, 8.5, 0, Math.PI * 2);

                    ctx.strokeStyle = pCol;

                    ctx.lineWidth = 1.2;

                    ctx.stroke();

                }

                ctx.restore();



                // 5. 도착점 화살표 및 앵커 원 (드래그 핸들)

                const angle = Math.atan2(endPt.y - startPt.y, endPt.x - startPt.x);

                const headLen = isSelected ? 12 : 10;

                ctx.save();

                ctx.fillStyle = pCol;

                ctx.beginPath();

                ctx.moveTo(endPt.x, endPt.y);

                ctx.lineTo(endPt.x - headLen * Math.cos(angle - Math.PI / 7), endPt.y - headLen * Math.sin(angle - Math.PI / 7));

                ctx.lineTo(endPt.x - headLen * Math.cos(angle + Math.PI / 7), endPt.y - headLen * Math.sin(angle + Math.PI / 7));

                ctx.closePath();

                ctx.fill();

                ctx.lineWidth = 1.5;

                ctx.strokeStyle = "#ffffff";

                ctx.stroke();



                if (isSelected) {

                    ctx.beginPath();

                    ctx.arc(endPt.x, endPt.y, 8.5, 0, Math.PI * 2);

                    ctx.strokeStyle = pCol;

                    ctx.lineWidth = 1.2;

                    ctx.stroke();

                }

                ctx.restore();



                // 6. 중간 지점 페어 뱃지 ((1)➔㉢)

                const midX = (startPt.x + endPt.x) / 2;

                const midY = (startPt.y + endPt.y) / 2;

                const badgeText = `${p.from}➔${p.to}`;



                ctx.save();

                ctx.font = "bold 11px sans-serif";

                const textMetrics = ctx.measureText(badgeText);

                const bW = textMetrics.width + 10;

                const bH = 17;

                const bX = midX - bW / 2;

                const bY = midY - bH / 2;



                ctx.shadowColor = "rgba(0,0,0,0.35)";

                ctx.shadowBlur = 4;

                ctx.fillStyle = "rgba(255, 255, 255, 0.94)";

                ctx.strokeStyle = pCol;

                ctx.lineWidth = 1.5;



                if (ctx.roundRect) {

                    ctx.beginPath();

                    ctx.roundRect(bX, bY, bW, bH, 8);

                    ctx.fill();

                    ctx.stroke();

                } else {

                    ctx.fillRect(bX, bY, bW, bH);

                    ctx.strokeRect(bX, bY, bW, bH);

                }



                ctx.shadowColor = "transparent";

                ctx.fillStyle = pCol;

                ctx.textAlign = "center";

                ctx.textBaseline = "middle";

                ctx.fillText(badgeText, midX, midY);

                ctx.restore();

            });

        }



        function draw() {

            ctx.clearRect(0, 0, canvas.width, canvas.height);

            const currentImg = pageImages[activePageIndex];

            if (currentImg && currentImg.complete && currentImg.naturalWidth > 0) {

                ctx.drawImage(currentImg, 0, 0);

            }



            const currentPg = pages[activePageIndex];

            if (!currentPg) return;



            // 1쪽인 경우 개인정보 보호 마스킹 영역 렌더링 (반투명 슬레이트 그레이)

            if (activePageIndex === 0 && Array.isArray(privacyMaskRois)) {

                privacyMaskRois.forEach((mask, mIdx) => {

                    if (!mask) return;

                    const isMaskSel = (selectedMaskIndex === mIdx);

                    ctx.save();

                    ctx.fillStyle = isMaskSel ? "rgba(71, 85, 105, 0.65)" : "rgba(100, 116, 139, 0.45)";

                    ctx.fillRect(mask.x, mask.y, mask.w, mask.h);

                    

                    ctx.lineWidth = isMaskSel ? 2.5 : 1.5;

                    ctx.strokeStyle = isMaskSel ? "#38bdf8" : "#94a3b8";

                    ctx.setLineDash([5, 4]);

                    ctx.strokeRect(mask.x, mask.y, mask.w, mask.h);

                    ctx.setLineDash([]);

                    ctx.restore();



                    // 상단 라벨 뱃지

                    ctx.save();

                    ctx.fillStyle = isMaskSel ? "#0284c7" : "#475569";

                    const badgeText = "🛡️ 개인정보 마스킹";

                    ctx.font = "bold 12px sans-serif";

                    const bW = ctx.measureText(badgeText).width + 12;

                    ctx.fillRect(mask.x, Math.max(0, mask.y - 20), bW, 20);

                    ctx.fillStyle = "#ffffff";

                    ctx.fillText(badgeText, mask.x + 6, Math.max(14, mask.y - 6));

                    ctx.restore();



                    if (isMaskSel) {

                        drawHandles(mask);

                    }

                });

            }



            // 현재 페이지의 문항만 캔버스에 렌더링

            rois.forEach((r, rIdx) => {

                if (!r || !r.num_roi || !r.ans_roi) return;

                if (r.page_uid !== currentPg.page_uid && r.page !== currentPg.page_num) return;



                const isSelected = (selectedRoiIndex === rIdx);



                const isGroupLeader = (!r.sub_id || r.sub_id === 1);

                const displayLabel = r.display_num ? `Q${r.display_num}` : `Q${r.id}`;




                // 1. 문항 번호 상자 (num_roi) - 소문항 그룹의 첫 번째 문항이거나 단일 문항일 때만 상자 렌더링

                if (isGroupLeader) {

                    ctx.save();

                    if (isSelected) {

                        ctx.shadowColor = "#ffc107";

                        ctx.shadowBlur = 12;

                        ctx.lineWidth = 3.5;

                    } else {

                        ctx.lineWidth = 2;

                    }

                    ctx.strokeStyle = "#ffc107";

                    ctx.strokeRect(r.num_roi.x, r.num_roi.y, r.num_roi.w, r.num_roi.h);

                    ctx.restore();



                    ctx.save();
                    ctx.globalAlpha = (isSelected || hoveredRoiIndex === rIdx) ? 1.0 : 0.45;
                    ctx.fillStyle = "#d97706";
                    ctx.font = "bold 13.5px sans-serif";
                    ctx.fillText(`Q${r.id}`, r.num_roi.x, r.num_roi.y - 5);
                    ctx.restore();

                    drawHandles(r.num_roi);

                }



                // 2. 답안 작성란 상자

                    // 4대 문항 표준 유형 렌더링

                    const dType = getDisplayType(r);

                    // 4대 문항 표준 유형 스타일 일원화 (소문항도 실제 유형 색·태그 유지)
                    const tStyle = getCanvasTypeStyle(dType);
                    const ansColor = tStyle.color;
                    const typeTag = tStyle.tag;
                    const glowColor = tStyle.glow;



                    ctx.save();

                    if (isSelected) {

                        ctx.shadowColor = glowColor;

                        ctx.shadowBlur = 14;

                        ctx.lineWidth = 3.5;

                    } else {

                        ctx.lineWidth = 2;

                    }

                    ctx.strokeStyle = ansColor;

                    ctx.fillStyle = isSelected

                        ? (dType === 'matching_line' ? "rgba(13, 148, 136, 0.35)" : (dType === 'essay' ? "rgba(124, 58, 237, 0.35)" : (dType === 'short_answer' ? "rgba(217, 119, 6, 0.35)" : "rgba(2, 132, 199, 0.35)")))

                        : (dType === 'matching_line' ? "rgba(13, 148, 136, 0.18)" : (dType === 'essay' ? "rgba(124, 58, 237, 0.18)" : (dType === 'short_answer' ? "rgba(217, 119, 6, 0.18)" : "rgba(2, 132, 199, 0.18)")));

                    ctx.fillRect(r.ans_roi.x, r.ans_roi.y, r.ans_roi.w, r.ans_roi.h);

                    ctx.strokeRect(r.ans_roi.x, r.ans_roi.y, r.ans_roi.w, r.ans_roi.h);

                    ctx.restore();



                    const labelAlpha = (isSelected || hoveredRoiIndex === rIdx) ? 1.0 : 0.42;
                    drawCanvasLabelPill(ctx, `${displayLabel} ${typeTag}`, r.ans_roi.x, r.ans_roi.y - 5, ansColor, labelAlpha);

                    drawHandles(r.ans_roi);



                    // 선잇기 문항은 시험지 이미지 위에 연결선(화살표 및 기준점)을 실시간 오버레이

                    if (dType === 'matching_line') {

                        drawMatchingLinesOverlay(r, isSelected);

                    }

            });



            if (tempNumRoi) {

                ctx.strokeStyle = "#ffc107";

                ctx.lineWidth = 2;

                ctx.strokeRect(tempNumRoi.x, tempNumRoi.y, tempNumRoi.w, tempNumRoi.h);

                ctx.fillStyle = "#ffc107";

                ctx.font = "bold 16px sans-serif";

                ctx.fillText(`문항 ${getNextQuestionNumberForActivePage()}`, tempNumRoi.x, tempNumRoi.y - 5);

                drawHandles(tempNumRoi);

            }

        }



        function renderSidebar() {

            roiListContainer.innerHTML = "";

            let currentTotal = 0;

            const currentPg = pages[activePageIndex];

            let currentSubGroupId = null;
            let currentGroupCard = null;
            let currentChildrenContainer = null;
            let currentGroupHasPartial = false;

            rois.forEach((r, idx) => {

                currentTotal += (r.score || 0);

                const displayType = getDisplayType(r);

                const isSubItem = (r.type === 'sub_item');

                const subGroupCount = isSubItem ? rois.filter(rx => rx.type === 'sub_item' && rx.id === r.id).length : 0;

                // 현재 추가 모드 진행 중인 문항인지 확인
                const targetAddRoi = (addAnsTargetIndex !== null) ? rois[addAnsTargetIndex] : null;

                const isAddingThisItem = targetAddRoi && (
                    targetAddRoi.id === r.id ||
                    (targetAddRoi.num_roi && r.num_roi && targetAddRoi.page_uid === r.page_uid && Math.round(targetAddRoi.num_roi.x) === Math.round(r.num_roi.x) && Math.round(targetAddRoi.num_roi.y) === Math.round(r.num_roi.y))
                );

                const isSubGroup = isSubItem && (subGroupCount > 1 || isAddingThisItem);

                if (isSubGroup) {
                    if (currentSubGroupId !== r.id) {
                        currentSubGroupId = r.id;
                        const groupItems = rois.filter(rx => rx.type === 'sub_item' && rx.id === r.id);
                        const groupTotalScore = Math.round(groupItems.reduce((sum, item) => sum + (item.score || 0), 0) * 10) / 10;
                        currentGroupHasPartial = groupItems.some(item => Boolean(item.has_partial_score));
                        const groupHasPartial = currentGroupHasPartial;
                        const groupPages = [...new Set(groupItems.map(item => item.page))].sort((a, b) => a - b);
                        const groupPageLabel = groupPages.length > 1 ? `${groupPages[0]}~${groupPages[groupPages.length - 1]}쪽` : `${groupPages[0]}쪽`;
                        const isAnyFocused = rois.some((rx, i) => rx.type === 'sub_item' && rx.id === r.id && i === selectedRoiIndex);
                        const isGroupCurrentPage = groupItems.some(rx => currentPg && (rx.page_uid === currentPg.page_uid || rx.page === currentPg.page_num));

                        let lastSubIndex = idx;
                        rois.forEach((rx, i) => { if (rx.type === 'sub_item' && rx.id === r.id) lastSubIndex = i; });

                        currentGroupCard = document.createElement('div');
                        currentGroupCard.className = `roi-subgroup-card ${isGroupCurrentPage ? '' : 'other-page'} ${isAnyFocused ? 'has-focus' : ''} ${isAddingThisItem ? 'adding-sub-mode' : ''}`;

                        let groupHeaderHtml = `
                            <div class="subgroup-header" onclick="selectFirstSubInGroup(${idx})">
                                <div class="subgroup-header-left">
                                    <span class="roi-page-tag">${groupPageLabel}</span>
                                    <span class="subgroup-title">Q${r.id}</span>
                                    <span class="subgroup-badge">소문항 ${groupItems.length}개</span>
                                </div>
                                <div class="subgroup-header-right">
                                    ${groupHasPartial
                                        ? `<div class="subgroup-score-badge" title="소문항 배점 합계">총 <span class="score-num">${groupTotalScore}</span>점</div>`
                                        : `<div class="subgroup-score-badge" onclick="event.stopPropagation()" title="대문항 총 배점 (All or Nothing)">총 <input type="number" step="0.5" min="0" class="input-score" style="width:46px; height:22px; font-size:12px; padding:0 4px;" value="${groupTotalScore}" onchange="updateSubGroupTotalScore(${r.id}, this.value)"> 점</div>`
                                    }
                                    <button type="button" class="btn-add-sub" title="소문항 추가" onclick="event.stopPropagation(); startAddAnsRoiMode(${lastSubIndex})">➕ 소문항</button>
                                    <button type="button" class="btn-delete" title="대문항 및 전체 소문항 삭제" onclick="event.stopPropagation(); deleteSubGroup(${r.id})">🗑️</button>
                                </div>
                            </div>
                        `;

                        let groupPartialBarHtml = `
                            <div class="subgroup-partial-bar" onclick="event.stopPropagation()">
                                <label class="partial-score-label" title="체크 시 소문항별 부분점수를 인정하며, 미체크 시 All-or-Nothing(모두 정답이어야 만점)으로 채점됩니다.">
                                    <input type="checkbox" ${groupHasPartial ? 'checked' : ''} onchange="toggleSubGroupPartialScore(${r.id}, this.checked)">
                                    <span>부분 점수 인정</span>
                                </label>
                                <span class="subgroup-partial-status ${groupHasPartial ? 'is-partial' : 'is-all-or-nothing'}">
                                    ${groupHasPartial ? '✓ 소문항별 배점 인정' : '✕ All or Nothing (전체 일치 시 만점)'}
                                </span>
                            </div>
                        `;

                        let groupGuideHtml = isAddingThisItem
                            ? `<div class="adding-sub-guide" style="margin: 4px 0 6px 0;">✏️ 시험지에서 <b>Q${r.id}-${groupItems.length + 1} 답란</b>을 드래그하세요 · 완료/취소: <b>[ESC]</b></div>`
                            : '';

                        currentGroupCard.innerHTML = groupHeaderHtml + groupPartialBarHtml + groupGuideHtml;

                        currentChildrenContainer = document.createElement('div');
                        currentChildrenContainer.className = 'subgroup-children';
                        currentGroupCard.appendChild(currentChildrenContainer);
                        roiListContainer.appendChild(currentGroupCard);
                    }

                    // 개별 소문항 서브 카드 렌더링
                    const isCurrentPage = currentPg && (r.page_uid === currentPg.page_uid || r.page === currentPg.page_num);
                    const isFocused = (selectedRoiIndex === idx);
                    const isThisAdding = targetAddRoi && (targetAddRoi === r || idx === addAnsTargetIndex);

                    const subDiv = document.createElement('div');
                    subDiv.className = `roi-item sub-item-card ${displayType} ${isCurrentPage ? '' : 'other-page'} ${isFocused ? 'selected-focus' : ''} ${isThisAdding ? 'adding-sub-mode' : ''}`;
                    subDiv.draggable = true;
                    subDiv.dataset.index = idx;

                    if (isFocused || isThisAdding) {
                        setTimeout(() => subDiv.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), 50);
                    }

                    let subPlaceholder = '소문항 정답';
                    if (displayType === 'matching_line') {
                        subPlaceholder = '선잇기 정답 (예: (1)-㉢, (2)-㉡ 또는 1-ㄷ, 2-ㄴ)';
                    } else if (displayType === 'essay') {
                        subPlaceholder = '서술형 모범 답안 키워드 / 문장';
                    } else if (displayType === 'short_answer') {
                        subPlaceholder = '소문항 정답 (단답형 또는 OX)';
                    } else if (displayType === 'objective') {
                        subPlaceholder = '정답 번호 (예: 3)';
                    }

                    const subTypeToggleHtml = `
                        <div class="type-toggle">
                            <button type="button" class="type-btn ${displayType === 'objective' ? 'active obj' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'objective')">객관식</button>
                            <button type="button" class="type-btn ${displayType === 'short_answer' ? 'active short' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'short_answer')">단답/OX</button>
                            <button type="button" class="type-btn ${displayType === 'matching_line' ? 'active matching' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'matching_line')">선잇기</button>
                            <button type="button" class="type-btn ${displayType === 'subjective' ? 'active subj' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'subjective')">주관식</button>
                        </div>
                    `;

                    let subCriteriaHtml = '';
                    if (displayType === 'subjective' && r.criteria && r.criteria.trim().length > 0) {
                        subCriteriaHtml = `
                            <div class="criteria-banner" onclick="event.stopPropagation()">
                                <span class="criteria-icon">📋</span>
                                <div class="criteria-text"><strong>채점 기준:</strong> ${escapeHtml(r.criteria)}</div>
                            </div>
                        `;
                    }

                    subDiv.innerHTML = `
                        <div class="roi-item-main-row">
                            <div class="roi-row-left">
                                <span class="sub-item-pill">Q${r.display_num}</span>
                            </div>
                            ${subTypeToggleHtml}
                            <div class="roi-row-right">
                                ${currentGroupHasPartial ? `
                                <div class="score-wrap" onclick="event.stopPropagation()">
                                    <input type="number" step="0.5" class="input-score" value="${r.score}" 
                                           onchange="updateIndividualScore(${idx}, this.value)" 
                                           title="소문항 배점"> 점
                                </div>` : ''}
                                <button type="button" class="btn-delete" title="소문항 삭제" onclick="event.stopPropagation(); deleteRoi(${idx})">🗑️</button>
                            </div>
                        </div>
                        <div class="roi-item-answer-row">
                            <input type="text" class="input-answer" 
                                   placeholder="${subPlaceholder}" 
                                   value="${escapeHtml(r.answer || '')}" 
                                   onclick="event.stopPropagation()"
                                   oninput="handleAnswerInput(${idx}, this.value)"
                                   onchange="handleAnswerChange(${idx}, this.value)">
                        </div>
                        ${subCriteriaHtml}
                    `;

                    subDiv.onclick = (e) => {
                        e.stopPropagation();
                        if (addAnsTargetIndex !== null && !isThisAdding) {
                            addAnsTargetIndex = null;
                            reindexRois();
                        }
                        const targetPageIdx = pages.findIndex(p => p.page_uid === r.page_uid || p.page_num === r.page);
                        const willSelect = (selectedRoiIndex !== idx);
                        if (targetPageIdx >= 0 && targetPageIdx !== activePageIndex) {
                            switchPage(targetPageIdx);
                        }
                        selectedRoiIndex = willSelect ? idx : null;
                        draw();
                        renderSidebar();
                    };

                    subDiv.addEventListener('dragstart', handleDragStart);
                    subDiv.addEventListener('dragover', handleDragOver);
                    subDiv.addEventListener('drop', handleDrop);

                    currentChildrenContainer.appendChild(subDiv);
                    return; // 소문항 렌더링 완료 후 단일 문항 렌더링 스킵
                }

                currentSubGroupId = null;
                currentGroupCard = null;
                currentChildrenContainer = null;
                currentGroupHasPartial = false;

                const displayLabel = r.display_num ? `Q${r.display_num}` : `Q${r.id}`;

                const isCurrentPage = currentPg && (r.page_uid === currentPg.page_uid || r.page === currentPg.page_num);

                const isFocused = (selectedRoiIndex === idx);

                const div = document.createElement('div');

                div.className = `roi-item ${displayType} ${isCurrentPage ? '' : 'other-page'} ${isFocused ? 'selected-focus' : ''} ${isAddingThisItem ? 'adding-sub-mode' : ''}`;

                div.draggable = true;

                div.dataset.index = idx;

                if (isFocused || isAddingThisItem) {

                    setTimeout(() => div.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), 50);

                }

                // 소문항 그룹의 마지막 소문항인지 확인
                const isLastSubInGroup = isSubItem && (
                    idx === rois.length - 1 || rois[idx + 1].type !== 'sub_item' || rois[idx + 1].id !== r.id
                );

                // [2-a 요구사항 해결] 소문항이 이미 설정된 문항뿐 아니라, 단일 문항에서도 소문항 추가 버튼을 항상 표시
                const addSubBtn = (!isSubItem || isLastSubInGroup)
                    ? `<button class="btn-add-sub" onclick="event.stopPropagation(); startAddAnsRoiMode(${idx})">➕ 소문항</button>`
                    : '';



                // 플레이스홀더 설정

                let answerPlaceholder = '정답 번호 (예: 3)';

                if (displayType === 'matching_line') {

                    answerPlaceholder = '선잇기 정답 (예: (1)-㉢, (2)-㉡, (3)-㉠ 또는 1-ㄷ, 2-ㄴ, 3-ㄱ)';

                } else if (displayType === 'essay') {

                    answerPlaceholder = '서술형 모범 답안 키워드 / 문장';

                } else if (displayType === 'short_answer') {

                    answerPlaceholder = isSubItem ? '소문항 정답' : '단답형 정답 또는 OX (예: 가치 또는 ○)';

                }



                const addingGuideHtml = isAddingThisItem

                    ? `<div class="adding-sub-guide">✏️ 시험지에서 <b>Q${r.id}-2 답란</b>을 드래그하세요 · 완료/취소: <b>[ESC]</b></div>`

                    : '';



                // 4대 문항 유형 칩 HTML

                const typeToggleHtml = `

                    <div class="type-toggle">

                        <button class="type-btn ${displayType === 'objective' ? 'active obj' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'objective')">객관식</button>

                        <button class="type-btn ${displayType === 'short_answer' ? 'active short' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'short_answer')">단답/OX</button>

                        <button class="type-btn ${displayType === 'matching_line' ? 'active matching' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'matching_line')">선잇기</button>

						<button class="type-btn ${displayType === 'subjective' ? 'active subj' : ''}" onclick="event.stopPropagation(); setType(${idx}, 'subjective')">주관식</button>

                    </div>

                `;



                // 서술형 채점 기준 배너

                let criteriaHtml = '';

                if (displayType === 'subjective' && r.criteria && r.criteria.trim().length > 0) {

                    criteriaHtml = `

                        <div class="criteria-banner" onclick="event.stopPropagation()">

                            <span class="criteria-icon">📋</span>

                            <div class="criteria-text"><strong>채점 기준:</strong> ${escapeHtml(r.criteria)}</div>

                        </div>

                    `;

                }



                // 선 잇기 특화 섹션

                let matchingHtml = '';

                if (displayType === 'matching_line') {

                    const pairs = parseMatchingPairs(r.answer || '');

                    let pairsChipsHtml = '';

                    if (pairs.length > 0) {

                        pairsChipsHtml = pairs.map((p) => `<span class="pair-chip">🔗 ${escapeHtml(p.from)} ➔ ${escapeHtml(p.to)}</span>`).join('');

                    } else {

                        pairsChipsHtml = `<span class="pair-chip-empty">정답 예시: (1)-㉢, (2)-㉡, (3)-㉠ 또는 1-ㄷ, 2-ㄴ, 3-ㄱ</span>`;

                    }



                    let partialSection = '';

                    if (r.has_partial_score) {

                        const subScoreItems = pairs.map((p, pIdx) => {

                            const pairKey = String(pIdx + 1);

                            const pairScore = (r.sub_scores && r.sub_scores[pairKey] !== undefined)

                                ? r.sub_scores[pairKey]

                                : Math.max(1, Math.floor((r.score || pairs.length) / pairs.length));

                            return `

                                <div class="sub-score-item">

                                    <span class="pair-label">${escapeHtml(p.from)}➔${escapeHtml(p.to)}:</span>

                                    <div>

                                        <input type="number" min="0" step="0.5" class="sub-score-input"

                                               value="${pairScore}"

                                               onchange="updateSubScore(${idx}, '${pairKey}', this.value)"> 점

                                    </div>

                                </div>

                            `;

                        }).join('');



                        partialSection = `

                            <div class="partial-score-box">

                                <div class="sub-scores-grid">

                                    ${subScoreItems || '<span style="font-size:11px; color:#94a3b8;">정답을 입력하면 연결선별 배점란이 생성됩니다.</span>'}

                                </div>

                                <div class="sub-score-total-bar">

                                    <span>✨ 합산 총점: <strong>${r.score}점</strong></span>

                                    <span style="font-size:10.5px; color:#94a3b8;">(각 연결선 점수 합계가 문항 배점에 자동 반영)</span>

                                </div>

                            </div>

                        `;

                    } else {

                        partialSection = `

                            <div style="margin-top:5px; font-size:11px; color:#94a3b8;">

                                ℹ️ <strong>All-or-Nothing</strong>: 모든 연결선이 일치할 때만 만점(${r.score}점) 인정

                            </div>

                        `;

                    }



                    const curDir = (r.matching_direction && r.matching_direction !== 'auto') ? r.matching_direction : ((r.matching_info && r.matching_info.direction) ? r.matching_info.direction : ((r.ans_roi && r.ans_roi.h > r.ans_roi.w * 0.75) ? 'vertical' : 'horizontal'));

                    const aiAnalyzed = Boolean(r.matching_info && r.matching_info.source_dots && r.matching_info.source_dots.length > 0);



                                        const isMatchingExp = (matchingAccordionStates[idx] !== false);
                    matchingHtml = `
                        <div class="matching-box" onclick="event.stopPropagation()">
                            <div class="matching-accordion-header" onclick="toggleMatchingAccordion(${idx})">
                                <span style="font-size:12px; font-weight:700; color:#0f766e; display:flex; align-items:center; gap:6px;">
                                    🔗 선잇기 연결선 및 설정
                                    <button type="button" class="btn-acc-toggle" id="matching-acc-btn-${idx}">${isMatchingExp ? "▲ 접기" : "▼ 펼치기"}</button>
                                </span>
                                <label class="partial-score-label" onclick="event.stopPropagation()">
                                    <input type="checkbox" ${r.has_partial_score ? "checked" : ""} onchange="togglePartialScore(${idx}, this.checked)">
                                    <span>부분 점수 인정</span>
                                </label>
                            </div>
                            <div class="matching-accordion-body" id="matching-body-${idx}" style="display:${isMatchingExp ? "block" : "none"};">


                            <div class="matching-status-bar" style="display:flex; flex-direction:column; align-items:flex-start; gap:6px; padding:6px 8px; background:#ffffff; border-radius:6px; border:1px solid #ccfbf1;">
                                <div style="display:flex; justify-content:space-between; width:100%; align-items:center;">
                                    <span class="badge-ai-status" style="font-size:11px; color:#0f766e;">✨ 방향: <strong>${curDir === 'vertical' ? '세로형 (위 ➔ 아래)' : '가로형 (좌 ➔ 우)'}</strong></span>
                                    <span class="badge-dot-hint" style="font-size:10px; color:var(--text-muted);">💡 점 드래그 이동 가능</span>
                                </div>
                                <div style="display:flex; gap:4px; width:100%;">
                                    <button type="button" class="btn" style="flex:1; font-size:10.5px; padding:3px 4px; border-radius:4px; font-weight:600; cursor:pointer; background:${curDir === 'horizontal' ? '#0284c7' : 'rgba(255,255,255,0.08)'}; color:#fff; border:1px solid ${curDir === 'horizontal' ? '#38bdf8' : 'rgba(255,255,255,0.15)'};" onclick="setMatchingDirection(${idx}, 'horizontal')">가로형 (좌➔우)</button>
                                    <button type="button" class="btn" style="flex:1; font-size:10.5px; padding:3px 4px; border-radius:4px; font-weight:600; cursor:pointer; background:${curDir === 'vertical' ? '#0284c7' : 'rgba(255,255,255,0.08)'}; color:#fff; border:1px solid ${curDir === 'vertical' ? '#38bdf8' : 'rgba(255,255,255,0.15)'};" onclick="setMatchingDirection(${idx}, 'vertical')">세로형 (위➔아래)</button>
                                    <button type="button" class="btn" id="btn-ai-${idx}" style="font-size:10.5px; padding:3px 6px; border-radius:4px; font-weight:600; cursor:pointer; background:rgba(255,255,255,0.08); color:#38bdf8; border:1px solid rgba(56,189,248,0.4);" onclick="triggerGeminiMatchingAnalysis(${idx})" title="Gemini AI로 점 위치 재분석">🔄 AI 재분석</button>
                                </div>
                            </div>
                            <div class="matching-diagram-thumb-wrap">

                                <div class="thumb-header">

                                    <span>🖼️ 문제 다이어그램 크롭 & 연결선</span>

                                    <span class="thumb-badge">${curDir === 'vertical' ? '세로형' : '가로형'}</span>

                                </div>

                                <canvas id="crop-diagram-${idx}" class="matching-diagram-canvas" width="280" height="120"></canvas>

                            </div>
                                                        ${partialSection}
                            </div><!-- end matching-accordion-body -->
                        </div>
                    `;

                }



                // 단답/OX 복수 답안 부분 점수 설정

                let shortPartialHtml = '';

                if (displayType === 'short_answer' && (r.answer && r.answer.includes(','))) {

                    const tokens = (r.answer || '').split(/[,;]+/).map(s => s.trim()).filter(Boolean);

                    if (tokens.length >= 2) {

                        const count = tokens.length;

                        let partialSection = '';

                        if (r.has_partial_score) {

                            const subItems = [];

                            for (let t = 0; t < count; t++) {

                                const subKey = String(t + 1);

                                const labelName = tokens[t] ? `(${t + 1}) ${tokens[t]}` : `답란 ${t + 1}`;

                                const subScore = (r.sub_scores && r.sub_scores[subKey] !== undefined)

                                    ? r.sub_scores[subKey]

                                    : Math.max(1, Math.floor((r.score || count) / count));

                                subItems.push(`

                                    <div class="sub-score-item">

                                        <span class="pair-label">${escapeHtml(labelName)}:</span>

                                        <div>

                                            <input type="number" min="0" step="0.5" class="sub-score-input"

                                                   value="${subScore}"

                                                   onchange="updateSubScore(${idx}, '${subKey}', this.value)"> 점

                                        </div>

                                    </div>

                                `);

                            }

                            partialSection = `

                                <div class="partial-score-box">

                                    <div class="sub-scores-grid">

                                        ${subItems.join('')}

                                    </div>

                                    <div class="sub-score-total-bar">

                                        <span>✨ 합산 총점: <strong>${r.score}점</strong></span>

                                    </div>

                                </div>

                            `;

                        } else {

                            partialSection = `

                                <div style="margin-top:5px; font-size:11px; color:#94a3b8;">

                                    ℹ️ <strong>All-or-Nothing</strong>: 모든 답란이 일치할 때만 만점(${r.score}점) 인정

                                </div>

                            `;

                        }



                        shortPartialHtml = `

                            <div class="partial-score-box" onclick="event.stopPropagation()">

                                <div style="display:flex; justify-content:space-between; align-items:center;">

                                    <span style="font-size:11.5px; font-weight:700; color:#fbbf24;">📝 복수 답안 설정</span>

                                    <label class="partial-score-label">

                                        <input type="checkbox" ${r.has_partial_score ? 'checked' : ''} onchange="togglePartialScore(${idx}, this.checked)">

                                        <span>부분 점수 인정</span>

                                    </label>

                                </div>

                                                            ${partialSection}
                            </div><!-- end matching-accordion-body -->
                        </div>
                    `;

                    }

                }



                div.innerHTML = `

                    <div class="roi-item-main-row">

                        <div class="roi-row-left">

                            <span class="roi-page-tag">${r.page}쪽</span>

                            <span class="roi-title">${displayLabel}</span>

                        </div>

                        ${typeToggleHtml}

                        <div class="roi-row-right">

                            <div class="score-wrap" onclick="event.stopPropagation()">

                                <input type="number" class="input-score" value="${r.score}" 

                                       onchange="updateIndividualScore(${idx}, this.value)" 

                                       ${r.has_partial_score ? 'title="부분 점수 합산 반영 중"' : ''}> 점

                            </div>

                            ${addSubBtn}

                            <button class="btn-delete" title="문항 삭제" onclick="event.stopPropagation(); deleteRoi(${idx})">🗑️</button>

                        </div>

                    </div>

                    ${addingGuideHtml}

                    <div class="roi-item-answer-row">

                        <input type="text" class="input-answer" 

                               placeholder="${answerPlaceholder}" 

                               value="${escapeHtml(r.answer || '')}" 

                               onclick="event.stopPropagation()"

                               oninput="handleAnswerInput(${idx}, this.value)"

                               onchange="handleAnswerChange(${idx}, this.value)">

                    </div>

                    ${matchingHtml}

                    ${shortPartialHtml}

                    ${criteriaHtml}

                `;



                // 문항 카드 클릭 시: 해당 문항 페이지로 이동 및 세트 포커스 토글

                div.onclick = () => {

                    if (addAnsTargetIndex !== null && !isAddingThisItem) {

                        addAnsTargetIndex = null;

                        reindexRois();

                    }

                    const targetPageIdx = pages.findIndex(p => p.page_uid === r.page_uid || p.page_num === r.page);

                    const willSelect = (selectedRoiIndex !== idx);

                    if (targetPageIdx >= 0 && targetPageIdx !== activePageIndex) {

                        switchPage(targetPageIdx);

                    }

                    selectedRoiIndex = willSelect ? idx : null;

                    draw();

                    renderSidebar();

                };



                div.addEventListener('dragstart', handleDragStart);

                div.addEventListener('dragover', handleDragOver);

                div.addEventListener('drop', handleDrop);



                roiListContainer.appendChild(div);

            });



            const displayTotal = Math.round(currentTotal * 100) / 100;
            const displayBase = Math.round((targetScore - currentTotal) * 100) / 100;

            const baseScoreEl = document.getElementById('summaryBaseScore');



            document.getElementById('summaryCount').innerText = rois.length;

            document.getElementById('summaryTotalScore').innerText = displayTotal;



                        if (displayBase < 0) {
                baseScoreEl.className = 'base-score exceeded';
                baseScoreEl.innerText = `초과 (${Math.round(Math.abs(displayBase) * 100) / 100}점)`;
            } else if (displayBase === 0) {
                baseScoreEl.className = 'base-score matched';
                baseScoreEl.innerText = `0점 (만점 일치)`;
            } else {
                baseScoreEl.className = 'base-score';
                baseScoreEl.innerText = `${displayBase}점`;
            }
            const mobBadge = document.getElementById('mobileRoiBadge');
            if (mobBadge) mobBadge.innerText = rois.length;



            // 선잇기 문항 크롭 썸네일 및 미니 캔버스 비동기 렌더링

            setTimeout(renderMatchingCropPreviews, 60);

        }



        // 사이드바 내 선잇기 문항 다이어그램 크롭 및 소문항/답안 페어 미니 캔버스 렌더러

function renderMatchingCropPreviews() {



            rois.forEach((r, idx) => {



                if (getDisplayType(r) !== 'matching_line' || !r.ans_roi) return;







                // 해당 문항이 속한 페이지 이미지 정확히 획득



                const targetPageIdx = pages.findIndex(p => p.page_uid === r.page_uid || p.page_num === r.page);



                const roiImg = (targetPageIdx >= 0 && pageImages[targetPageIdx] && pageImages[targetPageIdx].complete && pageImages[targetPageIdx].naturalWidth > 0)



                    ? pageImages[targetPageIdx]



                    : ((pageImages[activePageIndex] && pageImages[activePageIndex].complete) ? pageImages[activePageIndex] : null);







                if (!roiImg) return;







                // 1. 다이어그램 전체 크롭 캔버스 렌더링



                const diagCanvas = document.getElementById(`crop-diagram-${idx}`);



                if (diagCanvas) {



                    const dCtx = diagCanvas.getContext('2d');



                    const ar = r.ans_roi;



                    diagCanvas.width = diagCanvas.clientWidth || 280;



                    diagCanvas.height = diagCanvas.clientHeight || 120;







                    // 배경을 깔끔한 흰색으로 초기화



                    dCtx.fillStyle = '#ffffff';



                    dCtx.fillRect(0, 0, diagCanvas.width, diagCanvas.height);







                    // 시험지 이미지에서 문항 ROI 영역을 안전하게 크롭하여 그리기



                    const imgW = roiImg.naturalWidth;



                    const imgH = roiImg.naturalHeight;



                    const sx = Math.max(0, Math.min(imgW - 10, ar.x));



                    const sy = Math.max(0, Math.min(imgH - 10, ar.y));



                    const sw = Math.max(10, Math.min(imgW - sx, ar.w));



                    const sh = Math.max(10, Math.min(imgH - sy, ar.h));







                    try {



                        dCtx.drawImage(roiImg, sx, sy, sw, sh, 0, 0, diagCanvas.width, diagCanvas.height);



                    } catch (e) {



                        console.warn('[renderMatchingCropPreviews] drawImage failed', e);



                    }







                    // 연결선들을 이 크롭 캔버스 비율에 맞추어 오버레이



                    const pairs = parseMatchingPairs(r.answer || '');



                    const sDots = (r.matching_info && Array.isArray(r.matching_info.source_dots)) ? r.matching_info.source_dots : [];
                    const tDots = (r.matching_info && Array.isArray(r.matching_info.target_dots)) ? r.matching_info.target_dots : [];
                    const dotArrangement = detectDotArrangement(sDots, tDots, r);
            let dir = 'horizontal';
            if (r.matching_direction && r.matching_direction !== 'auto') {
                dir = r.matching_direction;
            } else if (dotArrangement === 'vertical' || dotArrangement === 'horizontal') {
                dir = dotArrangement;
            } else if (r.matching_info && r.matching_info.direction) {
                dir = r.matching_info.direction;
            } else {
                dir = (r.ans_roi && r.ans_roi.h > r.ans_roi.w * 0.75) ? 'vertical' : 'horizontal';
            }
            const isVertical = (dir === 'vertical');



                    const pairColors = ['#0284c7', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899', '#06b6d4', '#ea580c'];













                    const cleanLabel = (s) => String(s || '').replace(/[\(\)\（\）\s]/g, '');







                    pairs.forEach((p, pIdx) => {



                        const pCol = pairColors[pIdx % pairColors.length];



                        const fromCl = cleanLabel(p.from);



                        const toCl = cleanLabel(p.to);







                        let startPt = null;



                        const matchedSDot = sDots.find(d => matchMatchingLabels(d.label, p.from, pIdx));



                        if (matchedSDot) {



                            const nx = (matchedSDot.roi_norm_x !== undefined) ? matchedSDot.roi_norm_x : matchedSDot.norm_x;



                            const ny = (matchedSDot.roi_norm_y !== undefined) ? matchedSDot.roi_norm_y : matchedSDot.norm_y;



                            startPt = { x: nx * diagCanvas.width, y: ny * diagCanvas.height };



                        } else {



                            startPt = isVertical



                                ? { x: diagCanvas.width * ((pIdx + 0.5) / pairs.length), y: diagCanvas.height * 0.28 }



                                : { x: diagCanvas.width * 0.2, y: diagCanvas.height * ((pIdx + 0.5) / pairs.length) };



                        }







                        let endPt = null;



                        const matchedTDot = tDots.find(d => matchMatchingLabels(d.label, p.to));



                        if (matchedTDot) {



                            const nx = (matchedTDot.roi_norm_x !== undefined) ? matchedTDot.roi_norm_x : matchedTDot.norm_x;



                            const ny = (matchedTDot.roi_norm_y !== undefined) ? matchedTDot.roi_norm_y : matchedTDot.norm_y;



                            endPt = { x: nx * diagCanvas.width, y: ny * diagCanvas.height };



                        } else {



                            const allTargets = Array.from(new Set(pairs.map(item => item.to))).sort();



                            let tIdx = allTargets.indexOf(p.to);



                            if (tIdx < 0) tIdx = pIdx;



                            const tCount = Math.max(allTargets.length, pairs.length);



                            endPt = isVertical



                                ? { x: diagCanvas.width * ((tIdx + 0.5) / tCount), y: diagCanvas.height * 0.85 }



                                : { x: diagCanvas.width * 0.8, y: diagCanvas.height * ((tIdx + 0.5) / tCount) };



                        }







                        // 선 그리기



                        dCtx.save();



                        dCtx.strokeStyle = pCol;



                        dCtx.lineWidth = 2.2;



                        dCtx.beginPath();



                        dCtx.moveTo(startPt.x, startPt.y);



                        dCtx.lineTo(endPt.x, endPt.y);



                        dCtx.stroke();







                        // 시작점 원



                        dCtx.beginPath();



                        dCtx.arc(startPt.x, startPt.y, 3, 0, Math.PI * 2);



                        dCtx.fillStyle = pCol;



                        dCtx.fill();



                        dCtx.strokeStyle = "#fff";



                        dCtx.lineWidth = 1;



                        dCtx.stroke();







                        // 도착점 화살표



                        const angle = Math.atan2(endPt.y - startPt.y, endPt.x - startPt.x);



                        dCtx.beginPath();



                        dCtx.moveTo(endPt.x, endPt.y);



                        dCtx.lineTo(endPt.x - 7 * Math.cos(angle - Math.PI / 7), endPt.y - 7 * Math.sin(angle - Math.PI / 7));



                        dCtx.lineTo(endPt.x - 7 * Math.cos(angle + Math.PI / 7), endPt.y - 7 * Math.sin(angle + Math.PI / 7));



                        dCtx.closePath();



                        dCtx.fillStyle = pCol;



                        dCtx.fill();



                        dCtx.restore();



                    });



                }







                });



        }









        function updateSubGroupTotalScore(parentId, val) {
            const totalScore = Math.max(0, parseFloat(val) || 0);
            const groupItems = rois.filter(r => r.id === parentId && r.type === 'sub_item');
            if (groupItems.length === 0) return;

            pushUndoState();
            const count = groupItems.length;
            const baseScore = Math.round((totalScore / count) * 10) / 10;
            let runningSum = 0;

            groupItems.forEach((item, idx) => {
                if (idx === count - 1) {
                    item.score = Math.max(0, Math.round((totalScore - runningSum) * 10) / 10);
                } else {
                    item.score = baseScore;
                    runningSum += baseScore;
                }
            });

            renderSidebar();
        }

        function updateIndividualScore(idx, val) {

            const r = rois[idx];

            if (!r) return;

            const newScore = parseFloat(val) || 0;

            r.score = newScore;

            if (r.has_partial_score) {

                if (getDisplayType(r) === 'matching_line') {

                    const pairs = parseMatchingPairs(r.answer || '');

                    if (pairs.length > 0) {

                        const base = Math.max(1, Math.floor(newScore / pairs.length));

                        let rem = newScore;

                        pairs.forEach((p, i) => {

                            const k = String(i + 1);

                            const s = (i === pairs.length - 1) ? rem : base;

                            r.sub_scores[k] = s;

                            rem -= s;

                        });

                    }

                }

            }

            renderSidebar();

        }



        function applyTargetScore() {

            const val = parseInt(document.getElementById('targetTotalScore').value);

            if (isNaN(val) || val < 0) {

                alert('올바른 만점 점수를 입력해주세요.');

                return;

            }

            targetScore = val;

            renderSidebar();

        }



        function applyBatchAll() {

            const inputVal = document.getElementById('batchAllVal').value;

            if (inputVal === '') {

                alert('일괄 적용할 점수를 입력해주세요.');

                return;

            }

            const scoreVal = parseInt(inputVal) || 0;

            if (rois.length === 0) return;

            pushUndoState();

            rois.forEach(r => r.score = scoreVal);

            renderSidebar();

        }



        function applyBatchType() {

            const objInput = document.getElementById('batchObjVal').value;

            const subjInput = document.getElementById('batchSubjVal').value;



            if (objInput === '' && subjInput === '') {

                alert('적용할 객관식 또는 주관식 점수를 입력해주세요.');

                return;

            }



            if (rois.length === 0) return;



            pushUndoState();

            rois.forEach(r => {

                if (r.type === 'objective' && objInput !== '') {

                    r.score = parseInt(objInput) || 0;

                } else if (r.type === 'subjective' && subjInput !== '') {

                    r.score = parseInt(subjInput) || 0;

                }

            });

            renderSidebar();

        }



        let dragSrcIndex = null;

        function handleDragStart(e) {

            dragSrcIndex = Number(this.dataset.index);

            e.dataTransfer.effectAllowed = 'move';

        }



        function handleDragOver(e) {

            e.preventDefault();

            e.dataTransfer.dropEffect = 'move';

        }



        function handleDrop(e) {

            e.preventDefault();

            const dropTargetIndex = Number(this.dataset.index);



            if (dragSrcIndex !== null && dragSrcIndex !== dropTargetIndex) {

                pushUndoState();

                const movedItem = rois.splice(dragSrcIndex, 1)[0];

                rois.splice(dropTargetIndex, 0, movedItem);

                reindexRois();

                draw();

                renderSidebar();

            }

        }



        // 페이지 관리 모달 제어

        function openPageManager() {

            renderModalPageList();

            document.getElementById('pageModal').style.display = 'flex';

        }



        function closePageManager() {

            document.getElementById('pageModal').style.display = 'none';

            renderPageTabs();

            loadPage(activePageIndex);

            draw();

            renderSidebar();

        }



        function renderModalPageList() {

            const listEl = document.getElementById('modalPageList');

            listEl.innerHTML = "";



            pages.forEach((page, idx) => {

                const count = rois.filter(r => r.page_uid === page.page_uid).length;

                const row = document.createElement('div');

                row.className = "modal-page-row";



                row.innerHTML = `

                    <div class="modal-page-info">

                        <img src="${page.image_path}" class="modal-page-thumb" alt="${page.page_num}쪽">

                        <div>

                            <div style="font-weight:700; color:#fff;">${page.page_num}쪽 (${page.title || (page.page_num + '쪽')})</div>

                            <div style="font-size:12px; color:#888;">설정된 문항: ${count}개</div>

                        </div>

                    </div>

                    <div class="modal-page-actions">

                        ${idx > 0 ? `<button type="button" class="btn-modal-action" onclick="movePageOrder(${idx}, -1)">▲ 위로</button>` : ''}

                        ${idx < pages.length - 1 ? `<button type="button" class="btn-modal-action" onclick="movePageOrder(${idx}, 1)">▼ 아래로</button>` : ''}

                        ${pages.length > 1 ? `<button type="button" class="btn-modal-action btn-del" onclick="deleteModalPage(${idx})">🗑️ 삭제</button>` : ''}

                    </div>

                `;

                listEl.appendChild(row);

            });

        }



        // 페이지 순서 재정렬 (page_uid를 통해 ROI 무결성 100% 보존!)

        function movePageOrder(idx, dir) {

            const targetIdx = idx + dir;

            if (targetIdx < 0 || targetIdx >= pages.length) return;



            const moved = pages.splice(idx, 1)[0];

            pages.splice(targetIdx, 0, moved);



            // page_num 재정렬

            pages.forEach((p, pIdx) => {

                p.page_num = pIdx + 1;

                p.title = `${p.page_num}쪽`;

            });



            // rois의 표시용 page 번호 동기화 (page_uid는 영구 보존)

            rois.forEach(r => {

                const matched = pages.find(p => p.page_uid === r.page_uid);

                if (matched) {

                    r.page = matched.page_num;

                }

            });



            // 활성 페이지 인덱스 보정

            if (activePageIndex === idx) activePageIndex = targetIdx;

            else if (activePageIndex === targetIdx) activePageIndex = idx;



            pageImages = {}; // 이미지 캐시 리셋

            renderModalPageList();

        }



        function deleteModalPage(idx) {

            const targetPg = pages[idx];

            const qCount = rois.filter(r => r.page_uid === targetPg.page_uid).length;



            let msg = `${targetPg.page_num}쪽 페이지를 삭제하시겠습니까?`;

            if (qCount > 0) {

                msg = `⚠️ 주의: ${targetPg.page_num}쪽에 설정된 ${qCount}개의 문항이 함께 삭제됩니다. 정말 삭제하시겠습니까?`;

            }



            if (confirm(msg)) {

                // 해당 페이지의 ROI 제거

                rois = rois.filter(r => r.page_uid !== targetPg.page_uid);

                reindexRois();



                pages.splice(idx, 1);

                pages.forEach((p, pIdx) => {

                    p.page_num = pIdx + 1;

                    p.title = `${p.page_num}쪽`;

                });



                rois.forEach(r => {

                    const matched = pages.find(p => p.page_uid === r.page_uid);

                    if (matched) r.page = matched.page_num;

                });



                if (activePageIndex >= pages.length) {

                    activePageIndex = pages.length - 1;

                }



                pageImages = {};

                renderModalPageList();

            }

        }



        // -------------------------------------------------------------
        // 세션 만료 재로그인 및 자동 재저장 플로우
        // -------------------------------------------------------------
        let reauthWindow = null;

        function showReauthModal() {
            const modal = document.getElementById('reauthModal');
            if (modal) {
                modal.style.display = 'flex';
                const statusEl = document.getElementById('reauthStatusText');
                if (statusEl) {
                    statusEl.innerHTML = '<span style="color:#64748b;">로그인 완료 시 현재 수정 내용이 즉시 자동 저장됩니다.</span>';
                }
            }
        }

        function closeReauthModal() {
            const modal = document.getElementById('reauthModal');
            if (modal) modal.style.display = 'none';
        }

        function openReauthPopup() {
            const statusEl = document.getElementById('reauthStatusText');
            if (statusEl) {
                statusEl.innerHTML = '<span style="color:#2563eb; font-weight:600;">⏳ 로그인 창이 열렸습니다. 로그인을 진행해주세요...</span>';
            }

            const width = 520;
            const height = 680;
            const left = Math.max(0, Math.round(window.screenX + (window.outerWidth - width) / 2));
            const top = Math.max(0, Math.round(window.screenY + (window.outerHeight - height) / 2));

            reauthWindow = window.open(
                '/views/auth/login.php?popup=1',
                'ssg_reauth_popup',
                `width=${width},height=${height},left=${left},top=${top},scrollbars=yes,resizable=yes,status=no`
            );

            if (!reauthWindow || reauthWindow.closed || typeof reauthWindow.closed === 'undefined') {
                alert('브라우저에서 팝업이 차단되었습니다.\n주소창 우측 상단의 팝업 차단을 해제하고 다시 시도해주세요.');
            }
        }

        // 팝업으로부터 로그인 완료 신호(postMessage) 수신
        window.addEventListener('message', function(event) {
            if (event.origin !== window.location.origin) return;
            if (event.data && (event.data.type === 'SSG_AUTH_SUCCESS' || event.data === 'SSG_AUTH_SUCCESS')) {
                console.log('[SSG Reauth] 재로그인 성공 신호 수신됨! 자동 재저장 실행');
                const statusEl = document.getElementById('reauthStatusText');
                if (statusEl) {
                    statusEl.innerHTML = '<span style="color:#16a34a; font-weight:700;">✅ 인증 확인 완료! 수정한 템플릿을 저장하는 중...</span>';
                }

                try {
                    if (reauthWindow && !reauthWindow.closed) {
                        reauthWindow.close();
                    }
                } catch(e) {}

                setTimeout(function() {
                    closeReauthModal();
                    saveTemplate(true); // 재인증 성공 후 자동 저장 플래그
                }, 600);
            }
        });

        // -------------------------------------------------------------
        // 백그라운드 세션 유지 핑 (Heartbeat) - 5분마다 무음 실행
        // -------------------------------------------------------------
        setInterval(function() {
            fetch('/api/auth/ping.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }
            })
            .then(res => {
                if (res.status === 401) {
                    console.warn('[SSG Session] 서버 세션이 만료되었습니다. 저장 시 재인증 모달이 표시됩니다.');
                }
            })
            .catch(err => {
                console.debug('[SSG Ping]', err);
            });
        }, 5 * 60 * 1000);

        // 최종 템플릿 저장 (Contract A, B 동시 전송)
        function saveTemplate(isRetry = false) {
            if (rois.length === 0) {
                alert('설정된 ROI가 없습니다. 영역을 먼저 지정해주세요.');
                return;
            }

            const saveBtn = document.querySelector('.btn-save-header');
            const originalBtnText = saveBtn ? saveBtn.textContent : '';
            if (saveBtn) {
                saveBtn.disabled = true;
                saveBtn.textContent = isRetry ? '💾 인증 갱신 후 저장 중...' : '💾 저장 중...';
            }

            fetch('/api/templates/save.php', {
                method: 'POST',
                headers: { 
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    template_id: templateId,
                    roi_data: rois,
                    pages_data: pages,
                    privacy_mask_data: privacyMaskRois
                })
            })
            .then(async res => {
                // 1. 401 Unauthorized 사전 감지 (Dothome 아파치 HTML 에러 페이지 사전 차단)
                if (res.status === 401) {
                    showReauthModal();
                    return null;
                }

                // 2. 비정상 응답 (403, 500, 리다이렉트 등)
                if (!res.ok) {
                    const text = await res.text();
                    try {
                        const json = JSON.parse(text);
                        if (json.session_expired || json.redirect || json.error?.includes('로그인')) {
                            showReauthModal();
                            return null;
                        }
                        throw new Error(json.error || json.message || ('HTTP ' + res.status));
                    } catch (parseErr) {
                        if (text.includes('Unauthorized') || text.includes('로그인') || text.includes('login') || res.status === 403) {
                            showReauthModal();
                            return null;
                        }
                        throw new Error('서버 응답 오류 (HTTP ' + res.status + ')');
                    }
                }

                return res.json();
            })
            .then(data => {
                if (!data) return; // 401 재인증 플로우 진행 중

                if (data.success) {
                    alert(isRetry 
                        ? '인증이 갱신되어 템플릿 설정(페이지 및 ROI)이 성공적으로 저장되었습니다!' 
                        : '템플릿 설정(페이지 및 ROI)이 성공적으로 저장되었습니다.');
                    location.href = <?= json_encode($returnUrl) ?>;
                } else {
                    if (data.session_expired || data.error?.includes('로그인') || data.message?.includes('로그인')) {
                        showReauthModal();
                    } else {
                        alert('저장 실패: ' + (data.error || data.message || '알 수 없는 오류'));
                    }
                }
            })
            .catch(err => {
                // Dothome 등에서 HTML이 넘어와 SyntaxError('<')가 난 경우에도 안전하게 재로그인 모달 표시
                if (err.message && (err.message.includes('Unexpected token') || err.message.includes('JSON.parse'))) {
                    showReauthModal();
                } else {
                    alert('서버 통신 오류가 발생했습니다: ' + err.message);
                }
            })
            .finally(() => {
                if (saveBtn) {
                    saveBtn.disabled = false;
                    saveBtn.textContent = originalBtnText || '💾 저장';
                }
            });
        }

        function toggleHeaderManageMenu(e) {
            if (e) e.stopPropagation();
            const menu = document.getElementById('headerManageMenu');
            const btn = document.getElementById('btnHeaderManage');
            if (!menu) return;
            const next = !menu.classList.contains('open');
            menu.classList.toggle('open', next);
            if (btn) btn.setAttribute('aria-expanded', next ? 'true' : 'false');
        }
        function closeHeaderManageMenu() {
            const menu = document.getElementById('headerManageMenu');
            const btn = document.getElementById('btnHeaderManage');
            if (menu) menu.classList.remove('open');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        }
        document.addEventListener('click', function(e) {
            const wrap = document.getElementById('headerManageWrap');
            if (wrap && !wrap.contains(e.target)) closeHeaderManageMenu();
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeHeaderManageMenu();
        });



        // AI 자동 완성 다시 받기 API 호출
        async function reExtractAi() {
            if (rois.length > 0) {
                if (!confirm("기존에 설정된 ROI 영역(사각형)이 Upstage AI 자동 인식 결과로 갱신됩니다.\n(입력된 정답과 배점은 안전하게 보존됩니다.) 계속하시겠습니까?")) {
                    return;
                }
            }

            showToast("문항 영역을 다시 인식하고 있습니다...", 6000);

            try {
                // 기존 사용자 입력 정답/배점/채점기준/선잇기 정보 백업 (display_num 및 id 기준 매핑)
                const answerBackupMap = new Map();
                rois.forEach(r => {
                    const data = {
                        answer: r.answer || '',
                        score: r.score,
                        has_partial_score: r.has_partial_score,
                        sub_scores: r.sub_scores,
                        criteria: r.criteria || '',
                        matching_direction: r.matching_direction,
                        matching_info: r.matching_info,
                        pairs: r.pairs
                    };
                    if (r.display_num) answerBackupMap.set(String(r.display_num), data);
                    if (r.id) answerBackupMap.set(String(r.id), data);
                });

                const response = await fetch('/api/templates/auto_extract.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ template_id: templateId })
                });
                const data = await response.json();

                if (data.success) {
                    if (Array.isArray(data.privacy_mask_rois)) {
                        privacyMaskRois = data.privacy_mask_rois;
                    }
                    rois = (Array.isArray(data.rois) ? data.rois : []).map((r, i) => {
                        const pageNum = parseInt(r.page) || 1;
                        const matchedPage = pages.find(p => p.page_uid === r.page_uid) || pages[pageNum - 1] || pages[0];
                        const rawId = r.id || (i + 1);
                        const subId = r.sub_id || null;
                        const displayNum = r.display_num || (subId ? `${rawId}-${subId}` : `${rawId}`);

                        // 기존 백업 정답 및 점수 복원 (display_num 우선, id 차선)
                        const backup = answerBackupMap.get(String(displayNum)) || answerBackupMap.get(String(rawId)) || {};
                        const preservedAnswer = (backup.answer !== undefined && backup.answer !== '') ? backup.answer : (r.answer || '');
                        const preservedScore = (backup.score !== undefined && backup.score !== 0) ? backup.score : (typeof r.score === 'number' ? r.score : 0);
                        const preservedPartial = backup.has_partial_score !== undefined ? Boolean(backup.has_partial_score) : Boolean(r.has_partial_score);
                        const preservedSubScores = (backup.sub_scores && Object.keys(backup.sub_scores).length > 0) ? backup.sub_scores : ((typeof r.sub_scores === 'object' && r.sub_scores !== null) ? r.sub_scores : {});
                        const preservedCriteria = (backup.criteria !== undefined && backup.criteria !== '') ? backup.criteria : (r.criteria || '');
                        const preservedDirection = backup.matching_direction || r.matching_direction || 'auto';
                        const preservedMatchingInfo = r.matching_info || backup.matching_info || null;

                        return {
                            id: rawId,
                            sub_id: subId,
                            display_num: displayNum,
                            page_uid: r.page_uid || (matchedPage ? matchedPage.page_uid : 'p_1_default'),
                            page: matchedPage ? matchedPage.page_num : pageNum,
                            num_roi: r.num_roi || { x: 50, y: 50, w: 50, h: 30 },
                            ans_roi: r.ans_roi || { x: 110, y: 50, w: 60, h: 35 },
                            ans_rois: Array.isArray(r.ans_rois) ? r.ans_rois : null,
                            type: r.type || 'objective',
                            sub_type: r.sub_type || r.type || 'objective',
                            answer: preservedAnswer,
                            score: preservedScore,
                            has_partial_score: preservedPartial,
                            sub_scores: preservedSubScores,
                            criteria: preservedCriteria,
                            matching_direction: preservedDirection,
                            matching_info: preservedMatchingInfo,
                            pairs: r.pairs || backup.pairs || null
                        };
                    });

                    draw();
                    renderSidebar();
                    renderPageTabs();
                    showToast(`${rois.length}개 문항 영역을 다시 인식했습니다.`, 4000);
                } else {
                    alert("AI 자동 완성 실패: " + (data.error || "문항을 추출하지 못했습니다."));
                }
            } catch (err) {
                alert("서버 통신 오류: " + err.message);
            }
        }



        // 전체 문항 ROI 초기화

        function resetAllRois() {

            if (rois.length === 0) return;

            if (confirm("모든 문항 사각형(ROI)을 초기화하시겠습니까? 처음부터 직접 그릴 수 있습니다.")) {

                pushUndoState();

                rois = [];

                tempNumRoi = null;

                currentStage = 'NUM';

                selectedRoiIndex = null;

                draw();

                renderSidebar();

                renderPageTabs();

                showToast("전체 문항 영역이 초기화되었습니다.");

            }

        }



        // 알림 토스트 표시

        function showToast(msg, duration = 3500) {

            const existing = document.querySelector('.toast-banner');

            if (existing) existing.remove();



            const toast = document.createElement('div');

            toast.className = 'toast-banner';

            toast.innerHTML = `<span>🔔</span> <span>${msg}</span>`;

            document.body.appendChild(toast);



            setTimeout(() => {

                if (toast.parentNode) {

                    toast.style.transition = 'opacity 0.4s';

                    toast.style.opacity = '0';

                    setTimeout(() => toast.remove(), 400);

                }

            }, duration);

        }



        // 초기 로드 시 ?ai=1 안내 토스트

        window.addEventListener('DOMContentLoaded', () => {

            const urlParams = new URLSearchParams(window.location.search);

            if (urlParams.get('ai') === '1' && rois.length > 0) {

                showToast(`${rois.length}개 문항이 자동 인식되었습니다.`, 6000);

            }

        });

    

        // [Phase 2] 정답표(이원목적분류표) 모달 관리

        let ansKeyActiveTab = 'file';

        let modalSelectedAnsKeyFile = null;



        function openAnswerKeyModal() {

            const m = document.getElementById('answerKeyModal');

            if (m) m.style.display = 'flex';

            initAnsKeyModalHandlers();

        }



        function closeAnswerKeyModal() {

            const m = document.getElementById('answerKeyModal');

            if (m) m.style.display = 'none';

        }



        function switchAnsKeyTab(tab) {

            ansKeyActiveTab = tab;

            const tabBtnFile = document.getElementById('tabBtnFile');

            const tabBtnText = document.getElementById('tabBtnText');

            const fileTab = document.getElementById('ansKeyFileTab');

            const textTab = document.getElementById('ansKeyTextTab');



            if (tab === 'file') {

                tabBtnFile.style.background = '#0284c7';

                tabBtnFile.style.color = '#fff';

                tabBtnText.style.background = '#f1f5f9';

                tabBtnText.style.color = '#475569';

                fileTab.style.display = 'block';

                textTab.style.display = 'none';

            } else {

                tabBtnText.style.background = '#0284c7';

                tabBtnText.style.color = '#fff';

                tabBtnFile.style.background = '#f1f5f9';

                tabBtnFile.style.color = '#475569';

                textTab.style.display = 'block';

                fileTab.style.display = 'none';

            }

        }



        let ansKeyDropzoneInit = false;

        function initAnsKeyModalHandlers() {

            if (ansKeyDropzoneInit) return;

            ansKeyDropzoneInit = true;



            const dz = document.getElementById('ansKeyModalDropzone');

            const fi = document.getElementById('ansKeyModalFileInput');

            if (!dz || !fi) return;



            dz.addEventListener('click', () => fi.click());

            fi.addEventListener('change', (e) => {

                if (e.target.files && e.target.files[0]) {

                    setModalAnsKeyFile(e.target.files[0]);

                }

            });



            dz.addEventListener('dragover', (e) => {

                e.preventDefault();

                dz.style.borderColor = '#0284c7';

                dz.style.background = '#f0f9ff';

            });

            dz.addEventListener('dragleave', () => {

                dz.style.borderColor = '#cbd5e1';

                dz.style.background = '#f8fafc';

            });

            dz.addEventListener('drop', (e) => {

                e.preventDefault();

                dz.style.borderColor = '#cbd5e1';

                dz.style.background = '#f8fafc';

                if (e.dataTransfer.files && e.dataTransfer.files[0]) {

                    setModalAnsKeyFile(e.dataTransfer.files[0]);

                }

            });

        }



        function setModalAnsKeyFile(file) {

            modalSelectedAnsKeyFile = file;

            const t = document.getElementById('ansKeyModalFileText');

            const st = document.getElementById('ansKeyModalFileSubtext');

            if (t) t.innerHTML = `✅ 선택된 파일: <strong style="color:#0284c7;">${file.name}</strong>`;

            if (st) st.innerHTML = `크기: ${(file.size / 1024).toFixed(1)} KB (준비 완료)`;

        }



        async function submitAnswerKeyModal() {

            const btn = document.getElementById('btnSubmitAnsKey');

            const formData = new FormData();

            formData.append('template_id', templateId);



            if (ansKeyActiveTab === 'file') {

                if (!modalSelectedAnsKeyFile) {

                    alert('이원목적분류표 PDF 또는 이미지 파일을 선택해주세요.');

                    return;

                }

                formData.append('answer_key_file', modalSelectedAnsKeyFile, modalSelectedAnsKeyFile.name);

            } else {

                const ta = document.getElementById('ansKeyModalTextarea');

                const txt = ta ? ta.value.trim() : '';

                if (!txt) {

                    alert('정답표 텍스트 또는 표 내용을 입력해주세요.');

                    return;

                }

                formData.append('answer_key_text', txt);

            }



            btn.disabled = true;

            btn.innerText = '⏳ AI 분석 중...';



            try {

                const res = await fetch('/api/templates/parse_answer_key.php', {

                    method: 'POST',

                    body: formData

                });

                const data = await res.json();



                if (!data.success) {

                    alert(data.error || '정답표 분석에 실패했습니다.');

                    return;

                }



                if (Array.isArray(data.data.bound_rois) && data.data.bound_rois.length > 0) {

                    rois = data.data.bound_rois;

                    pushUndoState();

                    draw();

                    renderSidebar();

                    closeAnswerKeyModal();

                    showToast(`${data.data.parsed_count}개 문항의 정답과 배점을 적용했습니다.`, 4500);

                } else {

                    alert('정답표에서 문항 데이터를 찾았으나 기존 시험지 문항 번호와 매칭되지 않았습니다.');

                }

            } catch (err) {

                alert('서버 통신 오류가 발생했습니다: ' + err.message);

            } finally {

                btn.disabled = false;

                btn.innerText = '🚀 정답표 분석 및 적용';

            }

        }



        // 상단 툴바 개인정보 마스킹 버튼 핸들러

        function handleMaskToolClick() {

            if (activePageIndex !== 0) {

                switchPage(0);

            }

            if (!privacyMaskRois || privacyMaskRois.length === 0) {

                const defW = Math.round(canvas.width * 0.38);

                const defH = 90;

                const defX = Math.round(canvas.width - defW - 30);

                const defY = 30;

                privacyMaskRois = [{

                    page: 1,

                    x: defX,

                    y: defY,

                    w: defW,

                    h: defH,

                    label: 'student_info'

                }];

                selectedMaskIndex = 0;

                selectedRoiIndex = null;

                draw();

                showToast("🛡️ 1쪽 상단에 개인정보 마스킹 영역이 생성되었습니다. 드래그하여 크기를 조절하세요.");

            } else {

                selectedMaskIndex = 0;

                selectedRoiIndex = null;

                draw();

                showToast("🛡️ 개인정보 마스킹 영역이 선택되었습니다. 드래그하여 위치/크기를 조절하거나 [Delete]로 삭제할 수 있습니다.");
            }
        }

        function getCanvasTypeStyle(dType) {
            if (dType === 'matching_line') {
                return { color: '#0d9488', dragFill: 'rgba(13, 148, 136, 0.18)', glow: '#2dd4bf', tag: '[선잇기]' };
            }
            if (dType === 'subjective') {
                return { color: '#7c3aed', dragFill: 'rgba(124, 58, 237, 0.18)', glow: '#a78bfa', tag: '[주관식]' };
            }
            if (dType === 'short_answer') {
                return { color: '#d97706', dragFill: 'rgba(217, 119, 6, 0.18)', glow: '#f59e0b', tag: '[단답/OX]' };
            }
            return { color: '#0284c7', dragFill: 'rgba(2, 132, 199, 0.18)', glow: '#38bdf8', tag: '[객관식]' };
        }

        function drawCanvasLabelPill(ctx, text, x, baselineY, textColor, alpha = 1.0) {
            ctx.save();
            ctx.globalAlpha = alpha;
            ctx.font = 'bold 12.5px sans-serif';
            const padX = 5;
            const txtW = ctx.measureText(text).width;
            const pillW = txtW + padX * 2;
            const pillH = 18;
            const pillX = x;
            const pillY = Math.max(2, baselineY - 14);
            ctx.fillStyle = 'rgba(255, 255, 255, 0.92)';
            ctx.strokeStyle = textColor;
            ctx.lineWidth = 1;
            ctx.beginPath();
            if (ctx.roundRect) {
                ctx.roundRect(pillX, pillY, pillW, pillH, 4);
            } else {
                ctx.rect(pillX, pillY, pillW, pillH);
            }
            ctx.fill();
            ctx.stroke();
            ctx.fillStyle = textColor;
            ctx.textBaseline = 'middle';
            ctx.fillText(text, pillX + padX, pillY + pillH / 2 + 0.5);
            ctx.restore();
        }

        // 1쪽/2쪽 페이지 탭을 시험지 영역(.canvas-panel) 가로 정중앙에 맞춤
        (function syncPageTabsCenter() {
            const canvasPanel = document.querySelector('.canvas-panel');
            const headerLeft = document.querySelector('.header-left');
            const headerRight = document.querySelector('.header-right');
            const headerCenter = document.querySelector('.header-center');
            if (!canvasPanel || !headerCenter) return;

            const update = () => {
                if (window.innerWidth < 1025) {
                    headerCenter.style.removeProperty('--canvas-tabs-left');
                    return;
                }
                const cRect = canvasPanel.getBoundingClientRect();
                const tWidth = headerCenter.getBoundingClientRect().width;
                const lEdge = headerLeft ? headerLeft.getBoundingClientRect().right + 12 : 12;
                const rEdge = headerRight ? headerRight.getBoundingClientRect().left - 12 : window.innerWidth - 12;
                const idealLeft = cRect.left + (cRect.width / 2) - (tWidth / 2);
                const clampedLeft = Math.max(lEdge, Math.min(idealLeft, rEdge - tWidth));
                headerCenter.style.setProperty('--canvas-tabs-left', Math.round(clampedLeft) + 'px');
            };
            update();
            window.addEventListener('resize', update);
            if (typeof ResizeObserver !== 'undefined') {
                new ResizeObserver(update).observe(canvasPanel);
                new ResizeObserver(update).observe(headerCenter);
            }
        })();

    </script>

</body>

</html>


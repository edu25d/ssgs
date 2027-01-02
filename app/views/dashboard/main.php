<?php
/**
 * views/dashboard/main.php
 * 교사 메인 대시보드 뷰 (모던 & 반응형 시스템 탑재)
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/utils.php';

$userId = requireTeacherAuth();

// 1. 교사 기본 정보 조회
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id");
$stmt->execute(['id' => $userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$teacherUsername = $user['username'] ?? ('user' . $user['id']);
$isGoogleConnected = !empty($user['google_access_token']);

// 2. 학급 목록 및 학급별 등록 학생 수 카운트 조회
$classStmt = $pdo->prepare("
    SELECT c.*, 
           (SELECT COUNT(*) FROM students s WHERE s.class_id = c.id AND s.is_active = 1) AS student_count
    FROM classes c 
    WHERE c.user_id = :u AND c.is_active = 1 
    ORDER BY c.id ASC
");
$classStmt->execute(['u' => $userId]);
$classes = $classStmt->fetchAll(PDO::FETCH_ASSOC);

// 3. 학급 입력기(키오스크) 계정 목록 조회 및 학급별 그룹화
$kioskStmt = $pdo->prepare("
    SELECT k.* 
    FROM kiosk_accounts k
    JOIN classes c ON k.class_id = c.id
    WHERE c.user_id = :u
    ORDER BY k.id ASC
");
$kioskStmt->execute(['u' => $userId]);
$allKiosks = $kioskStmt->fetchAll(PDO::FETCH_ASSOC);

$kiosksByClass = [];
foreach ($allKiosks as $k) {
    $kiosksByClass[$k['class_id']][] = $k;
}

// 4. 템플릿 목록 조회
$tplStmt = $pdo->prepare("SELECT * FROM templates WHERE user_id = :u ORDER BY id DESC");
$tplStmt->execute(['u' => $userId]);
$templates = $tplStmt->fetchAll(PDO::FETCH_ASSOC);

// sheet_gid 컬럼 부재 시 자동 추가 (Self-Healing)
try {
    $pdo->query("SELECT sheet_gid FROM assignments LIMIT 1");
} catch (Exception $e) {
    $pdo->exec("ALTER TABLE assignments ADD COLUMN sheet_gid VARCHAR(64) NULL DEFAULT NULL");
}

// 5. 배정된 평가 현황 및 실시간 통계 조회
$assignStmt = $pdo->prepare("
    SELECT a.*, t.title AS template_title, c.class_name, c.sheet_id,
           (SELECT COUNT(*) FROM exam_results er WHERE er.assignment_id = a.id) AS submitted_count,
           (SELECT COUNT(*) FROM exam_results er WHERE er.assignment_id = a.id AND er.is_reviewed = 0) AS pending_review_count,
           (SELECT ROUND(AVG(er.total_score), 1) FROM exam_results er WHERE er.assignment_id = a.id) AS avg_score,
           (SELECT COUNT(*) FROM students s WHERE s.class_id = c.id AND s.is_active = 1) AS total_students
    FROM assignments a
    JOIN templates t ON a.template_id = t.id
    JOIN classes c ON a.class_id = c.id
    WHERE t.user_id = :u
    ORDER BY a.created_at DESC
");
$assignStmt->execute(['u' => $userId]);
$assignments = $assignStmt->fetchAll(PDO::FETCH_ASSOC);

$activeAssignCount = 0;
$archivedAssignCount = 0;
$totalPendingReview = 0;
foreach ($assignments as $a) {
    if ($a['status'] === 'completed') {
        $archivedAssignCount++;
    } else {
        $activeAssignCount++;
        $totalPendingReview += (int)($a['pending_review_count'] ?? 0);
    }
}

$currentTab = in_array($_GET['tab'] ?? 'dashboard', ['dashboard', 'classes', 'settings'], true)
    ? ($_GET['tab'] ?? 'dashboard')
    : 'dashboard';
$preselectTplId = isset($_GET['assign_tpl']) ? (int)$_GET['assign_tpl'] : 0;

// 템플릿별 문항수·배점 요약 계산 (list.php와 동일 기준)
$templateSummaries = [];
foreach ($templates as $t) {
    $roiItems = json_decode($t['roi_data'] ?? '[]', true);
    $qCnt = is_array($roiItems) ? count($roiItems) : 0;
    $tScore = 0;
    if (is_array($roiItems)) {
        foreach ($roiItems as $r) {
            $tScore += (float)($r['score'] ?? 0);
        }
    }
    $templateSummaries[(int)$t['id']] = [
        'count' => $qCnt,
        'score' => (int)round($tScore),
    ];
}

// 학급을 학년별 그룹으로 분류 (B안 알약 박스용)
$classesByGrade = [];
foreach ($classes as $c) {
    $cName = trim((string)($c['class_name'] ?? ''));
    if (preg_match('/^(\d+)\s*학년\s*(.+)$/u', $cName, $gm)) {
        $gLabel = $gm[1] . '학년';
        $shortName = trim($gm[2]);
    } elseif (preg_match('/^(\d+)-(\d+)$/u', $cName, $gm)) {
        $gLabel = $gm[1] . '학년';
        $shortName = $gm[2] . '반';
    } else {
        $gLabel = '기타';
        $shortName = $cName;
    }
    $c['short_label'] = $shortName;
    $classesByGrade[$gLabel][] = $c;
}

// [신규] 활성(진행 중) 평가 중 가장 최근 1건 추출 (모바일 퀵 스캔 히어로 배너용)
$activeHeroAssign = null;
foreach ($assignments as $a) {
    if ($a['status'] !== 'completed') {
        $activeHeroAssign = $a;
        break;
    }
}

// 6. 구글 드라이브 정보 및 OAuth URL 구성
$folderName = $user['google_folder_name'] ?? '쌤글라스';
$fullPath   = '/' . $folderName;
$folderId   = $user['google_root_folder_id'] ?? '';

$driveUrl = !empty($folderId) 
    ? "https://drive.google.com/drive/folders/" . urlencode($folderId) 
    : "https://drive.google.com/";

$clientId    = env('GOOGLE_CLIENT_ID', '');
$redirectUri = env('GOOGLE_REDIRECT_URI', getBaseUrl() . "/google_callback.php");

// Refresh Token이 이미 DB에 있으면 consent 불필요 → "확인하지 않은 앱" 경고 화면 스킵
$needConsent = empty($user['google_refresh_token']);
$googleParams = [
    'client_id'     => $clientId,
    'redirect_uri'  => $redirectUri,
    'response_type' => 'code',
    'scope'         => 'openid email profile https://www.googleapis.com/auth/drive https://www.googleapis.com/auth/spreadsheets',
    'access_type'   => 'offline',
    'prompt'        => $needConsent ? 'consent select_account' : 'select_account'
];
// OAuth state(CSRF) 난수 발급: 콜백에서 세션 값과 대조한다.
$_SESSION['oauth_state'] = bin2hex(random_bytes(16));
$googleParams['state'] = $_SESSION['oauth_state'];
$googleAuthUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($googleParams);

$baseUrl = getBaseUrl();
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">
    <title>교사 대시보드 - 쌤글라스</title>
    <script src="/public/js/csrf.js"></script>

    <script>
        // 에디터 등에서 팝업으로 재로그인한 경우 부모 창에 성공 알림 후 팝업 자동 닫기 (Failsafe)
        if (window.opener && (window.name === 'ssg_reauth_popup' || window.name === 'ssg_login_popup')) {
            try {
                window.opener.postMessage({ type: 'SSG_AUTH_SUCCESS' }, window.location.origin);
                window.close();
            } catch(e) {}
        }
    </script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <link rel="stylesheet" href="/public/assets/css/dashboard.css?v=<?= file_exists(APP_ROOT . '/public/assets/css/dashboard.css') ? filemtime(APP_ROOT . '/public/assets/css/dashboard.css') : time() ?>">
    <style>
        .btn-collect-pdf {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 13px;
            background: var(--primary);
            color: #ffffff;
            font-size: 0.78rem;
            font-weight: 700;
            border-radius: 7px;
            text-decoration: none;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
            transition: background 0.15s;
        }
        .btn-collect-pdf:hover {
            background: var(--primary-hover);
        }
        .track-pdf {
            background: var(--primary) !important;
            color: #ffffff !important;
            box-shadow: 0 1px 3px rgba(38, 35, 30, 0.12) !important;
        }
        @keyframes kioskShake {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-6px); }
            40%, 80% { transform: translateX(6px); }
        }
        .kiosk-shake-highlight {
            animation: kioskShake 0.4s ease-in-out;
            border-color: var(--warning) !important;
            background-color: var(--warning-light) !important;
            box-shadow: 0 0 0 3px rgba(217, 119, 6, 0.25) !important;
        }
    </style>
</head>
<body>
    <div id="toast">알림</div>

    <div class="ssg-app-shell">
        <?php
            $activeNav = $currentTab;
            $sideActiveCount = $activeAssignCount;
            $sideWaitCount = $totalPendingReview;
            include APP_ROOT . '/includes/components/sidebar.php';
        ?>
        <main class="ssg-main">
    <div class="dashboard-container">
        <?php if (isDemoUser()): ?>
        <div style="background:var(--primary-light); border:1px solid var(--primary-border); color:var(--primary-strong); padding:12px 16px; border-radius:10px; margin-bottom:16px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; font-size:0.9rem;">
            <div>
                <strong>체험용 데모 모드 (일부 제한)</strong> — 샘플 학급과 채점 검수 화면, 템플릿 등록을 체험하실 수 있습니다. (삭제·학급 변경·AI 채점 실행은 제한됩니다)
            </div>
            <form method="POST" action="/api/auth/logout.php" style="display:inline; margin:0;">
                <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                <button type="submit" style="background:var(--primary-hover); color:#fff; padding:6px 12px; border-radius:8px; border:none; cursor:pointer; font-weight:700; font-size:0.84rem; font-family:inherit;">데모 종료</button>
            </form>
        </div>
        <?php endif; ?>

        <?php if ($currentTab === 'classes'): ?>
        <!-- [학급 관리 탭] 최상단 대형 내 공부방 접속 QR 배너 + 학급 카드 그리드 -->
        <section id="tabSectionClasses" class="dashboard-card" style="display:block;">
            <div class="section-header">
                <h2 class="section-title">학급 관리 &amp; 내 공부방 QR</h2>
                <button type="button" class="btn btn-sm btn-primary" onclick="openAddModal()">+ 새 학급 추가</button>
            </div>

            <?php if (!empty($classes)): ?>
            <div class="classes-qr-hero">
                <div class="classes-qr-hero-left">
                    <div class="classes-qr-preview-box" id="classesHeroQrBox"></div>
                    <div>
                        <div style="font-size:1.05rem; font-weight:800; color:var(--gray-900); margin-bottom:4px;">내 공부방 접속 QR</div>
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <select id="classesHeroQrSelect" onchange="updateClassesHeroQr()" style="padding:6px 10px; border:1px solid var(--primary-border); border-radius:8px; background:#fff; font-weight:700; font-size:0.88rem; color:var(--gray-900);">
                                <?php foreach ($classes as $c):
                                    $cId = (int)$c['id'];
                                    $cUrl = "{$baseUrl}/views/student/login.php?class_id={$cId}";
                                ?>
                                    <option value="<?= e($cUrl) ?>" data-class-id="<?= $cId ?>" data-class-name="<?= e($c['class_name']) ?>"><?= e($c['class_name']) ?> (<?= (int)($c['student_count'] ?? 0) ?>명)</option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="copyClassesHeroUrl()">학생 접속 링크 복사</button>
                            <button type="button" class="btn btn-sm btn-primary" onclick="openClassesHeroQrModal()">교실 TV 크게 띄우기</button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (empty($classes)): ?>
                <div id="emptyClassNotice" style="background: var(--gray-50); padding: 30px; border-radius: 8px; text-align: center; border: 1px dashed var(--border-strong);">
                    <p style="color: var(--text-muted); font-size: 1.05rem; margin-bottom: 15px;">등록된 학급이 없습니다.</p>
                    <button type="button" class="btn btn-primary" onclick="openAddModal()">지금 학급 만들기</button>
                </div>
                <div class="class-grid" id="classGridContainer" style="display:none;"></div>
            <?php else: ?>
                <div class="class-grid" id="classGridContainer">
                    <?php foreach ($classes as $c): 
                        $cId = (int)$c['id'];
                        $classKiosks = $kiosksByClass[$cId] ?? [];
                        $classPortalUrl = "{$baseUrl}/views/student/login.php?class_id={$cId}";
                        $studentCount = (int)($c['student_count'] ?? 0);
                    ?>
                        <div class="class-card">
                            <div>
                                <!-- 1단: 학급명 + 학생 수 + 설정 버튼 -->
                                <div class="class-card-header">
                                    <div class="class-card-title">
                                        <span class="class-name-text"><?= e($c['class_name']) ?></span>
                                        <span class="student-badge"><?= $studentCount ?>명</span>
                                    </div>
                                    <button type="button" class="edit-card-btn" onclick="openSingleEditModal(<?= $cId ?>, '<?= e($c['class_name']) ?>')" title="학급명 수정/삭제">수정</button>
                                </div>

                                <div class="class-card-body">
                                    <!-- 2단: 학생 접속 전용 내 공부방 버튼 (QR / 링크) -->
                                    <button type="button" class="btn-class-portal" onclick="openClassShareSheet(<?= $cId ?>, '<?= htmlspecialchars(addslashes($c['class_name']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($classPortalUrl, ENT_QUOTES, 'UTF-8') ?>')">
                                        내 공부방 (접속 QR / 링크)
                                    </button>

                                    <!-- 3단: 핵심 데이터 관리 (학생 명단 / 구글 시트) -->
                                    <div class="class-card-actions">
                                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="openStudentRosterModal(<?= $cId ?>, '<?= e($c['class_name']) ?>')">
                                            학생 명단
                                        </button>
                                        <?php if (!empty($c['sheet_id'])): ?>
                                            <a href="https://docs.google.com/spreadsheets/d/<?= e($c['sheet_id']) ?>/edit" target="_blank" class="btn btn-sm btn-outline" style="text-decoration:none;">
                                                구글 시트
                                            </a>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm btn-secondary" disabled title="구글 드라이브 미연동">시트 미연동</button>
                                        <?php endif; ?>
                                    </div>

                                    <!-- 4단: 학급 입력기 ID 콤팩트 행 -->
                                    <div class="kiosk-footer-row">
                                        <div class="kiosk-footer-left">
                                            <span class="kiosk-footer-label">입력기:</span>
                                            <?php if (empty($classKiosks)): ?>
                                                <span class="kiosk-empty-text">미등록</span>
                                            <?php else: ?>
                                                <?php foreach ($classKiosks as $k): ?>
                                                    <span class="kiosk-badge"><?= e($k['kiosk_id']) ?></span>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="kiosk-footer-right">
                                            <?php if (empty($classKiosks)): ?>
                                                <button type="button" class="btn-kiosk-manage" onclick="openKioskEditModal(<?= $cId ?>, '<?= e($c['class_name']) ?>', '<?= e($teacherUsername) ?>')">ID 등록</button>
                                            <?php else: ?>
                                                <button type="button" class="btn-kiosk-manage" onclick="openKioskEditModal(<?= $cId ?>, '<?= e($c['class_name']) ?>', '<?= e($teacherUsername) ?>')">ID 관리</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>

                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($currentTab === 'settings'): ?>
        <!-- [설정 탭] 구글 드라이브, 계정, 관리자 메뉴 -->
        <section class="dashboard-card settings-card">
            <div class="section-header">
                <h2 class="section-title">설정</h2>
            </div>
            <div class="settings-stack">
                <?php if (!isDemoUser()): ?>
                <div class="settings-row-box">
                    <div>
                        <div style="font-weight:800; font-size:1rem; color:var(--gray-900); margin-bottom:6px;">구글 드라이브 &amp; 작업 폴더</div>
                        <?php if ($isGoogleConnected): ?>
                            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; font-size:0.86rem; color:var(--text-muted);">
                                <span class="settings-status-pill">연동됨</span>
                                <a href="<?= e($driveUrl) ?>" target="_blank" class="settings-folder-chip" title="구글 드라이브에서 열기"><?= e($fullPath) ?> ↗</a>
                            </div>
                        <?php else: ?>
                            <div style="font-size:0.88rem; color:var(--warning); font-weight:700;">구글 계정이 연동되지 않았습니다.</div>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <?php if ($isGoogleConnected): ?>
                            <button type="button" class="btn btn-sm btn-primary" onclick="openFolderModal()">작업 폴더 변경</button>
                            <div class="settings-more-wrap" id="settingsDriveMoreWrap">
                                <button type="button" class="settings-more-btn" onclick="toggleSettingsMore(event)" title="더보기">⋯</button>
                                <div class="settings-more-menu" id="settingsDriveMoreMenu">
                                    <form method="POST" action="/api/google/disconnect.php" style="margin:0;" onsubmit="return confirm('구글 드라이브 연결을 해제하시겠습니까?');">
                                        <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                                        <button type="submit" class="settings-more-del">연동 해제</button>
                                    </form>
                                </div>
                            </div>
                        <?php else: ?>
                            <a href="<?= $googleAuthUrl ?>" class="btn btn-sm btn-primary">구글 계정 연동하기</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="settings-row-box">
                    <div>
                        <div style="font-weight:800; font-size:1rem; color:var(--gray-900); margin-bottom:4px;">계정</div>
                        <div style="font-size:0.88rem; color:var(--text-muted);">
                            <?= e($user['name'] ?? '선생님') ?> (<?= e($user['email'] ?? $teacherUsername) ?>)
                        </div>
                    </div>
                    <form method="POST" action="/api/auth/logout.php" style="display:inline; margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                        <button type="submit" class="btn btn-sm btn-secondary"><?= isDemoUser() ? '체험 종료' : '로그아웃' ?></button>
                    </form>
                </div>

                <?php if (($_SESSION['user_role'] ?? '') === 'internal'): ?>
                <div class="settings-row-box">
                    <div>
                        <div style="font-weight:800; font-size:1rem; color:var(--gray-900); margin-bottom:4px;">
                            관리자 메뉴 <span style="font-size:0.74rem; padding:2px 7px; border-radius:999px; background:var(--primary-light); color:var(--primary-strong); margin-left:6px;">internal 전용</span>
                        </div>
                        <div style="font-size:0.88rem; color:var(--text-muted);">베타 테스터 신청 목록 확인 및 승인 관리</div>
                    </div>
                    <a href="/views/auth/beta_admin.php" class="btn btn-sm btn-outline-primary">베타 신청 관리</a>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($currentTab === 'dashboard'): ?>
        <!-- [대시보드 탭] 1. 새 평가 시작 (안 2: 헤더 통합 · 슬림 카드 + 초기 빈 상태 분기) -->
        <section class="dashboard-card assign-slim-card">
            <?php
            $hasTemplates = !empty($templates);
            $hasClasses = !empty($classes);
            $totalTplCount = count($templates);
            $visibleTemplates = array_slice($templates, 0, 3);
            if ($preselectTplId > 0 && $totalTplCount > 3) {
                $preFoundInVisible = false;
                foreach ($visibleTemplates as $vt) {
                    if ((int)$vt['id'] === $preselectTplId) { $preFoundInVisible = true; break; }
                }
                if (!$preFoundInVisible) {
                    foreach ($templates as $ft) {
                        if ((int)$ft['id'] === $preselectTplId) {
                            $visibleTemplates = array_merge([$ft], array_slice($visibleTemplates, 0, 2));
                            break;
                        }
                    }
                }
            }
            ?>
            <?php if (!$hasTemplates && !$hasClasses): ?>
                <div class="section-header assign-head-inline" style="justify-content:space-between;">
                    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                        <h2 class="section-title">새 평가 시작</h2>
                        <span class="assign-flow-pill">처음 오셨나요? 2단계만 준비하면 바로 채점을 시작할 수 있어요</span>
                    </div>
                </div>
                <div class="onboard-grid">
                    <div class="onboard-step">
                        <div class="onboard-step-left">
                            <span class="onboard-step-num">1</span>
                            <div>
                                <div class="onboard-step-title">학급 만들기</div>
                                <div class="onboard-step-desc">시험을 볼 반과 학생 명단을 등록하세요.</div>
                            </div>
                        </div>
                        <a href="?tab=classes" class="btn-onboard-ghost">학급 관리로 →</a>
                    </div>
                    <div class="onboard-step">
                        <div class="onboard-step-left">
                            <span class="onboard-step-num">2</span>
                            <div>
                                <div class="onboard-step-title">첫 평가지 템플릿 등록</div>
                                <div class="onboard-step-desc">시험지 PDF나 이미지를 올리면 AI가 문항을 잡아줍니다.</div>
                            </div>
                        </div>
                        <a href="/views/templates/upload.php" class="btn-onboard-primary">+ 새 템플릿 등록</a>
                    </div>
                </div>
            <?php else: ?>
                <form action="/api/templates/assign.php" method="POST" id="assignStartForm" onsubmit="return handleAssignSubmit(event)">
                    <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                    <input type="hidden" name="template_id" id="assignTemplateSelect" value="<?= $preselectTplId > 0 ? $preselectTplId : '' ?>">
                    <div id="hiddenClassCheckboxes" style="display:none;">
                        <?php foreach ($classes as $c): ?>
                            <input type="checkbox" name="class_ids[]" value="<?= (int)$c['id'] ?>" class="class-checkbox" id="chk-class-<?= (int)$c['id'] ?>">
                        <?php endforeach; ?>
                    </div>

                    <div class="section-header assign-head-inline" style="justify-content:space-between;">
                        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                            <h2 class="section-title">새 평가 시작</h2>
                            <span class="assign-flow-pill">① 템플릿 → ② 반 → 시작</span>
                            <?php if ($totalTplCount > 3): ?>
                                <a href="/views/templates/list.php" class="assign-all-tpl-link">전체 <?= $totalTplCount ?>개 보기 →</a>
                            <?php endif; ?>
                        </div>
                        <div class="assign-head-actions">
                            <span class="assign-inline-summary" id="assignSummaryText">
                                <?= !$hasClasses ? '학급을 먼저 등록하세요.' : (!$hasTemplates ? '템플릿을 먼저 등록하세요.' : '템플릿과 반을 선택하세요.') ?>
                            </span>
                            <button type="submit" class="btn-assign-start" id="btnAssignStart" disabled>평가 시작</button>
                        </div>
                    </div>

                    <div class="assign-tpl-grid" id="assignTplGrid">
                        <?php if (!$hasTemplates): ?>
                            <div class="assign-tpl-guided">
                                <div>
                                    <div class="assign-tpl-guided-title">등록된 평가지 템플릿이 없습니다</div>
                                    <div class="assign-tpl-guided-desc">시험지 PDF나 이미지를 올리면 AI가 문항과 답란을 자동으로 잡아줍니다.</div>
                                </div>
                                <a href="/views/templates/upload.php" class="btn-onboard-primary">+ 새 템플릿 추가</a>
                            </div>
                        <?php else: ?>
                            <?php foreach ($visibleTemplates as $t):
                                $tId = (int)$t['id'];
                                $sum = $templateSummaries[$tId] ?? ['count' => 0, 'score' => 0];
                                $isPre = ($preselectTplId > 0 && $preselectTplId === $tId);
                                $thumbPath = trim((string)($t['image_path'] ?? ''));
                                if ($thumbPath === '' && !empty($t['pages_data'])) {
                                    $pData = json_decode($t['pages_data'], true);
                                    if (is_array($pData) && !empty($pData[0]['image_path'])) {
                                        $thumbPath = (string)$pData[0]['image_path'];
                                    }
                                }
                            ?>
                                <div class="assign-tpl-card <?= $isPre ? 'selected' : '' ?>" role="button" tabindex="0" data-tpl-id="<?= $tId ?>" data-tpl-title="<?= e($t['title']) ?>" onclick="selectAssignTemplate(<?= $tId ?>, this)">
                                    <span class="assign-tpl-check">✓ 선택됨</span>
                                    <div class="assign-tpl-acts">
                                        <a href="/views/templates/editor.php?id=<?= $tId ?>&from=dashboard" target="_blank" class="assign-tpl-act-btn" title="ROI/정답 수정" onclick="event.stopPropagation()">✎</a>
                                        <a href="/views/templates/list.php" class="assign-tpl-act-btn" title="보관함에서 관리" onclick="event.stopPropagation()">▤</a>
                                    </div>
                                    <div class="assign-tpl-thumb <?= $thumbPath !== '' ? 'has-img' : '' ?>" aria-hidden="true">
                                        <?php if ($thumbPath !== ''): ?>
                                            <img src="<?= e($thumbPath) ?>" alt="<?= e($t['title']) ?>" loading="lazy">
                                        <?php else: ?>
                                            <div class="thumb-top-bar"><span></span><i></i></div>
                                            <div class="thumb-cols">
                                                <div><span></span><span></span><span></span></div>
                                                <div><span></span><span></span><span></span></div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="assign-tpl-body">
                                        <div class="assign-tpl-foot">
                                            <div class="assign-tpl-title"><?= e($t['title']) ?></div>
                                            <div class="assign-tpl-meta"><?= $sum['count'] ?>문항 · <?= $sum['score'] ?>점</div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <a href="/views/templates/upload.php" class="assign-tpl-add">+ 새 템플릿 추가</a>
                        <?php endif; ?>
                    </div>

                    <div class="grade-pills-row" id="gradePillsRow" style="margin-top:12px;">
                        <?php if (!$hasClasses): ?>
                            <div class="missing-cls-banner">
                                <span>아직 등록된 학급이 없어요. 평가할 반을 먼저 만들어 주세요.</span>
                                <a href="?tab=classes" class="missing-cls-link">학급 만들기 →</a>
                            </div>
                        <?php else: ?>
                            <?php foreach ($classesByGrade as $gLabel => $gClasses): ?>
                                <div class="grade-pill" data-grade="<?= e($gLabel) ?>">
                                    <button type="button" class="grade-label-btn" onclick="toggleGradePillOpen(this)"><?= e($gLabel) ?></button>
                                    <div class="grade-inner">
                                        <button type="button" class="grade-all-link" onclick="toggleGradeAllClasses(this)">모두</button>
                                        <span class="grade-vdiv"></span>
                                        <?php foreach ($gClasses as $c):
                                            $cId = (int)$c['id'];
                                            $cnt = (int)($c['student_count'] ?? 0);
                                        ?>
                                            <button type="button" class="cls-pill" data-class-id="<?= $cId ?>" data-class-name="<?= e($c['class_name']) ?>" data-count="<?= $cnt ?>" onclick="toggleAssignClassPill(this)">
                                                <?= e($c['short_label']) ?><span class="cls-hover-cnt"><?= $cnt ?>명</span>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
        </section>

        <!-- [대시보드 탭] 2. 진행 중 평가 관리 (안 2: 헤더 통합 · D-1 카드 유지) -->
        <section id="tabSectionAssignments" class="dashboard-card assign-slim-card" style="display:block;">
            <!-- 상단 통합 헤더 (제목 + 진행 중/보관함 · 반 필터 · 반별 묶어보기) -->
            <div class="assign-unified-head">
                <div class="assign-unified-left">
                    <h2 class="section-title" style="margin:0;">진행 중 평가 관리</h2>
                    <div class="assign-ctrl-left">
                        <button type="button" class="assign-tab-pill active" data-assign-tab="active" onclick="setAssignTab('active', this)">
                            진행 중 (<span id="activeTabCount"><?= $activeAssignCount ?></span>)
                        </button>
                        <button type="button" class="assign-tab-pill" data-assign-tab="archived" onclick="setAssignTab('archived', this)">
                            보관함 (<span id="archivedTabCount"><?= $archivedAssignCount ?></span>)
                        </button>
                        <span class="assign-vsep"></span>
                        <div class="assign-class-chips" id="assignClassChips">
                            <button type="button" class="assign-filter-chip active" data-class-id="all" onclick="setAssignClassFilter('all', this)">전체</button>
                            <?php foreach ($classes as $c): ?>
                                <button type="button" class="assign-filter-chip" data-class-id="<?= (int)$c['id'] ?>" onclick="setAssignClassFilter('<?= (int)$c['id'] ?>', this)">
                                    <?= e($c['class_name']) ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <button type="button" class="assign-group-switch" id="assignGroupSwitch" onclick="toggleAssignGroupByClass()" aria-pressed="false">
                    <span>반별로 묶어보기</span>
                    <span class="sw-track"><span class="sw-knob"></span></span>
                </button>
            </div>

            <!-- 데스크톱 전용 D-1 카드 리스트 -->
            <div class="desktop-assign-list" id="desktopAssignList">
                <?php if (empty($assignments)): ?>
                    <div class="assign-empty-box">현재 진행 중이거나 배정된 평가가 없습니다.</div>
                <?php else: ?>
                    <?php foreach ($assignments as $a):
                        $aId = (int)$a['id'];
                        $classId = (int)$a['class_id'];
                        $singleInputUrl = "{$baseUrl}/views/input/single.php?assign_id={$aId}";
                        $isClosed = ($a['status'] === 'completed');
                        $tabKey = $isClosed ? 'archived' : 'active';
                        $sheetTabUrl = !empty($a['sheet_id']) && !empty($a['sheet_gid'])
                            ? "https://docs.google.com/spreadsheets/d/" . rawurlencode($a['sheet_id']) . "/edit#gid=" . rawurlencode($a['sheet_gid'])
                            : "/api/google/open_sheet.php?assign_id={$aId}";
                        $totalStudents = (int)($a['total_students'] ?? 0);
                        $submittedCount = (int)($a['submitted_count'] ?? 0);
                        $pendingCount = (int)($a['pending_review_count'] ?? 0);
                        $percent = $totalStudents > 0 ? min(100, round(($submittedCount / $totalStudents) * 100)) : ($submittedCount > 0 ? 100 : 0);
                        $isZero = ($submittedCount === 0);
                        $avgScoreText = ($isZero || $a['avg_score'] === null) ? '평균 —' : '평균 ' . number_format((float)$a['avg_score'], 1) . '점';
                        $createdShort = !empty($a['created_at']) ? date('m/d', strtotime($a['created_at'])) : '';
                        $isPub = !empty($a['show_answer']);
                        $escapedTitle = htmlspecialchars(addslashes($a['template_title']), ENT_QUOTES, 'UTF-8');
                        $escapedClass = htmlspecialchars(addslashes($a['class_name']), ENT_QUOTES, 'UTF-8');
                        $escapedShare = htmlspecialchars($singleInputUrl, ENT_QUOTES, 'UTF-8');
                    ?>
                        <article id="assign-row-<?= $aId ?>"
                                 class="d1-card <?= $isClosed ? 'is-archived' : '' ?>"
                                 data-assign-id="<?= $aId ?>"
                                 data-tab="<?= $tabKey ?>"
                                 data-class-id="<?= $classId ?>"
                                 data-class-name="<?= e($a['class_name']) ?>"
                                 data-submitted="<?= $submittedCount ?>"
                                 data-pending="<?= $pendingCount ?>">
                            <div class="d1-gutter">
                                <span class="d1-cls"><?= e($a['class_name']) ?></span>
                                <small class="d1-date"><?= e($createdShort) ?></small>
                            </div>
                            <div class="d1-body">
                                <div class="d1-top">
                                    <div class="d1-title-wrap">
                                        <strong class="d1-title"><?= e($a['template_title']) ?></strong>
                                        <span class="ans-pub-badge" id="pub-tag-<?= $aId ?>" style="display:<?= $isPub ? 'inline-flex' : 'none' ?>;">모범답안 공개 중</span>
                                    </div>
                                    <div class="d1-top-right">
                                        <span class="d1-avg-badge <?= $isZero ? 'is-muted' : '' ?>"><?= e($avgScoreText) ?></span>
                                        <div class="d1-more-wrap">
                                            <button type="button" class="d1-more-btn" onclick="toggleAssignMoreMenu(event, 'd1-menu-<?= $aId ?>')" aria-label="평가 메뉴">⋮</button>
                                            <div class="d1-more-menu" id="d1-menu-<?= $aId ?>" onclick="event.stopPropagation()">
                                                <label class="d1-menu-item d1-menu-check">
                                                    <span>모범답안 공개</span>
                                                    <input type="checkbox" id="chkShowAnswer_<?= $aId ?>" onchange="toggleDashboardAnswer(<?= $aId ?>, this)" <?= $isPub ? 'checked' : '' ?>>
                                                </label>
                                                <?php if ($isClosed): ?>
                                                    <button type="button" class="d1-menu-item" onclick="closeAllAssignMenus(); restoreData(<?= $aId ?>)">진행 중으로 복원</button>
                                                <?php else: ?>
                                                    <button type="button" class="d1-menu-item" onclick="closeAllAssignMenus(); closeAssignment(<?= $aId ?>)">보관하기</button>
                                                <?php endif; ?>
                                                <button type="button" class="d1-menu-item is-danger" onclick="closeAllAssignMenus(); deleteAssignment(<?= $aId ?>, '<?= $escapedTitle ?>')">평가 삭제</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="d1-pipe">
                                    <div class="d1-status-blk">
                                        <div class="d1-st-top">
                                            <b>
                                                <span id="submitted-count-<?= $aId ?>"><?= $submittedCount ?></span> / <?= $totalStudents ?>명<?= $isZero ? '' : " ({$percent}%)" ?>
                                            </b>
                                            <?php if ($isClosed): ?>
                                                <span class="d1-st-done">보관됨</span>
                                            <?php elseif ($isZero): ?>
                                                <span class="d1-st-muted">제출 전</span>
                                            <?php elseif ($pendingCount > 0): ?>
                                                <span class="d1-st-wait">검수 대기 <span id="pending-count-<?= $aId ?>"><?= $pendingCount ?></span></span>
                                            <?php else: ?>
                                                <span class="d1-st-done">검수 완료</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="d1-p-track">
                                            <div class="d1-p-fill <?= ($isClosed || ($percent >= 100 && $pendingCount === 0)) ? 'is-complete' : '' ?>" id="progress-fill-<?= $aId ?>" style="width: <?= $percent ?>%;"></div>
                                        </div>
                                    </div>

                                    <div class="d1-stage-grp">
                                        <div class="d1-stage-box">
                                            <span class="d1-st-lbl">수집</span>
                                            <div class="d1-capsule <?= $isClosed ? 'is-disabled' : '' ?>">
                                                <?php if ($isClosed): ?>
                                                    <span class="d1-seg is-dis">PDF</span><span class="d1-sep"></span>
                                                    <span class="d1-seg is-dis">촬영</span><span class="d1-sep"></span>
                                                    <span class="d1-seg is-dis">QR</span>
                                                <?php else: ?>
                                                    <a href="/views/input/pdf.php?assign_id=<?= $aId ?>" class="d1-seg" onclick="return handleDemoRestrictedLink(event, 'PDF 일괄 등록')">PDF</a>
                                                    <span class="d1-sep"></span>
                                                    <a href="/views/input/bulk.php?assign_id=<?= $aId ?>" class="d1-seg" onclick="return handleBulkCaptureClick(event, <?= $aId ?>)">촬영</a>
                                                    <span class="d1-sep"></span>
                                                    <button type="button" class="d1-seg" onclick="openShareSheet(<?= $aId ?>, '<?= $escapedTitle ?>', '<?= $escapedClass ?>', '<?= $escapedShare ?>')">QR</button>
                                                <?php endif; ?>
                                            </div>
                                        </div>

                                        <span class="d1-arrow">›</span>

                                        <div class="d1-stage-box">
                                            <span class="d1-st-lbl">확인</span>
                                            <?php if ($isClosed): ?>
                                                <span class="d1-pill is-dis">채점 검수</span>
                                                <a href="<?= e($sheetTabUrl) ?>" target="_blank" rel="noopener noreferrer" class="d1-pill is-soft">채점 결과 ↗</a>
                                            <?php elseif ($isZero): ?>
                                                <span class="d1-pill is-dis">채점 검수</span>
                                                <span class="d1-pill is-dis">채점 결과</span>
                                            <?php else: ?>
                                                <a href="/views/grading/review.php?assign_id=<?= $aId ?>" class="d1-pill <?= $pendingCount > 0 ? 'is-primary' : 'is-soft' ?>">
                                                    채점 검수<?php if ($pendingCount > 0): ?> <span class="d1-cnt"><?= $pendingCount ?></span><?php endif; ?>
                                                </a>
                                                <button type="button" class="d1-pill" onclick="openResultAnalysisModal(<?= $aId ?>, '<?= $escapedTitle ?>', '<?= $escapedClass ?>')">채점 결과</button>
                                            <?php endif; ?>
                                        </div>

                                        <span class="d1-arrow">›</span>

                                        <div class="d1-stage-box">
                                            <span class="d1-st-lbl">인쇄</span>
                                            <?php if ($isZero): ?>
                                                <span class="d1-pill is-dis">정오표</span>
                                                <span class="d1-pill is-dis">채점지 인쇄</span>
                                            <?php else: ?>
                                                <a href="/views/grading/print_slips.php?assign_id=<?= $aId ?>" target="_blank" class="d1-pill">정오표</a>
                                                <?php if ($isClosed): ?>
                                                    <span class="d1-pill is-dis" title="보관함에서는 복원 후 인쇄할 수 있습니다">채점지 인쇄</span>
                                                <?php else: ?>
                                                    <a href="/views/grading/review.php?assign_id=<?= $aId ?>&open_reverse_print=1" target="_blank" rel="noopener noreferrer" class="d1-pill">채점지 인쇄</a>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                    <div class="assign-empty-box" id="desktopAssignEmptyFiltered" style="display:none;">선택한 조건에 해당하는 평가가 없습니다.</div>
                <?php endif; ?>
            </div>

            <!-- 모바일 전용 스타일 4 (변형 B) 카드 리스트 -->
            <div class="mobile-exam-cards" id="mobileAssignList">
                <?php if (empty($assignments)): ?>
                    <div class="assign-empty-box">현재 진행 중이거나 배정된 평가가 없습니다.</div>
                <?php else: ?>
                    <?php foreach ($assignments as $a):
                        $aId = (int)$a['id'];
                        $classId = (int)$a['class_id'];
                        $singleInputUrl = "{$baseUrl}/views/input/single.php?assign_id={$aId}";
                        $isClosed = ($a['status'] === 'completed');
                        $tabKey = $isClosed ? 'archived' : 'active';
                        $sheetTabUrl = !empty($a['sheet_id']) && !empty($a['sheet_gid'])
                            ? "https://docs.google.com/spreadsheets/d/" . rawurlencode($a['sheet_id']) . "/edit#gid=" . rawurlencode($a['sheet_gid'])
                            : "/api/google/open_sheet.php?assign_id={$aId}";
                        $totalStudents = (int)($a['total_students'] ?? 0);
                        $submittedCount = (int)$a['submitted_count'];
                        $pendingCount = (int)$a['pending_review_count'];
                        $progressPct = ($totalStudents > 0) ? min(100, round(($submittedCount / $totalStudents) * 100)) : ($submittedCount > 0 ? 100 : 0);
                        $isZero = ($submittedCount === 0);
                        $avgScoreText = ($isZero || $a['avg_score'] === null) ? '평균 —' : '평균 ' . number_format((float)$a['avg_score'], 1) . '점';
                        $createdShort = !empty($a['created_at']) ? date('m/d', strtotime($a['created_at'])) : '';
                        $isPub = !empty($a['show_answer']);
                        $escapedTitle = htmlspecialchars(addslashes($a['template_title']), ENT_QUOTES, 'UTF-8');
                        $escapedClass = htmlspecialchars(addslashes($a['class_name']), ENT_QUOTES, 'UTF-8');
                        $escapedShare = htmlspecialchars($singleInputUrl, ENT_QUOTES, 'UTF-8');
                    ?>
                        <article class="m4-card <?= $isClosed ? 'is-archived' : '' ?>"
                                 id="mobile-assign-card-<?= $aId ?>"
                                 data-assign-id="<?= $aId ?>"
                                 data-tab="<?= $tabKey ?>"
                                 data-class-id="<?= $classId ?>"
                                 data-class-name="<?= e($a['class_name']) ?>"
                                 data-submitted="<?= $submittedCount ?>"
                                 data-pending="<?= $pendingCount ?>">
                            <!-- 상단: 학급 칩 + 제목 + 조건부 모범답안 태그 + ⋮ 메뉴 -->
                            <div class="m4-head">
                                <div class="m4-title-group">
                                    <span class="m4-cls-chip"><?= e($a['class_name']) ?></span>
                                    <strong class="m4-title"><?= e($a['template_title']) ?></strong>
                                    <span class="ans-pub-badge" id="pub-tag-mobile-<?= $aId ?>" style="display:<?= $isPub ? 'inline-flex' : 'none' ?>;">모범답안 공개 중</span>
                                </div>
                                <div class="d1-more-wrap">
                                    <button type="button" class="d1-more-btn" onclick="toggleAssignMoreMenu(event, 'm4-menu-<?= $aId ?>')" aria-label="평가 메뉴">⋮</button>
                                    <div class="d1-more-menu" id="m4-menu-<?= $aId ?>" onclick="event.stopPropagation()">
                                        <?php if (!$isZero): ?>
                                            <a href="/views/grading/print_slips.php?assign_id=<?= $aId ?>" target="_blank" class="d1-menu-item">정오표 출력</a>
                                            <?php if (!$isClosed): ?>
                                                <a href="/views/grading/review.php?assign_id=<?= $aId ?>&open_reverse_print=1" target="_blank" rel="noopener noreferrer" class="d1-menu-item">채점지 인쇄</a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <label class="d1-menu-item d1-menu-check">
                                            <span>모범답안 공개</span>
                                            <input type="checkbox" id="chkShowAnswerMobile_<?= $aId ?>" onchange="toggleDashboardAnswer(<?= $aId ?>, this)" <?= $isPub ? 'checked' : '' ?>>
                                        </label>
                                        <?php if ($isClosed): ?>
                                            <button type="button" class="d1-menu-item" onclick="closeAllAssignMenus(); restoreData(<?= $aId ?>)">진행 중으로 복원</button>
                                        <?php else: ?>
                                            <button type="button" class="d1-menu-item" onclick="closeAllAssignMenus(); closeAssignment(<?= $aId ?>)">보관하기</button>
                                        <?php endif; ?>
                                        <button type="button" class="d1-menu-item is-danger" onclick="closeAllAssignMenus(); deleteAssignment(<?= $aId ?>, '<?= $escapedTitle ?>')">평가 삭제</button>
                                    </div>
                                </div>
                            </div>

                            <!-- 메타 2줄: 배정일·평균·대기 + 진행 막대 -->
                            <div class="m4-meta">
                                <div class="m4-meta-row">
                                    <span class="m4-meta-sub"><?= e($createdShort) ?> · <?= e($avgScoreText) ?></span>
                                    <?php if ($isClosed): ?>
                                        <span class="d1-st-done">보관됨</span>
                                    <?php elseif ($isZero): ?>
                                        <span class="d1-st-muted">제출 전</span>
                                    <?php elseif ($pendingCount > 0): ?>
                                        <span class="d1-st-wait">검수 대기 <span class="pending-count-<?= $aId ?>"><?= $pendingCount ?></span></span>
                                    <?php else: ?>
                                        <span class="d1-st-done">검수 완료</span>
                                    <?php endif; ?>
                                </div>
                                <div class="m4-prog-row">
                                    <div class="d1-p-track" style="flex:1;"><div class="d1-p-fill <?= ($isClosed || ($progressPct >= 100 && $pendingCount === 0)) ? 'is-complete' : '' ?>" style="width: <?= $progressPct ?>%;"></div></div>
                                    <span class="m4-prog-txt"><b class="submitted-count-<?= $aId ?>"><?= $submittedCount ?></b>/<?= $totalStudents ?>명<?= $isZero ? '' : " ({$progressPct}%)" ?></span>
                                </div>
                            </div>

                            <!-- 하단 2단 액션 스트립 -->
                            <div class="m4-strip">
                                <?php if (!$isClosed): ?>
                                    <div class="m4-strip-row">
                                        <span class="m4-strip-lbl">수집</span>
                                        <div class="d1-capsule m4-capsule-full">
                                            <a href="/views/input/pdf.php?assign_id=<?= $aId ?>" class="d1-seg" onclick="return handleDemoRestrictedLink(event, 'PDF 일괄 등록')">PDF</a>
                                            <span class="d1-sep"></span>
                                            <a href="/views/input/bulk.php?assign_id=<?= $aId ?>" class="d1-seg" onclick="return handleBulkCaptureClick(event, <?= $aId ?>)">촬영</a>
                                            <span class="d1-sep"></span>
                                            <button type="button" class="d1-seg" onclick="openShareSheet(<?= $aId ?>, '<?= $escapedTitle ?>', '<?= $escapedClass ?>', '<?= $escapedShare ?>')">QR</button>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <div class="m4-strip-row">
                                    <span class="m4-strip-lbl">확인</span>
                                    <div class="m4-action-pair">
                                        <?php if ($isClosed): ?>
                                            <a href="<?= e($sheetTabUrl) ?>" target="_blank" rel="noopener noreferrer" class="d1-pill is-soft m4-btn-flex">채점 결과 시트 ↗</a>
                                        <?php elseif ($isZero): ?>
                                            <span class="d1-pill is-dis m4-btn-flex">채점 검수</span>
                                            <span class="d1-pill is-dis m4-btn-flex">채점 결과</span>
                                        <?php else: ?>
                                            <a href="/views/grading/review.php?assign_id=<?= $aId ?>" class="d1-pill <?= $pendingCount > 0 ? 'is-primary' : 'is-soft' ?> m4-btn-flex">
                                                채점 검수<?php if ($pendingCount > 0): ?> <span class="d1-cnt"><?= $pendingCount ?></span><?php endif; ?>
                                            </a>
                                            <button type="button" class="d1-pill m4-btn-flex" onclick="openResultAnalysisModal(<?= $aId ?>, '<?= $escapedTitle ?>', '<?= $escapedClass ?>')">채점 결과</button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                    <div class="assign-empty-box" id="mobileAssignEmptyFiltered" style="display:none;">선택한 조건에 해당하는 평가가 없습니다.</div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
        </main>
    </div>

    <!-- ========================================================================= -->
    <!-- 모달 목록 -->
    <!-- ========================================================================= -->

    <!-- [신규] 스마트 학생 명단 간편 관리 모달 (2단 탭: 명단/PIN 관리 + 텍스트 일괄 등록) -->
    <div id="studentRosterModal" class="modal">
        <div class="modal-content modal-lg">
            <div style="display:flex; justify-content:space-between; align-items:center;">
                <h3 id="rosterModalTitle" style="margin:0;">학생 명단 간편 관리</h3>
                <button type="button" onclick="closeModal('studentRosterModal')" style="background:none; border:none; font-size:1.4rem; cursor:pointer; color:var(--text-muted);">&times;</button>
            </div>

            <!-- 2단 탭 메뉴 -->
            <div class="roster-tabs">
                <button type="button" class="roster-tab-btn active" id="tabBtnList" onclick="switchRosterTab('list')">
                    등록 학생 및 PIN 관리 (<span id="tabStudentCount">0</span>명)
                </button>
                <button type="button" class="roster-tab-btn" id="tabBtnEdit" onclick="switchRosterTab('edit')">
                    텍스트 일괄 등록 / 수정
                </button>
            </div>

            <!-- [탭 1] 등록된 학생 목록 및 개별 PIN 초기화 -->
            <div id="rosterTabList" class="roster-tab-content active">
                <p style="font-size: 0.88rem; color: var(--text-muted); margin-bottom: 12px;">
                    학급에 등록된 학생 목록입니다. 학생이 비밀번호를 잊어버린 경우 우측의 <b>[PIN 초기화]</b>를 눌러 새 비밀번호를 지정해 줄 수 있습니다.
                </p>
                <div style="max-height: 320px; overflow-y: auto; border: 1px solid var(--border); border-radius: 6px;">
                    <table class="student-manage-table">
                        <thead>
                            <tr>
                                <th style="width: 50px;">순번</th>
                                <th>학생 이름</th>
                                <th style="width: 130px;">PIN 상태</th>
                                <th style="width: 110px; text-align: center;">비밀번호 관리</th>
                            </tr>
                        </thead>
                        <tbody id="studentManageTbody">
                            <tr><td colspan="4" style="text-align:center; padding:30px; color:var(--text-muted);">학생 목록을 불러오는 중...</td></tr>
                        </tbody>
                    </table>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-top:16px;">
                    <button type="button" class="btn btn-outline-primary" onclick="switchRosterTab('edit')">
                        텍스트로 명단 수정/추가하기
                    </button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('studentRosterModal')">닫기</button>
                </div>
            </div>

            <!-- [탭 2] 나이스/엑셀 텍스트 일괄 등록/수정 -->
            <div id="rosterTabEdit" class="roster-tab-content">
                <p style="font-size: 0.88rem; color: var(--text-muted); margin-bottom: 12px;">
                    나이스·엑셀 명단을 붙여넣으세요. 동명이인은 번호·기호로 구분해 주세요.
                </p>

                <div class="roster-editor-box">
                    <div class="roster-meta-row">
                        <div>
                            <label for="defaultPinInput" style="font-weight:bold; margin-right:6px;">기본 초기 PIN:</label>
                            <input type="text" id="defaultPinInput" value="0000" maxlength="4" style="width:70px; padding:4px 6px; text-align:center; font-weight:bold; border:1px solid #ccc; border-radius:4px; font-size:1rem;" oninput="parseRosterText()">
                            <span style="font-size:0.8rem; color:var(--text-muted); margin-left:4px;">(원하는 4자리 숫자 지정 가능)</span>
                        </div>
                        <span id="rosterCountBadge" class="student-badge">0명 인식됨</span>
                    </div>

                    <textarea id="rosterTextarea" class="roster-textarea" placeholder="여기에 명단을 붙여넣으세요&#10;&#10;예시 1 (이름만):&#10;김철수&#10;이영희&#10;&#10;예시 2 (이름과 PIN):&#10;김철수&#9;1234&#10;이영희&#9;5678" oninput="parseRosterText()"></textarea>

                    <div id="rosterWarning" class="roster-warning-msg"></div>

                    <div>
                        <strong style="font-size:0.88rem; color:var(--text-muted);">실시간 인식 미리보기:</strong>
                        <div class="roster-preview-container">
                            <table class="roster-preview-table">
                                <thead>
                                    <tr>
                                        <th style="width:50px;">순번</th>
                                        <th>이름</th>
                                        <th style="width:120px;">설정될 PIN</th>
                                    </tr>
                                </thead>
                                <tbody id="rosterPreviewTbody">
                                    <tr><td colspan="3" style="text-align:center; color:var(--text-muted);">입력된 학생이 없습니다.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:16px;">
                    <button type="button" class="btn btn-secondary" onclick="switchRosterTab('list')">이전 목록 보기</button>
                    <button type="button" id="rosterSaveBtn" class="btn btn-primary" onclick="saveStudentRoster()" disabled>학생 명단 일괄 저장</button>
                </div>
            </div>
        </div>
    </div>

    <!-- 학급 추가 모달 -->
    <div id="addClassModal" class="modal">
        <div class="modal-content">
            <h3>새 학급 추가</h3>
            <form id="createClassForm" onsubmit="handleCreateClassSubmit(event)">
                <input type="text" id="classNamesInput" name="class_names" placeholder="학급명 입력 (여러 개는 쉼표로 구분, 예: 3-1, 3-2)" required style="width:100%; padding:10px; margin:14px 0; border:1px solid #ccc; border-radius:4px; box-sizing:border-box;">
                <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:10px;">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('addClassModal')">취소</button>
                    <button type="submit" id="btnSubmitCreateClass" class="btn btn-primary">생성하기</button>
                </div>
            </form>
        </div>
    </div>

    <!-- 학급 정보 수정 모달 -->
    <div id="editClassModal" class="modal">
        <div class="modal-content">
            <h3>학급 정보 수정</h3>
            <form action="/api/classes/update.php" method="POST">
                <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                <input type="hidden" name="class_id" id="editClassId">
                <div style="text-align:left; margin-bottom:15px;">
                    <label style="font-weight:bold; display:block; margin-bottom:5px;">학급명</label>
                    <input type="text" name="class_name" id="editClassName" required oninput="this.value = this.value.replace(/,/g, '');" style="width:100%; padding:10px; border:1px solid #ccc; border-radius:4px; box-sizing:border-box;" placeholder="수정할 학급명 입력">
                    <small style="color:var(--text-muted);">※ 쉼표(,)는 입력할 수 없습니다.</small>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-top:20px;">
                    <button type="button" onclick="deleteClass()" style="color:var(--danger); background:none; border:none; cursor:pointer; text-decoration:underline; font-weight:bold;">이 학급 삭제</button>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="btn btn-secondary" onclick="closeModal('editClassModal')">취소</button>
                        <button type="submit" class="btn btn-success">저장</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- 키오스크 계정 관리 모달 -->
    <div id="kioskEditModal" class="modal">
        <div class="modal-content" style="max-width: 480px;">
            <h3 id="kioskModalTitle">학급 키오스크 관리</h3>

            <!-- 학급 키오스크 비밀번호 관리 박스 -->
            <div id="kioskPasswordBox" style="background: var(--gray-50); border: 1.5px solid var(--border-strong); border-radius: 10px; padding: 14px; margin-bottom: 16px; text-align: left; transition: all 0.3s ease;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <span style="font-weight: 700; font-size: 0.88rem; color: var(--text);">학급 키오스크 접속 비밀번호</span>
                    <span id="kioskPasswordStatusBadge" style="font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 6px; background: var(--border); color: var(--text-muted);">확인 중...</span>
                </div>
                <div id="kioskPasswordDisplayArea" style="display: none; align-items: center; justify-content: space-between; background: #ffffff; padding: 8px 12px; border: 1px solid var(--border); border-radius: 6px; margin-bottom: 8px;">
                    <span style="font-family: monospace; font-size: 1.15rem; letter-spacing: 3px; color: var(--text); font-weight: 800;">●●●●</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="showKioskPasswordChangeForm()" style="padding: 4px 10px; font-size: 0.8rem; font-weight: 600;">비밀번호 변경</button>
                </div>
                <div id="kioskPasswordInputArea" style="display: flex; gap: 8px;">
                    <input type="password" id="kioskClassPasswordInput" class="form-control" placeholder="비밀번호 입력 (4자리 이상)" style="flex: 1; padding: 7px 10px; font-size: 0.85rem; border: 1px solid var(--border-strong); border-radius: 6px;">
                    <button type="button" class="btn btn-sm btn-primary" onclick="saveKioskClassPassword()" style="padding: 7px 12px; font-size: 0.82rem; font-weight: 700; white-space: nowrap;">저장</button>
                    <button type="button" id="kioskPasswordCancelBtn" class="btn btn-sm btn-secondary" onclick="cancelKioskPasswordChange()" style="display: none; padding: 7px 10px; font-size: 0.82rem; white-space: nowrap;">취소</button>
                </div>
                <div id="kioskPasswordNotice" style="display: none; color: var(--danger); font-size: 0.78rem; font-weight: 700; margin-top: 6px;"></div>
            </div>

            <!-- 발급된 키오스크 ID 목록 -->
            <div style="text-align: left; margin-bottom: 8px;">
                <span style="font-weight: 700; font-size: 0.88rem; color: var(--text);">발급된 키오스크 ID</span>
            </div>
            <div id="kioskListContainer" style="max-height: 200px; overflow-y: auto; margin-bottom: 16px; text-align: left;"></div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px;">
                <button type="button" class="btn btn-outline-primary" id="kioskAddBtn" style="font-size: 0.85rem; font-weight: 700;">+ 새 ID 발급</button>
                <button type="button" class="btn btn-secondary" onclick="closeKioskModal()">닫기</button>
            </div>
        </div>
    </div>

    <!-- 구글 드라이브 폴더 선택 모달 -->
    <div class="modal" id="folderModal">
        <div class="modal-content">
            <h3 id="folderModalTitle">작업 폴더 선택 및 자료 이동</h3>
            <p style="font-size: 0.9rem; color: var(--text-muted); word-break: keep-all;">구글 드라이브 내의 폴더를 선택하면, 기존 자료들이 <b>새 폴더로 자동 이동</b>합니다.</p>
            <form action="/api/google/change_folder.php" method="POST">
                <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                <input type="hidden" name="new_folder_name" id="newFolderName" value="">
                <select name="new_folder_id" id="folderSelect" required style="width: 100%; padding: 10px; margin: 15px 0; border: 1px solid #ccc; border-radius: 4px; font-size: 1rem;">
                    <option value="">폴더 목록 대기 중...</option>
                </select>
                <div style="display:flex; justify-content:flex-end; gap:8px; margin-top: 15px;">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('folderModal')">취소</button>
                    <button type="submit" class="btn btn-primary">선택한 폴더로 이동</button>
                </div>
            </form>
        </div>
    </div>

    <!-- 구글 드라이브 & 작업 폴더 설정 모달 -->
    <div class="modal" id="driveSettingsModal">
        <div class="modal-content">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; border-bottom:1px solid var(--gray-100); padding-bottom:10px;">
                <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:var(--gray-900); display:flex; align-items:center; gap:8px;">
                    구글 드라이브 & 폴더 설정
                </h3>
                <button type="button" onclick="closeModal('driveSettingsModal')" style="background:none; border:none; font-size:1.4rem; cursor:pointer; color:var(--text-muted);">&times;</button>
            </div>

            <?php if ($isGoogleConnected): ?>
                <div style="background:var(--gray-50); padding:15px; border-radius:10px; border:1px solid var(--border); font-size:0.9rem; line-height:1.8;">
                    <div style="display:flex; justify-content:space-between; align-items:center;">
                        <span style="color:var(--text-muted); font-weight:600;">연동 상태:</span>
                        <span style="color:var(--success); font-weight:700;">● 정상 연동됨</span>
                    </div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-top:6px;">
                        <span style="color:var(--text-muted); font-weight:600;">현재 작업 폴더:</span>
                        <a href="<?= e($driveUrl) ?>" target="_blank" class="google-path-link" style="font-weight:700; color:var(--primary); text-decoration:underline;">
                            <?= e($fullPath) ?> ↗
                        </a>
                    </div>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-top:16px;">
                    <form method="POST" action="/api/google/disconnect.php" style="display:inline; margin:0;" onsubmit="return confirm('구글 드라이브 연결을 해제하시겠습니까?');">
                        <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger">연동 해제</button>
                    </form>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="btn btn-sm btn-primary" onclick="closeModal('driveSettingsModal'); openFolderModal();">작업 폴더 변경</button>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="closeModal('driveSettingsModal')">닫기</button>
                    </div>
                </div>
            <?php else: ?>
                <div style="background:var(--gray-50); padding:25px; border-radius:10px; text-align:center; border:1px dashed var(--border-strong);">
                    <p style="color:var(--text-muted); margin-bottom:15px; line-height:1.5;">구글 드라이브를 연동하면 채점 결과가 학급별 시트에 저장됩니다.</p>
                    <a href="<?= $googleAuthUrl ?>" class="btn btn-primary">구글 계정 연동하기</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- QR 표시 모달 -->
    <div class="modal" id="qrModal">
        <div class="modal-content">
            <h3 id="qrModalTitle">접속 QR 코드</h3>
            <p style="font-size: 0.9rem; color: var(--text-muted);">교실 TV에 띄우거나 출력하여 활용하세요.</p>
            <div id="qrcode-container"></div>
            <div style="display:flex; justify-content:center; margin-top:15px;">
                <button type="button" class="btn btn-secondary" onclick="closeModal('qrModal')">닫기</button>
            </div>
        </div>
    </div>

    <!-- [신규] 학생 접속 및 개별 제출 전용 공유 모달 (화면 중앙 정렬) -->
    <div class="modal" id="studentShareModal" style="align-items: center;" onclick="if(event.target === this) closeModal('studentShareModal')">
        <div class="modal-content share-modal-content">
            <div class="share-sheet-header">
                <div>
                    <h3 id="shareModalExamTitle" style="margin:0; font-size:1.15rem; font-weight:800; color:var(--gray-900);">학생 개별 제출 안내</h3>
                </div>
                <button type="button" onclick="closeModal('studentShareModal')" style="background:none; border:none; font-size:1.5rem; cursor:pointer; color:var(--text-muted); line-height:1;">&times;</button>
            </div>

            <!-- QR 코드 렌더링 영역 -->
            <div class="share-qr-box">
                <div id="shareSheetQrcodeContainer" style="display:flex; justify-content:center; align-items:center; min-height:170px;"></div>
                <p style="margin:10px 0 0 0; font-size:0.82rem; font-weight:700; color:var(--text-muted);">스마트폰/태블릿 카메라로 QR을 스캔하세요</p>
            </div>

            <!-- 액션 버튼 그리드 -->
            <div class="share-actions-grid">
                <button type="button" class="btn btn-secondary" onclick="copyCurrentShareLink()" style="font-weight:700; padding:12px; font-size:0.9rem;">
                    링크 주소 복사
                </button>
                <button type="button" class="btn btn-primary" onclick="openTvQrFromShare()" style="font-weight:700; padding:12px; font-size:0.9rem;">
                    TV/새 창으로 띄우기
                </button>
            </div>
        </div>
    </div>

    <!-- [신규] PC에서 교사 일괄 촬영 클릭 시 모바일/태블릿 QR 이어하기 안내 모달 -->
    <div class="modal" id="bulkPcGuideModal" style="align-items: center;" onclick="if(event.target === this) closeModal('bulkPcGuideModal')">
        <div class="modal-content share-modal-content">
            <div class="share-sheet-header">
                <div>
                    <h3 style="margin:0; font-size:1.15rem; font-weight:800; color:var(--gray-900);">교사 모바일 기기로 촬영하세요</h3>
                    <p style="margin:4px 0 0 0; font-size:0.83rem; color:var(--text-muted);">현재 PC에서 접속 중입니다. 스마트폰·태블릿으로 스캔하면 교사 일괄 촬영 화면으로 바로 연결됩니다.</p>
                </div>
                <button type="button" onclick="closeModal('bulkPcGuideModal')" style="background:none; border:none; font-size:1.5rem; cursor:pointer; color:var(--text-muted); line-height:1;">&times;</button>
            </div>

            <div class="share-qr-box">
                <div id="bulkPcQrContainer" style="display:flex; justify-content:center; align-items:center; min-height:170px;"></div>
                <p style="margin:10px 0 0 0; font-size:0.82rem; font-weight:700; color:var(--text-muted);">교사용 스마트폰/태블릿 카메라로 QR을 스캔하세요</p>
            </div>

            <div style="display:flex; flex-direction:column; gap:8px; margin-top:12px;">
                <a id="bulkPcContinueBtn" href="#" class="btn btn-primary" style="text-align:center; text-decoration:none; font-weight:700; padding:12px; font-size:0.9rem;">
                    이 PC 카메라(웹캠/실물화상기)로 계속하기
                </a>
                <a id="bulkPcPdfBtn" href="#" class="btn btn-secondary" style="text-align:center; text-decoration:none; font-weight:700; padding:11px; font-size:0.88rem;">
                    스캔 PDF 일괄 등록으로 이동
                </a>
            </div>
        </div>
    </div>

    <!-- 앱 내 성취도 분석 모달 (진행 중 평가 채점 결과) -->
    <div id="resultAnalysisModal" class="modal">
        <div class="modal-content modal-lg" style="max-width: 780px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
                <div>
                    <h3 id="analysisModalTitle" style="margin:0; font-size:1.05rem;">채점 결과 & 성취도 분석</h3>
                    <small id="analysisModalSub" style="color:var(--text-muted); font-weight:600;"></small>
                </div>
                <button type="button" onclick="closeModal('resultAnalysisModal')" style="background:none; border:none; font-size:1.4rem; cursor:pointer; color:var(--text-muted);">&times;</button>
            </div>
            <div id="analysisSummaryCards" class="analysis-summary-grid"></div>
            <div id="analysisBody" style="max-height:55vh; overflow-y:auto;"></div>
        </div>
    </div>

    <script>
        const IS_DEMO_MODE = <?= isDemoUser() ? 'true' : 'false' ?>;

        function isMobileOrTabletDevice() {
            const ua = navigator.userAgent || '';
            if (/Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(ua)) {
                return true;
            }
            if (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1) {
                return true;
            }
            return false;
        }

        function handleBulkCaptureClick(event, assignId) {
            if (typeof blockDemoAction === 'function' && blockDemoAction('교사 일괄 촬영')) {
                event.preventDefault();
                return false;
            }
            if (isMobileOrTabletDevice()) {
                return true;
            }
            event.preventDefault();

            const bulkUrl = window.location.origin + '/views/input/bulk.php?assign_id=' + encodeURIComponent(assignId);
            const pdfUrl  = '/views/input/pdf.php?assign_id=' + encodeURIComponent(assignId);

            const qrEl = document.getElementById('bulkPcQrContainer');
            if (qrEl) {
                qrEl.innerHTML = '';
                if (typeof QRCode !== 'undefined') {
                    new QRCode(qrEl, {
                        text: bulkUrl,
                        width: 170,
                        height: 170,
                        colorDark: '#26231e' /* --gray-900 */,
                        colorLight: '#ffffff',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                }
            }

            const continueBtn = document.getElementById('bulkPcContinueBtn');
            const pdfBtn      = document.getElementById('bulkPcPdfBtn');
            if (continueBtn) continueBtn.href = '/views/input/bulk.php?assign_id=' + encodeURIComponent(assignId);
            if (pdfBtn)      pdfBtn.href = pdfUrl;

            if (typeof openModal === 'function') {
                openModal('bulkPcGuideModal');
            } else {
                const modal = document.getElementById('bulkPcGuideModal');
                if (modal) modal.style.display = 'flex';
            }
            return false;
        }

        /* =========================================================
           새 평가 시작 (카드 선택형 + B안 클릭 펼침) & 학급 관리 QR 히어로
           ========================================================= */
        function toggleSettingsMore(e) {
            if (e) e.stopPropagation();
            document.getElementById('settingsDriveMoreMenu')?.classList.toggle('open');
        }
        document.addEventListener('click', (e) => {
            const wrap = document.getElementById('settingsDriveMoreWrap');
            if (wrap && !wrap.contains(e.target)) {
                document.getElementById('settingsDriveMoreMenu')?.classList.remove('open');
            }
        });

        function selectAssignTemplate(tplId, cardEl) {
            const input = document.getElementById('assignTemplateSelect');
            if (!input) return;
            const wasSelected = cardEl.classList.contains('selected');
            document.querySelectorAll('.assign-tpl-card').forEach(c => c.classList.remove('selected'));
            if (wasSelected) {
                input.value = '';
            } else {
                cardEl.classList.add('selected');
                input.value = String(tplId);
            }
            updateAssignSummary();
        }

        function syncGradePillState(gp, forceOpen) {
            if (!gp) return;
            const pills = Array.from(gp.querySelectorAll('.cls-pill'));
            const selectedCount = pills.filter(p => p.classList.contains('on')).length;
            const allOn = pills.length > 0 && selectedCount === pills.length;
            const allBtn = gp.querySelector('.grade-all-link');
            if (allBtn) allBtn.classList.toggle('on', allOn);
            const shouldOpen = forceOpen !== undefined ? Boolean(forceOpen || selectedCount > 0) : (selectedCount > 0);
            gp.classList.toggle('open', shouldOpen);
        }

        function toggleGradePillOpen(btn) {
            const gp = btn.closest('.grade-pill');
            if (!gp) return;
            const isOpen = gp.classList.contains('open');
            syncGradePillState(gp, !isOpen);
        }

        function toggleGradeAllClasses(btn) {
            const gp = btn.closest('.grade-pill');
            if (!gp) return;
            const pills = Array.from(gp.querySelectorAll('.cls-pill'));
            const allOn = pills.length > 0 && pills.every(p => p.classList.contains('on'));
            pills.forEach(p => {
                p.classList.toggle('on', !allOn);
                const chk = document.getElementById('chk-class-' + p.dataset.classId);
                if (chk) chk.checked = !allOn;
            });
            syncGradePillState(gp, true);
            updateAssignSummary();
        }

        function toggleAssignClassPill(btn) {
            const gp = btn.closest('.grade-pill');
            const isOn = btn.classList.toggle('on');
            const chk = document.getElementById('chk-class-' + btn.dataset.classId);
            if (chk) chk.checked = isOn;
            syncGradePillState(gp, true);
            updateAssignSummary();
        }

        function updateAssignSummary() {
            const sumEl = document.getElementById('assignSummaryText');
            const startBtn = document.getElementById('btnAssignStart');
            const tplInput = document.getElementById('assignTemplateSelect');
            if (!sumEl || !startBtn || !tplInput) return;

            const activeCard = document.querySelector('.assign-tpl-card.selected');
            const selectedPills = Array.from(document.querySelectorAll('.cls-pill.on'));
            const ready = Boolean(activeCard && tplInput.value && selectedPills.length > 0);
            startBtn.disabled = !ready;

            if (!activeCard && selectedPills.length === 0) {
                sumEl.textContent = '템플릿과 반을 선택하세요.';
            } else if (!activeCard) {
                sumEl.textContent = '템플릿 카드를 선택하세요.';
            } else if (selectedPills.length === 0) {
                sumEl.innerHTML = '<b>' + activeCard.dataset.tplTitle + '</b> · 반을 선택하세요.';
            } else {
                const names = selectedPills.map(p => p.dataset.className).join(', ');
                sumEl.innerHTML = '<b>' + names + '</b> 학급에 <b>' + activeCard.dataset.tplTitle + '</b> 평가 배정';
            }
        }

        function updateClassesHeroQr() {
            const sel = document.getElementById('classesHeroQrSelect');
            const box = document.getElementById('classesHeroQrBox');
            if (!sel || !box || typeof QRCode === 'undefined') return;
            box.innerHTML = '';
            new QRCode(box, {
                text: sel.value,
                width: 98,
                height: 98,
                colorDark: '#0f172a',
                colorLight: '#ffffff',
                correctLevel: QRCode.CorrectLevel.M
            });
        }

        function copyClassesHeroUrl() {
            const sel = document.getElementById('classesHeroQrSelect');
            if (!sel || !sel.value) return;
            navigator.clipboard?.writeText(sel.value).then(() => {
                if (typeof showToast === 'function') showToast('학생 접속 링크가 복사되었습니다.');
            });
        }

        function openClassesHeroQrModal() {
            const sel = document.getElementById('classesHeroQrSelect');
            if (!sel) return;
            const opt = sel.options[sel.selectedIndex];
            if (opt && typeof openClassShareSheet === 'function') {
                openClassShareSheet(Number(opt.dataset.classId), opt.dataset.className, sel.value);
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            updateAssignSummary();
            updateClassesHeroQr();
        });
    </script>
    <script src="/public/assets/js/dashboard.js?v=<?= file_exists(APP_ROOT . '/public/assets/js/dashboard.js') ? filemtime(APP_ROOT . '/public/assets/js/dashboard.js') : time() ?>"></script>
</body>
</html>

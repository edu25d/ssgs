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
foreach ($assignments as $a) {
    if ($a['status'] === 'completed') {
        $archivedAssignCount++;
    } else {
        $activeAssignCount++;
    }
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

    <div class="dashboard-container">
        <?php if (isDemoUser()): ?>
        <div style="background:var(--primary-light); border:1px solid var(--primary-border); color:var(--primary-strong); padding:12px 16px; border-radius:12px; margin-bottom:14px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; font-size:0.9rem;">
            <div>
                <strong>체험용 데모 모드 (일부 제한)</strong> — 샘플 학급과 채점 검수 화면, 템플릿 등록을 체험하실 수 있습니다. (삭제·학급 변경·AI 채점 실행은 제한됩니다)
            </div>
            <form method="POST" action="/api/auth/logout.php" style="display:inline; margin:0;">
                <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                <button type="submit" style="background:var(--primary-hover); color:#fff; padding:6px 12px; border-radius:8px; border:none; cursor:pointer; font-weight:700; font-size:0.84rem; font-family:inherit;">데모 종료</button>
            </form>
        </div>
        <?php endif; ?>

        <!-- 상단 헤더 바 (슬림 & 미니멀) -->
        <header class="header-bar">
            <h1 class="header-title">
                <?= e($user['name'] ?? '선생님') ?> 선생님의 대시보드
            </h1>
            <div class="header-actions">
                <?php if (($_SESSION['user_role'] ?? '') === 'internal'): ?>
                    <a href="/views/auth/beta_admin.php" class="header-drive-btn" title="베타 테스터 신청 관리">
                        베타 관리
                    </a>
                    <span class="header-sep">·</span>
                <?php endif; ?>
                <?php if (!isDemoUser()): ?>
                    <?php if ($isGoogleConnected): ?>
                        <button type="button" class="header-drive-btn" onclick="openModal('driveSettingsModal')" title="구글 드라이브 작업 폴더 설정">
                            드라이브 설정
                        </button>
                    <?php else: ?>
                        <a href="<?= $googleAuthUrl ?>" class="header-drive-btn not-connected" title="구글 계정 연동하기">
                            드라이브 연동
                        </a>
                    <?php endif; ?>
                    <span class="header-sep">·</span>
                <?php endif; ?>
                <form method="POST" action="/api/auth/logout.php" style="display:inline; margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                    <button type="submit" class="header-logout-btn" style="background:none; border:none; cursor:pointer; font-family:inherit;"><?= isDemoUser() ? '체험 종료' : '로그아웃' ?></button>
                </form>
            </div>
        </header>

        <!-- [신규] 모바일 세그먼트 탭 컨트롤러 (2단 집중 탭) -->
        <div class="mobile-segment-tabs">
            <button type="button" class="segment-tab-btn active" onclick="switchMobileTab('assignments', this)">평가 & 시험지 촬영</button>
            <button type="button" class="segment-tab-btn" onclick="switchMobileTab('classes', this)">학급 & 학생 관리</button>
        </div>

        <!-- 1. 평가 학급 관리 카드 그리드 (상단 배치) -->
        <section id="tabSectionClasses" class="dashboard-card tab-section">
            <div class="section-header">
                <h2 class="section-title">평가 학급 관리</h2>
                <button type="button" class="btn btn-sm btn-primary" onclick="openAddModal()">+ 새 학급 추가</button>
            </div>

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

        <!-- 2. 평가 배정 및 진행 현황 (하단 배치) -->
        <section id="tabSectionAssignments" class="dashboard-card tab-section active">
            <div class="section-header">
                <h2 class="section-title">평가 진행 현황 & 배정 관리</h2>
                <div style="display:flex; gap:8px;" class="desktop-only">
                    <a href="/views/templates/list.php" class="btn btn-sm btn-outline-primary" style="text-decoration:none;">템플릿 보관함</a>
                    <a href="/views/templates/upload.php" class="btn btn-sm btn-primary" style="text-decoration:none;">+ 새 템플릿 등록</a>
                </div>
            </div>

            <!-- 새 평가 배정 폼 (콤팩트 인라인 바: 약 550px) -->
            <form action="/api/templates/assign.php" method="POST" class="assign-form-compact-bar" onsubmit="return handleAssignSubmit(event)">
                <input type="hidden" name="csrf_token" value="<?= e(getCsrfToken()) ?>">
                <div class="assign-inline-row">
                    <span class="assign-inline-label">새 평가 배정:</span>
                    
                    <div class="assign-inline-select-box">
                        <select name="template_id" id="assignTemplateSelect" required class="assign-select" onchange="onTemplateSelectChange(this.value)">
                            <option value="">평가지 템플릿 선택</option>
                            <?php foreach ($templates as $t): ?>
                                <option value="<?= (int)$t['id'] ?>"><?= e($t['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="assign-inline-multi-box multi-select-container">
                        <button type="button" class="multi-select-btn" onclick="toggleClassDropdown()">
                            <span id="selectLabel">대상 학급 선택</span>
                            <small>▼</small>
                        </button>
                        <div class="multi-select-dropdown" id="classDropdown">
                            <label class="dropdown-item">
                                <input type="checkbox" id="selectAllClasses" onchange="toggleAllClasses(this)">
                                <b>전체 선택</b>
                            </label>
                            <hr style="border:0; border-top:1px solid var(--border); margin:4px 0;">
                            <?php foreach ($classes as $c): ?>
                                <label class="dropdown-item">
                                    <input type="checkbox" name="class_ids[]" value="<?= (int)$c['id'] ?>" class="class-checkbox" onchange="updateSelectLabel()">
                                    <?= e($c['class_name']) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <button type="submit" class="btn-assign-inline">평가 시작</button>
                </div>

                <!-- 평가지 선택 시 나타나는 ROI/정답 점검 링크 -->
                <div id="selectedTemplateEditWrapper" style="display:none; text-align:left; margin-top:4px; padding-left:90px;">
                    <a id="btnEditSelectedTemplate" href="#" target="_blank" style="font-size:0.8rem; color:var(--primary); text-decoration:none; font-weight:700;" title="선택한 평가지의 ROI 및 정답을 점검/수정합니다">
                        선택된 평가지 ROI/정답 수정 ▶
                    </a>
                </div>
            </form>

            <!-- 상단 필터/탭 컨트롤 바 (진행 중 / 보관함 · 반 필터 · 반별 묶어보기) -->
            <div class="assign-ctrl-bar">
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
                                                <span class="d1-st-muted">대기 <span id="pending-count-<?= $aId ?>">0</span></span>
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
                <?php endif; ?>
                <div class="assign-empty-box" id="desktopAssignEmptyFiltered" style="display:none;">선택한 조건에 해당하는 평가가 없습니다.</div>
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
                                        <span class="d1-st-muted">대기 <span class="pending-count-<?= $aId ?>">0</span></span>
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
                <?php endif; ?>
                <div class="assign-empty-box" id="mobileAssignEmptyFiltered" style="display:none;">선택한 조건에 해당하는 평가가 없습니다.</div>
            </div>
        </section>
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
    </script>
    <script src="/public/assets/js/dashboard.js?v=<?= file_exists(APP_ROOT . '/public/assets/js/dashboard.js') ? filemtime(APP_ROOT . '/public/assets/js/dashboard.js') : time() ?>"></script>
</body>
</html>

<?php
/**
 * views/templates/list.php
 * 등록된 평가지 템플릿 보관함 및 ROI 관리 뷰
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/utils.php';

$userId = requireTeacherAuth();

$stmt = $pdo->prepare("SELECT * FROM templates WHERE user_id = :u ORDER BY id DESC");
$stmt->execute(['u' => $userId]);
$templates = $stmt->fetchAll(PDO::FETCH_ASSOC);

$tplItems = [];
foreach ($templates as $t) {
    $tId = (int)$t['id'];
    $rois = json_decode($t['roi_data'] ?? '[]', true) ?: [];
    $totalItems = count($rois);
    $totalScore = 0;
    foreach ($rois as $r) {
        $totalScore += (float)($r['score'] ?? 0);
    }
    $thumbPath = trim((string)($t['image_path'] ?? ''));
    if ($thumbPath === '' && !empty($t['pages_data'])) {
        $pData = json_decode($t['pages_data'], true);
        if (is_array($pData) && !empty($pData[0]['image_path'])) {
            $thumbPath = (string)$pData[0]['image_path'];
        }
    }
    $tplItems[] = [
        'id' => $tId,
        'title' => (string)$t['title'],
        'date' => substr((string)($t['created_at'] ?? ''), 0, 10),
        'count' => $totalItems,
        'score' => round($totalScore, 1),
        'thumb' => $thumbPath,
    ];
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">
    <title>템플릿 보관함 - 쌤글라스</title>
    <script src="/public/js/csrf.js"></script>
    <link rel="stylesheet" href="/public/assets/css/dashboard.css">
    <style>
        .lib-header-bar {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 16px 20px;
            margin-bottom: 18px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .lib-title-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .lib-title {
            margin: 0;
            font-size: 1.2rem;
            font-weight: 800;
            color: var(--gray-900);
        }
        .lib-count-pill {
            padding: 3px 10px;
            border-radius: 999px;
            background: var(--gray-100);
            border: 1px solid var(--border);
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--text-muted);
        }
        .lib-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }
        .lib-search {
            width: 220px;
            padding: 8px 12px;
            border-radius: 8px;
            border: 1px solid var(--border-strong);
            background: #f8fafd;
            font-size: 0.86rem;
            color: var(--text);
        }
        .lib-search:focus {
            outline: none;
            border-color: var(--primary);
            background: #ffffff;
        }
        .lib-sort {
            padding: 8px 10px;
            border-radius: 8px;
            border: 1px solid var(--border-strong);
            background: #ffffff;
            font-size: 0.84rem;
            font-weight: 600;
            color: var(--text);
        }
        .lib-view-seg {
            display: inline-flex;
            background: #f1f5f9;
            padding: 3px;
            border-radius: 8px;
            gap: 2px;
        }
        .lib-view-btn {
            border: none;
            background: transparent;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--text-muted);
            cursor: pointer;
        }
        .lib-view-btn.active {
            background: #ffffff;
            color: var(--primary-strong);
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.08);
        }

        /* 1안: 카드 자체 리프트 (대시보드와 동일 입체감) */
        .template-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(330px, 100%), 1fr));
            gap: 18px;
        }
        .tpl-tray-card {
            background: #ffffff;
            border: 1.5px solid #c5d4e8;
            border-radius: 12px;
            padding: 0;
            overflow: hidden;
            box-shadow: 0 3px 10px rgba(15, 23, 42, 0.07);
            display: flex;
            flex-direction: column;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .tpl-tray-card:hover {
            border-color: var(--primary);
            box-shadow: 0 4px 14px rgba(28, 96, 242, 0.12);
        }
        .tpl-paper-thumb {
            height: 276px;
            border-bottom: 1px solid var(--border);
            background: #ffffff;
            overflow: hidden;
        }
        .tpl-card-body {
            padding: 12px 14px 14px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }
        .tpl-paper-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            object-position: top center;
            display: block;
            image-rendering: -webkit-optimize-contrast;
        }
        .tpl-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 3px;
        }
        .tpl-title-group {
            display: flex;
            align-items: baseline;
            gap: 8px;
            min-width: 0;
            flex: 1;
        }
        .tpl-card-title {
            font-size: 0.98rem;
            font-weight: 800;
            color: var(--gray-900);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .tpl-card-date {
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--text-muted);
            white-space: nowrap;
            flex-shrink: 0;
        }
        .tpl-card-meta {
            font-size: 0.83rem;
            font-weight: 600;
            color: var(--text-muted);
            margin-bottom: 11px;
        }
        .tpl-card-meta.is-warn {
            color: var(--danger);
            font-weight: 700;
        }
        .tpl-btn-row {
            display: flex;
            gap: 8px;
            margin-top: auto;
        }
        .tpl-btn-row .btn {
            flex: 1;
            text-align: center;
            white-space: nowrap;
        }

        /* 우측 ⋯ 더보기 메뉴 */
        .more-wrap {
            position: relative;
            flex-shrink: 0;
        }
        .btn-more {
            width: 30px;
            height: 30px;
            border-radius: 7px;
            border: 1px solid var(--border-strong);
            background: rgba(255, 255, 255, 0.95);
            color: var(--text-muted);
            font-weight: 800;
            font-size: 16px;
            line-height: 1;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .btn-more:hover {
            border-color: var(--primary);
            color: var(--primary-strong);
            background: var(--primary-light);
        }
        .more-menu {
            display: none;
            position: absolute;
            top: calc(100% + 4px);
            right: 0;
            min-width: 112px;
            background: #ffffff;
            border: 1px solid var(--border-strong);
            border-radius: 8px;
            box-shadow: 0 8px 20px rgba(15, 23, 42, 0.14);
            padding: 4px;
            z-index: 40;
        }
        .more-menu.open {
            display: block;
        }
        .more-del {
            width: 100%;
            text-align: left;
            padding: 7px 10px;
            border: none;
            border-radius: 6px;
            background: transparent;
            color: var(--danger);
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
        }
        .more-del:hover {
            background: #fef2f2;
        }

        /* 목록형 (미리보기 제외 · 넉넉한 열 간격) */
        .list-table-wrap {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: visible;
        }
        .list-row {
            display: grid;
            grid-template-columns: minmax(220px, 1.5fr) 150px 130px 260px 36px;
            align-items: center;
            gap: 20px;
            padding: 12px 20px;
            border-bottom: 1px solid var(--border);
        }
        .list-row:last-child {
            border-bottom: none;
        }
        .list-row.head {
            background: #f8fafd;
            font-size: 0.8rem;
            font-weight: 800;
            color: var(--text-muted);
            padding: 10px 20px;
            border-radius: 12px 12px 0 0;
        }

        @media (max-width: 820px) {
            .list-row {
                grid-template-columns: 1fr auto;
                gap: 10px;
            }
            .list-row.head { display: none; }
            .lib-search { width: 100%; }
        }
    </style>
</head>
<body>
    <div class="ssg-app-shell">
        <?php
            $activeNav = 'templates';
            include APP_ROOT . '/includes/components/sidebar.php';
        ?>
        <main class="ssg-main">
            <div class="dashboard-container">
                <header class="lib-header-bar">
                    <div class="lib-title-wrap">
                        <h1 class="lib-title">템플릿 보관함</h1>
                        <span class="lib-count-pill" id="libCountPill"><?= count($tplItems) ?>개</span>
                    </div>
                    <div class="lib-controls">
                        <input type="search" class="lib-search" id="libSearchInput" placeholder="템플릿 제목 검색..." oninput="renderTemplates()">
                        <select class="lib-sort" id="libSortSelect" onchange="renderTemplates()">
                            <option value="latest">최신순</option>
                            <option value="title">제목순</option>
                        </select>
                        <div class="lib-view-seg">
                            <button type="button" class="lib-view-btn active" id="btnLibViewCard" onclick="setLibViewMode('card')">⊞ 카드형</button>
                            <button type="button" class="lib-view-btn" id="btnLibViewList" onclick="setLibViewMode('list')">☰ 목록형</button>
                        </div>
                        <a href="/views/templates/upload.php" class="btn btn-primary">+ 새 템플릿 등록</a>
                    </div>
                </header>

                <?php if (empty($tplItems)): ?>
                    <div style="background: var(--surface); border: 1px dashed var(--gray-300); border-radius: var(--radius-md); padding: 60px 20px; text-align: center; color: var(--text-muted);">
                        <p style="font-size: 1.1rem; margin-bottom: 16px;">등록된 평가지 템플릿이 없습니다.</p>
                        <a href="/views/templates/upload.php" class="btn btn-primary">+ 지금 새 템플릿 등록하기</a>
                    </div>
                <?php else: ?>
                    <div id="templatesContainer"></div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <div id="toast"></div>

    <script>
        const IS_DEMO_MODE = <?= isDemoUser() ? 'true' : 'false' ?>;
        const RAW_TEMPLATES = <?= json_encode($tplItems, JSON_UNESCAPED_UNICODE) ?>;
        let libViewMode = 'card';

        function escapeHtml(str) {
            return String(str || '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
        }

        function showToast(message) {
            const toast = document.getElementById('toast');
            if (!toast) return;
            toast.textContent = message;
            toast.className = "show";
            setTimeout(() => { toast.className = toast.className.replace("show", ""); }, 2500);
        }

        function setLibViewMode(mode) {
            libViewMode = mode;
            document.getElementById('btnLibViewCard')?.classList.toggle('active', mode === 'card');
            document.getElementById('btnLibViewList')?.classList.toggle('active', mode === 'list');
            renderTemplates();
        }

        function toggleMoreMenu(e, id) {
            e.stopPropagation();
            document.querySelectorAll('.more-menu').forEach(m => {
                if (m.id !== 'more-menu-' + id) m.classList.remove('open');
            });
            document.getElementById('more-menu-' + id)?.classList.toggle('open');
        }
        document.addEventListener('click', () => {
            document.querySelectorAll('.more-menu').forEach(m => m.classList.remove('open'));
        });

        function renderMoreMenu(t) {
            return `
                <div class="more-wrap">
                    <button type="button" class="btn-more" onclick="toggleMoreMenu(event, ${t.id})" title="더보기">⋯</button>
                    <div class="more-menu" id="more-menu-${t.id}">
                        <button type="button" class="more-del" onclick="deleteTemplate(${t.id}, '${escapeHtml(t.title).replace(/'/g, "\\'")}')">🗑️ 삭제</button>
                    </div>
                </div>
            `;
        }

        function renderTemplates() {
            const container = document.getElementById('templatesContainer');
            if (!container) return;

            const q = (document.getElementById('libSearchInput')?.value || '').trim().toLowerCase();
            const sort = document.getElementById('libSortSelect')?.value || 'latest';
            let list = RAW_TEMPLATES.filter(t => !q || t.title.toLowerCase().includes(q));
            if (sort === 'title') {
                list.sort((a, b) => a.title.localeCompare(b.title, 'ko'));
            } else {
                list.sort((a, b) => b.id - a.id);
            }

            const countPill = document.getElementById('libCountPill');
            if (countPill) countPill.textContent = `${list.length}개`;

            if (list.length === 0) {
                container.innerHTML = `<div style="background: var(--surface); border: 1px dashed var(--border-strong); border-radius: 12px; padding: 48px 20px; text-align: center; color: var(--text-muted);">검색 조건에 맞는 템플릿이 없습니다.</div>`;
                return;
            }

            if (libViewMode === 'list') {
                container.innerHTML = `
                    <div class="list-table-wrap">
                        <div class="list-row head">
                            <span>평가지 제목</span><span>문항 · 배점</span><span>등록일</span><span>작업</span><span></span>
                        </div>
                        ${list.map(t => {
                            const metaHtml = t.count === 0
                                ? `<span class="tpl-card-meta is-warn" style="margin:0;">ROI 미설정</span>`
                                : `<span class="tpl-card-meta" style="margin:0;">${t.count}문항 · ${t.score}점</span>`;
                            return `
                                <div class="list-row" id="template-card-${t.id}">
                                    <div class="tpl-card-title" title="${escapeHtml(t.title)}">${escapeHtml(t.title)}</div>
                                    <div>${metaHtml}</div>
                                    <div class="tpl-card-date">${escapeHtml(t.date)}</div>
                                    <div class="tpl-btn-row" style="margin:0;">
                                        <a href="/views/templates/editor.php?id=${t.id}&from=templates" class="btn btn-primary">ROI/정답 편집</a>
                                        <a href="/views/dashboard/main.php?tab=dashboard&assign_tpl=${t.id}" class="btn btn-outline-primary">이 시험지로 배정</a>
                                    </div>
                                    ${renderMoreMenu(t)}
                                </div>
                            `;
                        }).join('')}
                    </div>
                `;
                return;
            }

            container.innerHTML = `<div class="template-grid">${list.map(t => {
                const thumbSrc = t.thumb ? escapeHtml(t.thumb) : '/public/assets/images/no_preview.png';
                const metaHtml = t.count === 0
                    ? `<div class="tpl-card-meta is-warn">⚠️ ROI 미설정 (영역 지정 필요)</div>`
                    : `<div class="tpl-card-meta">${t.count}문항 · ${t.score}점</div>`;
                return `
                    <div class="tpl-tray-card" id="template-card-${t.id}">
                        <div class="tpl-paper-thumb">
                            <img src="${thumbSrc}" alt="${escapeHtml(t.title)}" loading="lazy" onerror="this.src='/public/assets/images/no_preview.png';">
                        </div>
                        <div class="tpl-card-body">
                            <div class="tpl-card-head">
                                <div class="tpl-title-group">
                                    <span class="tpl-card-title" title="${escapeHtml(t.title)}">${escapeHtml(t.title)}</span>
                                    <span class="tpl-card-date">${escapeHtml(t.date)}</span>
                                </div>
                                ${renderMoreMenu(t)}
                            </div>
                            ${metaHtml}
                            <div class="tpl-btn-row">
                                <a href="/views/templates/editor.php?id=${t.id}&from=templates" class="btn btn-primary">ROI/정답 편집</a>
                                <a href="/views/dashboard/main.php?tab=dashboard&assign_tpl=${t.id}" class="btn btn-outline-primary">이 시험지로 배정</a>
                            </div>
                        </div>
                    </div>
                `;
            }).join('')}</div>`;
        }

        function deleteTemplate(id, title) {
            if (IS_DEMO_MODE) {
                alert('데모 버전에서는 [템플릿 삭제] 기능이 작동하지 않습니다.');
                return;
            }
            if (!confirm(`[${title}] 템플릿을 정말로 삭제하시겠습니까?\n이미 평가에 배정된 템플릿은 삭제할 수 없습니다.`)) {
                return;
            }

            fetch('/api/templates/delete.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ template_id: id })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('템플릿이 삭제되었습니다.');
                    const card = document.getElementById(`template-card-${id}`);
                    if (card) {
                        card.style.opacity = '0.3';
                        setTimeout(() => location.reload(), 600);
                    } else {
                        location.reload();
                    }
                } else {
                    alert('삭제 실패: ' + (data.error || data.message || '오류 발생'));
                }
            })
            .catch(() => alert('서버 통신 오류가 발생했습니다.'));
        }

        renderTemplates();
    </script>
</body>
</html>

<?php
/**
 * views/auth/beta_admin.php
 * 내부(internal) 관리자 전용 베타 테스터 신청 목록 및 승인 관리 화면
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/utils.php';

$userId = requireTeacherAuth();
if (($_SESSION['user_role'] ?? '') !== 'internal') {
    http_response_code(403);
    echo "<script>alert('내부 관리자 권한이 필요합니다.'); window.location.href='/views/dashboard/main.php';</script>";
    exit;
}

$stmt = $pdo->query("SELECT * FROM beta_applications ORDER BY FIELD(status, 'pending', 'approved', 'rejected'), id DESC");
$applications = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

$pendingCount  = 0;
$approvedCount = 0;
foreach ($applications as $a) {
    if ($a['status'] === 'pending') $pendingCount++;
    if ($a['status'] === 'approved') $approvedCount++;
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">
    <title>베타 신청 관리 - 쌤글라스</title>
    <script src="/public/js/csrf.js"></script>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Pretendard", "Segoe UI", Roboto, sans-serif;
            background: #f8fafc;
            color: #1e293b;
            margin: 0;
            padding: 24px 16px;
        }
        .container {
            max-width: 980px;
            margin: 0 auto;
        }
        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
        }
        h1 {
            margin: 0;
            font-size: 1.45rem;
            font-weight: 800;
        }
        .btn-back {
            background: #fff;
            border: 1px solid #cbd5e1;
            color: #334155;
            padding: 8px 14px;
            border-radius: 10px;
            text-decoration: none;
            font-size: 0.88rem;
            font-weight: 700;
        }
        .stats-row {
            display: flex;
            gap: 12px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }
        .stat-chip {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 10px 16px;
            font-size: 0.9rem;
            font-weight: 700;
        }
        .card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 4px 14px rgba(0,0,0,0.03);
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
        }
        th, td {
            padding: 13px 14px;
            border-bottom: 1px solid #f1f5f9;
            text-align: left;
            vertical-align: top;
        }
        th {
            background: #f8fafc;
            color: #475569;
            font-size: 0.82rem;
            font-weight: 700;
        }
        .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
        }
        .badge-pending { background: #fef3c7; color: #92400e; }
        .badge-approved { background: #dcfce7; color: #166534; }
        .badge-rejected { background: #fee2e2; color: #991b1b; }
        .btn-approve {
            background: #2563eb;
            color: #fff;
            border: none;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
        }
        .btn-reject {
            background: #f1f5f9;
            color: #475569;
            border: 1px solid #cbd5e1;
            padding: 6px 10px;
            border-radius: 8px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            margin-left: 4px;
        }
        .empty-box {
            text-align: center;
            padding: 48px 20px;
            color: #64748b;
        }
        .sub-text {
            font-size: 0.8rem;
            color: #64748b;
            margin-top: 3px;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="top-bar">
            <h1>📋 베타 테스터 신청 관리</h1>
            <a href="/views/dashboard/main.php" class="btn-back">← 대시보드로 돌아가기</a>
        </div>

        <div class="stats-row">
            <div class="stat-chip">전체 <?= count($applications) ?>건</div>
            <div class="stat-chip" style="color:#92400e;">대기 중 <?= $pendingCount ?>건</div>
            <div class="stat-chip" style="color:#166534;">승인 완료 <?= $approvedCount ?>건</div>
        </div>

        <div class="card">
            <?php if (empty($applications)): ?>
                <div class="empty-box">아직 접수된 베타 테스터 신청이 없습니다.</div>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>신청자</th>
                                <th>학교급 / 과목</th>
                                <th>연락처 / 메모</th>
                                <th>신청일</th>
                                <th>상태</th>
                                <th>처리</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($applications as $row): ?>
                            <tr id="row-<?= (int)$row['id'] ?>">
                                <td>
                                    <strong><?= e($row['name']) ?></strong>
                                    <div class="sub-text"><?= e($row['email']) ?></div>
                                </td>
                                <td>
                                    <?= e($row['school_level']) ?>
                                    <div class="sub-text"><?= e($row['subject']) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($row['contact'])): ?>
                                        <div>📞 <?= e($row['contact']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($row['message'])): ?>
                                        <div class="sub-text"><?= nl2br(e($row['message'])) ?></div>
                                    <?php endif; ?>
                                    <?php if (empty($row['contact']) && empty($row['message'])): ?>
                                        <span class="sub-text">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="sub-text"><?= e($row['created_at']) ?></td>
                                <td>
                                    <?php if ($row['status'] === 'approved'): ?>
                                        <span class="badge badge-approved">승인됨</span>
                                    <?php elseif ($row['status'] === 'rejected'): ?>
                                        <span class="badge badge-rejected">반려됨</span>
                                    <?php else: ?>
                                        <span class="badge badge-pending">대기 중</span>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <?php if ($row['status'] !== 'approved'): ?>
                                        <button type="button" class="btn-approve" onclick="reviewApp(<?= (int)$row['id'] ?>, 'approve')">승인</button>
                                    <?php endif; ?>
                                    <?php if ($row['status'] === 'pending'): ?>
                                        <button type="button" class="btn-reject" onclick="reviewApp(<?= (int)$row['id'] ?>, 'reject')">반려</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        async function reviewApp(id, action) {
            const msg = action === 'approve'
                ? '이 신청자를 승인하시겠습니까? 승인 즉시 해당 구글 이메일로 로그인이 허용됩니다.'
                : '이 신청을 반려 처리하시겠습니까?';
            if (!confirm(msg)) return;

            try {
                const res = await fetch('/api/auth/beta_review.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ application_id: id, action: action })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error || '처리에 실패했습니다.');
                }
                alert(data.message || '처리되었습니다.');
                location.reload();
            } catch (err) {
                alert(err.message);
            }
        }
    </script>
</body>
</html>

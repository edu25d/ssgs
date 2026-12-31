<?php
/**
 * views/auth/beta_apply.php
 * 비공개 베타 테스터 신청 페이지
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/utils.php';

$prefillEmail = trim((string)($_GET['email'] ?? ''));
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">
    <title>베타 테스터 신청 - 쌤글라스</title>
    <script src="/public/js/csrf.js"></script>
    <style>
        :root {
            --primary: #b95a14;
            --primary-hover: #a04e10;
            --gray-50: #faf8f4;
            --gray-100: #f7efe0;
            --gray-200: #f0e2c8;
            --gray-600: #7a6e5a;
            --gray-800: #33302a;
        }
        * { box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Pretendard", "Segoe UI", Roboto, sans-serif;
            background-color: #faf8f4;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            margin: 0;
            padding: 24px 16px;
        }
        .apply-card {
            background: #ffffff;
            padding: 38px 32px 32px;
            border-radius: 20px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.06);
            width: 100%;
            max-width: 500px;
            border: 1px solid var(--gray-200);
        }
        .header-wrap {
            text-align: center;
            margin-bottom: 24px;
        }
        .brand-icon {
            font-size: 2.4rem;
            display: inline-block;
            margin-bottom: 6px;
        }
        h1 {
            margin: 0 0 6px;
            color: var(--gray-800);
            font-size: 1.55rem;
            font-weight: 800;
            letter-spacing: -0.02em;
        }
        .subtitle {
            color: var(--gray-600);
            font-size: 0.92rem;
            line-height: 1.5;
            margin: 0;
        }
        .info-banner {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 12px;
            padding: 13px 15px;
            margin-bottom: 22px;
            font-size: 0.85rem;
            color: #1e40af;
            line-height: 1.5;
        }
        .form-group {
            margin-bottom: 16px;
        }
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }
        @media (max-width: 480px) {
            .form-row { grid-template-columns: 1fr; }
        }
        label {
            display: block;
            font-size: 0.86rem;
            font-weight: 700;
            color: var(--gray-800);
            margin-bottom: 6px;
        }
        .req-mark {
            color: #ef4444;
            margin-left: 2px;
        }
        .opt-mark {
            color: var(--gray-600);
            font-weight: 500;
            font-size: 0.8rem;
            margin-left: 4px;
        }
        input, select, textarea {
            width: 100%;
            padding: 11px 13px;
            border: 1.5px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.94rem;
            font-family: inherit;
            color: var(--gray-800);
            background: #fff;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        input:focus, select:focus, textarea:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }
        textarea {
            resize: vertical;
            min-height: 82px;
        }
        .field-help {
            margin-top: 5px;
            font-size: 0.78rem;
            color: var(--gray-600);
        }
        .btn-submit {
            width: 100%;
            padding: 14px;
            background: var(--primary);
            color: #fff;
            border: none;
            border-radius: 12px;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.2s;
            margin-top: 6px;
        }
        .btn-submit:hover {
            background: var(--primary-hover);
        }
        .btn-submit:disabled {
            background: #94a3b8;
            cursor: not-allowed;
        }
        .error-box {
            display: none;
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 11px 14px;
            border-radius: 10px;
            font-size: 0.87rem;
            margin-bottom: 14px;
        }
        .footer-links {
            margin-top: 18px;
            text-align: center;
            font-size: 0.86rem;
            color: var(--gray-600);
        }
        .footer-links a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }
        .footer-links a:hover {
            text-decoration: underline;
        }
        .success-view {
            display: none;
            text-align: center;
            padding: 12px 4px;
        }
        .success-icon {
            font-size: 3rem;
            margin-bottom: 12px;
        }
        .success-view h2 {
            margin: 0 0 10px;
            color: var(--gray-800);
            font-size: 1.35rem;
            font-weight: 800;
        }
        .success-view p {
            color: var(--gray-600);
            font-size: 0.93rem;
            line-height: 1.6;
            margin: 0 0 22px;
        }
        .btn-demo {
            display: block;
            width: 100%;
            padding: 14px;
            background: var(--primary);
            color: #fff;
            border-radius: 12px;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.98rem;
            margin-bottom: 10px;
        }
        .btn-demo:hover {
            background: var(--primary-hover);
        }
        .btn-back {
            display: block;
            width: 100%;
            padding: 12px;
            background: var(--gray-100);
            color: var(--gray-800);
            border-radius: 12px;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.92rem;
        }
    </style>
</head>
<body>
    <div class="apply-card">
        <div id="applyFormWrap">
            <div class="header-wrap">
                <span class="brand-icon">👓</span>
                <h1>쌤글라스 베타 테스터 신청</h1>
            </div>

            <div id="errorBox" class="error-box"></div>

            <form id="betaApplyForm">
                <div class="form-group">
                    <label for="nameInput">이름 <span class="req-mark">*</span></label>
                    <input type="text" id="nameInput" name="name" placeholder="예: 홍길동" maxlength="80" required>
                </div>

                <div class="form-group">
                    <label for="emailInput">구글 이메일 (승인용) <span class="req-mark">*</span></label>
                    <input type="email" id="emailInput" name="email" value="<?= htmlspecialchars($prefillEmail, ENT_QUOTES, 'UTF-8') ?>" placeholder="예: teacher@sen.go.kr 또는 example@gmail.com" maxlength="150" required>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="schoolLevelInput">학교급 <span class="req-mark">*</span></label>
                        <select id="schoolLevelInput" name="school_level" required>
                            <option value="">선택해 주세요</option>
                            <option value="초등학교">초등학교</option>
                            <option value="중학교">중학교</option>
                            <option value="고등학교">고등학교</option>
                            <option value="기타/교육기관">기타 / 교육기관</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="subjectInput">담당 과목 <span class="req-mark">*</span></label>
                        <input type="text" id="subjectInput" name="subject" placeholder="예: 수학, 영어, 전과목" maxlength="60" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="contactInput">연락처 <span class="opt-mark">(선택)</span></label>
                    <input type="text" id="contactInput" name="contact" placeholder="전화번호 또는 카카오톡 ID (승인 안내용)" maxlength="100">
                </div>

                <div class="form-group">
                    <label for="messageInput">관심 기능 또는 기대하는 점 <span class="opt-mark">(선택)</span></label>
                    <textarea id="messageInput" name="message" placeholder="예: 서술형 AI 채점, PDF 일괄 채점, 학생별 오답 피드백 등을 써보고 싶습니다."></textarea>
                </div>

                <button type="submit" id="submitBtn" class="btn-submit">베타 테스터 신청하기</button>
            </form>

            <div class="footer-links">
                <a href="/views/auth/login.php">← 로그인 화면으로 돌아가기</a>
                &nbsp;·&nbsp;
                <form method="POST" action="/api/auth/demo_login.php" style="display:inline; margin:0;">
                    <button type="submit" style="background:none; border:none; padding:0; color:inherit; font:inherit; cursor:pointer; text-decoration:underline;">👀 먼저 체험 모드(데모) 둘러보기</button>
                </form>
            </div>
        </div>

        <div id="successView" class="success-view">
            <div class="success-icon">🎉</div>
            <h2>신청이 정상 접수되었습니다!</h2>
            <p>
                승인 후 입력하신 구글 이메일(<b id="submittedEmail"></b>)로 로그인하실 수 있습니다.
            </p>
            <form method="POST" action="/api/auth/demo_login.php" style="margin:0;">
                <button type="submit" class="btn-demo" style="width:100%; border:none; cursor:pointer; font-family:inherit;">👀 로그인 없이 체험하기 (데모)</button>
            </form>
            <a href="/views/auth/login.php" class="btn-back">로그인 화면으로 돌아가기</a>
        </div>
    </div>

    <script>
        const form = document.getElementById('betaApplyForm');
        const submitBtn = document.getElementById('submitBtn');
        const errorBox = document.getElementById('errorBox');

        form.addEventListener('submit', async function(e) {
            e.preventDefault();
            errorBox.style.display = 'none';
            submitBtn.disabled = true;
            submitBtn.textContent = '접수 중...';

            const payload = {
                name: document.getElementById('nameInput').value.trim(),
                email: document.getElementById('emailInput').value.trim(),
                school_level: document.getElementById('schoolLevelInput').value,
                subject: document.getElementById('subjectInput').value.trim(),
                contact: document.getElementById('contactInput').value.trim(),
                message: document.getElementById('messageInput').value.trim()
            };

            try {
                const res = await fetch('/api/auth/beta_apply.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();

                if (!res.ok || !data.success) {
                    throw new Error(data.error || '신청 처리 중 오류가 발생했습니다.');
                }

                document.getElementById('submittedEmail').textContent = payload.email;
                document.getElementById('applyFormWrap').style.display = 'none';
                document.getElementById('successView').style.display = 'block';
            } catch (err) {
                errorBox.textContent = err.message;
                errorBox.style.display = 'block';
                submitBtn.disabled = false;
                submitBtn.textContent = '베타 테스터 신청하기';
            }
        });
    </script>
</body>
</html>

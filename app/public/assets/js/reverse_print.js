/**
 * assets/js/reverse_print.js
 * 쌤글라스(SsamGlass) 오버레이 투명 PDF 역인쇄(Reverse Overprinting) 엔진
 * - 손실 프레이밍(Loss-Framing) 기반 3단계 안전 인터로킹
 * - 1인칭 프로브 테스트 시트 및 지시문 도장(Stamped Instruction) 생성
 * - 단 1회 급지(Single-Pass) 양면 180° 사전 회전(Pre-rotation)
 * - 보이지 않는 숨겨진 iframe 다이렉트 인쇄 스풀링
 * - 최후의 안전망: 비상 복구 시스템 (Zero-Loss Synthetic Reprint)
 */

const ReversePrintEngine = (function() {
    'use strict';

    // 내부 상태 변수
    let duplexMode = 'book'; // 'book' (책자형: 0°) | 'flip' (상철형: 180°)
    let currentFlowSource = 'stage1'; // 어디서 진입했는지 ('stage1_skip' | 'stage3')
    let selectedProbeBox = null; // 1 | 2 | 3 | 4
    let reverseStudentOrder = false; // 3, 4번(뒷면 뒤집기) 시 역순 인쇄
    let oddDuplexOrder = 'normal'; // 'normal' | 'swap_skip' (2,1,3,빈면) | 'swap_force' (2,1,미세점,3)
    let oddDuplexSelected = false;
    let cachedStudents = [];
    let isProcessing = false;

    // A4 표준 규격 (72 DPI 기준 포인트: 595.28 x 841.89 pt)
    const A4_PT_W = 595.28;
    const A4_PT_H = 841.89;

    // 캔버스 렌더링용 고해상도 픽셀 (약 150~200 DPI: 1240 x 1754 px)
    const CANVAS_W = 1240;
    const CANVAS_H = 1754;

    /**
     * 학생 목록 및 채점 결과 집계
     */
    function collectStudentData() {
        const studentMap = new Map();

        // 1. rawRowsData 우선 탐색
        if (Array.isArray(window.rawRowsData) && window.rawRowsData.length > 0) {
            window.rawRowsData.forEach(row => {
                const sId = row.student_id || row.db_id;
                if (!sId) return;
                if (!studentMap.has(sId)) {
                    studentMap.set(sId, {
                        db_id: row.db_id,
                        student_id: sId,
                        studentName: row.studentName || ('학생 ' + sId),
                        total_score: 0,
                        items: [],
                        pageOriginalUrls: {}
                    });
                }
                const entry = studentMap.get(sId);
                entry.items.push(row);
                entry.total_score += parseFloat(row.currentScore || 0);
                if (row.image_path && !String(row.image_path).startsWith('drive:')) {
                    const pNum = parseInt(row.page || 1, 10) || 1;
                    if (!entry.pageOriginalUrls[pNum]) {
                        entry.pageOriginalUrls[pNum] = row.image_path;
                    }
                }
            });
        } 
        // 2. initialDbRows 폴백
        else if (Array.isArray(window.initialDbRows) && window.initialDbRows.length > 0) {
            window.initialDbRows.forEach(dbRow => {
                const sId = dbRow.student_id || dbRow.id;
                let parsedItems = [];
                try {
                    const raw = typeof dbRow.raw_results === 'string' ? JSON.parse(dbRow.raw_results) : (dbRow.raw_results || []);
                    parsedItems = Array.isArray(raw) ? raw : (raw.items || []);
                } catch(e) { parsedItems = []; }

                const pageOriginalUrls = Object.assign({}, dbRow.page_original_urls || {});
                parsedItems.forEach(it => {
                    if (it && it.image_path && !String(it.image_path).startsWith('drive:')) {
                        const pNum = parseInt(it.page || 1, 10) || 1;
                        if (!pageOriginalUrls[pNum]) {
                            pageOriginalUrls[pNum] = it.image_path;
                        }
                    }
                });

                const sHash = dbRow.student_hash || '';
                const name = (window.studentNameLookup && window.studentNameLookup[sHash]) || dbRow.student_name || ('학생 ' + sId);
                
                let totScore = parseFloat(dbRow.total_score || 0);
                if (!totScore && parsedItems.length > 0) {
                    parsedItems.forEach(it => {
                        if (it.status === 1 || it.status === 'correct') totScore += parseFloat(it.score || 0);
                        else if (it.status === 2 || it.status === 'partial') totScore += parseFloat(it.score_awarded || it.currentScore || 0);
                    });
                }

                studentMap.set(sId, {
                    db_id: dbRow.id,
                    student_id: sId,
                    studentName: name,
                    total_score: Math.round(totScore * 10) / 10,
                    items: parsedItems,
                    pageOriginalUrls: pageOriginalUrls,
                    original_url: dbRow.original_url || pageOriginalUrls[1] || null
                });
            });
        }

        cachedStudents = Array.from(studentMap.values()).map(s => ({
            ...s,
            total_score: Math.round(s.total_score * 10) / 10
        }));
        return cachedStudents;
    }

    /**
     * 시험지 총 페이지 수 반환
     */
    function getExamPageCount() {
        const pagesCount = Array.isArray(window.templatePages) ? window.templatePages.length : 0;
        const maxRoiPage = (Array.isArray(window.templateRois) && window.templateRois.length > 0)
            ? window.templateRois.reduce((maxP, r) => Math.max(maxP, parseInt(r.page || 1, 10)), 1)
            : 0;
        return Math.max(pagesCount, maxRoiPage, 1);
    }

    /**
     * 3쪽 이상 홀수 쪽 시험지 여부 (양면 + 마지막 빈 페이지 케이스)
     */
    function isOddMultiPageExam() {
        const pageCount = getExamPageCount();
        return pageCount >= 3 && pageCount % 2 === 1;
    }

    /**
     * 2쪽 이상 짝수 쪽 시험지 여부 (2쪽, 4쪽, 6쪽...)
     */
    function isEvenMultiPageExam() {
        const pageCount = getExamPageCount();
        return pageCount >= 2 && pageCount % 2 === 0;
    }

    /**
     * 시험지가 2페이지 이상(양면)인지 확인
     */
    function isDuplexExam() {
        return getExamPageCount() > 1;
    }

    /**
     * 1단계 손실 프레이밍 모달 열기
     */
    function openModal() {
        const students = collectStudentData();
        const studentCount = students.length;

        // 동적 학생수 바인딩
        const countBadge = document.getElementById('rpStudentCountStage1');
        const countText = document.getElementById('rpStudentCountText');
        const countStage3 = document.getElementById('rpStudentCountStage3');

        if (countBadge) countBadge.textContent = studentCount + '장';
        if (countText) countText.textContent = studentCount + '명 전원';
        if (countStage3) countStage3.textContent = studentCount;

        // 홀수 쪽(3쪽 이상) 시험지 경고 안내
        const oddNotice = document.getElementById('rpStage1OddNotice');
        const oddPageSpan = document.getElementById('rpStage1OddPageCount');
        if (oddNotice) {
            if (isOddMultiPageExam()) {
                oddNotice.classList.remove('rp-hidden');
                if (oddPageSpan) oddPageSpan.textContent = String(getExamPageCount());
            } else {
                oddNotice.classList.add('rp-hidden');
            }
        }
        oddDuplexOrder = 'normal';

        // 모달 상태 초기화
        showCard('rpCardStage1');
        const backdrop = document.getElementById('rpModalBackdrop');
        if (backdrop) backdrop.classList.add('rp-active');
    }

    /**
     * 모달 닫기
     */
    function closeModal() {
        if (isProcessing) return;
        const backdrop = document.getElementById('rpModalBackdrop');
        if (backdrop) backdrop.classList.remove('rp-active');
        hideAllCards();
    }

    /**
     * 특정 카드만 노출하고 나머지 숨김
     */
    function showCard(cardId) {
        const cardIds = ['rpCardStage1', 'rpCardStage2', 'rpCardStage3', 'rpCardDuplex', 'rpCardRecovery', 'rpCardLoading'];
        cardIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                if (id === cardId) el.classList.remove('rp-hidden');
                else el.classList.add('rp-hidden');
            }
        });
    }

    function hideAllCards() {
        const cardIds = ['rpCardStage1', 'rpCardStage2', 'rpCardStage3', 'rpCardDuplex', 'rpCardRecovery', 'rpCardLoading'];
        cardIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) el.classList.add('rp-hidden');
        });
    }

    /**
     * Stage 1 -> Stage 2 이동
     */
    function goToStage2() {
        // 체크박스 리셋
        const chk = document.getElementById('rpTrayEmptyCheck');
        const btn = document.getElementById('btnRpStartTestPrint');
        const box = document.getElementById('rpTrayInterlockBox');
        if (chk) chk.checked = false;
        if (btn) btn.disabled = true;
        if (box) box.classList.remove('checked');

        const isOdd = isOddMultiPageExam();
        const descEl = document.getElementById('rpStage2PaperDesc');
        const lblEl = document.getElementById('rpTrayInterlockLabel');
        const btnLblEl = document.getElementById('rpStartTestPrintLabel');

        if (isOdd) {
            if (descEl) {
                descEl.innerHTML = `홀수 쪽(${getExamPageCount()}쪽) 시험지 양면 테스트를 위해 <strong>[일반 이면지 또는 A4 백지 2장]</strong>을 준비해 주세요. (마지막 면은 빈 페이지로 출력됩니다)`;
            }
            if (lblEl) lblEl.textContent = '급지함에 학생 시험지가 없음을 확인했습니다. (백지 2장만 투입)';
            if (btnLblEl) btnLblEl.textContent = '테스트 시트 2장 인쇄 시작';
        } else {
            if (descEl) {
                descEl.innerHTML = '테스트 시트는 <strong>[일반 이면지 또는 A4 백지 1장]</strong>으로만 출력해야 합니다.';
            }
            if (lblEl) lblEl.textContent = '급지함에 학생 시험지가 없음을 확인했습니다. (백지 1장만 투입)';
            if (btnLblEl) btnLblEl.textContent = '테스트 시트 1장 인쇄 시작';
        }

        showCard('rpCardStage2');
    }

    function goToStage1() {
        showCard('rpCardStage1');
    }

    function goToStage3(isSkipMode = false) {
        currentFlowSource = isSkipMode ? 'stage1_skip' : 'stage3';
        selectedProbeBox = null;
        reverseStudentOrder = false;
        oddDuplexOrder = 'normal';
        oddDuplexSelected = false;
        [1, 2, 3, 4].forEach(n => {
            const b = document.getElementById(`rpProbeBtn${n}`);
            if (b) b.classList.remove('selected');
        });
        ['rpOddModeNormal', 'rpOddModeSwapSkip', 'rpOddModeSwapForce', 'rpEvenModeNormal', 'rpEvenModeSwap'].forEach(id => {
            const b = document.getElementById(id);
            if (b) b.classList.remove('selected');
        });
        const chk = document.getElementById('rpReverseOrderCheck');
        if (chk) chk.checked = false;
        const btn = document.getElementById('btnRpProceedFinal');
        if (btn) btn.disabled = true;

        const isOdd = isOddMultiPageExam();
        const isEven = isEvenMultiPageExam();
        const singleBox = document.getElementById('rpProbeSelectSingleBox');
        const evenBox = document.getElementById('rpEvenDuplexOrderBox');
        const oddBox = document.getElementById('rpOddDuplexOrderBox');
        if (singleBox) singleBox.classList.toggle('rp-hidden', isOdd || isEven);
        if (evenBox) evenBox.classList.toggle('rp-hidden', !isEven);
        if (oddBox) oddBox.classList.toggle('rp-hidden', !isOdd);

        const testSteps = document.getElementById('rpStage3TestSteps');
        const titleEl = document.getElementById('rpStage3Title');
        const step1Text = document.getElementById('rpStage3Step1Text');
        const step2Text = document.getElementById('rpStage3Step2Text');
        const step3Num = document.getElementById('rpStage3Step3Num');
        const step3Text = document.getElementById('rpStage3Step3Text');

        if (isSkipMode) {
            if (testSteps) testSteps.classList.add('rp-hidden');
            if (titleEl) titleEl.innerHTML = '<span>🧭</span> 프린터 급지 방향을 선택해주세요';
            if (step3Num) step3Num.textContent = '1';
            if (step3Text) {
                step3Text.innerHTML = isOdd
                    ? '테스트 인쇄를 건너뛰었습니다. 알고 계신 <strong>홀수 쪽 양면 출력 순서</strong>를 아래에서 선택한 뒤, 시험지를 넣고 본 인쇄를 시작하세요.'
                    : (isEven
                        ? '테스트 인쇄를 건너뛰었습니다. 알고 계신 <strong>짝수 쪽 양면 출력 순서</strong>를 아래에서 선택한 뒤, 시험지를 넣고 본 인쇄를 시작하세요.'
                        : '테스트 인쇄를 건너뛰었습니다. <strong>알고 계신 프린터 급지 방향(1~4번)</strong>을 아래에서 선택한 뒤, 시험지를 넣고 본 인쇄를 시작하세요.');
            }
        } else {
            if (testSteps) testSteps.classList.remove('rp-hidden');
            if (titleEl) titleEl.innerHTML = isOdd
                ? '<span>📑</span> 출력된 테스트 시트 2장을 다시 프린터에 넣어주세요'
                : '<span>📑</span> 출력된 테스트 시트를 다시 프린터에 넣어주세요';
            if (step1Text) {
                step1Text.innerHTML = isOdd
                    ? '방금 출력된 테스트 시트 <strong>2장</strong>을 순서대로 겹쳐서 <strong>[그림이 눈에 보이도록]</strong> 트레이에 다시 넣으세요.<br><span style="color:#b45309;font-size:12.5px;">※ 인쇄 창이 열리면 본 인쇄와 동일하게 <b>[양면 인쇄]</b>를 선택해 주세요.</span>'
                    : (isEven
                        ? '방금 출력된 테스트 시트 <strong>1장</strong>을 <strong>[그림이 눈에 보이도록]</strong> 트레이에 다시 넣으세요.<br><span style="color:#b45309;font-size:12.5px;">※ 인쇄 창이 열리면 본 인쇄와 동일하게 <b>[양면 인쇄]</b>를 선택해 주세요.</span>'
                        : '방금 출력된 종이를 그림처럼 손으로 잡고,<br><strong>[그림이 눈에 보이도록]</strong> 트레이에 다시 넣으세요.');
            }
            if (step2Text) {
                step2Text.innerHTML = isOdd
                    ? '아래 [테스트 도장 인쇄] 버튼을 누르면 네모 안에 흰 글씨로 <b>[1], [2], [3]</b> 도장이 양면 인쇄됩니다.'
                    : (isEven
                        ? '아래 [테스트 도장 인쇄] 버튼을 누르면 네모 안에 흰 글씨로 <b>[1], [2]</b> 도장이 양면 인쇄됩니다.'
                        : '아래 [테스트 도장 인쇄] 버튼을 누르면 올바른 급지 방향 지시문에 빨간 박스가 인쇄됩니다.');
            }
            if (step3Num) step3Num.textContent = '3';
            if (step3Text) {
                step3Text.innerHTML = isOdd
                    ? '배출된 2장의 <strong>1번·3번·5번 네모에 찍힌 숫자(1, 2, 3)</strong>를 확인하고 아래에서 결과를 선택하세요.'
                    : (isEven
                        ? '배출된 1장의 <strong>1번(앞면)·3번(뒷면) 네모에 찍힌 숫자(1, 2)</strong>를 확인하고 아래에서 결과를 선택하세요.'
                        : '배출된 종이에서 <strong>빨간 도장 [ ■ ]이 찍힌 지시문 번호</strong>를 아래에서 선택하고,<br>실제 학생 시험지를 그 지시문 방향대로 급지함에 넣으세요.');
            }
        }

        updateOrderPreview();
        showCard('rpCardStage3');
    }

    function goBackFromStage3() {
        if (currentFlowSource === 'stage1_skip') {
            goToStage1();
        } else {
            goToStage2();
        }
    }

    /**
     * Stage 3: 테스트 도장 위치(1~4번) 선택 -> 출력 순서 자동 결정
     */
    function selectProbeBox(boxNum) {
        selectedProbeBox = boxNum;
        [1, 2, 3, 4].forEach(n => {
            const b = document.getElementById(`rpProbeBtn${n}`);
            if (b) b.classList.toggle('selected', n === boxNum);
        });
        // 3번, 4번(앞면이 바닥을 향하도록 뒤집어 투입)은 묶음 순서가 뒤집히므로 역순 출력
        reverseStudentOrder = (boxNum === 3 || boxNum === 4);
        const chk = document.getElementById('rpReverseOrderCheck');
        if (chk) chk.checked = reverseStudentOrder;
        const btn = document.getElementById('btnRpProceedFinal');
        if (btn) btn.disabled = false;
        updateOrderPreview();
    }

    function toggleReverseOrder(checked) {
        reverseStudentOrder = Boolean(checked);
        updateOrderPreview();
    }

    function selectOddDuplexOrder(mode) {
        oddDuplexSelected = true;
        oddDuplexOrder = mode || 'normal';
        const map = {
            normal: 'rpOddModeNormal',
            swap_skip: 'rpOddModeSwapSkip',
            swap_force: 'rpOddModeSwapForce'
        };
        Object.entries(map).forEach(([k, id]) => {
            const b = document.getElementById(id);
            if (b) b.classList.toggle('selected', k === oddDuplexOrder);
        });
        const btn = document.getElementById('btnRpProceedFinal');
        if (btn) btn.disabled = false;
        updateOrderPreview();
    }

    function selectEvenDuplexOrder(mode) {
        oddDuplexSelected = true;
        oddDuplexOrder = mode || 'normal';
        const map = {
            normal: 'rpEvenModeNormal',
            swap_skip: 'rpEvenModeSwap'
        };
        Object.entries(map).forEach(([k, id]) => {
            const b = document.getElementById(id);
            if (b) b.classList.toggle('selected', k === oddDuplexOrder);
        });
        const btn = document.getElementById('btnRpProceedFinal');
        if (btn) btn.disabled = false;
        updateOrderPreview();
    }

    function updateOrderPreview() {
        const previewEl = document.getElementById('rpOrderPreview');
        if (!previewEl) return;

        const isDuplexTest = isOddMultiPageExam() || isEvenMultiPageExam();
        if ((isDuplexTest && !oddDuplexSelected && !reverseStudentOrder) || (!isDuplexTest && !selectedProbeBox && !reverseStudentOrder)) {
            previewEl.className = 'rp-order-preview';
            previewEl.textContent = isOddMultiPageExam()
                ? '1번·3번·5번 위치에 찍힌 숫자(1, 2, 3) 결과를 선택하면 출력 순서가 자동으로 맞춰집니다.'
                : (isEvenMultiPageExam()
                    ? '1번·3번 위치에 찍힌 숫자(1, 2) 결과를 선택하면 출력 순서가 자동으로 맞춰집니다.'
                    : '도장이 찍힌 번호(1~4번)를 선택하면 학생 인쇄 순서가 자동으로 맞춰집니다.');
            return;
        }

        const students = cachedStudents.length > 0 ? cachedStudents : collectStudentData();
        const ordered = reverseStudentOrder ? [...students].reverse() : students;
        const firstStu = ordered[0] ? ordered[0].studentName : '-';
        const lastStu = ordered.length > 0 ? ordered[ordered.length - 1].studentName : '-';

        let oddLine = '';
        if (isOddMultiPageExam()) {
            if (oddDuplexOrder === 'swap_skip') {
                oddLine = '<br>🧩 <b>홀수 쪽 재구성(2, 1, 3):</b> 1·2쪽 쌍을 반전하고 3쪽은 그대로 조립합니다.';
            } else if (oddDuplexOrder === 'swap_force') {
                oddLine = '<br>🧩 <b>홀수 쪽 재구성(2, 1, 미세점, 3):</b> 모든 쌍을 반전하고 빈 면에도 양면 경로를 강제합니다.';
            }
        } else if (isEvenMultiPageExam() && oddDuplexOrder !== 'normal') {
            oddLine = '<br>🧩 <b>짝수 쪽 쌍 반전(2, 1, 4, 3...):</b> 앞·뒷면 쌍을 반전해 조립합니다.';
        }

        if (reverseStudentOrder) {
            previewEl.className = 'rp-order-preview is-reverse';
            previewEl.innerHTML = `🔄 <b>역순 출력 적용</b> (시험지 뒤집기 대응):<br>첫 인쇄 <b>[${firstStu}]</b> → … → 마지막 <b>[${lastStu}]</b>${oddLine}`;
        } else {
            previewEl.className = 'rp-order-preview is-forward';
            previewEl.innerHTML = `➡️ <b>정순 출력 적용</b>:<br>첫 인쇄 <b>[${firstStu}]</b> → … → 마지막 <b>[${lastStu}]</b>${oddLine}`;
        }
    }

    /**
     * Stage 2: 트레이 비우기 체크박스 인터록 이벤트
     */
    function handleTrayCheckChange(checkbox) {
        const btn = document.getElementById('btnRpStartTestPrint');
        const box = document.getElementById('rpTrayInterlockBox');
        if (btn) btn.disabled = !checkbox.checked;
        if (box) {
            if (checkbox.checked) box.classList.add('checked');
            else box.classList.remove('checked');
        }
    }

    /**
     * Stage 1 [건너뛰기] 클릭 시: 테스트 인쇄는 생략하되 급지 방향(1~4번) 선택 단계로 이동
     */
    function proceedSkipToPrint() {
        goToStage3(true);
    }

    /**
     * Stage 3 [본 인쇄 시작] 클릭 시 인터록
     */
    function proceedToFinalPrint() {
        if (isOddMultiPageExam() || isEvenMultiPageExam()) {
            if (!oddDuplexSelected) {
                alert('양면 테스트 결과를 먼저 선택해주세요.');
                return;
            }
        } else if (!selectedProbeBox) {
            alert('프린터 급지 방향(1~4번)을 먼저 선택해주세요.');
            return;
        }
        if (isDuplexExam()) {
            openDuplexModal();
        } else {
            startOverprintExecution();
        }
    }

    /**
     * 양면 넘김 모달 열기
     */
    function openDuplexModal() {
        selectDuplexMode('book'); // 기본값 책자형
        showCard('rpCardDuplex');
    }

    function selectDuplexMode(mode) {
        duplexMode = mode;
        const cardBook = document.getElementById('rpDuplexBook');
        const cardFlip = document.getElementById('rpDuplexFlip');
        const cardSingle = document.getElementById('rpDuplexSingle');
        if (cardBook) cardBook.classList.toggle('selected', mode === 'book');
        if (cardFlip) cardFlip.classList.toggle('selected', mode === 'flip');
        if (cardSingle) cardSingle.classList.toggle('selected', mode === 'single');
        updateDuplexDynamicHint();
    }

    function updateDuplexDynamicHint() {
        const hintEl = document.getElementById('rpDuplexDynamicHint');
        if (!hintEl) return;

        const pageCount = (Array.isArray(window.templatePages) && window.templatePages.length > 0)
            ? window.templatePages.length
            : 2;
        const oddNote = (pageCount % 2 === 1)
            ? ` (홀수 ${pageCount}쪽 시험지는 뒷면 밀림 방지를 위해 학생마다 빈 면 1쪽을 자동 추가합니다.)`
            : '';

        if (duplexMode === 'single') {
            if (reverseStudentOrder) {
                hintEl.innerHTML = `📄 <strong>단면 ${pageCount}장 + 뒤집기(역순) 적용:</strong> 종이 묶음을 뒤집어 넣으셨으므로 <b>[마지막 학생 ${pageCount}쪽 → … → 1쪽]</b> 순서로 PDF를 조립합니다. 인쇄 창에서 반드시 <b>[단면 인쇄]</b>를 선택하세요!`;
            } else {
                hintEl.innerHTML = `📄 <strong>단면 ${pageCount}장(정순) 적용:</strong> <b>[1번 학생 1쪽 → … → ${pageCount}쪽]</b> 순서로 PDF를 조립합니다. 인쇄 창에서 반드시 <b>[단면 인쇄]</b>를 선택하세요!`;
            }
        } else if (duplexMode === 'flip') {
            const orderTxt = reverseStudentOrder ? '뒤집기(역순)로 뒷장부터 거꾸로 조립' : '정순으로 조립';
            hintEl.innerHTML = `🗓️ <strong>양면 상철형 적용:</strong> 짝수 쪽(2쪽 등)을 180° 미리 회전해 ${orderTxt}합니다.${oddNote} 인쇄 창 <b>[설정 더보기]</b>에서 <b>[양면 인쇄 - 긴변 넘김]</b>을 선택하세요!`;
        } else {
            const orderTxt = reverseStudentOrder ? '뒤집기(역순)로 뒷장부터 거꾸로 조립' : '1쪽→2쪽 정방향으로 조립';
            hintEl.innerHTML = `📖 <strong>양면 책자형 적용:</strong> ${orderTxt}합니다.${oddNote} 인쇄 창 <b>[설정 더보기]</b>에서 <b>[양면 인쇄 - 긴변 넘김]</b>을 선택하세요!`;
        }
    }

    function backFromDuplex() {
        showCard('rpCardStage3');
    }

    /**
     * 프로그레스 모달 표시
     */
    function showLoading(title, desc, percent) {
        showCard('rpCardLoading');
        const t = document.getElementById('rpLoadingTitle');
        const d = document.getElementById('rpLoadingDesc');
        const f = document.getElementById('rpProgressFill');
        const p = document.getElementById('rpProgressPercent');
        if (t) t.textContent = title;
        if (d) d.textContent = desc;
        if (f) f.style.width = percent + '%';
        if (p) p.textContent = percent + '%';
    }

    // =========================================================================
    // 설계 3.3 규격: Hidden iframe Direct Spooling 인쇄
    // =========================================================================
    function executeSilentPdfPrint(pdfBlobUrl) {
        let printFrame = document.getElementById('ssam_print_frame');
        if (!printFrame) {
            printFrame = document.createElement('iframe');
            printFrame.id = 'ssam_print_frame';
            printFrame.style.position = 'fixed';
            printFrame.style.right = '0';
            printFrame.style.bottom = '0';
            printFrame.style.width = '0';
            printFrame.style.height = '0';
            printFrame.style.border = '0';
            document.body.appendChild(printFrame);
        }
        printFrame.src = pdfBlobUrl;
        printFrame.onload = function() {
            setTimeout(() => {
                try {
                    printFrame.contentWindow.focus();
                    printFrame.contentWindow.print();
                } catch(e) {
                    console.error('Hidden iframe print error:', e);
                    window.open(pdfBlobUrl, '_blank');
                }
            }, 350);
        };
    }

    // =========================================================================
    // 공식 프로브 테스트 시트 생성기 (설계 4절 규격 준수)
    // =========================================================================
    async function generateProbeSheetCanvas(pageNum) {
        const c = document.createElement('canvas');
        c.width = CANVAS_W;
        c.height = CANVAS_H;
        const ctx = c.getContext('2d');

        // 배경 흰색
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, CANVAS_W, CANVAS_H);

        // 외곽 안전 여백 테두리 (연한 회색 가이드)
        ctx.strokeStyle = '#cbd5e1';
        ctx.lineWidth = 2;
        ctx.strokeRect(30, 30, CANVAS_W - 60, CANVAS_H - 60);

        if (pageNum === 1) {
            // =================================================================
            // [Page 1 (앞면) - 공식 인쇄면]
            // =================================================================
            
            // 상단 타이틀
            ctx.fillStyle = '#64748b';
            ctx.font = 'bold 22px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('[ Page 1 (앞면) - 복합기 급지 방향 캘리브레이션 프로브 시트 ]', CANVAS_W / 2, 70);

            // [ 1. 테스트한 방향 그대로 프린터에 넣어주세요 ]
            drawProbeInstructionBox(ctx, {
                x: 60,
                y: 110,
                w: CANVAS_W - 120,
                h: 160,
                num: '1',
                text: '1. 테스트한 방향 그대로 프린터에 넣어주세요',
                sub: '(종이 앞면이 위를 향하고, 머리 방향이 급지대 안쪽으로 투입된 표준 방향)',
                isTargetTop: true
            });

            // 중앙 1인칭 두 손 일러스트
            drawFirstPersonHandsIllustration(ctx, CANVAS_W / 2, CANVAS_H / 2);

            // [ 2. 앞면은 그대로 둔 채 180도 돌려서 넣어주세요 ] (하단 - 180도 역회전 인쇄)
            ctx.save();
            ctx.translate(CANVAS_W / 2, CANVAS_H - 190);
            ctx.rotate(Math.PI); // 180도 회전
            drawProbeInstructionBox(ctx, {
                x: -(CANVAS_W - 120) / 2,
                y: -80,
                w: CANVAS_W - 120,
                h: 160,
                num: '2',
                text: '2. 앞면은 그대로 둔 채 180도 돌려서 넣어주세요',
                sub: '(종이가 거꾸로 출력된 상태이므로, 앞면을 유지한 채 180도 회전하여 투입)',
                isTargetTop: false
            });
            ctx.restore();

        } else if (pageNum === 2) {
            // =================================================================
            // [Page 2 (뒷면) - 양면 인쇄 시 배면]
            // =================================================================
            ctx.fillStyle = '#64748b';
            ctx.font = 'bold 22px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('[ Page 2 (뒷면) - 양면 인쇄 시 배면 가이드 ]', CANVAS_W / 2, 70);

            // [ 3. 시험지 앞면이 바닥을 향하도록 뒤집어 넣으세요 ]
            drawProbeInstructionBox(ctx, {
                x: 60,
                y: 130,
                w: CANVAS_W - 120,
                h: 160,
                num: '3',
                text: '3. 시험지 앞면이 바닥을 향하도록 뒤집어 넣으세요',
                sub: '(복합기가 배면으로 종이를 끌어당기므로, 시험지 앞면을 아래로 뒤집어 투입)',
                isTargetTop: false
            });

            // [ 4. 앞면이 바닥을 보게 뒤집고, 180도 돌려 넣으세요 ]
            ctx.save();
            ctx.translate(CANVAS_W / 2, CANVAS_H - 210);
            ctx.rotate(Math.PI); // 180도 회전
            drawProbeInstructionBox(ctx, {
                x: -(CANVAS_W - 120) / 2,
                y: -80,
                w: CANVAS_W - 120,
                h: 160,
                num: '4',
                text: '4. 앞면이 바닥을 보게 뒤집고, 180도 돌려 넣으세요',
                sub: '(시험지 앞면이 바닥을 향하게 뒤집은 후, 180도 회전시켜 투입)',
                isTargetTop: false
            });
            ctx.restore();
        } else {
            // =================================================================
            // [Page 3 (2장째 앞면) - 홀수 쪽(3쪽 등) 양면 테스트 시트, 뒷면은 빈 페이지]
            // =================================================================
            ctx.fillStyle = '#64748b';
            ctx.font = 'bold 22px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('[ Page 3 (2장째 앞면) - 홀수 쪽 양면 테스트 시트 (뒷면은 빈 페이지) ]', CANVAS_W / 2, 70);

            drawProbeInstructionBox(ctx, {
                x: 60,
                y: 110,
                w: CANVAS_W - 120,
                h: 160,
                num: '5',
                text: '5. 홀수 쪽 시험지 2장째(3쪽) 도장 확인 위치',
                sub: '(이 장의 뒷면은 빈 페이지입니다. 여기에 [3] 도장이 찍히면 5번 정상)',
                isTargetTop: true
            });

            ctx.fillStyle = '#0f172a';
            ctx.font = 'bold 34px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('2장째 앞면 (5번 위치) 테스트 시트', CANVAS_W / 2, CANVAS_H / 2 - 20);

            ctx.fillStyle = '#64748b';
            ctx.font = 'bold 24px sans-serif';
            ctx.fillText('1장째(1~4번) 아래에 순서대로 겹쳐서 넣어주세요.', CANVAS_W / 2, CANVAS_H / 2 + 35);
            ctx.fillText('뒷면은 빈 페이지로 출력됩니다.', CANVAS_W / 2, CANVAS_H / 2 + 78);
        }

        return c;
    }

    /**
     * 프로브 지시문 박스 렌더링
     */
    function drawProbeInstructionBox(ctx, opts) {
        const { x, y, w, h, num, text, sub, isTargetTop } = opts;

        // 외곽 박스
        ctx.fillStyle = '#f8fafc';
        ctx.fillRect(x, y, w, h);
        ctx.strokeStyle = '#0f172a';
        ctx.lineWidth = 3;
        ctx.strokeRect(x, y, w, h);

        // 도장 착탄용 타겟 체크박스 🔲
        const boxSize = 54;
        const targetBoxX = x + 30;
        const targetBoxY = y + (h - boxSize) / 2;

        ctx.strokeStyle = '#dc2626';
        ctx.lineWidth = 3.5;
        ctx.strokeRect(targetBoxX, targetBoxY, boxSize, boxSize);

        // 텍스트 안내
        ctx.fillStyle = '#0f172a';
        ctx.font = 'bold 30px sans-serif';
        ctx.textAlign = 'left';
        ctx.fillText(text, targetBoxX + boxSize + 24, y + 68);

        ctx.fillStyle = '#64748b';
        ctx.font = 'bold 18px sans-serif';
        ctx.fillText(sub, targetBoxX + boxSize + 24, y + 112);
    }

    /**
     * 1인칭 두 손 일러스트레이션 (Canvas Vector Graphic)
     */
    function drawFirstPersonHandsIllustration(ctx, cx, cy) {
        ctx.save();

        // 1. 종이 형상 (두 손으로 잡고 있는 종이 시뮬레이션)
        const paperW = 540;
        const paperH = 420;
        const paperX = cx - paperW / 2;
        const paperY = cy - paperH / 2;

        ctx.fillStyle = '#ffffff';
        ctx.shadowColor = 'rgba(0, 0, 0, 0.08)';
        ctx.shadowBlur = 20;
        ctx.shadowOffsetY = 10;
        ctx.fillRect(paperX, paperY, paperW, paperH);
        ctx.shadowColor = 'transparent';

        ctx.strokeStyle = '#94a3b8';
        ctx.lineWidth = 2;
        ctx.strokeRect(paperX, paperY, paperW, paperH);

        // 종이 안쪽 화살표 및 안내 문구
        ctx.fillStyle = '#0284c7';
        ctx.font = 'bold 32px sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText('두 손으로 종이 양옆을 쥐고', cx, cy - 60);

        ctx.fillStyle = '#0f172a';
        ctx.font = 'bold 38px sans-serif';
        ctx.fillText('"이 그림이 눈에 보이게"', cx, cy + 5);

        ctx.fillStyle = '#dc2626';
        ctx.font = 'bold 32px sans-serif';
        ctx.fillText('프린터 트레이(급지대)에 투입', cx, cy + 70);

        // 급지 진행 화살표 (위쪽을 향하는 큰 화살표)
        drawThickArrow(ctx, cx, cy - 130, 40, '#0284c7');

        // 2. 왼쪽 손 (Left Hand grasping side)
        drawHand(ctx, paperX - 25, cy + 40, 'left');

        // 3. 오른쪽 손 (Right Hand grasping side)
        drawHand(ctx, paperX + paperW + 25, cy + 40, 'right');

        ctx.restore();
    }

    /**
     * 손 일러스트 (심플하고 직관적인 만화풍 손)
     */
    function drawHand(ctx, hx, hy, side) {
        ctx.save();
        ctx.translate(hx, hy);
        if (side === 'right') ctx.scale(-1, 1);

        ctx.fillStyle = '#fed7aa'; // 피부톤
        ctx.strokeStyle = '#c2410c'; // 외곽선
        ctx.lineWidth = 3;

        // 엄지손가락 (종이 앞면을 누름)
        ctx.beginPath();
        ctx.ellipse(35, -20, 26, 16, Math.PI / 6, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();

        // 손바닥 및 나머지 손가락 (종이 옆면/뒷면을 받침)
        ctx.beginPath();
        ctx.roundRect(-45, -50, 60, 110, [15, 15, 20, 20]);
        ctx.fill();
        ctx.stroke();

        ctx.restore();
    }

    function drawThickArrow(ctx, x, y, size, color) {
        ctx.save();
        ctx.fillStyle = color;
        ctx.beginPath();
        ctx.moveTo(x, y - size);
        ctx.lineTo(x + size, y + size * 0.4);
        ctx.lineTo(x + size * 0.4, y + size * 0.4);
        ctx.lineTo(x + size * 0.4, y + size);
        ctx.lineTo(x - size * 0.4, y + size);
        ctx.lineTo(x - size * 0.4, y + size * 0.4);
        ctx.lineTo(x - size, y + size * 0.4);
        ctx.closePath();
        ctx.fill();
        ctx.restore();
    }

    /**
     * Stage 2: 테스트 시트 1장 인쇄 실행
     */
    async function executeTestSheetPrint() {
        if (!window.PDFLib) {
            alert('PDF 렌더링 라이브러리를 불러오지 못했습니다. 새로고침 후 다시 시도해주세요.');
            return;
        }

        try {
            const isOdd = isOddMultiPageExam();
            showLoading(
                '테스트 시트 생성 중...',
                isOdd
                    ? '홀수 쪽 양면 테스트용 프로브 시트 2장(마지막 면 빈 페이지)을 생성하고 있습니다.'
                    : '1인칭 급지 가이드 프로브 시트를 생성하고 있습니다.',
                30
            );

            const { PDFDocument } = window.PDFLib;
            const pdfDoc = await PDFDocument.create();

            // 1페이지 (앞면) 생성
            const canvasP1 = await generateProbeSheetCanvas(1);
            const blobP1 = await new Promise(res => canvasP1.toBlob(res, 'image/png'));
            const bytesP1 = await blobP1.arrayBuffer();
            const imgP1 = await pdfDoc.embedPng(bytesP1);

            const page1 = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
            page1.drawImage(imgP1, { x: 0, y: 0, width: A4_PT_W, height: A4_PT_H });

            // 2페이지 (뒷면) 생성
            const canvasP2 = await generateProbeSheetCanvas(2);
            const blobP2 = await new Promise(res => canvasP2.toBlob(res, 'image/png'));
            const bytesP2 = await blobP2.arrayBuffer();
            const imgP2 = await pdfDoc.embedPng(bytesP2);

            const page2 = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
            page2.drawImage(imgP2, { x: 0, y: 0, width: A4_PT_W, height: A4_PT_H });

            // 홀수 쪽(3쪽 이상) 시험지인 경우 2장째(3면 + 빈 4면) 추가
            if (isOdd) {
                const canvasP3 = await generateProbeSheetCanvas(3);
                const blobP3 = await new Promise(res => canvasP3.toBlob(res, 'image/png'));
                const bytesP3 = await blobP3.arrayBuffer();
                const imgP3 = await pdfDoc.embedPng(bytesP3);

                const page3 = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
                page3.drawImage(imgP3, { x: 0, y: 0, width: A4_PT_W, height: A4_PT_H });

                // 마지막 쪽은 빈 페이지
                pdfDoc.addPage([A4_PT_W, A4_PT_H]);
            }

            showLoading('테스트 시트 생성 중...', '스풀러로 전송하고 있습니다.', 90);

            const pdfBytes = await pdfDoc.save();
            const blob = new Blob([pdfBytes], { type: 'application/pdf' });
            const blobUrl = URL.createObjectURL(blob);

            // Hidden iframe으로 인쇄
            executeSilentPdfPrint(blobUrl);

            // 인쇄 실행 후 자동으로 Stage 3 전환
            setTimeout(() => {
                goToStage3();
            }, 600);

        } catch(err) {
            console.error('테스트 시트 출력 오류:', err);
            alert('테스트 시트 생성 실패: ' + err.message);
            goToStage2();
        }
    }

    /**
     * 테스트 도장 페이지 1장 추가 헬퍼 (네모 안에 흰색 숫자를 넣어 흑백 인쇄 대응 & 겹침 방지)
     */
    async function addStampPageToPdf(pdfDoc, fillColor, strokeColor, innerText) {
        const c = document.createElement('canvas');
        c.width = CANVAS_W;
        c.height = CANVAS_H;
        const ctx = c.getContext('2d');

        // 1번/3번/5번 체크박스 위치 정확 착탄:
        // x: 60 + 30 = 90px, y: 110 + (160 - 54)/2 = 163px, w: 54, h: 54
        const targetX = 90;
        const targetY = 163;
        const size = 54;

        ctx.fillStyle = fillColor;
        ctx.fillRect(targetX + 3, targetY + 3, size - 6, size - 6);
        ctx.strokeStyle = strokeColor;
        ctx.lineWidth = 4;
        ctx.strokeRect(targetX, targetY, size, size);

        if (innerText) {
            ctx.fillStyle = '#ffffff';
            ctx.font = 'bold 34px sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(innerText, targetX + size / 2, targetY + size / 2 + 2);
        }

        const blobPng = await new Promise(res => c.toBlob(res, 'image/png'));
        const bytesPng = await blobPng.arrayBuffer();
        const imgPng = await pdfDoc.embedPng(bytesPng);

        const page = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
        page.drawImage(imgPng, { x: 0, y: 0, width: A4_PT_W, height: A4_PT_H });
    }

    /**
     * Stage 3: 테스트 도장 인쇄 실행
     * - 일반(1쪽/짝수쪽): 최상단 고정 좌표에 빨간 네모 [1] 1회 인쇄
     * - 홀수쪽(3쪽 이상): [1], [2], [3], 빈 면(4쪽) 2장 구성으로 인쇄
     */
    async function executeStampPdf() {
        if (!window.PDFLib) {
            alert('PDF 렌더링 라이브러리를 불러오지 못했습니다.');
            return;
        }

        try {
            const { PDFDocument } = window.PDFLib;
            const pdfDoc = await PDFDocument.create();

            if (isOddMultiPageExam()) {
                await addStampPageToPdf(pdfDoc, '#dc2626', '#991b1b', '1');
                await addStampPageToPdf(pdfDoc, '#2563eb', '#1e40af', '2');
                await addStampPageToPdf(pdfDoc, '#16a34a', '#166534', '3');
                // 마지막 4쪽은 빈 페이지
                pdfDoc.addPage([A4_PT_W, A4_PT_H]);
            } else if (isEvenMultiPageExam()) {
                await addStampPageToPdf(pdfDoc, '#dc2626', '#991b1b', '1');
                await addStampPageToPdf(pdfDoc, '#2563eb', '#1e40af', '2');
            } else {
                await addStampPageToPdf(pdfDoc, '#dc2626', '#991b1b', '1');
            }

            const pdfBytes = await pdfDoc.save();
            const blob = new Blob([pdfBytes], { type: 'application/pdf' });
            const blobUrl = URL.createObjectURL(blob);

            // Hidden iframe 인쇄
            executeSilentPdfPrint(blobUrl);

            if (typeof window.showToast === 'function') {
                window.showToast(isOddMultiPageExam()
                    ? '🔴 홀수 쪽 2장 양면 테스트 도장이 프린터로 전송되었습니다!'
                    : (isEvenMultiPageExam()
                        ? '🔴 짝수 쪽 1장 양면 테스트 도장이 프린터로 전송되었습니다!'
                        : '🔴 테스트 도장이 프린터로 전송되었습니다!'));
            }

        } catch(err) {
            console.error('테스트 도장 출력 오류:', err);
            alert('테스트 도장 출력 실패: ' + err.message);
        }
    }

    // =========================================================================
    // 본 인쇄: 투명 오버레이 PDF 렌더러 (설계 3.2, 3.3 규격)
    // =========================================================================
    async function startOverprintExecution() {
        const students = collectStudentData();
        if (students.length === 0) {
            alert('채점 데이터가 없습니다.');
            return;
        }

        const orderedStudents = reverseStudentOrder ? [...students].reverse() : students;

        isProcessing = true;
        showLoading('투명 오버레이 PDF 생성 중...', `학생 ${orderedStudents.length}명의 채점 오버레이를 렌더링하고 있습니다.`, 10);

        try {
            const { PDFDocument, degrees, rgb } = window.PDFLib;
            const pdfDoc = await PDFDocument.create();

            // 템플릿 메타데이터 파악
            const pagesMeta = (Array.isArray(window.templatePages) && window.templatePages.length > 0)
                ? window.templatePages
                : [{ page_num: 1, width: 1200, height: 1700 }];

            // 양면 모드에서 홀수 쪽(3쪽, 5쪽 등)일 때 다음 학생 1쪽이 마지막 장 뒷면에 찍히지 않도록 빈 면 패딩 추가
            const workingPages = pagesMeta.map(p => ({ ...p }));
            if (duplexMode !== 'single' && workingPages.length % 2 === 1) {
                workingPages.push({
                    page_num: null,
                    isBlankPadding: true,
                    forceDot: oddDuplexOrder === 'swap_force'
                });
            }

            // 역순(3·4번 뒤집기)일 때는 단면/양면 모두 학생 내부 페이지 순서를 역순 조립
            // (예: 단면 3쪽 -> [3, 2, 1], 양면 3쪽 -> [빈면, 3, 2, 1])
            const orderedPagesMeta = reverseStudentOrder
                ? [...workingPages].reverse()
                : [...workingPages];

            // 양면 짝수 우선(2→1) 프린터 대응: 쌍 단위 스왑 (홀수 쪽 & 짝수 쪽 공통)
            if (duplexMode !== 'single' && (isOddMultiPageExam() || isEvenMultiPageExam()) && oddDuplexOrder !== 'normal') {
                for (let i = 0; i + 1 < orderedPagesMeta.length; i += 2) {
                    const a = orderedPagesMeta[i];
                    const b = orderedPagesMeta[i + 1];
                    const hasBlank = a.isBlankPadding || b.isBlankPadding;
                    // swap_skip은 빈 면 쌍(3, 빈면)을 그대로 두어 2,1,3,(빈면) 구성
                    if (oddDuplexOrder === 'swap_skip' && hasBlank) {
                        continue;
                    }
                    orderedPagesMeta[i] = b;
                    orderedPagesMeta[i + 1] = a;
                }
            }

            const totalStudents = orderedStudents.length;

            for (let sIdx = 0; sIdx < totalStudents; sIdx++) {
                const student = orderedStudents[sIdx];
                const pct = Math.round(((sIdx + 1) / totalStudents) * 85);
                showLoading('투명 오버레이 PDF 생성 중...', `[${sIdx + 1}/${totalStudents}] ${student.studentName} 채점 렌더링 중...`, pct);

                // 학생의 각 페이지 렌더링
                for (let pIdx = 0; pIdx < orderedPagesMeta.length; pIdx++) {
                    const pMeta = orderedPagesMeta[pIdx];
                    if (pMeta.isBlankPadding) {
                        const blankPage = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
                        if (pMeta.forceDot) {
                            blankPage.drawRectangle({
                                x: 5,
                                y: 5,
                                width: 1,
                                height: 1,
                                color: rgb(0.97, 0.97, 0.97)
                            });
                        }
                        continue;
                    }
                    const pageNum = pMeta.page_num || (pIdx + 1);

                    // 투명 캔버스 생성
                    const canvas = document.createElement('canvas');
                    canvas.width = CANVAS_W;
                    canvas.height = CANVAS_H;
                    const ctx = canvas.getContext('2d');

                    // 1쪽이면 우측 상단에 총점 도장 렌더링
                    if (pageNum === 1) {
                        drawTotalScoreStamp(ctx, student.total_score, CANVAS_W - 240, 80);
                    }

                    // 해당 페이지 문항들의 채점 기호(O, /, △) 렌더링
                    renderPageGradingMarks(ctx, student, pageNum, pMeta);

                    // 캔버스 -> PNG 임베드
                    const blobPng = await new Promise(res => canvas.toBlob(res, 'image/png'));
                    const bytesPng = await blobPng.arrayBuffer();
                    const imgPng = await pdfDoc.embedPng(bytesPng);

                    const pdfPage = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
                    pdfPage.drawImage(imgPng, { x: 0, y: 0, width: A4_PT_W, height: A4_PT_H });

                    // 설계 3.2: 상철형(flip) 선택 시 짝수 페이지(2쪽) 180° 사전 회전
                    if (pageNum % 2 === 0 && duplexMode === 'flip') {
                        pdfPage.setRotation(degrees(180));
                    }
                }
            }

            showLoading('인쇄 스풀링 중...', '프린터 스풀러로 전송하고 있습니다.', 95);

            const pdfBytes = await pdfDoc.save();
            const blob = new Blob([pdfBytes], { type: 'application/pdf' });
            const blobUrl = URL.createObjectURL(blob);

            // Hidden iframe 인쇄 호출
            executeSilentPdfPrint(blobUrl);

            setTimeout(() => {
                isProcessing = false;
                closeModal();
                if (typeof window.showToast === 'function') {
                    window.showToast(`🎉 학생 ${totalStudents}명의 시험지 역인쇄가 스풀링되었습니다!`);
                }
            }, 800);

        } catch(err) {
            console.error('역인쇄 PDF 생성 실패:', err);
            isProcessing = false;
            alert('역인쇄 PDF 생성 실패: ' + err.message);
            closeModal();
        }
    }

    /**
     * 문항별 채점 기호 렌더링 (투명 캔버스 위)
     */
    function renderPageGradingMarks(ctx, student, pageNum, pageMeta) {
        if (!Array.isArray(window.templateRois)) return;

        const baseW = pageMeta.width || 1200;
        const baseH = pageMeta.height || 1700;

        // 원본 해상도 대비 캔버스 스케일 팩터
        const scaleX = CANVAS_W / baseW;
        const scaleY = CANVAS_H / baseH;

        // 학생 채점 결과 맵 (item_id -> result)
        const itemResultMap = new Map();
        if (Array.isArray(student.items)) {
            student.items.forEach(it => {
                const k = String(it.item_id || it.display_num || it.id || '');
                itemResultMap.set(k, it);
            });
        }

        // 대문항(rawId) 단위로 그룹화하여 소문항 기호가 num_roi에 중복 겹치지 않도록 1회만 대표 렌더링
        const pageGroups = new Map();

        window.templateRois.forEach((roi, idx) => {
            const roiPage = parseInt(roi.page || 1, 10);
            if (roiPage !== pageNum) return;

            const rawId = String(roi.id || (idx + 1));
            const subId = (roi.sub_id !== undefined && roi.sub_id !== null && roi.sub_id !== '') ? String(roi.sub_id) : '';
            const dispNum = String(roi.display_num || (subId ? `${rawId}-${subId}` : rawId));

            const result = itemResultMap.get(dispNum) || itemResultMap.get(rawId) || null;
            if (!result) return;

            let status = result.status;
            if (status === 'correct') status = 1;
            else if (status === 'incorrect') status = 0;
            else if (status === 'partial') status = 2;

            if (status !== 1 && status !== 0 && status !== 2) return;

            if (!pageGroups.has(rawId)) {
                pageGroups.set(rawId, {
                    repRoi: roi,
                    items: []
                });
            }
            pageGroups.get(rawId).items.push({ roi, result, status });
        });

        pageGroups.forEach(group => {
            const roi = group.repRoi;
            const items = group.items;
            if (items.length === 0) return;

            let groupStatus = items[0].status;
            let groupAwarded = 0;

            if (items.length > 1) {
                const allCorrect = items.every(it => it.status === 1);
                const allIncorrect = items.every(it => it.status === 0);
                if (allCorrect) {
                    groupStatus = 1;
                } else if (allIncorrect) {
                    groupStatus = 0;
                } else {
                    groupStatus = 2;
                }
            }

            if (groupStatus === 2) {
                groupAwarded = items.reduce((sum, it) => {
                    return sum + parseFloat(it.result.score_awarded !== undefined ? it.result.score_awarded : (it.result.currentScore || 0));
                }, 0);
                groupAwarded = Math.round(groupAwarded * 10) / 10;
            }

            // 문항 위치 좌표: num_roi 우선, 없으면 x, y
            let numX, numY, numW, numH;
            if (roi.num_roi && roi.num_roi.w) {
                numX = roi.num_roi.x * scaleX;
                numY = roi.num_roi.y * scaleY;
                numW = roi.num_roi.w * scaleX;
                numH = roi.num_roi.h * scaleY;
            } else {
                numX = (roi.x || 50) * scaleX;
                numY = (roi.y || 50) * scaleY;
                numW = (roi.w || 60) * scaleX;
                numH = (roi.h || 40) * scaleY;
            }

            const centerX = numX + numW / 2;
            const centerY = numY + numH / 2;
            const radius = Math.max(numW, numH) * 0.72;

            // 1. 정답: 빨간 동그라미 O
            if (groupStatus === 1) {
                ctx.save();
                ctx.strokeStyle = '#dc2626';
                ctx.lineWidth = 4;
                ctx.beginPath();
                ctx.arc(centerX, centerY, radius, 0, Math.PI * 2);
                ctx.stroke();
                ctx.restore();
            }
            // 2. 오답: 문항 번호 중심의 45°~50° 빨간 사선 빗금 /
            else if (groupStatus === 0) {
                ctx.save();
                ctx.strokeStyle = '#dc2626';
                ctx.lineWidth = 4.5;
                ctx.lineCap = 'round';
                ctx.beginPath();
                const halfW = radius * 1.15;
                const halfH = radius * 1.25;
                ctx.moveTo(centerX - halfW, centerY + halfH);
                ctx.lineTo(centerX + halfW, centerY - halfH);
                ctx.stroke();
                ctx.restore();
            }
            // 3. 부분점수: 빨간 세모 △ 및 부여점수 표기
            else if (groupStatus === 2) {
                ctx.save();
                ctx.strokeStyle = '#dc2626';
                ctx.lineWidth = 4;
                ctx.beginPath();
                ctx.moveTo(centerX, centerY - radius * 1.05);
                ctx.lineTo(centerX + radius * 0.95, centerY + radius * 0.8);
                ctx.lineTo(centerX - radius * 0.95, centerY + radius * 0.8);
                ctx.closePath();
                ctx.stroke();

                ctx.fillStyle = '#dc2626';
                ctx.font = 'bold 22px sans-serif';
                ctx.textAlign = 'left';
                ctx.fillText(`+${groupAwarded}`, numX + numW + 8, centerY + 8);
                ctx.restore();
            }
        });
    }

    /**
     * 시험지 1페이지 총점 도장 렌더링
     */
    function drawTotalScoreStamp(ctx, totalScore, x, y) {
        ctx.save();
        const w = 180;
        const h = 70;

        // 빨간 도장 테두리
        ctx.strokeStyle = '#dc2626';
        ctx.lineWidth = 3.5;
        ctx.beginPath();
        ctx.roundRect(x, y, w, h, 10);
        ctx.stroke();

        // 안쪽 얇은 이중선
        ctx.lineWidth = 1.5;
        ctx.strokeRect(x + 4, y + 4, w - 8, h - 8);

        // 총점 텍스트
        ctx.fillStyle = '#dc2626';
        ctx.textAlign = 'center';
        ctx.font = 'bold 16px sans-serif';
        ctx.fillText('총 점', x + w / 2, y + 25);

        const displayScore = Math.round((parseFloat(totalScore) || 0) * 10) / 10;
        ctx.font = 'bold 30px sans-serif';
        ctx.fillText(`${displayScore} 점`, x + w / 2, y + 56);

        ctx.restore();
    }

    // =========================================================================
    // 설계 3.4 규격: 최후의 안전망: 비상 복구 시스템 (Zero-Loss Synthetic Reprint)
    // =========================================================================
    function openRecoveryModal() {
        const students = collectStudentData();
        const select = document.getElementById('rpRecoveryStudentSelect');
        if (select) {
            select.innerHTML = '<option value="all">전체 학생 일괄 복구 재인쇄</option>';
            students.forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.student_id;
                opt.textContent = `${s.studentName} (${s.total_score}점)`;
                select.appendChild(opt);
            });
        }
        showCard('rpCardRecovery');
    }

    async function executeSyntheticReprint() {
        const students = collectStudentData();
        const select = document.getElementById('rpRecoveryStudentSelect');
        const targetVal = select ? select.value : 'all';

        const targetStudents = targetVal === 'all'
            ? students
            : students.filter(s => String(s.student_id) === String(targetVal));

        if (targetStudents.length === 0) {
            alert('복구 대상 학생이 없습니다.');
            return;
        }

        isProcessing = true;
        showLoading('비상 복구 시험지 합성 중...', `학생 ${targetStudents.length}명의 원본 스캔본과 채점을 완전 합성합니다.`, 10);

        try {
            const { PDFDocument } = window.PDFLib;
            const pdfDoc = await PDFDocument.create();

            const pagesMeta = (Array.isArray(window.templatePages) && window.templatePages.length > 0)
                ? window.templatePages
                : [{ page_num: 1, width: 1200, height: 1700 }];

            const total = targetStudents.length;

            for (let i = 0; i < total; i++) {
                const st = targetStudents[i];
                const pct = Math.round(((i + 1) / total) * 85);
                showLoading('비상 복구 시험지 합성 중...', `[${i + 1}/${total}] ${st.studentName} 원본 이미지 합성 중...`, pct);

                for (let pIdx = 0; pIdx < pagesMeta.length; pIdx++) {
                    const pMeta = pagesMeta[pIdx];
                    const pageNum = pMeta.page_num || (pIdx + 1);

                    const canvas = document.createElement('canvas');
                    canvas.width = CANVAS_W;
                    canvas.height = CANVAS_H;
                    const ctx = canvas.getContext('2d');

                    // 흰색 배경
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, CANVAS_W, CANVAS_H);

                    // 1. 학생 자필 원본 스캔본 이미지 로드 (저장된 URL 우선, 구버전 파일명 폴백)
                    let savedUrl = (st.pageOriginalUrls && st.pageOriginalUrls[pageNum])
                        || (pageNum === 1 ? st.original_url : null);
                    if (!savedUrl && Array.isArray(st.items)) {
                        const matchedItem = st.items.find(it => it && (parseInt(it.page || 1, 10) === pageNum) && it.image_path && !String(it.image_path).startsWith('drive:'));
                        if (matchedItem) savedUrl = matchedItem.image_path;
                    }
                    let originalUrl = savedUrl || (pagesMeta.length > 1
                        ? `/public/uploads/originals/${window.assignId}/${st.student_id}_p${pageNum}.jpg`
                        : `/public/uploads/originals/${window.assignId}/${st.student_id}.jpg`);

                    const bgImg = await loadImageSafe(originalUrl);
                    if (bgImg) {
                        ctx.drawImage(bgImg, 0, 0, CANVAS_W, CANVAS_H);
                    } else if (pMeta.image_path) {
                        // 학생 이미지 없을 시 템플릿 기본 배경 폴백
                        const tplImg = await loadImageSafe(pMeta.image_path);
                        if (tplImg) ctx.drawImage(tplImg, 0, 0, CANVAS_W, CANVAS_H);
                    }

                    // 2. 그 위에 동일한 채점 오버레이 얹기
                    if (pageNum === 1) {
                        drawTotalScoreStamp(ctx, st.total_score, CANVAS_W - 240, 80);
                    }
                    renderPageGradingMarks(ctx, st, pageNum, pMeta);

                    // 3. PDF 페이지 추가
                    const blobPng = await new Promise(res => canvas.toBlob(res, 'image/png'));
                    const bytesPng = await blobPng.arrayBuffer();
                    const imgPng = await pdfDoc.embedPng(bytesPng);

                    const pdfPage = pdfDoc.addPage([A4_PT_W, A4_PT_H]);
                    pdfPage.drawImage(imgPng, { x: 0, y: 0, width: A4_PT_W, height: A4_PT_H });
                }
            }

            showLoading('인쇄 스풀링 중...', '새 백지 출력용 스풀러로 전송하고 있습니다.', 95);

            const pdfBytes = await pdfDoc.save();
            const blob = new Blob([pdfBytes], { type: 'application/pdf' });
            const blobUrl = URL.createObjectURL(blob);

            executeSilentPdfPrint(blobUrl);

            setTimeout(() => {
                isProcessing = false;
                closeModal();
                if (typeof window.showToast === 'function') {
                    window.showToast('📄 백지 복구 재인쇄가 프린터로 전송되었습니다!');
                }
            }, 800);

        } catch(err) {
            console.error('비상 복구 인쇄 실패:', err);
            isProcessing = false;
            alert('비상 복구 인쇄 실패: ' + err.message);
            closeModal();
        }
    }

    function loadImageSafe(url) {
        return new Promise(resolve => {
            if (!url) return resolve(null);
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => resolve(img);
            img.onerror = () => resolve(null);
            img.src = url;
        });
    }

    // 외부에 공개하는 인터페이스 (Public API)
    return {
        openModal: openModal,
        closeModal: closeModal,
        goToStage1: goToStage1,
        goToStage2: goToStage2,
        goToStage3: goToStage3,
        goBackFromStage3: goBackFromStage3,
        selectProbeBox: selectProbeBox,
        toggleReverseOrder: toggleReverseOrder,
        selectOddDuplexOrder: selectOddDuplexOrder,
        selectEvenDuplexOrder: selectEvenDuplexOrder,
        handleTrayCheckChange: handleTrayCheckChange,
        executeTestSheetPrint: executeTestSheetPrint,
        executeStampPrint: executeStampPdf,
        proceedSkipToPrint: proceedSkipToPrint,
        proceedToFinalPrint: proceedToFinalPrint,
        selectDuplexMode: selectDuplexMode,
        backFromDuplex: backFromDuplex,
        startOverprintExecution: startOverprintExecution,
        openRecoveryModal: openRecoveryModal,
        executeSyntheticReprint: executeSyntheticReprint
    };
})();

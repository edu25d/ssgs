<?php
/**
 * views/grading/reverse_print_modal.php
 * 쌤글라스(SsamGlass) 오버레이 투명 PDF 역인쇄(Overprinting) 3단계 안전 인터로킹 모달 컴포넌트
 */
?>
<!-- 역인쇄 안전 인터로킹 모달 통합 컨테이너 -->
<div id="rpModalBackdrop" class="rp-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="rpModalTitle">

    <!-- ======================================================================
         Stage 1: 손실 프레이밍 경고 모달 (Loss-Framing Warning)
         ====================================================================== -->
    <div id="rpCardStage1" class="rp-modal-container rp-card-stage1">
        <div class="rp-modal-header">
            <h3 class="rp-modal-title">
                <span>⚠️</span> 경고: 학생 원본 시험지 [ <span id="rpStudentCountStage1" class="rp-count-highlight">0장</span> ] 인쇄 대기 중
            </h3>
            <button type="button" class="rp-modal-close" onclick="ReversePrintEngine.closeModal()" title="닫기">&times;</button>
        </div>
        <div class="rp-modal-body">
            <div class="rp-danger-banner">
                <div class="rp-danger-alert-text">
                    급지 방향이 틀리면 [<span id="rpStudentCountText" style="font-weight: 800;">0명 전원</span>]의 원본 시험지가 돌이킬 수 없게 영구 훼손됩니다!
                </div>
                <div style="font-size: 13.5px; color: #7f1d1d; margin-top: 4px;">
                    (시험지에 빨간 펜 채점 자국이 반대로 찍히면 화학적으로 지울 수 없습니다)
                </div>
            </div>

            <p style="font-size: 15px; font-weight: 600; color: #0f172a; margin: 16px 0 6px 0;">
                👉 시험지를 프린터에 넣기 전에<br>
                <strong>10초 테스트</strong>로 복합기 급지 방향을 먼저 확인하시겠습니까?
            </p>
            <div class="rp-sub-instruction">
                ※ 일반 백지/이면지 1장으로 테스트 도장을 찍어 급지 방향을 안전하게 캘리브레이션합니다.
            </div>

            <div id="rpStage1OddNotice" class="rp-odd-notice rp-hidden">
                ⚠️ <strong>홀수 쪽(<span id="rpStage1OddPageCount">3</span>쪽) 시험지 주의:</strong> 홀수 쪽 양면 시험지는 프린터에 따라 <strong>1·2쪽이 뒤바뀌고 마지막 쪽만 그대로</strong> 찍히는 경우가 있습니다. 반드시 <strong>[테스트 시트 출력]</strong>으로 2장 양면 테스트를 진행해 주세요!
            </div>

            <div class="rp-recovery-section">
                <a href="javascript:void(0)" class="rp-link-recovery" onclick="ReversePrintEngine.openRecoveryModal()">
                    <span>🆘</span> 이미 시험지가 거꾸로 인쇄되었나요? [합성 복구 재인쇄]
                </a>
            </div>
        </div>
        <div class="rp-modal-footer">
            <button type="button" class="btn-rp-ghost" onclick="ReversePrintEngine.proceedSkipToPrint()">
                건너뛰기 (위험 감수)
            </button>
            <button type="button" class="btn-rp-primary" onclick="ReversePrintEngine.goToStage2()">
                <span>🧪</span> 테스트 시트 출력 (권장: 10초)
            </button>
        </div>
    </div>

    <!-- ======================================================================
         Stage 2: 트레이 비우기 물리 확인 모달 (Physical Tray Interlock)
         ====================================================================== -->
    <div id="rpCardStage2" class="rp-modal-container rp-card-stage2 rp-hidden">
        <div class="rp-modal-header">
            <h3 class="rp-modal-title" style="color: #c2410c;">
                <span>🛑</span> 잠깐! 프린터 급지함을 먼저 확인해주세요
            </h3>
            <button type="button" class="rp-modal-close" onclick="ReversePrintEngine.closeModal()" title="닫기">&times;</button>
        </div>
        <div class="rp-modal-body">
            <div class="rp-warning-box">
                <div style="font-weight: 800; font-size: 15px; margin-bottom: 6px; color: #9a3412;">
                    ⚠️ 학생 시험지가 트레이에 들어있다면 즉시 모두 빼내세요!
                </div>
                <div style="font-size: 14px; line-height: 1.5;">
                    지금 프린터 트레이(급지대)에 학생 시험지가 들어있는 상태로 테스트를 누르면,
                    <strong>1번 학생의 소중한 원본 시험지가 테스트 용지로 오염</strong>됩니다.
                </div>
            </div>

            <p id="rpStage2PaperDesc" style="margin: 12px 0 4px 0; font-size: 14.5px; color: #334155;">
                테스트 시트는 <strong>[일반 이면지 또는 A4 백지 1장]</strong>으로만 출력해야 합니다.
            </p>

            <!-- 인터록 체크박스 -->
            <label class="rp-interlock-checkbox-box" id="rpTrayInterlockBox">
                <input type="checkbox" id="rpTrayEmptyCheck" onchange="ReversePrintEngine.handleTrayCheckChange(this)">
                <span id="rpTrayInterlockLabel" class="rp-interlock-checkbox-label">
                    급지함에 학생 시험지가 없음을 확인했습니다. (백지 1장만 투입)
                </span>
            </label>
        </div>
        <div class="rp-modal-footer">
            <button type="button" class="btn-rp-ghost" onclick="ReversePrintEngine.goToStage1()">
                뒤로
            </button>
            <button type="button" id="btnRpStartTestPrint" class="btn-rp-primary" style="background:#ea580c;" disabled onclick="ReversePrintEngine.executeTestSheetPrint()">
                <span>🖨️</span> <span id="rpStartTestPrintLabel">테스트 시트 1장 인쇄 시작</span>
            </button>
        </div>
    </div>

    <!-- ======================================================================
         Stage 3: 테스트 도장 인쇄 및 지시문 도장 확인 (Stamped Instruction)
         ====================================================================== -->
    <div id="rpCardStage3" class="rp-modal-container rp-card-stage3 rp-hidden">
        <div class="rp-modal-header">
            <h3 id="rpStage3Title" class="rp-modal-title" style="color: #1d4ed8;">
                <span>📑</span> 출력된 테스트 시트를 다시 프린터에 넣어주세요
            </h3>
            <button type="button" class="rp-modal-close" onclick="ReversePrintEngine.closeModal()" title="닫기">&times;</button>
        </div>
        <div class="rp-modal-body">
            <div class="rp-instruction-steps">
                <div id="rpStage3TestSteps">
                    <div class="rp-step-item">
                        <div class="rp-step-num">1</div>
                        <div id="rpStage3Step1Text" style="font-size: 14px; color: #1e293b;">
                            방금 출력된 종이를 그림처럼 손으로 잡고,<br>
                            <strong>[그림이 눈에 보이도록]</strong> 트레이에 다시 넣으세요.
                        </div>
                    </div>

                    <div class="rp-step-item" style="background: #fff1f2; border-color: #fecdd3; margin-top: 10px;">
                        <div class="rp-step-num" style="background: #ef4444;">2</div>
                        <div style="flex: 1;">
                            <div id="rpStage3Step2Text" style="font-size: 14px; color: #991b1b; font-weight: 700; margin-bottom: 8px;">
                                아래 [테스트 도장 인쇄] 버튼을 누르면 올바른 급지 방향 지시문에 빨간 박스가 인쇄됩니다.
                            </div>
                            <button type="button" class="btn-rp-stamp" onclick="ReversePrintEngine.executeStampPrint()">
                                <span>🔴</span> 테스트 도장 인쇄 실행
                            </button>
                        </div>
                    </div>
                </div>

                <div class="rp-step-item">
                    <div id="rpStage3Step3Num" class="rp-step-num">3</div>
                    <div id="rpStage3Step3Text" style="font-size: 14px; color: #1e293b;">
                        배출된 종이에서 <strong>빨간 도장 [ ■ ]이 찍힌 지시문 번호</strong>를 아래에서 선택하고,<br>
                        실제 학생 시험지를 그 지시문 방향대로 급지함에 넣으세요.
                    </div>
                </div>
            </div>

            <div class="rp-probe-select-box">
                <div id="rpProbeSelectSingleBox">
                    <div class="rp-probe-select-title">📍 빨간 도장이 찍힌 지시문 번호 선택 (학생 출력 순서 자동 설정)</div>
                    <div class="rp-probe-grid">
                        <button type="button" id="rpProbeBtn1" class="rp-probe-btn" onclick="ReversePrintEngine.selectProbeBox(1)">
                            <span class="rp-probe-btn-title">1번 (앞면 · 정방향)</span>
                            <span class="rp-probe-btn-sub">앞면 위 / 표준 급지 (정순)</span>
                        </button>
                        <button type="button" id="rpProbeBtn2" class="rp-probe-btn" onclick="ReversePrintEngine.selectProbeBox(2)">
                            <span class="rp-probe-btn-title">2번 (앞면 · 180° 회전)</span>
                            <span class="rp-probe-btn-sub">앞면 위 / 180° 돌려 투입 (정순)</span>
                        </button>
                        <button type="button" id="rpProbeBtn3" class="rp-probe-btn" onclick="ReversePrintEngine.selectProbeBox(3)">
                            <span class="rp-probe-btn-title">3번 (뒷면 · 뒤집기)</span>
                            <span class="rp-probe-btn-sub">앞면 아래로 뒤집어 투입 (역순)</span>
                        </button>
                        <button type="button" id="rpProbeBtn4" class="rp-probe-btn" onclick="ReversePrintEngine.selectProbeBox(4)">
                            <span class="rp-probe-btn-title">4번 (뒷면 · 뒤집기+180°)</span>
                            <span class="rp-probe-btn-sub">앞면 아래 + 180° 회전 (역순)</span>
                        </button>
                    </div>
                </div>

                <div id="rpEvenDuplexOrderBox" class="rp-odd-duplex-box rp-hidden" style="margin-top: 0; padding-top: 0; border-top: none;">
                    <div class="rp-probe-select-title" style="color: #1d4ed8;">
                        🧩 짝수 쪽 1장 양면 테스트 결과 선택 (1번·3번 도장 숫자 확인)
                    </div>
                    <div class="rp-probe-grid">
                        <button type="button" id="rpEvenModeNormal" class="rp-probe-btn" onclick="ReversePrintEngine.selectEvenDuplexOrder('normal')">
                            <span class="rp-probe-btn-title">정상 (1 → 2)</span>
                            <span class="rp-probe-btn-sub">1번에 [1], 3번에 [2] (정순 조립)</span>
                        </button>
                        <button type="button" id="rpEvenModeSwap" class="rp-probe-btn" onclick="ReversePrintEngine.selectEvenDuplexOrder('swap_skip')">
                            <span class="rp-probe-btn-title">1·2면 반전 (2, 1, 4, 3)</span>
                            <span class="rp-probe-btn-sub">1번에 [2], 3번에 [1] (짝수 우선 반전)</span>
                        </button>
                    </div>
                </div>

                <div id="rpOddDuplexOrderBox" class="rp-odd-duplex-box rp-hidden" style="margin-top: 0; padding-top: 0; border-top: none;">
                    <div class="rp-probe-select-title" style="color: #9a3412;">
                        🧩 홀수 쪽 2장 양면 테스트 결과 선택 (1번·3번·5번 도장 숫자 확인)
                    </div>
                    <div class="rp-odd-duplex-grid">
                        <button type="button" id="rpOddModeNormal" class="rp-probe-btn" onclick="ReversePrintEngine.selectOddDuplexOrder('normal')">
                            <span class="rp-probe-btn-title">정상 (1 → 2 → 3)</span>
                            <span class="rp-probe-btn-sub">1번에 [1], 3번에 [2], 5번에 [3]</span>
                        </button>
                        <button type="button" id="rpOddModeSwapSkip" class="rp-probe-btn" onclick="ReversePrintEngine.selectOddDuplexOrder('swap_skip')">
                            <span class="rp-probe-btn-title">1·2면 반전 + 5번 정상 (2, 1, 3)</span>
                            <span class="rp-probe-btn-sub">1번에 [2], 3번에 [1], 5번에 [3]</span>
                        </button>
                        <button type="button" id="rpOddModeSwapForce" class="rp-probe-btn" onclick="ReversePrintEngine.selectOddDuplexOrder('swap_force')">
                            <span class="rp-probe-btn-title">1·2면 반전 + 5번 뒷면 찍힘</span>
                            <span class="rp-probe-btn-sub">1번에 [2], 3번에 [1], 5번 뒷면에 [3]</span>
                        </button>
                    </div>
                </div>

                <div id="rpOrderPreview" class="rp-order-preview">
                    도장이 찍힌 번호(1~4번)를 선택하면 학생 인쇄 순서가 자동으로 맞춰집니다.
                </div>
                <label class="rp-order-override">
                    <input type="checkbox" id="rpReverseOrderCheck" onchange="ReversePrintEngine.toggleReverseOrder(this.checked)">
                    <span>하단 급지 등 프린터 특성에 따라 인쇄 순서 수동 반전 (마지막 학생부터)</span>
                </label>
            </div>

            <div class="rp-driver-notice">
                🖨️ <strong>인쇄 창 확인 안내:</strong> 브라우저 인쇄 창이 열리면 <b>[설정 더보기]</b>에서 <b>단면 인쇄 / 양면 인쇄</b> 설정이 실제 시험지 형태와 맞는지 꼭 확인한 뒤 인쇄를 눌러주세요.
            </div>
        </div>
        <div class="rp-modal-footer">
            <button type="button" id="btnRpStage3Back" class="btn-rp-ghost" onclick="ReversePrintEngine.goBackFromStage3()">
                이전 단계
            </button>
            <button type="button" id="btnRpProceedFinal" class="btn-rp-primary" style="background: #2563eb;" disabled onclick="ReversePrintEngine.proceedToFinalPrint()">
                <span>🚀</span> 본 인쇄 (<span id="rpStudentCountStage3">0</span>장) 시작 ➔
            </button>
        </div>
    </div>

    <!-- ======================================================================
         양면 넘김 선택 모달 (Duplex Orientation Modal)
         - 2페이지 양면 시험지일 때 긴변/짧은변 하드웨어 참사 방지
         ====================================================================== -->
    <div id="rpCardDuplex" class="rp-modal-container rp-hidden" style="border: 2px solid #3b82f6; max-width: 680px;">
        <div class="rp-modal-header" style="background: #eff6ff; border-bottom: 1px solid #bfdbfe;">
            <h3 class="rp-modal-title" style="color: #1d4ed8;">
                <span>📖</span> 시험지 인쇄 형태 선택 (양면 인쇄 vs 단면 낱장)
            </h3>
            <button type="button" class="rp-modal-close" onclick="ReversePrintEngine.closeModal()" title="닫기">&times;</button>
        </div>
        <div class="rp-modal-body">
            <p style="font-size: 14px; color: #334155; margin-top: 0; line-height: 1.55;">
                학생 시험지가 <strong>양면 인쇄</strong>인지 <strong>낱장 단면 인쇄</strong>인지 선택해 주세요.<br>
                <strong>※ 실제 프린터의 단면/양면 동작은 브라우저 인쇄 창 설정을 따릅니다.</strong>
            </p>

            <div class="rp-duplex-grid">
                <!-- 옵션 1: 양면 책자형 -->
                <div id="rpDuplexBook" class="rp-duplex-card selected" onclick="ReversePrintEngine.selectDuplexMode('book')">
                    <div class="rp-duplex-icon">📖</div>
                    <div class="rp-duplex-title">양면 · 책자형 (좌우)</div>
                    <div class="rp-duplex-sub">앞뒤로 인쇄되고 옆으로 넘기는 시험지</div>
                    <span class="rp-duplex-badge badge-book">정방향 · 0°</span>
                </div>

                <!-- 옵션 2: 양면 상철형 -->
                <div id="rpDuplexFlip" class="rp-duplex-card" onclick="ReversePrintEngine.selectDuplexMode('flip')">
                    <div class="rp-duplex-icon">🗓️</div>
                    <div class="rp-duplex-title">양면 · 상철형 (위아래)</div>
                    <div class="rp-duplex-sub">앞뒤로 인쇄되고 위로 넘기는 시험지</div>
                    <span class="rp-duplex-badge badge-flip">짝수 쪽 180°</span>
                </div>

                <!-- 옵션 3: 단면 낱장 분리 -->
                <div id="rpDuplexSingle" class="rp-duplex-card" onclick="ReversePrintEngine.selectDuplexMode('single')">
                    <div class="rp-duplex-icon">📄</div>
                    <div class="rp-duplex-title">단면 · 낱장 분리</div>
                    <div class="rp-duplex-sub">각 쪽이 별도 종이(낱장)로 인쇄된 시험지</div>
                    <span class="rp-duplex-badge badge-single">뒤집기 시 역순 조립</span>
                </div>
            </div>

            <div id="rpDuplexDynamicHint" class="rp-driver-notice" style="margin-top: 10px;">
                🖨️ <strong>확인 안내:</strong> 인쇄 창이 열리면 <b>[설정 더보기]</b>에서 양면 시험지는 <b>양면 인쇄(긴변 넘김)</b>, 단면 낱장 시험지는 <b>단면 인쇄</b>가 선택되어 있는지 확인하세요.
            </div>
        </div>
        <div class="rp-modal-footer">
            <button type="button" class="btn-rp-ghost" onclick="ReversePrintEngine.backFromDuplex()">
                뒤로
            </button>
            <button type="button" class="btn-rp-primary" style="background: #2563eb;" onclick="ReversePrintEngine.startOverprintExecution()">
                <span>🖨️</span> 최종 역인쇄 실행
            </button>
        </div>
    </div>

    <!-- ======================================================================
         비상 복구 모달: 합성 재인쇄 (Zero-Loss Synthetic Reprint)
         ====================================================================== -->
    <div id="rpCardRecovery" class="rp-modal-container rp-hidden" style="border: 2px solid #dc2626;">
        <div class="rp-modal-header" style="background: #fef2f2; border-bottom: 1px solid #fecaca;">
            <h3 class="rp-modal-title" style="color: #991b1b;">
                <span>🆘</span> 비상 복구: 시험지 원본 + 채점 결과 완전 합성 재인쇄
            </h3>
            <button type="button" class="rp-modal-close" onclick="ReversePrintEngine.closeModal()" title="닫기">&times;</button>
        </div>
        <div class="rp-modal-body">
            <div class="rp-danger-banner" style="background: #fff5f5;">
                <div style="font-weight: 700; color: #991b1b; margin-bottom: 6px;">
                    시험지가 반대로 인쇄되었거나 심하게 오염/훼손되었을 때 사용하는 최후의 안전망입니다.
                </div>
                <div style="font-size: 13.5px; color: #7f1d1d;">
                    프린터에 <strong>[새 A4 백지]</strong>를 넣고 출력하면, 학생의 손글씨 원본 스캔본과 빨간색 채점 결과가 통째로 1장의 완제품 컬러 시험지로 합성되어 새 종이에 출력됩니다.
                </div>
            </div>

            <div style="margin: 16px 0;">
                <label style="display: block; font-weight: 700; font-size: 14px; margin-bottom: 8px;">출력 대상 학생 선택:</label>
                <select id="rpRecoveryStudentSelect" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid #cbd5e1; font-size: 14px;">
                    <option value="all">전체 학생 일괄 복구 재인쇄</option>
                </select>
            </div>
        </div>
        <div class="rp-modal-footer">
            <button type="button" class="btn-rp-ghost" onclick="ReversePrintEngine.closeModal()">
                닫기
            </button>
            <button type="button" class="btn-rp-primary" style="background: #dc2626;" onclick="ReversePrintEngine.executeSyntheticReprint()">
                <span>📄</span> 백지에 합성 복구 인쇄 시작
            </button>
        </div>
    </div>

    <!-- ======================================================================
         진행 중 로딩 / 프로그레스 카드
         ====================================================================== -->
    <div id="rpCardLoading" class="rp-modal-container rp-hidden" style="max-width: 440px; text-align: center; padding: 32px 24px;">
        <div style="font-size: 42px; margin-bottom: 12px;">⚙️</div>
        <h4 id="rpLoadingTitle" style="font-size: 17px; font-weight: 800; color: #0f172a; margin: 0 0 8px 0;">
            투명 오버레이 PDF 생성 중...
        </h4>
        <div id="rpLoadingDesc" style="font-size: 13.5px; color: #64748b; line-height: 1.5;">
            학생들의 채점 기호와 점수를 정밀 좌표에 렌더링하고 있습니다.
        </div>
        <div class="rp-progress-bar">
            <div id="rpProgressFill" class="rp-progress-fill"></div>
        </div>
        <div id="rpProgressPercent" style="font-size: 12.5px; color: #64748b; margin-top: 8px; font-weight: 700;">
            0%
        </div>
    </div>

</div>

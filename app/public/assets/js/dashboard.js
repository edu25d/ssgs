/**
 * public/assets/js/dashboard.js
 * 교사 메인 대시보드 클라이언트 스크립트 (반응형 & 스마트 학생 명단 등록기 포함)
 */

// --- [데모 모드 가드] ---
function isDemoMode() {
    return typeof IS_DEMO_MODE !== 'undefined' && IS_DEMO_MODE === true;
}

function blockDemoAction(featureName) {
    if (!isDemoMode()) return false;
    alert(`데모 버전에서는 [${featureName}] 기능이 작동하지 않습니다.`);
    return true;
}

function handleDemoRestrictedLink(event, featureName) {
    if (blockDemoAction(featureName)) {
        if (event) event.preventDefault();
        return false;
    }
    return true;
}

function handleAssignSubmit(event) {
    if (event) event.preventDefault();
    if (blockDemoAction('새 평가 배정')) {
        return false;
    }

    const form = event ? event.target : document.querySelector('form[action="/api/templates/assign.php"]');
    if (!form) return false;

    const templateId = form.querySelector('#assignTemplateSelect')?.value || '';
    const checkedClasses = form.querySelectorAll('.class-checkbox:checked');
    if (!templateId || checkedClasses.length === 0) {
        alert('평가지 템플릿과 1개 이상의 학급을 선택해주세요.');
        return false;
    }

    const submitBtn = form.querySelector('button[type="submit"]');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.dataset.origText = submitBtn.textContent;
        submitBtn.textContent = '배정 중...';
    }

    const classIds = Array.from(checkedClasses).map(el => parseInt(el.value, 10)).filter(id => id > 0);
    fetch('/api/templates/assign.php', {
        method: 'POST',
        headers: {
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify({
            template_id: parseInt(templateId, 10),
            class_ids: classIds
        })
    })
    .then(async res => {
        const rawText = await res.text();
        let data = null;
        try {
            data = JSON.parse(rawText);
        } catch (e) {
            throw new Error(`HTTP ${res.status}: 응답 형식 오류`);
        }
        if (!res.ok) {
            throw new Error((data && (data.error || data.message)) || `HTTP ${res.status}`);
        }
        return data;
    })
    .then(data => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = submitBtn.dataset.origText || '평가 시작';
        }
        if (data && data.success) {
            form.reset();
            if (typeof updateSelectLabel === 'function') updateSelectLabel();
            if (typeof onTemplateSelectChange === 'function') onTemplateSelectChange('');
            showToast('✅ ' + (data.message || '평가가 배정되었습니다.'));
            safeReloadIfIdle('✅ 평가가 배정되었습니다. 진행 중인 보관 작업이 끝나면 목록이 자동 갱신됩니다.');
        } else {
            alert('❌ 배정 실패: ' + ((data && (data.error || data.message)) || '오류가 발생했습니다.'));
        }
    })
    .catch((err) => {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = submitBtn.dataset.origText || '평가 시작';
        }
        const detail = err && err.message ? `\n(${err.message})` : '';
        alert('평가 배정 중 서버 통신 오류가 발생했습니다.' + detail);
    });

    return false;
}

// --- [토스트 및 클립보드 복사] ---
function showToast(message) {
    const toast = document.getElementById('toast');
    if (!toast) return;
    toast.textContent = message;
    toast.className = "show";
    setTimeout(() => {
        toast.className = toast.className.replace("show", "");
    }, 2500);
}

function copyToClipboard(text, label) {
    navigator.clipboard.writeText(text).then(() => {
        showToast(`${label}이(가) 복사되었습니다.`);
    }).catch(err => {
        console.error('복사 실패:', err);
        showToast('복사에 실패했습니다.');
    });
}
/* Kiosk Management Modal & Password UI */
var currentKioskClassId = null;
var currentKioskClassName = '';
var currentTeacherUsername = '';
var currentHasKioskPassword = false;
var kioskModified = false;

function updateKioskPasswordUI(hasPassword) {
    currentHasKioskPassword = Boolean(hasPassword);
    var badge = document.getElementById('kioskPasswordStatusBadge');
    var displayArea = document.getElementById('kioskPasswordDisplayArea');
    var inputArea = document.getElementById('kioskPasswordInputArea');
    var pwInput = document.getElementById('kioskClassPasswordInput');
    var cancelBtn = document.getElementById('kioskPasswordCancelBtn');
    var notice = document.getElementById('kioskPasswordNotice');

    if (pwInput) pwInput.value = '';
    if (notice) notice.style.display = 'none';

    if (currentHasKioskPassword) {
        if (badge) {
            badge.innerText = '\uB4F1\uB85D\uB428 \uD83D\uDD12';
            badge.style.background = '#dcfce7';
            badge.style.color = '#15803d';
            badge.style.border = '1px solid #86efac';
        }
        if (displayArea) displayArea.style.display = 'flex';
        if (inputArea) inputArea.style.display = 'none';
        if (cancelBtn) cancelBtn.style.display = 'none';
    } else {
        if (badge) {
            badge.innerText = '\uBBF8\uC124\uC815 \u26A0\uFE0F';
            badge.style.background = '#fef3c7';
            badge.style.color = '#b45309';
            badge.style.border = '1px solid #fcd34d';
        }
        if (displayArea) displayArea.style.display = 'none';
        if (inputArea) inputArea.style.display = 'flex';
        if (cancelBtn) cancelBtn.style.display = 'none';
        if (pwInput) pwInput.placeholder = '\uD0A4\uC624\uC2A4\uD06C \uBE44\uBC00\uBC88\uD638\uB97C \uC124\uC815\uD574\uC8FC\uC138\uC694 (4\uC790\uB9AC \uC774\uC0C1)';
    }
}

function showKioskPasswordChangeForm() {
    var displayArea = document.getElementById('kioskPasswordDisplayArea');
    var inputArea = document.getElementById('kioskPasswordInputArea');
    var cancelBtn = document.getElementById('kioskPasswordCancelBtn');
    var pwInput = document.getElementById('kioskClassPasswordInput');

    if (displayArea) displayArea.style.display = 'none';
    if (inputArea) inputArea.style.display = 'flex';
    if (cancelBtn) cancelBtn.style.display = 'inline-block';
    if (pwInput) {
        pwInput.value = '';
        pwInput.placeholder = '\uBCC0\uACBD\uD560 \uC0C8 \uBE44\uBC00\uBC88\uD638 \uC785\uB825 (4\uC790\uB9AC \uC774\uC0C1)';
        pwInput.focus();
    }
}

function cancelKioskPasswordChange() {
    updateKioskPasswordUI(currentHasKioskPassword);
}

function highlightKioskPasswordInput(message) {
    var box = document.getElementById('kioskPasswordBox');
    var pwInput = document.getElementById('kioskClassPasswordInput');
    var notice = document.getElementById('kioskPasswordNotice');

    showKioskPasswordChangeForm();

    if (notice) {
        notice.innerText = message || '\u26A0\uFE0F \uD0A4\uC624\uC2A4\uD06C ID\uB97C \uBC1C\uAE09\uD558\uB824\uBA74 \uBA3C\uC800 \uC811\uC18D \uBE44\uBC00\uBC88\uD638\uB97C \uC124\uC815\uD574 \uC8FC\uC138\uC694.';
        notice.style.display = 'block';
    }

    if (box) {
        box.classList.remove('kiosk-shake-highlight');
        void box.offsetWidth;
        box.classList.add('kiosk-shake-highlight');
        setTimeout(function() { box.classList.remove('kiosk-shake-highlight'); }, 1200);
    }

    if (pwInput) {
        pwInput.focus();
    }
}

function updateClassCardKioskDOM(classId, accounts) {
    var gridEl = document.getElementById('kioskListGrid_' + classId);
    var btnEl = document.getElementById('kioskCardBtn_' + classId);
    if (!gridEl) return;

    if (!accounts || accounts.length === 0) {
        gridEl.innerHTML = '<div class="kiosk-empty-msg">\uB4F1\uB85D\uB41C \uC785\uB825\uAE30 \uC5C6\uC74C</div>';
        if (btnEl) btnEl.innerText = '+ \uC785\uB825\uAE30 ID \uB4F1\uB85D';
    } else {
        var html = '';
        for (var i = 0; i < accounts.length; i++) {
            html += '<div class="kiosk-chip">' + escapeHtml(accounts[i].kiosk_id) + '</div>';
        }
        gridEl.innerHTML = html;
        if (btnEl) btnEl.innerText = '\u2699\uFE0F \uC785\uB825\uAE30 ID \uAD00\uB9AC';
    }
}

function loadKioskAccounts(classId) {
    var container = document.getElementById('kioskListContainer');
    if (!container) return;
    container.innerHTML = '<p style="text-align:center; padding:15px; color:#64748b;">\uBD88\uB7EC\uC624\uB294 \uC911...</p>';

    fetch('/api/classes/get_kiosk_accounts.php?class_id=' + classId)
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (data.success) {
                updateKioskPasswordUI(data.has_password);
                updateClassCardKioskDOM(classId, data.accounts || []);

                if (!data.accounts || data.accounts.length === 0) {
                    container.innerHTML = '<p style="text-align:center; color:#94a3b8; font-size:0.88rem; padding:15px 0;">\uBC1C\uAE09\uB41C \uD0A4\uC624\uC2A4\uD06C ID\uAC00 \uC5C6\uC2B5\uB2C8\uB2E4.<br>\uC544\uB798 <b>[+ \uC0C8 ID \uBC1C\uAE09]</b>\uC744 \uB20C\uB7EC \uC0DD\uC131\uD558\uC138\uC694.</p>';
                    return;
                }

                var html = '<ul style="list-style:none; margin:0; padding:0;">';
                for (var i = 0; i < data.accounts.length; i++) {
                    var acc = data.accounts[i];
                    html += '<li style="display:flex; align-items:center; justify-content:space-between; padding:7px 4px; border-bottom:1px solid #f1f5f9;">' +
                                '<span style="font-family:monospace; font-weight:700; color:#0f172a; font-size:0.97rem; letter-spacing:0.02em;">' + escapeHtml(acc.kiosk_id) + '</span>' +
                                '<button type="button" class="btn btn-sm btn-danger" onclick="deleteKioskAccount(' + acc.id + ', ' + classId + ', \'' + currentTeacherUsername + '\')" style="padding:3px 10px; font-size:0.78rem;">\uC0AD\uC81C</button>' +
                            '</li>';
                }
                html += '</ul>';
                container.innerHTML = html;
            } else {
                container.innerHTML = '<p style="color:red; text-align:center; padding:10px;">\uC624\uB958: ' + (data.error || '\uC815\uBCF4\uB97C \uBD88\uB7EC\uC62C \uC218 \uC5C6\uC2B5\uB2C8\uB2E4.') + '</p>';
            }
        })
        .catch(function(err) {
            console.error(err);
            container.innerHTML = '<p style="color:red; text-align:center; padding:10px;">\uD1B5\uC2E0 \uC624\uB958\uAC00 \uBC1C\uC0DD\uD588\uC2B5\uB2C8\uB2E4.</p>';
        });
}

function openKioskEditModal(classId, className, teacherUsername) {
    currentKioskClassId = classId;
    if (className) currentKioskClassName = className;
    if (teacherUsername) currentTeacherUsername = teacherUsername;
    kioskModified = false;

    var titleEl = document.getElementById('kioskModalTitle');
    if (titleEl) titleEl.innerText = (currentKioskClassName || '\uD559\uAE09') + ' - \uD0A4\uC624\uC2A4\uD06C \uAD00\uB9AC';

    var badge = document.getElementById('kioskPasswordStatusBadge');
    if (badge) {
        badge.innerText = '\uD655\uC778 \uC911...';
        badge.style.background = '#e2e8f0';
        badge.style.color = '#475569';
        badge.style.border = 'none';
    }

    var addBtn = document.getElementById('kioskAddBtn');
    if (addBtn) {
        addBtn.onclick = function() { createKioskAccount(classId); };
    }

    document.getElementById('kioskEditModal').style.display = 'flex';
    loadKioskAccounts(classId);
}

function closeKioskModal() {
    closeModal('kioskEditModal');
    if (kioskModified) {
        safeReloadIfIdle('키오스크 설정이 저장되었습니다. 진행 중인 보관 작업이 끝나면 자동 갱신됩니다.');
    }
}

function saveKioskClassPassword() {
    if (blockDemoAction('키오스크 비밀번호 설정')) return;
    if (!currentKioskClassId) return;

    var pwInput = document.getElementById('kioskClassPasswordInput');
    var pw = pwInput ? pwInput.value.trim() : '';

    if (!pw || pw.length < 4) {
        highlightKioskPasswordInput('\uBE44\uBC00\uBC88\uD638\uB97C 4\uC790\uB9AC \uC774\uC0C1 \uC785\uB825\uD574 \uC8FC\uC138\uC694.');
        return;
    }

    var formData = new URLSearchParams();
    formData.append('class_id', currentKioskClassId);
    formData.append('password', pw);

    fetch('/api/classes/set_kiosk_password.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData.toString()
    })
    .then(async function(res) {
        var text = await res.text();
        try {
            return JSON.parse(text);
        } catch(e) {
            console.error('Non-JSON response:', text);
            throw new Error('\uC11C\uBC84 \uC751\uB2F5 \uC624\uB958: ' + text.substring(0, 100));
        }
    })
    .then(function(data) {
        if (data.success) {
            showToast('\uD559\uAE09 \uD0A4\uC624\uC2A4\uD06C \uBE44\uBC00\uBC88\uD638\uAC00 \uC800\uC7A5\uB418\uC5C8\uC2B5\uB2C8\uB2E4.');
            updateKioskPasswordUI(true);
            kioskModified = true;
        } else {
            alert('\uC624\uB958: ' + (data.error || data.message || '\uC800\uC7A5 \uC2E4\uD328'));
        }
    })
    .catch(function(err) {
        console.error(err);
        alert(err.message || '\uD1B5\uC2E0 \uC624\uB958\uAC00 \uBC1C\uC0DD\uD588\uC2B5\uB2C8\uB2E4.');
    });
}

function deleteKioskAccount(accountId, classId, teacherUsername) {
    if (blockDemoAction('키오스크 ID 삭제')) return;
    if (!confirm('\uC774 \uD0A4\uC624\uC2A4\uD06C \uACC4\uC815\uC744 \uC0AD\uC81C\uD558\uC2DC\uACA0\uC2B5\uB2C8\uAE4C?')) return;

    var formData = new URLSearchParams();
    formData.append('account_id', accountId);

    fetch('/api/classes/delete_kiosk_account.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData.toString()
    })
    .then(async function(res) {
        var text = await res.text();
        try {
            return JSON.parse(text);
        } catch(e) {
            console.error('Non-JSON response:', text);
            throw new Error('\uC11C\uBC84 \uC751\uB2F5 \uC624\uB958: ' + text.substring(0, 100));
        }
    })
    .then(function(data) {
        if (data.success) {
            showToast('\uC0AD\uC81C\uB418\uC5C8\uC2B5\uB2C8\uB2E4.');
            kioskModified = true;
            loadKioskAccounts(classId);
        } else {
            alert('\uC624\uB958: ' + (data.error || data.message || '\uC0AD\uC81C \uC2E4\uD328'));
        }
    })
    .catch(function(err) {
        console.error(err);
        alert(err.message || '\uD1B5\uC2E0 \uC624\uB958\uAC00 \uBC1C\uC0DD\uD588\uC2B5\uB2C8\uB2E4.');
    });
}

function createKioskAccount(classId) {
    if (blockDemoAction('키오스크 ID 발급')) return;
    if (!currentHasKioskPassword) {
        highlightKioskPasswordInput('\u26A0\uFE0F \uD0A4\uC624\uC2A4\uD06C ID\uB97C \uBC1C\uAE09\uD558\uB824\uBA74 \uBA3C\uC800 \uC811\uC18D \uBE44\uBC00\uBC88\uD638\uB97C \uC124\uC815\uD574 \uC8FC\uC138\uC694.');
        return;
    }

    var formData = new URLSearchParams();
    formData.append('class_id', classId);

    fetch('/api/classes/create_kiosk_account.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData.toString()
    })
    .then(async function(res) {
        var text = await res.text();
        try {
            return JSON.parse(text);
        } catch(e) {
            console.error('Non-JSON response from server:', text);
            throw new Error('\uC11C\uBC84 \uC751\uB2F5 \uC624\uB958 (HTML): ' + text.substring(0, 120));
        }
    })
    .then(function(data) {
        if (data.success) {
            var issuedId = data.kiosk_id || (data.data && data.data.kiosk_id) || '';
            showToast('\uD0A4\uC624\uC2A4\uD06C ID\uAC00 \uBC1C\uAE09\uB418\uC5C8\uC2B5\uB2C8\uB2E4: ' + issuedId);
            kioskModified = true;
            loadKioskAccounts(classId);
        } else {
            alert('\uC624\uB958: ' + (data.error || data.message || '\uACC4\uC815 \uBC1C\uAE09 \uC2E4\uD328'));
        }
    })
    .catch(function(err) {
        console.error(err);
        alert(err.message || '\uD1B5\uC2E0 \uC624\uB958\uAC00 \uBC1C\uC0DD\uD588\uC2B5\uB2C8\uB2E4.');
    });
}
function openModal(id) {
    const modal = document.getElementById(id);
    if (modal) modal.style.display = 'flex';
}

let isCreatingClass = false;

function openAddModal() {
    if (blockDemoAction('새 학급 추가')) return;
    const input = document.getElementById('classNamesInput');
    if (input) input.value = '';
    const modal = document.getElementById('addClassModal');
    if (modal) modal.style.display = 'flex';
    if (input) input.focus();
}

function renderCreatingClassPlaceholders(names) {
    // 1. 모바일 탭에서 학급 탭이 비활성 상태면 활성화 전환
    const classBtn = document.querySelector('.segment-tab-btn[onclick*="classes"]');
    if (typeof switchMobileTab === 'function') {
        switchMobileTab('classes', classBtn);
    }

    // 2. 등록된 학급 없음 안내 박스가 있으면 숨김
    const emptyNotice = document.getElementById('emptyClassNotice');
    if (emptyNotice) {
        emptyNotice.style.display = 'none';
    }

    // 3. 학급 카드 그리드 컨테이너 확인 및 노출
    let grid = document.getElementById('classGridContainer');
    if (!grid) {
        grid = document.createElement('div');
        grid.className = 'class-grid';
        grid.id = 'classGridContainer';
        const section = document.getElementById('tabSectionClasses');
        if (section) section.appendChild(grid);
    }
    grid.style.display = 'flex';

    // 4. 입력된 각 학급명마다 진행 스켈레톤 카드 동적 추가
    names.forEach(name => {
        const card = document.createElement('div');
        card.className = 'class-card-creating';
        card.innerHTML = `
            <div class="creating-spinner"></div>
            <div class="creating-name">${escapeHtml(name)}</div>
            <div class="creating-desc">구글 드라이브 연동 중...</div>
        `;
        grid.appendChild(card);
    });

    // 5. 학급 관리 영역으로 부드럽게 스크롤 이동
    const section = document.getElementById('tabSectionClasses');
    if (section) {
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

async function handleCreateClassSubmit(e) {
    if (e) e.preventDefault();

    if (isCreatingClass) {
        alert('이미 학급 생성이 진행 중입니다. 잠시만 기다려 주세요.');
        return;
    }

    const input = document.getElementById('classNamesInput');
    const rawVal = (input ? input.value : '').trim();
    if (!rawVal) {
        alert('학급명을 입력해 주세요.');
        return;
    }

    const names = rawVal.split(',').map(s => s.trim()).filter(Boolean);
    if (names.length === 0) {
        alert('유효한 학급명을 입력해 주세요.');
        return;
    }

    isCreatingClass = true;
    const submitBtn = document.getElementById('btnSubmitCreateClass');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerText = '요청 중...';
    }

    // 1. 모달 즉시 닫기
    closeModal('addClassModal');

    // 2. 인풋 초기화
    if (input) input.value = '';

    // 3. 대시보드 화면에 스켈레톤 진행 카드 즉시 렌더링
    renderCreatingClassPlaceholders(names);

    // 4. 백그라운드 비동기 요청 전송
    try {
        const response = await fetch('/api/classes/create.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ class_names: rawVal })
        });

        let data = null;
        try {
            data = await response.json();
        } catch (parseErr) {
            console.error('응답 파싱 오류:', parseErr);
        }

        if (data && data.success) {
            showToast('학급이 성공적으로 생성되었습니다.');
            setTimeout(() => {
                safeReloadIfIdle('학급이 생성되었습니다. 진행 중인 보관 작업이 끝나면 자동 갱신됩니다.');
            }, 600);
        } else {
            const errMsg = (data && (data.error || data.message))
                ? (data.error || data.message)
                : '학급 생성 중 오류가 발생했습니다.';
            alert(errMsg);
            safeReloadIfIdle();
        }
    } catch (err) {
        console.error('학급 생성 에러:', err);
        alert('학급 생성 중 통신 오류가 발생했습니다. 페이지를 새로고침하여 상태를 확인해 주세요.');
        safeReloadIfIdle();
    } finally {
        isCreatingClass = false;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerText = '생성하기';
        }
    }
}

function openSingleEditModal(classId, className) {
    if (blockDemoAction('학급 수정/삭제')) return;
    document.getElementById('editClassId').value = classId;
    document.getElementById('editClassName').value = className;
    document.getElementById('editClassModal').style.display = 'flex';
}

function closeModal(id) {
    const modal = document.getElementById(id);
    if (modal) modal.style.display = 'none';
}

async function deleteClass() {
    const classId = document.getElementById('editClassId').value;
    const className = document.getElementById('editClassName').value;
    if (!classId) return;

    const confirmMsg = `[${className}] 학급을 정말로 삭제하시겠습니까?\n\n` +
        `※ 학급에 속한 모든 학생 및 시험 데이터가 비활성화됩니다.\n` +
        `※ 구글 드라이브의 기존 학급 폴더는 데이터 보존을 위해 '[삭제됨]' 상태로 안전하게 보관됩니다.`;

    if (!confirm(confirmMsg)) {
        return;
    }

    try {
        const res = await fetch('/api/classes/delete.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ class_id: classId })
        });
        const data = await res.json();
        if (data.success) {
            closeModal('editClassModal');
            showToast(data.message || '학급이 삭제되었습니다.');
            setTimeout(() => {
                safeReloadIfIdle('학급이 삭제되었습니다. 진행 중인 보관 작업이 끝나면 자동 갱신됩니다.');
            }, 400);
        } else {
            alert('삭제 오류: ' + (data.error || data.message || '알 수 없는 오류가 발생했습니다.'));
        }
    } catch (err) {
        console.error('학급 삭제 에러:', err);
        alert('서버 통신 오류가 발생했습니다.');
    }
}

// --- [구글 드라이브 폴더 선택 모달] ---
function openFolderModal() {
    const select = document.getElementById('folderSelect');
    select.innerHTML = '<option value="">폴더 목록을 불러오는 중...</option>';
    document.getElementById('folderModal').style.display = 'flex';

    fetch('/api/google/get_folders.php')
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                select.innerHTML = '<option value="">-- 이동할 폴더를 선택하세요 --</option>';
                data.folders.forEach(f => {
                    const opt = document.createElement('option');
                    opt.value = f.id;
                    opt.textContent = `📁 ${f.name}`;
                    opt.dataset.name = f.name;
                    select.appendChild(opt);
                });
            } else {
                select.innerHTML = `<option value="">오류: ${data.error || '폴더 목록 로드 실패'}</option>`;
            }
        })
        .catch(() => {
            select.innerHTML = '<option value="">통신 오류 발생</option>';
        });
}

const folderSelectEl = document.getElementById('folderSelect');
if (folderSelectEl) {
    folderSelectEl.addEventListener('change', function() {
        const selected = this.options[this.selectedIndex];
        const nameInput = document.getElementById('newFolderName');
        if (nameInput) nameInput.value = selected.dataset.name || '';
    });
}

// --- [복수 학급 선택 드롭다운] ---
function toggleClassDropdown() {
    const el = document.getElementById('classDropdown');
    if (el) el.classList.toggle('show');
}

window.addEventListener('click', function(e) {
    const container = document.querySelector('.multi-select-container');
    const dropdown = document.getElementById('classDropdown');
    if (container && dropdown && !container.contains(e.target)) {
        dropdown.classList.remove('show');
    }
});

function toggleAllClasses(master) {
    const checkboxes = document.querySelectorAll('.class-checkbox');
    checkboxes.forEach(cb => cb.checked = master.checked);
    updateSelectLabel();
}

function updateSelectLabel() {
    const checked = document.querySelectorAll('.class-checkbox:checked');
    const total = document.querySelectorAll('.class-checkbox').length;
    const label = document.getElementById('selectLabel');
    const master = document.getElementById('selectAllClasses');

    if (checked.length === 0) {
        if (label) label.innerText = '-- 학급 선택 --';
        if (master) { master.checked = false; master.indeterminate = false; }
    } else if (checked.length === total) {
        if (label) label.innerText = `전체 학급 (${checked.length}개)`;
        if (master) { master.checked = true; master.indeterminate = false; }
    } else {
        if (label) label.innerText = `${checked.length}개 학급 선택됨`;
        if (master) { master.checked = false; master.indeterminate = true; }
    }
}

// --- [카드 단위 비차단 진행 잠금 UI (보관·복원·삭제)] ---
const inFlightAssignTasks = new Map(); // assignId -> label
let pendingReloadAfterTasks = false;

function safeReloadIfIdle(pendingNotice) {
    if (inFlightAssignTasks.size > 0) {
        pendingReloadAfterTasks = true;
        if (pendingNotice) showToast(pendingNotice);
        return false;
    }
    location.reload();
    return true;
}

window.addEventListener('beforeunload', (e) => {
    if (inFlightAssignTasks.size > 0) {
        e.preventDefault();
        e.returnValue = '';
    }
});

// 보관/복원 작업 중 내부 이동 링크 클릭 시 동기적으로 새 탭 열기 (로그아웃 링크 제외)
document.addEventListener('click', (e) => {
    if (inFlightAssignTasks.size === 0) return;
    if (e.defaultPrevented) return;
    const link = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!link) return;
    const href = (link.getAttribute('href') || '').trim();
    if (!href || href.startsWith('#') || href.startsWith('javascript:')) return;
    if (href.includes('logout.php')) return;
    if (link.target === '_blank') return;

    link.target = '_blank';
    link.rel = 'noopener noreferrer';
});

function setAssignCardBusy(assignId, isBusy, label = '처리 중...') {
    const idKey = String(assignId);
    const cards = document.querySelectorAll(`.d1-card[data-assign-id="${idKey}"], .m4-card[data-assign-id="${idKey}"]`);

    if (isBusy) {
        inFlightAssignTasks.set(idKey, label);
    } else {
        inFlightAssignTasks.delete(idKey);
        if (inFlightAssignTasks.size === 0 && pendingReloadAfterTasks) {
            pendingReloadAfterTasks = false;
            setTimeout(() => location.reload(), 450);
        }
    }

    cards.forEach(card => {
        card.classList.toggle('is-busy', isBusy);
        card.setAttribute('aria-busy', isBusy ? 'true' : 'false');

        const existingBanner = card.querySelector('.assign-busy-banner');
        if (isBusy) {
            if (existingBanner) {
                const textEl = existingBanner.querySelector('.assign-busy-text');
                if (textEl) textEl.textContent = label;
            } else {
                const banner = document.createElement('div');
                banner.className = 'assign-busy-banner';
                banner.innerHTML = `<span class="assign-busy-spinner" aria-hidden="true"></span><span class="assign-busy-text"></span>`;
                banner.querySelector('.assign-busy-text').textContent = label;
                const host = card.querySelector('.d1-title-wrap') || card.querySelector('.m4-title-group') || card.querySelector('.d1-body') || card;
                host.appendChild(banner);
            }
        } else if (existingBanner) {
            existingBanner.remove();
        }
    });
}

function updateAssignTabCounts() {
    const activeCount = document.querySelectorAll('#desktopAssignList .d1-card[data-tab="active"]').length;
    const archivedCount = document.querySelectorAll('#desktopAssignList .d1-card[data-tab="archived"]').length;
    const activeEl = document.getElementById('activeTabCount');
    const archivedEl = document.getElementById('archivedTabCount');
    if (activeEl) activeEl.textContent = String(activeCount);
    if (archivedEl) archivedEl.textContent = String(archivedCount);
}

function transitionAssignCardState(assignId, targetTab) {
    const idKey = String(assignId);
    const isArchived = (targetTab === 'archived');
    const cards = document.querySelectorAll(`.d1-card[data-assign-id="${idKey}"], .m4-card[data-assign-id="${idKey}"]`);

    cards.forEach(card => {
        card.dataset.tab = targetTab;
        card.classList.toggle('is-archived', isArchived);

        // 메뉴 버튼 전환 (보관하기 <-> 진행 중으로 복원)
        const menuItems = card.querySelectorAll('.d1-more-menu button.d1-menu-item:not(.is-danger)');
        menuItems.forEach(btn => {
            if (isArchived) {
                btn.textContent = '진행 중으로 복원';
                btn.setAttribute('onclick', `closeAllAssignMenus(); restoreData(${idKey})`);
            } else {
                btn.textContent = '보관하기';
                btn.setAttribute('onclick', `closeAllAssignMenus(); closeAssignment(${idKey})`);
            }
        });

        // 상태 뱃지 갱신
        const statusHost = card.querySelector('.d1-st-top') || card.querySelector('.m4-meta-row');
        if (statusHost) {
            const oldBadge = statusHost.querySelector('.d1-st-done, .d1-st-wait, .d1-st-muted');
            if (oldBadge) {
                const newBadge = document.createElement('span');
                if (isArchived) {
                    newBadge.className = 'd1-st-done';
                    newBadge.textContent = '보관됨';
                } else {
                    const pending = parseInt(card.dataset.pending || '0', 10);
                    const submitted = parseInt(card.dataset.submitted || '0', 10);
                    if (submitted === 0) {
                        newBadge.className = 'd1-st-muted';
                        newBadge.textContent = '제출 전';
                    } else if (pending > 0) {
                        newBadge.className = 'd1-st-wait';
                        newBadge.innerHTML = `검수 대기 <span id="pending-count-${idKey}">${pending}</span>`;
                    } else {
                        newBadge.className = 'd1-st-done';
                        newBadge.textContent = '검수 완료';
                    }
                }
                oldBadge.replaceWith(newBadge);
            }
        }

        // 수집 캡슐 비활성/활성 토글
        const capsule = card.querySelector('.d1-capsule');
        if (capsule) {
            capsule.classList.toggle('is-disabled', isArchived);
            if (isArchived) {
                capsule.innerHTML = `<span class="d1-seg is-dis">PDF</span><span class="d1-sep"></span><span class="d1-seg is-dis">촬영</span><span class="d1-sep"></span><span class="d1-seg is-dis">QR</span>`;
            } else {
                capsule.innerHTML = `<a href="/views/input/pdf.php?assign_id=${idKey}" class="d1-seg" onclick="return handleDemoRestrictedLink(event, 'PDF 일괄 등록')">PDF</a><span class="d1-sep"></span><a href="/views/input/bulk.php?assign_id=${idKey}" class="d1-seg" onclick="return handleBulkCaptureClick(event, ${idKey})">촬영</a>`;
            }
        }

        // 채점 검수 링크 비활성/활성 토글
        if (isArchived) {
            const reviewLink = card.querySelector('a[href*="/views/grading/review.php"]');
            if (reviewLink) {
                const disSpan = document.createElement('span');
                disSpan.className = reviewLink.classList.contains('m4-btn-flex') ? 'd1-pill is-dis m4-btn-flex' : 'd1-pill is-dis';
                disSpan.textContent = '채점 검수';
                reviewLink.replaceWith(disSpan);
            }
        } else {
            const firstDis = card.querySelector('.d1-stage-box:nth-of-type(2) .d1-pill.is-dis, .m4-action-pair .d1-pill.is-dis');
            if (firstDis) {
                const a = document.createElement('a');
                a.href = `/views/grading/review.php?assign_id=${idKey}`;
                a.className = firstDis.classList.contains('m4-btn-flex') ? 'd1-pill is-soft m4-btn-flex' : 'd1-pill is-soft';
                a.textContent = '채점 검수';
                firstDis.replaceWith(a);
            }
        }
    });

    updateAssignTabCounts();
    applyAssignListView();
}

function removeAssignCard(assignId) {
    const idKey = String(assignId);
    document.querySelectorAll(`.d1-card[data-assign-id="${idKey}"], .m4-card[data-assign-id="${idKey}"]`).forEach(el => el.remove());
    updateAssignTabCounts();
    applyAssignListView();
}

function showTaskLoadingOverlay(title, descList) {
    const existing = document.getElementById('taskLoadingOverlay');
    if (existing) existing.remove();

    const overlay = document.createElement('div');
    overlay.id = 'taskLoadingOverlay';
    overlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(15,23,42,0.75);backdrop-filter:blur(4px);z-index:99999;display:flex;align-items:center;justify-content:center;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;';

    const descHtml = descList.map((item, idx) => `
        <div id="loadingStep_${idx}" style="display:flex;align-items:center;gap:8px;margin-top:8px;font-size:14px;color:#94a3b8;">
            <span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:#38bdf8;"></span>
            <span>${item}</span>
        </div>
    `).join('');

    overlay.innerHTML = `
        <div style="background:#ffffff;border-radius:16px;padding:32px 36px;max-width:440px;width:90%;box-shadow:0 25px 50px -12px rgba(0,0,0,0.35);text-align:center;">
            <div style="width:48px;height:48px;border:4px solid #e2e8f0;border-top-color:#3b82f6;border-radius:50%;margin:0 auto 16px;animation:spinOverlay 0.9s linear infinite;"></div>
            <h3 style="margin:0 0 10px;font-size:18px;font-weight:700;color:#1e293b;">${title}</h3>
            <div style="text-align:left;background:#f8fafc;border-radius:10px;padding:12px 16px;border:1px solid #e2e8f0;">
                 ${descHtml}
            </div>
            <p style="margin:16px 0 0;font-size:13px;color:#64748b;">창을 닫거나 새로고침하지 마시고 잠시만 기다려주세요.</p>
        </div>
        <style>
            @keyframes spinOverlay { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        </style>
    `;
    document.body.appendChild(overlay);
}

function hideTaskLoadingOverlay() {
    const existing = document.getElementById('taskLoadingOverlay');
    if (existing) existing.remove();
}

function closeAssignment(assignId) {
    if (blockDemoAction('평가 보관')) return;
    if (inFlightAssignTasks.has(String(assignId))) return;

    const card = document.getElementById(`assign-row-${assignId}`) || document.getElementById(`mobile-assign-card-${assignId}`);
    const subCount = card ? parseInt(card.dataset.submitted || '0', 10) : 1;
    const title = card?.querySelector('.d1-title, .m4-title')?.textContent?.trim() || '이 평가';
    if (subCount === 0) {
        if (confirm(`'${title}'에 아직 제출된 답안이 없어 보관할 기록이 없습니다.\n\n대신 이 평가를 삭제할까요?`)) {
            deleteAssignment(assignId, title, true);
        }
        return;
    }

    const msg = "정말로 이 평가를 보관하시겠습니까?\n\n보관 시 모든 채점 결과가 구글 시트로 백업되며, 서버에 저장된 채점 데이터와 이미지 원본은 보안을 위해 완전 파기됩니다.";
    if (!confirm(msg)) return;

    setAssignCardBusy(assignId, true, '보관 및 백업 진행 중...');
    showToast('보관 및 구글 드라이브 백업을 시작했습니다. 다른 작업은 계속하실 수 있습니다.');

    fetch('/api/google/sync_sheet.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ assign_id: assignId })
    })
    .then(res => res.json())
    .then(data => {
        setAssignCardBusy(assignId, false);
        if (data.success) {
            transitionAssignCardState(assignId, 'archived');
            showToast(data.message || '보관함으로 이동되었습니다.');
        } else {
            const rawErr = String(data.message || data.error || '알 수 없는 오류가 발생했습니다.').replace(/^((보관|마감) 오류:\s*)+/, '');
            alert('❌ 보관 오류: ' + rawErr);
        }
    })
    .catch(err => {
        setAssignCardBusy(assignId, false);
        console.error(err);
        alert('서버와 통신하는 중 오류가 발생했습니다.');
    });
}

function showMissingImageRestoreModal(assignId, missingList, unmatchedList) {
    const existing = document.getElementById('missingRestoreModal');
    if (existing) existing.remove();

    const listHtml = missingList.map(m => {
        const pagesText = Array.isArray(m.missing_pages) && m.missing_pages.length > 0
            ? `${m.missing_pages.join(', ')}쪽 누락`
            : '원본 누락';
        return `<li style="margin:4px 0;"><b>${escapeHtml(m.name)}</b> <span style="color:var(--text-muted); font-size:0.84rem;">(${escapeHtml(pagesText)})</span></li>`;
    }).join('');

    const unmatchedHtml = Array.isArray(unmatchedList) && unmatchedList.length > 0
        ? `<div style="margin-top:10px; padding:8px 10px; background:#fef2f2; border:1px solid #fecaca; border-radius:8px; font-size:0.82rem; color:#991b1b;">
             학급 명단과 일치하지 않아 건너뛴 학생: ${unmatchedList.map(escapeHtml).join(', ')}
           </div>`
        : '';

    const modal = document.createElement('div');
    modal.id = 'missingRestoreModal';
    modal.className = 'modal';
    modal.style.display = 'flex';
    modal.innerHTML = `
        <div class="modal-content" style="max-width:480px; text-align:left;">
            <h3 style="margin:0 0 8px; font-size:1.1rem;">진행 중으로 복원됨 · 원본 이미지 일부 누락</h3>
            <p style="margin:0 0 10px; font-size:0.88rem; color:var(--text-muted); line-height:1.5;">
                아래 학생의 구글 드라이브 원본 이미지가 없어 크롭을 복원하지 못했습니다.<br>
                기존 시트 채점 기록(점수·정오답)은 <b>우선 유지</b>되어 검수판·정오표·역인쇄에서 바로 사용할 수 있으며, 시험지를 다시 입력해 덮어쓸 수도 있습니다.
            </p>
            <ul style="margin:0 0 12px; padding-left:20px; max-height:150px; overflow-y:auto; font-size:0.9rem; background:var(--gray-50); border:1px solid var(--border); border-radius:8px; padding-top:8px; padding-bottom:8px;">
                ${listHtml}
            </ul>
            ${unmatchedHtml}
            <div style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px 12px; font-size:0.82rem; color:#92400e; margin-bottom:14px; line-height:1.45;">
                <b>주의:</b> 아래 <b>[기록 비우고 미제출 처리]</b>를 선택한 뒤 시험지를 다시 입력하지 않고 평가를 다시 보관하면, 해당 학생의 기존 시트 채점 기록까지 사라집니다.
            </div>
            <div style="display:flex; gap:8px; justify-content:flex-end; flex-wrap:wrap;">
                <button type="button" id="btnDropMissingRecords" class="btn btn-sm" style="background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; font-weight:700;">기록 비우고 미제출 처리</button>
                <button type="button" id="btnKeepMissingRecords" class="btn btn-sm btn-primary" style="font-weight:700;">기존 기록 유지 (확인)</button>
            </div>
        </div>
    `;
    document.body.appendChild(modal);

    const closeSelf = () => modal.remove();
    modal.querySelector('#btnKeepMissingRecords').onclick = closeSelf;
    modal.addEventListener('click', (e) => {
        if (e.target === modal) closeSelf();
    });

    const dropBtn = modal.querySelector('#btnDropMissingRecords');
    dropBtn.onclick = () => {
        const studentIds = missingList.map(m => parseInt(m.student_id, 10)).filter(id => id > 0);
        if (studentIds.length === 0) {
            closeSelf();
            return;
        }
        dropBtn.disabled = true;
        dropBtn.textContent = '기록 비우는 중...';

        fetch('/api/google/restore_sheet.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                assign_id: assignId,
                mode: 'drop_missing',
                student_ids: studentIds
            })
        })
        .then(res => res.json())
        .then(res => {
            closeSelf();
            if (res.success) {
                showToast(res.message || '누락 학생 기록을 비웠습니다.');
                safeReloadIfIdle('누락 학생 기록을 비웠습니다. 진행 중인 작업 완료 후 자동 갱신됩니다.');
            } else {
                alert('❌ 기록 삭제 실패: ' + (res.error || res.message || '오류가 발생했습니다.'));
            }
        })
        .catch(() => {
            dropBtn.disabled = false;
            dropBtn.textContent = '기록 비우고 미제출 처리';
            alert('서버 통신 중 오류가 발생했습니다.');
        });
    };
}

function restoreData(assignId) {
    if (blockDemoAction('평가 데이터 복원')) return;
    if (inFlightAssignTasks.has(String(assignId))) return;
    if (!confirm("구글 드라이브와 시트에서 데이터를 복원하시겠습니까?")) return;

    setAssignCardBusy(assignId, true, '구글 드라이브에서 복원 중...');
    showToast('평가 데이터 복원을 시작했습니다. 다른 작업은 계속하실 수 있습니다.');

    fetch('/api/google/restore_sheet.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ assign_id: assignId })
    })
        .then(res => res.json())
        .then(data => {
            setAssignCardBusy(assignId, false);
            if (data.success) {
                transitionAssignCardState(assignId, 'active');
                const missingList = Array.isArray(data.missing_image_students) ? data.missing_image_students : [];
                const unmatchedList = Array.isArray(data.unmatched_students) ? data.unmatched_students : [];
                if (missingList.length > 0) {
                    showMissingImageRestoreModal(assignId, missingList, unmatchedList);
                } else if (unmatchedList.length > 0) {
                    alert('⚠️ 진행 중으로 복원되었으나 학급 명단과 일치하지 않는 학생이 있습니다: ' + unmatchedList.join(', '));
                } else {
                    showToast(data.message || '진행 중 목록으로 복원되었습니다.');
                }
            } else {
                alert('❌ 복원 오류: ' + (data.error || data.message || '알 수 없는 오류가 발생했습니다.'));
            }
        })
        .catch(err => {
            setAssignCardBusy(assignId, false);
            console.error(err);
            alert('서버 통신 중 오류가 발생했습니다.');
        });
}

// --- [QR 팝업 띄우기 (반응형 중앙)] ---
function openQrPopup(assignId) {
    const url = `/views/input/popup_qr.php?assign_id=${assignId}`;
    const width = 450;
    const height = 500;
    const left = Math.round((screen.width - width) / 2);
    const top = Math.round((screen.height - height) / 2);
    window.open(url, `QR_Popup_${assignId}`, `width=${width},height=${height},left=${left},top=${top},resizable=yes,scrollbars=no`);
}

function showQR(url, title) {
    const container = document.getElementById('qrcode-container');
    const titleEl = document.getElementById('qrModalTitle');
    if (titleEl) titleEl.innerText = title || '접속 QR 코드';
    if (!container) return;
    container.innerHTML = '';

    new QRCode(container, {
        text: url,
        width: 220,
        height: 220,
        colorDark: "#000000",
        colorLight: "#ffffff",
        correctLevel: QRCode.CorrectLevel.H
    });

    document.getElementById('qrModal').style.display = 'flex';
}

// --- [스마트 실시간 현황 경량 폴링 (JSON 3초 폴링 + 서버 락 상태 동기화)] ---
const serverLockedAssignIds = new Set();

function pollAssignStatuses() {
    fetch('/api/classes/get_status.php')
        .then(res => res.json())
        .then(data => {
            if (data.success && Array.isArray(data.assignments)) {
                data.assignments.forEach(item => {
                    const assignId = item.assignment_id;
                    const idKey = String(assignId);
                    const subEls = document.querySelectorAll(`#submitted-count-${assignId}, .submitted-count-${assignId}`);
                    const pendEls = document.querySelectorAll(`#pending-count-${assignId}, .pending-count-${assignId}`);
                    
                    subEls.forEach(el => el.textContent = `${item.submitted_count}명`);
                    document.querySelectorAll(`[data-assign-id="${idKey}"]`).forEach(card => {
                        if (card.dataset.tab === 'archived') return;
                        const isDesktop = card.classList.contains('d1-card');
                        const badge = card.querySelector('.d1-st-top > span, .m4-meta-row > span:not(.m4-meta-sub)');
                        if (!badge) return;
                        if (item.pending_review_count > 0) {
                            badge.className = 'd1-st-wait';
                            const attr = isDesktop ? `id="pending-count-${idKey}"` : `class="pending-count-${idKey}"`;
                            badge.innerHTML = `검수 대기 <span ${attr}>${item.pending_review_count}</span>`;
                        } else if (Number(item.submitted_count) > 0) {
                            badge.className = 'd1-st-done';
                            badge.textContent = '검수 완료';
                        } else {
                            badge.className = 'd1-st-muted';
                            badge.textContent = '제출 전';
                        }
                    });

                    const isLocked = item.is_lifecycle_locked === true;
                    if (isLocked && !inFlightAssignTasks.has(idKey)) {
                        serverLockedAssignIds.add(idKey);
                        setAssignCardBusy(assignId, true, '보관/복원 작업 중...');
                    } else if (!isLocked && serverLockedAssignIds.has(idKey)) {
                        serverLockedAssignIds.delete(idKey);
                        setAssignCardBusy(assignId, false);
                    }

                    if (!isLocked && !inFlightAssignTasks.has(idKey) && item.status) {
                        const expectedTab = item.status === 'completed' ? 'archived' : 'active';
                        const card = document.querySelector(`.d1-card[data-assign-id="${idKey}"], .m4-card[data-assign-id="${idKey}"]`);
                        if (card && card.dataset.tab !== expectedTab) {
                            transitionAssignCardState(assignId, expectedTab);
                        }
                    }
                });
            }
        })
        .catch(() => {});
}

document.addEventListener('DOMContentLoaded', pollAssignStatuses);
setInterval(pollAssignStatuses, 3000);


// =============================================================================
// =============================================================================
// [★ 신규 기능] 스마트 학생 명단 간편 관리 (2단 탭: 명단/PIN 관리 + 텍스트 일괄 등록)
// =============================================================================

let currentRosterClassId = 0;
let parsedStudentList = [];

function switchRosterTab(tabName) {
    const tabBtnList = document.getElementById('tabBtnList');
    const tabBtnEdit = document.getElementById('tabBtnEdit');
    const rosterTabList = document.getElementById('rosterTabList');
    const rosterTabEdit = document.getElementById('rosterTabEdit');

    if (tabName === 'list') {
        if (tabBtnList) tabBtnList.classList.add('active');
        if (tabBtnEdit) tabBtnEdit.classList.remove('active');
        if (rosterTabList) rosterTabList.classList.add('active');
        if (rosterTabEdit) rosterTabEdit.classList.remove('active');
    } else {
        if (tabBtnList) tabBtnList.classList.remove('active');
        if (tabBtnEdit) tabBtnEdit.classList.add('active');
        if (rosterTabList) rosterTabList.classList.remove('active');
        if (rosterTabEdit) rosterTabEdit.classList.add('active');
        parseRosterText();
    }
}

function openStudentRosterModal(classId, className) {
    currentRosterClassId = classId;
    parsedStudentList = [];

    const titleEl = document.getElementById('rosterModalTitle');
    if (titleEl) titleEl.innerText = `👥 [${className}] 학생 명단 간편 관리`;

    switchRosterTab('list');
    document.getElementById('studentRosterModal').style.display = 'flex';

    loadStudentRoster(classId);
}

function loadStudentRoster(classId) {
    const tbody = document.getElementById('studentManageTbody');
    const tabCount = document.getElementById('tabStudentCount');
    const textarea = document.getElementById('rosterTextarea');

    if (tbody) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:25px; color:#94a3b8;">학생 목록을 불러오는 중...</td></tr>';
    }

    fetch(`/api/classes/get_students.php?class_id=${classId}`)
        .then(res => res.json())
        .then(data => {
            if (data.success && Array.isArray(data.students)) {
                const list = data.students;
                if (tabCount) tabCount.textContent = list.length;

                if (list.length === 0) {
                    if (tbody) {
                        tbody.innerHTML = `
                            <tr>
                                <td colspan="4" style="text-align:center; padding:35px; color:#64748b;">
                                    <p style="margin-bottom:10px;">등록된 학생이 없습니다.</p>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="switchRosterTab('edit')">
                                        ✍️ 명단 일괄 등록하기
                                    </button>
                                </td>
                            </tr>
                        `;
                    }
                    if (textarea) {
                        textarea.value = '';
                        textarea.placeholder = "여기에 엑셀이나 나이스에서 복사한 명단을 그대로 붙여넣으세요 (Ctrl+V)\n\n예시 1 (이름만):\n김철수\n이영희\n\n예시 2 (이름과 PIN):\n김철수\t1234\n이영희\t5678";
                    }
                    // 등록된 학생이 없으면 바로 텍스트 등록 탭으로 전환
                    switchRosterTab('edit');
                } else {
                    if (tbody) {
                        let html = '';
                        list.forEach((s, idx) => {
                            const isInit = parseInt(s.is_initial_pin) === 1;
                            const pinBadge = isInit
                                ? `<span class="badge" style="background:#fd7e14; color:#fff; font-size:0.75rem; padding:3px 6px; border-radius:4px;">초기 PIN(미변경)</span>`
                                : `<span class="badge" style="background:#198754; color:#fff; font-size:0.75rem; padding:3px 6px; border-radius:4px;">학생 변경 완료</span>`;

                            html += `
                                <tr>
                                    <td style="color:#64748b; font-weight:bold;">${idx + 1}</td>
                                    <td style="font-weight:700; color:#1e293b;">${escapeHtml(s.name)}</td>
                                    <td>${pinBadge}</td>
                                    <td style="text-align:center;">
                                        <button type="button" class="btn btn-sm btn-outline-danger" style="padding:2px 8px; font-size:0.8rem;" onclick="resetStudentPin(${s.id}, '${escapeHtml(s.name)}')">
                                            🔑 PIN 초기화
                                        </button>
                                    </td>
                                </tr>
                            `;
                        });
                        tbody.innerHTML = html;
                    }

                    // 텍스트 탭에도 기존 명단 동기화
                    if (textarea) {
                        const lines = list.map(s => (s.pin ? `${s.name}\t${s.pin}` : s.name));
                        textarea.value = lines.join('\n');
                    }
                }
                parseRosterText();
            } else {
                if (tbody) {
                    tbody.innerHTML = `<tr><td colspan="4" style="text-align:center; padding:25px; color:#dc3545;">학생 목록 조회 실패: ${data.error || '오류 발생'}</td></tr>`;
                }
            }
        })
        .catch(() => {
            if (tbody) {
                tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; padding:25px; color:#dc3545;">통신 오류가 발생했습니다.</td></tr>';
            }
        });
}

function resetStudentPin(studentId, studentName) {
    if (blockDemoAction('학생 PIN 초기화')) return;
    const newPin = prompt(`[${studentName}] 학생의 새 4자리 비밀번호(PIN)를 입력하세요.\n(초기화 후 학생이 로그인할 때 이 번호를 입력하고 다시 본인 비밀번호를 설정하게 됩니다)`, '0000');
    if (newPin === null) return;

    const trimmed = newPin.trim();
    if (!/^\d{4}$/.test(trimmed)) {
        alert('비밀번호는 4자리 숫자여야 합니다.');
        return;
    }

    fetch('/api/classes/reset_student_pin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            student_id: studentId,
            new_pin: trimmed
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast('✅ ' + (data.message || '비밀번호가 초기화되었습니다.'));
            loadStudentRoster(currentRosterClassId);
        } else {
            alert('❌ 초기화 실패: ' + (data.error || data.message || '오류가 발생했습니다.'));
        }
    })
    .catch(() => alert('서버 통신 오류가 발생했습니다.'));
}

function parseRosterText() {
    const raw = document.getElementById('rosterTextarea')?.value || '';
    const defaultPin = (document.getElementById('defaultPinInput')?.value || '0000').trim();
    const warningEl = document.getElementById('rosterWarning');
    const tbody = document.getElementById('rosterPreviewTbody');
    const countBadge = document.getElementById('rosterCountBadge');
    const saveBtn = document.getElementById('rosterSaveBtn');

    if (!tbody || !countBadge) return;

    const lines = raw.split(/\r?\n/);
    parsedStudentList = [];
    const seenNames = new Map();
    let hasDuplicate = false;
    let dupName = '';

    lines.forEach((line) => {
        let trimmed = line.trim();
        if (!trimmed) return;

        // 앞쪽 번호 패턴 (예: "1.", "1 ", "1번 ", "01-") 제거
        trimmed = trimmed.replace(/^\d+[\.\s번\-]+/, '').trim();
        if (!trimmed) return;

        // 탭, 쉼표 등으로 분리
        const parts = trimmed.split(/[\t,]+/).map(p => p.trim()).filter(Boolean);
        let name = '';
        let pin = defaultPin;

        if (parts.length >= 2) {
            name = parts[0];
            pin = parts[1];
        } else {
            // 공백 분리 시도 (예: "김철수 1234")
            const spaceParts = trimmed.split(/\s+/);
            if (spaceParts.length >= 2 && /^\d{4}$/.test(spaceParts[spaceParts.length - 1])) {
                pin = spaceParts.pop();
                name = spaceParts.join(' ');
            } else {
                name = trimmed;
            }
        }

        name = name.trim();
        if (!name) return;

        // 중복 이름 체크
        if (seenNames.has(name)) {
            hasDuplicate = true;
            dupName = name;
        } else {
            seenNames.set(name, true);
        }

        parsedStudentList.push({ name, pin });
    });

    // 미리보기 렌더링
    tbody.innerHTML = '';
    parsedStudentList.forEach((s, idx) => {
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td style="color:#64748b; font-weight:bold;">${idx + 1}</td>
            <td style="font-weight:700; color:#1e293b;">${escapeHtml(s.name)}</td>
            <td><code style="background:#f1f5f9; padding:2px 6px; border-radius:4px; font-weight:bold;">${escapeHtml(s.pin)}</code></td>
        `;
        tbody.appendChild(tr);
    });

    countBadge.textContent = `${parsedStudentList.length}명 인식됨`;

    if (warningEl && saveBtn) {
        if (hasDuplicate) {
            warningEl.textContent = `⚠️ 중복된 이름('${dupName}')이 있습니다. 학생 식별을 위해 '${dupName}1', '${dupName}2' 또는 '${dupName}A'로 고유하게 수정해주세요.`;
            warningEl.style.display = 'block';
            saveBtn.disabled = true;
        } else {
            warningEl.style.display = 'none';
            saveBtn.disabled = (parsedStudentList.length === 0);
        }
    }
}

function saveStudentRoster() {
    if (blockDemoAction('학생 명단 저장')) return;
    if (!currentRosterClassId || parsedStudentList.length === 0) {
        alert('저장할 학생 명단이 없습니다.');
        return;
    }

    const saveBtn = document.getElementById('rosterSaveBtn');
    saveBtn.disabled = true;
    saveBtn.innerText = '저장 및 동기화 중...';

    fetch('/api/classes/sync_students.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            class_id: currentRosterClassId,
            students: parsedStudentList
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast('✅ ' + (data.message || '학생 명단이 성공적으로 저장되었습니다.'));
            closeModal('studentRosterModal');
            setTimeout(() => safeReloadIfIdle('학생 명단이 저장되었습니다. 진행 중인 보관 작업이 끝나면 자동 갱신됩니다.'), 800);
        } else {
            alert('❌ 저장 실패: ' + (data.error || data.message || '오류가 발생했습니다.'));
            saveBtn.disabled = false;
            saveBtn.innerText = '학생 명단 일괄 저장';
        }
    })
    .catch(err => {
        console.error(err);
        alert('서버 통신 오류가 발생했습니다.');
        saveBtn.disabled = false;
        saveBtn.innerText = '학생 명단 일괄 저장';
    });
}

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function onTemplateSelectChange(templateId) {
    const editBtn = document.getElementById('btnEditSelectedTemplate');
    const wrapper = document.getElementById('selectedTemplateEditWrapper');
    if (templateId) {
        if (editBtn) {
            editBtn.href = `/views/templates/editor.php?id=${templateId}`;
            editBtn.style.display = 'inline-flex';
        }
        if (wrapper) wrapper.style.display = 'block';
    } else {
        if (editBtn) {
            editBtn.style.display = 'none';
            editBtn.href = '#';
        }
        if (wrapper) wrapper.style.display = 'none';
    }
}

// [신규] 교사 메인 대시보드에서 학생 모범답안 공개 여부 원클릭 비동기 토글
function toggleDashboardAnswer(assignId, checkboxEl) {
    if (blockDemoAction('모범답안 공개 설정 변경')) {
        checkboxEl.checked = !checkboxEl.checked;
        return;
    }
    const isChecked = checkboxEl.checked;
    const parentLabel = checkboxEl.closest('label');
    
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
            checkboxEl.checked = !isChecked;
        } else {
            showToast(data.message || (isChecked ? '💡 학생에게 모범 답안이 공개되었습니다.' : '🔒 학생 화면에서 모범 답안이 숨김 처리되었습니다.'));
            if (parentLabel) {
                parentLabel.style.borderColor = isChecked ? '#8b5cf6' : '#cbd5e1';
                parentLabel.style.color = isChecked ? '#6d28d9' : '#64748b';
            }
            // 데스크톱 / 모바일 체크박스 양방향 동기화
            const otherId = checkboxEl.id.startsWith('chkShowAnswerMobile') 
                ? `chkShowAnswer_${assignId}` 
                : `chkShowAnswerMobile_${assignId}`;
            const otherChk = document.getElementById(otherId);
            if (otherChk) {
                otherChk.checked = isChecked;
                const otherLabel = otherChk.closest('label');
                if (otherLabel) {
                    otherLabel.style.borderColor = isChecked ? '#8b5cf6' : '#cbd5e1';
                    otherLabel.style.color = isChecked ? '#6d28d9' : '#64748b';
                }
            }
        }
    })
    .catch(err => {
        console.error(err);
        alert('서버 통신 오류가 발생했습니다.');
        checkboxEl.checked = !isChecked;
    });
}

// [신규] 모바일 대시보드 세그먼트 탭 전환 함수
function switchMobileTab(tabName, btnEl) {
    document.querySelectorAll('.segment-tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-section').forEach(s => s.classList.remove('active'));

    if (btnEl) {
        btnEl.classList.add('active');
    }

    if (tabName === 'assignments') {
        const sec = document.getElementById('tabSectionAssignments');
        if (sec) sec.classList.add('active');
    } else if (tabName === 'classes') {
        const sec = document.getElementById('tabSectionClasses');
        if (sec) sec.classList.add('active');
    } else if (tabName === 'settings') {
        const sec = document.getElementById('tabSectionSettings');
        if (sec) sec.classList.add('active');
    }
}

// =============================================================================
// [★ 신규 기능] 학생 접속 및 개별 제출 전용 통합 공유 모달 (QR & 링크 복사)
// =============================================================================
let currentShareAssignId = 0;
let currentShareClassId = 0;
let currentShareUrl = '';
let currentShareLinkName = '접속 링크';

function openShareSheet(assignId, examTitle, className, shareUrl) {
    currentShareAssignId = assignId;
    currentShareClassId = 0;
    currentShareUrl = shareUrl;
    currentShareLinkName = '학생 개별 제출 링크';

    const titleEl = document.getElementById('shareModalExamTitle');
    const classEl = document.getElementById('shareModalClassTitle');
    if (titleEl) titleEl.innerText = `📱 ${examTitle} (${className})`;
    if (classEl) classEl.innerText = `학생이 각자의 기기로 직접 접속하여 답안지를 제출합니다.`;

    renderShareQr(shareUrl);
}

function openClassShareSheet(classId, className, shareUrl) {
    currentShareClassId = classId;
    currentShareAssignId = 0;
    currentShareUrl = shareUrl;
    currentShareLinkName = '내 공부방 접속 링크';

    const titleEl = document.getElementById('shareModalExamTitle');
    const classEl = document.getElementById('shareModalClassTitle');
    if (titleEl) titleEl.innerText = `🏫 ${className} 내 공부방 안내`;
    if (classEl) classEl.innerText = `학생들이 각자의 기기로 접속할 수 있는 학급 전용 포털입니다.`;

    renderShareQr(shareUrl);
}

function renderShareQr(url) {
    const qrContainer = document.getElementById('shareSheetQrcodeContainer');
    if (qrContainer) {
        qrContainer.innerHTML = '';
        new QRCode(qrContainer, {
            text: url,
            width: 170,
            height: 170,
            colorDark: "#0f172a",
            colorLight: "#ffffff",
            correctLevel: QRCode.CorrectLevel.M
        });
    }

    const modal = document.getElementById('studentShareModal');
    if (modal) {
        modal.style.display = 'flex';
    }
}

function copyCurrentShareLink() {
    if (currentShareUrl) {
        copyToClipboard(currentShareUrl, currentShareLinkName || '접속 링크');
        closeModal('studentShareModal');
    }
}

function openTvQrFromShare() {
    closeModal('studentShareModal');
    if (currentShareClassId) {
        openClassQrPopup(currentShareClassId);
    } else if (currentShareAssignId) {
        openQrPopup(currentShareAssignId);
    }
}

function openClassQrPopup(classId) {
    const url = `/views/input/popup_qr.php?class_id=${classId}`;
    const width = 520;
    const height = 620;
    const left = Math.round((screen.width - width) / 2);
    const top = Math.round((screen.height - height) / 2);
    window.open(url, `ClassQR_Popup_${classId}`, `width=${width},height=${height},left=${left},top=${top},resizable=yes,scrollbars=no`);
}

// =========================================================================
// 대시보드 평가 목록 탭 / 반 필터 / 반별 묶기(접기·펼치기) / ⋮ 메뉴 / 성취도 분석
// =========================================================================
const assignUiState = {
    tab: 'active',
    classId: 'all',
    grouped: localStorage.getItem('ssgs_assign_grouped') === '1',
    collapsed: JSON.parse(localStorage.getItem('ssgs_assign_collapsed') || '{}')
};

function setAssignTab(tabKey, btnEl) {
    assignUiState.tab = tabKey;
    document.querySelectorAll('.assign-tab-pill').forEach(b => b.classList.toggle('active', b === btnEl || b.dataset.assignTab === tabKey));
    applyAssignListView();
}

function setAssignClassFilter(classId, btnEl) {
    assignUiState.classId = String(classId);
    document.querySelectorAll('.assign-filter-chip').forEach(b => b.classList.toggle('active', b === btnEl || b.dataset.classId === String(classId)));
    applyAssignListView();
}

function toggleAssignGroupByClass() {
    assignUiState.grouped = !assignUiState.grouped;
    localStorage.setItem('ssgs_assign_grouped', assignUiState.grouped ? '1' : '0');
    const sw = document.getElementById('assignGroupSwitch');
    if (sw) {
        sw.classList.toggle('on', assignUiState.grouped);
        sw.setAttribute('aria-pressed', assignUiState.grouped ? 'true' : 'false');
    }
    applyAssignListView();
}

function toggleAssignSection(classId) {
    assignUiState.collapsed[classId] = !assignUiState.collapsed[classId];
    localStorage.setItem('ssgs_assign_collapsed', JSON.stringify(assignUiState.collapsed));
    applyAssignListView();
}

function applyAssignListView() {
    renderContainerAssignList('desktopAssignList', '.d1-card', 'desktopAssignEmptyFiltered');
    renderContainerAssignList('mobileAssignList', '.m4-card', 'mobileAssignEmptyFiltered');
}

function renderContainerAssignList(containerId, cardSelector, emptyId) {
    const container = document.getElementById(containerId);
    if (!container) return;

    container.querySelectorAll('.assign-sec-head').forEach(el => el.remove());

    const cards = Array.from(container.querySelectorAll(cardSelector));
    const visibleCards = [];
    cards.forEach(card => {
        const matchTab = card.dataset.tab === assignUiState.tab;
        const matchCls = assignUiState.classId === 'all' || card.dataset.classId === assignUiState.classId;
        if (matchTab && matchCls) {
            visibleCards.push(card);
            card.style.display = '';
        } else {
            card.style.display = 'none';
        }
    });

    const emptyEl = document.getElementById(emptyId);
    if (emptyEl) {
        emptyEl.style.display = visibleCards.length === 0 ? 'block' : 'none';
    }
    if (!assignUiState.grouped || visibleCards.length === 0) {
        return;
    }

    const groups = new Map();
    visibleCards.forEach(card => {
        const cid = card.dataset.classId || '0';
        if (!groups.has(cid)) {
            groups.set(cid, { className: card.dataset.className || '학급', items: [] });
        }
        groups.get(cid).items.push(card);
    });

    groups.forEach((grp, cid) => {
        const isCol = !!assignUiState.collapsed[cid];
        const totalWait = grp.items.reduce((sum, el) => sum + (parseInt(el.dataset.pending || '0', 10) || 0), 0);

        const secBtn = document.createElement('button');
        secBtn.type = 'button';
        secBtn.className = 'assign-sec-head';
        secBtn.onclick = () => toggleAssignSection(cid);
        secBtn.innerHTML = `
            <span class="assign-sec-left">
                <span>${isCol ? '▸' : '▾'}</span>
                <span>${escapeHtml(grp.className)}</span>
                <span style="font-weight:700; color:var(--text-muted);">· ${grp.items.length}건</span>
            </span>
            <span class="assign-sec-meta">${totalWait > 0 ? `검수 대기 ${totalWait}명 · ` : ''}${isCol ? '펼치기' : '접기'}</span>
        `;
        container.appendChild(secBtn);

        grp.items.forEach(card => {
            card.style.display = isCol ? 'none' : '';
            container.appendChild(card);
        });
    });
}

function toggleAssignMoreMenu(event, menuId) {
    event.stopPropagation();
    const target = document.getElementById(menuId);
    if (!target) return;
    const willOpen = !target.classList.contains('open');
    closeAllAssignMenus();
    if (willOpen) target.classList.add('open');
}

function closeAllAssignMenus() {
    document.querySelectorAll('.d1-more-menu.open').forEach(m => m.classList.remove('open'));
}
document.addEventListener('click', closeAllAssignMenus);

function syncAnswerPubTags(assignId, isChecked) {
    const deskTag = document.getElementById(`pub-tag-${assignId}`);
    const mobTag = document.getElementById(`pub-tag-mobile-${assignId}`);
    if (deskTag) deskTag.style.display = isChecked ? 'inline-flex' : 'none';
    if (mobTag) mobTag.style.display = isChecked ? 'inline-flex' : 'none';
}

// 기존 toggleDashboardAnswer 확장: 조건부 '모범답안 공개 중' 태그도 함께 동기화
const _origToggleDashboardAnswer = toggleDashboardAnswer;
toggleDashboardAnswer = function(assignId, checkboxEl) {
    _origToggleDashboardAnswer(assignId, checkboxEl);
    if (!IS_DEMO_MODE) {
        syncAnswerPubTags(assignId, checkboxEl.checked);
    }
};

function deleteAssignment(assignId, title, skipConfirm = false) {
    if (blockDemoAction('평가 삭제')) return;
    if (inFlightAssignTasks.has(String(assignId))) return;
    if (!skipConfirm && !confirm(`'${title}' 평가를 삭제하시겠습니까?\n\n수집된 채점 결과와 서버 임시 이미지가 함께 삭제되며 되돌릴 수 없습니다.`)) {
        return;
    }

    setAssignCardBusy(assignId, true, '평가 삭제 중...');

    fetch('/api/templates/delete_assignment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ assign_id: assignId })
    })
    .then(res => res.json())
    .then(data => {
        setAssignCardBusy(assignId, false);
        if (data.success) {
            removeAssignCard(assignId);
            showToast('🗑️ ' + (data.message || '평가가 삭제되었습니다.'));
        } else {
            alert('❌ 삭제 실패: ' + (data.error || '오류가 발생했습니다.'));
        }
    })
    .catch(() => {
        setAssignCardBusy(assignId, false);
        alert('서버 통신 오류가 발생했습니다.');
    });
}

function toggleAnalysisSubRows(parentKey) {
    const subRows = document.querySelectorAll(`#analysisBody .analysis-sub-row[data-parent="${CSS.escape(parentKey)}"]`);
    if (!subRows.length) return;
    const isHidden = subRows[0].style.display === 'none';
    subRows.forEach(tr => {
        tr.style.display = isHidden ? '' : 'none';
    });
    const icon = document.getElementById(`analysis-icon-${parentKey}`);
    if (icon) {
        icon.textContent = isHidden ? '▾' : '▸';
    }
}

function openResultAnalysisModal(assignId, title, className) {
    const titleEl = document.getElementById('analysisModalTitle');
    const subEl = document.getElementById('analysisModalSub');
    const sumEl = document.getElementById('analysisSummaryCards');
    const bodyEl = document.getElementById('analysisBody');

    if (titleEl) titleEl.textContent = `${title} · 채점 결과`;
    if (subEl) subEl.textContent = className || '';
    if (sumEl) sumEl.innerHTML = '';
    if (bodyEl) bodyEl.innerHTML = '<div style="text-align:center; padding:30px; color:var(--text-muted);">채점 결과를 불러오는 중...</div>';

    if (typeof openModal === 'function') {
        openModal('resultAnalysisModal');
    } else {
        document.getElementById('resultAnalysisModal').style.display = 'flex';
    }

    fetch(`/api/grading/get_results.php?assign_id=${assignId}`)
        .then(res => res.json())
        .then(rows => {
            if (!Array.isArray(rows) || rows.length === 0) {
                if (bodyEl) bodyEl.innerHTML = '<div style="text-align:center; padding:30px; color:var(--text-muted);">아직 제출된 채점 결과가 없습니다.</div>';
                return;
            }
            const scores = rows.map(r => parseFloat(r.total_score || 0));
            const avg = (scores.reduce((a, b) => a + b, 0) / scores.length).toFixed(1);
            const maxS = Math.max(...scores).toFixed(1);
            const minS = Math.min(...scores).toFixed(1);
            const reviewedCnt = rows.filter(r => parseInt(r.is_reviewed || 0, 10) === 1).length;

            if (sumEl) {
                sumEl.innerHTML = `
                    <div class="analysis-stat-box"><small>제출 인원</small><strong>${rows.length}명</strong></div>
                    <div class="analysis-stat-box"><small>학급 평균</small><strong>${avg}점</strong></div>
                    <div class="analysis-stat-box"><small>최고 / 최저</small><strong>${maxS} / ${minS}</strong></div>
                    <div class="analysis-stat-box"><small>검수 완료</small><strong>${reviewedCnt} / ${rows.length}</strong></div>
                `;
            }

            // 문항별 정답률 집계 (부모 문항 기준 묶기 + 소문항은 클릭 시 펼치기)
            const qStats = new Map();
            rows.forEach(r => {
                const raw = r.raw_results;
                const items = Array.isArray(raw) ? raw : (raw && Array.isArray(raw.items) ? raw.items : []);
                const studentParents = new Map();

                items.forEach(it => {
                    if (!it) return;
                    const key = String(it.display_num || it.item_id || it.id || it.q_num || '').trim();
                    if (!key) return;
                    const subMatch = key.match(/^(\d+)-(.+)$/);
                    const parentKey = subMatch ? subMatch[1] : key;
                    const subKey = subMatch ? key : null;

                    const stCode = (it.status !== undefined && it.status !== null) ? parseInt(it.status, 10) : NaN;
                    const isOk = (stCode === 1) || (parseInt(it.is_correct || 0, 10) === 1);

                    if (!studentParents.has(parentKey)) {
                        studentParents.set(parentKey, { allOk: true, count: 0 });
                    }
                    const sp = studentParents.get(parentKey);
                    sp.count++;
                    if (!isOk) sp.allOk = false;

                    if (subKey) {
                        if (!qStats.has(parentKey)) {
                            qStats.set(parentKey, { ok: 0, tot: 0, subs: new Map() });
                        }
                        const pStat = qStats.get(parentKey);
                        if (!pStat.subs.has(subKey)) {
                            pStat.subs.set(subKey, { ok: 0, tot: 0 });
                        }
                        const sStat = pStat.subs.get(subKey);
                        sStat.tot++;
                        if (isOk) sStat.ok++;
                    }
                });

                studentParents.forEach((sp, parentKey) => {
                    if (!qStats.has(parentKey)) {
                        qStats.set(parentKey, { ok: 0, tot: 0, subs: new Map() });
                    }
                    const pStat = qStats.get(parentKey);
                    pStat.tot++;
                    if (sp.count > 0 && sp.allOk) {
                        pStat.ok++;
                    }
                });
            });

            let html = '<h4 style="margin:6px 0 8px; font-size:0.88rem; color:#4a3520;">문항별 정답률 <small style="font-weight:600; color:var(--text-muted);">(소문항은 클릭해 펼치기)</small></h4>';
            if (qStats.size === 0) {
                html += '<p style="color:var(--text-muted); font-size:0.82rem;">문항 세부 데이터가 아직 없습니다.</p>';
            } else {
                html += '<table class="analysis-table"><thead><tr><th>문항</th><th>정답률</th><th>정답 인원</th></tr></thead><tbody>';
                Array.from(qStats.entries())
                    .sort((a, b) => String(a[0]).localeCompare(String(b[0]), undefined, { numeric: true }))
                    .forEach(([parentKey, st]) => {
                        const rate = st.tot > 0 ? Math.round((st.ok / st.tot) * 100) : 0;
                        const hasSubs = st.subs.size > 0;
                        const safeParent = escapeHtml(parentKey);
                        if (hasSubs) {
                            html += `<tr class="analysis-parent-row is-expandable" data-parent-key="${safeParent}" onclick="toggleAnalysisSubRows('${safeParent}')">
                                <td><span class="analysis-expand-icon" id="analysis-icon-${safeParent}">▸</span><b>${safeParent}번</b><span class="analysis-sub-count">(소문항 ${st.subs.size})</span></td>
                                <td><div style="display:flex;align-items:center;gap:8px;"><div class="d1-p-track" style="width:120px;"><div class="d1-p-fill" style="width:${rate}%"></div></div><b>${rate}%</b></div></td>
                                <td>${st.ok} / ${st.tot}명</td>
                            </tr>`;
                            Array.from(st.subs.entries())
                                .sort((a, b) => String(a[0]).localeCompare(String(b[0]), undefined, { numeric: true }))
                                .forEach(([subKey, sStat]) => {
                                    const sRate = sStat.tot > 0 ? Math.round((sStat.ok / sStat.tot) * 100) : 0;
                                    html += `<tr class="analysis-sub-row" data-parent="${safeParent}" style="display:none;">
                                        <td><span class="analysis-sub-label">↳ ${escapeHtml(subKey)}번</span></td>
                                        <td><div style="display:flex;align-items:center;gap:8px;"><div class="d1-p-track" style="width:120px;"><div class="d1-p-fill" style="width:${sRate}%"></div></div><span>${sRate}%</span></div></td>
                                        <td>${sStat.ok} / ${sStat.tot}명</td>
                                    </tr>`;
                                });
                        } else {
                            html += `<tr class="analysis-parent-row">
                                <td><b>${safeParent}번</b></td>
                                <td><div style="display:flex;align-items:center;gap:8px;"><div class="d1-p-track" style="width:120px;"><div class="d1-p-fill" style="width:${rate}%"></div></div><b>${rate}%</b></div></td>
                                <td>${st.ok} / ${st.tot}명</td>
                            </tr>`;
                        }
                    });
                html += '</tbody></table>';
            }
            html += `<div style="margin-top:12px; text-align:right;"><a href="/views/grading/review.php?assign_id=${assignId}" class="btn btn-sm btn-primary" style="text-decoration:none;">채점 검수판에서 자세히 보기 ▶</a></div>`;
            if (bodyEl) bodyEl.innerHTML = html;
        })
        .catch(() => {
            if (bodyEl) bodyEl.innerHTML = '<div style="text-align:center; padding:30px; color:#c0392b;">채점 결과를 불러오는 중 오류가 발생했습니다.</div>';
        });
}

document.addEventListener('DOMContentLoaded', () => {
    const sw = document.getElementById('assignGroupSwitch');
    if (sw && assignUiState.grouped) {
        sw.classList.add('on');
        sw.setAttribute('aria-pressed', 'true');
    }
    applyAssignListView();
});




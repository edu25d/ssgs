<?php
/**
 * includes/components/sidebar.php
 * 공통 4탭 좌측 사이드바 + 모바일 접이식 드로어
 * 기대 변수: $activeNav ('dashboard'|'templates'|'classes'|'settings'), $sideActiveCount, $sideWaitCount
 */
$activeNav = $activeNav ?? 'dashboard';
$sideActiveCount = isset($sideActiveCount) ? (int)$sideActiveCount : null;
$sideWaitCount = isset($sideWaitCount) ? (int)$sideWaitCount : null;
$navItems = [
    ['key' => 'dashboard', 'label' => '대시보드', 'href' => '/views/dashboard/main.php?tab=dashboard'],
    ['key' => 'templates', 'label' => '템플릿 보관함', 'href' => '/views/templates/list.php'],
    ['key' => 'classes',   'label' => '학급 관리', 'href' => '/views/dashboard/main.php?tab=classes'],
    ['key' => 'settings',  'label' => '설정', 'href' => '/views/dashboard/main.php?tab=settings'],
];
?>
<!-- 모바일 상단 바 + 접이식 메뉴 -->
<div class="ssg-mobile-topbar">
    <div class="ssg-brand">
        <span class="ssg-brand-mark">✓</span>
        <span>쌤글라스</span>
    </div>
    <button type="button" class="ssg-mobile-menu-btn" onclick="document.getElementById('ssgMobileDrawer').classList.toggle('open')" aria-label="메뉴 열기">☰ 메뉴</button>
</div>
<nav id="ssgMobileDrawer" class="ssg-mobile-drawer" aria-label="모바일 주 메뉴">
    <?php foreach ($navItems as $item): ?>
        <a href="<?= e($item['href']) ?>" class="ssg-nav-link <?= $activeNav === $item['key'] ? 'active' : '' ?>"><?= e($item['label']) ?></a>
    <?php endforeach; ?>
</nav>

<!-- 데스크톱 고정 좌측 사이드바 -->
<aside class="ssg-sidebar" aria-label="주 메뉴">
    <div>
        <a href="/views/dashboard/main.php?tab=dashboard" class="ssg-brand ssg-brand-link">
            <span class="ssg-brand-mark">✓</span>
            <span>쌤글라스</span>
        </a>
        <nav class="ssg-nav">
            <?php foreach ($navItems as $item): ?>
                <a href="<?= e($item['href']) ?>" class="ssg-nav-link <?= $activeNav === $item['key'] ? 'active' : '' ?>" <?= $activeNav === $item['key'] ? 'aria-current="page"' : '' ?>>
                    <?= e($item['label']) ?>
                </a>
            <?php endforeach; ?>
        </nav>
    </div>
    <?php if ($sideActiveCount !== null): ?>
        <div class="ssg-sidebar-foot">
            <div>진행 중 평가 <b id="sideActiveCount"><?= $sideActiveCount ?>개</b></div>
            <div>검수 대기 <b id="sideWaitCount"><?= $sideWaitCount ?>건</b></div>
        </div>
    <?php endif; ?>
</aside>

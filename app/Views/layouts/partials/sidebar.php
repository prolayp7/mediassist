<?php

$userId = service('request')->getServer('AUTHENTICATED_USER_ID');

$authorizationService = new \App\Services\AuthorizationService();

$isSuperAdmin = false;
$isAdmin = false;
$isDoctor = false;
$isPatient = false;
$canViewAudit = false;

if ($userId) {
    $isSuperAdmin = $authorizationService->hasRole($userId, 'super-admin');
    $isAdmin = $authorizationService->hasRole($userId, 'admin');
    $isDoctor = $authorizationService->hasRole($userId, 'doctor');
    $isPatient = $authorizationService->hasRole($userId, 'patient');
    $canViewAudit = $authorizationService->hasPermission(
        $userId,
        'audit.view'
    );
}

$isAdminArea = $isSuperAdmin || $isAdmin;

$currentPath = trim(service('request')->getUri()->getPath(), '/');

?>

<aside class="app-sidebar">

    <div class="sidebar-heading">
        Navigation
    </div>

    <ul class="nav flex-column">

        <?php if ($isPatient): ?>

            <li class="nav-item">
                <a href="<?= base_url('assistant') ?>"
                   class="nav-link <?= $currentPath === 'assistant' ? 'active' : '' ?>">
                    <i class="bi bi-chat-square-text me-2"></i>
                    Assistant
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('/') ?>"
                   class="nav-link <?= $currentPath === '' ? 'active' : '' ?>">
                    <i class="bi bi-speedometer2 me-2"></i>
                    Dashboard
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('doctors') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'doctors') ? 'active' : '' ?>">
                    <i class="bi bi-person-badge me-2"></i>
                    Find Doctors
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('consultations') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'consultations') ? 'active' : '' ?>">
                    <i class="bi bi-calendar-check me-2"></i>
                    My Consultations
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('profile') ?>"
                   class="nav-link <?= $currentPath === 'profile' ? 'active' : '' ?>">
                    <i class="bi bi-person me-2"></i>
                    My Profile
                </a>
            </li>

        <?php elseif ($isDoctor): ?>

            <li class="nav-item">
                <a href="<?= base_url('assistant') ?>"
                   class="nav-link <?= $currentPath === 'assistant' ? 'active' : '' ?>">
                    <i class="bi bi-chat-square-text me-2"></i>
                    Assistant
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('/') ?>"
                   class="nav-link <?= $currentPath === '' ? 'active' : '' ?>">
                    <i class="bi bi-speedometer2 me-2"></i>
                    Dashboard
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('doctor/consultations') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'doctor/consultations') ? 'active' : '' ?>">
                    <i class="bi bi-calendar-check me-2"></i>
                    Consultations
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('doctor/availability') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'doctor/availability') ? 'active' : '' ?>">
                    <i class="bi bi-calendar-week me-2"></i>
                    Availability
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('doctor/profile') ?>"
                   class="nav-link <?= $currentPath === 'doctor/profile' ? 'active' : '' ?>">
                    <i class="bi bi-person me-2"></i>
                    My Profile
                </a>
            </li>

        <?php elseif ($isAdminArea): ?>

            <li class="nav-item">
                <a href="<?= base_url('assistant') ?>"
                   class="nav-link <?= $currentPath === 'assistant' ? 'active' : '' ?>">
                    <i class="bi bi-chat-square-text me-2"></i>
                    Assistant
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('/') ?>"
                   class="nav-link <?= $currentPath === '' ? 'active' : '' ?>">
                    <i class="bi bi-speedometer2 me-2"></i>
                    Dashboard
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('admin/profile') ?>"
                   class="nav-link <?= $currentPath === 'admin/profile' ? 'active' : '' ?>">
                    <i class="bi bi-person me-2"></i>
                    My Profile
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('admin/patients') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'admin/users') ? 'active' : '' ?>">
                    <i class="bi bi-people me-2"></i>
                    Patients
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('admin/doctors') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'admin/doctors') ? 'active' : '' ?>">
                    <i class="bi bi-person-badge me-2"></i>
                    Doctors
                </a>
            </li>

            <li class="nav-item">
                <a href="<?= base_url('admin/consultations') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'admin/consultations') ? 'active' : '' ?>">
                    <i class="bi bi-calendar-check me-2"></i>
                    Consultations
                </a>
            </li>

            <?php if ($canViewAudit): ?>
                <li class="nav-item">
                    <a href="<?= base_url('admin/mcp-audit') ?>"
                       class="nav-link <?= $currentPath === 'admin/mcp-audit' ? 'active' : '' ?>">
                        <i class="bi bi-shield-check me-2" aria-hidden="true"></i>
                        MCP Audit
                    </a>
                </li>
            <?php endif; ?>

            <li class="nav-item">
                <a href="<?= base_url('admin/roles') ?>"
                   class="nav-link <?= str_starts_with($currentPath, 'admin/roles') ? 'active' : '' ?>">
                    <i class="bi bi-shield-lock me-2"></i>
                    Roles & Permissions
                </a>
            </li>

            

        <?php endif; ?>

    </ul>

</aside>
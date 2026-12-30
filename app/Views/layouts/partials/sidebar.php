<?php
$role = session()->get('role') ?? '';
?>

<aside class="app-sidebar border-end bg-white">

    <div class="p-3">

        <div class="text-uppercase text-muted small fw-semibold mb-3">
            Navigation
        </div>

        <ul class="nav nav-pills flex-column gap-1">

            <li class="nav-item">
                <a href="<?= base_url('dashboard') ?>"
                   class="nav-link text-dark">
                    <i class="bi bi-speedometer2 me-2"></i>
                    Dashboard
                </a>
            </li>

            <?php if ($role === 'patient'): ?>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-person-lines-fill me-2"></i>
                        My Profile
                    </a>
                </li>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-calendar-check me-2"></i>
                        My Appointments
                    </a>
                </li>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-search me-2"></i>
                        Find Doctors
                    </a>
                </li>

            <?php elseif ($role === 'doctor'): ?>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-calendar-week me-2"></i>
                        Availability
                    </a>
                </li>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-calendar-check me-2"></i>
                        Appointments
                    </a>
                </li>

            <?php elseif (in_array($role, ['admin', 'super-admin'], true)): ?>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-people me-2"></i>
                        Users
                    </a>
                </li>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-person-badge me-2"></i>
                        Doctors
                    </a>
                </li>

                <li class="nav-item">
                    <a href="#" class="nav-link text-dark">
                        <i class="bi bi-calendar-check me-2"></i>
                        Appointments
                    </a>
                </li>

            <?php endif; ?>

        </ul>

    </div>

</aside>
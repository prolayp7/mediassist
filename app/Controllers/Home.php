<?php

namespace App\Controllers;

class Home extends BaseController
{
    public function login(): string
    {
        return view('auth/login', [
            'title' => 'Login | MediAssist',
        ]);
    }


    public function register(): string
    {
        return view('auth/register', [
            'title' => 'Registartion | MediAssist',
        ]);
    }

    public function doctors(): string
    {
        return view('doctors/index', [
            'title' => 'Find Doctors | MediAssist',
        ]);
    }

    public function consultations(): string
    {
        return view('consultations/index', [
            'title' => 'My Consultations | MediAssist',
        ]);
    }

    public function assistant(): string
    {
        return view('agent/assistant', [
            'title' => 'MediAssist Assistant',
        ]);
    }

    public function profile()
    {
        $userId = $this->request->getServer('AUTHENTICATED_USER_ID');
        $authorizationService = new \App\Services\AuthorizationService();

        if (
            ! $userId ||
            ! $authorizationService->hasRole((int) $userId, 'patient')
        ) {
            return redirect()->to('/');
        }

        return view('patient/profile', [
            'title' => 'My Profile | MediAssist',
        ]);
    }

    public function index()
    {
        $userId = $this->request->getServer('AUTHENTICATED_USER_ID');

        if (!$userId) {
            return redirect()->to('/login');
        }

        $authorizationService = new \App\Services\AuthorizationService();

        // Admin and Super Admin share the administration dashboard.
        if (
            $authorizationService->hasRole($userId, 'super-admin')
            || $authorizationService->hasRole($userId, 'admin')
        ) {
            return view('dashboard/admin', [
                'title' => 'Admin Dashboard | MediAssist',
                'metrics' => $this->adminDashboardMetrics(),
            ]);
        }

        // Doctor dashboard.
        if ($authorizationService->hasRole($userId, 'doctor')) {
            return view('dashboard/doctor', [
                'title' => 'Doctor Dashboard | MediAssist',
            ]);
        }

        // Patient dashboard.
        if ($authorizationService->hasRole($userId, 'patient')) {
            return view('dashboard/patient', [
                'title' => 'Patient Dashboard | MediAssist',
            ]);
        }

        // Authenticated user without an assigned dashboard role.
        return $this->response
            ->setStatusCode(403)
            ->setBody(view('errors/html/error_403'));
    }

    private function adminDashboardMetrics(): array
    {
        $db = db_connect();

        $patientCount = $db->table('patient_profiles')
            ->join(
                'users',
                'users.id = patient_profiles.user_id',
                'inner'
            )
            ->select('COUNT(DISTINCT users.id) AS total', false)
            ->get()
            ->getRowArray();

        $doctorCount = $db->table('doctor_profiles')
            ->join(
                'users',
                'users.id = doctor_profiles.user_id',
                'inner'
            )
            ->join(
                'user_roles',
                'user_roles.user_id = users.id',
                'inner'
            )
            ->join(
                'roles',
                'roles.id = user_roles.role_id',
                'inner'
            )
            ->where('roles.slug', 'doctor')
            ->select('COUNT(DISTINCT users.id) AS total', false)
            ->get()
            ->getRowArray();

        return [
            'patients' => (int) $patientCount['total'],
            'doctors' => (int) $doctorCount['total'],
            'appointments' => $db->table('appointments')->countAllResults(),
            'pendingAppointments' => $db->table('appointments')
                ->whereIn('status', ['pending', 'pending_payment'])
                ->countAllResults(),
        ];
    }

    public function forgotPassword()
    {
        return view('auth/forgot_password', [
            'title' => 'Forgot Password | MediAssist',
        ]);
    }


    public function consultationDetails(int $id)
    {
        return view('consultations/show', [
            'title' => 'Consultation Details | MediAssist',
            'appointmentId' => $id,
        ]);
    }

   
}

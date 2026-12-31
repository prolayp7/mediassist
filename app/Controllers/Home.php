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

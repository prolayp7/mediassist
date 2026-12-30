<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AuthorizationService;

class Doctors extends BaseController
{
    public function index(): string
    {
        $userId = (int) $this->request->getServer('AUTHENTICATED_USER_ID');
        $authorizationService = new AuthorizationService();

        return view('admin/doctors/index', [
            'canManageDoctors' => $userId > 0
                && $authorizationService->hasPermission(
                    $userId,
                    'doctors.manage'
                ),
        ]);
    }
}

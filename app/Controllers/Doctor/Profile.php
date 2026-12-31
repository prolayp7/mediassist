<?php

namespace App\Controllers\Doctor;

use App\Controllers\BaseController;
use App\Services\AuthorizationService;

class Profile extends BaseController
{
    public function index()
    {
        $userId = (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );
        $authorizationService = new AuthorizationService();

        if (! $authorizationService->hasRole($userId, 'doctor')) {
            return $this->response
                ->setStatusCode(403)
                ->setBody(view('errors/html/error_403'));
        }

        return view('doctor/profile/index', [
            'title' => 'My Profile | MediAssist',
        ]);
    }
}

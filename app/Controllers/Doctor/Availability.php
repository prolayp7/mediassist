<?php

namespace App\Controllers\Doctor;

use App\Controllers\BaseController;
use App\Services\AuthorizationService;

class Availability extends BaseController
{
    public function index()
    {
        $userId = (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );

        if (!(new AuthorizationService())->hasRole($userId, 'doctor')) {
            return $this->response
                ->setStatusCode(403)
                ->setBody(view('errors/html/error_403'));
        }

        return view('doctor/availability/index', [
            'title' => 'My Availability | MediAssist',
        ]);
    }
}

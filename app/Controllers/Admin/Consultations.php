<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AuthorizationService;

class Consultations extends BaseController
{
    public function index()
    {
        $userId = (int) $this->request->getServer(
            'AUTHENTICATED_USER_ID'
        );
        $authorizationService = new AuthorizationService();

        if (
            !$authorizationService->hasRole($userId, 'admin')
            && !$authorizationService->hasRole($userId, 'super-admin')
        ) {
            return $this->response
                ->setStatusCode(403)
                ->setBody(view('errors/html/error_403'));
        }

        return view('admin/consultations/index', [
            'title' => 'Consultation Management | MediAssist',
        ]);
    }
}

<?php

namespace App\Controllers\Admin;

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
        $isSuperAdmin = $authorizationService->hasRole(
            $userId,
            'super-admin'
        );

        if (
            ! $isSuperAdmin
            && ! $authorizationService->hasRole($userId, 'admin')
        ) {
            return $this->response
                ->setStatusCode(403)
                ->setBody(view('errors/html/error_403'));
        }

        $user = $this->request->getServer('AUTHENTICATED_USER');
        $user = is_array($user) ? $user : [];

        return view('admin/profile/index', [
            'title' => 'My Profile | MediAssist',
            'account' => [
                'name' => $user['name'] ?? 'Administrator',
                'email' => $user['email'] ?? '',
                'phone' => $user['phone'] ?? null,
                'created_at' => $user['created_at'] ?? null,
                'role' => $isSuperAdmin
                    ? 'Super administrator'
                    : 'Administrator',
            ],
        ]);
    }
}

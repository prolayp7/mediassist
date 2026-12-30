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

    public function index(): string
    {
        return view('dashboard/index', [
            'title' => 'Dashboard | MediAssist',
        ]);
    }

   
}

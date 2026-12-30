<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;

class Patients extends BaseController
{
    public function index(): string
    {
        return view('admin/patients/index');
    }
}
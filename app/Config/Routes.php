<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');


$routes->group('api/v1', [
    'namespace' => 'App\Controllers\Api',
], static function ($routes) {

    // Public endpoint
    $routes->post('auth/login', 'AuthController::login');    

    $routes->post('auth/refresh','AuthController::refresh');

    $routes->post('logout','AuthController::logout',['filter' => 'auth']);

    // Password management
    $routes->post(
        'forgot-password',
        'AuthController::forgotPassword'
    );

    $routes->post(
        'reset-password',
        'AuthController::resetPassword'
    );

    // Authenticated endpoints
    $routes->group('auth', ['filter' => 'auth'], static function ($routes) {
        $routes->get('me', 'AuthController::me');
    });

    // Patient endpoints
    $routes->group('patients', [
        'filter' => ['auth', 'permission:patients.view'],
    ], static function ($routes) {
        $routes->get('', 'PatientController::index');
        $routes->get('(:num)', 'PatientController::show/$1');
    });

    // User management routes
    $routes->group('users', [
        'filter' => ['auth'],
    ], static function ($routes) {

        // View users
        $routes->get(
            '',
            'UserController::index',
            ['filter' => 'permission:users.view']
        );

        $routes->get(
            '(:num)',
            'UserController::show/$1',
            ['filter' => 'permission:users.view']
        );

        // Create user
        $routes->post(
            '',
            'UserController::create',
            ['filter' => 'permission:users.create']
        );

        // Update user
        $routes->put(
            '(:num)',
            'UserController::update/$1',
            ['filter' => 'permission:users.update']
        );

        // Deactivate user
        $routes->patch(
            '(:num)/deactivate',
            'UserController::deactivate/$1',
            ['filter' => 'permission:users.deactivate']
        );

        // Assign roles
        $routes->put(
            '(:num)/roles',
            'UserController::assignRoles/$1',
            ['filter' => 'permission:roles.manage']
        );
    });
});
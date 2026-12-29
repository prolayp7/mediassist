<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->get('/', 'Home::index');

$routes->group('api/v1', [
    'namespace' => 'App\Controllers\Api',
], static function ($routes) {

    /*
    |--------------------------------------------------------------------------
    | Authentication Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('auth', static function ($routes) {

        // Public authentication endpoints
        $routes->post('login', 'AuthController::login');

        $routes->get('csrf', 'AuthController::csrf');

        $routes->post('refresh', 'AuthController::refresh', [
            'filter' => 'csrf-protection',
        ]);

        $routes->post('logout', 'AuthController::logout', [
            'filter' => ['auth', 'csrf-protection'],
        ]);

        // Password management
        $routes->post(
            'forgot-password',
            'AuthController::forgotPassword'
        );

        $routes->post(
            'reset-password',
            'AuthController::resetPassword'
        );

        $routes->post('change-password', 'AuthController::changePassword', [
            'filter' => 'auth',
        ]);

        // Authenticated endpoints
        $routes->get('me', 'AuthController::me', [
            'filter' => 'auth',
        ]);
    });


    /*
    |--------------------------------------------------------------------------
    | Patient Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('patients', [
        'filter' => ['auth', 'permission:patients.view'],
    ], static function ($routes) {

        $routes->get('', 'PatientController::index');

        $routes->get(
            '(:num)',
            'PatientController::show/$1'
        );
    });


    /*
    |--------------------------------------------------------------------------
    | User Management Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('users', [
        'filter' => ['auth'],
    ], static function ($routes) {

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

        $routes->post(
            '',
            'UserController::create',
            ['filter' => 'permission:users.create']
        );

        $routes->put(
            '(:num)',
            'UserController::update/$1',
            ['filter' => 'permission:users.update']
        );

        $routes->patch(
            '(:num)/deactivate',
            'UserController::deactivate/$1',
            ['filter' => 'permission:users.deactivate']
        );

        $routes->put(
            '(:num)/roles',
            'UserController::assignRoles/$1',
            ['filter' => 'permission:roles.manage']
        );
    });
});
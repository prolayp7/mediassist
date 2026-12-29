<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

$routes->group('api/v1', [
    'namespace' => 'App\Controllers\Api',
], static function ($routes) {

    // Public endpoint
    $routes->post('auth/login', 'AuthController::login');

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

    // User management endpoints
    $routes->group('users', [
        'filter' => ['auth', 'permission:users.view'],
    ], static function ($routes) {
        $routes->get('', 'UserController::index');
    });
});
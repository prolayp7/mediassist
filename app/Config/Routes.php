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

    $routes->group('patients', static function ($routes) {

        // Patient self-service.
        $routes->get(
            'me',
            'PatientController::me',
            ['filter' => 'auth']
        );

        $routes->put(
            'me',
            'PatientController::updateMe',
            ['filter' => 'auth']
        );

        // Administrative patient management.
        $routes->post(
            '/',
            'PatientController::create',
            ['filter' => ['auth', 'permission:patients.manage']]
        );

        $routes->get(
            '(:num)',
            'PatientController::show/$1',
            ['filter' => ['auth', 'permission:patients.view']]
        );

        $routes->put(
            '(:num)',
            'PatientController::update/$1',
            ['filter' => ['auth', 'permission:patients.manage']]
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


    /*
    |--------------------------------------------------------------------------
    | Doctor Management Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('doctors', static function ($routes) {

        // Register doctor
        $routes->post(
            '/',
            'DoctorController::register',
            ['filter' => ['auth', 'permission:doctors.manage']]
        );

        // Retrieve doctor profile
        $routes->get(
            '(:num)',
            'DoctorController::show/$1',
            ['filter' => ['auth', 'permission:doctors.view']]
        );

        // Update doctor profile
        $routes->put(
            '(:num)',
            'DoctorController::update/$1',
            ['filter' => ['auth', 'permission:doctors.manage']]
        );

        // Verify or reject doctor
        $routes->patch(
            '(:num)/verification',
            'DoctorController::verify/$1',
            ['filter' => ['auth', 'permission:doctors.manage']]
        );

        // Update doctor specializations
        $routes->put(
            '(:num)/specializations',
            'DoctorController::updateSpecializations/$1',
            ['filter' => ['auth', 'permission:doctors.manage']]
        );
    });


     /*
    |--------------------------------------------------------------------------
    | Doctor Availability Routes
    |--------------------------------------------------------------------------
    */

    $routes->group(
        'api/v1/doctors/(:num)/availability',
        [
            'filter' => 'auth'
        ],
        static function ($routes) {
            

            // Availability settings
            $routes->put(
                'settings',
                'Api\DoctorAvailabilityController::saveSettings/$1'
            );

            $routes->get(
                'settings',
                'Api\DoctorAvailabilityController::getSettings/$1'
            );

            // Weekly availability
            $routes->put(
                'weekly',
                'Api\DoctorAvailabilityController::replaceWeeklyAvailability/$1'
            );

            $routes->get(
                'weekly',
                'Api\DoctorAvailabilityController::getWeeklyAvailability/$1'
            );

            // Date-specific exceptions
            $routes->put(
                'exceptions/(:segment)',
                'Api\DoctorAvailabilityController::replaceDateExceptions/$1/$2'
            );

            $routes->get(
                'exceptions/(:segment)',
                'Api\DoctorAvailabilityController::getDateExceptions/$1/$2'
            );

            $routes->get(
                'slots',
                'Api\DoctorAvailabilityController::getAvailableSlots/$1'
            );
        }
    );


     /*
    |--------------------------------------------------------------------------
    | Appointment Management Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('appointments', static function ($routes) {

        // Patient endpoints.
        $routes->post(
            '/',
            'AppointmentController::create',
            ['filter' => 'auth']
        );

        $routes->get(
            'patient/me',
            'AppointmentController::patientAppointments',
            ['filter' => 'auth']
        );

        // Doctor endpoint.
        $routes->get(
            'doctor/me',
            'AppointmentController::doctorAppointments',
            ['filter' => 'auth']
        );

        // Appointment details endpoint.
        $routes->get(
            'appointments/(:num)',
            'AppointmentController::show/$1',
            ['filter' => 'auth']
        );

        // Appointment status management.
        $routes->patch(
            '(:num)/status',
            'AppointmentController::changeStatus/$1',
            ['filter' => 'auth']
        );

    });
});
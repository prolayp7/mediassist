<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */


/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// Protected dashboard.
$routes->get(
    '/',
    'Home::index',
    ['filter' => 'web-auth']
);

// Public authentication page.
$routes->get('login', 'Home::login');
$routes->get('forgot-password', 'Home::forgotPassword');
$routes->get('register', 'Home::register');
$routes->get(
    'consultations/(:num)',
    'Home::consultationDetails/$1',
    ['filter' => 'web-auth']
);
$routes->get(
    'admin/patients',
    'Admin\Patients::index',
    ['filter' => 'web-auth']
);

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

$routes->group('api/v1', [
    'namespace' => 'App\Controllers\Api',
], static function ($routes) {


    /*
    |--------------------------------------------------------------------------
    | Authentication Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('auth', static function ($routes) {

        $routes->get('session', 'AuthController::sessionStatus');

        // CSRF bootstrap - intentionally unprotected.
        $routes->post(
            'csrf',
            'AuthController::csrf'
        );

        $routes->get(
            'email-availability',
            'AuthController::checkEmailAvailability'
        );

        $routes->post('register', 'AuthController::register', [
            'filter' => 'csrf-protection:required',
        ]);

        // Login - CSRF always required.
        $routes->post(
            'login',
            'AuthController::login',
            ['filter' => 'csrf-protection:required']
        );

        // Refresh access and refresh tokens.
        $routes->post(
            'refresh',
            'AuthController::refresh',
            ['filter' => 'csrf-protection']
        );

        // Logout.
        $routes->post(
            'logout',
            'AuthController::logout',
            ['filter' => ['auth', 'csrf-protection']]
        );

        

        // Password management.
        $routes->post(
            'forgot-password',
            'AuthController::forgotPassword',
            ['filter' => 'csrf-protection:required']
        );

        $routes->post(
            'reset-password',
            'AuthController::resetPassword',
            ['filter' => 'csrf-protection:required']
        );

        $routes->post(
            'change-password',
            'AuthController::changePassword',
            ['filter' => ['auth', 'csrf-protection']]
        );

        // Authenticated user information.
        $routes->get(
            'me',
            'AuthController::me',
            ['filter' => 'auth']
        );


        // Administrative patient listing.
        $routes->get(
            '',
            'PatientController::index',
            ['filter' => [
                'auth',
                'permission:patients.view',
            ]]
        );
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
            ['filter' => ['auth', 'csrf-protection']]
        );

        // Administrative patient management.
        $routes->post(
            '',
            'PatientController::create',
            ['filter' => [
                'auth',
                'permission:patients.manage',
                'csrf-protection'
            ]]
        );

        $routes->get(
            '(:num)',
            'PatientController::show/$1',
            ['filter' => [
                'auth',
                'permission:patients.view'
            ]]
        );

        $routes->put(
            '(:num)',
            'PatientController::update/$1',
            ['filter' => [
                'auth',
                'permission:patients.manage',
                'csrf-protection'
            ]]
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
            ['filter' => [
                'permission:users.create',
                'csrf-protection'
            ]]
        );

        $routes->put(
            '(:num)',
            'UserController::update/$1',
            ['filter' => [
                'permission:users.update',
                'csrf-protection'
            ]]
        );

        $routes->patch(
            '(:num)/deactivate',
            'UserController::deactivate/$1',
            ['filter' => [
                'permission:users.deactivate',
                'csrf-protection'
            ]]
        );

        $routes->put(
            '(:num)/roles',
            'UserController::assignRoles/$1',
            ['filter' => [
                'permission:roles.manage',
                'csrf-protection'
            ]]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | Doctor Management Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('doctors', static function ($routes) {

        // Register doctor.
        $routes->post(
            '',
            'DoctorController::register',
            ['filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection'
            ]]
        );

        // Retrieve doctor profile.
        $routes->get(
            '(:num)',
            'DoctorController::show/$1',
            ['filter' => [
                'auth',
                'permission:doctors.view'
            ]]
        );

        // Update doctor profile.
        $routes->put(
            '(:num)',
            'DoctorController::update/$1',
            ['filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection'
            ]]
        );

        // Verify or reject doctor.
        $routes->patch(
            '(:num)/verification',
            'DoctorController::verify/$1',
            ['filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection'
            ]]
        );

        // Update doctor specializations.
        $routes->put(
            '(:num)/specializations',
            'DoctorController::updateSpecializations/$1',
            ['filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection'
            ]]
        );
    });


    /*
    |--------------------------------------------------------------------------
    | Doctor Availability Routes
    |--------------------------------------------------------------------------
    */

    $routes->group(
        'doctors/(:num)/availability',
        ['filter' => 'auth'],
        static function ($routes) {

            // Availability settings.
            $routes->put(
                'settings',
                'DoctorAvailabilityController::saveSettings/$1',
                ['filter' => 'csrf-protection']
            );

            $routes->get(
                'settings',
                'DoctorAvailabilityController::getSettings/$1'
            );

            // Weekly availability.
            $routes->put(
                'weekly',
                'DoctorAvailabilityController::replaceWeeklyAvailability/$1',
                ['filter' => 'csrf-protection']
            );

            $routes->get(
                'weekly',
                'DoctorAvailabilityController::getWeeklyAvailability/$1'
            );

            // Date-specific exceptions.
            $routes->put(
                'exceptions/(:segment)',
                'DoctorAvailabilityController::replaceDateExceptions/$1/$2',
                ['filter' => 'csrf-protection']
            );

            $routes->get(
                'exceptions/(:segment)',
                'DoctorAvailabilityController::getDateExceptions/$1/$2'
            );

            // Available slots.
            $routes->get(
                'slots',
                'DoctorAvailabilityController::getAvailableSlots/$1'
            );
        }
    );


    /*
    |--------------------------------------------------------------------------
    | Appointment Management Routes
    |--------------------------------------------------------------------------
    */

    $routes->group('appointments', static function ($routes) {

        // Create appointment.
        $routes->post(
            '',
            'AppointmentController::create',
            ['filter' => ['auth', 'csrf-protection']]
        );

        // Patient appointments.
        $routes->get(
            'patient/me',
            'AppointmentController::patientAppointments',
            ['filter' => 'auth']
        );

        // Doctor appointments.
        $routes->get(
            'doctor/me',
            'AppointmentController::doctorAppointments',
            ['filter' => 'auth']
        );

        // Appointment details.
        $routes->get(
            '(:num)',
            'AppointmentController::show/$1',
            ['filter' => 'auth']
        );

        // Appointment status management.
        $routes->patch(
            '(:num)/status',
            'AppointmentController::changeStatus/$1',
            ['filter' => ['auth', 'csrf-protection']]
        );
    });

});
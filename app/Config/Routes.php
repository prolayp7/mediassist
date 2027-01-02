<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 */

// ============================================================
// WEB ROUTES
// ============================================================

// Home
$routes->get('/', 'Home::index', [
    'filter' => 'web-auth',
]);

// Authentication pages
$routes->get('login', 'Home::login');
$routes->get('register', 'Home::register');
$routes->get('forgot-password', 'Home::forgotPassword');
$routes->get('reset-password', 'Home::resetPassword');

// Admin pages
$routes->get('admin/profile', 'Admin\Profile::index', [
    'filter' => [
        'web-auth',
        'web-permission:users.view',
    ],
]);

$routes->get('admin/patients', 'Admin\Patients::index', [
    'filter' => [
        'web-auth',
        'web-permission:users.view',
    ],
]);

$routes->get('admin/doctors', 'Admin\Doctors::index', [
    'filter' => [
        'web-auth',
        'web-permission:users.view',
        'web-permission:doctors.manage',
    ],
]);

$routes->get('admin/consultations', 'Admin\Consultations::index', [
    'filter' => [
        'web-auth',
        'web-permission:users.view',
        'web-permission:appointments.view',
    ],
]);

$routes->get('admin/mcp-audit', 'Admin\McpAudit::index', [
    'filter' => [
        'web-auth',
        'web-permission:users.view',
        'web-permission:audit.view',
    ],
]);

$routes->get('doctor/consultations', 'Doctor\Consultations::index', [
    'filter' => [
        'web-auth',
        'web-permission:appointments.view',
    ],
]);

$routes->get('doctor/profile', 'Doctor\Profile::index', [
    'filter' => 'web-auth',
]);

$routes->get('doctor/availability', 'Doctor\Availability::index', [
    'filter' => 'web-auth',
]);

$routes->get('doctors', 'Home::doctors', [
    'filter' => 'web-auth',
]);

$routes->get('profile', 'Home::profile', [
    'filter' => 'web-auth',
]);

// Consultation pages
$routes->get('consultations', 'Home::consultations', [
    'filter' => 'web-auth',
]);

$routes->get('consultations/(:num)', 'Home::consultationDetails/$1', [
    'filter' => 'web-auth',
]);

$routes->get('assistant', 'Home::assistant', [
    'filter' => 'web-auth',
]);


// ============================================================
// API V1 ROUTES
// ============================================================

$routes->group('api/v1', [
    'namespace' => 'App\Controllers\Api',
], static function ($routes) {

    $routes->group('agent', [
        'filter' => 'auth',
    ], static function ($routes) {
        $routes->post('conversations', 'AgentConversationController::create', [
            'filter' => 'csrf-protection',
        ]);
        $routes->post(
            'conversations/([A-Za-z0-9_-]+)/messages',
            'AgentConversationController::sendMessage/$1',
            ['filter' => 'csrf-protection']
        );
        $routes->get(
            'conversations/([A-Za-z0-9_-]+)/messages',
            'AgentConversationController::history/$1',
            ['filter' => 'auth']
        );
        $routes->post('voice/sessions', 'AgentVoiceController::start', [
            'filter' => 'csrf-protection',
        ]);
        $routes->post(
            'voice/sessions/([A-Za-z0-9_-]+)/close',
            'AgentVoiceController::close/$1',
            ['filter' => 'csrf-protection']
        );
        $routes->post(
            'voice/sessions/([A-Za-z0-9_-]+)/bind',
            'AgentVoiceController::bind/$1',
            ['filter' => 'csrf-protection']
        );
        $routes->get(
            'pending-actions',
            'AgentPendingActionController::index'
        );
        $routes->get(
            'pending-actions/([0-9]+)',
            'AgentPendingActionController::show/$1'
        );
        $routes->post(
            'pending-actions/([0-9]+)/approve',
            'AgentPendingActionController::approve/$1',
            ['filter' => 'csrf-protection']
        );
        $routes->post(
            'pending-actions/([0-9]+)/reject',
            'AgentPendingActionController::reject/$1',
            ['filter' => 'csrf-protection']
        );
    });

    $routes->group('agent/voice/tools', [
        'filter' => 'voice-tool-webhook',
    ], static function ($routes) {
        $routes->post(
            'list-available-slots',
            'AgentVoiceToolController::listAvailableSlots'
        );
        $routes->post(
            'get-my-consultations',
            'AgentVoiceToolController::getMyConsultations'
        );
        $routes->post(
            'get-consultation-status',
            'AgentVoiceToolController::getConsultationStatus'
        );
    });

    // --------------------------------------------------------
    // AUTHENTICATION ROUTES
    // --------------------------------------------------------

    $routes->group('auth', static function ($routes) {

        // CSRF
        $routes->post('csrf', 'AuthController::csrf');

        // Check registration email availability.
        $routes->get(
            'email-availability',
            'AuthController::checkEmailAvailability'
        );

        // Registration
        $routes->post('register', 'AuthController::register', [
            'filter' => 'csrf-protection:required',
        ]);

        // Login
        $routes->post('login', 'AuthController::login', [
            'filter' => 'csrf-protection:required',
        ]);

        // Session status
        $routes->get('session', 'AuthController::sessionStatus');

        // Refresh access token
        $routes->post('refresh', 'AuthController::refresh', [
            'filter' => 'csrf-protection',
        ]);

        // Logout
        $routes->post('logout', 'AuthController::logout', [
            'filter' => ['auth', 'csrf-protection'],
        ]);

        // Forgot password
        $routes->post('forgot-password', 'AuthController::forgotPassword', [
            'filter' => 'csrf-protection:required',
        ]);

        // Reset password
        $routes->post('reset-password', 'AuthController::resetPassword', [
            'filter' => 'csrf-protection:required',
        ]);

        // Change password
        $routes->post('change-password', 'AuthController::changePassword', [
            'filter' => ['auth', 'csrf-protection'],
        ]);

        // Current authenticated user
        $routes->get('me', 'AuthController::me', [
            'filter' => 'auth',
        ]);

                // --------------------------------------------------------
        // MCP ROUTES
        // --------------------------------------------------------

        // Exchange an authenticated MediAssist access token
        // for a short-lived MCP access token.
        $routes->post(
            'mcp-token',
            'AuthController::issueMcpToken',
            ['filter' => 'auth']
        );

        // Validate MCP access tokens.
        // Uses X-MCP-Service-Key authentication inside the controller.
        // Do not attach the normal auth filter.
        $routes->post(
            'mcp-introspect',
            'AuthController::mcpIntrospect'
        );
    });

    $routes->post(
        'knowledge/documents',
        'KnowledgeDocumentController::create',
        [
            'filter' => [
                'auth',
                'csrf-protection',
                'knowledge-management',
            ],
        ]
    );

    $routes->get(
        'internal/knowledge/documents/(:num)/versions/(:num)/file',
        'InternalKnowledgeFileController::read/$1/$2',
        [
            'filter' => 'delegated-internal',
        ]
    );

    $routes->post(
        'internal/knowledge/generations/authorize',
        'InternalGenerationAuthorizationController::verify',
        [
            'filter' => 'delegated-internal',
        ]
    );

    $routes->post(
        'internal/knowledge/indexing/results',
        'InternalIndexingResultController::receive',
        [
            'filter' => 'delegated-internal',
        ]
    );

    $routes->group(
        'internal/knowledge/indexing/execution',
        [
            'filter' => 'delegated-internal',
        ],
        static function ($routes) {
            $routes->post(
                'start',
                'InternalIndexingExecutionLifecycleController::start'
            );
            $routes->post(
                'progress',
                'InternalIndexingExecutionLifecycleController::progress'
            );
            $routes->post(
                'failure',
                'InternalIndexingExecutionLifecycleController::failure'
            );
        }
    );

    $routes->get(
        'internal/knowledge/operations/(:segment)/status',
        'InternalIndexingOperationStatusController::show/$1',
        [
            'filter' => 'delegated-internal',
        ]
    );

    // Stripe verifies this endpoint using the raw request body and signature.
    $routes->post(
        'webhooks/stripe',
        'StripeWebhookController::receive'
    );

    // --------------------------------------------------------
    // PAYMENT ROUTES
    // --------------------------------------------------------

    // Authenticated patient checkout details for an appointment.
    // The controller verifies appointment ownership and payment eligibility.
    $routes->group('payments', [
        'filter' => 'auth',
    ], static function ($routes) {

        $routes->get(
            'appointments/(:num)/checkout',
            'PaymentController::appointmentCheckout/$1'
        );
    });

    // --------------------------------------------------------
    // PATIENT ROUTES
    // --------------------------------------------------------

    $routes->group('patients', static function ($routes) {

        // Administrative patient listing
        // GET /api/v1/patients
        $routes->get('', 'PatientController::index', [
            'filter' => [
                'auth',
                'permission:patients.view',
            ],
        ]);

        $routes->get('export/excel', 'PatientController::exportExcel', [
            'filter' => [
                'auth',
                'permission:patients.view',
            ],
        ]);

        $routes->get('export/pdf', 'PatientController::exportPdf', [
            'filter' => [
                'auth',
                'permission:patients.view',
            ],
        ]);

        $routes->get('(:num)/picture', 'PatientController::picture/$1', [
            'filter' => [
                'auth',
                'permission:patients.view',
            ],
        ]);

        $routes->get('me/picture', 'PatientController::myPicture', [
            'filter' => 'auth',
        ]);

        $routes->post('me/picture', 'PatientController::updateMyPicture', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);

        // Authenticated patient's own profile
        $routes->get('me', 'PatientController::me', [
            'filter' => 'auth',
        ]);

        $routes->put('me', 'PatientController::updateMe', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);

        $routes->delete('(:num)', 'PatientController::softDelete/$1', [
            'filter' => [
                'auth',
                'permission:patients.manage',
                'csrf-protection',
            ],
        ]);

        $routes->patch('(:num)/restore', 'PatientController::restore/$1', [
            'filter' => [
                'auth',
                'permission:patients.manage',
                'csrf-protection',
            ],
        ]);

        // Create patient
        $routes->post('', 'PatientController::create', [
            'filter' => [
                'auth',
                'permission:patients.manage',
                'csrf-protection',
            ],
        ]);

        // View patient
        $routes->get('(:num)', 'PatientController::show/$1', [
            'filter' => [
                'auth',
                'permission:patients.view',
            ],
        ]);

        // Update patient
        $routes->put('(:num)', 'PatientController::update/$1', [
            'filter' => [
                'auth',
                'permission:patients.manage',
                'csrf-protection',
            ],
        ]);
    });


    // --------------------------------------------------------
    // USER MANAGEMENT ROUTES
    // --------------------------------------------------------

    $routes->group('users', [
        'filter' => 'auth',
    ], static function ($routes) {

        // List users
        $routes->get('', 'UsersController::index', [
            'filter' => 'permission:users.view',
        ]);

        // View user
        $routes->get('(:num)', 'UsersController::show/$1', [
            'filter' => 'permission:users.view',
        ]);

        // Create user
        $routes->post('', 'UsersController::create', [
            'filter' => [
                'permission:users.create',
                'csrf-protection',
            ],
        ]);

        // Update user
        $routes->put('(:num)', 'UsersController::update/$1', [
            'filter' => [
                'permission:users.update',
                'csrf-protection',
            ],
        ]);

        // Deactivate user
        $routes->patch('(:num)/deactivate', 'UsersController::deactivate/$1', [
            'filter' => [
                'permission:users.deactivate',
                'csrf-protection',
            ],
        ]);

        // Assign roles
        $routes->put('(:num)/roles', 'UsersController::updateRoles/$1', [
            'filter' => [
                'permission:roles.manage',
                'csrf-protection',
            ],
        ]);
    });


    // --------------------------------------------------------
    // DOCTOR ROUTES
    // --------------------------------------------------------

    $routes->group('doctors', static function ($routes) {

        $routes->get('me/picture', 'DoctorController::myPicture', [
            'filter' => 'auth',
        ]);

        $routes->post('me/picture', 'DoctorController::updateMyPicture', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);

        $routes->get('me', 'DoctorController::me', [
            'filter' => 'auth',
        ]);

        $routes->put('me', 'DoctorController::updateMe', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);

        $routes->get('directory', 'DoctorController::directory', [
            'filter' => 'auth',
        ]);

        $routes->get('(:num)/picture', 'DoctorController::picture/$1', [
            'filter' => [
                'auth',
                'permission:doctors.view',
            ],
        ]);

        $routes->get(
            '(:num)/availability/slots',
            'DoctorAvailabilityController::getAvailableSlots/$1',
            ['filter' => 'auth']
        );

        $routes->get('', 'DoctorController::index', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
            ],
        ]);

        $routes->get('export/excel', 'DoctorController::exportExcel', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
            ],
        ]);

        $routes->get('export/pdf', 'DoctorController::exportPdf', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
            ],
        ]);

        $routes->delete('(:num)', 'DoctorController::softDelete/$1', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection',
            ],
        ]);

        $routes->patch('(:num)/restore', 'DoctorController::restore/$1', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection',
            ],
        ]);

        // Create doctor
        $routes->post('', 'DoctorController::create', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection',
            ],
        ]);

        // View doctor
        $routes->get('(:num)', 'DoctorController::show/$1', [
            'filter' => [
                'auth',
                'permission:doctors.view',
            ],
        ]);

        // Update doctor
        $routes->put('(:num)', 'DoctorController::update/$1', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection',
            ],
        ]);

        // Verify doctor
        $routes->patch('(:num)/verification', 'DoctorController::updateVerification/$1', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection',
            ],
        ]);

        // Update doctor specializations
        $routes->put('(:num)/specializations', 'DoctorController::updateSpecializations/$1', [
            'filter' => [
                'auth',
                'permission:doctors.manage',
                'csrf-protection',
            ],
        ]);
    });


    // --------------------------------------------------------
    // DOCTOR AVAILABILITY ROUTES
    // --------------------------------------------------------

    $routes->group('doctors/availability', [
        'filter' => 'auth',
    ], static function ($routes) {

        // Update availability settings
        $routes->put('settings', 'DoctorAvailabilityController::updateSettings', [
            'filter' => 'csrf-protection',
        ]);

        // Update weekly availability
        $routes->put('weekly', 'DoctorAvailabilityController::updateWeekly', [
            'filter' => 'csrf-protection',
        ]);

        // Update availability exceptions
        $routes->put('exceptions', 'DoctorAvailabilityController::updateExceptions', [
            'filter' => 'csrf-protection',
        ]);

        // Get availability settings
        $routes->get('settings', 'DoctorAvailabilityController::getSettings');

        // Get weekly availability
        $routes->get('weekly', 'DoctorAvailabilityController::getWeekly');

        // Get availability exceptions
        $routes->get('exceptions', 'DoctorAvailabilityController::getExceptions');

    });


    // --------------------------------------------------------
    // APPOINTMENT / CONSULTATION ROUTES
    // --------------------------------------------------------

    $routes->group('appointments', static function ($routes) {

        // Hold one published slot and create its server-priced payment intent.
        $routes->post('hold', 'AppointmentController::hold', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);

        // Administrator consultation list.
        $routes->get('admin', 'AppointmentController::adminAppointments', [
            'filter' => [
                'auth',
                'permission:appointments.view',
            ],
        ]);

        // Create appointment
        $routes->post('', 'AppointmentController::create', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);

        // Patient's appointments
        $routes->get('patient/me', 'AppointmentController::patientAppointments', [
            'filter' => 'auth',
        ]);

        // Doctor's appointments
        $routes->get('doctor/me', 'AppointmentController::doctorAppointments', [
            'filter' => 'auth',
        ]);

        // View appointment
        $routes->get('(:num)', 'AppointmentController::show/$1', [
            'filter' => 'auth',
        ]);

        // Update appointment status
        $routes->patch('(:num)/status', 'AppointmentController::updateStatus/$1', [
            'filter' => [
                'auth',
                'csrf-protection',
            ],
        ]);
    });


    // MCP Audit Reporting
    $routes->group('mcp-audit', [
        'filter' => 'auth',
    ], static function ($routes) {
        $routes->get('tool-logs', 'McpAuditReportingController::toolLogs', [
            'filter' => 'permission:audit.view',
        ]);

        $routes->get('auth-logs', 'McpAuditReportingController::authLogs', [
            'filter' => 'permission:audit.view',
        ]);
    });
    

});
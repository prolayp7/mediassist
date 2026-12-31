# MediAssist

**AI-Powered Healthcare Consultation & Patient Assistance Platform**

MediAssist is a healthcare consultation platform designed to connect patients with healthcare professionals and provide intelligent assistance through AI-powered workflows.

The application follows a two-service architecture:

- **MediAssist:** Core healthcare application built with CodeIgniter 4.
- **MediAssist AI:** Dedicated AI service built with Python and FastAPI.

The goal is to combine a traditional, secure healthcare management system with modern AI capabilities such as Retrieval-Augmented Generation (RAG), embeddings, vector search, AI agents, and Model Context Protocol (MCP).

---

## 1. Project Objectives

The platform aims to provide:

- Patient registration and account management.
- Doctor and healthcare professional management.
- Doctor specializations and availability management.
- Appointment scheduling and management.
- Consultation and prescription management.
- AI-powered patient assistance.
- Healthcare knowledge retrieval using RAG.
- AI agents capable of interacting with application services.
- MCP-based integration between AI services and the core application.
- Role-based access control and secure authorization.

**Important:** AI-generated information is intended to assist patients and healthcare professionals. It must not independently diagnose patients, prescribe medication, or make clinical decisions.

---

## 2. Repository Architecture

The application is divided into two independent repositories.

| Repository | Technology | Responsibility |
|---|---|---|
| `mediassist` | CodeIgniter 4, PHP, MySQL | Core healthcare application |
| `mediassist-ai` | Python, FastAPI | AI services, RAG, agents, MCP and vector search |

### 2.1 MediAssist – Core Application

Repository: `mediassist`

Technology stack:

- PHP 8.3+
- CodeIgniter 4
- MySQL 8
- Bootstrap 5
- JavaScript
- AJAX
- PHPUnit
- Composer

Responsibilities:

- Authentication and user management.
- Role and permission management.
- Patient management.
- Doctor management.
- Appointment management.
- Consultation management.
- Prescription management.
- Application business logic.
- Data validation and authorization.
- Communication with the AI service.

### 2.2 MediAssist AI – AI Service

Repository: `mediassist-ai`

Planned technology stack:

- Python
- FastAPI
- Pydantic
- LangGraph
- MCP SDK
- Embedding models
- Qdrant
- LLM APIs

Responsibilities:

- LLM integration.
- Prompt management.
- Structured AI responses.
- Retrieval-Augmented Generation (RAG).
- Document ingestion and processing.
- Text chunking and embeddings.
- Vector database integration.
- AI agents and tool calling.
- MCP server implementation.
- AI response evaluation and monitoring.

### 2.3 High-Level Architecture

```text
                    PATIENT / DOCTOR / ADMIN
                              |
                              v
                    MediAssist Application
                         CodeIgniter 4
                              |
              +---------------+----------------+
              |                                |
              v                                v
       MySQL Database                   Internal API
                                               |
                                               v
                                      MediAssist AI
                                        FastAPI
                                               |
                   +---------------------------+------------------+
                   |                           |                  |
                   v                           v                  v
                LLM API                    RAG Engine          MCP Server
                   |                           |                  |
                   v                           v                  v
             AI Responses                 Qdrant Vector      CI4 Internal
                                             Database             APIs
```

### 2.4 Architectural Responsibilities

The CodeIgniter application remains the source of truth for all business data and operations.

The FastAPI service handles AI-related processing and communicates with the core application through authenticated internal APIs.

The AI service must not directly modify core application database records.

Sensitive operations, such as appointment booking and cancellation, must be validated by the CodeIgniter application. Explicit user confirmation is required before executing such operations.

---

## 3. Database Design

The initial database implementation focuses on authentication and authorization.

### 3.1 Implemented Tables

| Table | Purpose |
|---|---|
| `users` | Stores application users |
| `roles` | Stores application roles |
| `permissions` | Stores available application permissions |
| `user_roles` | Maps users to roles |
| `role_permissions` | Maps roles to permissions |

### 3.2 Users Table

The `users` table stores the basic identity and authentication information.

Important fields:

| Field | Description |
|---|---|
| `id` | Primary key |
| `name` | User's full name |
| `email` | Unique email address |
| `password_hash` | Hashed password |
| `phone` | Contact number |
| `status` | Account status |
| `email_verified_at` | Email verification timestamp |
| `created_at` | Creation timestamp |
| `updated_at` | Last update timestamp |

Indexes:

- Unique index on `email`.
- Index on `phone`.
- Index on `status`.
- Index on `created_at`.

### 3.3 Roles and Permissions

The application uses Role-Based Access Control (RBAC).

Initial roles:

- `super-admin`
- `admin`
- `doctor`
- `patient`

Permissions follow a module-based naming convention.

Examples:

```text
platform.manage

users.view
users.create
users.update
users.deactivate

roles.view
roles.manage

permissions.view

doctors.view
doctors.manage

patients.view
patients.manage

appointments.view
appointments.create
appointments.update
appointments.cancel

consultations.view
consultations.manage

reports.view
settings.manage

knowledge.manage
audit.view
```

### 3.4 Database Relationships

```text
users
  |
  | 1:N
  |
user_roles
  |
  | N:1
  |
roles
  |
  | 1:N
  |
role_permissions
  |
  | N:1
  |
permissions
```

The pivot tables use surrogate primary keys and composite unique constraints to prevent duplicate assignments.

Foreign keys are configured with cascading deletes.

---

## 4. Database Migrations

The following migrations have been implemented:

- Create users table.
- Create roles table.
- Create permissions table.
- Create user_roles table.
- Create role_permissions table.
- Add additional indexes to users table.

Run all pending migrations:

```bash
php spark migrate
```

Rollback the latest migration batch:

```bash
php spark migrate:rollback
```

Check migration status:

```bash
php spark migrate:status
```

### Consultation payment operations

Configure the Stripe test keys and webhook signing secret in `.env`; do not
commit those values. Configure the webhook endpoint
`POST /api/v1/webhooks/stripe` for
`payment_intent.succeeded`, `payment_intent.payment_failed`,
`payment_intent.processing`, `payment_intent.canceled`, `charge.refunded`,
and `refund.updated`.

Run the 10-minute unpaid-hold expiry worker every minute. It cancels the
PaymentIntent with Stripe before releasing the slot, and leaves the hold in
place if Stripe cannot confirm that the payment is unpaid:

```cron
* * * * * cd /path/to/mediassist && /usr/bin/php spark consultations:expire-holds >> writable/logs/consultation-hold-expiry.log 2>&1
```

The batch size can be supplied as an argument, for example
`php spark consultations:expire-holds 250`. Refunds that Stripe has not yet
completed can be retried with
`php spark consultations:retry-refunds 100`. Compare recent and non-terminal
local payments with Stripe using
`php spark consultations:reconcile-payments 100`; a non-zero exit code means
one or more mismatches need review.

Pending refund retries may be scheduled every five minutes with
`*/5 * * * * cd /path/to/mediassist && /usr/bin/php spark consultations:retry-refunds >> writable/logs/consultation-refunds.log 2>&1`.

For local webhook testing, forward Stripe test events to
`http://localhost:8080/api/v1/webhooks/stripe` with Stripe CLI and configure
the CLI-provided signing secret in the local `.env`.

Run the refund policy unit tests with
`vendor/bin/phpunit -c phpunit.dist.xml tests/app/Services/CancellationRefundPolicyTest.php`.
The MySQL slot-lock concurrency test requires a separately configured test
database whose name includes `test` or `testing`; run it with
`MEDIASSIST_RUN_MYSQL_CONCURRENCY_TEST=1 vendor/bin/phpunit -c phpunit.dist.xml tests/app/Services/ConsultationSlotClaimConcurrencyTest.php`.
This test uses and drops only a uniquely named temporary test table.

For a full checkout smoke test, use a test patient and future doctor slot,
forward Stripe test webhooks as described above, and complete checkout with
Stripe's test card `4242 4242 4242 4242`. Verify that the appointment becomes
`confirmed` only after the signed success webhook and its slot becomes
`booked`. Repeat with a declined test card, then cancel one paid appointment
more than 24 hours ahead and verify a full refund. Keep these checks on a test
database and Stripe test mode.

---

## 5. Database Seeders

The initial application roles, permissions, role assignments, and administrator account are managed through seeders.

Implemented seeders:

| Seeder | Responsibility |
|---|---|
| `RoleSeeder` | Creates application roles |
| `PermissionSeeder` | Creates application permissions |
| `RolePermissionSeeder` | Assigns permissions to roles |
| `UserSeeder` | Creates the initial super administrator |
| `DatabaseSeeder` | Executes all seeders in the correct order |

### Seeder Execution Order

```text
DatabaseSeeder
    |
    +-- RoleSeeder
    |
    +-- PermissionSeeder
    |
    +-- RolePermissionSeeder
    |
    +-- UserSeeder
```

Run all seeders:

```bash
php spark db:seed DatabaseSeeder
```

### Super Administrator Configuration

The initial administrator credentials are configured through environment variables.

Add the following to `.env`:

```dotenv
MEDIASSIST_SUPER_ADMIN_EMAIL=admin@example.com
MEDIASSIST_SUPER_ADMIN_PASSWORD=ChangeThisToAStrongPassword
```

The password is hashed using PHP's `password_hash()` function before being stored.

The administrator is assigned the `super-admin` role.

Seeders are designed to avoid creating duplicate records when executed multiple times.

**Security note:** Do not commit real administrator credentials or production secrets to version control. Production administrator provisioning should be handled through a controlled bootstrap process.

---

## 6. Application Models

The initial database models have been implemented.

| Model | Database Table | Responsibility |
|---|---|---|
| `UserModel` | `users` | User data and user lookup |
| `RoleModel` | `roles` | Role management and user-role lookup |
| `PermissionModel` | `permissions` | Permission lookup and retrieval |
| `UserRoleModel` | `user_roles` | User-role assignments |
| `RolePermissionModel` | `role_permissions` | Role-permission assignments |

### 6.1 UserModel

Implemented functionality:

- Find user by email.
- Find active user by email.
- Find public user information by ID.

The public user lookup deliberately excludes `password_hash`.

### 6.2 RoleModel

Implemented functionality:

- Find role by slug.
- Retrieve roles assigned to a user.

### 6.3 PermissionModel

Implemented functionality:

- Find permission by slug.
- Retrieve permissions assigned to a role.
- Retrieve all permissions assigned to a user.
- Avoid duplicate permissions when a user has multiple roles.

### 6.4 UserRoleModel

Implemented functionality:

- Assign a role to a user.
- Remove a role from a user.
- Check existing assignments before inserting.

### 6.5 RolePermissionModel

Implemented functionality:

- Assign a permission to a role.
- Remove a permission from a role.
- Check existing assignments before inserting.

The database unique constraints provide an additional layer of protection against duplicate assignments.

---

## 7. Automated Testing

PHPUnit is used for automated application testing.

The testing foundation has been configured using CodeIgniter's testing utilities.

### 7.1 Testing Structure

```text
tests/
├── app/
│   ├── Models/
│   │   ├── UserModelTest.php
│   │   ├── RoleModelTest.php
│   │   ├── PermissionModelTest.php
│   │   ├── UserRoleModelTest.php
│   │   └── RolePermissionModelTest.php
│   │
│   ├── Services/
│   │   ├── AuthenticationServiceTest.php
│   │   └── AuthorizationServiceTest.php
│   │
│   └── Controllers/
│       └── AuthControllerTest.php
│
└── _support/
    └── Database/
        └── Seeds/
            └── TestSeeder.php
```

The model test classes are being implemented incrementally. The services and controller tests shown above represent the planned test structure.

### 7.2 Testing Tools

- PHPUnit
- `CodeIgniter\Test\CIUnitTestCase`
- `CodeIgniter\Test\DatabaseTestTrait`

Database-related tests use migration and refresh support to maintain test isolation.

### 7.3 Test Database

Automated tests must use a separate database.

Example `.env` configuration:

```dotenv
database.tests.hostname = localhost
database.tests.database = mediassist_test
database.tests.username = your_mysql_username
database.tests.password = your_mysql_password
database.tests.DBDriver = MySQLi
database.tests.DBPrefix =
database.tests.port = 3306
```

Never run automated database tests against production data.

### 7.4 Running Tests

Run all tests:

```bash
vendor/bin/phpunit
```

Run a specific test class:

```bash
vendor/bin/phpunit tests/app/Models/UserModelTest.php
```

### 7.5 Current Testing Progress

| Test Class | Status |
|---|---|
| `UserModelTest` | Passed |
| `RoleModelTest` | Implemented |
| `PermissionModelTest` | Implemented |
| `UserRoleModelTest` | Implemented |
| `RolePermissionModelTest` | Implemented |
| `AuthenticationServiceTest` | Pending |
| `AuthorizationServiceTest` | Pending |
| `AuthControllerTest` | Pending |

---

## 8. Development Setup

### Requirements

- PHP 8.3 or later
- Composer
- MySQL 8
- Node.js (if frontend asset tooling is used)
- Git

### Installation

Clone the repository:

```bash
git clone <your-mediassist-repository-url>
cd mediassist
```

Install PHP dependencies:

```bash
composer install
```

Create the environment configuration:

```bash
cp env .env
```

Configure the application environment and database connection in `.env`.

Example:

```dotenv
CI_ENVIRONMENT = development

app.baseURL = 'http://localhost:8080/'

database.default.hostname = localhost
database.default.database = mediassist
database.default.username = your_mysql_username
database.default.password = your_mysql_password
database.default.DBDriver = MySQLi
database.default.DBPrefix =
database.default.port = 3306
```

Create the database in MySQL before running migrations.

Run migrations:

```bash
php spark migrate
```

Run seeders:

```bash
php spark db:seed DatabaseSeeder
```

Start the development server:

```bash
php spark serve
```

The application will be available at:

```text
http://localhost:8080
```

---

## 9. Security Considerations

Security is a core requirement because MediAssist handles healthcare-related information.

The application follows these principles:

- Passwords must be securely hashed.
- Authentication and authorization must be separated.
- Role-based permissions must be enforced on protected endpoints.
- Sensitive patient information must not be exposed through public API responses.
- AI services must communicate with the core application through authenticated APIs.
- AI-generated content must never be treated as authorization.
- Sensitive operations must require explicit confirmation.
- Application actions should be auditable.
- Database access must use validated application operations.
- API inputs and outputs must be validated.

RBAC permissions alone are not sufficient for patient-data access. Object-level authorization must also ensure that users can only access records they are permitted to see.

---

## 10. Planned Development Roadmap

The following modules are planned for subsequent development.

### Phase 1 – Authentication and Authorization

- [x] Create users table.
- [x] Create roles table.
- [x] Create permissions table.
- [x] Create user-role relationship.
- [x] Create role-permission relationship.
- [x] Implement initial seeders.
- [x] Implement initial database models.
- [x] Establish PHPUnit testing foundation.
- [ ] Implement authentication service.
- [ ] Implement login and logout.
- [ ] Implement JWT-based authentication.
- [ ] Implement authorization service.
- [ ] Implement permission middleware/filters.
- [ ] Add authentication and authorization tests.

### Phase 2 – Core Healthcare Modules

- [ ] Patient management.
- [ ] Doctor management.
- [ ] Doctor specialization management.
- [ ] Doctor availability management.
- [ ] Appointment scheduling.
- [ ] Consultation management.
- [ ] Prescription management.
- [ ] Notifications.

### Phase 3 – AI Service Foundation

Repository: `mediassist-ai`

- [ ] Initialize FastAPI application.
- [ ] Configure Pydantic schemas.
- [ ] Integrate LLM provider.
- [ ] Implement embedding generation.
- [ ] Integrate Qdrant.
- [ ] Implement document ingestion.
- [ ] Implement text chunking.
- [ ] Implement vector search.
- [ ] Implement RAG pipeline.
- [ ] Implement source attribution.

### Phase 4 – Agentic AI and MCP

- [ ] Implement AI agent workflows.
- [ ] Integrate LangGraph.
- [ ] Implement MCP server.
- [ ] Expose approved application tools through MCP.
- [ ] Integrate AI service with CodeIgniter internal APIs.
- [ ] Implement appointment assistance workflow.
- [ ] Implement healthcare knowledge assistant.
- [ ] Implement doctor consultation preparation summaries.
- [ ] Add human approval for sensitive actions.
- [ ] Implement AI evaluation and monitoring.

### Phase 5 – Deployment and Production Readiness

- [ ] Dockerize both applications.
- [ ] Configure production environments.
- [ ] Implement CI/CD pipelines.
- [ ] Configure application logging.
- [ ] Implement audit logging.
- [ ] Configure monitoring.
- [ ] Perform security testing.
- [ ] Optimize database queries.
- [ ] Perform API and AI performance testing.

---

## 11. Development Principles

The project follows these architectural principles:

1. **Separation of concerns:** Core business logic and AI processing remain independent.
2. **Single source of truth:** MySQL managed by CodeIgniter remains the source of truth for application data.
3. **API-first integration:** The AI service communicates with the main application through authenticated APIs.
4. **Secure by design:** Authentication, authorization, data privacy, and auditability are considered from the beginning.
5. **Human-in-the-loop:** Sensitive actions require user confirmation.
6. **Explainable AI:** AI-generated answers should provide supporting knowledge sources wherever applicable.
7. **Testability:** Models, services, controllers, and AI workflows should be covered by automated tests.
8. **Scalability:** The two services can evolve independently as application requirements grow.

---

## 12. Project Status

**Current development stage: Initial Database, RBAC Foundation, Models and Testing**

Completed:

- Two-repository architecture defined.
- CodeIgniter 4 core application selected.
- FastAPI AI service architecture defined.
- Initial database schema implemented.
- Database migrations implemented.
- Initial roles and permissions defined.
- Database seeders implemented.
- Initial super administrator provisioning implemented.
- Five initial database models implemented.
- PHPUnit testing foundation established.
- User model automated tests successfully executed.
- Additional model test classes implemented.

**Next development milestone:** Implement the authentication and authorization services, followed by login/logout endpoints and protected application routes.

---

## License

This project is currently under development. Licensing details will be added later.
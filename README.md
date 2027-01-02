# MediAssist

**AI-Powered Healthcare Consultation & Patient Assistance Platform**

MediAssist is a healthcare consultation platform designed to connect patients with healthcare professionals and provide intelligent assistance through AI-powered workflows.

The system is split into three independently maintained services:

- **MediAssist:** Core healthcare application built with CodeIgniter v4.7.7.
- **MediAssist MCP:** Python MCP server that exposes selected MediAssist APIs
  to MCP-compatible AI clients.
- **MediAssist AI:** Dedicated Python/FastAPI RAG document-processing and
  indexing service.

PHP/MySQL remains authoritative for healthcare business records and access
control. The MCP server and AI service are separate integrations with the PHP
API; the MCP server does not currently call the AI service directly.

---

## Contents

- [Project objectives](#1-project-objectives)
- [Repository architecture and diagrams](#2-repository-architecture)
- [MCP Inspector screenshots](#mcp-inspector-screenshots)
- [Project structure and file responsibilities](#26-project-structure-and-file-responsibilities)
- [Database design and migrations](#3-database-design)
- [Seeders and models](#5-database-seeders)
- [Automated tests](#7-automated-testing)
- [Setup and run commands](#8-development-setup)
- [Key and secret generation](#9-key-and-secret-generation)
- [Security](#10-security-considerations)
- [Resolved issues](#11-resolved-issues-recorded-in-git-history)
- [Coding standards](#12-coding-standards-and-contribution-workflow)
- [Current status](#13-current-project-status)
- [Assessment implementation status](docs/README.md)
- [Common integration errors](#14-common-integration-errors-and-troubleshooting)

## 1. Project Objectives

The platform aims to provide:

- Patient registration and account management.
- Doctor and healthcare professional management.
- Doctor specializations and availability management.
- Appointment scheduling and management.
- Consultation and prescription management.
- AI-assisted workflows and healthcare knowledge management.
- Knowledge-document indexing and, as future product work, retrieval experiences.
- MCP tools for selected, authorized MediAssist business APIs.
- Role-based access control and secure authorization.

**Important:** AI-generated information is intended to assist patients and healthcare professionals. It must not independently diagnose patients, prescribe medication, or make clinical decisions.

---

## 2. Repository Architecture

The platform is divided into three repositories.

| Repository | Technology | Responsibility |
|---|---|---|
| `mediassist` | CodeIgniter v4.7.7, PHP, MySQL | Core healthcare application, API, authorization, payments, knowledge metadata and operation lifecycle |
| `mediassist-mcp` | Python, FastAPI, MCP SDK | MCP transport, tools, user-token verification, API client, rate limits and tool audit |
| `mediassist-ai` | Python, FastAPI | Authorized document processing, embeddings and Qdrant indexing |

### 2.1 MediAssist – Core Application

Technology stack:

- PHP 8.2+ (see `composer.json`), CodeIgniter v4.7.7 and Composer
- MySQL with the MySQLi driver
- Bootstrap, JavaScript and AJAX for the application UI
- PHPUnit for automated tests

Responsibilities include user and role management, patient/doctor/appointment
workflows, payment operations, authorization, MySQL persistence, and
authenticated internal APIs for MCP and AI integrations.

### 2.2 MediAssist AI – RAG AI Service

Repository: [`prolayp7/mediassist-ai`](https://github.com/prolayp7/mediassist-ai)

The current service uses Python 3.11+, FastAPI, Pydantic Settings, HTTPX,
Gemini embeddings, and Qdrant. It extracts, normalizes, and chunks authorized
documents, embeds the chunks, and indexes vectors in an authorized generation
collection. It calls PHP for generation authorization, private-file transfer,
execution lifecycle callbacks, and result submission.

The current AI service does not implement MCP and does not expose a
patient-facing chat or RAG query endpoint.

### 2.3 MediAssist MCP – MCP Server

Repository: [`prolayp7/mediassist-mcp`](https://github.com/prolayp7/mediassist-mcp)

The MCP service exposes approved business tools over Streamable HTTP. It
forwards requests to PHP APIs rather than connecting to MySQL. It verifies MCP
user access tokens through a PHP introspection endpoint using a separate
service secret, applies tool-level rate limits, and records tool/authentication
audit events. Refer to that repository's README for its complete tool catalog.

### 2.4 High-Level Architecture

```mermaid
flowchart LR
    U["Patient / doctor / admin"] --> Web["MediAssist web application"]
    Web --> PHP["MediAssist API<br/>CodeIgniter"]
    PHP --> DB[("MySQL")]

    C["MCP client"] --> MCP["MediAssist MCP<br/>Streamable HTTP"]
    MCP -->|user token + business API| PHP
    MCP --> Audit[("MCP audit store")]

    PHP -->|scoped Ed25519 delegated execution| AI["MediAssist AI<br/>FastAPI"]
    AI -->|auth, private file, lifecycle, result| PHP
    AI -->|embeddings, when enabled| Gemini["Gemini"]
    AI -->|vector read/write| Qdrant[("Qdrant")]
```

#### MCP Inspector screenshots

The MCP Inspector connection exposes the seven registered tools. The status
tool screenshot shows a successful diagnostic response.

![MediAssist MCP tools connected in MCP Inspector](screenshots/mcp_tools_connected_in_mcp_inspector.png)

![Successful MCP server status tool result](screenshots/mcp_server_status_through_mcp_tool.png)

### 2.5 Architecture Decisions and Request Flows

**Why keep three services?** PHP owns business rules and records. MCP is an
adapter for MCP clients and should not receive database credentials. AI
document processing has different dependencies and resource requirements, so
it runs separately and talks to PHP through explicit internal contracts.

Other design choices:

- **PHP remains the source of truth:** MySQL stores business and authorization
  state. MCP and AI call PHP APIs instead of opening database connections, so
  the application can re-check permissions at its business boundary.
- **Keep vectors separate from business records:** Qdrant holds derived
  embeddings for indexing; it does not replace PHP's document metadata,
  ownership, or authorization checks.
- **Use purpose-specific credentials:** MCP user tokens, MCP-to-PHP shared
  service secrets, and RAG Ed25519 delegated tokens have separate roles. RAG
  tokens can carry narrow operation and attempt context and can be verified
  by public key without giving Python the PHP signing key.
- **Integrate through explicit HTTP contracts:** The services can be deployed
  and upgraded independently, while versioned request/response and token
  contracts make authorization and failure handling visible at boundaries.

**MCP request flow**

1. The user signs in to MediAssist and obtains a normal PHP access token.
2. The client exchanges that authenticated token at
   `POST /api/v1/auth/mcp-token` for a short-lived MCP access token.
3. The MCP client connects to the MCP server over Streamable HTTP and presents
   the MCP access token.
4. The MCP server calls `POST /api/v1/auth/mcp-introspect` with the token and
   the `X-MCP-Service-Key` service credential.
5. PHP checks the service credential and token status/claims, then returns
   safe identity and scope data.
6. MCP applies tool-level validation and authorization and calls the relevant
   PHP business endpoint using the user's MCP-scoped bearer token.
7. PHP independently enforces application permission and object ownership.
   MCP minimizes returned data and records the tool invocation in its audit
   store.

**AI indexing flow**

1. PHP authorizes the operation and issues short-lived Ed25519 tokens with
   distinct scopes/audiences and operation/claim context.
2. Python verifies the token and attempt binding, starts lifecycle callbacks,
   and asks PHP to authorize the target generation.
3. Python retrieves the private document from PHP and checks the expected
   SHA-256 and length before processing.
4. Python extracts, normalizes, chunks, embeds, writes to Qdrant, and verifies
   expected point IDs.
5. Python submits a result using its result-scoped delegated token. PHP
   independently validates and persists accepted lifecycle/results.
6. If a response is lost, the operation remains uncertain; a timeout alone
   does not establish that work stopped or failed.

```mermaid
sequenceDiagram
    participant Client as MCP client
    participant MCP as MCP server
    participant PHP as MediAssist PHP
    participant AI as MediAssist AI
    participant Q as Qdrant

    Client->>MCP: Tool call + short-lived MCP access token
    MCP->>PHP: Introspect token + X-MCP-Service-Key
    PHP-->>MCP: Active identity/scopes or rejection
    MCP->>PHP: User-authorized business API call
    PHP-->>MCP: Authorized result
    MCP-->>Client: Minimized tool result

    PHP->>AI: Index operation + scoped Ed25519 credentials
    AI->>PHP: Authorization, file download, lifecycle callbacks
    PHP-->>AI: Authorized generation/file and callback acceptance
    AI->>Q: Upsert and verify points
    AI->>PHP: Submit result for independent validation
    PHP-->>AI: Exact operation/attempt acceptance
```

#### Low-Level Design (LLD)

The diagram below maps runtime modules to the calls they own. It is not a
deployment/network topology diagram.

```mermaid
flowchart TB
    subgraph MCP["MediAssist MCP (Python)"]
        HTTP["main.py<br/>mounts Streamable HTTP"]
        REG["mcp_server.py<br/>registers tools/resources/prompts"]
        VER["MediAssistTokenVerifier"]
        INTROSPECT["MCPTokenIntrospectionClient"]
        API_CLIENT["MediAssistAPIClient"]
        TOOL["tools/*"]
        AUDIT["audit middleware/logger/reporting"]
        RATE["RedisRateLimiter"]
        SQLITE[("SQLite MCP audit DB")]
        REDIS[("Redis")]
        HTTP --> REG
        REG --> VER
        REG --> TOOL
        REG --> AUDIT
        REG --> RATE
        VER --> INTROSPECT
        TOOL --> API_CLIENT
        AUDIT --> SQLITE
        RATE --> REDIS
    end

    subgraph PHP["MediAssist API (CodeIgniter)"]
        ROUTES["Config/Routes.php"]
        FILTERS["Auth, permission, CSRF,<br/>delegated internal filters"]
        CONTROLLERS["API controllers"]
        SERVICES["Domain services"]
        MODELS["Models"]
        MYSQL[("MySQL")]
        STORAGE[("Private file storage")]
        ROUTES --> FILTERS --> CONTROLLERS --> SERVICES --> MODELS --> MYSQL
        SERVICES --> STORAGE
    end

    subgraph AI["MediAssist AI (FastAPI)"]
        MAIN["main.py + internal API router"]
        AUTH["Ed25519 token/context validation"]
        ORCH["Indexing orchestrator"]
        PIPE["Extract -> normalize -> chunk -> embed"]
        INDEX["Vector indexing and point verification"]
        MAIN --> AUTH --> ORCH --> PIPE --> INDEX
    end

    INTROSPECT -->|POST auth/mcp-introspect + shared key| ROUTES
    API_CLIENT -->|MCP-scoped user bearer token| ROUTES
    SERVICES -->|signed delegated operation| MAIN
    ORCH -->|generation/file/lifecycle/result callbacks| SERVICES
    PIPE --> GEMINI["Gemini Embedding API"]
    INDEX --> QDRANT[("Qdrant")]
```

In the LLD, each boundary has a distinct credential: MCP's service secret is
for PHP introspection, the user's bearer token is used for authorized business
API calls, and PHP-signed Ed25519 tokens authorize RAG operations. Never
substitute one credential for another.

The MCP and AI services are distinct integrations with PHP. MCP does not
currently call AI as part of its tool flow. Python currently has a direct
Qdrant write path; the code does not prove infrastructure-level exclusive
writer enforcement, production network policy, or production backup/restore
readiness.

### 2.6 Project Structure and File Responsibilities

The repositories are independent checkouts. The following map lists the
maintained application folders and the important entry/configuration files;
it intentionally omits generated `vendor/`, `.venv/`, `__pycache__/`, and
runtime data under `writable/`.

#### MediAssist PHP repository

```text
mediassist/
├── app/
│   ├── Commands/       Scheduled payment and knowledge-storage maintenance
│   ├── Config/         Routes, DB, filters, service and application settings
│   ├── Controllers/    Admin, doctor, web and versioned API entry points
│   ├── Database/
│   │   ├── Migrations/ Versioned schema changes
│   │   └── Seeds/      Roles, permissions, users and development fixtures
│   ├── Exceptions/     Application exception handling
│   ├── Filters/        Authentication, CSRF, RBAC and delegated auth
│   ├── Helpers/        Shared framework/application helpers
│   ├── Language/       Application/framework translation strings
│   ├── Libraries/      Reusable integration/library code
│   ├── Models/         Relational persistence and query boundaries
│   ├── Services/       Business rules and cross-service clients
│   ├── ThirdParty/     Locally maintained third-party integration code
│   └── Views/          Server-rendered page templates
├── public/             Web document root, index.php and static assets
├── system/             CodeIgniter framework source
├── tests/              PHPUnit app, unit, DB and manual test code
├── writable/           Runtime cache, logs, sessions and uploaded files
├── spark               CodeIgniter CLI entry point
├── composer.json       PHP dependency declarations and project scripts
├── composer.lock       Resolved PHP dependency versions
├── phpunit.dist.xml    PHPUnit bootstrap, suites and test configuration
└── .env.example        Safe configuration template (copy to ignored .env)
```

Important PHP files:

| File/folder | Responsibility |
|---|---|
| `app/Config/Routes.php` | Explicit web and `/api/v1` route declarations. Run `php spark routes` to see the active route table. |
| `app/Config/Database.php` | Default and test database groups. |
| `app/Config/Filters.php` | Filter aliases including JWT auth, permission, CSRF, knowledge management, and delegated internal authentication. |
| `app/Config/KnowledgeBase.php` | File-size, allowed format, storage-directory, and document archive safety limits. |
| `app/Controllers/Api/` | HTTP boundary for authentication, patients, doctors, appointments, payments, knowledge, and internal RAG callbacks. |
| `app/Services/` | Business logic including `JwtService`, `AuthorizationService`, `StripeWebhookService`, `DelegatedInternalTokenService`, and `KnowledgeIndexingExecutionClient`. |
| `app/Models/` | MySQL persistence models, including operation, outbox, generation, payment, and execution-attempt state. |
| `app/Commands/` | `consultations:expire-holds`, `consultations:retry-refunds`, `consultations:reconcile-payments`, and `knowledge:reconcile-storage`. |
| `app/Database/Migrations/` | Authoritative schema history; do not edit an applied migration to change a deployed schema. |
| `tests/app/Services/` | Service and integration-focused regression tests. |

#### MediAssist MCP repository

```text
mediassist-mcp/
├── app/main.py                FastAPI health/audit routes and MCP mount
├── app/mcp_server.py          MCP server and tool/resource/prompt registration
├── app/config/settings.py     Environment parsing and validation
├── app/core/                  Token verifier and distributed Redis rate limiter
├── app/clients/               PHP token-introspection and API HTTP clients
├── app/tools/                 Patient, appointment, doctor, availability, booking tools
├── app/resources/             Read-only clinic FAQ resource
├── app/prompts/               Prompt package; current MCP prompt is registered in mcp_server.py
├── app/audit/                 Audit middleware, SQLite logger and reporting endpoints
├── tests/                     Settings, audit boundaries and redaction tests
├── requirements.txt           Dependency ranges
└── requirements.lock.txt      Locked dependency set for local/repeatable install
```

`app/main.py` mounts the Streamable HTTP MCP app and provides `/health`.
`app/mcp_server.py` registers MCP tools and enforces the token verifier,
audit middleware, and rate-limit middleware. The MCP rate limiter requires
Redis; audit records are stored in SQLite by the current implementation.

#### MediAssist AI repository

```text
mediassist-ai/
├── app/main.py                  FastAPI app, health/readiness and middleware
├── app/api/internal.py          Internal extraction/ingestion/index routes
├── app/core/                    Settings, execution deadline, logging, middleware
├── app/schemas/                 Pydantic API and pipeline contracts
├── app/security/internal_auth.py Ed25519 delegated-token verification
├── app/services/extraction/     PDF, DOCX, Markdown and text adapters
├── app/services/normalization/  Deterministic text cleanup
├── app/services/chunking/       Structure/token-aware chunks
├── app/services/embedding/      Batch orchestration and Gemini provider
├── app/services/ingestion/      Extraction-to-chunk pipeline
├── app/services/file_transfer/  Authorized PHP private-file download
├── app/services/generation_authorization/ PHP generation authorization client
├── app/services/indexing/       Execution, lifecycle, Qdrant and result callbacks
├── app/services/qdrant/         Qdrant client and collection naming
├── app/services/status/         PHP operation-status client
├── tests/                       Deadline and execution lifecycle regression tests
├── pyproject.toml               Package metadata and dependency ranges
└── .env.example                 AI service settings template
```

---

## 3. Database Design

The database has evolved beyond its initial authentication/RBAC foundation.
Migrations in `app/Database/Migrations/` define the current schema; the tables
below are the core access-control tables, not a complete list of every
application table.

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

The migrations cover identity and RBAC, refresh/revocation and password-reset
tokens, doctor/patient profiles and availability, appointments/payments, audit
records, and knowledge/RAG operations and permissions. The authoritative
migration inventory is the timestamped PHP files in
`app/Database/Migrations/`.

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

**[INCOMPLETE]** Seeder classes exist, but `DatabaseSeeder` is not currently a
complete bootstrap. It comments out the role, permission, role-permission,
admin-user, doctor, and doctor-availability seed calls; it currently calls
`FutureDoctorAvailabilitySeeder` and `PatientSeeder` only. `PatientSeeder`
requires the patient role to exist, so a fresh database may fail before
baseline data is seeded. See the [assessment implementation status](docs/README.md).

Available seeders:

| Seeder | Responsibility |
|---|---|
| `RoleSeeder` | Creates application roles |
| `PermissionSeeder` | Creates application permissions |
| `RolePermissionSeeder` | Assigns permissions to roles |
| `UserSeeder` | Creates the initial super administrator |
| `DatabaseSeeder` | Current orchestration entrypoint; baseline seeder calls are commented out (incomplete) |

### Intended Seeder Execution Order

This is the dependency order the entrypoint must call after the incomplete
`DatabaseSeeder` is corrected; it does not describe the current execution:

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

The current entrypoint can be invoked with:

```bash
php spark db:seed DatabaseSeeder
```

Do not treat that command as provisioning the full baseline until the
`DatabaseSeeder` calls above are enabled and verified.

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

PHPUnit is used for the application test suite. Configuration is in
`phpunit.dist.xml`; tests are under `tests/`.

### 7.1 Testing Structure

```text
tests/
├── app/Database/       Migration and schema tests
├── app/Filters/        HTTP permission/security filter tests
├── app/Models/         Identity, role, token and permission model tests
├── app/Services/       Auth, RBAC, payments, MCP audit, RAG and indexing tests
├── unit/               Small unit and health tests
├── database/           Database integration examples
└── manual/             Explicitly manual availability checks
```

### 7.2 Test database and commands

Automated tests must use a separate database configured under the
`database.tests.*` keys in `.env`. The example template uses the separate
`mediassist_test` name. Never run database tests against production.

From the repository root after `composer install`:

```bash
# Full suite (composer script invokes PHPUnit)
composer test

# Equivalent direct invocation
vendor/bin/phpunit -c phpunit.dist.xml

# One test file
vendor/bin/phpunit -c phpunit.dist.xml tests/app/Services/JwtServiceTest.php

# Check CodeIgniter route registration
php spark routes
```

Some tests are opt-in/integration tests. For example, the MySQL slot-lock
concurrency test requires a dedicated test database whose name contains
`test` or `testing`:

```bash
MEDIASSIST_RUN_MYSQL_CONCURRENCY_TEST=1 \
  vendor/bin/phpunit -c phpunit.dist.xml \
  tests/app/Services/ConsultationSlotClaimConcurrencyTest.php
```

That concurrency test uses a uniquely named temporary test table. Read a test
before enabling it; never set the opt-in flag when the connection could point
to production.

---

## 8. Development Setup

### Requirements

- PHP 8.2 or later (see `composer.json`), Composer, and Git.
- MySQL with the MySQLi extension; MySQL 8 is the recommended local version.
- PHP extensions required by Composer, including `intl` and `mbstring`.
- Enable `curl` for the PHP MCP audit-report client.
- Node.js only when working on frontend asset tooling.

### 8.1 Install and configure MediAssist PHP

1. Clone the repository and install dependencies:

   ```bash
   git clone https://github.com/prolayp7/mediassist.git
   cd mediassist
   composer install
   ```

2. Create a local environment file from the safe template:

   ```bash
   cp .env.example .env
   ```

   Edit `.env`; it is ignored by Git. Never copy real credentials back into
   `.env.example`.

3. Create separate development and test databases using a MySQL administrative
   session:

   ```sql
   CREATE DATABASE mediassist_dev
     CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
   CREATE DATABASE mediassist_test
     CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
   ```

   Create separate least-privilege users and configure them under
   `database.default.*` and `database.tests.*`. Do not use production accounts
   or data for development/tests.

4. Set `CI_ENVIRONMENT=development`, the local `app.baseURL`, database access,
   administrator seed values, and any secrets for integrations you will use.
   Key generation is described in
   [Key and Secret Generation](#9-key-and-secret-generation).

5. Apply migrations:

   ```bash
   php spark migrate
   ```

   **[INCOMPLETE]** `DatabaseSeeder` does not currently provision all baseline
   roles, permissions, admin/doctor users, and availability. Check
   [Assessment implementation status](docs/README.md) before relying on seeded
   accounts.

6. Start the PHP app:

   ```bash
   php spark serve --host 127.0.0.1 --port 8080
   ```

   In another terminal, inspect the routes registered by this checkout:

   ```bash
   cd mediassist
   php spark routes
   ```

   The default local base URL is `http://localhost:8080`. A page loading does
   not prove that the database, payment, MCP, or RAG integration is ready.

### 8.2 Configure the MCP server

The MCP server is a separate repository and virtual environment:

```bash
git clone https://github.com/prolayp7/mediassist-mcp.git
cd mediassist-mcp
python3 -m venv .venv
source .venv/bin/activate
python -m pip install -r requirements.lock.txt
cp .env.example .env
```

Configure its private `.env` with:

- `MEDIASSIST_API_BASE_URL=http://127.0.0.1:8080/api/v1` for local PHP.
- `MCP_INTROSPECTION_SECRET` matching the PHP value.
- `MCP_AUDIT_REPORT_SECRET` matching the PHP value.
- `APP_HOST=127.0.0.1` and `APP_PORT=8001` for local development.
- `MCP_REDIS_URL=redis://127.0.0.1:6379/0`.
- `AUDIT_DATABASE_URL=sqlite:///./logs/mcp_audit.db`; the current audit
  implementation supports SQLite, not the PostgreSQL URL shown in the MCP
  repository's template.

The MCP rate limiter uses Redis and does not silently fall back to an
in-memory limiter. Start Redis in a separate terminal:

```bash
redis-server --bind 127.0.0.1 --port 6379
```

`MCP_AUTH_ENABLED` is not a current settings switch; the token verifier is
always configured. Do not rely on setting it to `false` to disable MCP auth.

Run the MCP server:

```bash
python -m uvicorn app.main:app --host 127.0.0.1 --port 8001
```

Check `http://127.0.0.1:8001/health`. MCP clients connect to the configured
Streamable HTTP endpoint, normally `/mcp`. Do not expose a local server
publicly without production HTTPS, authentication, and network configuration.
For a signed-in user, exchange the PHP access token at
`POST http://127.0.0.1:8080/api/v1/auth/mcp-token`, then configure the MCP
client with the returned short-lived token and the `/mcp` endpoint. Do not
paste the token into this README or a public MCP config file.
For available tools and MCP-specific troubleshooting, see the
[`mediassist-mcp` README](https://github.com/prolayp7/mediassist-mcp).

### 8.3 Configure the AI service

The AI service has its own environment and requirements. Follow the
[`mediassist-ai` setup instructions](https://github.com/prolayp7/mediassist-ai#requirements-and-setup)
for complete configuration:

For a disposable local Qdrant instance, Docker can bind the ports only to
loopback:

```bash
docker run --rm --name mediassist-qdrant \
  -p 127.0.0.1:6333:6333 \
  -p 127.0.0.1:6334:6334 \
  qdrant/qdrant
```

The command above does not persist vectors when the container exits. For
persistent local data, mount a dedicated local directory as
`/qdrant/storage`. Do not mount production data or publish Qdrant ports on a
public interface.

```bash
git clone https://github.com/prolayp7/mediassist-ai.git
cd mediassist-ai
python3 -m venv .venv
source .venv/bin/activate
python -m pip install -e .
cp .env.example .env
python -m uvicorn app.main:app --host 127.0.0.1 --port 8002
```

Set the AI service's PHP URL and matching public-key configuration in its
private `.env`. For indexing, also configure an approved Gemini API key and
explicitly enable embedding transmission. Do not enable Gemini transmission
or connect to a production Qdrant instance as a shortcut for local testing.

### 8.4 Useful PHP commands

Run from the PHP repository root:

```bash
php spark routes
php spark migrate:status
composer test
vendor/bin/phpunit -c phpunit.dist.xml tests/app/Services/JwtServiceTest.php
```

Some tests are opt-in/integration tests. For example, the MySQL slot-lock
concurrency test requires a dedicated test database whose name contains
`test` or `testing`:

```bash
MEDIASSIST_RUN_MYSQL_CONCURRENCY_TEST=1 \
  vendor/bin/phpunit -c phpunit.dist.xml \
  tests/app/Services/ConsultationSlotClaimConcurrencyTest.php
```

That test uses a uniquely named temporary test table. Read a test before
enabling it; never set the opt-in flag when the connection could point to
production.

---

## 9. Key and Secret Generation

Generate secret values locally or in an approved secret manager. The command
`openssl rand -hex 32` creates 32 random bytes represented by 64 hex
characters. Run it separately for each secret. Never reuse values between
purposes or paste generated output into source control, README examples,
screenshots, tickets, or chat. Store values in each service's private `.env`
or deployment secret store.

### 9.1 MCP introspection shared secret

PHP's `POST /api/v1/auth/mcp-introspect` endpoint authenticates the MCP
service through `X-MCP-Service-Key`. The PHP side rejects an unset secret or
one shorter than 32 characters and uses a timing-safe comparison. The MCP
server sends this secret when asking PHP to validate a user's access token.

1. Generate a fresh value:

   ```bash
   openssl rand -hex 32
   ```

2. Set it as `MCP_INTROSPECTION_SECRET` in the private PHP `.env` and the
   private MCP `.env`. The values must match exactly.
3. Restart both services and test with a valid user access token. This
   service secret is not the user's token.

### 9.2 MCP audit-report shared secret

PHP reads MCP audit events through the MCP server's internal
`/internal/audit/...` endpoints using `X-MCP-Audit-Key`.

1. Generate a different value with another `openssl rand -hex 32` invocation.
2. Set the same value as `MCP_AUDIT_REPORT_SECRET` in the PHP and MCP private
   `.env` files.
3. Set PHP's `MCP_AUDIT_REPORT_URL` to the MCP server base URL, for example
   `http://127.0.0.1:8001` for local work. PHP appends the internal route;
   do not include `/internal/audit/tool-logs` in this base URL.

### 9.3 PHP JWT and CSRF secrets

Generate `JWT_SECRET` and `MEDIASSIST_CSRF_SECRET` independently, each with a
new `openssl rand -hex 32` invocation. `JWT_SECRET` must be at least 32
characters according to `JwtService`. These are PHP application secrets, not
MCP service keys or RAG signing keys. Rotating authentication secrets can
invalidate existing tokens/sessions, so follow the application's rotation
procedure.

### 9.4 RAG delegated Ed25519 keypair

RAG uses asymmetric signing: PHP signs short-lived tokens using the private
key, and Python/PHP internal filters verify them using the matching public key
and key ID (`kid`). This is separate from the MCP shared secrets.

Generate a development pair in a protected directory outside the repositories:

```bash
mkdir -p ~/.config/mediassist
chmod 700 ~/.config/mediassist
umask 077
openssl genpkey -algorithm Ed25519 \
  -out ~/.config/mediassist/rag-signing-private.pem
openssl pkey \
  -in ~/.config/mediassist/rag-signing-private.pem \
  -pubout \
  -out ~/.config/mediassist/rag-signing-public.pem
chmod 600 ~/.config/mediassist/rag-signing-private.pem
```

Configure:

| Setting | Location | Value |
|---|---|---|
| `RAG_DELEGATED_PRIVATE_KEY` | PHP only | Private PEM; never send to Python or commit it. |
| `RAG_DELEGATED_KEY_ID` | PHP | Non-secret key identifier (for example `rag-dev-2027-01`). |
| `RAG_DELEGATED_PUBLIC_KEYS_JSON` | PHP | JSON list mapping the same `kid` to the matching public PEM. |
| `RAG_INTERNAL_AUTH_PUBLIC_KEY` | AI | Matching public PEM. AI readiness requires a configured public key. |
| `RAG_INTERNAL_AUTH_PUBLIC_KEYS_JSON` | AI | JSON list mapping the same `kid` to the matching public PEM. |
| `RAG_DELEGATED_ISSUER` / `RAG_INTERNAL_AUTH_ISSUER` | PHP / AI | Must match; example issuer is `mediassist-codeigniter`. |
| `RAG_DELEGATED_SUBJECT` | PHP | Identifies the PHP service issuing delegated tokens. |
| `RAG_DELEGATED_TOKEN_TTL` / `RAG_DELEGATED_CLOCK_SKEW` | PHP | Short token lifetime and accepted clock skew. |
| `RAG_INTERNAL_AUTH_AUDIENCE` / `RAG_INTERNAL_AUTH_CLOCK_SKEW_SECONDS` | AI | Required AI internal-auth configuration and timestamp tolerance. Scoped tokens still use the per-operation audiences from the shared contract. |

Both `*_PUBLIC_KEYS_JSON` settings use a JSON array shaped like
`[{"kid":"rag-dev-2027-01","public_key":"<public PEM>"}]`. Encode PEM line
breaks as JSON newline escapes when storing it as one environment value. Keep
the public key's `kid` exactly equal to `RAG_DELEGATED_KEY_ID`. The AI service
also has operation-specific audience values; preserve those established by
the shared contract rather than broadening token scopes. Keep the token TTL
short.

For rotation, distribute and configure the new public key before switching
PHP's signing key ID. Keep the old public key available until its short-lived
tokens expire, then remove it through a coordinated change.

### 9.5 Stripe keys and initial administrator

- Obtain `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY`, and
  `STRIPE_WEBHOOK_SECRET` from Stripe in **test mode** for local testing.
  Configure the CLI-provided webhook signing secret when forwarding local
  webhook events. Never use live-mode keys in development.
- Set `MEDIASSIST_SUPER_ADMIN_EMAIL` and a unique
  `MEDIASSIST_SUPER_ADMIN_PASSWORD` in PHP `.env` before running
  `DatabaseSeeder`. The seeder hashes the password; do not publish its
  plaintext.
- Treat all values in `.env.example` as placeholders even when a value looks
  usable. Production values belong in a protected secret manager.

## 10. Security Considerations

Security matters because MediAssist handles healthcare and identity data.
Controls are applied at several boundaries:

| Control | What is done | Why |
|---|---|---|
| Authentication | Password hashing, signed access tokens, refresh/revocation state, token-version checks and MCP introspection | Establish identity and make stale or revoked access rejectable. |
| Authorization | RBAC checks plus object ownership and delegated-operation context checks | A role alone does not prove access to a particular patient, document, generation, or operation. |
| PHP data boundary | MCP and AI use HTTP APIs; neither gets PHP MySQL credentials | Centralizes business rules and prevents bypassing validation and ownership checks. |
| Service credentials | MCP shared secrets authenticate introspection and audit reporting; Ed25519 tokens are scoped and context-bound for RAG | Separate service identity from end-user access and limit token reuse across operations. |
| Payments | Stripe webhooks are signature-verified; slot/hold and payment state transitions are coordinated | A browser redirect or client claim is not authoritative proof of payment. |
| Sensitive data | Validate inputs, minimize returned fields, use safe errors and audit relevant operations | Reduce disclosure and make access/actions reviewable. |
| Rate/resource controls | Login/reset and MCP tool limits, request timeouts, file limits, and bounded indexing | Reduce brute force, denial-of-service, and oversized-input risks. |
| Transport and secrets | HTTPS for remote services, verified TLS, ignored `.env`, least privilege and distinct secrets | Protect credentials/data in transit and limit impact if one credential is exposed. |

RBAC by itself is insufficient: each API operation must also check ownership
and data scope. AI-generated content is never authorization and must not
independently diagnose, prescribe, or make clinical decisions. Keep development
and test environments separate from production data.

---

## 11. Resolved Issues Recorded in Git History

The following are representative fixes identifiable in this repository's
history. This is not a complete incident database; commit subjects do not
always include the full production symptom or root-cause analysis.

| Issue | Resolution recorded in code/history |
|---|---|
| MCP access-token version was not being enforced strictly (`dffabb7`) | Tightened access-token validation so stale token versions are rejected against the current user token version. |
| MCP authentication filter integration (`259869b`, `5b0ca35`) | Added the MCP token support path and the corresponding authorization filter integration; PHP remains the token/business authorization authority. |
| MCP-to-PHP audit reporting (`6aedaf5`) | Added the PHP reporting client and MCP internal audit endpoints, protected by a separate shared service key. |
| RAG permission drift/remediation (`e77316f`, `2dfc332`, `56a3a01`) | Updated RAG permission/schema handling and added invalidation/coverage tests around authorization changes. |
| A Python/PHP delegated context and claim mismatch (`6070b07`) | Aligned the credential bundle and claim-context contract on both sides and added exact claim validation. |
| Appointment duplicate/concurrent claims (`407d06f`, `444ed14`) | Added idempotency and transactional slot-claim protection so concurrent booking requests do not reserve the same slot as independent successful bookings. |
| Expired dispatch could be reclaimed while Python might still be executing (`90e7879`, `d168ee6`) | Added durable attempt identity and lifecycle recording, redispatch protection, and acceptance tied to the exact execution attempt. |
| Long-running indexing could consume callback time (`9b93064`) | Added a whole-operation deadline that reserves result-callback time and a safety margin. |
| Doctor availability API undefined-variable error (`aee5548`) | Corrected the availability API implementation; the change is recorded as a bug-fix commit. |
| Incorrect refresh-token service reference (`4d33735`) | Corrected the service reference used by the refresh-token flow. |
| Reserved characters in login cache keys (`4cdd033`) | Changed the key construction to avoid cache-backend-reserved characters. |

For the complete change trail use `git log --oneline`. For new incidents, add
the observed error, affected version, evidence, cause, mitigation, and a
regression test to the project's incident/change record instead of inferring
details solely from commit titles.

---

## 12. Coding Standards and Contribution Workflow

- Follow CodeIgniter v4.7.7 conventions and the CodeIgniter coding standard
  dependency already declared in `composer.json`. Use PHP namespaces,
  `PascalCase` classes, `camelCase` methods, and typed arguments/returns where
  practical.
- Keep controllers thin. Put business rules and transaction boundaries in
  services; use models for persistence and explicit filters for authentication
  and permission enforcement.
- Validate request data at the boundary. Never rely on client-provided role,
  ownership, payment, or AI claims without server-side verification.
- Use migrations for schema changes. Keep migration `up()`/`down()` behavior
  explicit and add focused migration/schema tests.
- Make retryable workflows idempotent and transactionally safe. For booking,
  payments, and RAG indexing, preserve stable operation identity and validate
  lifecycle transitions.
- Never log passwords, tokens, private keys, payment secrets, or unnecessary
  patient data. Return safe error messages while keeping actionable,
  redacted diagnostics in application logs.
- Keep service-specific environment values in `.env`; update `.env.example`
  only with safe placeholders and comments.
- Add a regression test for behavior changes and run `composer test`. For
  concurrency tests, use only a dedicated test database and follow the
  opt-in instructions above.
- Keep cross-repository API/token contracts synchronized with `mediassist-mcp`
  and `mediassist-ai`. Do not silently widen token scopes or change an API
  contract on one side only.

## 13. Current Project Status

**Assessment checklist:** see [docs/README.md](docs/README.md) for a
requirement-by-requirement status with explicit incomplete items.

The codebase contains active PHP healthcare workflows, authentication and
RBAC, payment handling, an MCP integration, and PHP/Python RAG indexing
contracts. It is not accurate to describe authentication, MCP, or the AI
service as merely planned.

Current boundaries and caveats:

- PHP/MySQL owns business and operation state.
- The MCP server is a separate application and accesses PHP through APIs.
- The AI service performs authorized document indexing; it is not the MCP
  server and does not currently provide a patient-facing retrieval/chat API.
- Python currently writes to Qdrant directly after PHP authorization. Code
  alone does not establish a production exclusive-writer firewall policy.
- Local source and tests do not prove a specific production deployment,
  effective network rules, backup/restore guarantees, or production readiness.
- The payment expiry, retry, and reconciliation Spark commands are available;
  scheduling them is an operator/deployment responsibility.

Use the repository test suite and the service-specific READMEs when changing
these contracts. Verify runtime configuration and deployment evidence
independently before making production-readiness claims.

## 14. Common Integration Errors and Troubleshooting

| Symptom | Likely cause | Resolution |
|---|---|---|
| PHP cannot connect to MySQL or migrations fail | Wrong database host/name/user/password, MySQLi unavailable, or insufficient grants | Check the `database.default.*` values and MySQL service; verify the user can connect to the development database. Check `database.tests.*` separately before tests. |
| MCP introspection returns `503` | PHP `MCP_INTROSPECTION_SECRET` is absent or shorter than the minimum | Generate a 32-byte random secret, set it in PHP, and restart PHP. Do not weaken the minimum. |
| MCP introspection returns `401` | Missing/mismatched `X-MCP-Service-Key`, or the submitted user token is invalid/revoked/expired | Compare the PHP and MCP secret configuration without printing it; then check user-token expiry, revocation, status, and token version. |
| MCP cannot reach PHP introspection | Wrong `MEDIASSIST_API_BASE_URL`, route, TLS, or PHP availability | Use the PHP API base with `/api/v1` (not a full introspection path), confirm `POST /api/v1/auth/mcp-introspect` is registered, and check network/TLS from the MCP host. |
| PHP MCP audit request returns `503` or `401` | Audit secret is absent/too short or does not match the MCP server | Set one independent `MCP_AUDIT_REPORT_SECRET` in both services, at least 32 characters, and confirm PHP's base URL points to the MCP service. |
| RAG callback returns `401` | Invalid Ed25519 signature, unknown `kid`, issuer/subject mismatch, expired token, or invalid scope/audience | Confirm PHP private key corresponds to configured public keys, the `kid` is identical, issuer/subject match, clocks are synchronized, and the token has the expected narrow scope/audience. |
| RAG callback returns `403` | Token is valid but operation, document, generation, claim, or context does not match the request | Do not broaden scopes. Compare the versioned PHP/Python request contract and fix the source context; retain the exact operation and attempt identifiers. |
| AI `/ready` returns `503` with `internal_auth` | AI internal-auth issuer, audience, or public key is missing/invalid | Configure the non-secret issuer/audience values and matching public key in the AI environment, then restart and recheck readiness. |
| Stripe rejects a local webhook signature | The configured signing secret is stale or belongs to a different Stripe CLI listener/endpoint | Restart the local Stripe forwarding command and set its current test-mode webhook signing secret in local `.env`. Never substitute a live secret. |
| Index operation reports an uncertain outcome | A network timeout or response loss obscured whether PHP/Qdrant completed the work | Preserve the operation identity and use the PHP operation status/recovery process. A timeout is not proof of failure or stop; do not blindly retry or redispatch. |

Never attach `.env`, private keys, bearer tokens, payment credentials, or
patient data to bug reports. Include a redacted error code, operation or
correlation ID where safe, the service/revision, and the relevant sanitized
logs instead.

---

## License

This project is currently under development. Licensing details will be added later.
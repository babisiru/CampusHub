# CampusHub

Wachemo University Departmental Management System — four role-based portals (**Student**, **Instructor**, **HOD**, and **System Administrator**) plus public common pages.

## Team & Task Branches

| Task / Module | Teammate | GitHub | Branch | Main Scope |
|---|---|---|---|---|
| **HOD Portal** | absira | `@babisiru` | `feat/hod` | `hod/`, `assets/hod/`, `backend/controllers/HodController.php` |
| **Student Portal** | bekelcha | `@b-e-k-a` | `feat/student` | `student/`, `assets/student/`, `backend/controllers/StudentController.php` |
| **Instructor Portal** | Wudnesh & Mariyamawit | `@Wudnesh-Dawit`, `@mariyamawitmideksa-coder` | `feat/instructor` | `instructor/`, `assets/instructor/`, `backend/controllers/InstructorController.php` |
| **System Admin** | Natnael | `@natinael-tekile` | `feat/admin` | `admin/`, `assets/admin/`, `backend/controllers/AdminController.php`, `AdminAuthController.php` |
| **Common Pages** | Mubarik | `@Mubi-code` | `feat/common` | `index.html`, `login.html`, `register.html`, shared `assets/*`, `api/`, `backend/core/`, `backend/services/`, `backend/config/`, `backend/schema.sql` |

## Collaboration Workflow

1. Clone the repository and switch to your assigned branch:
   ```bash
   git clone https://github.com/babisiru/CampusHub.git
   cd CampusHub
   git checkout feat/<your-module>
   ```
2. Before starting work each day, pull the latest changes from `main`:
   ```bash
   git pull origin main
   ```
3. Only edit files within your assigned scope when possible, commit your changes, and push to your branch:
   ```bash
   git add .
   git commit -m "Describe your change"
   git push origin feat/<your-module>
   ```
4. Open a **Pull Request** on GitHub from your branch into `main`.

## Local Setup (WampServer / XAMPP)

1. **Database (MariaDB 10.4+ / 11.x recommended):**
   - WampServer: use **MariaDB** (default port `3307`; in phpMyAdmin select **MariaDB**).
   - XAMPP: MariaDB is the default (`3306`).
   - Create database `campushub_db` (`utf8mb4` / `utf8mb4_unicode_ci`) and import `backend/schema.sql`.
   - *(Note: `backend/schema.sql` uses MariaDB check constraint naming; use MariaDB rather than MySQL 8.x.)*
2. **Apache VirtualHost (root deployment required for `/assets/...` and `/api/...`):**
   - Enable `rewrite` and `env` modules and PHP extensions `mysqli`, `mbstring`, `openssl`, `fileinfo`.
   - Add a `<VirtualHost *:8080>` pointing `DocumentRoot` to your `campusHub` folder with `AllowOverride All` and `SetEnv` values for `CH_DB_HOST`, `CH_DB_PORT`, `CH_DB_NAME`, `CH_DB_USER`, `CH_DB_PASS`, and your generated `CH_APP_KEY` (see `XAMPP-SETUP.md`).
   - Restart Apache and open `http://localhost:8080/`.
3. **Create Admin Account (CLI):**
   - With the same `CH_DB_*` and `CH_APP_KEY` env vars set, run:
     ```bash
     php backend/scripts/create_admin.php
     ```
   - Sign in at `http://localhost:8080/admin/login.html`.

> For security, runtime sessions, uploads, database dumps, and `CH_APP_KEY` are excluded via `.gitignore`.

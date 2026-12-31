<?php
/**
 * CampusHub API front controller.
 * Apache/XAMPP: rewrite /api/* here (see README). Sandbox: php -S router.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/App.php';
require_once dirname(__DIR__) . '/core/HttpError.php';
require_once dirname(__DIR__) . '/core/Database.php';
require_once dirname(__DIR__) . '/core/Request.php';
require_once dirname(__DIR__) . '/core/Response.php';
require_once dirname(__DIR__) . '/core/Csrf.php';
require_once dirname(__DIR__) . '/core/Auth.php';
require_once dirname(__DIR__) . '/core/Throttle.php';
require_once dirname(__DIR__) . '/core/Validator.php';
require_once dirname(__DIR__) . '/core/Audit.php';
require_once dirname(__DIR__) . '/core/Tfa.php';
require_once dirname(__DIR__) . '/core/Files.php';
require_once dirname(__DIR__) . '/core/Middleware.php';
require_once dirname(__DIR__) . '/core/Router.php';
require_once dirname(__DIR__) . '/controllers/PublicController.php';
require_once dirname(__DIR__) . '/controllers/AuthController.php';
require_once dirname(__DIR__) . '/controllers/AdminAuthController.php';
// additional controllers/services are registered below as they come online
foreach (glob(dirname(__DIR__) . '/controllers/*.php') as $f) {
    require_once $f;
}
foreach (glob(dirname(__DIR__) . '/services/*.php') as $f) {
    require_once $f;
}

App::boot();

// security headers (spec §6)
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'");

// same-origin enforcement for state-changing requests
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $originHost = parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '');
        if ($originHost !== $host) {
            Response::error('ORIGIN_REJECTED', 'Cross-origin request rejected.', 403);
        }
    }
}

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    Auth::start();
} catch (HttpError $e) {
    Response::fromHttpError($e);
}

$router = new Router();

/* ---------- public ---------- */
$router->get('/api/public/bootstrap', [PublicController::class, 'bootstrap']);
$router->get('/api/public/announcements', [PublicController::class, 'announcements']);
$router->get('/api/public/departments', [PublicController::class, 'departments']);
$router->get('/api/public/registration-options', [PublicController::class, 'registrationOptions']);
$router->get('/api/public/projects', [PublicController::class, 'projects']);
$router->get('/api/public/project-cover/{id}', [PublicController::class, 'projectCover']);
$router->get('/api/public/home-content', [HomeController::class, 'publicShow']);

/* ---------- auth ---------- */
$router->post('/api/auth/register', [AuthController::class, 'register'], ['csrf']);
$router->post('/api/auth/login', [AuthController::class, 'login'], ['csrf']);
$router->post('/api/auth/logout', [AuthController::class, 'logout'], ['auth', 'csrf']);
$router->get('/api/auth/session', [AuthController::class, 'session'], ['auth']);
$router->post('/api/auth/password', [AuthController::class, 'changePassword'], ['auth', 'csrf']);
$router->post('/api/auth/avatar', [AuthController::class, 'uploadAvatar'], ['auth', 'csrf']);
$router->get('/api/auth/avatar/{id}', [AuthController::class, 'showAvatar']);
$router->post('/api/auth/temp-password', [AuthController::class, 'issueTempPassword'], ['auth', 'csrf']);

/* ---------- administrator console auth (separate endpoint, spec §6) ---------- */
$router->post('/api/admin/auth/login', [AdminAuthController::class, 'login'], ['csrf']);
$router->post('/api/admin/auth/logout', [AdminAuthController::class, 'logout'], ['auth', 'csrf']);
$router->get('/api/admin/auth/session', [AdminAuthController::class, 'session'], ['auth']);

/* ---------- administrator console ---------- */
$router->get('/api/admin/overview', [AdminController::class, 'overview'], ['admin']);
$router->get('/api/admin/colleges', [AdminController::class, 'collegesIndex'], ['admin']);
$router->post('/api/admin/colleges', [AdminController::class, 'collegesCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/colleges/{id}', [AdminController::class, 'collegesUpdate'], ['admin', 'csrf']);
$router->get('/api/admin/departments', [AdminController::class, 'departmentsIndex'], ['admin']);
$router->post('/api/admin/departments', [AdminController::class, 'departmentsCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/departments/{id}', [AdminController::class, 'departmentsUpdate'], ['admin', 'csrf']);
$router->get('/api/admin/staff', [AdminController::class, 'staffIndex'], ['admin']);
$router->post('/api/admin/staff', [AdminController::class, 'staffCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/staff/{id}', [AdminController::class, 'staffUpdate'], ['admin', 'csrf']);
$router->patch('/api/admin/staff/{id}/status', [AdminController::class, 'staffUpdateStatus'], ['admin', 'csrf']);
$router->post('/api/admin/staff/unlock', [AdminController::class, 'staffUnlock'], ['admin', 'csrf']);
$router->get('/api/admin/hod-assignments', [AdminController::class, 'hodIndex'], ['admin']);
$router->post('/api/admin/hod-assignments', [AdminController::class, 'hodAssign'], ['admin', 'csrf']);
$router->post('/api/admin/hod-assignments/end', [AdminController::class, 'hodEnd'], ['admin', 'csrf']);
$router->get('/api/admin/academic-years', [AdminController::class, 'yearsIndex'], ['staff']);
$router->post('/api/admin/academic-years', [AdminController::class, 'yearsCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/academic-years/{id}', [AdminController::class, 'yearsUpdate'], ['admin', 'csrf']);
$router->get('/api/admin/semesters', [AdminController::class, 'semestersIndex'], ['staff']);
$router->post('/api/admin/semesters', [AdminController::class, 'semestersUpsert'], ['admin', 'csrf']);
$router->put('/api/admin/semesters', [AdminController::class, 'semestersUpsert'], ['admin', 'csrf']);
$router->get('/api/admin/programs', [AdminController::class, 'programsIndex'], ['staff']);
$router->post('/api/admin/programs', [AdminController::class, 'programsCreate'], ['admin', 'csrf']);
$router->get('/api/admin/courses', [AdminController::class, 'coursesIndex'], ['staff']);
$router->post('/api/admin/courses', [AdminController::class, 'coursesCreate'], ['admin', 'csrf']);
$router->post('/api/hod/courses/import', [HodController::class, 'coursesImport'], ['hod', 'csrf']);
$router->patch('/api/admin/courses/{id}', [AdminController::class, 'coursesUpdate'], ['admin', 'csrf']);
$router->get('/api/admin/security/attempts', [AdminController::class, 'securityAttempts'], ['admin']);
$router->get('/api/admin/security/ip-blocks', [AdminController::class, 'ipBlocksIndex'], ['admin']);
$router->post('/api/admin/security/ip-blocks', [AdminController::class, 'ipBlocksCreate'], ['admin', 'csrf']);
$router->delete('/api/admin/security/ip-blocks/{id}', [AdminController::class, 'ipBlocksDelete'], ['admin', 'csrf']);
$router->get('/api/admin/audit-logs', [AdminController::class, 'auditIndex'], ['admin']);
$router->get('/api/admin/audit-logs/export.csv', [AdminController::class, 'auditExport'], ['admin']);
$router->get('/api/admin/offerings', [AdminController::class, 'offeringsIndex'], ['admin']);
$router->get('/api/admin/sections', [AdminController::class, 'sectionsIndex'], ['admin']);
$router->get('/api/admin/announcements', [AdminController::class, 'announcementsIndex'], ['admin']);
$router->post('/api/admin/announcements', [AdminController::class, 'announcementsCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/announcements/{id}', [AdminController::class, 'announcementsUpdate'], ['admin', 'csrf']);
$router->delete('/api/admin/announcements/{id}', [AdminController::class, 'announcementsDelete'], ['admin', 'csrf']);
$router->get('/api/admin/backups', [AdminController::class, 'backupsIndex'], ['admin']);
$router->post('/api/admin/backups', [AdminController::class, 'backupsCreate'], ['admin', 'csrf']);
$router->get('/api/admin/backups/{id}', [AdminController::class, 'backupsShow'], ['admin']);
$router->get('/api/admin/backups/{id}/download', [AdminController::class, 'backupsDownload'], ['admin']);
$router->delete('/api/admin/backups/{id}', [AdminController::class, 'backupsDelete'], ['admin', 'csrf']);
$router->get('/api/admin/settings', [AdminController::class, 'settingsShow'], ['admin']);
$router->patch('/api/admin/settings', [AdminController::class, 'settingsUpdate'], ['admin', 'csrf']);
$router->get('/api/admin/home-content', [HomeController::class, 'adminShow'], ['admin']);
$router->put('/api/admin/home-content', [HomeController::class, 'adminUpdate'], ['admin', 'csrf']);
$router->post('/api/admin/home-content/upload', [HomeController::class, 'adminUploadImage'], ['admin', 'csrf']);
$router->get('/api/public/home-image/{name}', [HomeController::class, 'homeImage']);

/* ---------- HOD (own department) ---------- */
$router->get('/api/hod/overview', [HodController::class, 'overview'], ['hod']);
$router->get('/api/hod/official-list', [HodController::class, 'officialListIndex'], ['hod']);
$router->post('/api/hod/official-list/import', [HodController::class, 'officialListImport'], ['hod', 'csrf']);
$router->post('/api/hod/official-list/reset-owner', [HodController::class, 'officialListResetOwner'], ['hod', 'csrf']);
$router->get('/api/hod/students', [HodController::class, 'studentsIndex'], ['hod']);
$router->post('/api/hod/students/{id}/study-year', [HodController::class, 'updateStudyYear'], ['hod', 'csrf']);
$router->get('/api/hod/instructors', [HodController::class, 'instructorsIndex'], ['hod']);
$router->get('/api/hod/batches', [HodController::class, 'batchesIndex'], ['hod']);
$router->post('/api/hod/batches', [HodController::class, 'batchesCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/batches/{id}', [HodController::class, 'batchesUpdate'], ['hod', 'csrf']);
$router->get('/api/hod/sections', [HodController::class, 'sectionsIndex'], ['hod']);
$router->post('/api/hod/sections', [HodController::class, 'sectionsCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/sections/{id}', [HodController::class, 'sectionsUpdate'], ['hod', 'csrf']);
$router->get('/api/hod/placements', [HodController::class, 'placementsIndex'], ['hod']);
$router->post('/api/hod/placements', [HodController::class, 'placementsSave'], ['hod', 'csrf']);
$router->get('/api/hod/placements/history', [HodController::class, 'placementsHistory'], ['hod']);
$router->get('/api/hod/courses', [HodController::class, 'coursesIndex'], ['hod']);
$router->post('/api/hod/courses', [HodController::class, 'coursesCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/courses/{id}', [HodController::class, 'coursesUpdate'], ['hod', 'csrf']);
$router->get('/api/hod/offerings', [HodController::class, 'offeringsIndex'], ['hod']);
$router->post('/api/hod/offerings', [HodController::class, 'offeringsCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/offerings/{id}', [HodController::class, 'offeringsUpdate'], ['hod', 'csrf']);
$router->get('/api/hod/offerings/{id}/instructors', [HodController::class, 'offeringInstructors'], ['hod']);
$router->post('/api/hod/offerings/{id}/instructors', [HodController::class, 'offeringsAssignInstructor'], ['hod', 'csrf']);
$router->delete('/api/hod/offerings/{id}/instructors/{user_id}', [HodController::class, 'offeringsUnassignInstructor'], ['hod', 'csrf']);
$router->get('/api/hod/class-schedules', [HodController::class, 'schedulesIndex'], ['hod']);
$router->post('/api/hod/class-schedules', [HodController::class, 'schedulesCreate'], ['hod', 'csrf']);
$router->delete('/api/hod/class-schedules/{id}', [HodController::class, 'schedulesDelete'], ['hod', 'csrf']);
$router->get('/api/hod/exam-schedules', [HodController::class, 'examsIndex'], ['hod']);
$router->post('/api/hod/exam-schedules', [HodController::class, 'examsCreate'], ['hod', 'csrf']);
$router->delete('/api/hod/exam-schedules/{id}', [HodController::class, 'examsDelete'], ['hod', 'csrf']);
$router->post('/api/hod/schedule/check', [HodController::class, 'scheduleCheck'], ['hod', 'csrf']);
$router->get('/api/hod/rooms', [HodController::class, 'roomsIndex'], ['hod']);
$router->post('/api/hod/rooms', [HodController::class, 'roomsCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/rooms/{id}', [HodController::class, 'roomsUpdate'], ['hod', 'csrf']);
$router->get('/api/hod/registrations', [HodController::class, 'registrationsIndex'], ['hod']);
$router->post('/api/hod/registrations', [HodController::class, 'registrationsAdd'], ['hod', 'csrf']);
$router->post('/api/hod/registrations/{id}/remove', [HodController::class, 'registrationsRemove'], ['hod', 'csrf']);
$router->get('/api/hod/announcements', [HodController::class, 'announcementsIndex'], ['hod']);
$router->post('/api/hod/announcements', [HodController::class, 'announcementsCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/announcements/{id}', [HodController::class, 'announcementsUpdate'], ['hod', 'csrf']);
$router->delete('/api/hod/announcements/{id}', [HodController::class, 'announcementsDelete'], ['hod', 'csrf']);
$router->get('/api/hod/audit-logs', [HodController::class, 'auditIndex'], ['hod']);

/* ---------- instructor ---------- */
$router->get('/api/instructor/overview', [InstructorController::class, 'overview'], ['staff']);
$router->get('/api/instructor/offerings', [InstructorController::class, 'offeringsIndex'], ['staff']);
$router->get('/api/instructor/offerings/{id}/students', [InstructorController::class, 'offeringStudents'], ['staff']);
$router->get('/api/instructor/materials', [InstructorController::class, 'materialsIndex'], ['staff']);
$router->post('/api/instructor/materials', [InstructorController::class, 'materialsCreate'], ['staff', 'csrf']);
$router->patch('/api/instructor/materials/{id}', [InstructorController::class, 'materialsUpdate'], ['staff', 'csrf']);
$router->post('/api/instructor/materials/{id}/upload-update', [InstructorController::class, 'materialsUpdate'], ['staff', 'csrf']);
$router->delete('/api/instructor/materials/{id}', [InstructorController::class, 'materialsDelete'], ['staff', 'csrf']);
$router->get('/api/instructor/assignments', [InstructorController::class, 'assignmentsIndex'], ['staff']);
$router->post('/api/instructor/assignments', [InstructorController::class, 'assignmentsCreate'], ['staff', 'csrf']);
$router->patch('/api/instructor/assignments/{id}', [InstructorController::class, 'assignmentsUpdate'], ['staff', 'csrf']);
$router->post('/api/instructor/assignments/{id}/upload-update', [InstructorController::class, 'assignmentsUpdate'], ['staff', 'csrf']);
$router->post('/api/instructor/assignments/{id}/publish', [InstructorController::class, 'assignmentsPublish'], ['staff', 'csrf']);
$router->post('/api/instructor/assignments/{id}/close', [InstructorController::class, 'assignmentsClose'], ['staff', 'csrf']);
$router->get('/api/instructor/assignments/{id}/submissions', [InstructorController::class, 'submissionsIndex'], ['staff']);
$router->post('/api/instructor/submissions/{id}/review', [InstructorController::class, 'submissionsReview'], ['staff', 'csrf']);
$router->get('/api/instructor/announcements', [InstructorController::class, 'announcementsIndex'], ['staff']);
$router->post('/api/instructor/announcements', [InstructorController::class, 'announcementsCreate'], ['staff', 'csrf']);
$router->patch('/api/instructor/announcements/{id}', [InstructorController::class, 'announcementsUpdate'], ['staff', 'csrf']);
$router->delete('/api/instructor/announcements/{id}', [InstructorController::class, 'announcementsDelete'], ['staff', 'csrf']);

/* ---------- student ---------- */
$router->get('/api/student/overview', [StudentController::class, 'overview'], ['student']);
$router->get('/api/student/profile', [StudentController::class, 'profile'], ['student']);
$router->get('/api/student/courses', [StudentController::class, 'myCourses'], ['student']);
$router->get('/api/student/registration-catalog', [StudentController::class, 'registrationCatalog'], ['student']);
$router->post('/api/student/registrations', [StudentController::class, 'registrationsCreate'], ['student', 'csrf']);
$router->post('/api/student/registrations/{id}/drop', [StudentController::class, 'registrationsDrop'], ['student', 'csrf']);
$router->get('/api/student/timetable', [StudentController::class, 'timetable'], ['student']);
$router->get('/api/student/exams', [StudentController::class, 'exams'], ['student']);
$router->get('/api/student/materials', [StudentController::class, 'materialsIndex'], ['student']);
$router->get('/api/student/assignments', [StudentController::class, 'assignmentsIndex'], ['student']);
$router->get('/api/student/assignments/{id}', [StudentController::class, 'assignmentsShow'], ['student']);
$router->post('/api/student/assignments/{id}/submit', [StudentController::class, 'assignmentsSubmit'], ['student', 'csrf']);
$router->get('/api/student/announcements', [StudentController::class, 'announcementsIndex'], ['student']);

/* ======================== Release 2: events ======================== */
$router->get('/api/public/events', [EventsController::class, 'publicIndex']);
$router->get('/api/events/categories', [EventsController::class, 'categories'], ['auth']);
$router->get('/api/events', [EventsController::class, 'index'], ['auth']);
$router->get('/api/events/{id}', [EventsController::class, 'show'], ['auth']);
$router->get('/api/hod/events', [EventsController::class, 'hodIndex'], ['hod']);
$router->post('/api/hod/events', [EventsController::class, 'hodCreate'], ['hod', 'csrf']);
$router->patch('/api/hod/events/{id}', [EventsController::class, 'hodUpdate'], ['hod', 'csrf']);
$router->get('/api/admin/events', [EventsController::class, 'adminIndex'], ['admin']);
$router->post('/api/admin/events', [EventsController::class, 'adminCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/events/{id}', [EventsController::class, 'adminUpdate'], ['admin', 'csrf']);
$router->post('/api/admin/event-categories', [EventsController::class, 'adminCategoriesCreate'], ['admin', 'csrf']);

/* ======================= Release 2: calendar ======================= */
$router->get('/api/calendar', [CalendarController::class, 'feed'], ['auth']);
$router->get('/api/hod/calendar', [CalendarController::class, 'manageIndex'], ['hod']);
$router->post('/api/hod/calendar', [CalendarController::class, 'manageCreate'], ['hod', 'csrf']);
$router->delete('/api/hod/calendar/{id}', [CalendarController::class, 'manageDelete'], ['hod', 'csrf']);
$router->get('/api/admin/calendar', [CalendarController::class, 'manageIndex'], ['admin']);
$router->post('/api/admin/calendar', [CalendarController::class, 'manageCreate'], ['admin', 'csrf']);
$router->delete('/api/admin/calendar/{id}', [CalendarController::class, 'manageDelete'], ['admin', 'csrf']);

/* ===================== Release 2: notifications ==================== */
$router->get('/api/notifications', [NotificationsController::class, 'index'], ['auth']);
$router->get('/api/notifications/unread-count', [NotificationsController::class, 'unreadCount'], ['auth']);
$router->post('/api/notifications/read-all', [NotificationsController::class, 'markAllRead'], ['auth', 'csrf']);
$router->post('/api/notifications/{id}/read', [NotificationsController::class, 'markRead'], ['auth', 'csrf']);

/* ======================== Release 2: support ======================= */
$router->get('/api/support/categories', [SupportController::class, 'categories'], ['auth']);
$router->get('/api/support/tickets/mine', [SupportController::class, 'mine'], ['auth']);
$router->post('/api/support/tickets', [SupportController::class, 'create'], ['auth', 'csrf']);
$router->get('/api/support/tickets/{id}', [SupportController::class, 'show'], ['auth']);
$router->post('/api/support/tickets/{id}/reply', [SupportController::class, 'reply'], ['auth', 'csrf']);
$router->post('/api/support/tickets/{id}/status', [SupportController::class, 'updateStatus'], ['auth', 'csrf']);
$router->post('/api/support/tickets/{id}/assign', [SupportController::class, 'assign'], ['auth', 'csrf']);
$router->get('/api/hod/support/tickets', [SupportController::class, 'handlerIndex'], ['hod']);
$router->get('/api/admin/support/tickets', [SupportController::class, 'handlerIndex'], ['admin']);
$router->get('/api/admin/support-categories', [SupportController::class, 'adminCategoriesIndex'], ['admin']);
$router->post('/api/admin/support-categories', [SupportController::class, 'adminCategoriesCreate'], ['admin', 'csrf']);
$router->patch('/api/admin/support-categories/{id}', [SupportController::class, 'adminCategoriesUpdate'], ['admin', 'csrf']);

/* ======================== Release 2: reports ======================= */
$router->get('/api/reports', [ReportController::class, 'catalog'], ['auth']);
$router->get('/api/hod/reports/{name}', [ReportController::class, 'hodReport'], ['hod']);
$router->get('/api/admin/reports/{name}', [ReportController::class, 'adminReport'], ['admin']);

/* ---------- authorized file downloads ---------- */

/* ---------------------------------------------------------------------
 * Release 3 — Community: clubs, discussions, showcase, approvals, bookmarks
 * ------------------------------------------------------------------- */

$router->get('/api/public/clubs', [ClubsController::class, 'publicIndex']);
$router->get('/api/public/club-cover/{id}', [ClubsController::class, 'publicCover']);
$router->post('/api/clubs/{id}/cover', [ClubsController::class, 'uploadCover'], ['hod', 'csrf']);
$router->get('/api/clubs', [ClubsController::class, 'index'], ['auth']);
$router->post('/api/clubs', [ClubsController::class, 'create'], ['hod', 'csrf']);
$router->get('/api/clubs/{id}', [ClubsController::class, 'show'], ['auth']);
$router->patch('/api/clubs/{id}', [ClubsController::class, 'update'], ['hod', 'csrf']);
$router->post('/api/clubs/{id}/join', [ClubsController::class, 'join'], ['auth', 'csrf']);
$router->post('/api/clubs/{id}/leave', [ClubsController::class, 'leave'], ['auth', 'csrf']);
$router->post('/api/clubs/{id}/announcements', [ClubsController::class, 'announce'], ['auth', 'csrf']);
$router->post('/api/clubs/{id}/activities', [ClubsController::class, 'createActivity'], ['auth', 'csrf']);
$router->get('/api/hod/clubs', [ClubsController::class, 'hodIndex'], ['hod']);
$router->post('/api/hod/clubs/{id}/manager', [ClubsController::class, 'appointManager'], ['hod', 'csrf']);

$router->get('/api/discussions', [DiscussionsController::class, 'index'], ['auth']);
$router->post('/api/discussions', [DiscussionsController::class, 'create'], ['auth', 'csrf']);
$router->get('/api/discussions/{id}', [DiscussionsController::class, 'show'], ['auth']);
$router->post('/api/discussions/{id}/comments', [DiscussionsController::class, 'addComment'], ['auth', 'csrf']);
$router->post('/api/discussions/{id}/lock', [DiscussionsController::class, 'toggleLock'], ['auth', 'csrf']);
$router->patch('/api/discussions/comments/{id}', [DiscussionsController::class, 'editComment'], ['auth', 'csrf']);
$router->delete('/api/discussions/comments/{id}', [DiscussionsController::class, 'deleteComment'], ['auth', 'csrf']);
$router->post('/api/discussions/comments/{id}/report', [DiscussionsController::class, 'report'], ['auth', 'csrf']);
$router->get('/api/hod/discussion-reports', [DiscussionsController::class, 'reportsIndex'], ['hod']);
$router->get('/api/admin/discussion-reports', [DiscussionsController::class, 'reportsIndex'], ['admin']);
$router->post('/api/discussion-reports/{id}', [DiscussionsController::class, 'reviewReport'], ['staff', 'csrf']);

$router->get('/api/projects', [ShowcaseController::class, 'index'], ['auth']);
$router->get('/api/projects/categories', [ShowcaseController::class, 'categories'], ['auth']);
$router->get('/api/projects/{id}', [ShowcaseController::class, 'show'], ['auth']);
$router->delete('/api/projects/files/{id}', [ShowcaseController::class, 'deleteFile'], ['auth', 'csrf']);
$router->get('/api/student/projects', [ShowcaseController::class, 'mine'], ['student']);
$router->post('/api/student/projects/submit', [ShowcaseController::class, 'submitNew'], ['student', 'csrf']);
$router->post('/api/student/projects', [ShowcaseController::class, 'create'], ['student', 'csrf']);
$router->patch('/api/student/projects/{id}', [ShowcaseController::class, 'update'], ['student', 'csrf']);
$router->post('/api/student/projects/{id}/submit', [ShowcaseController::class, 'submit'], ['student', 'csrf']);
$router->post('/api/student/projects/{id}/archive', [ShowcaseController::class, 'archive'], ['student', 'csrf']);
$router->post('/api/student/projects/{id}/files', [ShowcaseController::class, 'uploadFile'], ['student', 'csrf']);

$router->get('/api/hod/approvals', [ApprovalsController::class, 'hodIndex'], ['hod']);
$router->post('/api/hod/approvals/{id}/decision', [ApprovalsController::class, 'hodDecision'], ['hod', 'csrf']);
$router->get('/api/admin/approvals', [ApprovalsController::class, 'adminIndex'], ['admin']);
$router->post('/api/admin/approvals/{id}/decision', [ApprovalsController::class, 'adminDecision'], ['admin', 'csrf']);

$router->get('/api/bookmarks', [BookmarksController::class, 'index'], ['auth']);
$router->post('/api/bookmarks', [BookmarksController::class, 'create'], ['auth', 'csrf']);
$router->delete('/api/bookmarks/{id}', [BookmarksController::class, 'delete'], ['auth', 'csrf']);

$router->get('/api/files/{kind}/{id}', [FilesController::class, 'download'], ['auth']);

try {
    $router->dispatch(new Request());
} catch (HttpError $e) {
    Response::fromHttpError($e);
} catch (mysqli_sql_exception $e) {
    error_log('[campushub] db: ' . $e->getMessage());
    $msg = App::isProduction() ? 'A database error occurred.' : 'DB: ' . $e->getMessage();
    Response::error('DB_ERROR', $msg, 500);
} catch (Throwable $e) {
    error_log('[campushub] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $msg = App::isProduction() ? 'An unexpected error occurred.' : $e->getMessage();
    Response::error('SERVER_ERROR', $msg, 500);
}

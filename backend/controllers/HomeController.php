<?php
/**
 * Home Page Content Management (CMS) — Admin can add, edit, remove, and reorder
 * hero slides (text + images), section headings/layout/visibility, feature cards,
 * contact details, and footer copy.
 */
final class HomeController
{

    private static function defaultContent(): array
    {
        return [
            'hero_slides' => [
                [
                    'title' => 'Wachemo University CampusHub',
                    'subtitle' => 'Your unified academic portal at Wachemo University — connecting students, instructors, and Heads of Department for courses, schedules, learning materials, assignments, and campus life in one seamless workspace.',
                    'image' => '/assets/hero-1.jpg',
                    'primary_label' => 'Sign in',
                    'primary_href' => '/login.html',
                    'secondary_label' => 'Student registration',
                    'secondary_href' => '/register.html',
                ],
                [
                    'title' => 'Courses, Timetables & Exams',
                    'subtitle' => 'Register during official semester windows, view section-based weekly class schedules, track exam dates and rooms, and stay conflict-free across every department.',
                    'image' => '/assets/hero-2.jpg',
                    'primary_label' => 'Open portal',
                    'primary_href' => '/login.html',
                    'secondary_label' => 'Explore features',
                    'secondary_href' => '#features',
                ],
                [
                    'title' => 'Materials, Assignments & Projects',
                    'subtitle' => 'Access categorized lecture notes and slides, submit assignments before server-enforced deadlines, join university clubs, and showcase student projects to the campus community.',
                    'image' => '/assets/hero-3.jpg',
                    'primary_label' => 'Create student account',
                    'primary_href' => '/register.html',
                    'secondary_label' => 'Project showcase',
                    'secondary_href' => '#projects',
                ],
            ],
            'sections' => [
                [
                    'id' => 'about',
                    'label' => 'About',
                    'title' => 'Built for how departments actually work',
                    'subtitle' => 'One platform for students, instructors, Heads of Department, and the University Administration.',
                    'visible' => true,
                ],
                [
                    'id' => 'features',
                    'label' => 'Features',
                    'title' => 'Everything you need on campus',
                    'subtitle' => 'Structured workflows for courses, materials, assignments, events, and clubs.',
                    'visible' => true,
                ],
                [
                    'id' => 'announcements',
                    'label' => 'Announcements',
                    'title' => 'Public announcements',
                    'subtitle' => 'Official updates published by the University and departments.',
                    'visible' => true,
                ],
                [
                    'id' => 'clubs',
                    'label' => 'Campus Clubs',
                    'title' => 'Campus clubs',
                    'subtitle' => 'Active student clubs. Students can request to join from their dashboard.',
                    'visible' => true,
                ],
                [
                    'id' => 'events',
                    'label' => 'Upcoming Events',
                    'title' => 'Upcoming events',
                    'subtitle' => 'Public campus events — seminars, ceremonies, workshops, sports and holidays.',
                    'visible' => true,
                ],
                [
                    'id' => 'projects',
                    'label' => 'Project Showcase',
                    'title' => 'Project Showcase',
                    'subtitle' => 'Student projects published on CampusHub. Sign in with an authorized account to view full project details.',
                    'visible' => true,
                ],
                [
                    'id' => 'contact',
                    'label' => 'Contact & Support',
                    'title' => 'Contact & support',
                    'subtitle' => 'Questions, account problems or technical trouble? We are here to help.',
                    'visible' => true,
                ],
            ],
            'contact' => [
                'office_title' => 'Visit us',
                'office_text' => "Wachemo University\nCampusHub System Office\nHosaina, Central Ethiopia",
                'email_title' => 'Email',
                'email_text' => "support@campushub.wu.edu.et\nadmin@campushub.wu.edu.et",
                'support_title' => 'Support tickets',
                'support_text' => 'After signing in, open a support ticket from your dashboard and track its progress to resolution.',
            ],
            'footer' => [
                'heading' => 'CampusHub · Wachemo University',
                'description' => 'The secure departmental management system for students, instructors, Heads of Department and the University Administration.',
                'copyright' => 'Wachemo University · CampusHub — English interface, Gregorian calendar.',
            ],
            'brand' => [
                'title' => 'CampusHub',
                'subtitle' => 'Wachemo University',
            ],
            'about_cards' => [
                [
                    'title' => 'For students',
                    'text' => 'Register for courses during the official window, follow your timetable and exams, download materials, submit assignments before the deadline, and keep up with department announcements.',
                ],
                [
                    'title' => 'For instructors',
                    'text' => 'Manage your course offerings, publish learning materials and assignments, review submissions with written feedback, and announce news to exactly the right audience.',
                ],
                [
                    'title' => 'For Heads of Department',
                    'text' => 'Run your department: official student lists, batches, sections and placements, offerings and instructor assignments, conflict-free schedules, approvals and department reports.',
                ],
            ],
            'features' => [
                'group1_title' => 'Materials & assignments',
                'group1_subtitle' => 'Instructors upload lecture notes, slides, lab manuals and past papers per course offering. Students of the course search, view and download them instantly. Assignments are created with deadlines and attachments, submitted online — and returned with written feedback when rework is needed. Late submissions are rejected automatically; nobody has to chase anyone.',
                'group1_cards' => [
                    ['title' => 'Categorized materials', 'text' => 'Syllabus, notes, slides, labs, tutorials, past papers and references — searchable in seconds.'],
                    ['title' => 'Deadline discipline', 'text' => 'Server-enforced deadlines, replaceable drafts, and clear pending/returned states.'],
                    ['title' => 'Real feedback', 'text' => 'Every review carries written feedback; a returned submission gets a fresh deadline.'],
                ],
                'group2_title' => 'Events & clubs',
                'group2_subtitle' => 'Department and university events — seminars, ceremonies, workshops, sports — are published with category, location, time and audience. Students discover clubs, request to join and follow club activities, while HODs and the Administrator keep everything organized and approved.',
                'group2_cards' => [
                    ['title' => 'Campus events', 'text' => 'Official calendar entries with locations, audiences and status — never a missed notice again.'],
                    ['title' => 'Clubs', 'text' => 'Discover, request to join, and manage departmental and university-wide clubs.'],
                    ['title' => 'Project showcase', 'text' => 'Students publish portfolio projects for approval — a proud, permanent department gallery.'],
                ],
            ],
        ];
    }

    private static function load(): array
    {
        $raw = Database::value('SELECT content FROM home_content WHERE id = 1');
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_replace_recursive(self::defaultContent(), $decoded);
            }
        }
        return self::defaultContent();
    }

    public function publicShow(Request $req): void
    {
        Response::json(self::load());
    }

    public function adminShow(Request $req): void
    {
        Response::json(self::load());
    }

    public function adminUpdate(Request $req): void
    {
        $body = $req->body();
        $data = [
            'hero_slides' => is_array($body['hero_slides'] ?? null) ? array_values($body['hero_slides']) : self::defaultContent()['hero_slides'],
            'sections' => is_array($body['sections'] ?? null) ? array_values($body['sections']) : self::defaultContent()['sections'],
            'contact' => is_array($body['contact'] ?? null) ? $body['contact'] : self::defaultContent()['contact'],
            'footer' => is_array($body['footer'] ?? null) ? $body['footer'] : self::defaultContent()['footer'],
            'brand' => is_array($body['brand'] ?? null) ? $body['brand'] : self::defaultContent()['brand'],
            'about_cards' => is_array($body['about_cards'] ?? null) ? array_values($body['about_cards']) : self::defaultContent()['about_cards'],
            'features' => is_array($body['features'] ?? null) ? $body['features'] : self::defaultContent()['features'],
        ];

        // Sanitize hero slides
        $cleanSlides = [];
        foreach ($data['hero_slides'] as $s) {
            if (!is_array($s)) continue;
            $title = trim((string) ($s['title'] ?? ''));
            if ($title === '') continue;
            $cleanSlides[] = [
                'title' => mb_substr($title, 0, 140),
                'subtitle' => mb_substr(trim((string) ($s['subtitle'] ?? '')), 0, 600),
                'image' => mb_substr(trim((string) ($s['image'] ?? '/assets/hero-1.jpg')), 0, 300),
                'primary_label' => mb_substr(trim((string) ($s['primary_label'] ?? 'Sign in')), 0, 60),
                'primary_href' => mb_substr(trim((string) ($s['primary_href'] ?? '/login.html')), 0, 200),
                'secondary_label' => mb_substr(trim((string) ($s['secondary_label'] ?? '')), 0, 60),
                'secondary_href' => mb_substr(trim((string) ($s['secondary_href'] ?? '')), 0, 200),
            ];
        }
        $data['hero_slides'] = $cleanSlides;

        // Sanitize sections
        $cleanSections = [];
        foreach ($data['sections'] as $sec) {
            if (!is_array($sec)) continue;
            $id = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($sec['id'] ?? '')));
            if ($id === '') continue;
            $cleanSections[] = [
                'id' => $id,
                'label' => mb_substr(trim((string) ($sec['label'] ?? $id)), 0, 60),
                'title' => mb_substr(trim((string) ($sec['title'] ?? '')), 0, 160),
                'subtitle' => mb_substr(trim((string) ($sec['subtitle'] ?? '')), 0, 500),
                'visible' => (bool) ($sec['visible'] ?? true),
            ];
        }
        $data['sections'] = $cleanSections;

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Database::exec(
            'INSERT INTO home_content (id, content, updated_by, updated_at) VALUES (1, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE content = VALUES(content), updated_by = VALUES(updated_by), updated_at = NOW()',
            'si',
            [$json, Auth::id()]
        );
        Audit::log('home.update', 'home_content', 1, ['slides' => count($cleanSlides), 'sections' => count($cleanSections)]);
        Response::json(['saved' => true, 'content' => $data]);
    }

    public function adminUploadImage(Request $req): void
    {
        $file = $req->file('image');
        if (!$file || ($file['error'] ?? -1) !== UPLOAD_ERR_OK) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'Please select an image file to upload.');
        }
        if ((int) $file['size'] > 7 * 1048576) {
            throw new HttpError(413, 'FILE_TOO_LARGE', 'Image must be 7 MB or smaller.');
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED', 'Only JPG, PNG, or WEBP images are allowed.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $allowed = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
        if ($mime !== $allowed[$ext] || !is_uploaded_file($file['tmp_name'])) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED', 'Image content does not match its extension.');
        }
        $dir = App::storagePath('uploads/home');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpError(500, 'UPLOAD_FAILED', 'Could not create upload directory.');
        }
        $name = 'home-' . bin2hex(random_bytes(8)) . '.' . $ext;
        $dest = $dir . '/' . $name;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            throw new HttpError(500, 'UPLOAD_FAILED', 'Could not save uploaded image.');
        }
        Audit::log('home.upload_image', 'home_content', 1, ['file' => $name]);
        Response::json(['url' => '/api/public/home-image/' . $name], 201);
    }

    public function homeImage(Request $req): void
    {
        $name = $req->param('name');
        if (!preg_match('/^home-[a-f0-9]{16}\.(jpg|jpeg|png|webp)$/', $name, $m)) {
            throw HttpError::notFound('Image not found.');
        }
        $path = App::storagePath('uploads/home/' . $name);
        if (!is_file($path)) throw HttpError::notFound('Image not found.');
        header('Content-Type: ' . ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'][$m[1]]);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        readfile($path);
        exit;
    }
}
